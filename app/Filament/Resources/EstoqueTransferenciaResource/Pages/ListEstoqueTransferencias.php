<?php

namespace App\Filament\Resources\EstoqueTransferenciaResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpPermissions;
use App\Filament\Resources\EstoqueTransferenciaResource;
use App\Filament\Resources\EstoqueTransferenciaResource\Pages\Concerns\ManagesEstoqueTransferenciaForm;
use App\Models\EstoqueTransferencia;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\EstoqueTransferenciaException;
use App\Support\Erp\EstoqueTransferenciaService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class ListEstoqueTransferencias extends ListRecords
{
    use InteractsWithErpListPage;
    use InteractsWithErpPermissions;
    use ManagesEstoqueTransferenciaForm;

    protected static string $resource = EstoqueTransferenciaResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'numero';

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    /** @var list<string> */
    public array $selecionados = [];

    public bool $showTransferCancelConfirm = false;

    public bool $transferCancelando = false;

    public int $transferCancelId = 0;

    public string $transferCancelNumero = '';

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Transferência de Estoque');

        if ($this->periodoDe === '') {
            $this->periodoDe = now()->startOfMonth()->format('Y-m-d');
        }

        if ($this->periodoAte === '') {
            $this->periodoAte = now()->format('Y-m-d');
        }

        if ($this->periodoDeApplied === '') {
            $this->periodoDeApplied = $this->periodoDe;
        }

        if ($this->periodoAteApplied === '') {
            $this->periodoAteApplied = $this->periodoAte;
        }
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-ajustes-estoque-page';
    }

    /**
     * @return array<int, string>
     */
    protected function erpListExtraPageClasses(): array
    {
        return ['erp-estoque-transf-page'];
    }

    protected function erpListEntityName(): string
    {
        return 'uma transferência';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-ajustes-estoque__input',
            'searchFocusKey' => 'F5',
            'create' => 'createTransferencia',
            'edit' => 'viewTransferencia',
            'delete' => null,
            'extraKeys' => [],
            'blockingSelector' => '.erp-estoque-transf-modal, .erp-aviso-modal',
        ];
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(EstoqueTransferenciaResource::table($table));
    }

    /**
     * @return array<int, string>
     */
    protected function erpListRecordClasses(Model $record): array
    {
        if (in_array((string) (int) $record->getKey(), $this->selecionados, true)) {
            return ['erp-estoque-transf-row--checked'];
        }

        return [];
    }

    public function syncSelecionado(int $id, bool $checked): void
    {
        $key = (string) (int) $id;
        $this->selecionados = array_values(array_unique(array_map(
            static fn (mixed $item): string => (string) (int) $item,
            $this->selecionados,
        )));

        $has = in_array($key, $this->selecionados, true);

        if ($checked && ! $has) {
            $this->selecionados[] = $key;
        } elseif (! $checked && $has) {
            $this->selecionados = array_values(array_filter(
                $this->selecionados,
                static fn (string $item): bool => $item !== $key,
            ));
        }

        $this->skipRender();
    }

    protected function getTableQuery(): Builder
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        $query = parent::getTableQuery()
            ->with(['estoqueOrigem:id,codigo,nome', 'estoqueDestino:id,codigo,nome'])
            ->withCount('itens')
            ->when($empresaId > 0, fn (Builder $q): Builder => $q->where('empresa_origem_id', $empresaId));

        if (filled($this->periodoDeApplied)) {
            $query->whereDate('data', '>=', $this->periodoDeApplied);
        }

        if (filled($this->periodoAteApplied)) {
            $query->whereDate('data', '<=', $this->periodoAteApplied);
        }

        if (filled($this->localSearch)) {
            $term = mb_strtoupper(trim($this->localSearch), 'UTF-8');
            $like = '%'.$term.'%';

            match ($this->searchColumn) {
                'origem' => $query->whereHas(
                    'estoqueOrigem',
                    fn (Builder $e): Builder => $e->where('nome', 'like', $like)->orWhere('codigo', 'like', $like)
                ),
                'destino' => $query->whereHas(
                    'estoqueDestino',
                    fn (Builder $e): Builder => $e->where('nome', 'like', $like)->orWhere('codigo', 'like', $like)
                ),
                default => $query->where('numero', 'like', $like),
            };
        }

        return $query;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.estoque-transferencias.screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.estoque-transferencias.action-bar'),
                View::make('filament.components.erp.estoque-transferencias.modal'),
                View::make('filament.components.erp.estoque-transferencias.cancel-confirm'),
            ]);
    }

    public function applyPeriodFilter(): void
    {
        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;
        $this->clearListSelection();
        $this->resetTable();

        Notification::make()->title('Período filtrado.')->success()->send();
    }

    public function search(): void
    {
        $this->clearListSelection();
        $this->resetTable();
    }

    public function clearSearch(): void
    {
        $this->localSearch = '';
        $this->searchColumn = 'numero';
        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedSearchColumn(): void
    {
        $this->localSearch = '';
        $this->clearListSelection();
        $this->resetTable();
    }

    public function refreshTable(): void
    {
        if ($this->showTransferForm) {
            return;
        }

        $this->clearListSelection();
        $this->resetTable();
        Notification::make()->title('Lista atualizada.')->success()->send();
    }

    public function pedirCancelarTransferencia(): void
    {
        if ($this->showTransferForm || $this->showTransferCancelConfirm || $this->transferCancelando) {
            return;
        }

        $record = $this->transferenciaSelecionadaUnica('cancelar');
        if ($record === null) {
            return;
        }

        if ($record->isCancelada()) {
            Notification::make()->title('Esta transferência já está cancelada.')->warning()->send();

            return;
        }

        if (! $record->isConfirmada()) {
            Notification::make()
                ->title('Só é possível cancelar transferências confirmadas.')
                ->body('Situação atual: '.$record->situacaoLabel().'.')
                ->warning()
                ->send();

            return;
        }

        $this->transferCancelId = (int) $record->id;
        $this->transferCancelNumero = (string) $record->numero;
        $this->showTransferCancelConfirm = true;
    }

    public function fecharCancelarTransferencia(): void
    {
        if ($this->transferCancelando) {
            return;
        }

        $this->showTransferCancelConfirm = false;
        $this->transferCancelId = 0;
        $this->transferCancelNumero = '';
    }

    public function confirmarCancelarTransferencia(): void
    {
        if ($this->transferCancelando) {
            Notification::make()
                ->title('Cancelamento em andamento.')
                ->body('Aguarde o término do cancelamento atual.')
                ->warning()
                ->send();

            return;
        }

        if (! $this->showTransferCancelConfirm || $this->transferCancelId <= 0) {
            return;
        }

        if (! $this->erpCan('ajuste_estoque.access')
            && ! $this->erpCan('ajuste_estoque.create')
            && ! $this->erpCan('transferencia_estoque.access')
            && ! $this->erpCan('transferencia_estoque.create')) {
            Notification::make()->title('Sem permissão para cancelar transferência.')->warning()->send();

            return;
        }

        $this->transferCancelando = true;
        $id = $this->transferCancelId;
        $numero = $this->transferCancelNumero;

        try {
            app(EstoqueTransferenciaService::class)->cancelarConfirmada(
                $id,
                (int) (ErpContext::currentEmpresaId() ?? 0),
                (int) (Auth::id() ?? 0),
            );

            $this->showTransferCancelConfirm = false;
            $this->transferCancelId = 0;
            $this->transferCancelNumero = '';
            $this->selecionados = [];
            $this->highlightedRecordId = $id;
            $this->resetTable();

            Notification::make()
                ->title('Transferência '.$numero.' cancelada.')
                ->body('Saldos de origem e destino estornados. Histórico preservado.')
                ->success()
                ->send();
        } catch (EstoqueTransferenciaException $e) {
            Notification::make()
                ->title('Não foi possível cancelar.')
                ->body($e->getMessage())
                ->danger()
                ->send();
        } finally {
            $this->transferCancelando = false;
        }
    }

    public function imprimirTransferenciaSelecionada(): void
    {
        if ($this->showTransferForm || $this->showTransferCancelConfirm) {
            return;
        }

        $record = $this->transferenciaSelecionadaUnica('imprimir');
        if ($record === null) {
            return;
        }

        $url = route('erp.reports.estoque-transferencia', [
            'id' => (int) $record->id,
        ]);

        $this->dispatch('erp-transf-imprimir', url: $url);
        $this->skipRender();
    }

    protected function clearListSelection(): void
    {
        $this->highlightedRecordId = null;
        $this->selecionados = [];
    }

    private function transferenciaSelecionadaUnica(string $acao): ?EstoqueTransferencia
    {
        $ids = array_values(array_unique(array_filter(array_map(
            'intval',
            $this->selecionados,
        ))));

        if ($ids === []) {
            Notification::make()
                ->title('Marque a transferência para '.$acao.'.')
                ->warning()
                ->send();

            return null;
        }

        if (count($ids) > 1) {
            Notification::make()
                ->title('Marque apenas uma transferência para '.$acao.'.')
                ->warning()
                ->send();

            return null;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $record = EstoqueTransferencia::query()
            ->whereKey($ids[0])
            ->when($empresaId > 0, fn (Builder $q): Builder => $q->where('empresa_origem_id', $empresaId))
            ->first(['id', 'numero', 'situacao', 'empresa_origem_id']);

        if ($record === null) {
            Notification::make()->title('Transferência não encontrada.')->warning()->send();

            return null;
        }

        return $record;
    }
}
