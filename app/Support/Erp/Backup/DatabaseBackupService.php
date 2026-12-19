<?php

namespace App\Support\Erp\Backup;

use App\Models\Empresa;
use App\Support\Erp\ErpSystemConfig;
use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class DatabaseBackupService
{
    /** Quantidade de dumps automáticos `unitec_erp_*.sql` mantidos na pasta do usuário. */
    public const KEEP_AUTOMATIC_BACKUPS = 4;

    /**
     * @deprecated Mantido por compatibilidade de telas antigas; a retenção real é por quantidade.
     */
    public const RETENTION_DAYS = 14;

    public const FILE_PREFIX = 'unitec_erp_';

    public const PRE_UPDATE_PREFIX = 'unitec_erp_preupdate_';

    /** Regex do dump automático (exclui preupdate e .sql manuais). */
    private const AUTOMATIC_SQL_PATTERN = '/^unitec_erp_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.sql$/i';

    /** Dump temporário gerado por dumpToValidatedFile(). */
    private const DUMP_PART_PATTERN = '/^unitec_erp_(preupdate_)?\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.sql\.[0-9a-f]{8}\.part$/i';

    /** Folga mínima de disco além do tamanho estimado. */
    private const DISK_MARGIN_BYTES = 64 * 1024 * 1024;

    /** Espera do backup pré-update por outra operação de backup em andamento. */
    private const PRE_UPDATE_LOCK_WAIT_SECONDS = 300;

    /**
     * Backup forçado antes de atualizar o sistema (ignora intervalo / flag automática).
     *
     * @return array{ok: bool, path?: string, env_path?: string, size?: int, message: string, files_removed?: int}
     */
    public function runPreUpdate(?int $empresaId = null): array
    {
        return $this->run($empresaId, scheduled: false, preUpdate: true);
    }

    /**
     * @return array{ok: bool, path?: string, size?: int, message: string, files_removed?: int}
     */
    public function run(?int $empresaId = null, bool $scheduled = false, bool $preUpdate = false): array
    {
        // Configuração única do sistema (não depende da empresa da sessão).
        $empresaId = ErpSystemConfig::empresaForBackup($empresaId)?->id;

        if ($scheduled && ! ErpSystemConfig::backupEnabled($empresaId)) {
            return [
                'ok' => true,
                'message' => 'Backup automático desabilitado.',
            ];
        }

        if ($scheduled && ! $this->intervalElapsed($empresaId)) {
            return [
                'ok' => true,
                'message' => 'Ainda dentro do intervalo configurado; backup não necessário.',
            ];
        }

        $lock = app(BackupOperationLock::class);
        $kind = $preUpdate ? 'backup pré-update' : ($scheduled ? 'backup automático' : 'backup manual');
        // Pré-update (instalador) aguarda um backup em curso terminar em vez de abortar a atualização.
        $token = $lock->acquire($kind, $preUpdate ? self::PRE_UPDATE_LOCK_WAIT_SECONDS : 0);

        if ($token === null) {
            return [
                'ok' => $scheduled,
                'busy' => true,
                'message' => ($scheduled ? 'Backup automático adiado. ' : 'Backup não iniciado. ').$lock->busyMessage(),
            ];
        }

        try {
            return $lock->hold($token, fn (): array => $this->runLocked($empresaId, $preUpdate));
        } catch (RuntimeException $e) {
            return [
                'ok' => false,
                'message' => 'Backup não concluído: '.$e->getMessage(),
            ];
        } finally {
            $lock->release($token);
        }
    }

    /**
     * @return array{ok: bool, path?: string, size?: int, message: string, files_removed?: int}
     */
    private function runLocked(?int $empresaId, bool $preUpdate): array
    {
        $destination = $this->resolveDestination($empresaId);

        try {
            File::ensureDirectoryExists($destination);
        } catch (Throwable $e) {
            $this->markStatus($empresaId, 'failed', $e->getMessage());

            return [
                'ok' => false,
                'message' => 'Não foi possível criar a pasta de backup: '.$destination,
            ];
        }

        $mysqldump = $this->resolveMysqldumpPath();
        ['database' => $database, 'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password] = $this->connectionParams();

        if ($database === '' || $username === '') {
            $this->markStatus($empresaId, 'failed', 'Conexão MySQL incompleta.');

            return [
                'ok' => false,
                'message' => 'Configuração do banco incompleta (.env).',
            ];
        }

        $space = $this->checkBackupDiskSpace($destination);
        if (! $space['ok']) {
            $this->markStatus($empresaId, 'failed', mb_substr($space['message'], 0, 240));

            return [
                'ok' => false,
                'message' => $space['message'],
            ];
        }

        $stamp = ErpTimezone::toLocal()->format('Y-m-d_H-i-s');
        $prefix = $preUpdate ? self::PRE_UPDATE_PREFIX : self::FILE_PREFIX;
        $filename = $prefix.$stamp.'.sql';
        $targetPath = rtrim($destination, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;

        $this->cleanupAbandonedParts($destination);
        $this->markStatus($empresaId, 'running');

        try {
            $dumpResult = $this->dumpToValidatedFile(
                mysqldump: $mysqldump,
                targetPath: $targetPath,
                database: $database,
                host: $host,
                port: $port,
                username: $username,
                password: $password,
            );

            if (! ($dumpResult['ok'] ?? false)) {
                $message = (string) ($dumpResult['message'] ?? 'mysqldump falhou sem mensagem.');
                $this->markStatus($empresaId, 'failed', mb_substr($message, 0, 240));

                return [
                    'ok' => false,
                    'message' => 'Falha ao gerar backup: '.$message,
                ];
            }

            $envPath = $this->copyEnvBackup($destination, $stamp, $prefix);

            if ($preUpdate) {
                if (! is_file(base_path('.env'))) {
                    @unlink($targetPath);
                    $this->markStatus($empresaId, 'failed', '.env ausente');

                    return [
                        'ok' => false,
                        'message' => 'Backup pré-update abortado: arquivo .env não encontrado.',
                    ];
                }

                if ($envPath === null) {
                    @unlink($targetPath);
                    $this->markStatus($empresaId, 'failed', 'Falha ao copiar .env');

                    return [
                        'ok' => false,
                        'message' => 'Backup pré-update abortado: não foi possível copiar o .env.',
                    ];
                }
            }

            $size = is_file($targetPath) ? (int) filesize($targetPath) : 0;
            $fiscalPath = $size > 0 ? $this->copyFiscalArchive($destination, $stamp, $prefix) : null;

            if ($size <= 0) {
                @unlink($targetPath);
                $this->markStatus($empresaId, 'failed', 'Arquivo de backup vazio');

                return [
                    'ok' => false,
                    'message' => 'Backup gerado está vazio; rotação não executada.',
                ];
            }

            Log::info('erp.backup.created', [
                'path' => $targetPath,
                'filename' => $filename,
                'size' => $size,
                'size_label' => $this->formatBytes($size),
                'destination' => $destination,
                'pre_update' => $preUpdate,
            ]);

            $generatedAtUtc = gmdate('Y-m-d\TH:i:s.v\Z');
            $portalQueued = 0;

            // Só registra o envio; o upload roda em segundo plano (erp:backup-portal-upload).
            // Registrar antes da rotação protege o arquivo em trânsito.
            if (! $preUpdate) {
                try {
                    $portalQueued = app(PortalBkpFileUploader::class)->registerForBackup($targetPath, $generatedAtUtc);
                } catch (Throwable $e) {
                    report($e);
                    Log::warning('Falha ao enfileirar envio de backup ao portal.', [
                        'path' => $targetPath,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            // Rotação somente após dump confirmado (tamanho > 0). Falha na exclusão não invalida o backup.
            $removed = $preUpdate
                ? 0
                : $this->rotateAutomaticBackups($destination, self::KEEP_AUTOMATIC_BACKUPS);

            $this->markStatus($empresaId, 'ok', 'Backup concluído - '.$this->formatBytes($size));

            $label = $preUpdate ? 'Backup pré-update' : 'Backup';
            $message = $label.' gerado: '.$filename.' ('.$this->formatBytes($size).').';
            if ($envPath !== null) {
                $message .= ' Inclui cópia do .env.';
            } else {
                $message .= ' Aviso: .env não encontrado para copiar.';
            }

            if ($fiscalPath !== null) {
                $message .= ' Inclui arquivo fiscal (histórico NFC-e).';
            }

            if ($removed > 0) {
                $message .= ' Rotação: '.$removed.' arquivo(s) antigo(s) removido(s).';
            }

            if ($portalQueued > 0) {
                $message .= ' Envio ao portal agendado em segundo plano.';
            }

            return [
                'ok' => true,
                'path' => $targetPath,
                'env_path' => $envPath,
                'size' => $size,
                'files_removed' => $removed,
                'portal_queued' => $portalQueued,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            // O dump só vira .sql depois de validado: um arquivo final existente é backup íntegro e fica.
            report($e);
            $this->markStatus($empresaId, 'failed', mb_substr($e->getMessage(), 0, 240));

            return [
                'ok' => false,
                'message' => 'Erro ao gerar backup: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Gera o dump em {alvo}.{hex}.part, valida cabeçalho e marcador final e só então renomeia.
     *
     * @return array{ok: bool, message: string}
     */
    private function dumpToValidatedFile(
        string $mysqldump,
        string $targetPath,
        string $database,
        string $host,
        string $port,
        string $username,
        string $password,
    ): array {
        if (is_file($targetPath)) {
            return ['ok' => false, 'message' => 'Já existe um backup com o nome '.basename($targetPath).'.'];
        }

        $partPath = $targetPath.'.'.bin2hex(random_bytes(4)).'.part';

        try {
            $dump = $this->executeMysqldump(
                mysqldump: $mysqldump,
                targetPath: $partPath,
                database: $database,
                host: $host,
                port: $port,
                username: $username,
                password: $password,
            );

            if (! ($dump['ok'] ?? false)) {
                return ['ok' => false, 'message' => (string) ($dump['message'] ?? 'mysqldump falhou sem mensagem.')];
            }

            $check = $this->validateDumpFile($partPath);
            if (! $check['ok']) {
                return ['ok' => false, 'message' => 'dump inválido ('.$check['message'].').'];
            }

            if (! @rename($partPath, $targetPath)) {
                return ['ok' => false, 'message' => 'Não foi possível finalizar o arquivo '.basename($targetPath).'.'];
            }

            return ['ok' => true, 'message' => 'ok'];
        } finally {
            if (is_file($partPath)) {
                @unlink($partPath);
            }
        }
    }

    /**
     * Remove dumps .part deixados por processos interrompidos. Só roda com o bloqueio de backup em mãos
     * (nenhum dump ativo) e só casa o padrão gerado pelo próprio ERP.
     */
    private function cleanupAbandonedParts(string $destination): void
    {
        foreach (@scandir($destination) ?: [] as $name) {
            if (preg_match(self::DUMP_PART_PATTERN, $name) !== 1) {
                continue;
            }

            $path = rtrim($destination, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;

            if (is_file($path) && @unlink($path)) {
                Log::info('erp.backup.part_removed', ['path' => $path]);
            }
        }
    }

    /**
     * Copia o .env da instalação para a pasta de backup (mesmo carimbo do dump).
     */
    protected function copyEnvBackup(string $destination, string $stamp, string $prefix = self::FILE_PREFIX): ?string
    {
        $source = base_path('.env');

        if (! is_file($source)) {
            return null;
        }

        $filename = $prefix.$stamp.'.env';
        $targetPath = rtrim($destination, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;

        try {
            File::copy($source, $targetPath);

            return is_file($targetPath) ? $targetPath : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Compacta storage/app/fiscal (histórico de tentativas NFC-e, inutilizações sem tabela) ao lado
     * do dump, com o mesmo carimbo. Falha aqui não invalida o backup do banco.
     */
    protected function copyFiscalArchive(string $destination, string $stamp, string $prefix = self::FILE_PREFIX): ?string
    {
        $source = storage_path('app/fiscal');

        if (! is_dir($source) || ! class_exists(\ZipArchive::class)) {
            return null;
        }

        $targetPath = rtrim($destination, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$prefix.$stamp.'.fiscal.zip';

        try {
            $files = File::allFiles($source);

            if ($files === []) {
                return null;
            }

            $zip = new \ZipArchive();

            if ($zip->open($targetPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return null;
            }

            foreach ($files as $file) {
                $relative = 'fiscal/'.str_replace('\\', '/', $file->getRelativePathname());
                $zip->addFile($file->getPathname(), $relative);
            }

            $zip->close();

            return is_file($targetPath) ? $targetPath : null;
        } catch (Throwable $e) {
            report($e);
            @unlink($targetPath);

            return null;
        }
    }

    /**
     * Executa mysqldump com TCP explícito, PATH/DLL corretos e retry em erro de socket (Windows 10106).
     *
     * @return array{ok: bool, message: string}
     */
    protected function executeMysqldump(
        string $mysqldump,
        string $targetPath,
        string $database,
        string $host,
        string $port,
        string $username,
        string $password,
    ): array {
        $attempts = $this->connectionAttempts($host, $port);
        $lastError = '';

        foreach ($attempts as $index => $attempt) {
            if ($index > 0) {
                usleep(350_000);
            }

            @unlink($targetPath);

            $defaultsFile = null;

            try {
                $defaultsFile = $this->writeDefaultsFile(
                    $attempt['host'],
                    $attempt['port'],
                    $username,
                    $password,
                );

                $command = [
                    $mysqldump,
                    '--defaults-extra-file='.$defaultsFile,
                    '--protocol='.$attempt['protocol'],
                    '--single-transaction',
                    '--routines',
                    '--triggers',
                    '--events',
                    '--hex-blob',
                    '--default-character-set=utf8mb4',
                    '--result-file='.$targetPath,
                    $database,
                ];

                $process = new Process($command);
                $process->setTimeout(600);
                $process->setWorkingDirectory(dirname($mysqldump));
                $process->setEnv($this->processEnvironment(dirname($mysqldump)));
                $process->run();

                if ($process->isSuccessful() && is_file($targetPath) && filesize($targetPath) >= 32) {
                    return ['ok' => true, 'message' => 'ok'];
                }

                @unlink($targetPath);
                $lastError = trim($process->getErrorOutput().' '.$process->getOutput());
                $lastError = $lastError !== '' ? $lastError : 'mysqldump falhou sem mensagem.';

                if (! $this->isRetryableSocketError($lastError)) {
                    break;
                }
            } finally {
                if ($defaultsFile && is_file($defaultsFile)) {
                    @unlink($defaultsFile);
                }
            }
        }

        return ['ok' => false, 'message' => $lastError];
    }

    /**
     * @return list<array{host: string, port: string, protocol: string}>
     */
    protected function connectionAttempts(string $host, string $port): array
    {
        $normalized = mb_strtolower(trim($host));
        $tcpHost = in_array($normalized, ['localhost', '::1', ''], true) ? '127.0.0.1' : $host;

        // Duas tentativas TCP: cobre falha intermitente de Winsock (error 10106) no Windows.
        return [
            ['host' => $tcpHost, 'port' => $port, 'protocol' => 'TCP'],
            ['host' => $tcpHost, 'port' => $port, 'protocol' => 'TCP'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function processEnvironment(string $binDir): array
    {
        $path = $binDir.PATH_SEPARATOR.(string) getenv('PATH');

        return [
            'PATH' => $path,
            'SystemRoot' => (string) (getenv('SystemRoot') ?: 'C:\\Windows'),
            'WINDIR' => (string) (getenv('WINDIR') ?: 'C:\\Windows'),
            'TEMP' => (string) (getenv('TEMP') ?: sys_get_temp_dir()),
            'TMP' => (string) (getenv('TMP') ?: sys_get_temp_dir()),
        ];
    }

    protected function isRetryableSocketError(string $error): bool
    {
        $haystack = mb_strtolower($error);

        return str_contains($haystack, '2004')
            || str_contains($haystack, '10106')
            || str_contains($haystack, "can't create tcp/ip socket")
            || str_contains($haystack, 'can\'t create tcp/ip socket')
            || str_contains($haystack, 'lost connection')
            || str_contains($haystack, 'can\'t connect');
    }

    public function resolveDestination(?int $empresaId = null): string
    {
        $configured = ErpSystemConfig::backupDestinationPath($empresaId);

        if ($configured !== '') {
            return $this->normalizePath($configured);
        }

        $default = storage_path('app/backups');
        File::ensureDirectoryExists($default);

        return $default;
    }

    public function resolveMysqldumpPath(): string
    {
        $configured = trim((string) env('MYSQLDUMP_PATH', ''));

        if ($configured !== '' && is_file($configured)) {
            return $this->normalizePath($configured);
        }

        $candidates = [
            base_path('tools/mysql/bin/mariadb-dump.exe'),
            base_path('tools/mysql/bin/mysqldump.exe'),
            base_path('tools/mysql/bin/mysqldump'),
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            'C:\\laragon\\bin\\mysql\\mysql-8.0.30\\bin\\mysqldump.exe',
            'C:\\Program Files\\MySQL\\MySQL Server 8.4\\bin\\mysqldump.exe',
            'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin\\mysqldump.exe',
            'C:\\Program Files\\MariaDB 11.4\\bin\\mysqldump.exe',
            'C:\\Program Files\\MariaDB 10.11\\bin\\mysqldump.exe',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $this->normalizePath($path);
            }
        }

        $which = PHP_OS_FAMILY === 'Windows'
            ? trim((string) shell_exec('where mysqldump 2>nul'))
            : trim((string) shell_exec('command -v mysqldump 2>/dev/null'));

        $first = preg_split('/\r\n|\r|\n/', $which)[0] ?? '';

        if ($first !== '' && is_file($first)) {
            return $this->normalizePath($first);
        }

        throw new RuntimeException(
            'mysqldump não encontrado. Defina MYSQLDUMP_PATH no .env ou instale o cliente MySQL.'
        );
    }

    public function resolveMysqlClientPath(): string
    {
        $configured = trim((string) env('MYSQL_PATH', ''));

        if ($configured !== '' && is_file($configured)) {
            return $this->normalizePath($configured);
        }

        try {
            $dumpPath = $this->resolveMysqldumpPath();
            $binDir = dirname($dumpPath);
            $siblings = [
                $binDir.DIRECTORY_SEPARATOR.'mariadb.exe',
                $binDir.DIRECTORY_SEPARATOR.'mysql.exe',
                $binDir.DIRECTORY_SEPARATOR.'mariadb',
                $binDir.DIRECTORY_SEPARATOR.'mysql',
            ];

            foreach ($siblings as $sibling) {
                if (is_file($sibling)) {
                    return $this->normalizePath($sibling);
                }
            }
        } catch (Throwable) {
            // continua nos candidates absolutos
        }

        $candidates = [
            base_path('tools/mysql/bin/mariadb.exe'),
            base_path('tools/mysql/bin/mysql.exe'),
            base_path('tools/mysql/bin/mariadb'),
            base_path('tools/mysql/bin/mysql'),
            'C:\\xampp\\mysql\\bin\\mysql.exe',
            'C:\\laragon\\bin\\mysql\\mysql-8.0.30\\bin\\mysql.exe',
            'C:\\Program Files\\MySQL\\MySQL Server 8.4\\bin\\mysql.exe',
            'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin\\mysql.exe',
            'C:\\Program Files\\MariaDB 11.4\\bin\\mariadb.exe',
            'C:\\Program Files\\MariaDB 10.11\\bin\\mariadb.exe',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $this->normalizePath($path);
            }
        }

        $which = PHP_OS_FAMILY === 'Windows'
            ? trim((string) shell_exec('where mysql 2>nul'))
            : trim((string) shell_exec('command -v mysql 2>/dev/null'));

        $first = preg_split('/\r\n|\r|\n/', $which)[0] ?? '';

        if ($first !== '' && is_file($first)) {
            return $this->normalizePath($first);
        }

        throw new RuntimeException(
            'Cliente MySQL/MariaDB não encontrado. Defina MYSQL_PATH no .env ou instale o cliente MySQL.'
        );
    }

    /**
     * @return array{ok: bool, path?: string, name?: string, message: string}
     */
    public function validateSqlBackupPath(string $sqlPath): array
    {
        $normalized = $this->normalizePath(trim($sqlPath));

        if ($normalized === '' || str_contains($normalized, '..')) {
            return ['ok' => false, 'message' => 'Caminho do backup inválido.'];
        }

        if (! is_file($normalized)) {
            return ['ok' => false, 'message' => 'Arquivo de backup não encontrado.'];
        }

        $name = basename($normalized);
        $lower = mb_strtolower($name);

        if (! str_ends_with($lower, '.sql')) {
            return ['ok' => false, 'message' => 'Selecione um arquivo .sql de backup.'];
        }

        if (! str_starts_with($name, self::FILE_PREFIX) && ! str_starts_with($name, self::PRE_UPDATE_PREFIX)) {
            return ['ok' => false, 'message' => 'Arquivo não é um backup Unitec válido (prefixo unitec_erp_).'];
        }

        if (filesize($normalized) < 32) {
            return ['ok' => false, 'message' => 'Arquivo de backup vazio ou corrompido.'];
        }

        return [
            'ok' => true,
            'path' => $normalized,
            'name' => $name,
            'message' => 'ok',
        ];
    }

    /**
     * Confere cabeçalho e marcador final do dump lendo só o início e o fim do arquivo.
     *
     * @return array{ok: bool, message: string}
     */
    public function validateDumpFile(string $path): array
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? (int) filesize($path) : 0;

        if ($size < 32) {
            return ['ok' => false, 'message' => 'arquivo vazio'];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return ['ok' => false, 'message' => 'arquivo sem leitura'];
        }

        try {
            $head = (string) fread($handle, 1024);
            fseek($handle, -min($size, 512), SEEK_END);
            $tail = (string) fread($handle, 512);
        } finally {
            fclose($handle);
        }

        if (! str_contains($head, '-- MariaDB dump') && ! str_contains($head, '-- MySQL dump')) {
            return ['ok' => false, 'message' => 'cabeçalho de dump ausente'];
        }

        if (! str_contains($tail, '-- Dump completed')) {
            return ['ok' => false, 'message' => 'dump incompleto'];
        }

        return ['ok' => true, 'message' => 'ok'];
    }

    /**
     * Espaço para gerar um dump na pasta de destino.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkBackupDiskSpace(string $destination): array
    {
        return $this->checkDiskRequirements([
            [$destination, $this->estimatedDumpBytes() + self::DISK_MARGIN_BYTES],
        ]);
    }

    /**
     * Espaço para o backup de segurança (pasta de destino) + importação (datadir do MariaDB local).
     * Volumes iguais somam as duas necessidades.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkRestoreDiskSpace(string $sqlPath, string $destination): array
    {
        $requirements = [
            [$destination, $this->estimatedDumpBytes() + self::DISK_MARGIN_BYTES],
        ];

        $dataDir = $this->localDataDir();
        if ($dataDir !== null) {
            $sqlSize = is_file($sqlPath) ? (int) filesize($sqlPath) : 0;
            $requirements[] = [$dataDir, intdiv($sqlSize, 10) + 2 * self::DISK_MARGIN_BYTES];
        }

        return $this->checkDiskRequirements($requirements);
    }

    /**
     * @param  list<array{0: string, 1: int}>  $requirements
     * @return array{ok: bool, message: string}
     */
    private function checkDiskRequirements(array $requirements): array
    {
        $volumes = [];

        foreach ($requirements as [$path, $bytes]) {
            $path = $this->normalizePath($path);
            $key = preg_match('/^([A-Za-z]):/', $path, $m) === 1 ? strtoupper($m[1]).':' : $path;
            $volumes[$key] ??= ['probe' => str_ends_with($key, ':') ? $key.DIRECTORY_SEPARATOR : $path, 'bytes' => 0];
            $volumes[$key]['bytes'] += $bytes;
        }

        foreach ($volumes as $key => $volume) {
            $free = @disk_free_space($volume['probe']);

            // Volume sem leitura de espaço livre não bloqueia; o próprio dump/import reporta falha.
            if ($free === false) {
                continue;
            }

            if ($free < $volume['bytes']) {
                return [
                    'ok' => false,
                    'message' => 'Espaço insuficiente no disco '.$key.' (livre '.$this->formatBytes((int) $free)
                        .', necessário cerca de '.$this->formatBytes($volume['bytes'])
                        .'). Libere espaço ou escolha outra pasta de backup.',
                ];
            }
        }

        return ['ok' => true, 'message' => 'ok'];
    }

    /**
     * Tamanho dos dados do banco (sem índices) — estimativa conservadora do .sql gerado.
     */
    private function estimatedDumpBytes(): int
    {
        try {
            $row = DB::selectOne(
                'SELECT COALESCE(SUM(data_length), 0) AS bytes FROM information_schema.tables WHERE table_schema = ?',
                [$this->connectionParams()['database']],
            );

            return (int) ($row->bytes ?? 0);
        } catch (Throwable) {
            return 0;
        }
    }

    private function localDataDir(): ?string
    {
        $host = mb_strtolower(trim($this->connectionParams()['host']));

        if (! in_array($host, ['127.0.0.1', 'localhost', '::1', ''], true)) {
            return null;
        }

        try {
            $dir = trim((string) (DB::selectOne('SELECT @@datadir AS dir')->dir ?? ''));
        } catch (Throwable) {
            return null;
        }

        return $dir !== '' ? $this->normalizePath($dir) : null;
    }

    /**
     * @return array{database: string, host: string, port: string, username: string, password: string}
     */
    private function connectionParams(): array
    {
        $connection = config('database.connections.'.config('database.default'), []);

        return [
            'database' => (string) ($connection['database'] ?? ''),
            'host' => (string) ($connection['host'] ?? '127.0.0.1'),
            'port' => (string) ($connection['port'] ?? '3306'),
            'username' => (string) ($connection['username'] ?? ''),
            'password' => (string) ($connection['password'] ?? ''),
        ];
    }

    /**
     * Lista dumps .sql Unitec em qualquer pasta legível.
     *
     * @return list<array{name: string, path: string, kind: string, size: int, size_label: string, modified_at: string, modified_ts: int}>
     */
    public function listSqlBackupsInDirectory(string $directory, int $limit = 80): array
    {
        $rows = $this->listBackupsInPath($directory, $limit);

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['kind'] ?? '') === 'sql' && (int) ($row['size'] ?? 0) >= 32
        ));
    }

    /**
     * Restaura um dump .sql no banco atual (gera backup de segurança antes).
     *
     * @return array{ok: bool, message: string, safety_path?: string, restored_path?: string, restored_name?: string}
     */
    public function restore(string $sqlPath, ?int $empresaId = null): array
    {
        $validated = $this->validateSqlBackupPath($sqlPath);

        if (! ($validated['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => (string) ($validated['message'] ?? 'Backup inválido.'),
            ];
        }

        $space = $this->checkRestoreDiskSpace((string) $validated['path'], $this->resolveDestination($empresaId));
        if (! $space['ok']) {
            return [
                'ok' => false,
                'message' => $space['message'],
            ];
        }

        $lock = app(BackupOperationLock::class);
        $token = $lock->acquire('restauração');

        if ($token === null) {
            return [
                'ok' => false,
                'message' => 'Restauração não iniciada. '.$lock->busyMessage(),
            ];
        }

        try {
            return $lock->hold($token, function () use ($empresaId, $validated): array {
                $safety = $this->createSafetyBackup($empresaId);
                if (! ($safety['ok'] ?? false)) {
                    return [
                        'ok' => false,
                        'message' => (string) ($safety['message'] ?? 'Falha no backup de segurança.'),
                    ];
                }

                return $this->importSqlBackup((string) $validated['path'], (string) ($safety['path'] ?? ''));
            });
        } catch (RuntimeException $e) {
            return [
                'ok' => false,
                'message' => 'Restauração não concluída: '.$e->getMessage(),
            ];
        } finally {
            $lock->release($token);
        }
    }

    /**
     * Backup de segurança antes da restauração: somente local (sem portal, rotação ou status do
     * agendamento) e validado (cabeçalho + marcador final do dump) antes de liberar a importação.
     * Deve rodar dentro de BackupOperationLock::hold() da restauração.
     *
     * @return array{ok: bool, message: string, path?: string, size?: int}
     */
    public function createSafetyBackup(?int $empresaId = null): array
    {
        $destination = $this->resolveDestination($empresaId);

        try {
            File::ensureDirectoryExists($destination);
        } catch (Throwable) {
            return [
                'ok' => false,
                'message' => 'Não foi possível criar a pasta de backup: '.$destination,
            ];
        }

        ['database' => $database, 'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password] = $this->connectionParams();

        if ($database === '' || $username === '') {
            return [
                'ok' => false,
                'message' => 'Configuração do banco incompleta (.env).',
            ];
        }

        $space = $this->checkBackupDiskSpace($destination);
        if (! $space['ok']) {
            return [
                'ok' => false,
                'message' => 'Backup de segurança não gerado. '.$space['message'],
            ];
        }

        $stamp = ErpTimezone::toLocal()->format('Y-m-d_H-i-s');
        $filename = self::FILE_PREFIX.$stamp.'.sql';
        $targetPath = rtrim($destination, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;

        $this->cleanupAbandonedParts($destination);

        try {
            $dump = $this->dumpToValidatedFile(
                mysqldump: $this->resolveMysqldumpPath(),
                targetPath: $targetPath,
                database: $database,
                host: $host,
                port: $port,
                username: $username,
                password: $password,
            );
        } catch (Throwable $e) {
            report($e);
            $dump = ['ok' => false, 'message' => $e->getMessage()];
        }

        if (! ($dump['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => 'Não foi possível gerar o backup de segurança; restauração cancelada e o banco não foi alterado: '
                    .(string) ($dump['message'] ?? 'falha desconhecida.'),
            ];
        }

        $this->copyEnvBackup($destination, $stamp);
        $size = (int) filesize($targetPath);

        Log::info('erp.backup.safety_created', [
            'path' => $targetPath,
            'size' => $size,
            'size_label' => $this->formatBytes($size),
        ]);

        return [
            'ok' => true,
            'path' => $targetPath,
            'size' => $size,
            'message' => 'Backup de segurança gerado: '.$filename.' ('.$this->formatBytes($size).').',
        ];
    }

    /**
     * Importa o dump no banco atual. O arquivo é enviado ao cliente MySQL por stream (sem carregar na memória).
     *
     * @return array{ok: bool, message: string, safety_path?: string, restored_path?: string, restored_name?: string}
     */
    public function importSqlBackup(string $sqlPath, string $safetyPath = ''): array
    {
        $validated = $this->validateSqlBackupPath($sqlPath);

        if (! ($validated['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => (string) ($validated['message'] ?? 'Backup inválido.'),
            ];
        }

        $sqlPath = (string) $validated['path'];
        $sqlName = (string) $validated['name'];

        ['database' => $database, 'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password] = $this->connectionParams();

        if ($database === '' || $username === '') {
            return [
                'ok' => false,
                'message' => 'Configuração do banco incompleta (.env).',
            ];
        }

        try {
            $mysql = $this->resolveMysqlClientPath();
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }

        try {
            $import = $this->executeMysqlImport(
                mysql: $mysql,
                sqlPath: $sqlPath,
                database: $database,
                host: $host,
                port: $port,
                username: $username,
                password: $password,
            );

            if (! ($import['ok'] ?? false)) {
                $message = (string) ($import['message'] ?? 'Falha ao importar dump.');

                return array_filter([
                    'ok' => false,
                    'message' => 'Falha ao restaurar: '.$message
                        .($safetyPath !== '' ? ' Use o backup de segurança: '.$safetyPath : ''),
                    'safety_path' => $safetyPath !== '' ? $safetyPath : null,
                ], static fn ($value) => $value !== null);
            }

            return array_filter([
                'ok' => true,
                'message' => 'Banco restaurado a partir de '.$sqlName.'.'
                    .($safetyPath !== '' ? ' Backup de segurança: '.basename($safetyPath).'.' : ''),
                'safety_path' => $safetyPath !== '' ? $safetyPath : null,
                'restored_path' => $sqlPath,
                'restored_name' => $sqlName,
            ], static fn ($value) => $value !== null);
        } catch (Throwable $e) {
            report($e);

            return array_filter([
                'ok' => false,
                'message' => 'Erro ao restaurar: '.$e->getMessage()
                    .($safetyPath !== '' ? ' Use o backup de segurança: '.$safetyPath : ''),
                'safety_path' => $safetyPath !== '' ? $safetyPath : null,
            ], static fn ($value) => $value !== null);
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    protected function executeMysqlImport(
        string $mysql,
        string $sqlPath,
        string $database,
        string $host,
        string $port,
        string $username,
        string $password,
    ): array {
        $attempts = $this->connectionAttempts($host, $port);
        $lastError = '';
        // ~4 s por MB cobre dumps grandes em máquina fraca; mínimo de 15 min.
        $timeout = max(900, (int) ceil(((int) @filesize($sqlPath)) / 1048576) * 4);

        foreach ($attempts as $index => $attempt) {
            if ($index > 0) {
                usleep(350_000);
            }

            $defaultsFile = null;
            $input = null;

            try {
                $defaultsFile = $this->writeDefaultsFile(
                    $attempt['host'],
                    $attempt['port'],
                    $username,
                    $password,
                );

                $command = [
                    $mysql,
                    '--defaults-extra-file='.$defaultsFile,
                    '--protocol='.$attempt['protocol'],
                    '--default-character-set=utf8mb4',
                    $database,
                ];

                $input = fopen($sqlPath, 'rb');
                if ($input === false) {
                    return ['ok' => false, 'message' => 'Não foi possível ler o arquivo SQL.'];
                }

                $process = new Process($command);
                $process->setTimeout($timeout);
                $process->setWorkingDirectory(dirname($mysql));
                $process->setEnv($this->processEnvironment(dirname($mysql)));
                $process->setInput($input);
                $process->run();

                if (is_resource($input)) {
                    fclose($input);
                    $input = null;
                }

                if ($process->isSuccessful()) {
                    return ['ok' => true, 'message' => 'ok'];
                }

                $lastError = trim($process->getErrorOutput().' '.$process->getOutput());
                $lastError = $lastError !== '' ? $lastError : 'Importação MySQL falhou sem mensagem.';

                if (! $this->isRetryableSocketError($lastError)) {
                    break;
                }
            } finally {
                if (is_resource($input)) {
                    fclose($input);
                }
                if ($defaultsFile && is_file($defaultsFile)) {
                    @unlink($defaultsFile);
                }
            }
        }

        return ['ok' => false, 'message' => $lastError];
    }

    /**
     * @return list<array{name: string, path: string, kind: string, size: int, size_label: string, modified_at: string, modified_ts: int}>
     */
    public function listBackups(?int $empresaId = null, int $limit = 40): array
    {
        return $this->listBackupsInPath($this->resolveDestination($empresaId), $limit);
    }

    /**
     * @return list<array{name: string, path: string, kind: string, size: int, size_label: string, modified_at: string, modified_ts: int}>
     */
    public function listBackupsInPath(string $directory, int $limit = 40): array
    {
        $destination = $this->normalizePath(trim($directory));
        $destination = rtrim($destination, " \t\n\r\0\x0B".DIRECTORY_SEPARATOR);

        if ($destination === '' || ! is_dir($destination)) {
            return [];
        }

        $real = realpath($destination);
        if ($real !== false) {
            $destination = $this->normalizePath($real);
        }

        clearstatcache(true, $destination);

        try {
            $scanned = File::files($destination);
        } catch (Throwable) {
            $scanned = [];
        }

        // Fallback se File::files falhar (permissão / path Unicode).
        if ($scanned === [] && is_readable($destination)) {
            foreach (scandir($destination) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $destination.DIRECTORY_SEPARATOR.$entry;
                if (is_file($full)) {
                    $scanned[] = new \SplFileInfo($full);
                }
            }
        }

        $prefix = mb_strtolower(self::FILE_PREFIX);
        $preUpdatePrefix = mb_strtolower(self::PRE_UPDATE_PREFIX);

        $files = collect($scanned)
            ->filter(function ($file) use ($prefix, $preUpdatePrefix): bool {
                $name = $file->getFilename();
                $lower = mb_strtolower($name);

                $isBackup = str_starts_with($lower, $prefix)
                    || str_starts_with($lower, $preUpdatePrefix);

                return $isBackup && (str_ends_with($lower, '.sql') || str_ends_with($lower, '.env'));
            })
            ->sortByDesc(fn ($file): int => $file->getMTime())
            ->take($limit)
            ->values();

        return $files->map(function ($file): array {
            $size = (int) $file->getSize();
            $lower = mb_strtolower($file->getFilename());

            return [
                'name' => $file->getFilename(),
                'path' => $file->getPathname(),
                'kind' => str_ends_with($lower, '.env') ? 'env' : 'sql',
                'size' => $size,
                'size_label' => $this->formatBytes($size),
                'modified_at' => ErpTimezone::toLocal(
                    \Illuminate\Support\Carbon::createFromTimestamp($file->getMTime())
                )->format('d/m/Y H:i'),
                'modified_ts' => $file->getMTime(),
            ];
        })->all();
    }

    /**
     * Mantém apenas os N dumps automáticos mais recentes (`unitec_erp_YYYY-MM-DD_HH-MM-SS.sql`).
     * Não remove preupdate nem .sql manuais. Só roda após o novo backup estar confirmado.
     *
     * @return int Quantidade de arquivos .sql removidos (pares .env não entram na contagem principal).
     */
    public function rotateAutomaticBackups(string $destination, int $keep = self::KEEP_AUTOMATIC_BACKUPS): int
    {
        if (! is_dir($destination) || $keep < 1) {
            return 0;
        }

        $automatic = [];

        foreach (File::files($destination) as $file) {
            $name = $file->getFilename();

            if (! preg_match(self::AUTOMATIC_SQL_PATTERN, $name)) {
                continue;
            }

            $automatic[] = [
                'name' => $name,
                'path' => $file->getPathname(),
                'stamp' => $this->automaticBackupStamp($name),
                'mtime' => $file->getMTime(),
                'size' => (int) $file->getSize(),
            ];
        }

        // Mais recente primeiro: carimbo no nome (Y-m-d_H-i-s), fallback mtime.
        usort($automatic, function (array $a, array $b): int {
            $cmp = strcmp((string) $b['stamp'], (string) $a['stamp']);

            return $cmp !== 0 ? $cmp : ($b['mtime'] <=> $a['mtime']);
        });

        $found = count($automatic);

        Log::info('erp.backup.rotation.scan', [
            'destination' => $destination,
            'found' => $found,
            'keep' => $keep,
        ]);

        if ($found <= $keep) {
            return 0;
        }

        $toRemove = array_slice($automatic, $keep);
        $removed = 0;

        $protected = [];
        try {
            foreach (app(PortalBkpUploadStore::class)->protectedPaths() as $protectedPath) {
                $key = realpath($protectedPath) ?: $protectedPath;
                $protected[$key] = true;
            }
        } catch (Throwable $e) {
            // Sem saber o que está em envio, não apaga nada; a próxima rotação tenta de novo.
            Log::warning('erp.backup.rotation.skipped_state_unavailable', ['message' => $e->getMessage()]);

            return 0;
        }

        foreach ($toRemove as $item) {
            $path = (string) $item['path'];
            $name = (string) $item['name'];
            $pathKey = realpath($path) ?: $path;

            if (isset($protected[$pathKey])) {
                Log::info('erp.backup.rotation.skipped_portal_upload', [
                    'file' => $name,
                    'path' => $path,
                ]);

                continue;
            }

            try {
                if (is_file($path)) {
                    File::delete($path);
                }

                if (! is_file($path)) {
                    $removed++;
                    Log::info('erp.backup.rotation.removed', [
                        'file' => $name,
                        'path' => $path,
                        'size' => $item['size'],
                    ]);
                } else {
                    Log::warning('erp.backup.rotation.delete_failed', [
                        'file' => $name,
                        'path' => $path,
                        'message' => 'Arquivo ainda existe após File::delete.',
                    ]);
                }
            } catch (Throwable $e) {
                Log::warning('erp.backup.rotation.delete_failed', [
                    'file' => $name,
                    'path' => $path,
                    'message' => $e->getMessage(),
                ]);
            }

            // Pacote fiscal companheiro do mesmo carimbo (não falha o backup).
            $fiscalPath = preg_replace('/\.sql$/i', '.fiscal.zip', $path) ?? '';

            if ($fiscalPath !== '' && is_file($fiscalPath)) {
                try {
                    File::delete($fiscalPath);
                } catch (Throwable $e) {
                    Log::warning('erp.backup.rotation.delete_fiscal_failed', [
                        'file' => basename($fiscalPath),
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            // Remove .env companheiro do mesmo carimbo, se existir (não falha o backup).
            $envPath = preg_replace('/\.sql$/i', '.env', $path) ?? '';

            if ($envPath !== '' && is_file($envPath)) {
                try {
                    File::delete($envPath);
                    Log::info('erp.backup.rotation.removed_env', [
                        'file' => basename($envPath),
                        'path' => $envPath,
                    ]);
                } catch (Throwable $e) {
                    Log::warning('erp.backup.rotation.delete_env_failed', [
                        'file' => basename($envPath),
                        'path' => $envPath,
                        'message' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $removed;
    }

    /**
     * Extrai o carimbo `Y-m-d_H-i-s` do nome automático, ou string vazia.
     */
    protected function automaticBackupStamp(string $filename): string
    {
        if (preg_match('/^unitec_erp_(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})\.sql$/i', $filename, $m)) {
            return $m[1];
        }

        return '';
    }

    /**
     * @deprecated Use rotateAutomaticBackups(). Mantido para chamadas antigas.
     */
    public function purgeOldBackups(string $destination, int $retentionDays = self::RETENTION_DAYS): int
    {
        return $this->rotateAutomaticBackups($destination, self::KEEP_AUTOMATIC_BACKUPS);
    }

    public function intervalElapsed(?int $empresaId = null): bool
    {
        $last = ErpSystemConfig::backupLastAt($empresaId);

        if ($last === null || trim($last) === '') {
            return true;
        }

        try {
            $lastMinute = ErpTimezone::toLocal(\Illuminate\Support\Carbon::parse($last))->startOfMinute();
        } catch (Throwable) {
            return true;
        }

        $hours = ErpSystemConfig::backupIntervalHours($empresaId);
        $due = $lastMinute->copy()->addHours($hours);

        return ErpTimezone::nowLocal()->startOfMinute()->greaterThanOrEqualTo($due);
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1, ',', '.').' KB';
        }

        return number_format($bytes / 1048576, 2, ',', '.').' MB';
    }

    protected function writeDefaultsFile(string $host, string $port, string $username, string $password): string
    {
        $dir = storage_path('app/backups/.tmp');
        File::ensureDirectoryExists($dir);

        $path = $dir.DIRECTORY_SEPARATOR.'my_'.bin2hex(random_bytes(8)).'.cnf';
        $escapedPassword = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);

        $contents = "[client]\n"
            ."host=\"{$host}\"\n"
            ."port=\"{$port}\"\n"
            ."user=\"{$username}\"\n"
            ."password=\"{$escapedPassword}\"\n";

        file_put_contents($path, $contents);

        return $path;
    }

    public function lastLocalFailureDetail(): string
    {
        $path = $this->localStatusPath();

        if (! is_file($path)) {
            return '';
        }

        $data = json_decode((string) @file_get_contents($path), true);

        if (! is_array($data) || ($data['status'] ?? null) !== 'failed') {
            return '';
        }

        return trim((string) ($data['message'] ?? ''));
    }

    protected function markStatus(?int $empresaId, string $status, ?string $detail = null): void
    {
        $payload = [
            'param_backup_ultimo_status' => $status,
        ];

        if ($status === 'ok' || $status === 'failed') {
            $payload['param_backup_ultimo_em'] = ErpTimezone::toLocal()->format('Y-m-d H:i:s');
        }

        ErpSystemConfig::syncBackupConfigToAll($payload);

        $message = $detail ?? ($status === 'ok' ? 'Backup concluído.' : 'Falha ao executar backup.');

        if ($status === 'failed') {
            $this->writeLocalStatus('failed', $message);
        } elseif ($status === 'ok') {
            @unlink($this->localStatusPath());
        }

        if (! in_array($status, ['ok', 'failed'], true)) {
            return;
        }

        $reporter = app(PortalBkpReporter::class);

        foreach (Empresa::query()->orderBy('id')->cursor() as $empresa) {
            $reporter->report($empresa, $status, $message);
        }
    }

    private function writeLocalStatus(string $status, string $message): void
    {
        $path = $this->localStatusPath();
        File::ensureDirectoryExists(dirname($path));
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';
        $json = json_encode([
            'status' => $status,
            'message' => mb_substr(trim($message), 0, 500),
            'at' => ErpTimezone::toLocal()->format('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json !== false && @file_put_contents($tmp, $json) !== false) {
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
            }
        }
    }

    private function localStatusPath(): string
    {
        return storage_path('app/backup/local-status.json');
    }

    protected function normalizePath(string $path): string
    {
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }
}
