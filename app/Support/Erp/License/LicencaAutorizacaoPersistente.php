<?php

namespace App\Support\Erp\License;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Autorização de licença por CNPJ fora do Cache Laravel.
 * Sobrevive a optimize:clear / update (storage/ é preservado na cópia).
 *
 * @phpstan-type AuthArray array{
 *     schema_version: int,
 *     cnpj: string,
 *     status_operacional: string,
 *     checked_at: string,
 *     offline_expires_at: string,
 *     mensalidade_due_date: ?string,
 *     financeiro_bloqueado_em: ?string,
 *     admin_bloqueado_em: ?string,
 *     quantidade_computadores: ?int,
 *     quantidade_telefones: ?int,
 *     modo_atualizacao: ?string,
 *     bloquear_atualizacao: bool,
 *     nome: ?string,
 *     valido_ate: ?string,
 *     bootstrap_unproven?: bool
 * }
 */
final class LicencaAutorizacaoPersistente
{
    public const SCHEMA_VERSION = 1;

    public const STATUS_ATIVO = 'ativo';

    public const STATUS_BLOQUEADO_ADMIN = 'bloqueado_admin';

    public const STATUS_BLOQUEADO_FINANCEIRO = 'bloqueado_financeiro';

    /** @var array<string, AuthArray|false> false = arquivo ausente neste request */
    private static array $requestMemo = [];

    public function emergencyDays(): int
    {
        return max(1, (int) config('unitec.licenca_api.emergency_days', 7));
    }

    public function directory(?string $appPath = null): string
    {
        $configured = trim((string) config('unitec.licenca_api.storage_root', ''));
        $root = rtrim($appPath ?: ($configured !== '' ? $configured : base_path()), '\\/');

        return $root.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'licenca';
    }

    public function pathFor(string $cnpj, ?string $appPath = null): string
    {
        $cnpj = $this->normalizeCnpj($cnpj);

        return $this->directory($appPath).DIRECTORY_SEPARATOR.'autorizacao-'.$cnpj.'.json';
    }

    /**
     * @return AuthArray|null
     */
    public function load(string $cnpj, ?string $appPath = null): ?array
    {
        $cnpj = $this->normalizeCnpj($cnpj);

        if (strlen($cnpj) !== 14) {
            return null;
        }

        $memoKey = $this->memoKey($cnpj, $appPath);

        if (array_key_exists($memoKey, self::$requestMemo)) {
            $hit = self::$requestMemo[$memoKey];

            return $hit === false ? null : $hit;
        }

        $path = $this->pathFor($cnpj, $appPath);

        if (! is_file($path)) {
            self::$requestMemo[$memoKey] = false;

            return null;
        }

        try {
            $raw = File::get($path);
            $data = json_decode($raw, true);
        } catch (Throwable) {
            self::$requestMemo[$memoKey] = false;

            return null;
        }

        if (! is_array($data) || ($data['cnpj'] ?? '') !== $cnpj) {
            self::$requestMemo[$memoKey] = false;

            return null;
        }

        $auth = $this->normalizeAuth($data);
        self::$requestMemo[$memoKey] = $auth;

        return $auth;
    }

    /**
     * @param  AuthArray  $data
     */
    public function save(string $cnpj, array $data, ?string $appPath = null): void
    {
        $cnpj = $this->normalizeCnpj($cnpj);

        if (strlen($cnpj) !== 14) {
            return;
        }

        $dir = $this->directory($appPath);

        if (! is_dir($dir)) {
            File::ensureDirectoryExists($dir);
        }

        $data = $this->normalizeAuth($data + ['cnpj' => $cnpj]);
        $path = $this->pathFor($cnpj, $appPath);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            return;
        }

