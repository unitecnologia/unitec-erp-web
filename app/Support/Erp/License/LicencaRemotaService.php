<?php

namespace App\Support\Erp\License;

use App\Support\Erp\ErpContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class LicencaRemotaService
{
    /** @var array<string, LicencaSnapshot> */
    private static array $requestMemo = [];

    /** @var array<string, mixed>|null Último JSON bruto de GET /api/licenca/{cnpj} nesta requisição. */
    private static ?array $lastApiPayload = null;

    /** @var array{http_status: int, url: string, cnpj: string, body: array<string, mixed>|null, error?: string}|null */
    private static ?array $lastApiFetch = null;

    /** @var array{allowed: bool, field: string, detail: string}|null */
    private static ?array $lastAccessDecision = null;

    private ?LicencaAutorizacaoPersistente $persistente = null;

    public function persistente(): LicencaAutorizacaoPersistente
    {
        return $this->persistente ??= app(LicencaAutorizacaoPersistente::class);
    }

    public function isEnabled(): bool
    {
        if (! $this->resolveEnabled()) {
            return false;
        }

        return $this->resolveBaseUrl() !== '';
    }

    public function checkCurrentEmpresa(bool $forceRefresh = false): LicencaSnapshot
    {
        if (! $this->isEnabled()) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_DESABILITADO,
                validoAte: $this->localFallbackDate(),
                mensagem: 'Validação remota desabilitada.',
            );
        }

        $cnpj = $this->currentCnpj();

        if ($cnpj === null) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_SEM_CNPJ,
                mensagem: 'Cadastre o CNPJ da empresa para validar a licença.',
            );
        }

        $snapshot = $this->checkCnpj($cnpj, $forceRefresh);
        $this->hydrateMensalidadeFromCache($cnpj);

        return $snapshot;
    }

    /**
     * Verificação da sessão no login (barra Abrindo o sistema).
     * Prefere autorização local (arquivo/cache/grace) — sem HTTP no caminho quente.
     * Revalidação do portal e mensalidade rodam após a resposta.
     */
    public function validateAtLogin(): LicencaSnapshot
    {
        if (! $this->isEnabled()) {
            $snapshot = new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_DESABILITADO,
                validoAte: $this->localFallbackDate(),
                mensagem: 'Validação remota desabilitada.',
            );
            $this->rememberLoginGate($snapshot);

            return $snapshot;
        }

        $cnpj = $this->currentCnpj();

        if ($cnpj === null) {
            $snapshot = new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_SEM_CNPJ,
                mensagem: 'Cadastre o CNPJ da empresa para validar a licença.',
            );
            $this->rememberLoginGate($snapshot);

            return $snapshot;
        }

        $this->hydrateMensalidadeFromPersistent($cnpj);
        $this->hydrateMensalidadeFromCache($cnpj);

        $local = $this->resolveLocalSnapshot($cnpj);

        if ($local !== null) {
            $snapshot = $this->applyMensalidadeExpiry($local);
            $this->rememberLoginGate($snapshot);
            $this->scheduleRemoteValidation($cnpj);

            if ($this->mensalidadeFromCache($cnpj) === null && $this->loginGateMensalidadeDueDate() === null) {
                $this->scheduleMensalidadeSync($cnpj);
            }

            $decision = $this->resolveAccess($snapshot);
            if (! $decision['allowed']) {
                $this->logBloqueio($decision, $snapshot);
            }

            return $snapshot;
        }

        // Sem autorização local: uma tentativa ao portal; falha → bootstrap 7 dias.
        $snapshot = $this->checkCnpj($cnpj, forceRefresh: false);
        $this->hydrateMensalidadeFromCache($cnpj);
        $snapshot = $this->applyMensalidadeExpiry($snapshot);
        $this->rememberLoginGate($snapshot);

        if ($this->mensalidadeFromCache($cnpj) === null) {
            $this->scheduleMensalidadeSync($cnpj);
        }

        $decision = $this->resolveAccess($snapshot);
        if (! $decision['allowed']) {
            $this->logBloqueio($decision, $snapshot);
        }

        return $snapshot;
    }

    /**
     * Garante gate na sessão sem chamar o portal (menu/SPA).
     * Preferência: gate existente → cache/grace → indisponível (libera o menu).
     */
    public function ensureLoginGateWithoutRemote(): LicencaSnapshot
    {
        $existing = $this->loginGateSnapshot();

        if ($existing !== null) {
            $this->hydrateMensalidadeFromCache($this->currentCnpj());

            if ($this->loginGateMensalidadeDueDate() === null) {
                $this->scheduleMensalidadeSync($this->currentCnpj());
            }

            return $this->applyMensalidadeExpiry($existing);
        }

        if (! $this->isEnabled()) {
            $snapshot = new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_DESABILITADO,
                validoAte: $this->localFallbackDate(),
                mensagem: 'Validação remota desabilitada.',
            );
            $this->rememberLoginGate($snapshot);

            return $snapshot;
        }

        $cnpj = $this->currentCnpj();

        if ($cnpj === null) {
            $snapshot = new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_SEM_CNPJ,
                mensagem: 'Cadastre o CNPJ da empresa para validar a licença.',
            );
            $this->rememberLoginGate($snapshot);

            return $snapshot;
        }

        $local = $this->resolveLocalSnapshot($cnpj);

        if ($local !== null) {
            $this->rememberLoginGate($local);
            $this->hydrateMensalidadeFromCache($cnpj);

            if ($this->loginGateMensalidadeDueDate() === null) {
                $this->scheduleMensalidadeSync($cnpj);
            }

            return $this->applyMensalidadeExpiry($local);
        }

        // Sem cache local: não bloqueia o menu com HTTP. Valida de verdade no login.
        $snapshot = new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_INDISPONIVEL,
            validoAte: $this->localFallbackDate(),
            mensagem: 'Licença será revalidada no próximo login.',
        );
        $this->rememberLoginGate($snapshot);
        $this->hydrateMensalidadeFromCache($cnpj);

        if ($this->loginGateMensalidadeDueDate() === null) {
            $this->scheduleMensalidadeSync($cnpj);
        }

        return $this->applyMensalidadeExpiry($snapshot);
    }

    /**
     * Snapshot local (arquivo/cache/grace/sessão) — nunca HTTP.
     * Usado no PDV/quotas para não travar o caixa se o portal estiver fora.
     */
    public function peekLocalSnapshot(?string $cnpj = null): ?LicencaSnapshot
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) !== 14) {
            return null;
        }

        return $this->resolveLocalSnapshot($cnpj);
    }

    /**
     * Snapshot só de memo/sessão/cache/grace/arquivo — nunca HTTP.
     */
    private function resolveLocalSnapshot(string $cnpj): ?LicencaSnapshot
    {
        $cnpj = $this->normalizeCnpj($cnpj);

        if (strlen($cnpj) !== 14) {
            return null;
        }

        if (isset(self::$requestMemo[$cnpj])) {
            return self::$requestMemo[$cnpj];
        }

        $gateSnapshot = $this->loginGateSnapshot();

        if ($gateSnapshot !== null) {
            self::$requestMemo[$cnpj] = $gateSnapshot;

            return $gateSnapshot;
        }

        $sessionHit = $this->fromSessionFastPath($cnpj);

        if ($sessionHit !== null) {
            self::$requestMemo[$cnpj] = $sessionHit;

            return $sessionHit;
        }

        $cached = Cache::get($this->cacheKey($cnpj));

        if (is_array($cached)) {
            $snapshot = LicencaSnapshot::fromArray($cached, true);
            if ($snapshot->status !== LicencaSnapshot::STATUS_NAO_ENCONTRADO) {
                self::$requestMemo[$cnpj] = $snapshot;
                $this->storeSessionFastPath($cnpj, $snapshot);

                return $snapshot;
            }
        }

        $graceHit = $this->fromGraceFastPath($cnpj);

        if ($graceHit !== null) {
            self::$requestMemo[$cnpj] = $graceHit;
            $this->storeSessionFastPath($cnpj, $graceHit);

            return $graceHit;
        }

        $persistent = $this->persistente()->toSnapshot($this->persistente()->load($cnpj));

        if ($persistent !== null) {
            self::$requestMemo[$cnpj] = $persistent;
            $this->storeSessionFastPath($cnpj, $persistent);

            return $persistent;
        }

        return null;
    }

    /**
     * Resultado da licença gravado no login (vale até logout).
     * Sem chamada à API.
     */
    public function loginGateSnapshot(): ?LicencaSnapshot
    {
        $gate = session($this->loginGateKey());

        if (! is_array($gate)) {
            return null;
        }

        $data = $gate['snapshot'] ?? null;

        return is_array($data) ? LicencaSnapshot::fromArray($data, true) : null;
    }

    public function loginGateIsAllowed(): ?bool
    {
        $gate = session($this->loginGateKey());

        if (! is_array($gate)) {
            return null;
        }

        $snapshot = $this->loginGateSnapshot();

        if ($snapshot !== null) {
            return $this->resolveAccess($snapshot)['allowed'];
        }

        return (bool) ($gate['allowed'] ?? false);
    }

    /**
     * True quando a janela local (vencimento + grace_days da config) já acabou.
     * O vencimento sozinho, dentro dos dias de tolerância, não bloqueia.
     * Não usa valido_ate do portal quando há mensalidade (evita tolerância antiga em cache).
     */
    public function mensalidadeVencida(): bool
    {
        $due = trim((string) ($this->loginGateMensalidadeDueDate() ?? ''));

        // Com vencimento conhecido: só grace_days local. Sem vencimento: fallback valido_ate.
        return LicencaLiberacao::bloqueadoPorData(
            $due !== '' ? $due : null,
            $due !== '' ? null : $this->loginGateSnapshot()?->validoAte,
        );
    }

    /**
     * Se a janela local (vencimento + grace_days) já acabou, força status bloqueado.
     * Durante emergência de comunicação (7 dias), o calendário financeiro não corta.
     * Bloqueio financeiro só é confirmado com portal saudável ou flag já persistida.
     */
    public function applyMensalidadeExpiry(LicencaSnapshot $snapshot): LicencaSnapshot
    {
        if (! $this->isEnabled()) {
            return $snapshot;
        }

        $cnpj = $this->currentCnpj();
        $auth = $cnpj !== null ? $this->persistente()->load($cnpj) : null;

        if ($this->persistente()->hasConfirmedFinanceiroBlock($auth)) {
            $due = $this->loginGateMensalidadeDueDate() ?? ($auth['mensalidade_due_date'] ?? null);

            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_BLOQUEADO,
                validoAte: $due ?: $snapshot->validoAte,
                nome: $snapshot->nome ?? ($auth['nome'] ?? null),
                mensagem: 'Mensalidade vencida. Regularize o pagamento para continuar usando o sistema.',
                bloquearAtualizacao: $snapshot->bloquearAtualizacao,
                quantidadeComputadores: $snapshot->quantidadeComputadores ?? ($auth['quantidade_computadores'] ?? null),
                quantidadeTelefones: $snapshot->quantidadeTelefones ?? ($auth['quantidade_telefones'] ?? null),
                fromCache: $snapshot->fromCache,
                modoAtualizacao: $snapshot->modoAtualizacao ?? ($auth['modo_atualizacao'] ?? null),
            );
        }

        if (! $this->mensalidadeVencida()) {
            return $snapshot;
        }

        if ($snapshot->status === LicencaSnapshot::STATUS_BLOQUEADO) {
            return $snapshot;
        }

        if ($this->shouldDeferFinanceiroForEmergency($snapshot, $auth)) {
            return $snapshot;
        }

        $due = $this->loginGateMensalidadeDueDate();

        if ($cnpj !== null) {
            $this->persistente()->markFinanceiroBloqueado($auth, $cnpj, $due);
        }

        return new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_BLOQUEADO,
            validoAte: $due ?: $snapshot->validoAte,
            nome: $snapshot->nome,
            mensagem: 'Mensalidade vencida. Regularize o pagamento para continuar usando o sistema.',
            bloquearAtualizacao: $snapshot->bloquearAtualizacao,
            quantidadeComputadores: $snapshot->quantidadeComputadores,
            quantidadeTelefones: $snapshot->quantidadeTelefones,
            fromCache: $snapshot->fromCache,
            modoAtualizacao: $snapshot->modoAtualizacao,
        );
    }

    /**
     * Decisão de liberação + campo usado (para diagnóstico na tela de bloqueio).
     *
     * @return array{allowed: bool, field: string, detail: string}
     */
    public function resolveAccess(LicencaSnapshot $snapshot): array
    {
        $cnpj = $this->currentCnpj();
        $auth = $cnpj !== null ? $this->persistente()->load($cnpj) : null;

        if ($this->persistente()->hasConfirmedAdminBlock($auth)) {
            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'admin_bloqueado_api',
                'detail' => 'admin_bloqueado_em='.($auth['admin_bloqueado_em'] ?? 'null'),
            ];
        }

        if ($this->persistente()->hasConfirmedFinanceiroBlock($auth)) {
            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'financeiro_confirmado',
                'detail' => 'financeiro_bloqueado_em='.($auth['financeiro_bloqueado_em'] ?? 'null')
                    .'; mensalidade_due_date='.($auth['mensalidade_due_date'] ?? 'null'),
            ];
        }

        if ($auth !== null && ! $this->persistente()->isWithinOfflineWindow($auth)) {
            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'offline_emergency_expired',
                'detail' => 'offline_expires_at='.($auth['offline_expires_at'] ?? 'null')
                    .'; checked_at='.($auth['checked_at'] ?? 'null'),
            ];
        }

        if ($this->mensalidadeVencida()) {
            $due = (string) ($this->loginGateMensalidadeDueDate() ?? '');
            $liberadoAte = LicencaLiberacao::liberadoAte(
                $due !== '' ? $due : null,
                $due !== '' ? null : $snapshot->validoAte,
            );

            if ($this->shouldDeferFinanceiroForEmergency($snapshot, $auth)) {
                return self::$lastAccessDecision = [
                    'allowed' => true,
                    'field' => 'offline_emergency_overrides_mensalidade_calendar',
                    'detail' => 'liberado_ate='.($liberadoAte?->toDateString() ?? 'null')
                        .'; offline_expires_at='.($auth['offline_expires_at'] ?? 'null')
                        .'; grace_days='.LicencaLiberacao::graceDays(),
                ];
            }

            if ($cnpj !== null) {
                $this->persistente()->markFinanceiroBloqueado($auth, $cnpj, $due !== '' ? $due : null);
            }

            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'financeiro_confirmado',
                'detail' => 'liberado_ate='.($liberadoAte?->toDateString() ?? 'null')
                    .'; mensalidade_due_date='.($due !== '' ? $due : 'null')
                    .'; grace_days='.LicencaLiberacao::graceDays(),
            ];
        }

        if ($snapshot->status === LicencaSnapshot::STATUS_ATIVO) {
            return self::$lastAccessDecision = [
                'allowed' => true,
                'field' => 'status',
                'detail' => 'ativo',
            ];
        }

        if (in_array($snapshot->status, [
            LicencaSnapshot::STATUS_DESABILITADO,
            LicencaSnapshot::STATUS_INDISPONIVEL,
            LicencaSnapshot::STATUS_NAO_ENCONTRADO,
        ], true)) {
            // 404/nao_encontrado legado: não bloqueia sem confirmação administrativa persistida.
            return self::$lastAccessDecision = [
                'allowed' => true,
                'field' => 'status',
                'detail' => $snapshot->status === LicencaSnapshot::STATUS_NAO_ENCONTRADO
                    ? 'nao_encontrado_treated_as_unavailable'
                    : $snapshot->status,
            ];
        }

        if ($snapshot->status === LicencaSnapshot::STATUS_BLOQUEADO) {
            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'admin_bloqueado_api',
                'detail' => 'bloqueado',
            ];
        }

        if ($snapshot->status === LicencaSnapshot::STATUS_SEM_CNPJ) {
            return self::$lastAccessDecision = [
                'allowed' => false,
                'field' => 'sem_cnpj',
                'detail' => 'sem_cnpj',
            ];
        }

        return self::$lastAccessDecision = [
            'allowed' => false,
            'field' => 'status',
            'detail' => $snapshot->status,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastApiPayload(): ?array
    {
        return self::$lastApiPayload;
    }

    /**
     * @return array{http_status: int, url: string, cnpj: string, body: array<string, mixed>|null, error?: string}|null
     */
    public function lastApiFetch(): ?array
    {
        if (self::$lastApiFetch !== null) {
            return self::$lastApiFetch;
        }

        $cnpj = $this->currentCnpj();
        if ($cnpj === null) {
            return null;
        }

        $cached = Cache::get($this->lastFetchCacheKey($cnpj));

        return is_array($cached) ? $cached : null;
    }

    /**
     * @return array{allowed: bool, field: string, detail: string}|null
     */
    public function lastAccessDecision(): ?array
    {
        return self::$lastAccessDecision;
    }

    /**
     * Diagnóstico persistido (sobrevive a redirect/remount da tela de bloqueio).
     *
     * @return array{at: string, http_status: int|null, status: mixed, valido_ate: mixed, vencimento: mixed, decision_field: string, decision_detail: string, body: array<string, mixed>|null}|null
     */
    public function pullPersistedDiagnostico(): ?array
    {
        $data = session()->pull('erp.licenca.last_diagnostico');

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array{allowed: bool, field: string, detail: string}  $decision
     */
    public function persistDiagnostico(array $decision): void
    {
        $fetch = $this->lastApiFetch();
        $body = is_array($fetch['body'] ?? null) ? $fetch['body'] : self::$lastApiPayload;

        $diag = [
            'at' => now()->toDateTimeString(),
            'http_status' => isset($fetch['http_status']) ? (int) $fetch['http_status'] : null,
            'status' => is_array($body) ? ($body['status'] ?? null) : null,
            'valido_ate' => is_array($body) ? ($body['valido_ate'] ?? null) : null,
            'vencimento' => is_array($body) ? ($body['vencimento'] ?? null) : null,
            'decision_field' => (string) ($decision['field'] ?? ''),
            'decision_detail' => (string) ($decision['detail'] ?? ''),
            'body' => $body,
        ];

        session(['erp.licenca.last_diagnostico' => $diag]);

        Log::warning('erp.licenca.verificacao', $diag);

        if (! ($decision['allowed'] ?? true)) {
            $this->logBloqueio($decision);
        }
    }

    /**
     * Preserva autorizações (arquivo) a partir do cache Laravel antes de optimize:clear.
     *
     * @param  list<string>|null  $cnpjs
     */
    public function preserveBeforeOptimizeClear(?array $cnpjs = null, ?string $appPath = null): int
    {
        $cnpjs ??= $this->cnpjsForPreserve($appPath);

        return $this->persistente()->preserveFromCaches($cnpjs, $appPath);
    }

    /**
     * Rehidrata cache curto após cache:clear.
     *
     * @param  list<string>|null  $cnpjs
     */
    public function rehydrateAfterOptimizeClear(?array $cnpjs = null, ?string $appPath = null): int
    {
        $cnpjs ??= $this->cnpjsForPreserve($appPath);
        $fromFiles = $this->persistente()->listCnpjs($appPath);
        $cnpjs = array_values(array_unique([...$cnpjs, ...$fromFiles]));

        return $this->persistente()->rehydrateLaravelCache($cnpjs, $appPath);
    }

    /**
     * @return list<string>
     */
    private function cnpjsForPreserve(?string $appPath = null): array
    {
        $cnpjs = $this->persistente()->listCnpjs($appPath);

        try {
            if (class_exists(\App\Models\Empresa::class)) {
                $rows = \App\Models\Empresa::query()->pluck('cnpj');
                foreach ($rows as $raw) {
                    $n = $this->normalizeCnpj((string) $raw);
                    if (strlen($n) === 14) {
                        $cnpjs[] = $n;
                    }
                }
            }
        } catch (Throwable) {
            // Apply/update pode rodar sem DB pronto.
        }

        $current = $this->currentCnpj();
        if ($current !== null) {
            $cnpjs[] = $current;
        }

        return array_values(array_unique($cnpjs));
    }

    /**
     * Vencimento da próxima mensalidade (pagamento), gravado no login / cache.
     */
    public function loginGateMensalidadeDueDate(): ?string
    {
        $gate = session($this->loginGateKey());

        if (is_array($gate)) {
            $due = trim((string) ($gate['mensalidade_due_date'] ?? ''));

            if ($due !== '') {
                return $due;
            }
        }

        $cached = $this->mensalidadeFromCache($this->currentCnpj());

        return filled($cached['due_date'] ?? null) ? (string) $cached['due_date'] : null;
    }

    /**
     * Data para o KPI do dashboard (sem HTTP): mensalidade em cache, senão valido_ate da última consulta.
     */
    public function lastKnownValidoAte(): ?string
    {
        $this->hydrateMensalidadeFromCache($this->currentCnpj());

        $due = trim((string) ($this->loginGateMensalidadeDueDate() ?? ''));

        if ($due !== '') {
            return $due;
        }

        $cnpj = $this->currentCnpj();

        if ($cnpj === null) {
            return $this->localFallbackDate();
        }

        $cached = Cache::get($this->cacheKey($cnpj));

        if (is_array($cached) && filled($cached['valido_ate'] ?? null)) {
            return (string) $cached['valido_ate'];
        }

        $grace = Cache::get($this->graceKey($cnpj));

        if (is_array($grace) && filled($grace['valido_ate'] ?? null)) {
            return (string) $grace['valido_ate'];
        }

        return $this->localFallbackDate();
    }

    public function loginGateMensalidadeLabel(): ?string
    {
        $gate = session($this->loginGateKey());

        if (is_array($gate)) {
            $label = trim((string) ($gate['mensalidade_description'] ?? ''));

            if ($label !== '') {
                return $label;
            }
        }

        $cached = $this->mensalidadeFromCache($this->currentCnpj());

        return filled($cached['description'] ?? null) ? (string) $cached['description'] : null;
    }

    public function rememberLoginGate(LicencaSnapshot $snapshot): void
    {
        $gate = session($this->loginGateKey());
        $previous = is_array($gate) ? $gate : [];

        // resolveAccess já aplica grace_days local (mesmo com status=ativo do portal).
        $allowed = $this->resolveAccess($snapshot)['allowed'];

        session([
            $this->loginGateKey() => [
                'allowed' => $allowed,
                'status' => $snapshot->status,
                'checked_at' => time(),
                'snapshot' => $snapshot->toArray(),
                // Mantém mensalidade já carregada se existir (até syncMensalidadeNoGate).
                'mensalidade_due_date' => $previous['mensalidade_due_date'] ?? null,
                'mensalidade_description' => $previous['mensalidade_description'] ?? null,
                'mensalidade_amount' => $previous['mensalidade_amount'] ?? null,
                'mensalidade_pending' => $previous['mensalidade_pending'] ?? null,
            ],
        ]);
    }

    public function rememberMensalidadeGate(
        ?string $dueDate,
        ?string $description = null,
        ?string $amount = null,
        ?string $cnpj = null,
        ?bool $pending = null,
    ): void {
        $gate = session($this->loginGateKey());

        if (! is_array($gate)) {
            $gate = [];
        }

        $dueDate = trim((string) $dueDate);
        $gate['mensalidade_due_date'] = $dueDate !== '' ? $dueDate : null;
        $gate['mensalidade_description'] = filled($description) ? trim((string) $description) : ($gate['mensalidade_description'] ?? null);
        $gate['mensalidade_amount'] = filled($amount) ? trim((string) $amount) : ($gate['mensalidade_amount'] ?? null);
        if ($pending !== null) {
            $gate['mensalidade_pending'] = $pending;
        } elseif ($dueDate === '') {
            $gate['mensalidade_pending'] = null;
        }

        session([$this->loginGateKey() => $gate]);

        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) === 14) {
            if ($dueDate !== '') {
                Cache::put($this->mensalidadeCacheKey($cnpj), [
                    'due_date' => $dueDate,
                    'description' => $gate['mensalidade_description'],
                    'amount' => $gate['mensalidade_amount'],
                    'pending' => $gate['mensalidade_pending'] ?? null,
                ], now()->addHours(12));
            } else {
                Cache::forget($this->mensalidadeCacheKey($cnpj));
            }
        }

        // Reavalia bloqueio com a nova data (ex.: mensalidade vencida).
        $current = $this->loginGateSnapshot();
        if ($current !== null) {
            $this->rememberLoginGate($current);
        }
    }

    public function loginGateMensalidadeIsPending(): ?bool
    {
        $gate = session($this->loginGateKey());

        if (! is_array($gate) || ! array_key_exists('mensalidade_pending', $gate)) {
            $cached = $this->mensalidadeFromCache($this->currentCnpj());

            if (is_array($cached) && array_key_exists('pending', $cached)) {
                return $cached['pending'] === null ? null : (bool) $cached['pending'];
            }

            return null;
        }

        return $gate['mensalidade_pending'] === null ? null : (bool) $gate['mensalidade_pending'];
    }

    /**
     * Agenda sync da mensalidade DEPOIS de enviar a resposta HTTP.
     * Não atrasa login nem cliques.
     */
    public function scheduleMensalidadeSync(?string $cnpj = null): void
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) !== 14) {
            return;
        }

        if (session('erp.licenca.mensalidade_sync_scheduled')) {
            return;
        }

        session(['erp.licenca.mensalidade_sync_scheduled' => true]);

        dispatch(function () use ($cnpj): void {
            app(self::class)->syncMensalidadeNoGate($cnpj);
        })->afterResponse();
    }

    public function hydrateMensalidadeFromCache(?string $cnpj = null): void
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));
        $cached = $this->mensalidadeFromCache($cnpj);

        if ($cached === null) {
            return;
        }

        $this->rememberMensalidadeGate(
            $cached['due_date'] ?? null,
            $cached['description'] ?? null,
            $cached['amount'] ?? null,
            $cnpj,
            array_key_exists('pending', $cached) ? (bool) $cached['pending'] : null,
        );
    }

    public function syncMensalidadeNoGate(?string $cnpj = null): void
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) !== 14) {
            return;
        }

        try {
            $info = app(LicencaPortalPagamentoService::class)->proximaMensalidade($cnpj);

            if (! ($info['ok'] ?? false)) {
                return;
            }

            $this->rememberMensalidadeGate(
                $info['due_date'] ?? null,
                $info['description'] ?? null,
                $info['amount'] ?? null,
                $cnpj,
                (bool) ($info['pending'] ?? true),
            );
        } catch (Throwable $e) {
            Log::warning('Não foi possível sincronizar vencimento da mensalidade.', [
                'cnpj' => $cnpj,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{due_date?: string, description?: string, amount?: string}|null
     */
    private function mensalidadeFromCache(?string $cnpj): ?array
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? ''));

        if (strlen($cnpj) !== 14) {
            return null;
        }

        $cached = Cache::get($this->mensalidadeCacheKey($cnpj));

        return is_array($cached) ? $cached : null;
    }

    private function mensalidadeCacheKey(string $cnpj): string
    {
        return 'erp.licenca.mensalidade.'.$cnpj;
    }

    public function forgetLoginGate(): void
    {
        session()->forget([
            $this->loginGateKey(),
            'erp.licenca.mensalidade_sync_scheduled',
            'erp.licenca.mensalidade_sync_tried',
            'erp.licenca.aviso_startup_shown',
            'erp.licenca.remote_validation_scheduled',
        ]);
    }

    /**
     * Aviso de vencimento para o início da sessão (Dashboard).
     *
     * @return array{title: string, body: ?string, level: string}|null
     */
    public function avisoStartup(): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $this->hydrateMensalidadeFromCache($this->currentCnpj());

        $due = trim((string) ($this->loginGateMensalidadeDueDate() ?? ''));

        // Com mensalidade: aviso usa só vencimento + grace_days (ignora valido_ate antigo).
        return LicencaLiberacao::avisoStartup(
            $due !== '' ? $due : null,
            $due !== '' ? null : $this->loginGateSnapshot()?->validoAte,
        );
    }

    public function checkCnpj(string $cnpj, bool $forceRefresh = false): LicencaSnapshot
    {
        $cnpj = $this->normalizeCnpj($cnpj);

        if (strlen($cnpj) !== 14) {
            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_SEM_CNPJ,
                mensagem: 'CNPJ inválido para validação de licença.',
            );
        }

        if (! $forceRefresh && isset(self::$requestMemo[$cnpj])) {
            return self::$requestMemo[$cnpj];
        }

        if ($forceRefresh) {
            $this->forgetCache($cnpj);
            unset(self::$requestMemo[$cnpj]);
        }

        if (! $forceRefresh) {
            // Preferência: gate do login (sem HTTP, sem TTL curto).
            $gateSnapshot = $this->loginGateSnapshot();

            if ($gateSnapshot !== null) {
                self::$requestMemo[$cnpj] = $gateSnapshot;

                return $gateSnapshot;
            }

            $sessionHit = $this->fromSessionFastPath($cnpj);

            if ($sessionHit !== null) {
                self::$requestMemo[$cnpj] = $sessionHit;

                return $sessionHit;
            }

            $cached = Cache::get($this->cacheKey($cnpj));

            if (is_array($cached)) {
                $snapshot = LicencaSnapshot::fromArray($cached, true);
                if ($snapshot->status !== LicencaSnapshot::STATUS_NAO_ENCONTRADO) {
                    self::$requestMemo[$cnpj] = $snapshot;
                    $this->storeSessionFastPath($cnpj, $snapshot);

                    return $snapshot;
                }
            }

            // Grace estática (sem refresh em background — só no login/botão).
            $graceHit = $this->fromGraceFastPath($cnpj);

            if ($graceHit !== null) {
                self::$requestMemo[$cnpj] = $graceHit;
                $this->storeSessionFastPath($cnpj, $graceHit);

                return $graceHit;
            }

            $persistent = $this->persistente()->toSnapshot($this->persistente()->load($cnpj));

            if ($persistent !== null) {
                self::$requestMemo[$cnpj] = $persistent;
                $this->storeSessionFastPath($cnpj, $persistent);

                return $persistent;
            }
        }

        try {
            $snapshot = $this->fetchFromApi($cnpj);
            $ttl = $this->cacheTtlSeconds($snapshot);
            Cache::put($this->cacheKey($cnpj), $snapshot->toArray(), now()->addSeconds($ttl));
            $this->rememberGrace($cnpj, $snapshot);
            $this->storeSessionFastPath($cnpj, $snapshot);
            $this->persistAuthorizationFromApi($cnpj, $snapshot);
            self::$requestMemo[$cnpj] = $snapshot;

            return $snapshot;
        } catch (Throwable $e) {
            $baseUrl = $this->resolveBaseUrl();
            $this->rememberApiFetch(
                $cnpj,
                $baseUrl.'/api/licenca/'.$cnpj,
                0,
                self::$lastApiPayload,
                $e->getMessage(),
            );

            Log::warning('Licença remota indisponível.', [
                'cnpj' => $cnpj,
                'message' => $e->getMessage(),
            ]);

            $snapshot = $this->graceOrUnavailable($cnpj, $e->getMessage());
            self::$requestMemo[$cnpj] = $snapshot;

            return $snapshot;
        }
    }

    public function forgetCurrentEmpresaCache(): void
    {
        $cnpj = $this->currentCnpj();

        if ($cnpj !== null) {
            $this->forgetCache($cnpj);
            unset(self::$requestMemo[$cnpj]);
            session()->forget($this->sessionKey($cnpj));
        }

        $this->forgetLoginGate();
    }

    public function currentCnpj(): ?string
    {
        $cnpj = $this->normalizeCnpj((string) (ErpContext::currentEmpresa()?->cnpj ?? ''));

        return strlen($cnpj) === 14 ? $cnpj : null;
    }

    private function fetchFromApi(string $cnpj): LicencaSnapshot
    {
        $baseUrl = $this->resolveBaseUrl();
        $timeout = $this->resolveTimeout();
        $url = $baseUrl.'/api/licenca/'.$cnpj;

        $response = LicencaHttpClient::make()
            ->timeout($timeout)
            ->connectTimeout(min(3, $timeout))
            ->acceptJson()
            ->get($url);

        $httpStatus = $response->status();
        /** @var array<string, mixed>|null $payload */
        $payload = $response->json();
        $payload = is_array($payload) ? $payload : null;

        $this->rememberApiFetch($cnpj, $url, $httpStatus, $payload);

        // 404 genérico (manutenção/proxy) = indisponibilidade, nunca bloqueio automático.
        if ($httpStatus === 404) {
            throw new \RuntimeException('HTTP 404 ao consultar licença (tratado como indisponibilidade).');
        }

        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$httpStatus.' ao consultar licença.');
        }

        if (! is_array($payload)) {
            throw new \RuntimeException('Resposta de licença inválida.');
        }

        self::$lastApiPayload = $payload;

        $status = strtolower(trim((string) ($payload['status'] ?? '')));
        // status=ativo do portal não ignora a janela local (vencimento + grace_days).
        // Só força bloqueio por flag quando o status não veio como ativo.
        $bloqueado = filter_var($payload['bloqueado'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($bloqueado && $status !== LicencaSnapshot::STATUS_ATIVO) {
            $status = LicencaSnapshot::STATUS_BLOQUEADO;
        }

        if (! in_array($status, [LicencaSnapshot::STATUS_ATIVO, LicencaSnapshot::STATUS_BLOQUEADO], true)) {
            throw new \RuntimeException('Status de licença desconhecido: '.$status);
        }

        $validoAte = $this->normalizeValidoAte($payload['valido_ate'] ?? null);
        $vencimento = $this->normalizeValidoAte($payload['vencimento'] ?? null);

        // Alinha KPI local ao vencimento do portal sem reavaliar o gate (evita snapshot antigo).
        if ($vencimento !== null && (
            $status === LicencaSnapshot::STATUS_ATIVO
            || trim((string) ($this->loginGateMensalidadeDueDate() ?? '')) === ''
        )) {
            $this->storeMensalidadeDueOnly($cnpj, $vencimento);
        }

        Log::warning('erp.licenca.api_resposta', [
            'cnpj' => $cnpj,
            'http_status' => $httpStatus,
            'status' => $payload['status'] ?? null,
            'valido_ate' => $payload['valido_ate'] ?? null,
            'vencimento' => $payload['vencimento'] ?? null,
            'url' => $url,
        ]);

        return new LicencaSnapshot(
            status: $status,
            validoAte: $validoAte,
            nome: filled($payload['nome'] ?? null) ? trim((string) $payload['nome']) : null,
            bloquearAtualizacao: filter_var($payload['bloquear_atualizacao'] ?? false, FILTER_VALIDATE_BOOLEAN),
            quantidadeComputadores: $this->normalizeQuota($payload['quantidade_computadores'] ?? null),
            quantidadeTelefones: $this->normalizeQuota($payload['quantidade_telefones'] ?? null),
            modoAtualizacao: LicencaSnapshot::normalizeModoAtualizacao($payload['modo_atualizacao'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function rememberApiFetch(string $cnpj, string $url, int $httpStatus, ?array $body, ?string $error = null): void
    {
        $fetch = [
            'http_status' => $httpStatus,
            'url' => $url,
            'cnpj' => $cnpj,
            'body' => $body,
            'at' => now()->toDateTimeString(),
        ];

        if ($error !== null) {
            $fetch['error'] = $error;
        }

        self::$lastApiFetch = $fetch;
        self::$lastApiPayload = $body;
        Cache::put($this->lastFetchCacheKey($cnpj), $fetch, now()->addHours(6));
    }

    private function lastFetchCacheKey(string $cnpj): string
    {
        return 'erp.licenca.last_fetch.'.$cnpj;
    }

    /**
     * Atualiza só a data de mensalidade (sessão + cache), sem regravar o snapshot do gate.
     */
    private function storeMensalidadeDueOnly(string $cnpj, string $dueDate): void
    {
        $gate = session($this->loginGateKey());
        if (! is_array($gate)) {
            $gate = [];
        }

        $gate['mensalidade_due_date'] = $dueDate;
        session([$this->loginGateKey() => $gate]);

        Cache::put($this->mensalidadeCacheKey($cnpj), [
            'due_date' => $dueDate,
            'description' => $gate['mensalidade_description'] ?? null,
            'amount' => $gate['mensalidade_amount'] ?? null,
            'pending' => $gate['mensalidade_pending'] ?? null,
        ], now()->addHours(12));
    }

    private function normalizeValidoAte(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '' || strtolower($raw) === 'null') {
            return null;
        }

        return $raw;
    }

    private function normalizeQuota(mixed $value): ?int
    {
        if ($value === null || $value === '' || strtolower((string) $value) === 'null') {
            return null;
        }

        return max(0, (int) $value);
    }

    private function cacheTtlSeconds(LicencaSnapshot $snapshot): int
    {
        $base = max(60, (int) config('unitec.licenca_api.cache_seconds', 300));

        return match ($snapshot->status) {
            LicencaSnapshot::STATUS_ATIVO => max($base, 600),
            LicencaSnapshot::STATUS_BLOQUEADO,
            LicencaSnapshot::STATUS_NAO_ENCONTRADO => min(60, $base),
            default => $base,
        };
    }

    private function loginGateKey(): string
    {
        return 'erp.licenca.login_gate';
    }

    private function fromSessionFastPath(string $cnpj): ?LicencaSnapshot
    {
        $payload = session($this->sessionKey($cnpj));

        if (! is_array($payload)) {
            return null;
        }

        $until = (int) ($payload['until'] ?? 0);

        if ($until < time()) {
            session()->forget($this->sessionKey($cnpj));

            return null;
        }

        $data = $payload['snapshot'] ?? null;

        return is_array($data) ? LicencaSnapshot::fromArray($data, true) : null;
    }

    private function storeSessionFastPath(string $cnpj, LicencaSnapshot $snapshot): void
    {
        // Cache auxiliar (telas de licença). O gate do login é o que libera o painel.
        $ttl = $snapshot->status === LicencaSnapshot::STATUS_ATIVO
            ? 86400
            : 300;

        session([
            $this->sessionKey($cnpj) => [
                'until' => time() + $ttl,
                'snapshot' => $snapshot->toArray(),
            ],
        ]);
    }

    private function fromGraceFastPath(string $cnpj): ?LicencaSnapshot
    {
        $grace = Cache::get($this->graceKey($cnpj));

        if (! is_array($grace)) {
            return null;
        }

        $snapshot = LicencaSnapshot::fromArray($grace, true);

        if ($snapshot->status === LicencaSnapshot::STATUS_ATIVO) {
            if ($this->persistente()->load($cnpj) === null) {
                $mensalidade = $this->mensalidadeFromCache($cnpj);
                $this->persistente()->saveFromSnapshot(
                    $cnpj,
                    $snapshot,
                    is_array($mensalidade) ? ($mensalidade['due_date'] ?? null) : null,
                    false,
                    null,
                    false,
                    false,
                );
            }

            return new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_ATIVO,
                validoAte: $snapshot->validoAte,
                nome: $snapshot->nome,
                mensagem: 'Usando última validação (sem esperar API).',
                bloquearAtualizacao: $snapshot->bloquearAtualizacao,
                quantidadeComputadores: $snapshot->quantidadeComputadores,
                quantidadeTelefones: $snapshot->quantidadeTelefones,
                fromCache: true,
                modoAtualizacao: $snapshot->modoAtualizacao,
            );
        }

        if ($snapshot->status === LicencaSnapshot::STATUS_BLOQUEADO) {
            if ($this->persistente()->load($cnpj) === null) {
                $this->persistente()->saveFromSnapshot($cnpj, $snapshot, null, false, null, false, false);
            }

            return $snapshot;
        }

        // nao_encontrado legado: ignora (404 não bloqueia).
        return null;
    }

    private function graceOrUnavailable(string $cnpj, string $reason): LicencaSnapshot
    {
        $auth = $this->persistente()->load($cnpj);
        $persistent = $this->persistente()->toSnapshot($auth);

        if ($persistent !== null) {
            return new LicencaSnapshot(
                status: $persistent->status,
                validoAte: $persistent->validoAte,
                nome: $persistent->nome,
                mensagem: $persistent->status === LicencaSnapshot::STATUS_ATIVO
                    ? 'Usando autorização local (API indisponível).'
                    : ($persistent->mensagem ?? 'Licença bloqueada (autorização local).'),
                bloquearAtualizacao: $persistent->bloquearAtualizacao,
                quantidadeComputadores: $persistent->quantidadeComputadores,
                quantidadeTelefones: $persistent->quantidadeTelefones,
                fromCache: true,
                modoAtualizacao: $persistent->modoAtualizacao,
            );
        }

        $grace = Cache::get($this->graceKey($cnpj));

        if (is_array($grace)) {
            $snapshot = LicencaSnapshot::fromArray($grace, true);

            if ($snapshot->status === LicencaSnapshot::STATUS_ATIVO) {
                $this->persistente()->saveFromSnapshot(
                    $cnpj,
                    $snapshot,
                    is_array($this->mensalidadeFromCache($cnpj)) ? ($this->mensalidadeFromCache($cnpj)['due_date'] ?? null) : null,
                );

                return new LicencaSnapshot(
                    status: LicencaSnapshot::STATUS_ATIVO,
                    validoAte: $snapshot->validoAte,
                    nome: $snapshot->nome,
                    mensagem: 'Usando última validação (API indisponível).',
                    bloquearAtualizacao: $snapshot->bloquearAtualizacao,
                    quantidadeComputadores: $snapshot->quantidadeComputadores,
                    quantidadeTelefones: $snapshot->quantidadeTelefones,
                    fromCache: true,
                    modoAtualizacao: $snapshot->modoAtualizacao,
                );
            }

            if ($snapshot->status === LicencaSnapshot::STATUS_BLOQUEADO) {
                $this->persistente()->saveFromSnapshot($cnpj, $snapshot);

                return new LicencaSnapshot(
                    status: LicencaSnapshot::STATUS_BLOQUEADO,
                    validoAte: $snapshot->validoAte,
                    nome: $snapshot->nome,
                    mensagem: $snapshot->mensagem ?? 'Licença bloqueada (última consulta).',
                    bloquearAtualizacao: $snapshot->bloquearAtualizacao,
                    quantidadeComputadores: $snapshot->quantidadeComputadores,
                    quantidadeTelefones: $snapshot->quantidadeTelefones,
                    fromCache: true,
                    modoAtualizacao: $snapshot->modoAtualizacao,
                );
            }
        }

        // Transição: sem cache/arquivo e portal fora → 7 dias temporários.
        $boot = $this->persistente()->bootstrapUnproven($cnpj);
        $bootSnap = $this->persistente()->toSnapshot($boot);

        if ($bootSnap !== null) {
            return $bootSnap;
        }

        return new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_INDISPONIVEL,
            validoAte: $this->localFallbackDate(),
            mensagem: 'Não foi possível validar a licença agora: '.$reason,
        );
    }

    private function rememberGrace(string $cnpj, LicencaSnapshot $snapshot): void
    {
        if ($snapshot->status === LicencaSnapshot::STATUS_NAO_ENCONTRADO) {
            return;
        }

        $hours = max(1, (int) config('unitec.licenca_api.grace_hours', 24));

        Cache::put($this->graceKey($cnpj), $snapshot->toArray(), now()->addHours($hours));
    }

    private function persistAuthorizationFromApi(string $cnpj, LicencaSnapshot $snapshot): void
    {
        $due = null;
        $mensalidade = $this->mensalidadeFromCache($cnpj);
        if (is_array($mensalidade) && filled($mensalidade['due_date'] ?? null)) {
            $due = (string) $mensalidade['due_date'];
        }
        $due ??= $this->loginGateMensalidadeDueDate();

        $clearFinanceiro = $snapshot->status === LicencaSnapshot::STATUS_ATIVO;

        $this->persistente()->saveFromSnapshot(
            $cnpj,
            $snapshot,
            $due,
            false,
            null,
            $clearFinanceiro,
            true,
        );
    }

    /**
     * Revalidação pós-login/menu — não segura a UI.
     */
    public function scheduleRemoteValidation(?string $cnpj = null): void
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) !== 14) {
            return;
        }

        if (session('erp.licenca.remote_validation_scheduled')) {
            return;
        }

        session(['erp.licenca.remote_validation_scheduled' => true]);

        dispatch(function () use ($cnpj): void {
            try {
                $service = app(self::class);
                $snapshot = $service->checkCnpj($cnpj, forceRefresh: true);
                $service->hydrateMensalidadeFromCache($cnpj);
                $snapshot = $service->applyMensalidadeExpiry($snapshot);
                $service->rememberLoginGate($snapshot);
                $decision = $service->resolveAccess($snapshot);
                if (! $decision['allowed']) {
                    $service->logBloqueio($decision, $snapshot);
                }
            } catch (Throwable $e) {
                Log::warning('erp.licenca.remote_validation_failed', [
                    'cnpj' => $cnpj,
                    'message' => $e->getMessage(),
                ]);
            }
        })->afterResponse();
    }

    public function hydrateMensalidadeFromPersistent(?string $cnpj = null): void
    {
        $cnpj = $this->normalizeCnpj((string) ($cnpj ?? $this->currentCnpj() ?? ''));

        if (strlen($cnpj) !== 14) {
            return;
        }

        $auth = $this->persistente()->load($cnpj);

        if ($auth === null || ! filled($auth['mensalidade_due_date'] ?? null)) {
            return;
        }

        if ($this->loginGateMensalidadeDueDate() !== null) {
            return;
        }

        $this->rememberMensalidadeGate(
            $auth['mensalidade_due_date'],
            null,
            null,
            $cnpj,
            null,
        );
    }

    /**
     * @param  array<string, mixed>|null  $auth
     */
    private function shouldDeferFinanceiroForEmergency(LicencaSnapshot $snapshot, ?array $auth): bool
    {
        if ($this->persistente()->hasConfirmedFinanceiroBlock($auth)) {
            return false;
        }

        if (! $this->persistente()->isEmergencyValid($auth)) {
            return false;
        }

        // Portal respondeu com prova fresca ativo: não adia — confirma financeiro se due estourou.
        if (! $snapshot->fromCache && $snapshot->status === LicencaSnapshot::STATUS_ATIVO) {
            return false;
        }

        return $snapshot->fromCache
            || $snapshot->status === LicencaSnapshot::STATUS_INDISPONIVEL
            || $snapshot->status === LicencaSnapshot::STATUS_NAO_ENCONTRADO;
    }

    /**
     * @param  array{allowed: bool, field: string, detail: string}  $decision
     */
    public function logBloqueio(array $decision, ?LicencaSnapshot $snapshot = null): void
    {
        $cnpj = $this->currentCnpj();
        $auth = $cnpj !== null ? $this->persistente()->load($cnpj) : null;
        $fetch = $this->lastApiFetch();

        Log::warning('erp.licenca.bloqueio', [
            'cnpj' => $cnpj,
            'at' => now()->toDateTimeString(),
            'decision_field' => (string) ($decision['field'] ?? ''),
            'decision_detail' => (string) ($decision['detail'] ?? ''),
            'snapshot_status' => $snapshot?->status,
            'http_status' => isset($fetch['http_status']) ? (int) $fetch['http_status'] : null,
            'offline_expires_at' => $auth['offline_expires_at'] ?? null,
            'financeiro_bloqueado_em' => $auth['financeiro_bloqueado_em'] ?? null,
            'admin_bloqueado_em' => $auth['admin_bloqueado_em'] ?? null,
            'bootstrap_unproven' => (bool) ($auth['bootstrap_unproven'] ?? false),
            'from_persistent' => $auth !== null,
        ]);
    }

    private function forgetCache(string $cnpj): void
    {
        Cache::forget($this->cacheKey($cnpj));
        session()->forget($this->sessionKey($cnpj));
    }

    private function cacheKey(string $cnpj): string
    {
        return 'erp.licenca.remota.'.$cnpj;
    }

    private function graceKey(string $cnpj): string
    {
        return 'erp.licenca.remota.grace.'.$cnpj;
    }

    private function sessionKey(string $cnpj): string
    {
        return 'erp.licenca.session.'.$cnpj;
    }

    private function resolveEnabled(): bool
    {
        $enabled = config('unitec.licenca_api.enabled', true);

        if (is_string($enabled)) {
            $enabled = filter_var($enabled, FILTER_VALIDATE_BOOL);
        }

        return (bool) $enabled;
    }

    private function resolveBaseUrl(): string
    {
        // Portal Unitec é nativo (config) — não grava mais URL na tabela empresas (row size).
        return rtrim(trim((string) config('unitec.licenca_api.base_url', 'https://unitecnologiasc.digital')), '/');
    }

    private function resolveTimeout(): int
    {
        // Timeout fixo (config) — não há mais parâmetro por empresa na tela.
        return max(2, min(30, (int) config('unitec.licenca_api.timeout', 8)));
    }

    private function normalizeCnpj(string $cnpj): string
    {
        return preg_replace('/\D/', '', $cnpj) ?? '';
    }

    private function localFallbackDate(): ?string
    {
        $raw = trim((string) config('unitec.licenca', ''));

        if ($raw === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::createFromFormat('d/m/Y', $raw)->toDateString();
        } catch (Throwable) {
            try {
                return \Carbon\Carbon::parse($raw)->toDateString();
            } catch (Throwable) {
                return null;
            }
        }
    }
}
