<?php

namespace App\Support\Erp\Backup;

use App\Models\Empresa;
use App\Support\Erp\ErpSystemConfig;
use App\Support\Erp\License\LicencaHttpClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class PortalBkpFileUploader
{
    public const COMPRESSION_GZIP = 'gzip';

    private const GZIP_LEVEL = 6;

    private const CHUNK_BYTES = 1024 * 1024;

    /** Nova tentativa de compactação após falta de espaço ou erro de E/S. */
    private const COMPRESS_RETRY_SECONDS = 900;

    private const MAX_NAME_LEN = 180;

    /** Esperas entre tentativas (segundos), após a primeira. */
    private const RETRY_DELAYS = [30, 120, 300];

    /** Bem acima de um ciclo de envio (orçamento + uma parte + finalização): "uploading" mais antigo é processo morto. */
    private const UPLOADING_STALE_SECONDS = 600;

    /**
     * Tempo de envio por execução do agendador (que encerra a rodada em 10 min); o restante continua
     * no ciclo seguinte pelo nextOffset do portal.
     */
    public const RUN_BUDGET_SECONDS = 180;

    /** Novas sessões (novo UUID) para o mesmo backup antes de desistir. */
    private const MAX_RENEWALS = 3;

    public function __construct(
        private readonly PortalBkpUploadStore $store,
    ) {}

    /**
     * Registra envios (um por CNPJ) para o arquivo finalizado pelo gerador e tenta enviar os devidos.
     *
     * @return array{ok: bool, queued: int, confirmed: int, failed: int, message: string}
     */
    public function enqueueAndAttempt(string $absolutePath, ?string $generatedAtUtc = null): array
    {
        $queued = $this->registerForBackup($absolutePath, $generatedAtUtc);

        if ($queued === 0) {
            $ui = $this->store->uiStatus();

            return [
                'ok' => false,
                'queued' => 0,
                'confirmed' => 0,
                'failed' => 0,
                'message' => $ui['detail'] !== '' ? $ui['detail'] : 'Envio ao portal não enfileirado.',
            ];
        }

        return $this->attemptDueJobs();
    }

    /**
     * Cria jobs com UUID estável para o .sql.gz do backup. Não lê o arquivo: compactação, tamanho e
     * SHA-256 ficam para prepareCompressedJobs() em segundo plano. Cancela pendências anteriores.
     */
    public function registerForBackup(string $absolutePath, ?string $generatedAtUtc = null): int
    {
        ErpSystemConfig::ensurePortalBkpToken();
        $token = ErpSystemConfig::portalBkpToken();

        if ($token === '') {
            $this->store->setSummary([
                'portal_status' => 'skipped',
                'portal_message' => 'Token do portal não configurado; arquivo não enviado.',
            ]);

            return 0;
        }

        $path = $this->normalizePath($absolutePath);
        $name = basename($path).'.gz';

        // Backup ausente, vazio ou incompleto nunca substitui o envio pendente de um backup válido.
        $check = is_file($path) && is_readable($path)
            ? app(DatabaseBackupService::class)->validateDumpFile($path)
            : ['ok' => false, 'message' => 'arquivo ausente ou sem leitura'];

        if (! $check['ok'] || ! $this->isValidFileName($name)) {
            $reason = $check['ok'] ? 'nome de arquivo inválido' : $check['message'];
            Log::warning('Backup não registrado para envio ao portal.', ['path' => $path, 'motivo' => $reason]);

            return 0;
        }

        $generatedAt = $generatedAtUtc ?: gmdate('Y-m-d\TH:i:s.v\Z');
        $now = gmdate('c');
        $newJobs = [];

        foreach (Empresa::query()->orderBy('id')->get() as $empresa) {
            $cnpj = preg_replace('/\D/', '', (string) ($empresa->cnpj ?? '')) ?: '';

            if (strlen($cnpj) !== 14) {
                continue;
            }

            $newJobs[] = [
                'upload_id' => (string) Str::uuid(),
                'cnpj' => $cnpj,
                'path' => '',
                'source_path' => $path,
                'compression' => self::COMPRESSION_GZIP,
                'file_name' => $name,
                'sha256' => '',
                'size_bytes' => 0,
                'generated_at' => $generatedAt,
                'status' => PortalBkpUploadStore::STATUS_PENDING,
                'attempts' => 0,
                'next_retry_at' => null,
                'last_http' => null,
                'last_code' => null,
                'last_message' => 'Aguardando compactação para envio ao portal.',
                'confirmed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($newJobs === []) {
            $this->store->setSummary([
                'portal_status' => 'skipped',
                'portal_message' => 'Nenhuma empresa com CNPJ válido para envio do arquivo.',
                'file_name' => $name,
            ]);

            return 0;
        }

        $jobs = $this->store->mutate(function (array &$jobs, array &$summary) use ($newJobs, $now, $name): array {
            // Abandona envios ativos de cópias anteriores (portal mantém só a mais recente). Envio com
            // sessão aberta no portal continua: abandoná-lo bloquearia o cliente (UPLOAD_IN_PROGRESS).
            foreach ($jobs as $i => $job) {
                if (! in_array($job['status'], [PortalBkpUploadStore::STATUS_PENDING, PortalBkpUploadStore::STATUS_UPLOADING], true)
                    || $job['remote_started']) {
                    continue;
                }

                $jobs[$i]['status'] = PortalBkpUploadStore::STATUS_FAILED;
                $jobs[$i]['last_code'] = 'SUPERSEDED_LOCAL';
                $jobs[$i]['last_message'] = 'Substituído por backup local mais recente.';
                $jobs[$i]['updated_at'] = $now;
                $jobs[$i]['next_retry_at'] = null;
            }

            array_push($jobs, ...$newJobs);
            $summary = [
                'portal_message' => 'Backup local concluído; compactação e envio pendentes em segundo plano.',
                'file_name' => $name,
            ];

            return $jobs;
        });

        $this->cleanupCompressedTemps($jobs);

        return count($newJobs);
    }

    /**
     * Compacta (GZIP nível 6, streaming) os .sql dos jobs pendentes ainda sem .sql.gz.
     * Roda só no comando agendado; um .sql.gz já pronto é reaproveitado nas tentativas seguintes.
     *
     * @return array{compressed: int, failed: int}
     */
    public function prepareCompressedJobs(): array
    {
        $nowTs = time();
        $groups = [];

        foreach ($this->store->read()['jobs'] as $job) {
            if (($job['compression'] ?? '') !== self::COMPRESSION_GZIP
                || ($job['status'] ?? '') !== PortalBkpUploadStore::STATUS_PENDING
                || ($job['path'] ?? '') !== '') {
                continue;
            }

            $next = $job['next_retry_at'] ?? null;
            if (is_string($next) && $next !== '' && strtotime($next) > $nowTs) {
                continue;
            }

            $groups[(string) $job['source_path']][] = (string) $job['upload_id'];
        }

        $compressed = 0;
        $failed = 0;

        foreach ($groups as $source => $uploadIds) {
            try {
                $result = $this->compressSource($source);
            } catch (Throwable $e) {
                report($e);
                $result = ['ok' => false, 'permanent' => false, 'code' => 'GZIP_FAILED', 'message' => 'Falha ao compactar o backup: '.$e->getMessage()];
            }

            $result['ok'] ? $compressed++ : $failed++;

            // Aplica sob bloqueio só nos jobs ainda pendentes: um backup novo pode tê-los substituído.
            $applied = $this->store->mutate(function (array &$jobs) use ($uploadIds, $result): int {
                $applied = 0;

                foreach ($jobs as $i => $job) {
                    if (! in_array($job['upload_id'], $uploadIds, true) || $job['status'] !== PortalBkpUploadStore::STATUS_PENDING) {
                        continue;
                    }

                    $jobs[$i] = $this->applyCompressionResult($job, $result);
                    $applied++;
                }

                return $applied;
            });

            if ($result['ok'] && $applied === 0) {
                @unlink($result['path']);
            }

            if (! $result['ok']) {
                Log::warning('Compactação do backup para o portal falhou.', [
                    'source' => $source,
                    'code' => $result['code'],
                    'message' => $result['message'],
                ]);
            }
        }

        $this->cleanupCompressedTemps($this->store->read()['jobs']);

        return ['compressed' => $compressed, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function applyCompressionResult(array $job, array $result): array
    {
        $job['updated_at'] = gmdate('c');

        if ($result['ok']) {
            $job['path'] = $result['path'];
            $job['sha256'] = $result['sha256'];
            $job['size_bytes'] = $result['size'];
            $job['file_mtime'] = $result['mtime'];
            $job['next_offset'] = 0;
            $job['next_retry_at'] = null;
            $job['last_code'] = 'GZIP_OK';
            $job['last_message'] = 'Backup compactado ('.$this->formatMb($result['size']).' de '
                .$this->formatMb($result['source_size']).'); aguardando envio ao portal.';

            if ($result['size'] > PortalBkpResumableTransport::MAX_BYTES) {
                $job['status'] = PortalBkpUploadStore::STATUS_FAILED;
                $job['last_code'] = 'INVALID_SIZE';
                $job['last_message'] = 'Backup compactado ('.$this->formatMb($result['size']).') excede o limite de 2 GiB do portal; backup local preservado.';
            }
        } elseif ($result['permanent']) {
            $job['status'] = PortalBkpUploadStore::STATUS_FAILED;
            $job['next_retry_at'] = null;
            $job['last_code'] = $result['code'];
            $job['last_message'] = $result['message'];
        } else {
            $job['next_retry_at'] = gmdate('c', time() + self::COMPRESS_RETRY_SECONDS);
            $job['last_code'] = $result['code'];
            $job['last_message'] = mb_substr($result['message'].' Nova tentativa em ~'.intdiv(self::COMPRESS_RETRY_SECONDS, 60).' min.', 0, 500);
        }

        return $job;
    }

    /**
     * Gera {sql}.gz ao lado do .sql via {sql}.gz.{hex}.part, confere o conteúdo descompactado contra
     * o original e só então renomeia. O .sql nunca é alterado.
     *
     * @return array{ok: true, path: string, size: int, mtime: int, sha256: string, source_size: int}|array{ok: false, permanent: bool, code: string, message: string}
     */
    private function compressSource(string $source): array
    {
        $source = $this->normalizePath($source);
        $target = $source.'.gz';

        // Só a compactação agendada (sem sobreposição) gera estes .part: sobras são de execução interrompida.
        $dir = dirname($source);
        $partPattern = '/^'.preg_quote(basename($target), '/').'\.(?:[0-9a-f]{8}\.)?part$/';
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match($partPattern, $name) === 1) {
                @unlink($dir.DIRECTORY_SEPARATOR.$name);
            }
        }

        if (! is_file($source) || ! is_readable($source)) {
            return ['ok' => false, 'permanent' => true, 'code' => 'FILE_GONE', 'message' => 'Backup local removido antes da compactação.'];
        }

        clearstatcache(true, $source);
        $sourceSize = (int) filesize($source);
        $part = $target.'.'.bin2hex(random_bytes(4)).'.part';

        // GZIP de dump SQL fica perto de 15%; 25% + 64 MB dá folga sem bloquear à toa.
        $needed = intdiv($sourceSize, 4) + 64 * 1024 * 1024;
        $free = @disk_free_space(dirname($source));
        if ($free !== false && $free < $needed) {
            return [
                'ok' => false,
                'permanent' => false,
                'code' => 'GZIP_NO_SPACE',
                'message' => 'Espaço insuficiente para compactar o backup (livre '.$this->formatMb((int) $free)
                    .', necessário cerca de '.$this->formatMb($needed).').',
            ];
        }

        $in = @fopen($source, 'rb');
        $out = $in !== false ? @gzopen($part, 'wb'.self::GZIP_LEVEL) : false;

        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            @unlink($part);

            return ['ok' => false, 'permanent' => false, 'code' => 'GZIP_FAILED', 'message' => 'Não foi possível abrir os arquivos para compactação.'];
        }

        $sourceHash = hash_init('sha256');
        $ok = true;

        while (! feof($in)) {
            $buf = fread($in, self::CHUNK_BYTES);
            if ($buf === false) {
                $ok = false;
                break;
            }
            if ($buf === '') {
                continue;
            }
            hash_update($sourceHash, $buf);
            if (gzwrite($out, $buf) !== strlen($buf)) {
                $ok = false;
                break;
            }
        }

        fclose($in);
        $ok = gzclose($out) && $ok;

        if (! $ok) {
            @unlink($part);

            return ['ok' => false, 'permanent' => false, 'code' => 'GZIP_FAILED', 'message' => 'Falha de leitura/gravação durante a compactação.'];
        }

        $gz = @gzopen($part, 'rb');
        $checkHash = hash_init('sha256');
        if ($gz !== false) {
            while (! gzeof($gz)) {
                $chunk = gzread($gz, self::CHUNK_BYTES);
                if ($chunk === false) {
                    break;
                }
                hash_update($checkHash, $chunk);
            }
            gzclose($gz);
        }

        if ($gz === false || ! hash_equals(hash_final($sourceHash), hash_final($checkHash))) {
            @unlink($part);

            return ['ok' => false, 'permanent' => false, 'code' => 'GZIP_VERIFY', 'message' => 'Arquivo compactado não confere com o backup original.'];
        }

        @unlink($target);
        if (! @rename($part, $target)) {
            @unlink($part);

            return ['ok' => false, 'permanent' => false, 'code' => 'GZIP_FAILED', 'message' => 'Não foi possível finalizar o arquivo compactado.'];
        }

        clearstatcache(true, $target);
        $hash = hash_file('sha256', $target);

        if ($hash === false) {
            return ['ok' => false, 'permanent' => false, 'code' => 'GZIP_FAILED', 'message' => 'Não foi possível calcular o SHA-256 do arquivo compactado.'];
        }

        return [
            'ok' => true,
            'path' => $target,
            'size' => (int) filesize($target),
            'mtime' => (int) filemtime($target),
            'sha256' => strtolower($hash),
            'source_size' => $sourceSize,
        ];
    }

    /**
     * Remove .sql.gz temporários sem job ativo (confirmados, substituídos ou com falha definitiva).
     * O .sql original nunca é tocado.
     *
     * @param  list<array<string, mixed>>  $jobs
     */
    private function cleanupCompressedTemps(array $jobs): void
    {
        $active = [];

        foreach ($jobs as $job) {
            $path = (string) ($job['path'] ?? '');

            if (($job['compression'] ?? '') !== self::COMPRESSION_GZIP || $path === '') {
                continue;
            }

            $isActive = in_array($job['status'] ?? '', [PortalBkpUploadStore::STATUS_PENDING, PortalBkpUploadStore::STATUS_UPLOADING], true);
            $active[$path] = ($active[$path] ?? false) || $isActive;
        }

        foreach ($active as $path => $isActive) {
            if (! $isActive && str_ends_with(strtolower($path), '.sql.gz') && is_file($path)) {
                @unlink($path);
            }
        }
    }

    private function formatMb(int $bytes): string
    {
        return number_format($bytes / 1048576, 2, ',', '.').' MB';
    }

    /**
     * Processa jobs pendentes cujo next_retry_at já venceu.
     *
     * @return array{ok: bool, queued: int, confirmed: int, failed: int, message: string}
     */
    public function attemptDueJobs(?int $deadline = null): array
    {
        $deadline ??= time() + self::RUN_BUDGET_SECONDS;
        $this->recoverInterruptedUploads();

        $attempted = 0;
        $jobs = $this->store->read()['jobs'];

        // Sessão já aberta no portal vai primeiro; o portal aceita uma transferência por cliente.
        usort($jobs, fn (array $a, array $b): int => [$b['remote_started'], $a['created_at']] <=> [$a['remote_started'], $b['created_at']]);

        foreach ($jobs as $job) {
            if (time() >= $deadline) {
                break;
            }

            if (! $this->isDueForUpload($job) || $this->hasOtherOpenSession($job)) {
                continue;
            }

            // Reivindica sob bloqueio: outro processo pode ter pego o mesmo job.
            $claimed = $this->store->updateJob($job['upload_id'], fn (array $current): ?array => $this->isDueForUpload($current)
                ? array_merge($current, ['status' => PortalBkpUploadStore::STATUS_UPLOADING, 'updated_at' => gmdate('c')])
                : null);

            if ($claimed === null) {
                continue;
            }

            $attempted++;
            $result = $claimed['compression'] === self::COMPRESSION_GZIP
                ? $this->uploadResumable($claimed, $deadline)
                : $this->uploadJob($claimed);

            // Grava só se o job ainda é desta tentativa (não foi substituído durante o envio).
            $this->store->updateJob($claimed['upload_id'], fn (array $current): ?array => $current['status'] === PortalBkpUploadStore::STATUS_UPLOADING
                ? $result
                : null);
        }

        $jobs = $this->store->read()['jobs'];
        $statuses = array_column($jobs, 'status');
        $confirmed = count(array_keys($statuses, PortalBkpUploadStore::STATUS_CONFIRMED, true));
        $failed = count(array_keys($statuses, PortalBkpUploadStore::STATUS_FAILED, true));

        if ($attempted > 0) {
            $this->cleanupCompressedTemps($jobs);
        }

        $ui = $this->store->uiStatus();

        return [
            'ok' => $ui['status'] === PortalBkpUploadStore::STATUS_CONFIRMED,
            'queued' => $attempted,
            'confirmed' => $confirmed,
            'failed' => $failed,
            'message' => $ui['detail'] !== '' ? $ui['detail'] : $ui['label'],
        ];
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function isDueForUpload(array $job): bool
    {
        // .sql.gz só sai depois de compactado (path preenchido); jobs antigos (.sql) seguem no PUT legado.
        if (($job['status'] ?? '') !== PortalBkpUploadStore::STATUS_PENDING
            || (($job['compression'] ?? '') === self::COMPRESSION_GZIP && ($job['path'] ?? '') === '')) {
            return false;
        }

        $next = $job['next_retry_at'] ?? null;

        return ! (is_string($next) && $next !== '' && strtotime($next) > time());
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function hasOtherOpenSession(array $job): bool
    {
        foreach ($this->store->read()['jobs'] as $other) {
            if ($other['upload_id'] !== $job['upload_id']
                && $other['cnpj'] === $job['cnpj']
                && $other['remote_started']
                && in_array($other['status'], [PortalBkpUploadStore::STATUS_PENDING, PortalBkpUploadStore::STATUS_UPLOADING], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Botão "Tentar envio": antecipa os pendentes; o envio em si fica no agendador (segundo plano).
     */
    public function requestRetry(): int
    {
        return $this->store->mutate(function (array &$jobs): int {
            $count = 0;

            foreach ($jobs as $i => $job) {
                if ($job['status'] === PortalBkpUploadStore::STATUS_PENDING && $job['next_retry_at'] !== null) {
                    $jobs[$i]['next_retry_at'] = null;
                    $count++;
                }
            }

            return $count;
        });
    }

    /**
     * Envio resumível do .sql.gz. Confere o arquivo local (tamanho; SHA-256 se o arquivo mudou) e
     * delega ao transporte, persistindo o progresso a cada parte aceita.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function uploadResumable(array $job, int $deadline): array
    {
        $token = ErpSystemConfig::portalBkpToken();
        $path = (string) $job['path'];

        if ($token === '' || $job['upload_id'] === '' || strlen((string) $job['cnpj']) !== 14) {
            return $this->failPermanent($job, null, 'CONFIG', 'Configuração de envio incompleta.');
        }

        if (! $this->isValidFileName((string) $job['file_name'])) {
            return $this->failPermanent($job, null, 'BAD_NAME', 'Nome do arquivo inválido.');
        }

        if ((int) $job['size_bytes'] > PortalBkpResumableTransport::MAX_BYTES) {
            return $this->failPermanent($job, null, 'INVALID_SIZE', 'Backup compactado excede o limite de 2 GiB do portal; backup local preservado.');
        }

        $check = $this->checkCompressedFile($job);
        if ($check !== null) {
            return $check;
        }

        $job['file_mtime'] = (int) filemtime($path);

        $onProgress = function (int $offset) use ($job): bool {
            $saved = $this->store->updateJob($job['upload_id'], fn (array $current): ?array => $current['status'] === PortalBkpUploadStore::STATUS_UPLOADING
                ? array_merge($current, [
                    'remote_started' => true,
                    'next_offset' => $offset,
                    'updated_at' => gmdate('c'),
                    'last_message' => 'Enviando ao portal: '.$this->formatMb($offset).' de '.$this->formatMb((int) $job['size_bytes']).'.',
                ])
                : null);

            return $saved !== null;
        };

        $outcome = app(PortalBkpResumableTransport::class)->send($job, $token, $deadline, $onProgress);

        // Parte do estado gravado pelo progresso (remote_started, mensagem) e aplica o resultado.
        foreach ($this->store->read()['jobs'] as $stored) {
            if ($stored['upload_id'] === $job['upload_id']) {
                $job = array_merge($stored, ['file_mtime' => $job['file_mtime']]);
                break;
            }
        }

        $job['next_offset'] = (int) $outcome['offset'];

        if ($outcome['progressed']) {
            $job['attempts'] = 0;
        }

        Log::info('Envio resumível de backup ao portal.', [
            'cnpj' => $job['cnpj'],
            'upload_id' => $job['upload_id'],
            'resultado' => $outcome['kind'],
            'http' => $outcome['http'],
            'code' => $outcome['code'],
            'offset' => $job['next_offset'],
            'size' => $job['size_bytes'],
        ]);

        return match ($outcome['kind']) {
            'confirmed' => array_merge($job, [
                'status' => PortalBkpUploadStore::STATUS_CONFIRMED,
                'attempts' => ((int) $job['attempts']) + 1,
                'last_http' => $outcome['http'],
                'last_code' => $outcome['code'],
                'last_message' => $outcome['message'],
                'confirmed_at' => gmdate('c'),
                'next_retry_at' => null,
                'updated_at' => gmdate('c'),
            ]),
            'deferred' => array_merge($job, [
                'status' => PortalBkpUploadStore::STATUS_PENDING,
                'last_http' => $outcome['http'],
                'last_code' => $outcome['code'],
                'last_message' => $outcome['message'],
                'next_retry_at' => $outcome['wait'] > 0 ? gmdate('c', time() + $outcome['wait']) : null,
                'updated_at' => gmdate('c'),
            ]),
            'permanent' => $this->failPermanent($job, $outcome['http'], $outcome['code'], $outcome['message']),
            'renew' => $this->renewJob($job, $outcome),
            'aborted' => $job,
            default => $this->failRetryable($job, $outcome['http'], $outcome['code'], $outcome['message']),
        };
    }

    /**
     * Tamanho sempre; SHA-256 só se a data de modificação mudou (evita reler GBs a cada ciclo).
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>|null job com falha, ou null se o arquivo confere
     */
    private function checkCompressedFile(array $job): ?array
    {
        $path = (string) $job['path'];

        if (! is_file($path) || ! is_readable($path)) {
            return $this->failPermanent($job, null, 'FILE_GONE', 'Backup compactado removido antes do envio; backup local .sql preservado.');
        }

        clearstatcache(true, $path);

        $changed = (int) filesize($path) !== (int) $job['size_bytes']
            || ((int) filemtime($path) !== (int) $job['file_mtime']
                && strtolower((string) hash_file('sha256', $path)) !== (string) $job['sha256']);

        return $changed
            ? $this->failPermanent($job, null, 'FILE_CHANGED', 'Backup compactado alterado após o registro do envio; aguarde o próximo backup.')
            : null;
    }

    /**
     * Portal exige novo UUID (sessão expirada, UUID reutilizado ou integridade recusada): confere o
     * arquivo e recomeça com novo UUID. Se já há backup mais novo deste CNPJ, este job é encerrado.
     *
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $outcome
     * @return array<string, mixed>
     */
    private function renewJob(array $job, array $outcome): array
    {
        foreach ($this->store->read()['jobs'] as $other) {
            if ($other['cnpj'] === $job['cnpj'] && $other['upload_id'] !== $job['upload_id']
                && $other['status'] === PortalBkpUploadStore::STATUS_PENDING && $other['created_at'] > $job['created_at']) {
                return $this->failPermanent($job, $outcome['http'], 'SUPERSEDED_LOCAL', 'Sessão encerrada pelo portal; backup local mais recente será enviado.');
            }
        }

        if ((int) $job['renewals'] >= self::MAX_RENEWALS) {
            return $this->failPermanent($job, $outcome['http'], $outcome['code'], $outcome['message'].' Limite de novas sessões atingido.');
        }

        $path = (string) $job['path'];
        $intact = is_file($path)
            && (int) filesize($path) === (int) $job['size_bytes']
            && strtolower((string) hash_file('sha256', $path)) === (string) $job['sha256'];

        $newId = (string) Str::uuid();

        Log::warning('Envio ao portal reiniciado com novo UUID.', [
            'cnpj' => $job['cnpj'],
            'upload_id_anterior' => $job['upload_id'],
            'upload_id' => $newId,
            'http' => $outcome['http'],
            'code' => $outcome['code'],
            'arquivo_integro' => $intact,
        ]);

        if (! $intact && ! is_file((string) $job['source_path'])) {
            return $this->failPermanent($job, $outcome['http'], 'FILE_GONE', 'Backup compactado divergente e .sql de origem ausente; aguarde o próximo backup.');
        }

        return array_merge($job, [
            'upload_id' => $newId,
            'status' => PortalBkpUploadStore::STATUS_PENDING,
            // Arquivo divergente volta a ser compactado a partir do .sql original.
            'path' => $intact ? $path : '',
            'sha256' => $intact ? $job['sha256'] : '',
            'size_bytes' => $intact ? $job['size_bytes'] : 0,
            'remote_started' => false,
            'next_offset' => 0,
            'renewals' => ((int) $job['renewals']) + 1,
            'next_retry_at' => null,
            'last_http' => $outcome['http'],
            'last_code' => $outcome['code'],
            'last_message' => mb_substr($outcome['message'], 0, 500),
            'updated_at' => gmdate('c'),
        ]);
    }

    /**
     * Job parado em "uploading" além do tempo máximo de um envio é de processo interrompido: volta à
     * fila com o mesmo UUID (conta como tentativa e respeita o limite de novas tentativas).
     */
    private function recoverInterruptedUploads(): void
    {
        $limit = time() - self::UPLOADING_STALE_SECONDS;
        $isStale = static fn (array $job): bool => $job['status'] === PortalBkpUploadStore::STATUS_UPLOADING
            && strtotime($job['updated_at']) < $limit;

        if (array_filter($this->store->read()['jobs'], $isStale) === []) {
            return;
        }

        $this->store->mutate(function (array &$jobs) use ($isStale): void {
            foreach ($jobs as $i => $job) {
                if ($isStale($job)) {
                    $jobs[$i] = $this->failRetryable($job, null, 'INTERRUPTED', 'Envio interrompido antes da resposta do portal.');
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function uploadJob(array $job): array
    {
        $token = ErpSystemConfig::portalBkpToken();
        $path = (string) ($job['path'] ?? '');
        $uploadId = (string) ($job['upload_id'] ?? '');
        $cnpj = (string) ($job['cnpj'] ?? '');
        $expectedHash = strtolower((string) ($job['sha256'] ?? ''));
        $expectedSize = (int) ($job['size_bytes'] ?? 0);
        $generatedAt = (string) ($job['generated_at'] ?? '');
        $fileName = (string) ($job['file_name'] ?? '');

        if ($token === '' || $uploadId === '' || strlen($cnpj) !== 14) {
            return $this->failPermanent($job, null, 'CONFIG', 'Configuração de envio incompleta.');
        }

        if (! is_file($path) || ! is_readable($path)) {
            return $this->failPermanent($job, null, 'FILE_GONE', 'Arquivo local removido antes do envio; não reutilizar o UUID com outro arquivo.');
        }

        clearstatcache(true, $path);
        $size = filesize($path);
        $hash = hash_file('sha256', $path);

        if ($size === false || $hash === false || (int) $size !== $expectedSize || strtolower($hash) !== $expectedHash) {
            return $this->failPermanent($job, null, 'FILE_CHANGED', 'Arquivo local alterado após o registro do envio; gere um novo backup.');
        }

        if (! $this->isValidFileName($fileName)) {
            return $this->failPermanent($job, null, 'BAD_NAME', 'Nome do arquivo inválido.');
        }

        $baseUrl = rtrim((string) config('unitec.licenca_api.base_url', 'https://unitecnologiasc.digital'), '/');
        $url = $baseUrl.'/api/bkp/'.$cnpj.'/arquivo?arquivo='.rawurlencode($fileName);

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            return $this->failRetryable($job, null, 'IO', 'Não foi possível abrir o backup para envio.');
        }

        try {
            $response = LicencaHttpClient::make()
                ->connectTimeout(15)
                ->timeout(150)
                ->withHeaders([
                    'X-BKP-Token' => $token,
                    'Content-Type' => 'application/octet-stream',
                    'Content-Length' => (string) $expectedSize,
                    'X-BKP-Upload-Id' => $uploadId,
                    'X-BKP-SHA256' => $expectedHash,
                    'X-BKP-Generated-At' => $generatedAt,
                    'Accept' => 'application/json',
                ])
                ->withOptions([
                    'curl' => [
                        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                    ],
                ])
                ->send('PUT', $url, ['body' => $stream]);
        } catch (Throwable $e) {
            Log::warning('Falha de conexão ao enviar backup ao portal.', [
                'cnpj' => $cnpj,
                'upload_id' => $uploadId,
                'message' => $e->getMessage(),
            ]);

            return $this->failRetryable($job, null, 'CONNECTION', 'Conexão interrompida ou resposta perdida; nova tentativa com o mesmo UUID.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $http = $response->status();
        $contentType = strtolower((string) $response->header('Content-Type'));
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $code = isset($data['code']) ? (string) $data['code'] : null;
        $message = isset($data['message']) ? (string) $data['message'] : (isset($data['erro']) ? (string) $data['erro'] : '');

        if ($data === [] && (str_contains($contentType, 'text/html') || str_starts_with(ltrim((string) $response->body()), '<'))) {
            return $this->failRetryable(
                $job,
                $http,
                'ENDPOINT_UNAVAILABLE',
                'Endpoint de arquivo indisponível no portal (ainda não publicado ou URL incorreta).',
            );
        }

        $confirmed = in_array($http, [200, 201], true)
            && ($data['ok'] ?? false) === true
            && ($data['status'] ?? '') === 'recebido'
            && (string) ($data['uploadId'] ?? '') === $uploadId
            && strtolower((string) ($data['sha256'] ?? '')) === $expectedHash
            && (int) ($data['sizeBytes'] ?? 0) === $expectedSize;

        if ($confirmed) {
            $job['status'] = PortalBkpUploadStore::STATUS_CONFIRMED;
            $job['attempts'] = ((int) ($job['attempts'] ?? 0)) + 1;
            $job['last_http'] = $http;
            $job['last_code'] = (($data['replayed'] ?? false) === true) ? 'REPLAYED' : 'RECEBIDO';
            $job['last_message'] = (($data['replayed'] ?? false) === true)
                ? 'Portal confirmou envio já recebido (replay).'
                : 'Arquivo recebido no portal.';
            $job['confirmed_at'] = gmdate('c');
            $job['next_retry_at'] = null;
            $job['updated_at'] = gmdate('c');

            return $job;
        }

        // 200 do POST de log não se aplica aqui; qualquer outro 2xx sem contrato = não confirmado.
        if (in_array($http, [400, 401, 404, 413, 415, 422], true) || in_array($code, ['CLIENT_NOT_FOUND', 'ID_REUSED', 'OLDER_BACKUP'], true)) {
            return $this->failPermanent(
                $job,
                $http,
                $code ?: 'HTTP_'.$http,
                $message !== '' ? $message : 'Portal recusou o envio (HTTP '.$http.').',
            );
        }

        if ($http === 409 && $code === 'ID_REUSED') {
            return $this->failPermanent($job, $http, $code, $message !== '' ? $message : 'UUID reutilizado com outro conteúdo.');
        }

        return $this->failRetryable(
            $job,
            $http,
            $code ?: 'HTTP_'.$http,
            $message !== '' ? $message : 'Falha temporária no envio (HTTP '.$http.').',
        );
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function failPermanent(array $job, ?int $http, string $code, string $message): array
    {
        $job['status'] = PortalBkpUploadStore::STATUS_FAILED;
        $job['attempts'] = ((int) ($job['attempts'] ?? 0)) + 1;
        $job['last_http'] = $http;
        $job['last_code'] = $code;
        $job['last_message'] = mb_substr($message, 0, 500);
        $job['next_retry_at'] = null;
        $job['updated_at'] = gmdate('c');

        Log::warning('Envio de backup ao portal falhou (permanente).', [
            'cnpj' => $job['cnpj'] ?? null,
            'upload_id' => $job['upload_id'] ?? null,
            'http' => $http,
            'code' => $code,
            'message' => $message,
        ]);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function failRetryable(array $job, ?int $http, string $code, string $message): array
    {
        $attempts = ((int) ($job['attempts'] ?? 0)) + 1;
        $job['attempts'] = $attempts;
        $job['last_http'] = $http;
        $job['last_code'] = $code;
        $job['last_message'] = mb_substr($message, 0, 500);
        $job['updated_at'] = gmdate('c');

        $delayIndex = $attempts - 1;

        // Sessão aberta no portal não é abandonada (bloquearia o cliente até expirar); segue no intervalo máximo.
        if (($job['remote_started'] ?? false) === true) {
            $delayIndex = min($delayIndex, count(self::RETRY_DELAYS) - 1);
        }

        if ($delayIndex >= count(self::RETRY_DELAYS)) {
            $job['status'] = PortalBkpUploadStore::STATUS_FAILED;
            $job['next_retry_at'] = null;
            $job['last_message'] = mb_substr($message.' Esgotadas as novas tentativas automáticas.', 0, 500);
        } else {
            $delay = self::RETRY_DELAYS[$delayIndex] + random_int(0, 15);
            $job['status'] = PortalBkpUploadStore::STATUS_PENDING;
            $job['next_retry_at'] = gmdate('c', time() + $delay);
            $job['last_message'] = mb_substr($message.' Nova tentativa em ~'.$delay.'s.', 0, 500);
        }

        Log::warning('Envio de backup ao portal falhou (temporário).', [
            'cnpj' => $job['cnpj'] ?? null,
            'upload_id' => $job['upload_id'] ?? null,
            'http' => $http,
            'code' => $code,
            'attempts' => $attempts,
        ]);

        return $job;
    }

    private function isValidFileName(string $name): bool
    {
        if ($name === '' || strlen($name) > self::MAX_NAME_LEN) {
            return false;
        }

        if (str_starts_with($name, '.')) {
            return false;
        }

        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return false;
        }

        return true;
    }

    private function normalizePath(string $path): string
    {
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }
}
