<?php

namespace App\Filament\Pages;

use App\Support\Erp\Backup\BackupOperationLock;
use App\Support\Erp\Backup\DatabaseBackupService;
use App\Support\Erp\Backup\PortalBkpFileUploader;
use App\Support\Erp\Backup\PortalBkpReporter;
use App\Support\Erp\Backup\PortalBkpUploadStore;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpSystemConfig;
use App\Support\Erp\Windows\WindowsUiHelperClient;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Throwable;

class BackupPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static ?string $title = '';

    protected static ?string $slug = 'backup';

    protected static bool $shouldRegisterNavigation = false;

    public string $pastaDestino = '';

    public int $intervaloHoras = 24;

    public bool $habilitarAutomatico = false;

    public string $ultimoEm = '';

    public string $ultimoStatus = '';

    public string $ultimoDetalhe = '';

    public string $portalArquivoStatus = '';

    public string $portalArquivoLabel = '—';

    public string $portalArquivoDetalhe = '';

    public string $mysqldumpPath = '';

    public bool $running = false;

    public bool $progressActive = false;

    public int $progressPct = 0;

    public string $progressLabel = '';

    public string $progressDetail = '';

    public string $progressStep = '';

    public string $feedbackMsg = '';

    public string $feedbackTipo = 'ok';

    /** @var list<array{name: string, path: string, kind?: string, size: int, size_label: string, modified_at: string, modified_ts: int}> */
    public array $arquivos = [];

    public bool $showRestoreModal = false;

    public string $pastaRestore = '';

    public string $arquivoRestorePath = '';

    public string $confirmacaoRestore = '';

    /** @var list<array{name: string, path: string, kind: string, size: int, size_label: string, modified_at: string, modified_ts: int}> */
    public array $arquivosRestore = [];

    public string $progressMode = 'backup';

    /** Backup de segurança validado da restauração em andamento (pré-requisito da importação). */
    #[Locked]
    public string $restoreSafetyPath = '';

    /** Bloqueio de backup/restauração mantido entre as requisições das etapas da restauração. */
    #[Locked]
    public string $restoreLockToken = '';

    public function mount(): void
    {
        ErpScreen::set('Backup');
        $this->loadFromEmpresa();
        $this->refreshArquivos();
        $this->resolveMysqldumpLabel();
        $this->pastaRestore = $this->pastaDestino;
    }

    public static function canAccess(): bool
    {
        return ErpAccess::currentCan('backup.access');
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return [
            ...parent::getPageClasses(),
            'erp-list-page',
            'erp-backup-page',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.backup.screen'),
            ]);
    }

    public function loadFromEmpresa(): void
    {
        $empresa = ErpSystemConfig::empresaForBackup();

        $this->pastaDestino = ErpSystemConfig::backupDestinationPath();
        $this->intervaloHoras = ErpSystemConfig::backupIntervalHours();
        $this->habilitarAutomatico = ErpSystemConfig::backupEnabled();
        $this->ultimoEm = (string) (ErpSystemConfig::backupLastAt() ?? '');
        $this->ultimoStatus = ErpSystemConfig::backupLastStatus();
        $this->ultimoDetalhe = $this->ultimoStatus === 'failed'
            ? app(DatabaseBackupService::class)->lastLocalFailureDetail()
            : '';

        if ($this->pastaDestino === '') {
            $this->pastaDestino = app(DatabaseBackupService::class)->resolveDestination();
        }

        if ($empresa && filled($empresa->param_backup_ultimo_em)) {
            try {
                $this->ultimoEm = \Illuminate\Support\Carbon::parse((string) $empresa->param_backup_ultimo_em)->format('d/m/Y H:i:s');
            } catch (Throwable) {
                $this->ultimoEm = (string) $empresa->param_backup_ultimo_em;
            }
        }

        $this->loadPortalArquivoStatus();
    }

    /**
     * @return list<array{name: string, path: string, kind: string, size: int, size_label: string, modified_at: string, modified_ts: int}>
     */
    public function refreshArquivos(): array
    {
        $empresa = ErpSystemConfig::empresaForBackup();
        $this->ultimoStatus = ErpSystemConfig::backupLastStatus();
        $this->ultimoDetalhe = $this->ultimoStatus === 'failed'
            ? app(DatabaseBackupService::class)->lastLocalFailureDetail()
            : '';
        $this->ultimoEm = (string) (ErpSystemConfig::backupLastAt() ?? '');

        if ($empresa && filled($empresa->param_backup_ultimo_em)) {
            try {
                $this->ultimoEm = \Illuminate\Support\Carbon::parse((string) $empresa->param_backup_ultimo_em)->format('d/m/Y H:i:s');
            } catch (Throwable) {
                $this->ultimoEm = (string) $empresa->param_backup_ultimo_em;
            }
        }

        $this->loadPortalArquivoStatus();

        $service = app(DatabaseBackupService::class);
        $pasta = trim($this->pastaDestino);

        $this->arquivos = $pasta !== ''
            ? $service->listBackupsInPath($pasta)
            : $service->listBackups(Auth::user()?->empresa_id);

        return $this->arquivos;
    }

    protected function loadPortalArquivoStatus(): void
    {
        try {
            $ui = app(PortalBkpUploadStore::class)->uiStatus();
            $this->portalArquivoStatus = (string) ($ui['status'] ?? '');
            $this->portalArquivoLabel = (string) ($ui['label'] ?? '—');
            $this->portalArquivoDetalhe = (string) ($ui['detail'] ?? '');
        } catch (Throwable) {
            $this->portalArquivoStatus = '';
            $this->portalArquivoLabel = '—';
            $this->portalArquivoDetalhe = '';
        }
    }

    /**
     * @return array{ok: bool, message: string, status: string, label: string}
     */
    public function reenviarArquivoPortal(): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.access')) {
            return [
                'ok' => false,
                'message' => 'Sem permissão para reenviar ao portal.',
                'status' => '',
                'label' => '—',
            ];
        }

        try {
            // O envio (resumível, em partes) roda só no agendador; aqui apenas antecipa a próxima tentativa.
            $count = app(PortalBkpFileUploader::class)->requestRetry();
            $this->loadPortalArquivoStatus();
            $message = $count > 0
                ? 'Envio ao portal antecipado; continua em segundo plano no próximo minuto.'
                : ($this->portalArquivoDetalhe !== '' ? $this->portalArquivoDetalhe : 'Nenhum envio aguardando nova tentativa.');
            $this->setFeedback($count > 0 ? 'ok' : 'info', $message);

            return [
                'ok' => $count > 0,
                'message' => $message,
                'status' => $this->portalArquivoStatus,
                'label' => $this->portalArquivoLabel,
            ];
        } catch (Throwable $e) {
            report($e);
            $this->setFeedback('erro', 'Falha ao reenviar arquivo ao portal.');

            return [
                'ok' => false,
                'message' => 'Falha ao reenviar arquivo ao portal.',
                'status' => $this->portalArquivoStatus,
                'label' => $this->portalArquivoLabel,
            ];
        }
    }

    public function resolveMysqldumpLabel(): void
    {
        try {
            $this->mysqldumpPath = app(DatabaseBackupService::class)->resolveMysqldumpPath();
        } catch (Throwable $e) {
            $this->mysqldumpPath = '';
        }
    }

    public function gerarBackup(): void
    {
        if ($this->running || $this->progressActive) {
            return;
        }

        // Dispara o fluxo Alpine com progresso em etapas (padrão Migra / fiscal).
        $this->js('(window.__erpBackupRun || (() => {}))()');
    }

    public function atualizarProgresso(int $pct, string $label, string $detail = '', string $step = ''): void
    {
        $this->progressActive = true;
        $this->progressPct = max(0, min(100, $pct));
        $this->progressLabel = $label;
        $this->progressDetail = $detail;
        if ($step !== '') {
            $this->progressStep = $step;
        }
        $this->clearFeedback();
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public function prepararBackup(): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.create')) {
            $this->resetProgress();

            return ['ok' => false, 'message' => 'Sem permissão.'];
        }

        if ($this->running) {
            return ['ok' => false, 'message' => 'Já existe um backup em andamento.'];
        }

        $this->running = true;
        $this->clearFeedback();
        $this->atualizarProgresso(12, 'Preparando backup…', 'Validando pasta e configuração', 'preparar');

        try {
            $this->salvarConfigSilencioso();
            $this->resolveMysqldumpLabel();

            if ($this->mysqldumpPath === '') {
                $this->failBackup('mysqldump não encontrado. Verifique a instalação do MySQL/MariaDB.');

                return ['ok' => false, 'message' => 'mysqldump não encontrado.'];
            }

            return ['ok' => true];
        } catch (Throwable $e) {
            report($e);
            $this->failBackup($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message?: string, path?: string, size?: int}
     */
    public function executarDump(): array
    {
        if (! $this->running) {
            return ['ok' => false, 'message' => 'Backup não iniciado.'];
        }

        $this->atualizarProgresso(42, 'Exportando banco de dados…', 'Gerando arquivo SQL com mysqldump', 'exportar');

        try {
            if (function_exists('set_time_limit')) {
                @set_time_limit(600);
            }

            $result = app(DatabaseBackupService::class)->run(Auth::user()?->empresa_id, scheduled: false);

            if (! ($result['ok'] ?? false)) {
                $message = (string) ($result['message'] ?? 'Falha ao gerar backup.');
                $this->failBackup($message);

                return ['ok' => false, 'message' => $message];
            }

            return [
                'ok' => true,
                'message' => (string) ($result['message'] ?? 'Backup gerado.'),
                'path' => (string) ($result['path'] ?? ''),
                'size' => (int) ($result['size'] ?? 0),
            ];
        } catch (Throwable $e) {
            report($e);
            $this->failBackup($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array{ok?: bool, message?: string}  $dumpResult
     */
    public function finalizarBackup(array $dumpResult = []): void
    {
        $this->atualizarProgresso(92, 'Finalizando…', 'Atualizando status e lista de arquivos', 'finalizar');

        $this->loadFromEmpresa();
        $this->refreshArquivos();
        $this->resolveMysqldumpLabel();

        $message = (string) ($dumpResult['message'] ?? 'Backup concluído com sucesso.');

        $this->progressPct = 100;
        $this->progressLabel = 'Backup concluído';
        $this->progressDetail = $message;
        $this->progressStep = 'finalizar';
        $this->running = false;
        $this->progressActive = false;

        $this->setFeedback('ok', $message);
    }

    public function failBackup(string $message): void
    {
        $this->running = false;
        $this->progressActive = false;
        $this->progressPct = 0;
        $this->progressLabel = '';
        $this->progressDetail = '';
        $this->progressStep = '';
        $this->progressMode = 'backup';
        $this->loadFromEmpresa();
        $this->setFeedback('erro', $message !== '' ? $message : 'Falha ao gerar backup.');
    }

    public function abrirRestoreModal(?string $sqlPath = null): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.restore')) {
            return;
        }

        if ($this->running || $this->progressActive) {
            return;
        }

        $this->clearFeedback();
        $this->confirmacaoRestore = '';
        $this->showRestoreModal = true;

        if (is_string($sqlPath) && trim($sqlPath) !== '') {
            $validated = app(DatabaseBackupService::class)->validateSqlBackupPath($sqlPath);
            if ($validated['ok'] ?? false) {
                $this->arquivoRestorePath = (string) $validated['path'];
                $this->pastaRestore = dirname((string) $validated['path']);
                $this->refreshArquivosRestore();

                return;
            }
        }

        if (trim($this->pastaRestore) === '') {
            $this->pastaRestore = trim($this->pastaDestino) !== ''
                ? $this->pastaDestino
                : app(DatabaseBackupService::class)->resolveDestination(Auth::user()?->empresa_id);
        }

        $this->refreshArquivosRestore();

        if ($this->arquivoRestorePath === '' && $this->arquivosRestore !== []) {
            $this->arquivoRestorePath = (string) ($this->arquivosRestore[0]['path'] ?? '');
        }
    }

    public function fecharRestoreModal(): void
    {
        if ($this->running || $this->progressActive) {
            return;
        }

        $this->showRestoreModal = false;
        $this->confirmacaoRestore = '';
    }

    public function selecionarPastaRestore(): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.restore')) {
            return;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->setFeedback('info', 'Neste sistema, informe o caminho manualmente no campo.');

            return;
        }

        $this->setFeedback('info', 'Abrindo seletor de pasta… Se não aparecer, use Alt+Tab (Unitec ERP).');

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $initial = trim($this->pastaRestore);
        if ($initial === '' || ! is_dir($initial)) {
            $initial = trim($this->pastaDestino);
        }
        if ($initial === '' || ! is_dir($initial)) {
            $initial = app(DatabaseBackupService::class)->resolveDestination(Auth::user()?->empresa_id);
        }

        $initial = str_replace('/', '\\', $initial);

        try {
            $selected = $this->pickWindowsFolder($initial, 'Selecione a pasta onde está o backup');
        } catch (Throwable $e) {
            report($e);
            $this->setFeedback('erro', 'Não foi possível abrir o seletor de pasta: '.$e->getMessage());

            return;
        }

        if ($selected === null) {
            return;
        }

        $this->aplicarPastaRestore($selected);
    }

    public function atualizarPastaRestore(): void
    {
        $this->arquivoRestorePath = '';
        $this->refreshArquivosRestore();

        if ($this->arquivosRestore !== []) {
            $this->arquivoRestorePath = (string) ($this->arquivosRestore[0]['path'] ?? '');
        }
    }

    public function refreshArquivosRestore(): void
    {
        $pasta = trim($this->pastaRestore);
        $this->arquivosRestore = $pasta !== ''
            ? app(DatabaseBackupService::class)->listSqlBackupsInDirectory($pasta)
            : [];

        if ($this->arquivoRestorePath !== '') {
            $stillThere = collect($this->arquivosRestore)
                ->contains(fn (array $item): bool => ($item['path'] ?? '') === $this->arquivoRestorePath);

            if (! $stillThere) {
                $this->arquivoRestorePath = '';
            }
        }
    }

    public function confirmarRestoreEExecutar(): void
    {
        if ($this->running || $this->progressActive) {
            return;
        }

        $this->js('(window.__erpBackupRestore || (() => {}))()');
    }

    /**
     * @return array{ok: bool, message?: string, path?: string}
     */
    public function prepararRestore(): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.restore')) {
            $this->resetProgress();

            return ['ok' => false, 'message' => 'Sem permissão.'];
        }

        if ($this->running) {
            return ['ok' => false, 'message' => 'Já existe uma operação em andamento.'];
        }

        $confirm = mb_strtoupper(trim($this->confirmacaoRestore));
        if ($confirm !== 'RESTAURAR') {
            $this->resetProgress();
            $this->setFeedback('erro', 'Digite RESTAURAR para confirmar a restauração.');

            return ['ok' => false, 'message' => 'Confirmação inválida.'];
        }

        $validated = app(DatabaseBackupService::class)->validateSqlBackupPath($this->arquivoRestorePath);
        if (! ($validated['ok'] ?? false)) {
            $this->resetProgress();
            $message = (string) ($validated['message'] ?? 'Arquivo inválido.');
            $this->setFeedback('erro', $message);

            return ['ok' => false, 'message' => $message];
        }

        $lock = app(BackupOperationLock::class);
        $token = $lock->acquire('restauração');

        if ($token === null) {
            $this->resetProgress();
            $message = 'Restauração não iniciada. '.$lock->busyMessage();
            $this->setFeedback('erro', $message);

            return ['ok' => false, 'message' => $message];
        }

        $this->restoreLockToken = $token;
        $this->running = true;
        $this->progressMode = 'restore';
        $this->restoreSafetyPath = '';
        $this->showRestoreModal = false;
        $this->clearFeedback();
        $this->atualizarProgresso(10, 'Preparando restauração…', 'Validando arquivo e espaço em disco', 'preparar');

        try {
            $service = app(DatabaseBackupService::class);
            $service->resolveMysqlClientPath();

            $space = $service->checkRestoreDiskSpace(
                (string) $validated['path'],
                $service->resolveDestination(Auth::user()?->empresa_id),
            );

            if (! $space['ok']) {
                $this->failRestore($space['message']);

                return ['ok' => false, 'message' => $space['message']];
            }

            return [
                'ok' => true,
                'path' => (string) $validated['path'],
            ];
        } catch (Throwable $e) {
            report($e);
            $this->failRestore($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Etapa 2: backup de segurança local, validado antes de liberar a importação.
     *
     * @return array{ok: bool, message?: string}
     */
    public function gerarBackupSeguranca(): array
    {
        if (! $this->running || $this->progressMode !== 'restore') {
            return ['ok' => false, 'message' => 'Restauração não iniciada.'];
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(900);
        }

        try {
            $result = app(BackupOperationLock::class)->hold(
                $this->restoreLockToken,
                fn (): array => app(DatabaseBackupService::class)->createSafetyBackup(Auth::user()?->empresa_id),
            );
        } catch (Throwable $e) {
            report($e);
            $result = ['ok' => false, 'message' => $e->getMessage()];
        }

        if (! ($result['ok'] ?? false)) {
            $message = (string) ($result['message'] ?? 'Falha no backup de segurança.');
            $this->failRestore($message);

            return ['ok' => false, 'message' => $message];
        }

        $this->restoreSafetyPath = (string) $result['path'];

        return ['ok' => true, 'message' => (string) $result['message']];
    }

    /**
     * Etapa 3: importação do dump (só após backup de segurança validado).
     *
     * @return array{ok: bool, message?: string, safety_path?: string}
     */
    public function executarRestore(string $sqlPath = ''): array
    {
        if (! $this->running) {
            return ['ok' => false, 'message' => 'Restauração não iniciada.'];
        }

        if ($this->restoreSafetyPath === '' || ! is_file($this->restoreSafetyPath)) {
            $message = 'Backup de segurança ausente; restauração cancelada sem alterar o banco.';
            $this->failRestore($message);

            return ['ok' => false, 'message' => $message];
        }

        $path = trim($sqlPath) !== '' ? trim($sqlPath) : trim($this->arquivoRestorePath);

        try {
            // O tempo é limitado pelo timeout do processo mysql (proporcional ao tamanho do dump).
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }

            $safetyPath = $this->restoreSafetyPath;
            $result = app(BackupOperationLock::class)->hold(
                $this->restoreLockToken,
                fn (): array => app(DatabaseBackupService::class)->importSqlBackup($path, $safetyPath),
            );

            if (! ($result['ok'] ?? false)) {
                $message = (string) ($result['message'] ?? 'Falha ao restaurar backup.');
                $this->failRestore($message);

                return ['ok' => false, 'message' => $message];
            }

            return [
                'ok' => true,
                'message' => (string) ($result['message'] ?? 'Restauração concluída.'),
                'safety_path' => (string) ($result['safety_path'] ?? ''),
            ];
        } catch (Throwable $e) {
            report($e);
            $this->failRestore($e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array{ok?: bool, message?: string}  $result
     */
    public function finalizarRestore(array $result = []): void
    {
        $this->atualizarProgresso(92, 'Finalizando…', 'Atualizando lista de arquivos', 'finalizar');

        $this->loadFromEmpresa();
        $this->refreshArquivos();
        $this->refreshArquivosRestore();
        $this->confirmacaoRestore = '';

        $message = (string) ($result['message'] ?? 'Restauração concluída com sucesso.');

        $this->progressPct = 100;
        $this->progressLabel = 'Restauração concluída';
        $this->progressDetail = $message;
        $this->progressStep = 'finalizar';
        $this->running = false;
        $this->progressActive = false;
        $this->progressMode = 'backup';
        $this->restoreSafetyPath = '';
        $this->releaseRestoreLock();

        $this->setFeedback('ok', $message);
    }

    protected function releaseRestoreLock(): void
    {
        if ($this->restoreLockToken !== '') {
            app(BackupOperationLock::class)->release($this->restoreLockToken);
            $this->restoreLockToken = '';
        }
    }

    public function failRestore(string $message): void
    {
        $this->releaseRestoreLock();
        $this->restoreSafetyPath = '';
        $this->running = false;
        $this->progressActive = false;
        $this->progressPct = 0;
        $this->progressLabel = '';
        $this->progressDetail = '';
        $this->progressStep = '';
        $this->progressMode = 'backup';
        $this->loadFromEmpresa();
        $this->refreshArquivos();
        $this->setFeedback('erro', $message !== '' ? $message : 'Falha ao restaurar backup.');
    }

    /**
     * @return array{ok: bool, linhas: list<string>}
     */
    public function testarConexaoPortal(): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.access')) {
            return [
                'ok' => false,
                'linhas' => ['Sem permissão para testar o portal.'],
            ];
        }

        $result = app(PortalBkpReporter::class)->testConnections();
        $this->setFeedback(
            $result['ok'] ? 'ok' : 'erro',
            implode(' ', $result['linhas']),
        );

        return $result;
    }

    public function salvarConfig(): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.update')) {
            return;
        }

        if (! ErpSystemConfig::empresaForBackup()) {
            $this->setFeedback('erro', 'Empresa não encontrada.');

            return;
        }

        $pasta = trim($this->pastaDestino);
        $intervalo = max(1, (int) $this->intervaloHoras);

        ErpSystemConfig::syncBackupConfigToAll([
            'param_backup_pasta_destino' => $pasta !== '' ? $pasta : null,
            'param_backup_intervalo_horas' => $intervalo,
            'param_backup_habilitar' => (bool) $this->habilitarAutomatico,
        ]);

        $this->intervaloHoras = $intervalo;
        $this->pastaDestino = $pasta !== '' ? $pasta : app(DatabaseBackupService::class)->resolveDestination();
        $this->refreshArquivos();

        $this->setFeedback('ok', 'Configuração de backup salva (válida para todas as empresas).');
    }

    /**
     * Garante o UI Helper online (rápido). O seletor em si deve abrir no browser via JS
     * para não travar o Livewire em "Abrindo…".
     *
     * @return array{ok: bool, online: bool, message: string, base_url: string}
     */
    public function prepararUiHelper(): array
    {
        $baseUrl = WindowsUiHelperClient::baseUrl();

        if (PHP_OS_FAMILY !== 'Windows') {
            return [
                'ok' => false,
                'online' => false,
                'message' => 'Seletor de pasta só no Windows.',
                'base_url' => $baseUrl,
            ];
        }

        try {
            $result = WindowsUiHelperClient::ensureRunning();
        } catch (Throwable $e) {
            report($e);

            return [
                'ok' => false,
                'online' => false,
                'message' => 'Falha ao preparar o seletor: '.$e->getMessage(),
                'base_url' => $baseUrl,
            ];
        }

        return [
            'ok' => (bool) ($result['ok'] ?? false),
            'online' => (bool) ($result['online'] ?? false),
            'message' => (string) ($result['message'] ?? ''),
            'base_url' => $baseUrl,
        ];
    }

    /**
     * Aplica pasta escolhida no browser (UI Helper) e recarrega a lista de arquivos.
     *
     * @return array{ok: bool, path: string, count: int, arquivos: list<array<string, mixed>>, message: string}
     */
    public function aplicarPastaDestino(string $path): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.update')) {
            return [
                'ok' => false,
                'path' => '',
                'count' => 0,
                'arquivos' => [],
                'message' => 'Sem permissão para alterar a pasta.',
            ];
        }

        $selected = $this->normalizeSelectedFolder($path);
        if ($selected === null) {
            $this->setFeedback('erro', 'Pasta inválida.');

            return [
                'ok' => false,
                'path' => '',
                'count' => 0,
                'arquivos' => [],
                'message' => 'Pasta inválida.',
            ];
        }

        $this->pastaDestino = $selected;
        $arquivos = $this->refreshArquivos();
        $count = count($arquivos);
        $message = $count > 0
            ? 'Pasta selecionada: '.$selected.' ('.$count.' arquivo(s) de backup).'
            : 'Pasta selecionada: '.$selected.'. Nenhum arquivo unitec_erp_*.sql/.env nesta pasta.';

        $this->setFeedback($count > 0 ? 'ok' : 'info', $message);

        return [
            'ok' => true,
            'path' => $selected,
            'count' => $count,
            'arquivos' => $arquivos,
            'message' => $message,
        ];
    }

    /**
     * @return array{ok: bool, path: string, count: int, arquivos: list<array<string, mixed>>, message: string}
     */
    public function aplicarPastaRestore(string $path): array
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.restore')) {
            return [
                'ok' => false,
                'path' => '',
                'count' => 0,
                'arquivos' => [],
                'message' => 'Sem permissão para restaurar.',
            ];
        }

        $selected = $this->normalizeSelectedFolder($path);
        if ($selected === null) {
            $this->setFeedback('erro', 'Pasta inválida.');

            return [
                'ok' => false,
                'path' => '',
                'count' => 0,
                'arquivos' => [],
                'message' => 'Pasta inválida.',
            ];
        }

        $this->pastaRestore = $selected;
        $this->arquivoRestorePath = '';
        $this->refreshArquivosRestore();
        $count = count($this->arquivosRestore);

        if ($this->arquivosRestore !== []) {
            $this->arquivoRestorePath = (string) ($this->arquivosRestore[0]['path'] ?? '');
        }

        $message = $count > 0
            ? 'Pasta de restauração: '.$selected.' ('.$count.' arquivo(s)).'
            : 'Pasta de restauração: '.$selected.'. Nenhum backup encontrado nesta pasta.';

        $this->setFeedback($count > 0 ? 'ok' : 'info', $message);

        return [
            'ok' => true,
            'path' => $selected,
            'count' => $count,
            'arquivos' => $this->arquivosRestore,
            'message' => $message,
        ];
    }

    public function avisarSeletorPasta(string $message): void
    {
        $msg = trim($message);
        if ($msg === '') {
            return;
        }

        $this->setFeedback('erro', $msg);
    }

    public function selecionarPasta(): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'backup.update')) {
            return;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $this->setFeedback('info', 'Neste sistema, informe o caminho manualmente no campo.');

            return;
        }

        $this->setFeedback('info', 'Abrindo seletor de pasta… Se não aparecer, use Alt+Tab (Unitec ERP).');

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $initial = trim($this->pastaDestino);
        if ($initial === '' || ! is_dir($initial)) {
            $initial = app(DatabaseBackupService::class)->resolveDestination(Auth::user()?->empresa_id);
        }

        $initial = str_replace('/', '\\', $initial);

        try {
            $selected = $this->pickWindowsFolder($initial);
        } catch (Throwable $e) {
            report($e);
            $this->setFeedback('erro', 'Não foi possível abrir o seletor de pasta: '.$e->getMessage());

            return;
        }

        if ($selected === null) {
            $this->setFeedback('info', 'Seleção de pasta cancelada.');

            return;
        }

        $this->aplicarPastaDestino($selected);
    }

    public function abrirPasta(): void
    {
        $path = trim($this->pastaDestino);
        if ($path === '') {
            $path = app(DatabaseBackupService::class)->resolveDestination(Auth::user()?->empresa_id);
        }

        if (! is_dir($path)) {
            try {
                \Illuminate\Support\Facades\File::ensureDirectoryExists($path);
            } catch (Throwable) {
                $this->setFeedback('erro', 'Pasta inválida.');

                return;
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $normalized = str_replace('/', '\\', $path);

            try {
                $this->openWindowsExplorerOnActiveScreen($normalized);
            } catch (Throwable $e) {
                report($e);
                // Fallback legado se o helper de tela falhar.
                pclose(popen('start "" explorer "'.$normalized.'"', 'r'));
            }

            $this->setFeedback('ok', 'Pasta aberta no Explorer.');

            return;
        }

        $this->setFeedback('info', 'Pasta de backup: '.$path);
    }

    public function dismissFeedback(): void
    {
        $this->clearFeedback();
    }

    public function handleEscape(): void
    {
        if ($this->running || $this->progressActive) {
            return;
        }

        if ($this->showRestoreModal) {
            $this->fecharRestoreModal();

            return;
        }

        $this->redirect(filament()->getUrl());
    }

    public function statusLabel(): string
    {
        $options = EmpresaParametros::sistemaBackupStatusOptions();

        return $options[$this->ultimoStatus] ?? ($this->ultimoStatus !== '' ? $this->ultimoStatus : 'Nunca executado');
    }

    protected function setFeedback(string $tipo, string $message): void
    {
        $this->feedbackTipo = in_array($tipo, ['ok', 'erro', 'info'], true) ? $tipo : 'info';
        $this->feedbackMsg = $message;
    }

    protected function clearFeedback(): void
    {
        $this->feedbackMsg = '';
        $this->feedbackTipo = 'ok';
    }

    protected function resetProgress(): void
    {
        $this->running = false;
        $this->progressActive = false;
        $this->progressPct = 0;
        $this->progressLabel = '';
        $this->progressDetail = '';
        $this->progressStep = '';
        $this->progressMode = 'backup';
        $this->restoreSafetyPath = '';
        $this->releaseRestoreLock();
    }

    protected function salvarConfigSilencioso(): void
    {
        if (! ErpSystemConfig::empresaForBackup()) {
            return;
        }

        $pasta = trim($this->pastaDestino);

        ErpSystemConfig::syncBackupConfigToAll([
            'param_backup_pasta_destino' => $pasta !== '' ? $pasta : null,
            'param_backup_intervalo_horas' => max(1, (int) $this->intervaloHoras),
            'param_backup_habilitar' => (bool) $this->habilitarAutomatico,
        ]);
    }

    protected function normalizeSelectedFolder(string $path): ?string
    {
        $selected = trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, str_replace(['"', "'"], '', $path)));
        $selected = rtrim($selected, " \t\n\r\0\x0B".DIRECTORY_SEPARATOR);

        if ($selected === '' || ! is_dir($selected)) {
            return null;
        }

        $real = realpath($selected);

        return str_replace('/', '\\', $real !== false ? $real : $selected);
    }

    /**
     * Mesmo padrão da tela Balança (FolderBrowserDialog via PowerShell STA).
     * Evita UI Helper no request Livewire (travava em "Abrindo…" sem janela).
     */
    protected function pickWindowsFolder(string $initialPath, string $description = 'Selecione a pasta para salvar os backups'): ?string
    {
        $initialPath = str_replace(['"', "'"], '', $initialPath);
        $description = str_replace(['"', "'"], '', $description);

        // Sessão interativa (DEV): PowerShell STA — caminho que funciona (igual Balança).
        // Session 0 (serviço): UI Helper na sessão do usuário.
        try {
            WindowsUiHelperClient::cancelPick(2);
        } catch (Throwable) {
            // ignore
        }

        if (! WindowsUiHelperClient::isInteractiveSession()) {
            WindowsUiHelperClient::ensureRunning();

            if (WindowsUiHelperClient::isOnline()) {
                $timeout = max(30, (int) config('unitec.ui_helper.timeout_seconds', 300));
                $result = WindowsUiHelperClient::pickFolder($initialPath, $description, $timeout);

                if ($result['cancelled']) {
                    return null;
                }

                if ($result['ok'] && is_string($result['path']) && $result['path'] !== '') {
                    return $result['path'];
                }

                if (is_string($result['message'] ?? null) && $result['message'] !== '') {
                    throw new \RuntimeException((string) $result['message']);
                }
            }

            throw new \RuntimeException(
                'Seletor de pasta indisponível. Digite o caminho no campo '
                .'ou abra o Unitec ERP pelo atalho da área de trabalho.'
            );
        }

        $script = <<<'PS1'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
if (-not ('UnitecFg' -as [type])) {
  Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class UnitecFg {
  [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr hWnd);
  [DllImport("user32.dll")] public static extern bool ShowWindow(IntPtr hWnd, int nCmdShow);
  [DllImport("user32.dll")] public static extern bool BringWindowToTop(IntPtr hWnd);
  public const int SW_RESTORE = 9;
}
'@
}
[void][System.Windows.Forms.Application]::EnableVisualStyles()

$owner = New-Object System.Windows.Forms.Form
$owner.Text = 'Unitec ERP — selecione a pasta'
$owner.TopMost = $true
$owner.ShowInTaskbar = $true
$owner.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::FixedToolWindow
$owner.MaximizeBox = $false
$owner.MinimizeBox = $false
$owner.Width = 420
$owner.Height = 110
$owner.StartPosition = [System.Windows.Forms.FormStartPosition]::CenterScreen
$owner.BackColor = [System.Drawing.Color]::FromArgb(15, 23, 42)
$owner.ForeColor = [System.Drawing.Color]::White
$lbl = New-Object System.Windows.Forms.Label
$lbl.Dock = [System.Windows.Forms.DockStyle]::Fill
$lbl.TextAlign = [System.Drawing.ContentAlignment]::MiddleCenter
$lbl.Text = "Escolha a pasta na janela do Windows.`nSe nao aparecer, use Alt+Tab."
$owner.Controls.Add($lbl)
$owner.Show()
[System.Windows.Forms.Application]::DoEvents()
try {
  [void][UnitecFg]::ShowWindow($owner.Handle, [UnitecFg]::SW_RESTORE)
  [void][UnitecFg]::BringWindowToTop($owner.Handle)
  [void][UnitecFg]::SetForegroundWindow($owner.Handle)
  $owner.Activate()
} catch { }

$dialog = New-Object System.Windows.Forms.FolderBrowserDialog
$dialog.Description = $env:UNITEC_BACKUP_DIALOG_DESC
$dialog.ShowNewFolderButton = $true
$initial = $env:UNITEC_BACKUP_INITIAL
if ($initial -and (Test-Path -LiteralPath $initial)) {
    $dialog.SelectedPath = $initial
}

try {
    $result = $dialog.ShowDialog($owner)
    if ($result -eq [System.Windows.Forms.DialogResult]::OK -and $dialog.SelectedPath) {
        [Console]::Out.Write($dialog.SelectedPath)
    }
} finally {
    $owner.Close()
    $owner.Dispose()
    $dialog.Dispose()
}
PS1;

        $process = new \Symfony\Component\Process\Process([
            'powershell.exe',
            '-NoProfile',
            '-STA',
            '-ExecutionPolicy', 'Bypass',
            '-Command', $script,
        ]);
        $process->setTimeout(300);
        $process->setEnv([
            'UNITEC_BACKUP_INITIAL' => $initialPath,
            'UNITEC_BACKUP_DIALOG_DESC' => $description,
            'SystemRoot' => (string) (getenv('SystemRoot') ?: 'C:\\Windows'),
            'WINDIR' => (string) (getenv('WINDIR') ?: 'C:\\Windows'),
        ]);
        $process->run();

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput().' '.$process->getOutput());

            throw new \RuntimeException($error !== '' ? $error : 'Falha ao abrir o diálogo de pasta.');
        }

        $path = trim($process->getOutput());

        if ($path === '') {
            return null;
        }

        return str_replace('/', '\\', $path);
    }

    /**
     * Abre o Explorer ancorado ao monitor da janela ativa (ERP),
     * para não surgir atrás / em coordenadas de outro monitor.
     */
    protected function openWindowsExplorerOnActiveScreen(string $path): void
    {
        $path = str_replace(['"', "'"], '', $path);
        $script = <<<'PS1'
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing

if (-not ('UnitecWin32' -as [type])) {
  Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class UnitecWin32 {
  [DllImport("user32.dll")] public static extern IntPtr GetForegroundWindow();
  [DllImport("user32.dll")] public static extern bool GetWindowRect(IntPtr hWnd, out RECT lpRect);
  [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr hWnd);
  [StructLayout(LayoutKind.Sequential)] public struct RECT {
    public int Left; public int Top; public int Right; public int Bottom;
  }
}
'@
}

$fg = [UnitecWin32]::GetForegroundWindow()
$cx = 0
$cy = 0
if ($fg -ne [IntPtr]::Zero) {
  $rect = New-Object UnitecWin32+RECT
  if ([UnitecWin32]::GetWindowRect($fg, [ref]$rect)) {
    $cx = [int](($rect.Left + $rect.Right) / 2)
    $cy = [int](($rect.Top + $rect.Bottom) / 2)
  }
}
if ($cx -eq 0 -and $cy -eq 0) {
  $pt = [System.Windows.Forms.Cursor]::Position
  $cx = [int]$pt.X
  $cy = [int]$pt.Y
}

$point = New-Object System.Drawing.Point $cx, $cy
$screen = [System.Windows.Forms.Screen]::FromPoint($point)
$wa = $screen.WorkingArea
if ($cx -lt $wa.Left -or $cx -ge $wa.Right -or $cy -lt $wa.Top -or $cy -ge $wa.Bottom) {
  $cx = $wa.Left + [int]($wa.Width / 2)
  $cy = $wa.Top + [int]($wa.Height / 2)
}

$anchor = New-Object System.Windows.Forms.Form
$anchor.ShowInTaskbar = $false
$anchor.FormBorderStyle = [System.Windows.Forms.FormBorderStyle]::None
$anchor.Opacity = 0.01
$anchor.Width = 8
$anchor.Height = 8
$anchor.StartPosition = [System.Windows.Forms.FormStartPosition]::Manual
$anchor.Location = New-Object System.Drawing.Point ($cx - 4), ($cy - 4)
$anchor.TopMost = $true
$anchor.Show()
[System.Windows.Forms.Application]::DoEvents()

try {
  $target = $env:UNITEC_BACKUP_OPEN_PATH
  Start-Process -FilePath 'explorer.exe' -ArgumentList @($target) | Out-Null
  Start-Sleep -Milliseconds 400
  try {
    $shell = New-Object -ComObject Shell.Application
    foreach ($win in @($shell.Windows())) {
      try {
        if ([IntPtr]$win.HWND -eq [IntPtr]::Zero) { continue }
        $locPath = ''
        try { $locPath = [string]$win.Document.Folder.Self.Path } catch { }
        if ($locPath -and ($locPath.TrimEnd('\') -ieq $target.TrimEnd('\'))) {
          [void][UnitecWin32]::SetForegroundWindow([IntPtr]$win.HWND)
          break
        }
      } catch { }
    }
  } catch { }
} finally {
  $anchor.Close()
  $anchor.Dispose()
}
PS1;

        $this->runWindowsStaPowerShell($script, [
            'UNITEC_BACKUP_OPEN_PATH' => $path,
        ], 30);
    }

    /**
     * Executa script PowerShell STA a partir de arquivo temporário (evita quebra de quoting).
     *
     * @param  array<string, string>  $env
     */
    protected function runWindowsStaPowerShell(string $script, array $env = [], int $timeoutSeconds = 60): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'unitec_bkp_');
        if ($tmp === false) {
            throw new \RuntimeException('Não foi possível criar script temporário do seletor de pasta.');
        }

        $ps1 = $tmp.'.ps1';
        @unlink($tmp);

        try {
            if (file_put_contents($ps1, $script) === false) {
                throw new \RuntimeException('Não foi possível gravar script temporário do seletor de pasta.');
            }

            $process = new \Symfony\Component\Process\Process([
                'powershell.exe',
                '-NoProfile',
                '-STA',
                '-ExecutionPolicy', 'Bypass',
                '-File', $ps1,
            ]);
            $process->setTimeout($timeoutSeconds);
            $process->setEnv(array_merge([
                'SystemRoot' => (string) (getenv('SystemRoot') ?: 'C:\\Windows'),
                'WINDIR' => (string) (getenv('WINDIR') ?: 'C:\\Windows'),
            ], $env));
            $process->run();

            if (! $process->isSuccessful()) {
                $error = trim($process->getErrorOutput().' '.$process->getOutput());

                throw new \RuntimeException($error !== '' ? $error : 'Falha ao executar PowerShell do seletor de pasta.');
            }

            return (string) $process->getOutput();
        } finally {
            if (is_file($ps1)) {
                @unlink($ps1);
            }
        }
    }
}
