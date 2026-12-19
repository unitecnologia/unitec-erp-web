<?php

namespace App\Support\Erp\Backup;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persistência local dos envios de arquivo de backup ao portal (sem migration).
 *
 * @phpstan-type UploadJob array{
 *     upload_id: string,
 *     cnpj: string,
 *     path: string,
 *     source_path: string,
 *     compression: string,
 *     file_name: string,
 *     sha256: string,
 *     size_bytes: int,
 *     generated_at: string,
 *     status: string,
 *     attempts: int,
 *     next_retry_at: ?string,
 *     last_http: ?int,
 *     last_code: ?string,
 *     last_message: ?string,
 *     confirmed_at: ?string,
 *     next_offset: int,
 *     remote_started: bool,
 *     renewals: int,
 *     file_mtime: int,
 *     created_at: string,
 *     updated_at: string
 * }
 */
final class PortalBkpUploadStore
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    private const RELATIVE_PATH = 'app/backup/portal-upload-state.json';

    /** Jobs finalizados (confirmados/falhos) mantidos no histórico; pendentes nunca são descartados. */
    private const MAX_FINISHED_JOBS = 50;

    public function path(): string
    {
        return storage_path(self::RELATIVE_PATH);
    }

    /**
     * @return array{jobs: list<UploadJob>, summary: array<string, mixed>}
     */
    public function read(): array
    {
        $state = $this->withLock(LOCK_SH, fn (): array => $this->readUnlocked());

        return ['jobs' => $state['jobs'], 'summary' => $state['summary']];
    }

    /**
     * Substitui o estado inteiro (uso administrativo/testes). Fluxos normais usam mutate()/updateJob().
     *
     * @param  list<UploadJob>  $jobs
     * @param  array<string, mixed>  $summary
     */
    public function write(array $jobs, array $summary = []): void
    {
        $this->withLock(LOCK_EX, function () use ($jobs, $summary): void {
            $this->writeUnlocked($this->prune(array_map(fn (array $job): array => $this->normalizeJob($job), $jobs)), $summary);
        });
    }

    /**
     * Lê, altera e grava o estado sob bloqueio exclusivo (sem perder jobs gravados por outro processo).
     *
     * @template T
     *
     * @param  callable(list<UploadJob>&, array<string, mixed>&): T  $callback  recebe jobs e extras do resumo por referência
     * @return T
     */
    public function mutate(callable $callback): mixed
    {
        return $this->withLock(LOCK_EX, function () use ($callback): mixed {
            $state = $this->readUnlocked();

            if ($state['corrupt'] ?? false) {
                $aside = $this->path().'.corrupt-'.gmdate('Ymd-His');
                @rename($this->path(), $aside);
                Log::warning('Estado de envio ao portal ilegível; arquivo preservado e estado reiniciado.', ['arquivo' => $aside]);
            }

            $jobs = $state['jobs'];
            $extra = [];
            $result = $callback($jobs, $extra);
            $jobs = $this->prune(array_map(fn (array $job): array => $this->normalizeJob($job), array_values($jobs)));
            $this->writeUnlocked($jobs, $this->buildSummary($jobs, array_merge($state['summary'], $extra)));

            return $result;
        });
    }

    /**
     * Atualiza um único job pelo upload_id. O callback recebe o estado atual do job e devolve o novo
     * (ou null para não alterar).
     *
     * @param  callable(UploadJob): (array<string, mixed>|null)  $callback
     * @return UploadJob|null job gravado, ou null se ausente/inalterado
     */
    public function updateJob(string $uploadId, callable $callback): ?array
    {
        return $this->mutate(function (array &$jobs) use ($uploadId, $callback): ?array {
            foreach ($jobs as $i => $job) {
                if ($job['upload_id'] !== $uploadId) {
                    continue;
                }

                $updated = $callback($job);
                if ($updated === null) {
                    return null;
                }

                $jobs[$i] = $this->normalizeJob($updated);

                return $jobs[$i];
            }

            return null;
        });
    }

    /**
     * @param  UploadJob  $job
     */
    public function upsertJob(array $job): void
    {
        $this->mutate(function (array &$jobs) use ($job): void {
            foreach ($jobs as $i => $existing) {
                if ($existing['upload_id'] === $job['upload_id']) {
                    $jobs[$i] = $job;

                    return;
                }
            }

            $jobs[] = $job;
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function setSummary(array $extra): void
    {
        $this->mutate(function (array &$jobs, array &$summary) use ($extra): void {
            $summary = $extra;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLock(int $mode, callable $callback): mixed
    {
        File::ensureDirectoryExists(dirname($this->path()));
        $handle = fopen($this->path().'.lock', 'c');

        if ($handle === false) {
            throw new \RuntimeException('Não foi possível abrir o bloqueio do estado de envio ao portal.');
        }

        flock($handle, $mode);

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array{jobs: list<UploadJob>, summary: array<string, mixed>, corrupt?: bool}
     */
    private function readUnlocked(): array
    {
        $path = $this->path();

        if (! is_file($path)) {
            return ['jobs' => [], 'summary' => []];
        }

        try {
            $raw = File::get($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
        } catch (Throwable) {
            $data = null;
        }

        if (! is_array($data)) {
            // Gravação é atômica: conteúdo ilegível é corrupção real, não escrita em andamento.
            return ['jobs' => [], 'summary' => [], 'corrupt' => true];
        }

        $jobs = [];
        foreach (($data['jobs'] ?? []) as $job) {
            if (is_array($job) && filled($job['upload_id'] ?? null)) {
                $jobs[] = $this->normalizeJob($job);
            }
        }

        return [
            'jobs' => $jobs,
            'summary' => is_array($data['summary'] ?? null) ? $data['summary'] : [],
        ];
    }

    /**
     * Grava em arquivo temporário exclusivo e renomeia (o leitor nunca vê JSON parcial).
     *
     * @param  list<UploadJob>  $jobs
     * @param  array<string, mixed>  $summary
     */
    private function writeUnlocked(array $jobs, array $summary): void
    {
        $path = $this->path();
        $dir = dirname($path);
        $base = basename($path);

        // Sob LOCK_EX nenhum outro gravador está ativo: .tmp desse padrão é sobra de processo interrompido.
        foreach (@scandir($dir) ?: [] as $name) {
            if (preg_match('/^'.preg_quote($base, '/').'\.[0-9a-f]{8}\.tmp$/', $name) === 1) {
                @unlink($dir.DIRECTORY_SEPARATOR.$name);
            }
        }

        $json = json_encode([
            'jobs' => array_values($jobs),
            'summary' => $summary,
            'updated_at' => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new \RuntimeException('Falha ao serializar o estado de envio ao portal.');
        }

        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (file_put_contents($tmp, $json) !== strlen($json)) {
            @unlink($tmp);

            throw new \RuntimeException('Falha ao gravar o estado de envio ao portal.');
        }

        // Windows: antivírus/indexador pode segurar o destino por instantes.
        for ($try = 0; ! @rename($tmp, $path); $try++) {
            if ($try >= 10) {
                @unlink($tmp);

                throw new \RuntimeException('Falha ao substituir o estado de envio ao portal.');
            }

            usleep(100_000);
        }
    }

    /**
     * Mantém todos os jobs ativos e os MAX_FINISHED_JOBS finalizados mais recentes. Job .sql.gz cujo
     * temporário ainda existe fica até a limpeza apagá-lo (senão o arquivo perderia o rastreio).
     *
     * @param  list<UploadJob>  $jobs
     * @return list<UploadJob>
     */
    private function prune(array $jobs): array
    {
        $finished = [];

        foreach ($jobs as $i => $job) {
            if (! in_array($job['status'], [self::STATUS_PENDING, self::STATUS_UPLOADING], true)) {
                $finished[$i] = $job['updated_at'];
            }
        }

        if (count($finished) <= self::MAX_FINISHED_JOBS) {
            return $jobs;
        }

        arsort($finished);
        $drop = array_slice(array_keys($finished), self::MAX_FINISHED_JOBS);

        foreach ($drop as $i) {
            $job = $jobs[$i];

            if ($job['compression'] !== '' && $job['path'] !== '' && is_file($job['path'])) {
                continue;
            }

            unset($jobs[$i]);
        }

        return array_values($jobs);
    }

    /**
     * @return list<string>
     */
    public function protectedPaths(): array
    {
        $paths = [];

        foreach ($this->read()['jobs'] as $job) {
            if (! in_array($job['status'], [self::STATUS_PENDING, self::STATUS_UPLOADING], true)) {
                continue;
            }

            // path = arquivo enviado; source_path = .sql de origem ainda não compactado.
            foreach ([(string) ($job['path'] ?? ''), (string) ($job['source_path'] ?? '')] as $path) {
                if ($path === '') {
                    continue;
                }

                $real = realpath($path) ?: $path;
                $paths[$real] = $real;
            }
        }

        return array_values($paths);
    }

    /**
     * @return array{status: string, label: string, detail: string, file_name: ?string}
     */
    public function uiStatus(): array
    {
        $summary = $this->read()['summary'];
        $status = (string) ($summary['portal_status'] ?? '');

        if ($status === '') {
            $jobs = $this->read()['jobs'];
            $status = $this->derivePortalStatus($jobs);
        }

        $labels = [
            self::STATUS_PENDING => 'Envio pendente',
            self::STATUS_UPLOADING => 'Enviando…',
            self::STATUS_CONFIRMED => 'Arquivo no portal',
            self::STATUS_FAILED => 'Falha no envio',
            'skipped' => 'Não enviado',
        ];

        return [
            'status' => $status,
            'label' => $labels[$status] ?? ($status !== '' ? $status : '—'),
            'detail' => (string) ($summary['portal_message'] ?? ''),
            'file_name' => isset($summary['file_name']) ? (string) $summary['file_name'] : null,
        ];
    }

    /**
     * @param  list<UploadJob>  $jobs
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public function buildSummary(array $jobs, array $previous = []): array
    {
        // Preferir o job mais recente por created_at.
        usort($jobs, fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        $active = $jobs[0] ?? null;

        $status = $this->derivePortalStatus($jobs);

        return array_merge($previous, [
            'portal_status' => $status,
            'portal_message' => $active['last_message'] ?? ($previous['portal_message'] ?? null),
            'file_name' => $active['file_name'] ?? ($previous['file_name'] ?? null),
            'upload_id' => $active['upload_id'] ?? null,
            'local_path' => $active['path'] ?? null,
        ]);
    }

    /**
     * @param  list<UploadJob>  $jobs
     */
    private function derivePortalStatus(array $jobs): string
    {
        if ($jobs === []) {
            return '';
        }

        usort($jobs, fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        // Agrupa pela geração mais recente (mesmo arquivo).
        $latestKey = ((string) ($jobs[0]['path'] ?? '')).'|'.((string) ($jobs[0]['generated_at'] ?? ''));
        $cohort = array_values(array_filter(
            $jobs,
            fn (array $job): bool => (((string) ($job['path'] ?? '')).'|'.((string) ($job['generated_at'] ?? ''))) === $latestKey
        ));

        $statuses = array_column($cohort, 'status');

        if (in_array(self::STATUS_UPLOADING, $statuses, true)) {
            return self::STATUS_UPLOADING;
        }

        if (in_array(self::STATUS_PENDING, $statuses, true)) {
            return self::STATUS_PENDING;
        }

        if ($statuses !== [] && count(array_unique($statuses)) === 1 && $statuses[0] === self::STATUS_CONFIRMED) {
            return self::STATUS_CONFIRMED;
        }

        if (in_array(self::STATUS_FAILED, $statuses, true) && ! in_array(self::STATUS_PENDING, $statuses, true)) {
            // Se ao menos um CNPJ confirmou, prioriza confirmed parcial como pending? Melhor: confirmed se todos ok, senão failed se algum falhou e nenhum pendente.
            if (in_array(self::STATUS_CONFIRMED, $statuses, true) && ! in_array(self::STATUS_FAILED, $statuses, true)) {
                return self::STATUS_CONFIRMED;
            }

            if (in_array(self::STATUS_CONFIRMED, $statuses, true)) {
                return self::STATUS_PENDING;
            }

            return self::STATUS_FAILED;
        }

        if (in_array(self::STATUS_CONFIRMED, $statuses, true)) {
            return self::STATUS_CONFIRMED;
        }

        return (string) ($statuses[0] ?? '');
    }

    /**
     * @param  array<string, mixed>  $job
     * @return UploadJob
     */
    private function normalizeJob(array $job): array
    {
        return [
            'upload_id' => (string) ($job['upload_id'] ?? ''),
            'cnpj' => preg_replace('/\D/', '', (string) ($job['cnpj'] ?? '')) ?: '',
            'path' => (string) ($job['path'] ?? ''),
            'source_path' => (string) ($job['source_path'] ?? ''),
            'compression' => (string) ($job['compression'] ?? ''),
            'file_name' => (string) ($job['file_name'] ?? ''),
            'sha256' => strtolower((string) ($job['sha256'] ?? '')),
            'size_bytes' => (int) ($job['size_bytes'] ?? 0),
            'generated_at' => (string) ($job['generated_at'] ?? ''),
            'status' => (string) ($job['status'] ?? self::STATUS_PENDING),
            'attempts' => (int) ($job['attempts'] ?? 0),
            'next_retry_at' => isset($job['next_retry_at']) ? (string) $job['next_retry_at'] : null,
            'last_http' => isset($job['last_http']) ? (int) $job['last_http'] : null,
            'last_code' => isset($job['last_code']) ? (string) $job['last_code'] : null,
            'last_message' => isset($job['last_message']) ? (string) $job['last_message'] : null,
            'confirmed_at' => isset($job['confirmed_at']) ? (string) $job['confirmed_at'] : null,
            'next_offset' => (int) ($job['next_offset'] ?? 0),
            'remote_started' => (bool) ($job['remote_started'] ?? false),
            'renewals' => (int) ($job['renewals'] ?? 0),
            'file_mtime' => (int) ($job['file_mtime'] ?? 0),
            'created_at' => (string) ($job['created_at'] ?? gmdate('c')),
            'updated_at' => (string) ($job['updated_at'] ?? gmdate('c')),
        ];
    }
}
