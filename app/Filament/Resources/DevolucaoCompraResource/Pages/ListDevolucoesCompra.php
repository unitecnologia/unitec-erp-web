<?php

namespace App\Filament\Resources\DevolucaoCompraResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Resources\DevolucaoCompraResource;
use App\Filament\Resources\DevolucaoCompraResource\Pages\Concerns\ManagesDevolucaoCompraModal;
use App\Filament\Resources\NfeResource;
use App\Filament\Resources\PersonResource;
use App\Models\DevolucaoCompra;
use App\Models\Nfe;
use App\Models\NotaFornecedor;
use App\Support\Erp\Compras\CancelarDevolucaoCompraService;
use App\Support\Erp\Compras\ReabrirDevolucaoCompraService;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Nfe\NfeClienteCadastro;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ListDevolucoesCompra extends ListRecords
{
    use InteractsWithErpListPage;
    use ManagesDevolucaoCompraModal;

    protected static string $resource = DevolucaoCompraResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'fornecedor';

    #[Url(as: 'status')]
    public string $statusFilter = 'todos';

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    // Nota de entrada aberta para consulta (DANFE somente leitura); só o servidor define.
    #[Locked]
    public ?int $notaOriginalId = null;

    // Estado das confirmações: só o servidor altera (o navegador não escolhe qual devolução confirmar).
    #[Locked]
    public bool $reabrirConfirmOpen = false;

    #[Locked]
    public ?int $reabrirConfirmId = null;

    #[Locked]
    public bool $cancelarConfirmOpen = false;

    #[Locked]
    public ?int $cancelarConfirmId = null;

    public bool $osClienteFiscalIncompletoOpen = false;

    /** @var list<string> */
    public array $osClienteFiscalIncompletoCampos = [];

    #[Locked]
    public string $osClienteFiscalIncompletoNome = '';

    #[Locked]
    public ?int $osClienteFiscalIncompletoId = null;

    #[Locked]
    public string $osClienteFiscalIncompletoDocumento = 'NF-e';

    #[Locked]
    public string $osClienteFiscalIncompletoAtalho = 'F7';

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Devolução de Compra');

        if ($this->periodoDe === '') {
            $this->periodoDe = now()->startOfMonth()->format('Y-m-d');
        }

        if ($this->periodoAte === '') {
            $this->periodoAte = now()->endOfMonth()->format('Y-m-d');
        }

        if ($this->periodoDeApplied === '') {
            $this->periodoDeApplied = $this->periodoDe;
        }

        if ($this->periodoAteApplied === '') {
            $this->periodoAteApplied = $this->periodoAte;
        }

        $this->dispatch(
            'erp-hydrate-devcompra-dates',
            de: $this->periodoDe,
            ate: $this->periodoAte,
        );
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-devolucao-compra-page';
    }

    protected function erpListEntityName(): string
    {
        return 'uma devolução de compra';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-orcamentos__input',
            'create' => 'createDevolucao',
            'edit' => 'editDevolucao',
            'delete' => 'cancelDevolucao',
            'extraKeys' => [
                'F6' => ['method' => 'modulePending', 'params' => ['Imprimir devolução']],
                'F7' => ['method' => 'emitirNfeDevolucaoCompra'],
                'F8' => ['method' => 'reabrirDevolucao'],
            ],
        ];
    }

    public function emitirNfeDevolucaoCompra(): void
    {
        $id = $this->highlightedRecordIdOrNotify('emitir NF-e');

        if (! $id) {
            return;
        }

        if (! ErpAccess::currentCan('nfe.access')) {
            Notification::make()
                ->title('Sem permissão para acessar NF-e.')
                ->warning()
                ->send();

            return;
        }

        if (! ErpAccess::currentCan('nfe.emit')) {
            Notification::make()
                ->title('Sem permissão para emitir NF-e.')
                ->warning()
                ->send();

            return;
        }

        $empresaId = ErpContext::currentEmpresaId();

        $devolucao = DevolucaoCompra::query()
            ->with(['compra', 'fornecedor', 'itens'])
            ->when($empresaId, fn (Builder $query, int $eid) => $query->where('empresa_id', $eid))
            ->find($id);

        if (! $devolucao) {
            Notification::make()
                ->title('Devolução de compra não encontrada.')
                ->warning()
                ->send();

            return;
        }

        try {
            app(NfeDevolucaoCompraService::class)->validar($devolucao);
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Não foi possível emitir a NF-e de devolução.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        $faltando = NfeClienteCadastro::camposFaltantesDoFornecedor($devolucao->fornecedor);

        if ($faltando !== []) {
            $this->osClienteFiscalIncompletoOpen = true;
            $this->osClienteFiscalIncompletoCampos = $faltando;
            $this->osClienteFiscalIncompletoNome = trim((string) (
                $devolucao->fornecedor?->nome_razao
                ?? $devolucao->fornecedor_nome
                ?? '—'
            )) ?: '—';
            $this->osClienteFiscalIncompletoId = $devolucao->fornecedor_id !== null
                ? (int) $devolucao->fornecedor_id
                : null;
            $this->osClienteFiscalIncompletoDocumento = 'NF-e';
            $this->osClienteFiscalIncompletoAtalho = 'F7';

            return;
        }

        $this->redirect(NfeResource::getUrl('index').'?devolucao_compra_id='.$devolucao->id);
    }

    public function fecharOsClienteFiscalIncompleto(): void
    {
        $this->osClienteFiscalIncompletoOpen = false;
        $this->osClienteFiscalIncompletoCampos = [];
        $this->osClienteFiscalIncompletoNome = '';
        $this->osClienteFiscalIncompletoId = null;
        $this->osClienteFiscalIncompletoDocumento = 'NF-e';
        $this->osClienteFiscalIncompletoAtalho = 'F7';
    }

    public function abrirCadastroClienteFiscalIncompleto(): void
    {
        $fornecedorId = $this->osClienteFiscalIncompletoId;

        $this->fecharOsClienteFiscalIncompleto();

        if ($fornecedorId === null || $fornecedorId < 1) {
            Notification::make()->title('Fornecedor não encontrado para correção.')->warning()->send();

            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'pessoas.update')) {
            return;
        }

        $this->redirect(PersonResource::getUrl('edit', ['record' => $fornecedorId]), navigate: false);
    }

    /**
     * Amarelo no F7: fornecedor incompleto na linha já carregada (sem query extra).
     */
    public function devolucaoSelecionadaNfeFornecedorIncompleto(): bool
    {
        if (! $this->highlightedRecordId) {
            return false;
        }

        try {
            $records = $this->getTableRecords();
        } catch (\Throwable) {
            return false;
        }

        foreach ($records as $record) {
            if (! $record instanceof DevolucaoCompra || (int) $record->getKey() !== (int) $this->highlightedRecordId) {
                continue;
            }

            if (! $this->devolucaoListaPodeEmitirNfe($record)) {
                return false;
            }

            return NfeClienteCadastro::camposFaltantesDoFornecedor($record->fornecedor) !== [];
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    protected function erpListRecordClasses(Model $record): array
    {
        if (! $record instanceof DevolucaoCompra || ! $this->devolucaoListaPodeEmitirNfe($record)) {
            return [];
        }

        $classes = ['erp-devcompra-row--nfe-pendente'];

        // Usa fornecedor já eager-loaded — sem consulta extra por linha.
        if (NfeClienteCadastro::camposFaltantesDoFornecedor($record->fornecedor) !== []) {
            $classes[] = 'erp-devcompra-row--nfe-fornecedor-incompleto';
        }

        return $classes;
    }

    /**
     * Finalizada e sem NF-e impeditiva (relação nfe já carregada na grade).
     */
    private function devolucaoListaPodeEmitirNfe(DevolucaoCompra $devolucao): bool
    {
        if ($devolucao->situacao !== DevolucaoCompra::SITUACAO_FINALIZADA) {
            return false;
        }

        $nfe = $devolucao->nfe;

        if ($nfe === null) {
            return true;
        }

        // Mesma ideia de temNfeImpeditiva: ABERTA ainda permite seguir; demais bloqueiam.
        return (string) $nfe->status === Nfe::STATUS_ABERTA;
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(DevolucaoCompraResource::table($table));
    }

    protected function getTableQuery(): Builder
    {
        return $this->buildListQuery();
    }

    protected function buildListQuery(): Builder
    {
        $query = parent::getTableQuery()
            ->with([
                'fornecedor',
                'compra:id,numero_nota',
                'nfe:id,devolucao_compra_id,numero,status',
            ]);

        $empresaId = ErpContext::currentEmpresaId();
        if ($empresaId) {
            $query->where('empresa_id', $empresaId);
        }

        if ($this->statusFilter !== 'todos') {
            $query->where('situacao', $this->statusFilter);
        }

        // `data` é DATE: comparar direto mantém o índice (whereDate envolveria a coluna em DATE()).
        if ($de = $this->normalizePeriodDate($this->periodoDeApplied)) {
            $query->where('data', '>=', $de);
        }

        if ($ate = $this->normalizePeriodDate($this->periodoAteApplied)) {
            $query->where('data', '<=', $ate);
        }

        if (filled($this->localSearch)) {
            $this->applyLocalSearch($query, $this->localSearch);
        }

        return $query;
    }

    protected function applyLocalSearch(Builder $query, string $term): void
    {
        $term = mb_strtoupper(trim($term), 'UTF-8');

        if ($term === '') {
            return;
        }

        $column = in_array($this->searchColumn, ['numero', 'fornecedor', 'compra', 'nota'], true)
            ? $this->searchColumn
            : 'fornecedor';

        $like = '%'.$term.'%';

        match ($column) {
            'numero' => $query->where(function (Builder $q) use ($like, $term): void {
                $q->where('numero', 'like', $like);
                if (is_numeric($term)) {
                    $q->orWhere('codigo_legado', (int) $term);
                }
            }),
            'fornecedor' => $query->where(function (Builder $q) use ($like): void {
                $q->where('fornecedor_nome', 'like', $like)
                    ->orWhereHas('fornecedor', fn (Builder $c): Builder => $c->where('nome_razao', 'like', $like));
            }),
            'compra' => $query->where('compra_numero', 'like', $like),
            'nota' => $query->whereHas('compra', fn (Builder $c): Builder => $c->where('numero_nota', 'like', $like)),
        };
    }

    /**
     * Abre a NF-e de entrada da compra para consulta (mesmo DANFE somente leitura de Notas de Fornecedores).
     * A nota é resolvida só no clique: a listagem não consulta a nota por linha.
     */
    public function openNotaOriginal(int $devolucaoId): void
    {
        $devolucao = DevolucaoCompraResource::getEloquentQuery()
            ->with('compra:id,empresa_id,chave_nfe')
            ->find($devolucaoId);

        $compra = $devolucao?->compra;
        $chave = preg_replace('/\D/', '', (string) ($compra?->chave_nfe ?? '')) ?? '';

        $nota = $compra === null ? null : NotaFornecedor::query()
            ->where(function (Builder $q) use ($compra, $chave): void {
                $q->where('compra_id', $compra->id);

                if ($chave !== '') {
                    $q->orWhere('chave', $chave);
                }
            })
            ->when(ErpContext::currentEmpresaId(), fn (Builder $q, int $empresaId): Builder => $q->where(
                fn (Builder $e): Builder => $e->whereNull('empresa_id')->orWhere('empresa_id', $empresaId)
            ))
            ->orderByDesc('id')
            ->first(['id', 'chave']);

        if (! $nota || blank($nota->chave)) {
            Notification::make()
                ->title($nota ? 'Nota de entrada sem chave de acesso para gerar o DANFE.' : 'Nota de entrada original não localizada.')
                ->warning()
                ->send();

            return;
        }

        $this->notaOriginalId = (int) $nota->id;
    }

    public function closeNotaOriginal(): void
    {
        $this->notaOriginalId = null;
    }

    #[Computed]
    public function filteredTotal(): float
    {
        return (float) $this->buildListQuery()->sum('total');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.devolucoes-compra.screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.devolucoes-compra.footer-total'),
                View::make('filament.components.erp.devolucoes-compra.action-bar'),
                View::make('filament.components.erp.devolucoes-compra.lancamento-modal'),
                View::make('filament.components.erp.devolucoes-compra.reabrir-confirm-modal'),
                View::make('filament.components.erp.devolucoes-compra.cancelar-confirm-modal'),
                View::make('filament.components.erp.devolucoes-compra.nfe-fornecedor-incompleto-modal'),
                View::make('filament.components.erp.devolucoes-compra.nota-original-modal'),
            ]);
    }

    public function setStatusFilter(string $filter): void
    {
        $allowed = [
            'todos',
            DevolucaoCompra::SITUACAO_ABERTA,
            DevolucaoCompra::SITUACAO_FINALIZADA,
            DevolucaoCompra::SITUACAO_CANCELADA,
        ];

        if (! in_array($filter, $allowed, true)) {
            return;
        }

        $this->statusFilter = $filter;
        $this->clearListSelection();
        $this->resetTable();
    }

    public function applyPeriodFilter(): void
    {
        $this->syncAppliedPeriodFilter();
        $this->notifyPeriodFilterResult();
    }

    public function applyPeriodFilterAuto(?string $de = null, ?string $ate = null, ?int $seq = null): void
    {
        if ($de !== null) {
            $this->periodoDe = trim($de);
        }
        if ($ate !== null) {
            $this->periodoAte = trim($ate);
        }

        $this->syncAppliedPeriodFilter();
    }

    protected function syncAppliedPeriodFilter(): void
    {
        $this->periodoDe = $this->normalizePeriodDate($this->periodoDe) ?? trim($this->periodoDe);
        $this->periodoAte = $this->normalizePeriodDate($this->periodoAte) ?? trim($this->periodoAte);

        $this->periodoDeApplied = $this->periodoDe !== '' ? $this->periodoDe : '';
        $this->periodoAteApplied = $this->periodoAte !== '' ? $this->periodoAte : '';

        if (
            filled($this->periodoDeApplied)
            && filled($this->periodoAteApplied)
            && $this->periodoDeApplied > $this->periodoAteApplied
        ) {
            [$this->periodoDeApplied, $this->periodoAteApplied] = [$this->periodoAteApplied, $this->periodoDeApplied];
            $this->periodoDe = $this->periodoDeApplied;
            $this->periodoAte = $this->periodoAteApplied;
        }

        $this->clearListSelection();
        $this->resetPage();
        $this->resetTable();
    }

    protected function notifyPeriodFilterResult(): void
    {
        $count = $this->buildListQuery()->count();

        if ($count === 0) {
            Notification::make()
                ->title('Nenhuma devolução neste período.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title("Período filtrado. {$count} devolução(ões) encontrada(s).")
            ->success()
            ->send();
    }

    protected function normalizePeriodDate(?string $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $m) === 1) {
            return "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    public function updatedSearchColumn(): void
    {
        $this->localSearch = '';
        $this->clearListSelection();
        $this->resetTable();
    }

    public function createDevolucao(): void
    {
        $this->openCreateModal();
    }

    public function editDevolucao(): void
    {
        $id = $this->highlightedRecordIdOrNotify('edit');

        if (! $id) {
            return;
        }

        $empresaId = ErpContext::currentEmpresaId();

        $record = DevolucaoCompra::query()
            ->when($empresaId, fn (Builder $query, int $eid) => $query->where('empresa_id', $eid))
            ->find($id);

        if (! $record) {
            Notification::make()->title('Devolução de compra não encontrada.')->warning()->send();

            return;
        }

        if (! $record->isEditable()) {
            Notification::make()
                ->title('Somente devolução aberta pode ser alterada.')
                ->warning()
                ->send();

            return;
        }

        $this->openEditModal((int) $id);
    }

    public function cancelDevolucao(): void
    {
        $id = $this->highlightedRecordIdOrNotify('delete');

        if (! $id) {
            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.update')) {
            return;
        }

        $empresaId = ErpContext::currentEmpresaId();

        $record = DevolucaoCompra::query()
            ->when($empresaId, fn (Builder $query, int $eid) => $query->where('empresa_id', $eid))
            ->find($id);

        if (! $record) {
            Notification::make()->title('Devolução de compra não encontrada.')->warning()->send();

            return;
        }

        if ($record->situacao === DevolucaoCompra::SITUACAO_CANCELADA) {
            Notification::make()->title('Devolução já está cancelada.')->warning()->send();

            return;
        }

        if ($record->situacao === DevolucaoCompra::SITUACAO_FINALIZADA) {
            Notification::make()
                ->title('Não é possível cancelar uma devolução finalizada.')
                ->body('Use Reabrir (F8) para estornar o estoque e voltar à situação Aberta.')
                ->warning()
                ->send();

            return;
        }

        // Cancelamento só acontece após confirmação (Sim/Não), no mesmo padrão do Reabrir.
        $this->cancelarConfirmId = (int) $record->id;
        $this->cancelarConfirmOpen = true;
    }

    public function cancelCancelarDevolucao(): void
    {
        $this->cancelarConfirmOpen = false;
        $this->cancelarConfirmId = null;
    }

    public function confirmCancelarDevolucao(): void
    {
        $id = $this->cancelarConfirmId;
        $this->cancelCancelarDevolucao();

        if (! $id) {
            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.update')) {
            return;
        }

        try {
            app(CancelarDevolucaoCompraService::class)->cancelar((int) $id);
        } catch (DomainException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();

            return;
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()->title('Não foi possível cancelar a devolução.')->danger()->send();

            return;
        }

        $this->clearListSelection();
        $this->resetTable();

        Notification::make()->title('Devolução cancelada.')->success()->send();
    }

    public function reabrirDevolucao(): void
    {
        $id = $this->highlightedRecordIdOrNotify('reabrir');

        if (! $id) {
            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.update')) {
            return;
        }

        $empresaId = ErpContext::currentEmpresaId();

        $record = DevolucaoCompra::query()
            ->when($empresaId, fn (Builder $query, int $eid) => $query->where('empresa_id', $eid))
            ->find($id);

        if (! $record) {
            Notification::make()
                ->title('Devolução de compra não encontrada.')
                ->warning()
                ->send();

            return;
        }

        if ($record->situacao === DevolucaoCompra::SITUACAO_ABERTA) {
            Notification::make()
                ->title('Devolução já está aberta.')
                ->warning()
                ->send();

            return;
        }

        if ($record->situacao === DevolucaoCompra::SITUACAO_CANCELADA) {
            Notification::make()
                ->title('Devolução cancelada não pode ser reaberta.')
                ->warning()
                ->send();

            return;
        }

        if ($record->situacao !== DevolucaoCompra::SITUACAO_FINALIZADA) {
            Notification::make()
                ->title('Só é possível reabrir devolução finalizada.')
                ->warning()
                ->send();

            return;
        }

        $this->reabrirConfirmId = (int) $record->id;
        $this->reabrirConfirmOpen = true;
    }

    public function cancelReabrirDevolucao(): void
    {
        $this->reabrirConfirmOpen = false;
        $this->reabrirConfirmId = null;
    }

    public function confirmReabrirDevolucao(): void
    {
        $id = $this->reabrirConfirmId;
        $this->cancelReabrirDevolucao();

        if (! $id) {
            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.update')) {
            return;
        }

        $empresaId = ErpContext::currentEmpresaId();

        $record = DevolucaoCompra::query()
            ->when($empresaId, fn (Builder $query, int $eid) => $query->where('empresa_id', $eid))
            ->find($id);

        if (! $record) {
            Notification::make()
                ->title('Devolução de compra não encontrada.')
                ->warning()
                ->send();

            return;
        }

        try {
            $reabrirService = new ReabrirDevolucaoCompraService();
            $reabrirService->reabrir($record);
        } catch (DomainException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->warning()
                ->send();

            return;
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Não foi possível reabrir a devolução.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->clearListSelection();
        $this->resetTable();

        Notification::make()
            ->title('Devolução reaberta')
            ->body(trim($reabrirService->descricaoResultado().' Use Alterar (F3) para editar.'))
            ->success()
            ->send();
    }
}
