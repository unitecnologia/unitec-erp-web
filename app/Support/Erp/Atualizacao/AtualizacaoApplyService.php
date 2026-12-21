<?php

namespace App\Support\Erp\Atualizacao;

use App\Support\Erp\Database\PendingMigrationsGuard;
use App\Support\Erp\ErpUpdateProcessLauncher;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\License\LicencaRemotaService;
use App\Support\Erp\Node\NodeRole;
use App\Support\Erp\Printing\DeviceServiceLauncher;
use App\Support\Erp\WhatsApp\GatewayUpdateLayout;
use App\Support\Erp\WindowsSafeFilesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Copia arquivos de atualizacao/ para a pasta viva (sem ZIP).
 */
final class AtualizacaoApplyService
{
    private string $etapa = 'inicio';

    /** @var resource|null */
    private $lockApply = null;

    private const ENV_LOCK_HELD = 'UNITEC_APPLY_LOCK_HELD';

    /**
     * Espera máxima pelo upgrade do gateway antes de concluir a atualização. Passado o prazo, o
     * upgrade segue sozinho em segundo plano (com backup e rollback próprios): o WhatsApp não
     * segura o ERP em 99% e nada é interrompido no meio da troca de arquivos.
     */
    private const WHATSAPP_UPGRADE_ESPERA_SEGUNDOS = 60;

    /** Providers/namespaces DEV que nunca podem ficar em packages.php de produção. */
    private const FORBIDDEN_DEV_PROVIDER_NEEDLES = [
        'Laravel\\Pail\\',
        'Laravel\\Pao\\',
        'Laravel\\Sail\\',
        'NunoMaduro\\Collision\\',
    ];

    /** Nomes Composer DEV que não podem aparecer em packages.php. */
    private const FORBIDDEN_DEV_PACKAGE_NAMES = [
        'laravel/pail',
        'laravel/pao',
        'laravel/sail',
        'nunomaduro/collision',
    ];

