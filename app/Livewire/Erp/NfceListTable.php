<?php

namespace App\Livewire\Erp;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceEmpresaEscopo;
use App\Support\Erp\Nfce\NfceListAvisoRodape;
use App\Support\Erp\Nfce\NfceListCaixaLabel;
use App\Support\Erp\Nfce\NfceListDavNumero;
use App\Support\Erp\Nfce\NfceListPeriodo;
use App\Support\Erp\Nfce\NfceListRowFormatter;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use App\Support\Erp\Nfce\NfceSubstituidasCanceladas;
use App\Support\Fiscal\NfceNumeracao;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DbSchema;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class NfceListTable extends Component
{
    use WithPagination;

    private const PARENT_NAME = 'app.filament.resources.nfce-resource.pages.list-nfces';

    public string $statusFilter = PdvVendaNfce::TAB_TRANSMITIDOS;

    public string $searchColumn = 'serie';

    public string $localSearch = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    public string $chaveFilterApplied = '';

    public int $perPage = 50;

    /** Padrão: últimas NFC-e emitidas primeiro (Dt.Emissão DESC, desempate por ID DESC). */
    public ?string $sortColumn = 'fechado_em';

    public string $sortDirection = 'desc';

    /** @var list<string> */
    public array $selectedTransmitIds = [];

    public ?int $highlightedRecordId = null;

    /**
     * Epoch da grade: sobe a cada troca de aba para forçar remount do tbody
     * (Contingência tem coluna checkbox; sem wire:key o morph deixava linhas da aba anterior).
     */
    public int $listEpoch = 0;

    /**
     * Troca de aba: 1 request só na grade. Sem re-render do Filament pai.
     * Rodapé (totais do período) é responsabilidade exclusiva do ListNfces — não sobrescrever via JS.
     *
     * Importante: nunca chamar o pai com remount (onNfceListStatusChanged) aqui.
     * Esse 2º request remorphava a página e podia orphanar este componente — abas
     * “travavam” até F5 porque Livewire.getByName('erp.nfce-list-table') ficava vazio.
     */
    public function setStatusFilter(string $filter): void
    {
        $normalized = PdvVendaNfce::normalizeTabFilter($filter);

        if ($normalized === $this->statusFilter) {
            $this->skipRender();

            return;
        }

        $this->statusFilter = $normalized;
        $this->selectedTransmitIds = [];
        $this->highlightedRecordId = null;
        $this->listEpoch++;
        $this->resetPage();

        // Denegado / Gravados: destaca a 1ª nota na própria grade (aviso amarelo via JS, sem remount do pai).
        if (in_array($normalized, [PdvVendaNfce::TAB_DENEGADO, PdvVendaNfce::TAB_GRAVADOS], true)) {
            $this->highlightedRecordId = $this->primeiroIdListaAtual();
        }

        $aviso = $this->avisoRodapeParaDestaque($normalized, $this->highlightedRecordId);

        $this->js(sprintf(
            '(() => {
                const status = %s;
                const highlightedId = %s;
                const aviso = %s;
                const parents = window.Livewire?.getByName?.(%s) || [];
                const parent = parents[0] || null;
                if (parent) {
                    parent.set("statusFilter", status, false);
                    parent.set("nfceSelecionadosTransmitir", [], false);
                    try { parent.set("highlightedRecordId", highlightedId, false); } catch (e) {}
                }
                try {
                    const url = new URL(window.location.href);
                    if (status === "transmitidos") {
                        url.searchParams.delete("status");
                    } else {
                        url.searchParams.set("status", status);
                    }
                    window.history.replaceState({}, "", url);
                } catch (e) {}
                window.dispatchEvent(new CustomEvent("erp-nfce-status", { detail: status }));
                if (window.ErpNfceAvisoRodape && typeof window.ErpNfceAvisoRodape.apply === "function") {
                    window.ErpNfceAvisoRodape.apply(aviso);
                } else {
                    const el = document.querySelector(".erp-nfce-page .erp-nfce__contingencia-aviso");
                    if (el) el.remove();
                }
                if (!highlightedId) {
                    document.querySelectorAll(".erp-nfce-page .fi-ta-row.erp-row-selected").forEach((row) => {
                        row.classList.remove("erp-row-selected");
                    });
                }
            })()',
            json_encode($normalized, JSON_UNESCAPED_UNICODE),
            json_encode($this->highlightedRecordId, JSON_UNESCAPED_UNICODE),
            json_encode($aviso, JSON_UNESCAPED_UNICODE),
            json_encode(self::PARENT_NAME, JSON_UNESCAPED_UNICODE),
        ));
    }

    /**
     * @return array{titulo: string, motivo: string, ajuda: string}|null
     */
    protected function avisoRodapeParaDestaque(string $statusFilter, ?int $highlightedRecordId): ?array
    {
        if (! $highlightedRecordId || ! in_array($statusFilter, [
            PdvVendaNfce::TAB_CONTINGENCIA,
            PdvVendaNfce::TAB_DUPLICIDADE,
            PdvVendaNfce::TAB_DENEGADO,
            PdvVendaNfce::TAB_GRAVADOS,
        ], true)) {
            return null;
        }

        $record = NfceEmpresaEscopo::find(
            $highlightedRecordId,
            NfceEmpresaEscopo::empresaIdAtiva(),
        );

        return $record ? NfceListAvisoRodape::fromRecord($record, $statusFilter) : null;
    }

    protected function primeiroIdListaAtual(): ?int
    {
        $table = (new PdvVendaNfce)->getTable();
        $query = $this->buildFilterQuery()->reorder();
        NfceListPeriodo::ordenarPorEmissao($query, $table, 'desc');
        $id = $query->value("{$table}.id");

        return $id ? (int) $id : null;
    }

    /**
     * @param  list<string>  $selectedTransmitIds
     */
    #[On('erp-nfce-list-refresh')]
    public function refreshFromParent(
        string $statusFilter,
        string $searchColumn,
        string $localSearch,
        string $periodoDeApplied,
        string $periodoAteApplied,
        string $chaveFilterApplied,
        ?int $perPage = null,
        bool $resetSort = false,
        array $selectedTransmitIds = [],
        ?int $highlightedRecordId = null,
    ): void {
        $normalized = PdvVendaNfce::normalizeTabFilter($statusFilter);

        if ($normalized !== $this->statusFilter) {
            $this->listEpoch++;
        }

        $this->statusFilter = $normalized;
        $this->searchColumn = $searchColumn;
        $this->localSearch = $localSearch;
        $this->periodoDeApplied = $periodoDeApplied;
        $this->periodoAteApplied = $periodoAteApplied;
        $this->chaveFilterApplied = $chaveFilterApplied;
        $this->selectedTransmitIds = array_values(array_map('strval', $selectedTransmitIds));
        $this->highlightedRecordId = $highlightedRecordId;

        // Seleção de transmitir só vale na aba Contingência.
        if ($this->statusFilter !== PdvVendaNfce::TAB_CONTINGENCIA) {
            $this->selectedTransmitIds = [];
        }

        if ($perPage !== null && $perPage > 0) {
            $this->perPage = $perPage;
        }

        if ($resetSort) {
            $this->sortColumn = 'fechado_em';
            $this->sortDirection = 'desc';
        }

        $this->resetPage();
    }

    public function sortBy(string $column): void
    {
        if (! in_array($column, ['numero', 'fechado_em'], true)) {
            return;
        }

        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = $column === 'numero' ? 'desc' : 'asc';
        }

        $this->resetPage();
    }

    public function toggleTransmit(int $id): void
    {
        $this->dispatch('erp-nfce-toggle-transmit', id: $id);
    }

    public function openHistorico(int $id): void
    {
        $this->dispatch('erp-nfce-open-historico', id: $id);
    }

    public function baixarXmlInutilizacao(int $id): void
    {
        $this->js(sprintf(
            '(() => {
                const parents = window.Livewire?.getByName?.(%s) || [];
                const parent = parents[0] || null;
                if (parent) parent.call("baixarXmlInutilizacao", %d);
            })()',
            json_encode(self::PARENT_NAME, JSON_UNESCAPED_UNICODE),
            $id,
        ));
    }

    public function render(): View
    {
        $records = $this->records();

        $items = $records->items();

        return view('livewire.erp.nfce-list-table', [
            'records' => $records,
            'formatter' => app(NfceListRowFormatter::class),
            'davComercialPorPdvVendaId' => NfceListDavNumero::aquecer($items),
            'caixaFinanceiroPorVendaId' => NfceListCaixaLabel::aquecer($items),
            'showSituacao' => $this->showsSituacaoColumn(),
            'isContingenciaTab' => $this->statusFilter === PdvVendaNfce::TAB_CONTINGENCIA,
            'inutilizacoesFaixas' => $this->inutilizacoesFaixas(),
        ]);
    }

    protected function records(): LengthAwarePaginator
    {
        $page = max(1, (int) $this->getPage());

        if ($this->statusFilter === PdvVendaNfce::TAB_CANCELADOS) {
            $substituidas = NfceSubstituidasCanceladas::ordenacao($this->substituidasCanceladasQuery());

            if ($substituidas !== []) {
                return $this->recordsComSubstituidas($substituidas, $page);
            }
        }

        $query = $this->buildListQuery();
        $this->applySort($query);

        // Um único COUNT: se zerado, não dispara o SELECT ordenado do período vazio.
        $total = (clone $query)->toBase()->getCountForPagination();

        if ($total === 0) {
            return new Paginator([], 0, $this->perPage, $page, [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]);
        }

        $items = $query
            ->forPage($page, $this->perPage)
            ->get();

        return new Paginator($items, $total, $this->perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    /**
     * Cancelados com originais substituídas: ordena só id/data/número das duas origens
     * (poucas linhas, sem XML) e carrega a página atual.
     *
     * @param  list<array{id: int, fechado_em: string, numero: int}>  $substituidas
     */
    protected function recordsComSubstituidas(array $substituidas, int $page): LengthAwarePaginator
    {
        $table = (new PdvVendaNfce)->getTable();
        $vendas = (new PdvVenda)->getTable();

        $itens = (clone $this->buildFilterQuery())
            ->select(["{$table}.id", "{$table}.numero"])
            ->selectSub(
                PdvVenda::query()->select('fechado_em')->whereColumn("{$vendas}.id", "{$table}.pdv_venda_id")->limit(1),
                'ordem_fechado_em',
            )
            ->toBase()
            ->get()
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'fechado_em' => (string) ($row->ordem_fechado_em ?? ''),
                'numero' => (int) $row->numero,
            ])
            ->all();

        foreach ($substituidas as $linha) {
            $itens[] = ['id' => -1 * $linha['id']] + $linha;
        }

        $porNumero = $this->sortColumn === 'numero';
        $desc = $this->sortDirection !== 'asc';
        usort($itens, static function (array $a, array $b) use ($porNumero, $desc): int {
            $cmp = $porNumero ? $a['numero'] <=> $b['numero'] : strcmp($a['fechado_em'], $b['fechado_em']);
            $cmp = $cmp !== 0 ? $cmp : $a['id'] <=> $b['id'];

            return $desc ? -$cmp : $cmp;
        });

        $total = count($itens);
        $ids = array_column(array_slice($itens, ($page - 1) * $this->perPage, $this->perPage), 'id');
        $reais = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        $originais = array_map(static fn (int $id): int => -$id, array_values(array_filter($ids, static fn (int $id): bool => $id < 0)));

        $carregados = $reais === []
            ? collect()
            : $this->buildListQuery()->whereIn("{$table}.id", $reais)->get()->keyBy('id');
        $virtuais = new EloquentCollection(array_values(NfceSubstituidasCanceladas::registrosGrade($originais)));
        $virtuais->load($this->relacoesLista());
        $virtuais = $virtuais->keyBy(static fn (PdvVendaNfce $r): int => (int) $r->getKey());

        $items = [];
        foreach ($ids as $id) {
            $registro = $id > 0 ? $carregados->get($id) : $virtuais->get($id);
            if ($registro !== null) {
                $items[] = $registro;
            }
        }

        return new Paginator($items, $total, $this->perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    protected function substituidasCanceladasQuery(): ?\Illuminate\Database\Query\Builder
    {
        return NfceSubstituidasCanceladas::query(
            NfceEmpresaEscopo::empresaIdAtiva(),
            $this->periodoDeApplied,
            $this->periodoAteApplied,
            $this->chaveFilterApplied,
            $this->searchColumn,
            $this->localSearch,
            fn (Builder $query) => $this->applyLocalSearch($query, $this->localSearch),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function inutilizacoesFaixas(): array
    {
        if ($this->statusFilter !== PdvVendaNfce::TAB_INUTILIZADOS) {
            return [];
        }

        $empresaId = NfceEmpresaEscopo::empresaIdAtiva();

        if (! $empresaId || ! DbSchema::hasTable('nfce_inutilizacoes')) {
            return [];
        }

        $query = DB::table('nfce_inutilizacoes as i')
            ->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->where('i.empresa_id', $empresaId)
            ->where('i.modelo', NfceNumeracao::MODELO)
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

    /**
     * @return Builder<PdvVendaNfce>
     */
    protected function buildFilterQuery(): Builder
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
        NfceEmpresaEscopo::aplicarNaListagem($query, NfceEmpresaEscopo::empresaIdAtiva());

        NfceSubstituicaoPendente::filtrarAba($query, $table, $this->statusFilter);
        PdvVendaNfce::excluirSimuladasForaTransmitidos($query, $this->statusFilter);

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
     * @return Builder<PdvVendaNfce>
     */
    protected function buildListQuery(): Builder
    {
        $table = (new PdvVendaNfce)->getTable();

        return $this->buildFilterQuery()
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
            ->with($this->relacoesLista());
    }

    /**
     * @return array<string, \Closure>
     */
    protected function relacoesLista(): array
    {
        return [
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
        ];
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

    /**
     * @param  Builder<PdvVendaNfce>  $query
     */
    protected function applySort(Builder $query): void
    {
        $dir = $this->sortDirection === 'asc' ? 'asc' : 'desc';
        $table = $query->getModel()->getTable();

        if ($this->sortColumn === 'fechado_em') {
            NfceListPeriodo::ordenarPorEmissao($query, $table, $dir);

            return;
        }

        $query->orderBy("{$table}.numero", $dir)->orderBy("{$table}.id", $dir);
    }

    protected function showsSituacaoColumn(): bool
    {
        // Situação SEFAZ saiu da grade; motivo completo fica no rodapé amarelo.
        return false;
    }
}