        file_put_contents($path, $json, LOCK_EX);
        self::$requestMemo[$this->memoKey($cnpj, $appPath)] = $data;
    }

    /**
     * @return AuthArray
     */
    public function saveFromSnapshot(
        string $cnpj,
        LicencaSnapshot $snapshot,
        ?string $mensalidadeDueDate = null,
        bool $bootstrapUnproven = false,
        ?string $appPath = null,
        bool $clearFinanceiroBlock = false,
        bool $renewEmergencyWindow = true,
    ): array {
        $cnpj = $this->normalizeCnpj($cnpj);
        $existing = $this->load($cnpj, $appPath);
        $now = now();
        $renewWindow = $renewEmergencyWindow || $existing === null;
        $checkedAt = $renewWindow
            ? $now->toDateTimeString()
            : (string) ($existing['checked_at'] ?? $now->toDateTimeString());
        $offlineExpires = $renewWindow
            ? $now->copy()->addDays($this->emergencyDays())->toDateTimeString()
            : (string) ($existing['offline_expires_at'] ?? $now->copy()->addDays($this->emergencyDays())->toDateTimeString());

        $due = trim((string) ($mensalidadeDueDate ?? ''));
        if ($due === '') {
            $due = trim((string) ($existing['mensalidade_due_date'] ?? ''));
        }

        $statusOperacional = self::STATUS_ATIVO;
        $financeiroBloqueadoEm = $existing['financeiro_bloqueado_em'] ?? null;
        $adminBloqueadoEm = $existing['admin_bloqueado_em'] ?? null;

        if ($snapshot->status === LicencaSnapshot::STATUS_BLOQUEADO) {
            $statusOperacional = self::STATUS_BLOQUEADO_ADMIN;
            $adminBloqueadoEm = $checkedAt;
            $bootstrapUnproven = false;
        } elseif ($snapshot->status === LicencaSnapshot::STATUS_ATIVO) {
            $statusOperacional = self::STATUS_ATIVO;
            $adminBloqueadoEm = null;
            // Só limpa bloqueio financeiro com prova fresca do portal.
            if ($clearFinanceiroBlock && ! $bootstrapUnproven) {
                $financeiroBloqueadoEm = null;
            }
        } elseif ($bootstrapUnproven) {
            $statusOperacional = self::STATUS_ATIVO;
        } else {
            // Indisponível / outros: não sobrescreve prova boa existente.
            if ($existing !== null) {
                return $existing;
            }
            $statusOperacional = self::STATUS_ATIVO;
            $bootstrapUnproven = true;
        }

        $auth = [
            'schema_version' => self::SCHEMA_VERSION,
            'cnpj' => $cnpj,
            'status_operacional' => $statusOperacional,
            'checked_at' => $checkedAt,
            'offline_expires_at' => $offlineExpires,
            'mensalidade_due_date' => $due !== '' ? $due : null,
            'financeiro_bloqueado_em' => $financeiroBloqueadoEm,
            'admin_bloqueado_em' => $adminBloqueadoEm,
            'quantidade_computadores' => $snapshot->quantidadeComputadores ?? ($existing['quantidade_computadores'] ?? null),
            'quantidade_telefones' => $snapshot->quantidadeTelefones ?? ($existing['quantidade_telefones'] ?? null),
            'modo_atualizacao' => $snapshot->modoAtualizacao ?? ($existing['modo_atualizacao'] ?? null),
            'bloquear_atualizacao' => $snapshot->bloquearAtualizacao,
            'nome' => $snapshot->nome ?? ($existing['nome'] ?? null),
            'valido_ate' => $snapshot->validoAte ?? ($existing['valido_ate'] ?? null),
            'bootstrap_unproven' => $bootstrapUnproven,
        ];

        if ($statusOperacional === self::STATUS_BLOQUEADO_ADMIN) {
            $auth['bootstrap_unproven'] = false;
        }

        $this->save($cnpj, $auth, $appPath);

        return $this->normalizeAuth($auth);
    }

    /**
     * @param  AuthArray|null  $auth
     * @return AuthArray|null
     */
    public function markFinanceiroBloqueado(?array $auth, string $cnpj, ?string $dueDate = null, ?string $appPath = null): ?array
    {
        $cnpj = $this->normalizeCnpj($cnpj);
        $auth ??= $this->load($cnpj, $appPath);

        if ($auth === null) {
            $auth = [
                'schema_version' => self::SCHEMA_VERSION,
                'cnpj' => $cnpj,
                'status_operacional' => self::STATUS_BLOQUEADO_FINANCEIRO,
                'checked_at' => now()->toDateTimeString(),
                'offline_expires_at' => now()->toDateTimeString(),
                'mensalidade_due_date' => $dueDate,
                'financeiro_bloqueado_em' => now()->toDateTimeString(),
                'admin_bloqueado_em' => null,
                'quantidade_computadores' => null,
                'quantidade_telefones' => null,
                'modo_atualizacao' => null,
                'bloquear_atualizacao' => false,
                'nome' => null,
                'valido_ate' => $dueDate,
                'bootstrap_unproven' => false,
            ];
        } else {
            $auth['status_operacional'] = self::STATUS_BLOQUEADO_FINANCEIRO;
            $auth['financeiro_bloqueado_em'] = $auth['financeiro_bloqueado_em'] ?: now()->toDateTimeString();
            $auth['bootstrap_unproven'] = false;
            if ($dueDate !== null && trim($dueDate) !== '') {
                $auth['mensalidade_due_date'] = $dueDate;
            }
        }

        $this->save($cnpj, $auth, $appPath);

        return $this->normalizeAuth($auth);
    }

    /**
     * @param  AuthArray|null  $auth
     */
    public function hasConfirmedFinanceiroBlock(?array $auth): bool
    {
        if ($auth === null) {
            return false;
        }

        return filled($auth['financeiro_bloqueado_em'] ?? null)
            || ($auth['status_operacional'] ?? '') === self::STATUS_BLOQUEADO_FINANCEIRO;
    }

    /**
     * @param  AuthArray|null  $auth
     */
    public function hasConfirmedAdminBlock(?array $auth): bool
    {
        if ($auth === null) {
            return false;
        }

        return filled($auth['admin_bloqueado_em'] ?? null)
            || ($auth['status_operacional'] ?? '') === self::STATUS_BLOQUEADO_ADMIN;
    }

    /**
     * Janela de emergência operacional (comunicação), não financeira.
     *
     * @param  AuthArray|null  $auth
     */
    public function isEmergencyValid(?array $auth, ?Carbon $now = null): bool
    {
        if ($auth === null) {
            return false;
        }

        if ($this->hasConfirmedAdminBlock($auth) || $this->hasConfirmedFinanceiroBlock($auth)) {
            return false;
        }

        $status = (string) ($auth['status_operacional'] ?? '');

        if ($status !== self::STATUS_ATIVO && ! ($auth['bootstrap_unproven'] ?? false)) {
            return false;
        }

        $expires = $this->parseDateTime($auth['offline_expires_at'] ?? null);

        if ($expires === null) {
            return false;
        }

        $now ??= now();

        return $now->lte($expires);
    }

    /**
     * @param  AuthArray|null  $auth
     */
    public function toSnapshot(?array $auth): ?LicencaSnapshot
    {
        if ($auth === null) {
            return null;
        }

        if ($this->hasConfirmedAdminBlock($auth)) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_BLOQUEADO,
                validoAte: $auth['valido_ate'] ?? $auth['mensalidade_due_date'] ?? null,
                nome: $auth['nome'] ?? null,
                mensagem: 'Licença bloqueada (autorização local confirmada).',
                bloquearAtualizacao: (bool) ($auth['bloquear_atualizacao'] ?? false),
                quantidadeComputadores: $this->normalizeQuota($auth['quantidade_computadores'] ?? null),
                quantidadeTelefones: $this->normalizeQuota($auth['quantidade_telefones'] ?? null),
                fromCache: true,
                modoAtualizacao: LicencaSnapshot::normalizeModoAtualizacao($auth['modo_atualizacao'] ?? null),
            );
        }

        if ($this->hasConfirmedFinanceiroBlock($auth)) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_BLOQUEADO,
                validoAte: $auth['mensalidade_due_date'] ?? $auth['valido_ate'] ?? null,
                nome: $auth['nome'] ?? null,
                mensagem: 'Mensalidade vencida. Regularize o pagamento para continuar usando o sistema.',
                bloquearAtualizacao: (bool) ($auth['bloquear_atualizacao'] ?? false),
                quantidadeComputadores: $this->normalizeQuota($auth['quantidade_computadores'] ?? null),
                quantidadeTelefones: $this->normalizeQuota($auth['quantidade_telefones'] ?? null),
                fromCache: true,
                modoAtualizacao: LicencaSnapshot::normalizeModoAtualizacao($auth['modo_atualizacao'] ?? null),
            );
        }

        if (! $this->isWithinOfflineWindow($auth)) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_BLOQUEADO,
                validoAte: $auth['valido_ate'] ?? $auth['mensalidade_due_date'] ?? null,
                nome: $auth['nome'] ?? null,
                mensagem: 'Tolerância emergencial de 7 dias encerrada. Não foi possível revalidar no portal.',
                bloquearAtualizacao: (bool) ($auth['bloquear_atualizacao'] ?? false),
                quantidadeComputadores: $this->normalizeQuota($auth['quantidade_computadores'] ?? null),
                quantidadeTelefones: $this->normalizeQuota($auth['quantidade_telefones'] ?? null),
                fromCache: true,
                modoAtualizacao: LicencaSnapshot::normalizeModoAtualizacao($auth['modo_atualizacao'] ?? null),
            );
        }

        $status = (string) ($auth['status_operacional'] ?? '');

        if ($status !== self::STATUS_ATIVO && ! ($auth['bootstrap_unproven'] ?? false)) {
            return null;
        }

        $mensagem = ($auth['bootstrap_unproven'] ?? false)
            ? 'Autorização temporária (transição). Será revalidada quando o portal estiver disponível.'
            : 'Usando autorização local persistente.';

        return new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_ATIVO,
            validoAte: $auth['valido_ate'] ?? $auth['mensalidade_due_date'] ?? null,
            nome: $auth['nome'] ?? null,
            mensagem: $mensagem,
            bloquearAtualizacao: (bool) ($auth['bloquear_atualizacao'] ?? false),
            quantidadeComputadores: $this->normalizeQuota($auth['quantidade_computadores'] ?? null),
            quantidadeTelefones: $this->normalizeQuota($auth['quantidade_telefones'] ?? null),
            fromCache: true,
            modoAtualizacao: LicencaSnapshot::normalizeModoAtualizacao($auth['modo_atualizacao'] ?? null),
        );
    }

    /**
     * @return AuthArray
     */
    public function bootstrapUnproven(string $cnpj, ?string $appPath = null): array
    {
        $cnpj = $this->normalizeCnpj($cnpj);
        $now = now();

        $auth = [
            'schema_version' => self::SCHEMA_VERSION,
            'cnpj' => $cnpj,
            'status_operacional' => self::STATUS_ATIVO,
            'checked_at' => $now->toDateTimeString(),
            'offline_expires_at' => $now->copy()->addDays($this->emergencyDays())->toDateTimeString(),
            'mensalidade_due_date' => null,
            'financeiro_bloqueado_em' => null,
            'admin_bloqueado_em' => null,
            'quantidade_computadores' => null,
            'quantidade_telefones' => null,
            'modo_atualizacao' => null,
            'bloquear_atualizacao' => false,
            'nome' => null,
            'valido_ate' => null,
            'bootstrap_unproven' => true,
        ];

        $this->save($cnpj, $auth, $appPath);

        Log::warning('erp.licenca.transition_bootstrap_unproven', [
            'cnpj' => $cnpj,
            'offline_expires_at' => $auth['offline_expires_at'],
        ]);

        return $this->normalizeAuth($auth);
    }

    /**
     * Materializa grace/cache Laravel → arquivo, antes de optimize:clear.
     *
     * @param  list<string>  $cnpjs
     */
    public function preserveFromCaches(array $cnpjs, ?string $appPath = null): int
    {
        $saved = 0;

        foreach ($cnpjs as $cnpj) {
            $cnpj = $this->normalizeCnpj((string) $cnpj);

            if (strlen($cnpj) !== 14) {
                continue;
            }

            if ($this->load($cnpj, $appPath) !== null) {
                // Já tem arquivo; ainda tenta enriquecer quotas/due se cache tiver dados.
                $this->enrichFromLaravelCache($cnpj, $appPath);
                $saved++;

                continue;
            }

            $snapshot = $this->snapshotFromLaravelCache($cnpj);

            if ($snapshot === null) {
                continue;
            }

            if (! in_array($snapshot->status, [
                LicencaSnapshot::STATUS_ATIVO,
                LicencaSnapshot::STATUS_BLOQUEADO,
            ], true)) {
                continue;
            }

            $due = null;
            $mensalidade = Cache::get('erp.licenca.mensalidade.'.$cnpj);
            if (is_array($mensalidade) && filled($mensalidade['due_date'] ?? null)) {
                $due = (string) $mensalidade['due_date'];
            }

            $this->saveFromSnapshot($cnpj, $snapshot, $due, false, $appPath);
            $saved++;
        }

        return $saved;
    }

    /**
     * Rehidrata cache curto a partir dos arquivos (pós cache:clear).
     *
     * @param  list<string>  $cnpjs
     */
    public function rehydrateLaravelCache(array $cnpjs, ?string $appPath = null): int
    {
        $count = 0;

        foreach ($cnpjs as $cnpj) {
            $cnpj = $this->normalizeCnpj((string) $cnpj);
            $auth = $this->load($cnpj, $appPath);
            $snapshot = $this->toSnapshot($auth);

            if ($snapshot === null) {
                continue;
            }

            Cache::put('erp.licenca.remota.'.$cnpj, $snapshot->toArray(), now()->addSeconds(600));
            Cache::put('erp.licenca.remota.grace.'.$cnpj, $snapshot->toArray(), now()->addHours(24));

            if (filled($auth['mensalidade_due_date'] ?? null)) {
                Cache::put('erp.licenca.mensalidade.'.$cnpj, [
                    'due_date' => $auth['mensalidade_due_date'],
                    'description' => null,
                    'amount' => null,
                    'pending' => null,
                ], now()->addHours(12));
            }

            $count++;
        }

        return $count;
    }

    /**
     * Lista CNPJs com arquivo de autorização neste storage.
     *
     * @return list<string>
     */
    public function listCnpjs(?string $appPath = null): array
    {
        $dir = $this->directory($appPath);

        if (! is_dir($dir)) {
            return [];
        }

        $out = [];

        foreach (File::files($dir) as $file) {
            $name = $file->getFilename();

            if (preg_match('/^autorizacao-(\d{14})\.json$/', $name, $m) !== 1) {
                continue;
            }

            $out[] = $m[1];
        }

        return $out;
    }

    /**
     * @param  AuthArray|null  $auth
     */
    public function isWithinOfflineWindow(?array $auth, ?Carbon $now = null): bool
    {
        if ($auth === null) {
            return false;
        }

        $expires = $this->parseDateTime($auth['offline_expires_at'] ?? null);

        if ($expires === null) {
            return false;
        }

        return ($now ?? now())->lte($expires);
    }

    private function enrichFromLaravelCache(string $cnpj, ?string $appPath = null): void
    {
        $auth = $this->load($cnpj, $appPath);

        if ($auth === null) {
            return;
        }

        $snapshot = $this->snapshotFromLaravelCache($cnpj);

        if ($snapshot === null) {
            return;
        }

        $changed = false;

        if ($auth['quantidade_computadores'] === null && $snapshot->quantidadeComputadores !== null) {
            $auth['quantidade_computadores'] = $snapshot->quantidadeComputadores;
            $changed = true;
        }

        if ($auth['quantidade_telefones'] === null && $snapshot->quantidadeTelefones !== null) {
            $auth['quantidade_telefones'] = $snapshot->quantidadeTelefones;
            $changed = true;
        }

        if ($auth['modo_atualizacao'] === null && $snapshot->modoAtualizacao !== null) {
            $auth['modo_atualizacao'] = $snapshot->modoAtualizacao;
            $changed = true;
        }

        $mensalidade = Cache::get('erp.licenca.mensalidade.'.$cnpj);
        if ($auth['mensalidade_due_date'] === null && is_array($mensalidade) && filled($mensalidade['due_date'] ?? null)) {
            $auth['mensalidade_due_date'] = (string) $mensalidade['due_date'];
            $changed = true;
        }

        if ($changed) {
            $this->save($cnpj, $auth, $appPath);
        }
    }

    private function snapshotFromLaravelCache(string $cnpj): ?LicencaSnapshot
    {
        foreach (['erp.licenca.remota.'.$cnpj, 'erp.licenca.remota.grace.'.$cnpj] as $key) {
            $cached = Cache::get($key);

            if (! is_array($cached)) {
                continue;
            }

            $snapshot = LicencaSnapshot::fromArray($cached, true);

            if (in_array($snapshot->status, [
                LicencaSnapshot::STATUS_ATIVO,
                LicencaSnapshot::STATUS_BLOQUEADO,
            ], true)) {
                return $snapshot;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return AuthArray
     */
    private function normalizeAuth(array $data): array
    {
        return [
            'schema_version' => (int) ($data['schema_version'] ?? self::SCHEMA_VERSION),
            'cnpj' => $this->normalizeCnpj((string) ($data['cnpj'] ?? '')),
            'status_operacional' => (string) ($data['status_operacional'] ?? self::STATUS_ATIVO),
            'checked_at' => (string) ($data['checked_at'] ?? now()->toDateTimeString()),
            'offline_expires_at' => (string) ($data['offline_expires_at'] ?? now()->toDateTimeString()),
            'mensalidade_due_date' => filled($data['mensalidade_due_date'] ?? null) ? (string) $data['mensalidade_due_date'] : null,
            'financeiro_bloqueado_em' => filled($data['financeiro_bloqueado_em'] ?? null) ? (string) $data['financeiro_bloqueado_em'] : null,
            'admin_bloqueado_em' => filled($data['admin_bloqueado_em'] ?? null) ? (string) $data['admin_bloqueado_em'] : null,
            'quantidade_computadores' => $this->normalizeQuota($data['quantidade_computadores'] ?? null),
            'quantidade_telefones' => $this->normalizeQuota($data['quantidade_telefones'] ?? null),
            'modo_atualizacao' => LicencaSnapshot::normalizeModoAtualizacao($data['modo_atualizacao'] ?? null),
            'bloquear_atualizacao' => (bool) ($data['bloquear_atualizacao'] ?? false),
            'nome' => filled($data['nome'] ?? null) ? (string) $data['nome'] : null,
            'valido_ate' => filled($data['valido_ate'] ?? null) ? (string) $data['valido_ate'] : null,
            'bootstrap_unproven' => (bool) ($data['bootstrap_unproven'] ?? false),
        ];
    }

    private function parseDateTime(mixed $raw): ?Carbon
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeQuota(mixed $value): ?int
    {
        if ($value === null || $value === '' || strtolower((string) $value) === 'null') {
            return null;
        }

        return max(0, (int) $value);
    }

    private function memoKey(string $cnpj, ?string $appPath): string
    {
        return ($appPath ?? '').'|'.$cnpj;
    }

    private function normalizeCnpj(string $cnpj): string
    {
        return preg_replace('/\D/', '', $cnpj) ?? '';
    }
}
