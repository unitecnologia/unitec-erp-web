<?php

namespace App\Filament\Resources\NfceResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpPermissions;
use App\Filament\Resources\NfceResource;
use App\Filament\Resources\NfceResource\Pages\Concerns\ManagesNfceClienteEmail;
use App\Filament\Resources\NfceResource\Pages\Concerns\ManagesNfceContadorEmail;
use App\Filament\Resources\NfceResource\Pages\Concerns\ManagesNfceFiscalActions;
use App\Filament\Resources\NfceResource\Pages\Concerns\ManagesNfceHistoricoModal;
use App\Filament\Resources\NfceResource\Pages\Concerns\ManagesNfceRelatorio;
use App\Livewire\Erp\NfceListTable;
use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Nfce\NfceEmpresaEscopo;
use App\Support\Erp\Nfce\NfceImpressaoFiscal;
use App\Support\Erp\Nfce\NfceListAvisoRodape;
use App\Support\Erp\Nfce\NfceListCaixaLabel;
use App\Support\Erp\Nfce\NfceListPeriodo;
use App\Support\Erp\Nfce\NfceListStatusCounts;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use App\Support\Erp\Nfce\NfceSubstituidasCanceladas;
use App\Support\Erp\Pdv\PdvNfceCupomPrinter;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DbSchema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListNfces extends ListRecords
{
    use InteractsWithErpListPage;
    use InteractsWithErpPermissions;
    use ManagesNfceFiscalActions;
    use ManagesNfceHistoricoModal;
    use ManagesNfceRelatorio;
    use ManagesNfceContadorEmail;
    use ManagesNfceClienteEmail;

    protected static string $resource = NfceResource::class;

    protected static ?string $title = '';

    /**
     * Abas e totalizadores calculados uma vez nesta requisição.
     * Propriedade protegida: não entra no snapshot e recomeça vazia no próximo request.
     *
     * @var array{abas: array<string, string>, bruto: float, canceladas: float}|null
     */
    protected ?array $resumoFiltrosNfceCache = null;

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'serie';

    #[Url(as: 'status')]
    public string $statusFilter = PdvVendaNfce::TAB_TRANSMITIDOS;

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    public string $chaveFilter = '';

    public string $chaveFilterApplied = '';

    public bool $nfceRegularizacaoOpen = false;

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('NFC-e');

        if (! in_array((int) $this->tableRecordsPerPage, [25, 50, 100], true)) {
            $this->tableRecordsPerPage = 50;
        }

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

        $this->statusFilter = PdvVendaNfce::normalizeTabFilter($this->statusFilter);
        $this->garantirDestaqueAvisoRodapeDenegado();
        $this->garantirDestaqueAvisoRodapeGravados();
    }

    /**
     * A grade é renderizada pelo Livewire filho {@see NfceListTable}.
     * Evita o EmbeddedTable Filament (HTML ~28 KB/linha).
     */
    public function mountInteractsWithTable(): void
    {
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-nfe-page';
    }

    protected function erpListExtraPageClasses(): array
    {
        return ['erp-nfce-page'];
    }

    protected function erpListEntityName(): string
    {
        return 'uma NFC-e';
    }

    protected function defaultErpListSelectPrompt(string $action): string
    {
        $entity = $this->erpListEntityName();

        return match ($action) {
            'imprimir' => 'uma NFC-e na lista para imprimir',
            'cancelar' => 'uma NFC-e autorizada para cancelar',
            'recuperar' => 'uma NFC-e para consultar na SEFAZ',
            'transmitir' => 'uma NFC-e em contingência, gravada, rejeitada ou duplicidade para transmitir',
            'enviar' => 'uma NFC-e autorizada para enviar',
            'edit' => "{$entity} na lista",
            'delete' => "{$entity} para excluir",
            default => $entity,
        };
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            // Pesquisa só pelo campo: sem tecla de foco (o padrão F6 conflitava com Imprimir).
            'searchInput' => null,
            'searchFocusKey' => false,
            'doubleClickEdit' => false,
            'create' => 'modulePending',
            'edit' => 'imprimirNfce',
            'delete' => null,
            'singleFlight' => true,
            'blockingSelector' => '.erp-nfce-fiscal-modal, .erp-nfe-historico-modal, .erp-nfe-danfe-email-modal, .erp-orc-email-modal, [data-erp-sefaz-progress].is-visible',
            'extraKeys' => [
                'F2' => ['method' => 'cancelarNfce'],
                'F3' => ['method' => 'inutilizarNfce'],
                'F4' => ['method' => 'recuperarNfce'],
                'F5' => ['method' => 'transmitirNfce'],
                'F6' => ['method' => 'imprimirNfce'],
                'F7' => ['method' => 'printNfceRelatorio'],
                'F8' => ['method' => 'openNfceEnviarModal'],
                'F9' => ['method' => 'openNfceRegularizacao'],
                'F11' => ['method' => 'openNfceContadorEmailModal'],
            ],
        ];
    }

    public function table(Table $table): Table
    {
        // Mantido por compatibilidade Filament; a UI usa {@see NfceListTable}.
        return $this->applyErpListSelection(NfceResource::table($table));
    }

    protected function clearListSelection(): void
    {
        $this->highlightedRecordId = null;
        $this->clearNfceTransmitirSelecao();
    }

    protected function getTableQuery(): Builder
    {
        return $this->buildListQuery();
    }

    /**
     * Filtros da listagem / totais / bulk.
     * A grade leve aplica o mesmo filtro em {@see NfceListTable} com SELECT enxuto (sem XML).
     *
     * @param  bool  $withListRelations  eager load só quando for materializar linhas (não para SUM/pluck).
     */
    protected function buildListQuery(bool $withListRelations = false): Builder
    {
        $table = (new PdvVendaNfce)->getTable();
        $query = $this->buildCountsBaseQuery();

        if ($withListRelations) {
            $query
                ->select([
                    "{$table}.id",
                    "{$table}.pdv_venda_id",
                    "{$table}.empresa_id",
                    "{$table}.serie",
                    "{$table}.numero",
                    "{$table}.chave",
                    "{$table}.protocolo",
                    "{$table}.status",
                    "{$table}.simulada",
                    "{$table}.operacao",
                    "{$table}.motivo_rejeicao",
                    "{$table}.motivo_contingencia",
                ])
                ->with([
                    'pdvVenda' => static function ($q): void {
                        $q->select([
                            'id',
                            'pdv_caixa_sessao_id',
                            'user_id',
                            'vendedor_id',
                            'venda_id',
                            'person_id',
                            'fechado_em',
                            'cpf_nota',
                            'nome_nota',
                            'subtotal',
                            'acrescimo',
                            'desconto',
                            'numero',
                            'vendedor_nome',
                            'total',
                            'origem',
                        ]);
                    },
                    'pdvVenda.sessao' => static fn ($q) => $q->select(['id', 'terminal_id', 'empresa_id']),
                    'pdvVenda.sessao.terminal' => static fn ($q) => $q->select(['id', 'nome']),
                    'pdvVenda.user' => static fn ($q) => $q->select(['id', 'name']),
                    'pdvVenda.vendedor' => static fn ($q) => $q->select(['id', 'nome']),
                    'pdvVenda.venda' => static fn ($q) => $q->select(['id', 'numero']),
                    'pdvVenda.person' => static fn ($q) => $q->select(['id', 'nome_razao', 'cpf_cnpj']),
                ]);
        }

        NfceSubstituicaoPendente::filtrarAba($query, $table, $this->statusFilter);
        PdvVendaNfce::excluirSimuladasForaTransmitidos($query, $this->statusFilter);

        return $query;
    }

    /**
     * Período/empresa/chave/busca (sem aba) — base do GROUP BY de contadores.
     * Mantém STRAIGHT_JOIN via {@see NfceListPeriodo}; inclui simuladas (aba Transmitidos).
     *
     * @return Builder<PdvVendaNfce>
     */
    protected function buildCountsBaseQuery(): Builder
    {
        $table = (new PdvVendaNfce)->getTable();
        $query = PdvVendaNfce::query();

        // Período primeiro: FROM parte de pdv_vendas (STRAIGHT_JOIN) + fechado_em sargável.
        NfceListPeriodo::aplicar(
            $query,
            $table,
            $this->periodoDeApplied,
            $this->periodoAteApplied,
        );
        NfceEmpresaEscopo::aplicarNaListagem($query, $this->empresaIdAtiva());

        if (filled($this->chaveFilterApplied)) {
            $digits = preg_replace('/\D/', '', $this->chaveFilterApplied) ?? '';
            $query->where("{$table}.chave", 'like', '%'.$digits.'%');
        }

        if (filled($this->localSearch)) {
            $this->applyLocalSearch($query, $this->localSearch);
        }

        return $query;
    }

    /**
     * Contadores das abas e totalizadores do rodapé, numa consulta, nesta requisição.
     *
     * @return array{abas: array<string, string>, bruto: float, canceladas: float}
     */
    protected function resumoFiltrosNfce(): array
    {
        if ($this->resumoFiltrosNfceCache === null) {
            $this->resumoFiltrosNfceCache = NfceListStatusCounts::resumo(
                $this->buildCountsBaseQuery(),
                NfceSubstituidasCanceladas::resumo($this->substituidasCanceladasQuery()),
            );
        }

        return $this->resumoFiltrosNfceCache;
    }

    protected function substituidasCanceladasQuery(): ?\Illuminate\Database\Query\Builder
    {
        return NfceSubstituidasCanceladas::query(
            $this->empresaIdAtiva(),
            $this->periodoDeApplied,
            $this->periodoAteApplied,
            $this->chaveFilterApplied,
            $this->searchColumn,
            $this->localSearch,
            fn (Builder $query) => $this->applyLocalSearch($query, $this->localSearch),
        );
    }

    /**
     * Contadores das abas (agrega multi-status como Denegado).
     *
     * @return array<string, string>
     */
    #[Computed]
    public function statusTabCounts(): array
    {
        return $this->resumoFiltrosNfce()['abas'];
    }

    /**
     * Payload dos 3 totalizadores do rodapé (período aplicado no pai).
     *
     * @return array{bruto: string, canceladas: string, liquido: string}
     */
    protected function footerTotaisUi(): array
    {
        $bruto = (float) $this->filteredTotal;
        $canceladas = (float) $this->filteredTotalCanceladas;
        $liquido = round($bruto - $canceladas, 2);

        return [
            'bruto' => 'R$ '.number_format($bruto, 2, ',', '.'),
            'canceladas' => 'R$ '.number_format($canceladas, 2, ',', '.'),
            'liquido' => 'R$ '.number_format($liquido, 2, ',', '.'),
        ];
    }

    /** Sync DOM: contadores das abas + rodapé (fonte única = ListNfces). */
    protected function syncStatusTabCountsDom(): void
    {
        $this->invalidateNfceListFilters();

        $this->js(sprintf(
            'window.ErpNfeTabCounts && window.ErpNfeTabCounts.applyNfce(%s); window.ErpNfceFooterTotals && window.ErpNfceFooterTotals.apply(%s);',
            json_encode($this->statusTabCounts, JSON_UNESCAPED_UNICODE),
            json_encode($this->footerTotaisUi(), JSON_UNESCAPED_UNICODE),
        ));
    }

    protected function pushNfceListRefresh(bool $resetSort = false, bool $skipParentRender = true): void
    {
        $this->dispatch(
            'erp-nfce-list-refresh',
            statusFilter: $this->statusFilter,
            searchColumn: $this->searchColumn,
            localSearch: $this->localSearch,
            periodoDeApplied: $this->periodoDeApplied,
            periodoAteApplied: $this->periodoAteApplied,
            chaveFilterApplied: $this->chaveFilterApplied,
            perPage: (int) ($this->tableRecordsPerPage ?: 50),
            resetSort: $resetSort,
            selectedTransmitIds: $this->nfceSelecionadosTransmitir,
            highlightedRecordId: $this->highlightedRecordId,
        )->to(NfceListTable::class);

        if ($skipParentRender) {
            $this->skipRender();
        }
    }

    protected function nfceTransmitSelecaoChanged(): void
    {
        $this->pushNfceListRefresh(skipParentRender: false);
    }

    #[On('erp-nfce-toggle-transmit')]
    public function onErpNfceToggleTransmit(int $id): void
    {
        $this->toggleNfceTransmitirSelecionado($id);
    }

    public function resetTable(): void
    {
        $this->refreshNfceListAfterFilter();
    }

    public function refreshTable(): void
    {
        $this->refreshNfceListAfterFilter();

        Notification::make()
            ->title('Lista atualizada.')
            ->success()
            ->send();
    }

    protected function applyLocalSearch(Builder $query, string $term): void
    {
        $term = mb_strtoupper(trim($term), 'UTF-8');

        if ($term === '') {
            return;
        }

        $column = in_array($this->searchColumn, [
            'serie', 'numero', 'chave', 'protocolo', 'cpf', 'caixa', 'usuario', 'vendedor', 'pedido',
        ], true) ? $this->searchColumn : 'serie';

        $like = '%'.$term.'%';
        $table = $query->getModel()->getTable();

        match ($column) {
            'serie' => $query->where("{$table}.serie", 'like', $like),
            'numero' => $query->where("{$table}.numero", 'like', $like),
            'chave' => $query->where("{$table}.chave", 'like', $like),
            'protocolo' => $query->where("{$table}.protocolo", 'like', $like),
            'cpf' => $query->where(function (Builder $outer) use ($like): void {
                $outer->whereHas('pdvVenda', fn (Builder $venda): Builder => $venda->where('cpf_nota', 'like', $like))
                    ->orWhereHas('pdvVenda.person', fn (Builder $person): Builder => $person->where('cpf_cnpj', 'like', $like));
            }),
            'caixa' => NfceListCaixaLabel::aplicarBusca($query, $like),
            'usuario' => $query->whereHas('pdvVenda.user', fn (Builder $user): Builder => $user->where('name', 'like', $like)),
            'vendedor' => $query->where(function (Builder $outer) use ($like): void {
                $outer->whereHas('pdvVenda.vendedor', fn (Builder $vendedor): Builder => $vendedor->where('nome', 'like', $like))
                    ->orWhereHas('pdvVenda', fn (Builder $venda): Builder => $venda->where('vendedor_nome', 'like', $like));
            }),
            'pedido' => $query->whereHas('pdvVenda.venda', fn (Builder $venda): Builder => $venda->where('numero', 'like', $like)),
        };
    }

    protected function empresaIdAtiva(): ?int
    {
        return NfceEmpresaEscopo::empresaIdAtiva();
    }

    /**
     * Permissão no backend para comandos da tela (Livewire aceita chamada direta de métodos públicos).
     */
    protected function nfcePodeExecutar(?string $permissao = null): bool
    {
        if (! $this->erpAuthorizeOrNotify('nfce.access')) {
            return false;
        }

        return $permissao === null || $this->erpAuthorizeOrNotify($permissao);
    }

    /**
     * @param  list<string>  $with
     */
    protected function findNfceNoEscopo(?int $id, array $with = []): ?PdvVendaNfce
    {
        return NfceEmpresaEscopo::find($id, $this->empresaIdAtiva(), $with);
    }

    public function highlightRecord(int | string $recordId): void
    {
        $id = (int) $recordId;
        $this->highlightedRecordId = NfceEmpresaEscopo::filtrarIds([$id], $this->empresaIdAtiva()) !== [] ? $id : null;

        // Contingência / Duplicidade / Denegado: aviso amarelo via JS (sem remount — evita orphanar a grade).
        if (in_array($this->statusFilter, [
            PdvVendaNfce::TAB_CONTINGENCIA,
            PdvVendaNfce::TAB_DUPLICIDADE,
            PdvVendaNfce::TAB_DENEGADO,
            PdvVendaNfce::TAB_GRAVADOS,
        ], true)) {
            unset($this->highlightedNfceAvisoRodape);
            $this->js(sprintf(
                'window.ErpNfceAvisoRodape && window.ErpNfceAvisoRodape.apply(%s);',
                json_encode($this->highlightedNfceAvisoRodape, JSON_UNESCAPED_UNICODE),
            ));
        }

        $this->skipRender();
    }

    /**
     * Compat / atalho: troca de aba pelo pai.
     * A UI das abas usa só {@see NfceListTable::setStatusFilter} (1 request, sem remount).
     * Aqui também evita remount do Filament — o aviso amarelo vai via JS no filho.
     */
    public function onNfceListStatusChanged(string $status): void
    {
        $normalized = PdvVendaNfce::normalizeTabFilter($status);
        $this->statusFilter = $normalized;
        $this->clearListSelection();
        $this->garantirDestaqueAvisoRodapeDenegado();
        $this->garantirDestaqueAvisoRodapeGravados();
        unset($this->highlightedNfceAvisoRodape, $this->nfceInutilizacoesFaixas);

        $this->pushNfceListRefresh(skipParentRender: true);

        $aviso = $this->highlightedNfceAvisoRodape;
        $this->js(sprintf(
            'window.ErpNfceAvisoRodape && window.ErpNfceAvisoRodape.apply(%s); window.dispatchEvent(new CustomEvent("erp-nfce-status", { detail: %s }));',
            json_encode($aviso, JSON_UNESCAPED_UNICODE),
            json_encode($normalized, JSON_UNESCAPED_UNICODE),
        ));
    }

    /**
     * Motivo e orientação da NFC-e selecionada (rodapé amarelo) — Contingência, Duplicidade, Denegado ou Gravados.
     *
     * @return array{titulo: string, motivo: string, ajuda: string}|null
     */
    #[Computed]
    public function highlightedNfceAvisoRodape(): ?array
    {
        $id = $this->highlightedRecordId;

        if (! $id && $this->statusFilter === PdvVendaNfce::TAB_CONTINGENCIA && $this->nfceSelecionadosTransmitir !== []) {
            $id = (int) $this->nfceSelecionadosTransmitir[array_key_last($this->nfceSelecionadosTransmitir)];
        }

        // Denegado / Gravados: sem seleção manual, usa a primeira NFC-e da listagem filtrada.
        if (! $id && in_array($this->statusFilter, [PdvVendaNfce::TAB_DENEGADO, PdvVendaNfce::TAB_GRAVADOS], true)) {
            $id = $this->primeiroIdListaAtual();
        }

        if (! $id) {
            return null;
        }

        $record = $this->findNfceNoEscopo((int) $id);

        if (! $record) {
            return null;
        }

        return NfceListAvisoRodape::fromRecord($record, $this->statusFilter);
    }

    /** Destaca a primeira NFC-e da aba Denegado para o rodapé amarelo abrir sem clique. */
    protected function garantirDestaqueAvisoRodapeDenegado(): void
    {
        if ($this->statusFilter !== PdvVendaNfce::TAB_DENEGADO) {
            return;
        }

        $this->destacarPrimeiraNfceSeSemSelecao();
    }

    /** Destaca a primeira NFC-e da aba Gravados para o motivo da falha aparecer no rodapé. */
    protected function garantirDestaqueAvisoRodapeGravados(): void
    {
        if ($this->statusFilter !== PdvVendaNfce::TAB_GRAVADOS) {
            return;
        }

        $this->destacarPrimeiraNfceSeSemSelecao();
    }

    protected function destacarPrimeiraNfceSeSemSelecao(): void
    {
        if ($this->highlightedRecordId) {
            return;
        }

        $id = $this->primeiroIdListaAtual();
        if ($id !== null) {
            $this->highlightedRecordId = $id;
        }
    }

    protected function primeiroIdListaAtual(): ?int
    {
        $table = (new PdvVendaNfce)->getTable();
        $query = $this->buildListQuery(false)->reorder();
        NfceListPeriodo::ordenarPorEmissao($query, $table, 'desc');
        $id = $query->value("{$table}.id");

        return $id ? (int) $id : null;
    }

    #[Computed]
    public function empresaNome(): string
    {
        $empresaId = $this->empresaIdAtiva();

        $empresa = $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;

        if (! $empresa) {
            return '—';
        }

        return $empresa->fantasia ?: ($empresa->nome ?: $empresa->razao_social);
    }

    #[Computed]
    public function searchColumnLabels(): array
    {
        return [
            'serie' => 'Série',
            'numero' => 'Número',
            'chave' => 'Chave',
            'protocolo' => 'Protocolo',
            'cpf' => 'CPF',
            'caixa' => 'Caixa',
            'usuario' => 'Usuário',
            'vendedor' => 'Vendedor',
            'pedido' => 'Nº Pedido',
        ];
    }

    #[Computed]
    public function filteredTotal(): float
    {
        // Bruto do período (empresa + busca + chave): autorizada + cancelada + contingência.
        // Independente da aba — a NFC-e não tem “todas”; o rodapé espelha o resumo fiscal do período.
        // Simuladas ficam de fora do valor; o líquido é round(bruto - canceladas, 2) no rodapé.
        return (float) $this->resumoFiltrosNfce()['bruto'];
    }

    #[Computed]
    public function filteredTotalCanceladas(): float
    {
        return (float) $this->resumoFiltrosNfce()['canceladas'];
    }

    protected function invalidateNfceTotais(): void
    {
        $this->resumoFiltrosNfceCache = null;
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
    }

    /** Totais + contadores das abas (filtros de período/busca/chave). */
    protected function invalidateNfceListFilters(): void
    {
        $this->invalidateNfceTotais();
        unset($this->statusTabCounts);
    }

    protected function refreshNfceListAfterFilter(bool $resetSort = false): void
    {
        $this->garantirDestaqueAvisoRodapeDenegado();
        $this->garantirDestaqueAvisoRodapeGravados();
        unset($this->highlightedNfceAvisoRodape);
        $this->invalidateNfceListFilters();
        $this->pushNfceListRefresh(resetSort: $resetSort, skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    /**
     * Faixas inutilizadas na SEFAZ (inclusive números que nunca viraram documento).
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function nfceInutilizacoesFaixas(): array
    {
        if ($this->statusFilter !== PdvVendaNfce::TAB_INUTILIZADOS) {
            return [];
        }

        $empresaId = $this->empresaIdAtiva();

        if (! $empresaId || ! DbSchema::hasTable('nfce_inutilizacoes')) {
            return [];
        }

        $query = DB::table('nfce_inutilizacoes as i')
            ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.empresa_id', $empresaId)
            ->where('i.modelo', \App\Support\Fiscal\NfceNumeracao::MODELO)
            ->select([
                'i.id', 'i.serie', 'i.ambiente', 'i.numero_inicial', 'i.numero_final', 'i.protocolo',
                'i.status_codigo', 'i.justificativa', 'i.created_at', 'u.name as usuario',
            ])
            ->selectRaw(sprintf(
                "CASE WHEN %1\$s IS NULL OR %1\$s = '' THEN 0 ELSE 1 END as tem_xml",
                DB::getQueryGrammar()->wrap('i.xml'),
            ))
            ->orderByDesc('i.created_at')
            ->orderByDesc('i.id');

        if (filled($this->periodoDeApplied)) {
            $query->whereDate('i.created_at', '>=', $this->periodoDeApplied);
        }

        if (filled($this->periodoAteApplied)) {
            $query->whereDate('i.created_at', '<=', $this->periodoAteApplied);
        }

        return $query->limit(200)->get()->map(fn ($row): array => (array) $row)->all();
    }

    public function baixarXmlInutilizacao(int $id): ?StreamedResponse
    {
        if (! $this->nfcePodeExecutar()) {
            return null;
        }

        $empresaId = $this->empresaIdAtiva();

        $row = $empresaId && DbSchema::hasTable('nfce_inutilizacoes')
            ? DB::table('nfce_inutilizacoes')->where('id', $id)->where('empresa_id', $empresaId)->first()
            : null;

        if (! $row || blank($row->xml)) {
            Notification::make()->title('XML da inutilização não disponível.')->warning()->send();

            return null;
        }

        $nome = sprintf('inut-nfce-s%d-%d-%d.xml', (int) $row->serie, (int) $row->numero_inicial, (int) $row->numero_final);
        $xml = (string) $row->xml;

        return response()->streamDownload(function () use ($xml): void {
            echo $xml;
        }, $nome, ['Content-Type' => 'application/xml']);
    }

    /** Chave da NFC-e selecionada (modais fiscais). */
    #[Computed]
    public function highlightedChave(): string
    {
        if (! $this->highlightedRecordId) {
            return '';
        }

        $record = $this->findNfceNoEscopo((int) $this->highlightedRecordId);

        return (string) ($record?->chave ?? '');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.nfce.screen'),
                View::make('filament.components.erp.nfce.table-host')
                    ->columnSpanFull(),
                View::make('filament.components.erp.nfce.footer-total'),
                View::make('filament.components.erp.nfce.action-bar'),
                View::make('filament.components.erp.nfce.fiscal-modals'),
                View::make('filament.components.erp.nfce.historico-modal'),
                View::make('filament.components.erp.nfce.fiscal-progress'),
                View::make('filament.components.erp.nfce.email-contador-modal'),
                View::make('filament.components.erp.nfce.enviar-modal'),
                View::make('filament.components.erp.nfce.regularizacao-host'),
            ]);
    }

    public function openNfceRegularizacao(): void
    {
        if (! $this->nfcePodeExecutar()) {
            return;
        }

        $this->nfceRegularizacaoOpen = true;
    }

    #[On('erp-nfce-regularizacao-fechar')]
    public function closeNfceRegularizacao(bool $houveEmissao = false): void
    {
        $this->nfceRegularizacaoOpen = false;

        if ($houveEmissao) {
            $this->refreshNfceListAfterFilter();
        }
    }

    public function setStatusFilter(string $filter): void
    {
        // Atalho/compatibilidade: a UI das abas chama NfceListTable::setStatusFilter → onNfceListStatusChanged.
        // Totais do rodapé são do período — não invalidar/recalcular na troca de aba.
        $normalized = PdvVendaNfce::normalizeTabFilter($filter);

        if ($normalized === $this->statusFilter) {
            $this->skipRender();

            return;
        }

        $this->onNfceListStatusChanged($normalized);
    }

    public function applyPeriodFilter(): void
    {
        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter();

        Notification::make()
            ->title('Período filtrado.')
            ->success()
            ->send();
    }

    public function applyPeriodFilterAuto(?string $de = null, ?string $ate = null, ?int $seq = null): void
    {
        if ($de !== null) {
            $this->periodoDe = trim($de);
        }
        if ($ate !== null) {
            $this->periodoAte = trim($ate);
        }

        if ($this->periodoDe === $this->periodoDeApplied && $this->periodoAte === $this->periodoAteApplied) {
            $this->skipRender();

            return;
        }

        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter();
    }

    public function applyChaveFilter(): void
    {
        $this->chaveFilterApplied = trim($this->chaveFilter);
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter();
    }

    public function applyChaveFilterValue(string $chave = ''): void
    {
        $digits = substr(preg_replace('/\D/', '', $chave) ?? '', 0, 44);
        $this->chaveFilter = $digits;

        if ($digits === $this->chaveFilterApplied) {
            $this->skipRender();

            return;
        }

        $this->applyChaveFilter();
    }

    public function updatedSearchColumn(): void
    {
        $this->localSearch = '';
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter(resetSort: true);
    }

    public function updatedLocalSearch(): void
    {
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter();
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->clearListSelection();
        $this->pushNfceListRefresh(skipParentRender: false);
    }

    public function applyFooterSearch(): void
    {
        $this->clearListSelection();
        $this->refreshNfceListAfterFilter();
    }

    public function imprimirNfce(): void
    {
        if (! $this->nfcePodeExecutar()) {
            return;
        }

        $id = $this->highlightedRecordIdOrNotify('imprimir');
        if (! $id) {
            return;
        }

        $nfce = $this->findNfceNoEscopo($id, ['pdvVenda']);
        $vendaId = $nfce?->pdv_venda_id;

        if (! $vendaId) {
            Notification::make()
                ->title('NFC-e sem venda vinculada.')
                ->warning()
                ->send();

            return;
        }

        if (($bloqueio = NfceImpressaoFiscal::motivoBloqueio($nfce)) !== null) {
            Notification::make()
                ->title('Impressão fiscal bloqueada.')
                ->body($bloqueio)
                ->warning()
                ->send();

            return;
        }

        $this->js(PdvNfceCupomPrinter::livewireOpenJs((int) $vendaId, 1));
    }
}
