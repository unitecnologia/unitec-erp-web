<?php

namespace App\Filament\Resources\ContaPagarResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpPermissions;
use App\Filament\Concerns\InteractsWithLocalFornecedorSearchLookup;
use App\Filament\Resources\ContaPagarResource;
use App\Filament\Resources\ContaPagarResource\Pages\Concerns\ManagesContaPagarBaixaModal;
use App\Filament\Resources\ContaPagarResource\Pages\Concerns\ManagesContaPagarDesdobramentos;
use App\Filament\Resources\ContaPagarResource\Pages\Concerns\ManagesContaPagarFormModal;
use App\Filament\Resources\ContaPagarResource\Pages\Concerns\ManagesContaPagarViewModal;
use App\Livewire\Erp\ContaPagarListTable;
use App\Models\ContaPagar;
use App\Models\Person;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Financeiro\ContaPagarExclusaoService;
use App\Support\Erp\Queries\ContaPagarListQueryBuilder;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class ListContasPagar extends ListRecords
{
    use InteractsWithErpListPage;
    use InteractsWithErpPermissions;
    use InteractsWithLocalFornecedorSearchLookup;
    use ManagesContaPagarBaixaModal;
    use ManagesContaPagarDesdobramentos;
    use ManagesContaPagarFormModal;
    use ManagesContaPagarViewModal;

    protected static string $resource = ContaPagarResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'vencimento';

    /** @var list<string> */
    public array $searchFieldsActive = ['fornecedor', 'vencimento'];

    /** @var array<string, string> */
    public array $localSearchByField = [];

    #[Url(as: 'situacao')]
    public string $situacaoFilter = 'todos';

    public string $viewTab = 'titulos';

    /** @var list<int|string> */
    public array $selecionadosParaBaixa = [];

    public string $localSearchDe = '';

    public string $localSearchAte = '';

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Contas a Pagar');

        $this->searchFieldsActive = $this->ensureTwoSearchFields($this->normalizedSearchFieldsActive());
        $this->searchColumn = $this->searchFieldsActive[array_key_last($this->searchFieldsActive)] ?? 'vencimento';
        $this->hydrateLocalSearchByFieldFromLegacy();

        if ($this->activeDateSearchColumn() !== null) {
            $this->applyCurrentMonthDateFilter();
        }
    }

    public function mountInteractsWithTable(): void
    {
    }

    public function shouldSkipContaPagarFornecedorSearch(): bool
    {
        return $this->shouldSkipFornecedorSearchWhileTyping();
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-pagar-page';
    }

    protected function erpListEntityName(): string
    {
        return 'uma conta';
    }

    protected function customErpListKeyboardConfig(): array
    {
        $extra = [
            'F4' => ['method' => 'printContasPagar'],
            'F7' => ['method' => 'baixarConta'],
            'F8' => ['method' => 'verHistoricoPagamentos'],
        ];

        if ($this->viewTab === 'desdobramentos') {
            $extra = [
                'F8' => ['method' => 'pedirEstornoDesdobramento'],
            ];
        }

        return [
            'searchInput' => '.erp-pagar__search-text, .erp-pagar__search-date-from, .erp-field-dd__btn',
            'create' => 'createConta',
            'edit' => 'editConta',
            'delete' => 'pedirExcluirConta',
            'extraKeys' => $extra,
            'blockingSelector' => '.erp-pagar-forn-rapido, .erp-pagar-plano-rapido, .erp-lookup-modal',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function erpListExtraPageClasses(): array
    {
        return $this->viewTab === 'desdobramentos'
            ? ['erp-pagar-page--desdobramentos']
            : [];
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(ContaPagarResource::table($table));
    }

    /**
     * @return array<int, string>
     */
    protected function erpListRecordClasses(Model $record): array
    {
        if ((float) $record->saldo <= 0) {
            return ['erp-pagar-row--paga'];
        }

        if ($record->vencimento && $record->vencimento->toDateString() < ErpTimezone::today()) {
            return ['erp-pagar-row--vencida'];
        }

        return [];
    }

    protected function getTableQuery(): Builder
    {
        return $this->buildListQuery();
    }

    protected function listQueryBuilder(): ContaPagarListQueryBuilder
    {
        return new ContaPagarListQueryBuilder(
            situacaoFilter: $this->situacaoFilter,
            fornecedorFilter: $this->fornecedorFilter,
            searchFieldsActive: $this->normalizedSearchFieldsActive(),
            localSearchByField: $this->localSearchByField,
            localSearchDe: '',
            localSearchAte: $this->localSearchAte,
            skipFornecedorSearch: $this->shouldSkipFornecedorSearchWhileTyping(),
        );
    }

    protected function buildListQuery(): Builder
    {
        return $this->listQueryBuilder()->buildForList();
    }

    /**
     * @return array<int, string>
     */
    protected function localSearchColumns(): array
    {
        return [
            'numero', 'emissao', 'documento', 'fornecedor', 'vencimento',
            'valor', 'desconto', 'juros', 'valor_pago', 'pago_em', 'saldo',
        ];
    }

    #[Computed]
    public function totalAPagar(): float
    {
        return $this->listQueryBuilder()->sumSaldoFiltered();
    }

    #[Computed]
    public function totalPago(): float
    {
        return $this->listQueryBuilder()->sumValorPagoFiltered();
    }

    #[Computed]
    public function totalAtrasado(): float
    {
        return $this->listQueryBuilder()->sumSaldoAtrasado();
    }

    #[Computed]
    public function totalSelecionado(): float
    {
        $ids = collect($this->selecionadosParaBaixa)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($ids === []) {
            return 0.0;
        }

        return (float) ContaPagar::query()
            ->whereIn('id', $ids)
            ->sum('saldo');
    }

    #[Computed]
    public function quantidadeSelecionada(): int
    {
        return count($this->selecionadosParaBaixa);
    }

    /**
     * @return array{todos: int, a_pagar: int, atrasadas: int, pagas: int}
     */
    #[Computed]
    public function contagensSituacao(): array
    {
        return $this->listQueryBuilder()->contarPorSituacao();
    }

    public function content(Schema $schema): Schema
    {
        $components = [
            View::make('filament.components.erp.pagar.screen'),
        ];

        if ($this->viewTab === 'desdobramentos') {
            $components[] = View::make('filament.components.erp.pagar.desdobramentos');
        } else {
            $components[] = View::make('filament.components.erp.pagar.table-host')
                ->columnSpanFull();
            $components[] = View::make('filament.components.erp.pagar.footer-summary');
        }

        $components[] = View::make('filament.components.erp.pagar.action-bar');
        $components[] = View::make('filament.components.erp.pagar.historico-pagamentos-modal');
        $components[] = View::make('filament.components.erp.pagar.baixa-modal');
        $components[] = View::make('filament.components.erp.pagar.form-modal');
        $components[] = View::make('filament.components.erp.pagar.estorno-confirm-modal');
        $components[] = View::make('filament.components.erp.pagar.exclusao-confirm-modal');
        $components[] = View::make('filament.components.erp.pagar.view-modal');

        return $schema
            ->gap(false)
            ->components($components);
    }


    public function setSituacaoFilter(string $filter): void
    {
        $allowed = ['todos', 'a_pagar', 'atrasadas', 'pagas'];

        if (! in_array($filter, $allowed, true)) {
            return;
        }

        $this->situacaoFilter = $filter;
        $this->clearListSelection();
        $this->resetTable();
    }

    public function setViewTab(string $tab): void
    {
        if ($tab === 'desdobramentos') {
            $this->abrirDesdobramentos();

            return;
        }

        if ($this->viewTab === 'desdobramentos') {
            $this->voltarParaTitulos();
        }
    }

    public function setSearchColumn(string $column): void
    {
        $this->toggleSearchField($column);
    }

    public function updatedSearchColumn(): void
    {
        $this->toggleSearchField($this->searchColumn);
    }

    public function toggleSearchField(string $column): void
    {
        $allowed = $this->localSearchColumns();

        if (! in_array($column, $allowed, true)) {
            return;
        }

        $active = $this->ensureTwoSearchFields($this->normalizedSearchFieldsActive());

        if (in_array($column, $active, true)) {
            // Sempre mantém 2: clicar no já marcado só reordena (fica como o mais recente).
            $active = array_values(array_filter($active, fn (string $item): bool => $item !== $column));
            $active[] = $column;
            $this->searchFieldsActive = $active;
            $this->searchColumn = $column;

            return;
        }

        $active[] = $column;
        $active = array_values(array_slice($active, -2));
        $hadDate = $this->activeDateSearchColumn() !== null;

        $this->searchFieldsActive = $active;
        $this->searchColumn = $column;
        $this->pruneLocalSearchByField();

        if (! in_array('fornecedor', $active, true)) {
            $this->fornecedorFilter = 'todos';
            $this->localFornecedorConfirmedTerm = '';
            $this->closeLocalFornecedorLookup();
        }

        $hasDate = collect($active)->contains(fn (string $item): bool => $this->isDateSearchColumn($item));

        if ($hasDate) {
            $this->applyCurrentMonthDateFilter();
        }

        if (! $hasDate) {
            $this->localSearchDe = '';
            $this->localSearchAte = '';
        }

        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->resetTable();
        $this->dispatch('erp-masks-refresh');
    }

    /**
     * @param  list<string>  $active
     * @return list<string>
     */
    protected function ensureTwoSearchFields(array $active): array
    {
        $allowed = $this->localSearchColumns();
        $active = array_values(array_unique(array_filter(
            $active,
            fn (mixed $column): bool => is_string($column) && in_array($column, $allowed, true),
        )));

        $defaults = ['fornecedor', 'vencimento'];

        foreach ($defaults as $default) {
            if (count($active) >= 2) {
                break;
            }

            if (! in_array($default, $active, true)) {
                $active[] = $default;
            }
        }

        foreach ($allowed as $column) {
            if (count($active) >= 2) {
                break;
            }

            if (! in_array($column, $active, true)) {
                $active[] = $column;
            }
        }

        return array_values(array_slice($active, 0, 2));
    }

    protected function pruneLocalSearchByField(): void
    {
        $active = $this->normalizedSearchFieldsActive();

        foreach (array_keys($this->localSearchByField) as $column) {
            if (! in_array($column, $active, true) || $this->isDateSearchColumn($column)) {
                unset($this->localSearchByField[$column]);
            }
        }
    }

    protected function syncLegacyLocalSearch(): void
    {
        foreach ($this->normalizedSearchFieldsActive() as $column) {
            if ($this->isDateSearchColumn($column)) {
                continue;
            }

            $this->localSearch = (string) ($this->localSearchByField[$column] ?? '');

            return;
        }

        $this->localSearch = '';
    }

    protected function hydrateLocalSearchByFieldFromLegacy(): void
    {
        if (! filled($this->localSearch)) {
            return;
        }

        foreach ($this->searchFieldsActive as $column) {
            if ($this->isDateSearchColumn($column)) {
                continue;
            }

            if (! filled($this->localSearchByField[$column] ?? null)) {
                $this->localSearchByField[$column] = $this->localSearch;
            }

            return;
        }
    }

    /**
     * A digitação fica no navegador. Este hook não recarrega a grade.
     */
    public function updatedLocalSearchByField(mixed $value = null, ?string $key = null): void
    {
    }

    /**
     * Confirma o texto de um campo (Enter). Fornecedor com linha marcada usa confirmPagarFornecedorSearch.
     */
    public function applyPagarLocalSearch(string $field, string $term = ''): void
    {
        $field = trim($field);
        $term = trim($term);
        $active = $this->normalizedSearchFieldsActive();

        if ($field === '' || ! in_array($field, $active, true) || $this->isDateSearchColumn($field)) {
            $this->skipRender();

            return;
        }

        if ($field === 'fornecedor') {
            $term = mb_strtoupper($term, 'UTF-8');

            if ($term === '') {
                $this->localFornecedorConfirmedTerm = '';
                $this->fornecedorFilter = 'todos';
            } elseif (
                $this->localFornecedorConfirmedTerm !== ''
                && $term === $this->localFornecedorConfirmedTerm
                && is_numeric($this->fornecedorFilter)
            ) {
                $this->skipRender();

                return;
            } else {
                $this->localFornecedorConfirmedTerm = '';
                $this->fornecedorFilter = 'todos';
            }

            $this->localSearchByField['fornecedor'] = $term;
            $this->closeLocalFornecedorLookup();
            $this->syncLegacyLocalSearch();
            $this->clearListSelection();
            $this->pushContaPagarListRefresh();

            return;
        }

        $atual = trim((string) ($this->localSearchByField[$field] ?? ''));

        if ($term === $atual) {
            $this->skipRender();

            return;
        }

        $this->localSearchByField[$field] = $term;
        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->pushContaPagarListRefresh();
    }

    public function confirmPagarFornecedorSearch(int $personId): void
    {
        if (! $this->isLocalFornecedorSearchActive() || $personId <= 0) {
            $this->skipRender();

            return;
        }

        $person = Person::query()
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->find($personId);

        if (! $person) {
            $this->skipRender();

            return;
        }

        $nome = mb_strtoupper((string) $person->nome_razao, 'UTF-8');

        if (
            (string) $this->fornecedorFilter === (string) $person->id
            && (string) ($this->localSearchByField['fornecedor'] ?? '') === $nome
        ) {
            $this->localFornecedorConfirmedTerm = $nome;
            $this->closeLocalFornecedorLookup();
            $this->skipRender();

            return;
        }

        $this->localFornecedorConfirmedTerm = $nome;
        $this->closeLocalFornecedorLookup();
        $this->localSearchByField['fornecedor'] = $nome;
        $this->fornecedorFilter = (string) $person->id;
        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->pushContaPagarListRefresh();
    }

    public function applyLocalDateFilter(?string $de = null, ?string $ate = null): void
    {
        // JS chama sem argumentos após syncLivewire — não zerar até.
        $this->localSearchDe = '';

        if (func_num_args() >= 2) {
            $this->localSearchAte = trim((string) $ate);
        }

        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedLocalSearchDe(): void
    {
        $this->localSearchDe = '';
        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedLocalSearchAte(): void
    {
        $this->clearListSelection();
        $this->resetTable();
    }

    /**
     * @return list<string>
     */
    protected function normalizedSearchFieldsActive(): array
    {
        $allowed = $this->localSearchColumns();
        $active = array_values(array_filter(
            $this->searchFieldsActive,
            fn (mixed $column): bool => is_string($column) && in_array($column, $allowed, true),
        ));

        if ($active === []) {
            $fallback = in_array($this->searchColumn, $allowed, true) ? $this->searchColumn : 'vencimento';

            return [$fallback];
        }

        return array_values(array_unique($active));
    }

    protected function activeDateSearchColumn(): ?string
    {
        foreach ($this->normalizedSearchFieldsActive() as $column) {
            if ($this->isDateSearchColumn($column)) {
                return $column;
            }
        }

        return null;
    }

    protected function isDateSearchColumn(string $column): bool
    {
        return in_array($column, ['emissao', 'vencimento', 'pago_em'], true);
    }

    protected function applyCurrentMonthDateFilter(): void
    {
        $hoje = ErpTimezone::toLocal();
        $this->localSearchDe = '';

        if ($this->localSearchAte === '') {
            $this->localSearchAte = $hoje->copy()->endOfMonth()->toDateString();
        }
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->clearListSelection();
        $this->pushContaPagarListRefresh();
    }

    public bool $exclusaoConfirmOpen = false;

    public ?int $exclusaoContaId = null;

    /** @var array{numero: string, fornecedor: string, documento: string, valor: string, vencimento: string}|null */
    public ?array $exclusaoContaResumo = null;

    public function pedirExcluirConta(): void
    {
        if ($this->viewTab === 'desdobramentos') {
            return;
        }

        if ($this->contaFormModalOpen
            || $this->baixaModalOpen
            || $this->exclusaoConfirmOpen
            || $this->historicoPagamentosOpen
            || $this->estornoConfirmOpen) {
            return;
        }

        if (! $this->erpAuthorizeOrNotify('contas_pagar.update')) {
            return;
        }

        $recordId = $this->highlightedRecordIdOrNotify('delete');

        if (! $recordId) {
            return;
        }

        $conta = ContaPagar::query()
            ->with(['fornecedor:id,nome_razao', 'pagamentos:id,conta_pagar_id'])
            ->find($recordId);

        if (! $conta) {
            Notification::make()
                ->title('Conta não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $service = app(ContaPagarExclusaoService::class);

        if (! $service->podeExcluir($conta)) {
            Notification::make()
                ->title('Não é possível excluir')
                ->body($service->motivoBloqueio($conta))
                ->warning()
                ->send();

            return;
        }

        $this->exclusaoContaId = (int) $conta->getKey();
        $this->exclusaoContaResumo = [
            'numero' => (string) ($conta->numero ?? $conta->getKey()),
            'fornecedor' => mb_strtoupper(trim((string) ($conta->fornecedor?->nome_razao ?? '—')), 'UTF-8'),
            'documento' => trim((string) ($conta->documento ?? '')) !== ''
                ? (string) $conta->documento
                : '—',
            'valor' => 'R$ '.ErpMoney::formatBr((float) $conta->valor),
            'vencimento' => optional($conta->vencimento)?->format('d/m/Y') ?? '—',
        ];
        $this->exclusaoConfirmOpen = true;
    }

    /** Compatível com chamadas antigas / testes: abre a confirmação. */
    public function deleteConta(): void
    {
        $this->pedirExcluirConta();
    }

    public function cancelarExcluirConta(): void
    {
        $this->exclusaoConfirmOpen = false;
        $this->exclusaoContaId = null;
        $this->exclusaoContaResumo = null;
    }

    public function confirmarExcluirConta(): void
    {
        if (! $this->exclusaoConfirmOpen || $this->exclusaoContaId === null) {
            return;
        }

        if (! $this->erpAuthorizeOrNotify('contas_pagar.update')) {
            $this->cancelarExcluirConta();

            return;
        }

        $contaId = (int) $this->exclusaoContaId;
        $this->cancelarExcluirConta();

        $conta = ContaPagar::query()
            ->with(['pagamentos:id,conta_pagar_id'])
            ->find($contaId);

        if (! $conta) {
            Notification::make()
                ->title('Conta não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $service = app(ContaPagarExclusaoService::class);

        if (! $service->podeExcluir($conta)) {
            Notification::make()
                ->title('Não é possível excluir')
                ->body($service->motivoBloqueio($conta))
                ->warning()
                ->send();

            return;
        }

        try {
            DB::transaction(function () use ($conta): void {
                $snapshot = [
                    'id' => (int) $conta->id,
                    'numero' => $conta->numero,
                    'documento' => $conta->documento,
                    'historico' => $conta->produto,
                    'fornecedor_id' => $conta->fornecedor_id ? (int) $conta->fornecedor_id : null,
                    'compra_id' => $conta->compra_id ? (int) $conta->compra_id : null,
                    'valor' => (float) $conta->valor,
                    'saldo' => (float) $conta->saldo,
                    'vencimento' => optional($conta->vencimento)?->toDateString(),
                ];

                $conta->delete();

                app(ErpOperacaoLogService::class)->registrar(
                    operacao: 'EXCLUIR_CONTAS_PAGAR',
                    resumo: 'Excluído título a pagar #'.($snapshot['numero'] ?: $snapshot['id']).'.',
                    origem: 'contas_pagar',
                    documentoTipo: 'conta_pagar',
                    documentoId: (int) $snapshot['id'],
                    documentoNumero: (string) ($snapshot['numero'] ?: $snapshot['id']),
                    detalhes: ['antes' => $snapshot],
                    empresaId: $conta->empresa_id ? (int) $conta->empresa_id : null,
                );
            });
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Não foi possível excluir a conta.')
                ->danger()
                ->send();

            return;
        }

        $this->clearListSelection();
        $this->selecionadosParaBaixa = [];
        $this->pushContaPagarListRefresh(renderPage: true);

        Notification::make()
            ->title('Conta excluída.')
            ->success()
            ->send();
    }

    #[Computed]
    public function podeExcluirContaDestacada(): bool
    {
        if ($this->viewTab === 'desdobramentos' || ! $this->highlightedRecordId) {
            return false;
        }

        if (! $this->erpCan('contas_pagar.update')) {
            return false;
        }

        $conta = ContaPagar::query()
            ->with(['pagamentos:id,conta_pagar_id'])
            ->find((int) $this->highlightedRecordId);

        return $conta instanceof ContaPagar
            && app(ContaPagarExclusaoService::class)->podeExcluir($conta);
    }

    #[Computed]
    public function exclusaoContaTooltip(): string
    {
        if (! $this->highlightedRecordId) {
            return 'Selecione uma conta na lista';
        }

        $conta = ContaPagar::query()
            ->with(['pagamentos:id,conta_pagar_id'])
            ->find((int) $this->highlightedRecordId);

        if (! $conta) {
            return 'Selecione uma conta na lista';
        }

        $service = app(ContaPagarExclusaoService::class);

        if ($service->podeExcluir($conta)) {
            return 'Excluir conta selecionada';
        }

        return $service->motivoBloqueio($conta) ?? 'Não é possível excluir esta conta';
    }

    public bool $historicoPagamentosOpen = false;

    public string $historicoPagamentosTitulo = '';

    /** @var array<int, array<string, string>> */
    public array $historicoPagamentosRows = [];

    public function verHistoricoPagamentos(): void
    {
        $id = $this->highlightedRecordIdOrNotify('baixar');

        if (! $id) {
            return;
        }

        $conta = ContaPagar::query()->with(['pagamentos.formaPagamento', 'pagamentos.planoConta', 'pagamentos.caixaConta'])->find($id);

        if (! $conta) {
            return;
        }

        $this->historicoPagamentosTitulo = 'Baixas — título '.$conta->numero;
        $this->historicoPagamentosRows = $conta->pagamentos
            ->sortBy('data')
            ->values()
            ->map(fn ($pagamento): array => [
                'data' => optional($pagamento->data)?->format('d/m/Y') ?? '—',
                'valor_pago' => number_format((float) $pagamento->valor_pago, 2, ',', '.'),
                'juros' => number_format((float) $pagamento->juros, 2, ',', '.'),
                'multa' => number_format((float) ($pagamento->multa ?? 0), 2, ',', '.'),
                'desconto' => number_format((float) $pagamento->desconto, 2, ',', '.'),
                'forma' => mb_strtoupper((string) ($pagamento->formaPagamento?->descricao ?? '—'), 'UTF-8'),
                'plano' => mb_strtoupper((string) ($pagamento->planoConta?->descricao ?? '—'), 'UTF-8'),
                'conta' => mb_strtoupper((string) ($pagamento->caixaConta?->nome ?? '—'), 'UTF-8'),
                'cheque' => trim((string) ($pagamento->numero_cheque ?? '')) ?: '—',
            ])
            ->all();

        $this->historicoPagamentosOpen = true;
    }

    public function closeHistoricoPagamentos(): void
    {
        $this->historicoPagamentosOpen = false;
        $this->historicoPagamentosTitulo = '';
        $this->historicoPagamentosRows = [];
    }

    protected function erpListSelectPrompt(string $action): string
    {
        return match ($action) {
            'baixar' => 'uma conta para baixar',
            'desdobramentos' => 'um título pago para ver desdobramentos',
            default => $this->defaultErpListSelectPrompt($action),
        };
    }

    public function printContasPagar(): void
    {
        if (! $this->erpAuthorizeOrNotify('contas_pagar.print')) {
            return;
        }

        $dateColumn = $this->activeDateSearchColumn();
        $params = array_filter([
            'situacao' => $this->situacaoFilter !== 'todos' ? $this->situacaoFilter : null,
            'fornecedor' => ($this->fornecedorFilter !== 'todos' && is_numeric($this->fornecedorFilter))
                ? $this->fornecedorFilter
                : null,
            'gerar' => 1,
            'return' => ContaPagarResource::getUrl('index'),
        ], fn ($value): bool => filled($value));

        if ($dateColumn === 'emissao') {
            if (filled($this->localSearchDe)) {
                $params['emissao_de'] = $this->localSearchDe;
            }
            if (filled($this->localSearchAte)) {
                $params['emissao_ate'] = $this->localSearchAte;
            }
        } elseif ($dateColumn === 'pago_em') {
            if (filled($this->localSearchDe)) {
                $params['pag_de'] = $this->localSearchDe;
            }
            if (filled($this->localSearchAte)) {
                $params['pag_ate'] = $this->localSearchAte;
            }
        } elseif ($dateColumn === 'vencimento') {
            if (filled($this->localSearchDe)) {
                $params['venc_de'] = $this->localSearchDe;
            }
            if (filled($this->localSearchAte)) {
                $params['venc_ate'] = $this->localSearchAte;
            }
        }

        $this->redirect(route('erp.reports.contas-pagar', $params), navigate: false);
    }

    public function refreshTable(): void
    {
        $this->pushContaPagarListRefresh();

        Notification::make()
            ->title('Lista atualizada.')
            ->success()
            ->send();
    }

    public function resetTable(): void
    {
        if ($this->viewTab === 'titulos') {
            $this->pushContaPagarListRefresh();
        }
    }

    protected function clearListSelection(): void
    {
        $this->highlightedRecordId = null;
        $this->selecionadosParaBaixa = [];
    }

    protected function atualizarGradeAposBaixa(): void
    {
        $this->pushContaPagarListRefresh(renderPage: true);
    }

    #[On('erp-pagar-open-view')]
    public function onErpPagarOpenView(int $contaId): void
    {
        $this->openContaPagarView($contaId);
    }

    #[On('erp-pagar-toggle-baixa')]
    public function onErpPagarToggleBaixa(int $contaId, bool $selected): void
    {
        if ($this->fornecedorFilter === 'todos' || ! is_numeric($this->fornecedorFilter)) {
            Notification::make()
                ->title('Selecione um fornecedor antes de marcar contas para baixa.')
                ->warning()
                ->send();
            $this->pushContaPagarListRefresh(renderPage: true);

            return;
        }

        $conta = ContaPagar::query()
            ->whereKey($contaId)
            ->first(['id', 'fornecedor_id', 'saldo']);

        if (! $conta || (float) $conta->saldo <= 0 || (int) $conta->fornecedor_id !== (int) $this->fornecedorFilter) {
            Notification::make()
                ->title('Só é possível marcar títulos em aberto deste fornecedor.')
                ->warning()
                ->send();
            $this->pushContaPagarListRefresh(renderPage: true);

            return;
        }

        $ids = collect($this->selecionadosParaBaixa)->map(fn ($id): int => (int) $id);

        if ($selected) {
            $ids->push($contaId);
        } else {
            $ids = $ids->reject(fn (int $id): bool => $id === $contaId);
        }

        $this->selecionadosParaBaixa = $ids->unique()->values()->all();

        $this->dispatch(
            'erp-pagar-selection-sync',
            selecionadosParaBaixa: $this->selecionadosParaBaixa,
        )->to(ContaPagarListTable::class);

        $this->skipRender();
        $this->patchPagarFooterSelecionado();
    }

    protected function pushContaPagarListRefresh(bool $resetSort = false, bool $renderPage = false): void
    {
        if ($this->viewTab !== 'titulos') {
            return;
        }

        unset(
            $this->contagensSituacao,
            $this->totalAPagar,
            $this->totalPago,
            $this->totalAtrasado,
            $this->totalSelecionado,
            $this->quantidadeSelecionada,
        );

        $builder = $this->listQueryBuilder();
        $totalAPagar = $builder->sumSaldoFiltered();
        $totalPago = $builder->sumValorPagoFiltered();
        $totalAtrasado = $builder->sumSaldoAtrasado();

        $this->dispatch(
            'erp-pagar-list-refresh',
            situacaoFilter: $this->situacaoFilter,
            fornecedorFilter: $this->fornecedorFilter,
            searchFieldsActive: $this->normalizedSearchFieldsActive(),
            localSearchByField: $this->localSearchByField,
            localSearchDe: '',
            localSearchAte: $this->localSearchAte,
            skipFornecedorSearch: $this->shouldSkipFornecedorSearchWhileTyping(),
            perPage: (int) ($this->tableRecordsPerPage ?? 50),
            resetSort: $resetSort,
            selecionadosParaBaixa: $this->selecionadosParaBaixa,
            highlightedRecordId: $this->highlightedRecordId !== null ? (int) $this->highlightedRecordId : null,
        )->to(ContaPagarListTable::class);

        if (! $renderPage) {
            $this->skipRender();
        }

        $this->patchPagarFooterTotals($totalAPagar, $totalPago, $totalAtrasado);
        $this->patchPagarFooterSelecionado();
        $this->patchPagarSituacaoContagens();
    }

    protected function patchPagarFooterTotals(float $totalAPagar, float $totalPago, float $totalAtrasado): void
    {
        $this->js(sprintf(
            '(() => {
                const open = document.querySelector(".erp-pagar__total-value--open");
                const paid = document.querySelector(".erp-pagar__total-value--paid");
                const late = document.querySelector(".erp-pagar__total-value--late");
                if (open) open.textContent = %s;
                if (paid) paid.textContent = %s;
                if (late) late.textContent = %s;
            })()',
            json_encode('R$ '.number_format($totalAPagar, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
            json_encode('R$ '.number_format($totalPago, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
            json_encode('R$ '.number_format($totalAtrasado, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
        ));
    }

    protected function patchPagarSituacaoContagens(): void
    {
        $contagens = $this->contagensSituacao;

        $this->js(sprintf(
            '(() => {
                const counts = %s;
                document.querySelectorAll(".erp-pagar__filter-chip-count").forEach((el) => {
                    const key = el.getAttribute("data-situacao");
                    if (!key || counts[key] === undefined) return;
                    el.textContent = "(" + counts[key] + ")";
                });
            })()',
            json_encode($contagens, JSON_UNESCAPED_UNICODE),
        ));
    }

    protected function patchPagarFooterSelecionado(): void
    {
        $qtd = $this->quantidadeSelecionada;
        $total = $this->totalSelecionado;
        $label = $qtd === 1 ? 'conta' : 'contas';

        $this->js(sprintf(
            '(() => {
                const totals = document.querySelector(".erp-pagar__totals");
                if (!totals) return;
                let block = totals.querySelector(".erp-pagar__total-item--selected");
                if (%d < 1) {
                    if (block) block.remove();
                    return;
                }
                const formatted = %s;
                const meta = "(%d " + %s + ")";
                if (!block) {
                    block = document.createElement("div");
                    block.className = "erp-pagar__total-item erp-pagar__total-item--selected";
                    block.innerHTML = "<span class=\\"erp-pagar__total-label\\">TOTAL SELECIONADO |</span>"
                        + "<span class=\\"erp-pagar__total-value erp-pagar__total-value--selected\\"></span>"
                        + "<span class=\\"erp-pagar__total-meta\\"></span>";
                    totals.appendChild(block);
                }
                const valueEl = block.querySelector(".erp-pagar__total-value--selected");
                const metaEl = block.querySelector(".erp-pagar__total-meta");
                if (valueEl) valueEl.textContent = formatted;
                if (metaEl) metaEl.textContent = meta;
            })()',
            $qtd,
            json_encode('R$ '.number_format($total, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
            $qtd,
            json_encode($label, JSON_UNESCAPED_UNICODE),
        ));
    }
}