    /**
     * @return array{state: string, percent: int, done: int, total: int, message: string, run_id?: string, target_version?: string, error?: string}
     */
    public static function readProgress(?string $appPath = null): array
    {
        $path = self::progressPath($appPath);
        if (! is_file($path)) {
            return self::idleProgress();
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                return self::idleProgress();
            }

            return [
                'state' => (string) ($data['state'] ?? 'idle'),
                'percent' => max(0, min(100, (int) ($data['percent'] ?? 0))),
                'done' => max(0, (int) ($data['done'] ?? 0)),
                'total' => max(0, (int) ($data['total'] ?? 0)),
                'message' => (string) ($data['message'] ?? ''),
                ...(isset($data['run_id']) ? ['run_id' => (string) $data['run_id']] : []),
                ...(isset($data['target_version']) ? ['target_version' => (string) $data['target_version']] : []),
                ...(isset($data['error']) ? ['error' => (string) $data['error']] : []),
            ];
        } catch (\Throwable) {
            return self::idleProgress();
        }
    }

    /**
     * Inicia progresso com run_id exclusivo desta tentativa (evita completed stale na UI).
     */
    public static function initializeProgress(?string $appPath = null, ?string $targetVersion = null): string
    {
        $runId = bin2hex(random_bytes(8));
        self::writeProgress($appPath, [
            'state' => 'starting',
            'percent' => 1,
            'done' => 0,
            'total' => 0,
            'message' => 'Preparando atualização…',
            'run_id' => $runId,
            'target_version' => trim((string) $targetVersion),
        ], preserveIdentity: false);

        return $runId;
    }

    public static function writeFailedProgress(
        ?string $appPath,
        string $error,
        ?string $runId = null,
        ?string $targetVersion = null,
    ): void {
        $payload = [
            'state' => 'failed',
            'percent' => (int) (self::readProgress($appPath)['percent'] ?? 0),
            'done' => 0,
            'total' => 0,
            'message' => 'Falha ao aplicar atualização.',
            'error' => $error,
        ];
        if ($runId !== null && trim($runId) !== '') {
            $payload['run_id'] = trim($runId);
        }
        if ($targetVersion !== null && trim($targetVersion) !== '') {
            $payload['target_version'] = trim($targetVersion);
        }
        self::writeProgress($appPath, $payload, preserveIdentity: $runId === null);
    }

    public function apply(?string $appPath = null, bool $afterCopy = false): string
    {
        $appPath = rtrim($appPath ?: base_path(), '\\/');
        $source = AtualizacaoPasta::filesRoot($appPath);

        try {
            $this->adquirirLockApply($appPath);

            if (! AtualizacaoPasta::isPendingNewer($appPath) && ! AtualizacaoPasta::hasArtisanTree($appPath)) {
                throw new RuntimeException('Nenhuma atualização pronta em atualizacao/.');
            }

            if (! AtualizacaoPasta::hasArtisanTree($appPath)) {
                throw new RuntimeException('Pasta atualizacao/ incompleta (falta artisan/vendor).');
            }

            $version = AtualizacaoPasta::pendingVersion($appPath) ?: 'desconhecida';
            Log::info('Aplicando atualizacao/ versão '.$version.($afterCopy ? ' (apos copia)' : ''));
            $this->etapa = 'Apply';
            AtualizacaoLog::line(
                'Apply',
                'inicio pacote='.$version.' instalada='.(string) config('unitec.versao', '')
                .($afterCopy ? ' modo=after-copy' : ''),
                $appPath,
            );

            $deviceDistInPackage = DeviceServiceLauncher::packageContainsDist($source);

            if (! $afterCopy) {
                // Papel + portal ANTES de tocar em qualquer arquivo ou no banco (sem drenagem nem espera).
                $this->verificarPapelEPortal($version, $appPath);

                if ($deviceDistInPackage) {
                    Log::info('Update inclui Device Service dist — parando Unitec.DeviceService.');
                    DeviceServiceLauncher::stopRunning();
                }

                $this->etapa = 'Copia';
                AtualizacaoLog::line('Copia', 'inicio', $appPath);
                $this->copyTree($source, $appPath);
                AtualizacaoLog::line('Copia', 'ok', $appPath);

                $this->etapa = 'Runtime';
                AtualizacaoLog::line('Runtime', 'inicio', $appPath);
                $runtimePending = $this->stageDesktopRuntimeUpdate($source, $appPath, $version);
                AtualizacaoLog::line('Runtime', $runtimePending ? 'staged' : 'ausente (ok)', $appPath);

                // Codigo novo ja esta em disco: continua num processo PHP fresco
                // (o processo atual ainda tem as classes antigas em memoria).
                return $this->continueAfterCopyInFreshProcess($appPath, $version);
            }

            // Estacao (apply iniciado manualmente ou por codigo antigo): so segue a versao exata do servidor.
            if (NodeRole::estacao()) {
                $this->validarEstacao($version, $appPath);
            }

            $serverExe = $this->desktopPendingRoot($appPath)
                .DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'UnitecErpServer.exe';
            $runtimePending = is_file($serverExe);
            if (! $runtimePending) {
                $this->etapa = 'Runtime';
                AtualizacaoLog::line('Runtime', 're-stage apos copia', $appPath);
                $runtimePending = $this->stageDesktopRuntimeUpdate($source, $appPath, $version);
                AtualizacaoLog::line('Runtime', $runtimePending ? 'staged' : 'ausente (ok)', $appPath);
            } else {
                AtualizacaoLog::line('Runtime', 'pending ja staged', $appPath);
            }

            $this->etapa = 'Pacotes';
            AtualizacaoLog::line('Pacotes', 'inicio', $appPath);
            self::writeProgress($appPath, [
                'state' => 'discovering',
                'percent' => 86,
                'done' => 0,
                'total' => 0,
                'message' => 'Atualizando pacotes do Laravel…',
            ]);
            $this->purgeForbiddenDevVendorResidues($appPath);
            $this->clearCompiledViewsSafely($appPath);
            $this->rediscoverPackagesViaCli($appPath);
            AtualizacaoLog::line('Pacotes', 'ok', $appPath);

            if ($deviceDistInPackage) {
                try {
                    DeviceServiceLauncher::ensureRunning();
                } catch (\Throwable $e) {
                    Log::warning('Nao foi possivel religar Device Service apos update: '.$e->getMessage());
                }
            }

            $this->etapa = 'Migrate';
            AtualizacaoLog::line('Migrate', 'inicio', $appPath);
            self::writeProgress($appPath, [
                'state' => 'migrating',
                'percent' => 88,
                'done' => 0,
                'total' => 0,
                'message' => 'Atualizando banco de dados…',
            ]);
            // Migrate via CLI (código/vendor mistos no processo do apply).
            // Com --force, App\Console\Commands\MigrateCommand (código novo após Copia)
            // aplica modo tolerante a tabela/coluna já existente.
            app(PendingMigrationsGuard::class)->invalidate();
            if (NodeRole::estacao()) {
                // Estacao nunca migra: o servidor ja aplicou. Aqui so confirma (somente leitura) que banco e codigo batem.
                AtualizacaoLog::line('Migrate', 'estacao: migrate pulado (somente o servidor migra)', $appPath);
            } else {
                $this->runCliArtisan($appPath, 'migrate --force');
            }
            $this->assertSchemaFullyMigrated($appPath);
            AtualizacaoLog::line('Migrate', 'ok pending=0', $appPath);

            /** @var list<array{command: string, percent: int, message: string, critical?: bool}> $cacheSteps */
            $cacheSteps = [
                ['command' => 'optimize:clear', 'percent' => 94, 'message' => 'Finalizando caches…'],
                ['command' => 'package:discover', 'percent' => 94, 'message' => 'Finalizando caches…', 'critical' => true],
                ['command' => 'config:cache', 'percent' => 95, 'message' => 'Finalizando caches…'],
                ['command' => 'route:cache', 'percent' => 96, 'message' => 'Finalizando caches…'],
                ['command' => 'view:cache', 'percent' => 97, 'message' => 'Finalizando caches…'],
                // Síncrono (não background): optimize:clear apaga o cache Filament; sem isto o ERP fica lento.
                ['command' => 'unitec:filament-cache --force', 'percent' => 97, 'message' => 'Gerando cache Filament…', 'critical' => true],
            ];

            $this->etapa = 'Caches';
            AtualizacaoLog::line('Caches', 'inicio', $appPath);
            foreach ($cacheSteps as $step) {
                self::writeProgress($appPath, [
                    'state' => 'caching',
                    'percent' => $step['percent'],
                    'done' => 0,
                    'total' => 0,
                    'message' => $step['message'],
                ]);

                $critical = (bool) ($step['critical'] ?? false)
                    || str_starts_with(trim($step['command']), 'package:discover');
                $isOptimizeClear = str_starts_with(trim($step['command']), 'optimize:clear');

                try {
                    if ($isOptimizeClear) {
                        $this->preserveLicencaAutorizacao($appPath);
                    }

                    if (str_starts_with(trim($step['command']), 'package:discover')) {
                        $this->purgeForbiddenDevVendorResidues($appPath);
                        $this->rediscoverPackagesViaCli($appPath);
                    } elseif (str_starts_with(trim($step['command']), 'view:cache')) {
                        $this->clearCompiledViewsSafely($appPath);
                        $this->runCliArtisan($appPath, $step['command']);
                    } else {
                        // Sempre CLI novo — nunca Artisan::call no processo do apply.
                        $this->runCliArtisan($appPath, $step['command']);
                    }

                    if ($isOptimizeClear) {
                        $this->rehydrateLicencaAutorizacao($appPath);
                    }
                } catch (\Throwable $e) {
                    AtualizacaoLog::line('Caches', $step['command'].' falhou: '.$e->getMessage(), $appPath);
                    if ($critical) {
                        throw $e;
                    }
                    // config/route/view cache ausente nao impede boot; ainda assim logamos.
                    Log::warning('Cache pos-atualizacao ('.$step['command'].'): '.$e->getMessage());
                }
            }
            AtualizacaoLog::line('Caches', 'ok', $appPath);

            $installedAfterCopy = ErpUpdateService::readInstalledVersion($appPath);
            if ($version !== 'desconhecida' && strcasecmp($installedAfterCopy, $version) !== 0) {
                throw new RuntimeException(
                    'Versão em disco ('.$installedAfterCopy.') difere do pacote ('.$version.') após a cópia.'
                );
            }
            AtualizacaoLog::line('Versao', 'disco='.$installedAfterCopy.' pacote='.$version, $appPath);

            // Runtime obrigatório: só conclui após status persistente completed/skipped_newer do PS1.
            if ($runtimePending) {
                $this->etapa = 'RuntimeApply';
                self::writeProgress($appPath, [
                    'state' => 'runtime',
                    'percent' => 97,
                    'done' => 0,
                    'total' => 0,
                    'message' => 'Aplicando runtime desktop (reinício do serviço)…',
                ]);
                $this->applyAndWaitDesktopRuntime($appPath, $version);
            }

            $this->etapa = 'Health';
            self::writeProgress($appPath, [
                'state' => 'finalizing',
                'percent' => 98,
                'done' => 0,
                'total' => 0,
                'message' => 'Verificando saúde do ERP (versão '.$version.')…',
            ]);
            // Runtime já aplicado (ou ausente): não reagendar PS1 no recover.
            $this->ensureHealthyOrRecover($appPath, $version, false);

            $installedFinal = ErpUpdateService::readInstalledVersion($appPath);
            if ($version !== 'desconhecida' && strcasecmp($installedFinal, $version) !== 0) {
                throw new RuntimeException(
                    'Versão final em disco ('.$installedFinal.') difere do pacote ('.$version.').'
                );
            }

            // Gateway WhatsApp: zip padronizado (gateway-deps.zip). Etapa NÃO crítica: o ERP conclui mesmo se falhar.
            $this->etapa = 'WhatsApp';
            self::writeProgress($appPath, [
                'state' => 'finalizing',
                'percent' => 99,
                'done' => 0,
                'total' => 0,
                'message' => 'Atualizando o gateway do WhatsApp…',
            ]);
            AtualizacaoLog::line('WhatsApp', 'inicio gateway-upgrade', $appPath);
            try {
                $saida = $this->runCliArtisanCapture(
                    $appPath,
                    ['unitec:whatsapp-gateway-upgrade', '--apply'],
                    self::WHATSAPP_UPGRADE_ESPERA_SEGUNDOS,
                );
                $linha = trim($saida['stdout'] !== '' ? $saida['stdout'] : $saida['stderr']);
                $resultado = 'desconhecido';

                if (! $saida['segundo_plano'] && preg_match('/\[([a-z_]+)\]/u', $linha, $m) === 1) {
                    $resultado = $m[1];
                }

                if ($saida['segundo_plano']) {
                    AtualizacaoLog::line(
                        'WhatsApp',
                        'em segundo plano (nao critico) apos '.self::WHATSAPP_UPGRADE_ESPERA_SEGUNDOS
                        .' s; resultado em storage/logs/whatsapp-gateway-upgrade.log',
                        $appPath,
                    );
                } elseif ($saida['code'] === 0 && $resultado === 'atualizado') {
                    AtualizacaoLog::line('WhatsApp', 'atualizado — '.$linha, $appPath);
                } else {
                    AtualizacaoLog::line(
                        'WhatsApp',
                        'NAO atualizado (nao critico) resultado='.$resultado
                        .' exit='.$saida['code'].' — '.$linha,
                        $appPath,
                    );
                }
            } catch (\Throwable $e) {
                AtualizacaoLog::line('WhatsApp', 'NAO atualizado (nao critico) — '.$e->getMessage(), $appPath);
            }

            // Servidor: so agora publica a versao para as estacoes (arquivos + banco + runtime + health OK).
            $this->etapa = 'Estado';
            if (NodeRole::servidor()) {
                AmbienteEstado::concluir($installedFinal !== '' ? $installedFinal : $version);
                AtualizacaoLog::line('Estado', 'servidor: versao '.$version.' publicada para as estacoes', $appPath);
            }
            $this->limparFlagEstacao();
            $this->limparMarcadoresAntigos($appPath);

            $this->etapa = 'Limpeza';
            AtualizacaoLog::line('Limpeza', 'inicio', $appPath);
            AtualizacaoPasta::clear($appPath);
            AtualizacaoLog::line('Limpeza', 'ok', $appPath);

            self::writeProgress($appPath, [
                'state' => 'completed',
                'percent' => 100,
                'done' => 0,
                'total' => 0,
                'message' => 'Atualização concluída.',
                'target_version' => $version,
            ]);

            // Cache Filament já gerado de forma síncrona nos cacheSteps (unitec:filament-cache --force).
            // Não disparar background aqui: evitava corrida e podia mascarar falha.

            AtualizacaoLog::line('Concluida', 'versao='.$version, $appPath);

            return $version;
        } catch (\Throwable $e) {
            $hint = $e->getMessage();
            if (! str_contains(mb_strtolower($hint), 'reparar sistema')) {
                $hint .= ' Rode Reparar Sistema.bat se o ERP continuar em HTTP 500.';
            }

            self::writeProgress($appPath, [
                'state' => 'failed',
                'percent' => (int) (self::readProgress($appPath)['percent'] ?? 0),
                'done' => 0,
                'total' => 0,
                'message' => 'Falha ao aplicar atualização.',
                'error' => $hint,
            ]);

            AtualizacaoLog::line('Falha', 'etapa='.$this->etapa.' '.$hint, $appPath);

            throw new RuntimeException($hint, (int) $e->getCode(), $e);
        } finally {
            $this->liberarLockApply();
        }
    }

    // ------------------------------------------------------------------ papel / portal

    /**
     * Antes de tocar em qualquer arquivo. Servidor: portal libera a atualizacao oficial (fail-closed).
     * Estacao: nao consulta o portal; so segue a versao exata que o servidor ja aplicou.
     */
    private function verificarPapelEPortal(string $version, string $appPath): void
    {
        $this->etapa = 'Autorizacao';

        if (NodeRole::estacao()) {
            $this->validarEstacao($version, $appPath);

            return;
        }

        $autorizacao = AtualizacaoAutorizacao::verificar(forcar: true);
        AtualizacaoLog::line('Autorizacao', ($autorizacao['ok'] ? 'liberada' : 'negada').': '.$autorizacao['motivo'], $appPath);
        if (! $autorizacao['ok']) {
            throw new RuntimeException('Atualização não autorizada pelo portal. '.$autorizacao['motivo']);
        }
    }

    private function validarEstacao(string $version, string $appPath): void
    {
        $this->etapa = 'Estacao';
        $row = AmbienteEstado::ler(true);

        $versaoServidor = $row === null ? '' : trim((string) ($row['versao_schema'] ?? ''));
        if ($versaoServidor === '') {
            throw new RuntimeException('O servidor ainda não publicou a versão aplicada. Atualize o servidor primeiro; a estação só acompanha a versão dele.');
        }

        if (AtualizacaoPasta::compareVersions($version, $versaoServidor) !== 0) {
            throw new RuntimeException(
                'A estação só acompanha a versão aplicada no servidor (servidor='.$versaoServidor.', pacote='.$version.').'
            );
        }

        AtualizacaoLog::line('Estacao', 'acompanhando servidor na versao '.$versaoServidor, $appPath);
    }

    /** Remove marcadores das versoes 288/289 (nao sao mais lidos; so higiene). */
    private function limparMarcadoresAntigos(string $appPath): void
    {
        foreach (['atualizacao-em-curso.json', 'atualizacao-retomada.json'] as $nome) {
            @unlink(rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.$nome);
        }
    }

    /**
     * true se ha um apply VIVO neste PC (o flock e liberado pelo SO se o processo morrer, p.ex. queda de energia;
     * por isso o progress.json "em andamento" sozinho nao prova nada).
     */
    public static function emExecucao(?string $appPath = null): bool
    {
        $path = rtrim($appPath ?: base_path(), '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'atualizacao-apply.lock';
        if (! is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }

        $livre = flock($handle, LOCK_EX | LOCK_NB);
        if ($livre) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return ! $livre;
    }

    /** Uma atualizacao por vez neste PC. O processo --after-copy herda a posse do processo pai. */
    private function adquirirLockApply(string $appPath): void
    {
        $herdado = getenv(self::ENV_LOCK_HELD);
        if (is_string($herdado) && $herdado === '1') {
            return;
        }

        $path = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'atualizacao-apply.lock';
        File::ensureDirectoryExists(dirname($path));
        $handle = @fopen($path, 'c');

        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new RuntimeException('Já existe uma atualização em andamento neste computador.');
        }

        $this->lockApply = $handle;
    }

    private function liberarLockApply(): void
    {
        if (is_resource($this->lockApply)) {
            flock($this->lockApply, LOCK_UN);
            fclose($this->lockApply);
        }

        $this->lockApply = null;
    }

    private function limparFlagEstacao(): void
    {
        try {
            @unlink(base_path((string) config('unitec.atualizacao.estacao_flag', 'storage/app/private/update-now.flag')));
        } catch (\Throwable) {
        }
    }

    private function copyTree(string $sourceRoot, string $targetRoot): void
    {
        $excludeDirs = [
            'bin',
            'storage',
            'tools',
            'installer',
            // Aplicado em applyDesktopRuntimeUpdate (FrankenPHP + UnitecErpServer).
            'runtime-update',
            'node_modules',
            '.git',
            'dist',
            '.cursor',
            '.idea',
            '.vscode',
            'atualizacao',
            'staging',
            'tests',
            'docs',
            // Migracoes one-off (SCV etc.): nunca aplicar no cliente.
            'migracoes',
        ];

        $excludeFiles = [
            '.env',
            '.env.backup',
            '.env.production',
            'ready.json',
            'manifest.json',
            'composer.phar',
        ];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        /** @var list<array{source: string, relative: string}> $files */
        $files = [];

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $full = $item->getPathname();
            $relative = ltrim(str_replace('\\', '/', substr($full, strlen($sourceRoot))), '/');
            if ($relative === '' || $relative === 'ready.json' || $relative === 'manifest.json') {
                continue;
            }

            $parts = explode('/', $relative);
            $top = $parts[0] ?? '';
            if (in_array($top, $excludeDirs, true)) {
                continue;
            }

            $base = basename($relative);
            if (in_array($base, $excludeFiles, true)) {
                continue;
            }

            // Residuo de cache do Windows (nao e dependencia do ERP).
            if ($relative === 'public/%SystemDrive%' || str_starts_with($relative, 'public/%SystemDrive%/')) {
                continue;
            }

            // Nunca copiar cache de bootstrap do pacote (packages.php com Pail etc.).
            if (str_starts_with($relative, 'bootstrap/cache/') && str_ends_with($relative, '.php')) {
                continue;
            }

            // DLL do OpenSSL (legacy provider) fica carregada com o PHP no ar —
            // copy() falha no Windows. Mantém a do cliente; .cnf continua atualizando.
            if ($this->isOpenSslProviderBinary($relative)) {
                continue;
            }

            $files[] = ['source' => $full, 'relative' => $relative];
        }

        $total = count($files);
        $step = max(1, (int) ceil(max(1, $total) / 100));
        $copied = 0;
        $skipped = 0;

        self::writeProgress($targetRoot, [
            'state' => 'copying',
            'percent' => 5,
            'done' => 0,
            'total' => $total,
            'message' => 'Copiando arquivos…',
        ]);

        foreach ($files as $index => $entry) {
            $relative = $entry['relative'];
            $full = $entry['source'];
            $relativeDest = GatewayUpdateLayout::devePreservarCodigoVivo($relative, $targetRoot)
                ? GatewayUpdateLayout::incomingRelative(basename($relative))
                : $relative;
            $dest = $targetRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativeDest);

            if ($this->arquivoDestinoIdentico($full, $dest)) {
                $skipped++;
            } else {
                File::ensureDirectoryExists(dirname($dest));
                if (! @copy($full, $dest)) {
                    throw new RuntimeException('Falha ao copiar: '.$relative);
                }
                $copied++;
            }

            $done = $index + 1;
            if ($done === $total || $done % $step === 0) {
                $percent = 5 + (int) floor(($done / max(1, $total)) * 80);
                self::writeProgress($targetRoot, [
                    'state' => 'copying',
                    'percent' => min(85, $percent),
                    'done' => $done,
                    'total' => $total,
                    'message' => 'Copiando arquivos…',
                ]);
            }
        }

        AtualizacaoLog::line(
            'Copia',
            'comparados='.$total.' copiados='.$copied.' iguais='.$skipped,
            $targetRoot,
        );
    }

    /**
     * Destino so e poupado quando tamanho e conteudo batem com a origem.
     * Arquivo ausente, truncado ou corrompido volta a ser copiado.
     * Arquivo pequeno e lido de uma vez; arquivo grande e comparado em blocos de 1 MiB.
     */
    private function arquivoDestinoIdentico(string $origem, string $destino): bool
    {
        clearstatcache(false, $origem);
        clearstatcache(false, $destino);

        if (! is_file($origem) || ! is_file($destino)) {
            return false;
        }

        $tamanhoOrigem = @filesize($origem);
        $tamanhoDestino = @filesize($destino);
        if ($tamanhoOrigem === false || $tamanhoDestino === false || $tamanhoOrigem !== $tamanhoDestino) {
            return false;
        }

        if ($tamanhoOrigem === 0) {
            return true;
        }

        // Arquivos pequenos (a maioria do vendor): uma leitura, sem buffer extra.
        if ($tamanhoOrigem <= 65536) {
            $conteudoOrigem = @file_get_contents($origem);
            $conteudoDestino = @file_get_contents($destino);

            return $conteudoOrigem !== false
                && $conteudoDestino !== false
                && $conteudoOrigem === $conteudoDestino;
        }

        $origemHandle = @fopen($origem, 'rb');
        $destinoHandle = @fopen($destino, 'rb');
        if ($origemHandle === false || $destinoHandle === false) {
            if (is_resource($origemHandle)) {
                fclose($origemHandle);
            }
            if (is_resource($destinoHandle)) {
                fclose($destinoHandle);
            }

            return false;
        }

        $iguais = true;
        try {
            while (true) {
                $blocoOrigem = fread($origemHandle, 1048576);
                $blocoDestino = fread($destinoHandle, 1048576);
                if ($blocoOrigem === false || $blocoDestino === false) {
                    $iguais = false;
                    break;
                }
                if ($blocoOrigem !== $blocoDestino) {
                    $iguais = false;
                    break;
                }
                if ($blocoOrigem === '') {
                    break;
                }
            }
        } finally {
            fclose($origemHandle);
            fclose($destinoHandle);
        }

        return $iguais;
    }

    private static function progressPath(?string $appPath = null): string
    {
        $root = rtrim($appPath ?: base_path(), '\\/');

        return $root.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'
            .DIRECTORY_SEPARATOR.'atualizacao-apply-progress.json';
    }

    /**
     * @param  array{state: string, percent: int, done: int, total: int, message: string, run_id?: string, target_version?: string, error?: string}  $progress
     */
    private static function writeProgress(?string $appPath, array $progress, bool $preserveIdentity = true): void
    {
        try {
            $path = self::progressPath($appPath);
            File::ensureDirectoryExists(dirname($path));

            if ($preserveIdentity && is_file($path)) {
                try {
                    $current = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($current)) {
                        if (! isset($progress['run_id']) && isset($current['run_id'])) {
                            $progress['run_id'] = (string) $current['run_id'];
                        }
                        if (! array_key_exists('target_version', $progress) && isset($current['target_version'])) {
                            $progress['target_version'] = (string) $current['target_version'];
                        }
                    }
                } catch (\Throwable) {
                }
            }

            $progress['updated_at'] = now()->toIso8601String();
            file_put_contents(
                $path,
                json_encode($progress, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                LOCK_EX
            );
        } catch (\Throwable $e) {
            Log::warning('Falha ao gravar progresso da atualização.', ['message' => $e->getMessage()]);
        }
    }

    /**
     * @return array{state: string, percent: int, done: int, total: int, message: string}
     */
    private static function idleProgress(): array
    {
        return [
            'state' => 'idle',
            'percent' => 0,
            'done' => 0,
            'total' => 0,
            'message' => 'Aguardando atualização.',
        ];
    }

    private function isOpenSslProviderBinary(string $relative): bool
    {
        $normalized = strtolower(str_replace('\\', '/', $relative));
        if (! str_starts_with($normalized, 'resources/ssl/openssl/')) {
            return false;
        }

        return (bool) preg_match('/\.(dll|so|dylib)$/', $normalized);
    }

    /**
     * Apaga packages.php e services.php com retry. Falha se o arquivo continuar existindo.
     */
    private function deletePackageDiscoveryCaches(string $appPath): void
    {
        $cache = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache';
        if (! is_dir($cache)) {
            if (! @mkdir($cache, 0775, true) && ! is_dir($cache)) {
                throw new RuntimeException('Nao foi possivel criar bootstrap/cache.');
            }
        }

        foreach (['packages.php', 'services.php'] as $file) {
            $path = $cache.DIRECTORY_SEPARATOR.$file;
            if (! is_file($path)) {
                continue;
            }

            $removed = false;
            for ($i = 0; $i < 8; $i++) {
                if (@unlink($path)) {
                    clearstatcache(true, $path);
                    if (! is_file($path)) {
                        $removed = true;
                        break;
                    }
                }
                usleep(250_000);
                clearstatcache(true, $path);
                if (! is_file($path)) {
                    $removed = true;
                    break;
                }
            }

            clearstatcache(true, $path);
            if (! $removed || is_file($path)) {
                throw new RuntimeException(
                    'Nao foi possivel remover bootstrap/cache/'.$file
                    .' (arquivo em uso). Feche o ERP/FrankenPHP e rode Reparar Sistema.bat.'
                );
            }
        }
    }

    /**
     * package:discover somente via PHP CLI (processo novo), com validação anti-DEV.
     */
    private function rediscoverPackagesViaCli(string $appPath): void
    {
        $this->purgeForbiddenDevVendorResidues($appPath);
        $this->deletePackageDiscoveryCaches($appPath);
        $this->runCliArtisan($appPath, 'package:discover --ansi');
        $hits = $this->findForbiddenDevMarkersInManifest($appPath);
        if ($hits === []) {
            // services.php antigo pode ainda listar Pail mesmo com packages.php limpo.
            $this->sanitizeBootstrapCacheManifests($appPath);
            return;
        }

        AtualizacaoLog::line(
            'Pacotes',
            'manifesto com providers DEV: '.implode(', ', $hits).' — limpando e rediscover',
            $appPath,
        );
        Log::warning('packages.php continha providers DEV apos discover', ['hits' => $hits]);

        $this->purgeForbiddenDevVendorResidues($appPath);
        $this->deletePackageDiscoveryCaches($appPath);
        $this->runCliArtisan($appPath, 'package:discover --ansi');
        $this->sanitizeBootstrapCacheManifests($appPath);
        $hitsAgain = $this->findForbiddenDevMarkersInManifest($appPath);
        if ($hitsAgain !== []) {
            throw new RuntimeException(
                'packages.php continua com providers DEV ('.implode(', ', $hitsAgain)
                .') apos rediscover. Rode Reparar Sistema.bat.'
            );
        }
    }

    /**
     * Remove leftovers de require-dev (ex.: vendor/laravel/pail) que o copyTree não apaga.
     * Sem isso, package:discover reintroduz PailServiceProvider e o HTTP 500 volta.
     */
    private function purgeForbiddenDevVendorResidues(string $appPath): void
    {
        $root = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'vendor';
        $dirs = [
            'laravel'.DIRECTORY_SEPARATOR.'pail',
            'laravel'.DIRECTORY_SEPARATOR.'pao',
            'laravel'.DIRECTORY_SEPARATOR.'sail',
            'nunomaduro'.DIRECTORY_SEPARATOR.'collision',
            'filp'.DIRECTORY_SEPARATOR.'whoops',
            'phpunit'.DIRECTORY_SEPARATOR.'phpunit',
        ];

        foreach ($dirs as $rel) {
            $path = $root.DIRECTORY_SEPARATOR.$rel;
            if (! is_dir($path)) {
                continue;
            }
            try {
                File::deleteDirectory($path);
                AtualizacaoLog::line('Pacotes', 'removido residuo DEV vendor/'.$rel, $appPath);
            } catch (\Throwable $e) {
                AtualizacaoLog::line(
                    'Pacotes',
                    'falha ao remover vendor/'.$rel.': '.$e->getMessage(),
                    $appPath,
                );
            }
        }
    }

    /**
     * Esvazia storage/framework/views sem unlink arquivo-a-arquivo (Windows code:5).
     */
    private function clearCompiledViewsSafely(string $appPath): void
    {
        $views = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'
            .DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'views';

        try {
            (new WindowsSafeFilesystem)->clearCompiledViewsDirectory($views);
            AtualizacaoLog::line('Caches', 'views compiladas limpas (safe)', $appPath);
        } catch (\Throwable $e) {
            AtualizacaoLog::line('Caches', 'limpeza safe de views: '.$e->getMessage(), $appPath);
        }
    }

    /**
     * Materializa cache Laravel de licença → storage/app/licenca antes do cache:clear.
     */
    private function preserveLicencaAutorizacao(string $appPath): void
    {
        try {
            $count = app(LicencaRemotaService::class)->preserveBeforeOptimizeClear(null, $appPath);
            AtualizacaoLog::line('Licenca', 'autorizacao preservada (arquivos≈'.$count.')', $appPath);
        } catch (\Throwable $e) {
            AtualizacaoLog::line('Licenca', 'preserve falhou: '.$e->getMessage(), $appPath);
            Log::warning('erp.licenca.preserve_before_optimize_clear', ['message' => $e->getMessage()]);
        }
    }

    /**
     * Rehidrata cache curto de licença a partir dos arquivos persistentes.
     */
    private function rehydrateLicencaAutorizacao(string $appPath): void
    {
        try {
            $count = app(LicencaRemotaService::class)->rehydrateAfterOptimizeClear(null, $appPath);
            AtualizacaoLog::line('Licenca', 'autorizacao rehidratada no cache ('.$count.')', $appPath);
        } catch (\Throwable $e) {
            AtualizacaoLog::line('Licenca', 'rehydrate falhou: '.$e->getMessage(), $appPath);
            Log::warning('erp.licenca.rehydrate_after_optimize_clear', ['message' => $e->getMessage()]);
        }
    }

    /**
     * Remove providers/pacotes DEV de packages.php e services.php se ainda restarem.
     */
    private function sanitizeBootstrapCacheManifests(string $appPath): void
    {
        $cache = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'cache';
        foreach (['packages.php', 'services.php'] as $file) {
            $path = $cache.DIRECTORY_SEPARATOR.$file;
            if (! is_file($path)) {
                continue;
            }

            $manifest = $this->loadPhpManifestArray($path);
            if ($manifest === null) {
                if ($this->rawManifestLooksForbidden((string) file_get_contents($path))) {
                    @unlink($path);
                    AtualizacaoLog::line('Pacotes', 'apagado '.$file.' invalido com marcadores DEV', $appPath);
                }
                continue;
            }

            if (! $this->manifestArrayHasForbiddenDev($manifest) && ! $this->rawManifestLooksForbidden((string) file_get_contents($path))) {
                continue;
            }

            $clean = $this->stripForbiddenDevFromManifestArray($manifest);
            $export = '<?php return '.var_export($clean, true).';'."\n";
            try {
                (new WindowsSafeFilesystem)->replace($path, $export);
                $this->invalidatePhpManifestCache($path);
                AtualizacaoLog::line('Pacotes', 'sanitizado '.$file.' (providers DEV removidos)', $appPath);
            } catch (\Throwable $e) {
                @unlink($path);
                $this->invalidatePhpManifestCache($path);
                AtualizacaoLog::line(
                    'Pacotes',
                    'falha ao sanitizar '.$file.' — removido: '.$e->getMessage(),
                    $appPath,
                );
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadPhpManifestArray(string $path): ?array
    {
        $this->invalidatePhpManifestCache($path);
        if (! is_file($path)) {
            return null;
        }

        /** @var mixed $manifest */
        $manifest = (static function (string $file) {
            return include $file;
        })($path);

        return is_array($manifest) ? $manifest : null;
    }

    private function invalidatePhpManifestCache(string $path): void
    {
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    private function rawManifestLooksForbidden(string $raw): bool
    {
        if ($raw === '') {
            return false;
        }

        foreach (self::FORBIDDEN_DEV_PACKAGE_NAMES as $name) {
            if (str_contains($raw, $name)) {
                return true;
            }
        }

        // Arquivo PHP escapa barra: Laravel\\Pail\\ — procurar tokens estáveis.
        foreach (['PailServiceProvider', 'PaoServiceProvider', 'SailServiceProvider', 'Collision\\\\Adapters', 'Collision\\Adapters'] as $token) {
            if (str_contains($raw, $token)) {
                return true;
            }
        }

        foreach (self::FORBIDDEN_DEV_PROVIDER_NEEDLES as $needle) {
            if (str_contains($raw, $needle) || str_contains($raw, str_replace('\\', '\\\\', $needle))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function manifestArrayHasForbiddenDev(array $manifest): bool
    {
        $packages = is_array($manifest['packages'] ?? null) ? $manifest['packages'] : [];
        foreach (array_keys($packages) as $name) {
            if (in_array(strtolower((string) $name), self::FORBIDDEN_DEV_PACKAGE_NAMES, true)) {
                return true;
            }
        }

        foreach (['providers', 'eager', 'deferred'] as $key) {
            if (! isset($manifest[$key]) || ! is_array($manifest[$key])) {
                continue;
            }
            foreach ($manifest[$key] as $k => $v) {
                $class = is_string($k) && ! is_int($k) ? (string) $k : (is_string($v) ? $v : '');
                if ($class !== '' && $this->isForbiddenDevProviderClass($class)) {
                    return true;
                }
            }
        }

        if (isset($manifest['when']) && is_array($manifest['when'])) {
            foreach (array_keys($manifest['when']) as $provider) {
                if ($this->isForbiddenDevProviderClass((string) $provider)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function stripForbiddenDevFromManifestArray(array $manifest): array
    {
        if (isset($manifest['packages']) && is_array($manifest['packages'])) {
            foreach (array_keys($manifest['packages']) as $name) {
                if (in_array(strtolower((string) $name), self::FORBIDDEN_DEV_PACKAGE_NAMES, true)) {
                    unset($manifest['packages'][$name]);
                }
            }
        }

        foreach (['providers', 'eager'] as $key) {
            if (! isset($manifest[$key]) || ! is_array($manifest[$key])) {
                continue;
            }
            $manifest[$key] = array_values(array_filter(
                $manifest[$key],
                fn ($item) => is_string($item) && ! $this->isForbiddenDevProviderClass($item)
            ));
        }

        if (isset($manifest['deferred']) && is_array($manifest['deferred'])) {
            foreach ($manifest['deferred'] as $service => $provider) {
                if (is_string($provider) && $this->isForbiddenDevProviderClass($provider)) {
                    unset($manifest['deferred'][$service]);
                }
            }
        }

        if (isset($manifest['when']) && is_array($manifest['when'])) {
            foreach (array_keys($manifest['when']) as $provider) {
                if ($this->isForbiddenDevProviderClass((string) $provider)) {
                    unset($manifest['when'][$provider]);
                }
            }
        }

        return $manifest;
    }

    private function isForbiddenDevProviderClass(string $class): bool
    {
        $class = ltrim($class, '\\');
        foreach (self::FORBIDDEN_DEV_PROVIDER_NEEDLES as $needle) {
            if (str_starts_with($class, $needle) || str_contains($class, rtrim($needle, '\\'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function findForbiddenDevMarkersInManifest(string $appPath): array
    {
        $cache = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'bootstrap'
            .DIRECTORY_SEPARATOR.'cache';
        $hits = [];

        foreach (['packages.php', 'services.php'] as $file) {
            $path = $cache.DIRECTORY_SEPARATOR.$file;
            if (! is_file($path)) {
                continue;
            }

            $raw = (string) file_get_contents($path);
            if ($this->rawManifestLooksForbidden($raw)) {
                foreach (self::FORBIDDEN_DEV_PACKAGE_NAMES as $name) {
                    if (str_contains($raw, $name)) {
                        $hits[] = $file.':'.$name;
                    }
                }
                foreach (['PailServiceProvider', 'PaoServiceProvider', 'SailServiceProvider'] as $token) {
                    if (str_contains($raw, $token)) {
                        $hits[] = $file.':'.$token;
                    }
                }
            }

            $manifest = $this->loadPhpManifestArray($path);
            if ($manifest === null) {
                continue;
            }

            $packages = is_array($manifest['packages'] ?? null) ? $manifest['packages'] : [];
            foreach (array_keys($packages) as $name) {
                $lower = strtolower((string) $name);
                if (in_array($lower, self::FORBIDDEN_DEV_PACKAGE_NAMES, true)) {
                    $hits[] = $file.':'.$lower;
                }
            }

            foreach (['providers', 'eager', 'deferred'] as $key) {
                if (! isset($manifest[$key]) || ! is_array($manifest[$key])) {
                    continue;
                }
                foreach ($manifest[$key] as $k => $v) {
                    $class = is_string($k) && ! is_int($k) ? (string) $k : (is_string($v) ? $v : '');
                    if ($class === '') {
                        continue;
                    }
                    $class = ltrim($class, '\\');
                    if ($this->isForbiddenDevProviderClass($class)) {
                        $hits[] = $file.':'.$class;
                    }
                }
            }
        }

        return array_values(array_unique($hits));
    }

    /**
     * Aguarda /api/health com HTTP 2xx + status=ok + version=alvo.
     * Em HTTP 500 tenta recuperação (máx. 2 ciclos). Versão antiga ≠ sucesso.
     */
    private function ensureHealthyOrRecover(string $appPath, string $expectedVersion, bool $runtimePending): void
    {
        $expectedVersion = trim($expectedVersion);
        $maxAttempts = $runtimePending ? 90 : 40;
        $delayMs = 500;
        $maxRecoveries = 2;
        $recoveries = 0;
        $result = [
            'ok' => false,
            'status' => null,
            'body' => '',
            'message' => 'Sem tentativas.',
            'health_status' => null,
            'health_version' => null,
        ];

        for ($cycle = 0; $cycle <= $maxRecoveries; $cycle++) {
            $result = $this->waitForHealth($expectedVersion, $maxAttempts, $delayMs);
            if ($result['ok']) {
                AtualizacaoLog::line(
                    'Health',
                    'OK http='.(string) ($result['status'] ?? 200)
                    .' status='.(string) ($result['health_status'] ?? '')
                    .' version='.(string) ($result['health_version'] ?? '')
                    .' (alvo='.$expectedVersion.')',
                    $appPath,
                );

                return;
            }

            $status = $result['status'];
            $isHttp500 = $status === 500;
            $canRecover = $isHttp500 && $recoveries < $maxRecoveries;

            AtualizacaoLog::line(
                'Health',
                'falhou status='.($status === null ? 'sem-resposta' : (string) $status)
                .' health_version='.(string) ($result['health_version'] ?? '')
                .' alvo='.$expectedVersion
                .' msg='.mb_substr($result['message'] ?? '', 0, 200),
                $appPath,
            );

            if (! $canRecover) {
                break;
            }

            $recoveries++;
            self::writeProgress($appPath, [
                'state' => 'finalizing',
                'percent' => 98,
                'done' => 0,
                'total' => 0,
                'message' => 'Recuperando caches do Laravel…',
            ]);
            AtualizacaoLog::line(
                'Health',
                'recuperacao automatica '.$recoveries.'/'.$maxRecoveries
                .' (del packages/services + package:discover + caches CLI)',
                $appPath,
            );

            $this->purgeForbiddenDevVendorResidues($appPath);
            $this->clearCompiledViewsSafely($appPath);
            $this->rediscoverPackagesViaCli($appPath);
            $this->preserveLicencaAutorizacao($appPath);
            try {
                $this->runCliArtisan($appPath, 'optimize:clear');
            } catch (\Throwable $e) {
                AtualizacaoLog::line('Health', 'optimize:clear na recuperacao: '.$e->getMessage(), $appPath);
            }
            $this->rehydrateLicencaAutorizacao($appPath);
            $this->purgeForbiddenDevVendorResidues($appPath);
            $this->rediscoverPackagesViaCli($appPath);
            foreach (['config:cache', 'route:cache', 'view:cache', 'unitec:filament-cache --force'] as $cmd) {
                try {
                    if ($cmd === 'view:cache') {
                        $this->clearCompiledViewsSafely($appPath);
                    }
                    $this->runCliArtisan($appPath, $cmd);
                } catch (\Throwable $e) {
                    AtualizacaoLog::line('Health', $cmd.' na recuperacao: '.$e->getMessage(), $appPath);
                }
            }

            if ($runtimePending) {
                AtualizacaoLog::line('Health', 'recuperacao com runtime pendente — aguardando PS1', $appPath);
                try {
                    $this->applyAndWaitDesktopRuntime($appPath, $expectedVersion);
                } catch (\Throwable $e) {
                    AtualizacaoLog::line('Health', 'runtime na recuperacao: '.$e->getMessage(), $appPath);
                }
            }

            $maxAttempts = $runtimePending ? 60 : 30;
        }

        $detail = $result['message'] ?? '';
        throw new RuntimeException(
            'ERP nao ficou saudavel apos a atualizacao (alvo='.$expectedVersion.'). '
            .$detail
            .' Rode Reparar Sistema.bat (apaga bootstrap/cache/packages.php e services.php + package:discover).'
        );
    }

    /**
     * @return array{ok: bool, status: int|null, body: string, message: string, health_status: ?string, health_version: ?string}
     */
    private function waitForHealth(string $expectedVersion, int $maxAttempts, int $delayMs): array
    {
        $last = [
            'ok' => false,
            'status' => null,
            'body' => '',
            'message' => 'Sem tentativas.',
            'health_status' => null,
            'health_version' => null,
        ];

        for ($i = 1; $i <= $maxAttempts; $i++) {
            $last = $this->probeHealth($expectedVersion);
            if ($last['ok']) {
                return $last;
            }

            // 500: sai cedo para recovery. Versao antiga continua esperando o novo runtime.
            if ($last['status'] === 500 && $i >= 3) {
                return $last;
            }

            usleep(max(100_000, $delayMs * 1000));
        }

        return $last;
    }

    /**
     * GET /api/health — sucesso só com HTTP 2xx, JSON status=ok e version=alvo.
     *
     * @return array{ok: bool, status: int|null, body: string, message: string, health_status: ?string, health_version: ?string}
     */
    private function probeHealth(string $expectedVersion = ''): array
    {
        $url = 'http://127.0.0.1:8765/api/health';
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 2.5,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nConnection: close\r\n",
            ],
        ]);

        $body = @file_get_contents($url, false, $ctx);
        $status = null;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) {
                    $status = (int) $m[1];
                    break;
                }
            }
        }

        if ($body === false && $status === null) {
            return [
                'ok' => false,
                'status' => null,
                'body' => '',
                'message' => 'Sem resposta de '.$url,
                'health_status' => null,
                'health_version' => null,
            ];
        }

        $bodyStr = is_string($body) ? $body : '';
        $parsed = $this->parseHealthPayload($bodyStr);
        $expectedVersion = trim($expectedVersion);

        $okHttp = $status !== null && $status >= 200 && $status < 300;
        $okStatus = strcasecmp((string) ($parsed['status'] ?? ''), 'ok') === 0;
        $reportedVersion = trim((string) ($parsed['version'] ?? ''));
        $okVersion = $expectedVersion === ''
            || ($reportedVersion !== '' && strcasecmp($reportedVersion, $expectedVersion) === 0);

        $ok = $okHttp && $okStatus && $okVersion;

        $message = 'OK';
        if (! $okHttp) {
            $message = 'HTTP '.($status ?? 0).' em /api/health';
        } elseif (! $okStatus) {
            $message = 'health status='.(string) ($parsed['status'] ?? 'ausente').' (esperado ok)';
        } elseif (! $okVersion) {
            $message = 'health version='.($reportedVersion !== '' ? $reportedVersion : 'ausente')
                .' (esperado '.$expectedVersion.' — runtime antigo ainda respondendo?)';
        }

        return [
            'ok' => $ok,
            'status' => $status,
            'body' => $bodyStr,
            'message' => $message,
            'health_status' => isset($parsed['status']) ? (string) $parsed['status'] : null,
            'health_version' => $reportedVersion !== '' ? $reportedVersion : null,
        ];
    }

    /**
     * @return array{status?: string, version?: string}
     */
    private function parseHealthPayload(string $body): array
    {
        if ($body === '') {
            return [];
        }

        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($data)) {
            return [];
        }

        $out = [];
        if (isset($data['status'])) {
            $out['status'] = trim((string) $data['status']);
        }
        if (isset($data['version'])) {
            $out['version'] = trim((string) $data['version']);
        }

        return $out;
    }

    /**
     * Prepara FrankenPHP + binários do UnitecErpServer em pasta pendente.
     * Não sobrescreve tools/frankenphp nem bin/ ao vivo (DLLs em uso).
     * Nunca substitui pending/manifesto mais novo por pacote mais antigo.
     */
    private function stageDesktopRuntimeUpdate(string $sourceRoot, string $appPath, string $packageVersion): bool
    {
        $runtime = rtrim($sourceRoot, '\\/').DIRECTORY_SEPARATOR.'runtime-update';
        $frankenSrc = $runtime.DIRECTORY_SEPARATOR.'frankenphp';
        $binSrc = $runtime.DIRECTORY_SEPARATOR.'bin';
        $frankenExe = $frankenSrc.DIRECTORY_SEPARATOR.'frankenphp.exe';
        $serverExe = $binSrc.DIRECTORY_SEPARATOR.'UnitecErpServer.exe';

        if (! is_dir($runtime) || ! is_file($frankenExe) || ! is_file($serverExe)) {
            Log::info('Update sem runtime-update — mantendo runtime desktop atual.');

            return false;
        }

        $installedRuntime = $this->readDesktopRuntimeMarkerVersion($appPath);
        if ($installedRuntime !== '' && $packageVersion !== 'desconhecida'
            && AtualizacaoPasta::compareVersions($installedRuntime, $packageVersion) > 0) {
            AtualizacaoLog::line(
                'Runtime',
                'instalado '.$installedRuntime.' > pacote '.$packageVersion.' — nao empilha runtime antigo',
                $appPath,
            );

            return false;
        }

        $pendingRoot = $this->desktopPendingRoot($appPath);
        $existingPendingVersion = $this->readDesktopPendingManifestVersion($appPath);
        $existingServer = $pendingRoot.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'UnitecErpServer.exe';

        if (is_file($existingServer) && $existingPendingVersion !== '' && $packageVersion !== 'desconhecida'
            && AtualizacaoPasta::compareVersions($existingPendingVersion, $packageVersion) > 0) {
            AtualizacaoLog::line(
                'Runtime',
                'pending '.$existingPendingVersion.' > pacote '.$packageVersion.' — mantem pending mais novo',
                $appPath,
            );

            return true;
        }

        self::writeProgress($appPath, [
            'state' => 'copying',
            'percent' => 84,
            'done' => 0,
            'total' => 0,
            'message' => 'Preparando runtime HTTP (FrankenPHP)…',
        ]);

        $pendingFranken = $pendingRoot.DIRECTORY_SEPARATOR.'frankenphp';
        $pendingBin = $pendingRoot.DIRECTORY_SEPARATOR.'bin';

        File::ensureDirectoryExists($pendingFranken);
        $this->copyDirectoryRecursive($frankenSrc, $pendingFranken);
        AtualizacaoLog::line('Runtime', 'frankenphp pendente em storage/app/unitec-desktop-pending/frankenphp', $appPath);

        File::ensureDirectoryExists($pendingBin);
        $this->copyDirectoryRecursive($binSrc, $pendingBin);
        AtualizacaoLog::line('Runtime', 'bin pendente em storage/app/unitec-desktop-pending/bin', $appPath);

        $this->writeDesktopPendingManifest($appPath, $packageVersion);
        $this->writeDesktopRuntimeStatus($appPath, [
            'state' => 'waiting',
            'message' => 'Runtime staged; aguardando apply.',
            'expected_version' => $packageVersion,
            'health_version' => '',
            'run_id' => trim((string) (self::readProgress($appPath)['run_id'] ?? '')),
        ]);

        return true;
    }

    /**
     * Sinaliza o PS1, aguarda status persistente (fora do pending) com run_id desta tentativa.
     */
    private function applyAndWaitDesktopRuntime(string $appPath, string $expectedVersion): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            AtualizacaoLog::line('Runtime', 'plataforma nao Windows — skip runtime desktop', $appPath);

            return;
        }

        $pendingRoot = $this->desktopPendingRoot($appPath);
        $serverExe = $pendingRoot.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'UnitecErpServer.exe';
        if (! is_file($serverExe)) {
            throw new RuntimeException('Runtime pendente incompleto (falta UnitecErpServer.exe). Pending preservado.');
        }

        $runId = trim((string) (self::readProgress($appPath)['run_id'] ?? ''));
        if ($runId === '') {
            $runId = bin2hex(random_bytes(8));
            AtualizacaoLog::line('Runtime', 'run_id ausente no progress — gerado '.$runId, $appPath);
        }

        $this->writeDesktopRuntimeStatus($appPath, [
            'state' => 'waiting',
            'message' => 'Aguardando script de runtime.',
            'expected_version' => $expectedVersion,
            'health_version' => '',
            'run_id' => $runId,
        ]);

        File::ensureDirectoryExists($pendingRoot);
        File::put($pendingRoot.DIRECTORY_SEPARATOR.'ready.signal', now()->toIso8601String());

        if (! $this->launchDesktopRuntimeUpdateScript($appPath, $expectedVersion, $runId)) {
            $this->writeDesktopRuntimeStatus($appPath, [
                'state' => 'failed',
                'message' => 'Nao foi possivel iniciar apply-desktop-runtime-update.ps1.',
                'expected_version' => $expectedVersion,
                'health_version' => '',
                'run_id' => $runId,
            ]);
            throw new RuntimeException(
                'Nao foi possivel iniciar apply-desktop-runtime-update.ps1. Pending preservado em storage/app/unitec-desktop-pending.'
            );
        }

        AtualizacaoLog::line(
            'Runtime',
            'script iniciado — aguardando desktop-runtime-status.json (versao='.$expectedVersion.' run_id='.$runId.')',
            $appPath,
        );

        $deadline = time() + 360;
        while (time() < $deadline) {
            $status = $this->readDesktopRuntimeStatus($appPath);
            $statusRunId = trim((string) ($status['run_id'] ?? ''));
            // Ignora status de outra tentativa (arquivo residual).
            if ($statusRunId !== '' && $statusRunId !== $runId) {
                usleep(500_000);

                continue;
            }

            $state = (string) ($status['state'] ?? '');
            $message = trim((string) ($status['message'] ?? ''));

            self::writeProgress($appPath, [
                'state' => 'runtime',
                'percent' => 97,
                'done' => 0,
                'total' => 0,
                'message' => $message !== ''
                    ? $message
                    : 'Aplicando runtime desktop (reinício do serviço)…',
            ]);

            if (in_array($state, ['completed', 'skipped_newer'], true)) {
                AtualizacaoLog::line('Runtime', 'status='.$state.' '.$message.' run_id='.$runId, $appPath);
                // Pending pode ja ter sido limpo pelo PS1; reforca limpeza sem tocar no status.
                $this->clearDesktopPendingFolder($appPath);

                return;
            }

            if ($state === 'failed') {
                throw new RuntimeException(
                    ($message !== '' ? $message : 'Falha ao aplicar runtime desktop.')
                    .' Pending preservado em storage/app/unitec-desktop-pending.'
                );
            }

            usleep(500_000);
        }

        $this->writeDesktopRuntimeStatus($appPath, [
            'state' => 'timeout',
            'message' => 'Timeout aguardando runtime desktop (status persistente).',
            'expected_version' => $expectedVersion,
            'health_version' => '',
            'run_id' => $runId,
        ]);

        throw new RuntimeException(
            'Timeout aguardando runtime desktop (status persistente). Pending preservado — tente novamente a mesma atualização.'
        );
    }

    private function copyDirectoryRecursive(string $sourceDir, string $destDir): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($sourceDir))), '/');
            if ($relative === '') {
                continue;
            }

            $dest = $destDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if ($item->isDir()) {
                File::ensureDirectoryExists($dest);

                continue;
            }

            if ($this->arquivoDestinoIdentico($item->getPathname(), $dest)) {
                continue;
            }

            File::ensureDirectoryExists(dirname($dest));
            if (! @copy($item->getPathname(), $dest)) {
                throw new RuntimeException('Falha ao copiar runtime: '.$relative);
            }
        }
    }

    private function launchDesktopRuntimeUpdateScript(
        string $appPath,
        string $expectedVersion = '',
        string $runId = '',
    ): bool {
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }

        $script = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'scripts'
            .DIRECTORY_SEPARATOR.'apply-desktop-runtime-update.ps1';
        if (! is_file($script)) {
            Log::warning('apply-desktop-runtime-update.ps1 ausente apos copia — reinicie o UnitecErpServer manualmente.');
            AtualizacaoLog::line('Runtime', 'script ausente — reinicio manual necessario', $appPath);

            return false;
        }

        $logFile = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'logs'
            .DIRECTORY_SEPARATOR.'desktop-runtime-update.log';
        File::ensureDirectoryExists(dirname($logFile));

        $batch = rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'
            .DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'erp-desktop-runtime-update.bat';
        $quote = static fn (string $value): string => str_replace('"', '""', $value);
        File::ensureDirectoryExists(dirname($batch));

        $psArgs = '-NoProfile -ExecutionPolicy Bypass -File "'.$quote($script).'" -AppPath "'.$quote($appPath).'"';
        if (trim($expectedVersion) !== '' && $expectedVersion !== 'desconhecida') {
            $psArgs .= ' -ExpectedVersion "'.$quote($expectedVersion).'"';
        }
        if (trim($runId) !== '') {
            $psArgs .= ' -RunId "'.$quote($runId).'"';
        }

        File::put($batch, implode("\r\n", [
            '@echo off',
            'chcp 65001 >nul',
            'powershell '.$psArgs.' >> "'.$quote($logFile).'" 2>&1',
        ])."\r\n");

        $handle = @popen('start "" /B cmd /C '.escapeshellarg($batch), 'r');
        if ($handle === false) {
            Log::warning('Nao foi possivel agendar apply-desktop-runtime-update.ps1');
            AtualizacaoLog::line('Runtime', 'falha ao agendar reinicio do servico', $appPath);

            return false;
        }

        pclose($handle);

        return true;
    }

    private function desktopPendingRoot(string $appPath): string
    {
        return rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'
            .DIRECTORY_SEPARATOR.'unitec-desktop-pending';
    }

    private function desktopRuntimeStatusPath(string $appPath): string
    {
        return rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'
            .DIRECTORY_SEPARATOR.'desktop-runtime-status.json';
    }

    private function desktopRuntimeMarkerPath(string $appPath): string
    {
        return rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app'
            .DIRECTORY_SEPARATOR.'unitec-desktop-runtime.json';
    }

    private function clearDesktopPendingFolder(string $appPath): void
    {
        $root = $this->desktopPendingRoot($appPath);
        if (! is_dir($root)) {
            return;
        }

        try {
            File::deleteDirectory($root);
        } catch (\Throwable $e) {
            Log::warning('Falha ao limpar unitec-desktop-pending apos runtime OK.', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function writeDesktopPendingManifest(string $appPath, string $packageVersion): void
    {
        $root = $this->desktopPendingRoot($appPath);
        File::ensureDirectoryExists($root);
        File::put($root.DIRECTORY_SEPARATOR.'manifest.json', json_encode([
            'erp_version' => $packageVersion,
            'staged_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    private function readDesktopPendingManifestVersion(string $appPath): string
    {
        $path = $this->desktopPendingRoot($appPath).DIRECTORY_SEPARATOR.'manifest.json';
        if (! is_file($path)) {
            return '';
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            return is_array($data) ? trim((string) ($data['erp_version'] ?? '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function readDesktopRuntimeMarkerVersion(string $appPath): string
    {
        $path = $this->desktopRuntimeMarkerPath($appPath);
        if (! is_file($path)) {
            return '';
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

            return is_array($data) ? trim((string) ($data['erp_version'] ?? '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Status persistente fora do pending (evita corrida com Remove-Item do PS1).
     *
     * @param  array{state: string, message?: string, expected_version?: string, health_version?: string, run_id?: string}  $status
     */
    private function writeDesktopRuntimeStatus(string $appPath, array $status): void
    {
        $path = $this->desktopRuntimeStatusPath($appPath);
        File::ensureDirectoryExists(dirname($path));
        $status['updated_at'] = now()->toIso8601String();
        File::put($path, json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array{state?: string, message?: string, expected_version?: string, health_version?: string, run_id?: string}
     */
    private function readDesktopRuntimeStatus(string $appPath): array
    {
        foreach ([
            $this->desktopRuntimeStatusPath($appPath),
            $this->desktopPendingRoot($appPath).DIRECTORY_SEPARATOR.'status.json',
        ] as $path) {
            if (! is_file($path)) {
                continue;
            }

            try {
                $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                if (is_array($data) && $data !== []) {
                    return $data;
                }
            } catch (\Throwable) {
                // tenta o proximo caminho
            }
        }

        return [];
    }

    /**
     * Apos copyTree o disco ja tem o codigo novo; este processo ainda carrega o antigo.
     * Dispara um filho --after-copy e propaga o resultado do progress.
     */
    private function continueAfterCopyInFreshProcess(string $appPath, string $version): string
    {
        AtualizacaoLog::line('Apply', 'handoff --after-copy (PHP fresco apos copia)', $appPath);
        self::writeProgress($appPath, [
            'state' => 'copying',
            'percent' => 85,
            'done' => 0,
            'total' => 0,
            'message' => 'Reiniciando apply com o código novo…',
            'target_version' => $version,
        ]);

        $php = $this->resolvePhp($appPath);
        $command = '"'.$php.'" -d opcache.enable=0 -d opcache.enable_cli=0 artisan'
            .' unitec:apply-atualizacao --app-path="'.$appPath.'" --after-copy';

        // O filho herda a posse do lock de apply deste PC (nao tenta adquirir de novo).
        putenv(self::ENV_LOCK_HELD.'=1');

        try {
            $this->runShell($command, $appPath);
        } catch (\Throwable $e) {
            $progress = self::readProgress($appPath);
            $fromProgress = trim((string) ($progress['error'] ?? ''));
            if (($progress['state'] ?? '') === 'failed' && $fromProgress !== '') {
                throw new RuntimeException($fromProgress, (int) $e->getCode(), $e);
            }

            throw $e;
        } finally {
            putenv(self::ENV_LOCK_HELD);
        }

        $progress = self::readProgress($appPath);
        if (($progress['state'] ?? '') === 'completed') {
            $done = trim((string) ($progress['target_version'] ?? ''));

            return $done !== '' ? $done : $version;
        }

        $error = trim((string) ($progress['error'] ?? ''));
        throw new RuntimeException(
            $error !== '' ? $error : 'Falha ao continuar a atualização após a cópia.'
        );
    }

    private function resolvePhp(string $appPath): string
    {
        return ErpUpdateProcessLauncher::resolvePhpBinary($appPath);
    }

    /**
     * Após migrate --force: exige zero pendências. Em falha mantém atualizacao/
     * (clear só ocorre no sucesso) e impede concluir o apply.
     */
    private function assertSchemaFullyMigrated(string $appPath): void
    {
        self::writeProgress($appPath, [
            'state' => 'migrating',
            'percent' => 90,
            'done' => 0,
            'total' => 0,
            'message' => 'Confirmando schema do banco…',
        ]);

        try {
            app(PendingMigrationsGuard::class)->assertZeroPending();
        } catch (\Throwable $e) {
            $detail = trim($e->getMessage());
            AtualizacaoLog::line('Migrate', 'schema ainda incompatível: '.$detail, $appPath);
            Log::error('Atualização bloqueada: schema incompatível após migrate.', [
                'message' => $detail,
            ]);

            throw new RuntimeException(
                'Atualização não concluída: o banco continua incompatível com o código após o migrate. '
                .($detail !== '' ? $detail.' ' : '')
                .'A pasta atualizacao/ foi mantida. Aceite a atualização novamente no login ou execute Reparar Sistema.bat.',
                (int) $e->getCode(),
                $e
            );
        }
    }

    private function runCliArtisan(string $appPath, string $artisanArgs): void
    {
        $php = $this->resolvePhp($appPath);
        $command = '"'.$php.'" artisan '.$artisanArgs;
        $this->runShell($command, $appPath);
    }

    /**
     * Saída em arquivo, não em pipe: um pipe só chega ao fim quando todo processo que herdou a alça
     * morre (o Node do gateway segurava a atualização em 99%).
     * No Windows o artisan nasce por Start-Process (ShellExecute) e não herda NENHUMA alça deste
     * processo: nem o pipe do apply que nos chamou nem a trava geral da atualização. Se passar do
     * prazo, segue sozinho (com a trava própria do gateway) sem prender a atualização nem as estações.
     * O comando nunca é encerrado (poderia estar no meio da troca de arquivos).
     * proc_close só roda com o processo já encerrado, pois no Windows ele espera sem limite.
     *
     * @param  list<string>  $artisanArgs
     * @return array{code: int, stdout: string, stderr: string, segundo_plano: bool}
     */
    private function runCliArtisanCapture(string $appPath, array $artisanArgs, int $esperaSegundos): array
    {
        $php = $this->resolvePhp($appPath);
        $windows = PHP_OS_FAMILY === 'Windows';
        $resumo = mb_substr(implode(' ', array_merge([$php, 'artisan'], $artisanArgs)), 0, 160);
        $logs = $appPath.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'logs';
        File::ensureDirectoryExists($logs);

        // Sobras de comandos que seguiram em segundo plano em atualizações anteriores.
        foreach (glob($logs.DIRECTORY_SEPARATOR.'erp-atualizacao-cmd-*') ?: [] as $antigo) {
            if (@filemtime($antigo) < time() - 86400) {
                @unlink($antigo);
            }
        }

        $base = $logs.DIRECTORY_SEPARATOR.'erp-atualizacao-cmd-'.getmypid().'-'.bin2hex(random_bytes(3));
        $outFile = $base.'.out';
        $errFile = $base.'.err';

        if ($windows) {
            $command = [
                'powershell', '-NoProfile', '-NonInteractive', '-Command',
                $this->scriptComandoIndependente($php, $artisanArgs, $appPath, $outFile, $errFile, $esperaSegundos),
            ];
            $procBase = $base.'.ps';
            // O PowerShell só espera o prazo e sai; a folga cobre a partida dele em PC lento.
            $limiteProc = $esperaSegundos + 30;
        } else {
            $command = array_merge([$php, 'artisan'], $artisanArgs);
            $procBase = $base;
            $limiteProc = $esperaSegundos;
        }

        $descriptor = [
            0 => ['file', $windows ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $procBase.'.out', 'w'],
            2 => ['file', $procBase.'.err', 'w'],
        ];
        $proc = proc_open($command, $descriptor, $pipes, $appPath);
        if (! is_resource($proc)) {
            throw new RuntimeException('Nao foi possivel executar: '.$resumo);
        }

        $limite = microtime(true) + $limiteProc;
        $code = -1;
        $segundoPlano = false;
        $pid = 0;

        while (true) {
            $status = proc_get_status($proc);
            $pid = (int) $status['pid'];
            if (! $status['running']) {
                $code = (int) $status['exitcode'];
                proc_close($proc);
                break;
            }

            if (microtime(true) >= $limite) {
                $segundoPlano = true;
                // Sem proc_close: o recurso é liberado sem esperar e o comando continua vivo.
                unset($proc);
                break;
            }

            usleep(250_000);
        }

        $psErro = '';
        if ($windows && ! $segundoPlano) {
            $ps = (string) @file_get_contents($procBase.'.out');
            $psErro = trim((string) @file_get_contents($procBase.'.err'));
            @unlink($procBase.'.out');
            @unlink($procBase.'.err');

            if (preg_match('/^exit=(-?\d+)/m', $ps, $m) === 1) {
                $code = (int) $m[1];
            } elseif (preg_match('/^pid=(\d+)/m', $ps, $m) === 1) {
                $segundoPlano = true;
                $pid = (int) $m[1];
            } else {
                $code = -1;
            }
        }

        $stdout = (string) @file_get_contents($outFile);
        $stderr = trim((string) @file_get_contents($errFile).' '.$psErro);
        if (! $segundoPlano) {
            @unlink($outFile);
            @unlink($errFile);
        }

        AtualizacaoLog::line(
            'Shell',
            ($segundoPlano ? 'SEGUNDO PLANO apos '.$esperaSegundos.'s pid='.$pid : 'exit='.$code).' cmd='.$resumo
            .' stdout='.mb_substr(trim($stdout), 0, 240)
            .' stderr='.mb_substr(trim($stderr), 0, 200),
            $appPath,
        );

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'segundo_plano' => $segundoPlano];
    }

    /**
     * Start-Process sem -Redirect* usa ShellExecute (sem herança de alças); o cmd.exe abre os arquivos
     * de saída. O PowerShell espera até o prazo e devolve "exit=N" ou, se o comando seguir, "pid=N".
     *
     * @param  list<string>  $artisanArgs
     */
    private function scriptComandoIndependente(
        string $php,
        array $artisanArgs,
        string $appPath,
        string $outFile,
        string $errFile,
        int $esperaSegundos,
    ): string {
        $partes = array_merge([$php, 'artisan'], $artisanArgs);
        $linha = implode(' ', array_map(fn (string $p): string => '"'.$p.'"', $partes))
            .' 1>"'.$outFile.'" 2>"'.$errFile.'"';
        $argumentos = str_replace("'", "''", '/d /s /c "'.$linha.'"');
        $dir = str_replace("'", "''", $appPath);
        $ms = max(1, $esperaSegundos) * 1000;

        return <<<POWERSHELL
\$ErrorActionPreference = 'Stop'
\$p = Start-Process -FilePath "\$env:SystemRoot\\System32\\cmd.exe" -ArgumentList '{$argumentos}' -WorkingDirectory '{$dir}' -WindowStyle Hidden -PassThru
\$null = \$p.Handle
if (\$p.WaitForExit({$ms})) { Write-Output ('exit=' + \$p.ExitCode) } else { Write-Output ('pid=' + \$p.Id) }
POWERSHELL;
    }

    private function runShell(string $command, string $cwd): void
    {
        $descriptor = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($command, $descriptor, $pipes, $cwd);
        if (! is_resource($proc)) {
            throw new RuntimeException('Nao foi possivel executar: '.$command);
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        AtualizacaoLog::line(
            'Shell',
            'exit='.$code.' cmd='.mb_substr($command, 0, 160)
            .' stdout='.mb_substr(trim($stdout), 0, 200)
            .' stderr='.mb_substr(trim($stderr), 0, 200),
            $cwd,
        );

        if ($code !== 0) {
            throw new RuntimeException(
                trim($stderr !== '' ? $stderr : $stdout) ?: ('Exit '.$code.' em '.$command)
            );
        }
    }
}
