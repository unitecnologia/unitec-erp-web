<?php

namespace App\Filament\Resources\CompraResource\Pages;

use App\Filament\Concerns\InteractsWithErpDualSearchFields;
use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpPermissions;
use App\Filament\Resources\CompraResource\Pages\Concerns\ManagesCompraContadorEmail;
use App\Filament\Concerns\ManagesImportarXmlModal;
use App\Filament\Resources\CompraResource;
use App\Filament\Resources\ProductResource\Pages\Concerns\ManagesProductPrecificacao;
use App\Livewire\Erp\CompraListTable;
use App\Models\CaixaConta;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\FormaPagamento;
use App\Models\NotaFornecedor;
use App\Models\NotaFornecedorItem;
use App\Models\Person;
use App\Models\Product;
use App\Support\Erp\BrDecimal;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\Compra\CancelarCompraService;
use App\Support\Erp\Compra\CompraLancamentoDraftService;
use App\Support\Erp\Compra\CompraLancamentoGridCodigoPreferences;
use App\Support\Erp\Compra\FinalizarCompraLancamentoService;
use App\Support\Erp\Compra\ReabrirCompraLancamentoService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Queries\CompraListQueryBuilder;
use App\Support\Erp\NotaFornecedor\ItemXmlValorComercial;
use App\Support\Erp\NotaFornecedor\NotaFornecedorDanfeReportService;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class ListCompras extends ListRecords
{
    use InteractsWithErpDualSearchFields;
    use InteractsWithErpListPage;
    use InteractsWithErpPermissions;
    use ManagesCompraContadorEmail;
    use ManagesImportarXmlModal;
    use ManagesProductPrecificacao;

    protected static string $resource = CompraResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    public string $localSearchDe = '';

    public string $localSearchAte = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'fornecedor';

    /** @var array<string, string> */
    public array $localSearchByField = [];

    #[Url(as: 'status')]
    public string $statusFilter = 'todas';

    public bool $lancamentoModalOpen = false;

    public ?int $lancamentoModalCompraId = null;

    /** Nota com XML original para o DANFE do lançamento; null = DANFE da compra. */
    public ?int $lancamentoDanfeNotaId = null;

    public bool $lancamentoRomaneio = false;

    public string $lancamentoRomaneioFornecedorBusca = '';

    /** @var array<int, array{id: int, codigo: string, nome: string, cnpj: string}> */
    public array $lancamentoRomaneioFornecedores = [];

    public int $lancamentoRomaneioFornecedorSelecionado = 0;

    public bool $lancamentoRomaneioFornecedorConfirmado = false;

    public bool $lancamentoRomaneioFornecedorBuscaSilent = false;

    public string $lancamentoRomaneioProdutoBusca = '';

    /** @var array<int, array{id: int, codigo: string, descricao: string, referencia: string}> */
    public array $lancamentoRomaneioProdutos = [];

    public int $lancamentoRomaneioProdutoSelecionado = 0;

    public ?int $lancamentoRomaneioProdutoPendenteId = null;

    public string $lancamentoRomaneioQtd = '1,000';

    public string $lancamentoRomaneioValorUnitario = '0,00';

    public string $lancamentoRomaneioTotalItem = '0,00';

    public string $lancamentoModalStatus = '';

    /** @var array<string, string> */
    public array $lancamentoModalHeader = [];

    /** @var array<int, array<string, string>> */
    public array $lancamentoModalRows = [];

    public string $lancamentoGridColCodigo = CompraLancamentoGridCodigoPreferences::MODO_INTERNO;

    public string $lancamentoGridColReferencia = CompraLancamentoGridCodigoPreferences::MODO_REFERENCIA;

    public bool $lancamentoGridColCodigoOculta = false;

    public bool $lancamentoGridColReferenciaOculta = false;

    public bool $lancamentoGridColLotesOculta = false;

    public bool $lancamentoGridColAtacadoOculta = false;

    public bool $lancamentoGridColEspecialOculta = false;

    public string $lancamentoModalValorCompra = '0,00';

    public string $lancamentoModalValorMargemVarejo = '0,00';

    public string $lancamentoModalValorVarejo = '0,00';

    public string $lancamentoModalValorMargemAtacado = '0,00';

    public string $lancamentoModalValorAtacado = '0,00';

    public string $lancamentoModalValorMargemEspecial = '0,00';

    public string $lancamentoModalValorEspecial = '0,00';

    /** @var array<string, string> */
    public array $lancamentoModalTotais = [];

    public string $lancamentoMargemEscopo = 'item';

    public string $lancamentoMargemPercentVarejo = '0,00';

    public string $lancamentoMargemPercentAtacado = '0,00';

    public string $lancamentoMargemPercentEspecial = '0,00';

    public bool $lancamentoParamAjustaPreco = true;

    public bool $lancamentoParamGerarFinanceiro = true;

    public bool $lancamentoParamGeraEstoque = true;

    public bool $lancamentoFinalizando = false;

    public bool $lancamentoLotesModalOpen = false;

    public ?int $lancamentoLotesRowIndex = null;

    public string $lancamentoLotesProdutoLabel = '';

    public string $lancamentoLotesQtdEsperada = '0,000';

    /** @var list<array{lote: string, data_validade: string, quantidade: string}> */
    public array $lancamentoLotesDraft = [];

    public ?int $lancamentoModalItemIndex = 0;

    public bool $lancamentoFinalizarConfirmOpen = false;

    public ?int $reabrirConfirmCompraId = null;

    public bool $lancamentoParcelasOpen = false;

    public string $lancamentoParcelasSubtotal = '0,00';

    public string $lancamentoParcelasEntrada = '0,00';

    public string $lancamentoParcelasTotal = '0,00';

    public string $lancamentoParcelasQtd = '1';

    public string $lancamentoParcelasIntervalo = '30';

    /**
     * @var list<array{
     *     documento: string,
     *     vencimento: string,
     *     forma_pagamento_id: string,
     *     caixa_conta_id: string,
     *     valor: string
     * }>
     */
    public array $lancamentoParcelasRows = [];

    public ?int $lancamentoParcelasSelectedIndex = null;

    public ?int $lancamentoParcelasErroIndex = null;

    public string $lancamentoParcelasErroCampo = '';

    /** @var array<int, true>|null */
    protected ?array $lancamentoFormasCaixaMapa = null;

    /** Remonta a grade do lançamento (após aplicar margem em lote, etc.). */
    public int $lancamentoGridEpoch = 0;

    /** Evita recalcular/selecionar de novo no blur após Enter. */
    public bool $lancamentoSkipQtdBlur = false;

    public bool $lancamentoSkipTotaisBlur = false;

    /** Evita o wire:model.blur sobrescrever o preço já gravado no Enter. */
    public bool $lancamentoSkipPrecoBlur = false;

    /** Durante Aplicar precificação: não recalcular Mg% a partir do preço. */
    public bool $lancamentoSuppressRowSync = false;

    /** Evita Enter duplicado na Qtd no mesmo request. */
    protected bool $lancamentoQtdCommitting = false;

    /** Sequência do patch da grade: resposta atrasada não sobrescreve valor mais novo. */
    public int $lancamentoGridPatchSeq = 0;

    /** Stub usado pelo trait ManagesProductPrecificacao. */
    public array $data = [];

    public bool $suppressProductPriceRecalculation = false;

    public ?int $lancamentoPrecificacaoRowIndex = null;

    /** Força remount dos inputs da grade após aplicar precificação. */
    public int $lancamentoGridRevision = 0;

    /**
     * Empresas para o seletor do modal de precificação (compartilhado com o cadastro de produto).
     *
     * @return \Illuminate\Support\Collection<int, Empresa>
     */
    public function productFormEmpresas()
    {
        $user = auth()->user();
        $query = Empresa::query()
            ->where('ativo', true)
            ->orderBy('nome');

        if ($user instanceof \App\Models\User && ! $user->is_admin) {
            $ids = $user->accessibleEmpresaIds();
            $query->whereIn('id', $ids !== [] ? $ids : [0]);
        }

        return $query->get(['id', 'nome', 'codigo']);
    }

    protected function currentProductEmpresaId(): int
    {
        return (int) (session('erp_empresa_id') ?? auth()->user()?->empresa_id ?? 0);
    }

    /**
     * No lançamento de compra não há formulário de produto por empresa — troca é no-op.
     */
    public function switchProductFormEmpresa(int|string|null $empresaId): void
    {
        //
    }

    /**
     * Lançamento não troca empresa no modal de precificação.
     * Evita reabrir com $data vazio (stub) e zerar preços/margens.
     */
    public function switchPrecificacaoEmpresa(int|string|null $empresaId): void
    {
        //
    }

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Compras');

        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
        $this->erpRestoreDualSearchFields($this->compraSearchColumns(), $this->compraSearchFieldsSessionKey());
        $this->hydrateLocalSearchByFieldFromLegacy();
        $this->pruneLocalSearchByField();

        $abrirId = (int) request()->query('abrir_lancamento', 0);
        if ($abrirId > 0) {
            $modo = request()->query('modo_lancamento', 'alterando') === 'visualizar'
                ? 'visualizar'
                : 'alterando';
            $this->openCompraLancamento($abrirId, $modo);
        }
    }

    public function mountInteractsWithTable(): void
    {
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-compras-page';
    }

    protected function erpListEntityName(): string
    {
        return 'uma compra';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-compras__search-text, .erp-compras__search-date-from',
            'searchFocusKey' => 'F8',
            'create' => 'createCompra',
            'edit' => 'editCompra',
            'extraKeys' => [
                'F4' => ['method' => 'cancelCompra'],
                'F6' => ['method' => 'createCompra'],
                'F7' => ['method' => 'reabrirCompra'],
                'F9' => ['method' => 'openCompraContadorEmailModal'],
            ],
        ];
    }

    protected function importarXmlScreenTitle(): string
    {
        return 'Compras';
    }

    protected function erpListSelectPrompt(string $action): string
    {
        return match ($action) {
            'cancel' => 'uma compra para cancelar',
            'reabrir' => 'uma compra fechada para reabrir',
            'ler o XML' => 'uma compra para ler o XML',
            default => $this->defaultErpListSelectPrompt($action),
        };
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(CompraResource::table($table));
    }

    protected function getTableQuery(): Builder
    {
        return $this->buildListQuery();
    }

    protected function listQueryBuilder(): CompraListQueryBuilder
    {
        return new CompraListQueryBuilder(
            statusFilter: $this->statusFilter,
            searchColumn: $this->searchColumn,
            localSearch: $this->localSearch,
            localSearchDe: $this->localSearchDe,
            localSearchAte: $this->localSearchAte,
            searchFieldsActive: $this->normalizedCompraSearchFields(),
            localSearchByField: $this->localSearchByField,
        );
    }

    /**
     * @return list<string>
     */
    protected function compraSearchColumns(): array
    {
        return ['numero', 'data_emissao', 'data_entrada', 'numero_nota', 'fornecedor', 'chave', 'total'];
    }

    protected function compraSearchFieldsSessionKey(): string
    {
        return 'erp_compras_search_fields';
    }

    /**
     * @return list<string>
     */
    protected function normalizedCompraSearchFields(): array
    {
        return $this->searchFieldsActive !== []
            ? $this->searchFieldsActive
            : [$this->searchColumn ?: 'fornecedor'];
    }

    protected function isDateColumn(string $column): bool
    {
        return in_array($column, ['data_emissao', 'data_entrada'], true);
    }

    protected function hasDateSearchField(): bool
    {
        foreach ($this->normalizedCompraSearchFields() as $column) {
            if ($this->isDateColumn($column)) {
                return true;
            }
        }

        return false;
    }

    protected function pruneLocalSearchByField(): void
    {
        $active = $this->normalizedCompraSearchFields();

        foreach (array_keys($this->localSearchByField) as $column) {
            if (! in_array($column, $active, true) || $this->isDateColumn($column)) {
                unset($this->localSearchByField[$column]);
            }
        }
    }

    protected function syncLegacyLocalSearch(): void
    {
        foreach ($this->normalizedCompraSearchFields() as $column) {
            if ($this->isDateColumn($column)) {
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

        foreach ($this->normalizedCompraSearchFields() as $column) {
            if ($this->isDateColumn($column)) {
                continue;
            }

            if (! filled($this->localSearchByField[$column] ?? null)) {
                $this->localSearchByField[$column] = $this->localSearch;
            }

            return;
        }
    }

    protected function buildListQuery(): Builder
    {
        return $this->listQueryBuilder()->buildForList();
    }

    protected function isDateSearchColumn(): bool
    {
        return $this->hasDateSearchField();
    }

    /**
     * Query de compras restrita à empresa da sessão (aceita legado sem empresa).
     */
    protected function scopedCompraQuery(): Builder
    {
        $query = Compra::query();
        $empresaId = ErpContext::currentEmpresaId();

        if ($empresaId !== null) {
            $query->where(function (Builder $inner) use ($empresaId): void {
                $inner->where('empresa_id', $empresaId)
                    ->orWhereNull('empresa_id');
            });
        }

        return $query;
    }

    #[Computed]
    public function highlightedCompraDevolvida(): bool
    {
        if (! $this->highlightedRecordId) {
            return false;
        }

        return $this->scopedCompraQuery()
            ->whereKey($this->highlightedRecordId)
            ->whereHas(
                'devolucoes',
                fn (Builder $query): Builder => $query->where(
                    'situacao',
                    \App\Models\DevolucaoCompra::SITUACAO_FINALIZADA,
                ),
            )
            ->exists();
    }

    #[Computed]
    public function highlightedCompraFechada(): bool
    {
        if (! $this->highlightedRecordId) {
            return false;
        }

        return $this->scopedCompraQuery()
            ->whereKey($this->highlightedRecordId)
            ->where('status', Compra::STATUS_FECHADA)
            ->exists();
    }

    #[Computed]
    public function canAlterarHighlightedCompra(): bool
    {
        if (! $this->highlightedRecordId) {
            return true;
        }

        if ($this->highlightedCompraDevolvida || $this->highlightedCompraFechada) {
            return false;
        }

        $status = $this->scopedCompraQuery()
            ->whereKey($this->highlightedRecordId)
            ->value('status');

        return $status !== Compra::STATUS_CANCELADA;
    }

    public function highlightRecord(int | string $recordId): void
    {
        $this->highlightedRecordId = (int) $recordId;

        // skipRender: action bar não remonta — sincroniza botões pela linha/status.
        unset($this->canAlterarHighlightedCompra);
        unset($this->highlightedCompraDevolvida);
        unset($this->highlightedCompraFechada);
        $podeAlterar = $this->canAlterarHighlightedCompra;
        $recordKey = (string) $this->highlightedRecordId;

        $this->js(sprintf(
            '(() => {
                const page = document.querySelector(".erp-compras-page");
                if (!page) return;
                const row = page.querySelector(%s);
                if (row) {
                    page.querySelectorAll(".fi-ta-row.erp-row-selected").forEach((el) => el.classList.remove("erp-row-selected"));
                    row.classList.add("erp-row-selected");
                    page.querySelectorAll("[data-erp-disable-on-row]").forEach((button) => {
                        const classes = String(button.dataset.erpDisableOnRow || "").split(/\s+/).filter(Boolean);
                        button.disabled = classes.some((cls) => row.classList.contains(cls));
                    });
                }
                const alterar = page.querySelector(%s);
                if (alterar) alterar.disabled = %s;
            })()',
            json_encode('.fi-ta-row[data-record-key="'.$recordKey.'"]', JSON_UNESCAPED_UNICODE),
            json_encode('[data-erp-key="F3"]', JSON_UNESCAPED_UNICODE),
            $podeAlterar ? 'false' : 'true',
        ));

        $this->skipRender();
    }

    protected function clearListSelection(): void
    {
        $this->highlightedRecordId = null;
        unset($this->canAlterarHighlightedCompra);
        unset($this->highlightedCompraDevolvida);
        unset($this->highlightedCompraFechada);

        $this->js(<<<'JS'
(() => {
    const page = document.querySelector('.erp-compras-page');
    if (!page) return;
    page.querySelectorAll('.fi-ta-row.erp-row-selected').forEach((el) => el.classList.remove('erp-row-selected'));
    page.querySelectorAll('[data-erp-disable-on-row]').forEach((button) => { button.disabled = false; });
})();
JS);
    }

    protected function abortIfHighlightedCompraDevolvida(string $acao): bool
    {
        if (! $this->highlightedCompraDevolvida) {
            return false;
        }

        Notification::make()
            ->title('Compra devolvida')
            ->body("Não é possível {$acao} uma compra que possui devolução finalizada.")
            ->warning()
            ->send();

        return true;
    }

    #[Computed]
    public function empresaNome(): string
    {
        $empresaId = ErpContext::currentEmpresaId();

        $empresa = $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;

        if (! $empresa) {
            return '—';
        }

        return $empresa->fantasia ?: ($empresa->nome ?: $empresa->razao_social);
    }

    #[Computed]
    public function filteredTotal(): float
    {
        return $this->listQueryBuilder()->sumFilteredTotal();
    }

    #[Computed]
    public function filteredTotalDevolvido(): float
    {
        return $this->listQueryBuilder()->sumFilteredValorDevolvido();
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.compras.screen'),
                View::make('filament.components.erp.compras.table-host')
                    ->columnSpanFull(),
                View::make('filament.components.erp.compras.footer-total'),
                View::make('filament.components.erp.compras.action-bar'),
                View::make('filament.components.erp.compras.lancamento-modal'),
                View::make('filament.components.erp.compras.finalizar-confirm-modal'),
                View::make('filament.components.erp.compras.reabrir-confirm-modal'),
                View::make('filament.components.erp.compras.parcelas-modal'),
                View::make('filament.components.erp.produtos.form.precificacao-modal'),
                View::make('filament.components.erp.notas-fornecedores.importar-xml-modal'),
                View::make('filament.components.erp.notas-fornecedores.product-overlay'),
                View::make('filament.components.erp.compras.email-contador-modal'),
            ]);
    }

    public function openCompraLancamento(int $compraId, string $modo = 'visualizar'): void
    {
        $compra = $this->scopedCompraQuery()
            ->with(['itens.product', 'fornecedor'])
            ->find($compraId);

        if (! $compra) {
            Notification::make()
                ->title('Compra não encontrada.')
                ->danger()
                ->send();

            return;
        }

        $modo = in_array($modo, ['visualizar', 'alterando'], true) ? $modo : 'visualizar';

        if ($modo === 'alterando' && $compra->status === Compra::STATUS_CANCELADA) {
            Notification::make()
                ->title('Compra cancelada')
                ->body('Não é possível alterar uma compra cancelada.')
                ->warning()
                ->send();

            return;
        }

        if ($modo === 'alterando' && $compra->status === Compra::STATUS_FECHADA) {
            Notification::make()
                ->title('Compra fechada')
                ->body('Para alterar, use F7 Reabrir (estorna estoque/financeiro). Abrindo em visualização.')
                ->warning()
                ->send();

            $modo = 'visualizar';
        }

        $status = $modo === 'alterando'
            ? 'ALTERANDO'
            : mb_strtoupper(Compra::statusLabels()[$compra->status] ?? $compra->status, 'UTF-8');

        $nfeKeyParts = $this->extractNfeKeyParts($compra->chave_nfe);

        $this->lancamentoModalCompraId = $compra->id;
        $this->lancamentoDanfeNotaId = $this->resolveLancamentoDanfeNotaId($compra);
        $this->lancamentoRomaneio = $this->isCompraRomaneio($compra);
        $this->lancamentoModalStatus = $status;
        $this->lancamentoModalHeader = [
            'numero' => $this->formatCompraNumero($compra->numero),
            'empresa' => $this->empresaNome,
            'fornecedor' => $compra->fornecedor?->nome_razao ?? '—',
            'uf' => $compra->fornecedor?->uf ?: '—',
            'cnpj' => $this->formatCpfCnpj($compra->fornecedor?->cpf_cnpj),
            'chave' => $compra->chave_nfe ?: '—',
            'nota' => $compra->numero_nota ?: '—',
            'modelo' => $nfeKeyParts['modelo'],
            'serie' => $nfeKeyParts['serie'],
            'data_emissao' => $compra->data_emissao?->format('d/m/Y') ?? '—',
            'data_entrada' => $compra->data_entrada?->format('d/m/Y') ?? '—',
        ];
        $this->restaurarLancamentoGridCodigoPreferencias();
        $this->lancamentoModalRows = $this->buildLancamentoModalRows($compra);
        $this->lancamentoModalTotais = $this->buildLancamentoModalTotais($compra);
        $this->lancamentoMargemEscopo = 'item';
        $this->lancamentoMargemPercentVarejo = '0,00';
        $this->lancamentoMargemPercentAtacado = '0,00';
        $this->lancamentoMargemPercentEspecial = '0,00';
        $this->lancamentoParamAjustaPreco = true;
        $this->lancamentoParamGerarFinanceiro = $modo === 'alterando'
            ? EmpresaParametros::gerarFinanceiroComprasPadrao($compra->empresa_id ? (int) $compra->empresa_id : null)
            : true;
        $this->lancamentoParamGeraEstoque = true;
        $this->lancamentoFinalizando = false;
        $this->lancamentoModalItemIndex = 0;
        $this->lancamentoGridEpoch++;
        $this->aplicarRateioExtrasNoVlCusto();

        if ($this->lancamentoRomaneio) {
            $nomeFornecedor = trim((string) ($compra->fornecedor?->nome_razao ?? ''));
            $this->lancamentoRomaneioFornecedorBuscaSilent = true;
            $this->lancamentoRomaneioFornecedorBusca = $nomeFornecedor;
            $this->lancamentoRomaneioFornecedorBuscaSilent = false;
            $this->lancamentoRomaneioFornecedores = [];
            $this->lancamentoRomaneioFornecedorSelecionado = 0;
            $this->lancamentoRomaneioFornecedorConfirmado = $nomeFornecedor !== '';
            $this->lancamentoRomaneioProdutoBusca = '';
            $this->lancamentoRomaneioProdutos = [];
        }

        if ($modo === 'alterando') {
            $this->restoreLancamentoDraftIfAny($compra);
        }

        $this->lancamentoModalOpen = true;
    }

    public function openEntradaRomaneio(): void
    {
        if (! $this->erpAuthorizeOrNotify('compras.create')) {
            return;
        }

        $empresaId = ErpContext::currentEmpresaId();
        if (! $empresaId) {
            Notification::make()
                ->title('Empresa não identificada.')
                ->warning()
                ->send();

            return;
        }

        $fornecedor = Person::query()
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->whereRaw('UPPER(TRIM(nome_razao)) = ?', ['CONSUMIDOR FINAL'])
            ->first();

        if (! $fornecedor) {
            $fornecedor = Person::query()
                ->where('ativo', true)
                ->where('is_fornecedor', true)
                ->orderBy('nome_razao')
                ->first();
        }

        if (! $fornecedor) {
            Notification::make()
                ->title('Nenhum fornecedor cadastrado.')
                ->warning()
                ->send();

            return;
        }

        $this->iniciarEntradaRomaneio((int) $fornecedor->id);
    }

    public function iniciarEntradaRomaneio(int $fornecedorId): void
    {
        $empresaId = ErpContext::currentEmpresaId();
        $fornecedor = Person::query()
            ->whereKey($fornecedorId)
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->first();

        if (! $empresaId || ! $fornecedor) {
            Notification::make()
                ->title('Fornecedor ou empresa não identificado.')
                ->warning()
                ->send();

            return;
        }

        $compra = Compra::query()->create([
            'empresa_id' => $empresaId,
            'fornecedor_id' => $fornecedor->id,
            'numero' => Compra::nextNumero(),
            'numero_nota' => 'ROMANEIO',
            'data_emissao' => now()->toDateString(),
            'data_entrada' => now()->toDateString(),
            'total' => 0,
            'status' => Compra::STATUS_ABERTA,
        ]);

        $this->lancamentoRomaneio = true;
        $this->lancamentoRomaneioProdutoBusca = '';
        $this->lancamentoRomaneioProdutos = [];

        $this->openCompraLancamento((int) $compra->id, 'alterando');
        $this->lancamentoRomaneio = true;
        $this->lancamentoRomaneioFornecedorBuscaSilent = true;
        $this->lancamentoRomaneioFornecedorBusca = '';
        $this->lancamentoRomaneioFornecedorBuscaSilent = false;
        $this->lancamentoRomaneioFornecedores = [];
        $this->lancamentoRomaneioFornecedorSelecionado = 0;
        $this->lancamentoRomaneioFornecedorConfirmado = false;
        $this->lancamentoModalStatus = 'ROMANEIO';
        $this->lancamentoModalHeader['nota'] = 'ROMANEIO';
        $this->lancamentoModalHeader['modelo'] = '—';
        $this->lancamentoModalHeader['serie'] = '—';
        $this->lancamentoModalHeader['fornecedor'] = '—';
        $this->lancamentoModalHeader['uf'] = '—';
        $this->lancamentoModalHeader['cnpj'] = '—';
        $this->dispatch('erp-compra-romaneio-focus-fornecedor');
    }

    public function updatedLancamentoRomaneioFornecedorBusca(): void
    {
        if ($this->lancamentoRomaneioFornecedorBuscaSilent) {
            return;
        }

        $this->lancamentoRomaneioFornecedorConfirmado = false;
        $term = trim($this->lancamentoRomaneioFornecedorBusca);

        if (mb_strlen($term) < 2) {
            $this->lancamentoRomaneioFornecedores = [];
            $this->lancamentoRomaneioFornecedorSelecionado = 0;

            return;
        }

        $like = '%'.mb_strtoupper($term, 'UTF-8').'%';
        $digits = preg_replace('/\D/', '', $term) ?? '';

        $this->lancamentoRomaneioFornecedores = Person::query()
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->where(function (Builder $query) use ($like, $digits, $term): void {
                $query->where('nome_razao', 'like', $like)
                    ->orWhere('codigo', 'like', $like)
                    ->orWhere('cpf_cnpj', 'like', $like);

                if (strlen($digits) >= 2) {
                    $query->orWhereRaw(
                        "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') like ?",
                        ['%'.$digits.'%']
                    );
                }

                if (ctype_digit($term)) {
                    $query->orWhere('codigo', $term);
                }
            })
            ->orderBy('nome_razao')
            ->limit(12)
            ->get()
            ->map(fn (Person $pessoa): array => [
                'id' => (int) $pessoa->id,
                'codigo' => (string) ($pessoa->codigo ?? ''),
                'nome' => (string) $pessoa->nome_razao,
                'cnpj' => $this->formatCpfCnpj($pessoa->cpf_cnpj),
            ])
            ->all();

        $this->lancamentoRomaneioFornecedorSelecionado = 0;
    }

    public function moveLancamentoRomaneioFornecedorSelecionado(int $direction): void
    {
        $count = count($this->lancamentoRomaneioFornecedores);
        if ($count === 0) {
            return;
        }

        $this->lancamentoRomaneioFornecedorSelecionado = max(
            0,
            min($count - 1, $this->lancamentoRomaneioFornecedorSelecionado + $direction),
        );
    }

    public function confirmarLancamentoRomaneioFornecedor(?string $value = null): void
    {
        if ($this->lancamentoRomaneioFornecedores !== []) {
            $index = $this->lancamentoRomaneioFornecedorSelecionado;
            $id = (int) ($this->lancamentoRomaneioFornecedores[$index]['id']
                ?? $this->lancamentoRomaneioFornecedores[0]['id']);
            $this->selectLancamentoRomaneioFornecedor($id);

            return;
        }

        if ($value !== null) {
            $this->lancamentoRomaneioFornecedorBusca = $value;
        }

        $term = trim($this->lancamentoRomaneioFornecedorBusca);
        if ($term === '') {
            return;
        }

        $fornecedor = Person::query()
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->where(function (Builder $query) use ($term): void {
                $query->where('codigo', $term)
                    ->orWhereRaw('UPPER(TRIM(nome_razao)) = ?', [mb_strtoupper($term, 'UTF-8')]);
            })
            ->orderBy('nome_razao')
            ->first();

        if ($fornecedor) {
            $this->selectLancamentoRomaneioFornecedor((int) $fornecedor->id);
        }
    }

    public function selectLancamentoRomaneioFornecedor(int $fornecedorId): void
    {
        if (! $this->lancamentoModalCompraId || ! $this->lancamentoRomaneio) {
            return;
        }

        $fornecedor = Person::query()
            ->whereKey($fornecedorId)
            ->where('ativo', true)
            ->where('is_fornecedor', true)
            ->first();

        if (! $fornecedor) {
            Notification::make()->title('Fornecedor não encontrado.')->warning()->send();

            return;
        }

        $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);
        if (! $compra || $compra->status !== Compra::STATUS_ABERTA) {
            return;
        }

        $compra->update(['fornecedor_id' => $fornecedor->id]);
        $this->lancamentoRomaneioFornecedorBuscaSilent = true;
        $this->lancamentoRomaneioFornecedorBusca = (string) $fornecedor->nome_razao;
        $this->lancamentoRomaneioFornecedorBuscaSilent = false;
        $this->lancamentoRomaneioFornecedores = [];
        $this->lancamentoRomaneioFornecedorSelecionado = 0;
        $this->lancamentoRomaneioFornecedorConfirmado = true;
        $this->lancamentoModalHeader['fornecedor'] = (string) $fornecedor->nome_razao;
        $this->lancamentoModalHeader['uf'] = (string) ($fornecedor->uf ?: '—');
        $this->lancamentoModalHeader['cnpj'] = $this->formatCpfCnpj($fornecedor->cpf_cnpj);
        $this->dispatch('erp-compra-romaneio-focus-produto');
    }

    public function updatedLancamentoRomaneioProdutoBusca(): void
    {
        $term = trim($this->lancamentoRomaneioProdutoBusca);

        if (mb_strlen($term) < 2) {
            $this->lancamentoRomaneioProdutos = [];
            $this->lancamentoRomaneioProdutoSelecionado = 0;

            return;
        }

        $like = '%'.mb_strtoupper($term, 'UTF-8').'%';
        $this->lancamentoRomaneioProdutos = Product::query()
            ->where(function (Builder $query) use ($like): void {
                $query->where('descricao', 'like', $like)
                    ->orWhere('codigo', 'like', $like)
                    ->orWhere('referencia', 'like', $like)
                    ->orWhere('codigo_barras', 'like', $like);
            })
            ->orderBy('descricao')
            ->limit(15)
            ->get()
            ->map(fn (Product $produto): array => [
                'id' => (int) $produto->id,
                'codigo' => (string) ($produto->codigo ?? ''),
                'descricao' => (string) $produto->descricao,
                'referencia' => (string) ($produto->referencia ?? ''),
                'preco_compra' => $this->romaneioPrecoCompra($produto),
            ])
            ->all();
        $this->lancamentoRomaneioProdutoSelecionado = 0;
    }

    public function moveLancamentoRomaneioProdutoSelecionado(int $direction): void
    {
        $count = count($this->lancamentoRomaneioProdutos);

        if ($count === 0) {
            return;
        }

        $this->lancamentoRomaneioProdutoSelecionado = max(
            0,
            min($count - 1, $this->lancamentoRomaneioProdutoSelecionado + $direction),
        );
    }

    public function selectLancamentoRomaneioProduto(int $productId): void
    {
        $produto = Product::query()->find($productId);

        if (! $produto) {
            return;
        }

        $this->lancamentoRomaneioProdutoPendenteId = (int) $produto->id;
        $this->lancamentoRomaneioProdutoBusca = trim(implode(' — ', array_filter([
            $produto->codigo,
            $produto->descricao,
        ])));
        $this->lancamentoRomaneioProdutos = [];
        $this->lancamentoRomaneioQtd = '1,000';
        $this->lancamentoRomaneioValorUnitario = number_format($this->romaneioPrecoCompra($produto), 2, ',', '.');
        $this->recalcularLancamentoRomaneioTotalItem();
        $this->dispatch('erp-masks-refresh');
        $this->dispatch('erp-compra-romaneio-focus-qtd');
    }

    public function updatedLancamentoRomaneioQtd(): void
    {
        $this->recalcularLancamentoRomaneioTotalItem();
    }

    public function updatedLancamentoRomaneioValorUnitario(): void
    {
        $this->recalcularLancamentoRomaneioTotalItem();
    }

    public function focarLancamentoRomaneioValorAposQtd(): void
    {
        if ($this->lancamentoRomaneioProdutoPendenteId === null) {
            $this->confirmarLancamentoRomaneioProduto();

            return;
        }

        $quantidade = BrDecimal::parse($this->lancamentoRomaneioQtd, 3);
        if ($quantidade <= 0) {
            Notification::make()->title('Quantidade inválida.')->warning()->send();
            $this->dispatch('erp-compra-romaneio-focus-qtd');

            return;
        }

        $this->lancamentoRomaneioQtd = number_format($quantidade, 3, ',', '.');
        $this->recalcularLancamentoRomaneioTotalItem();
        $this->dispatch('erp-compra-romaneio-focus-valor');
    }

    public function confirmarLancamentoRomaneioProduto(): void
    {
        $term = mb_strtoupper(trim($this->lancamentoRomaneioProdutoBusca), 'UTF-8');

        if ($term === '') {
            $this->dispatch('erp-compra-romaneio-focus-produto');

            return;
        }

        if ($this->lancamentoRomaneioProdutoPendenteId !== null) {
            $this->dispatch('erp-compra-romaneio-focus-qtd');

            return;
        }

        $produto = app(\App\Support\Erp\ProductExactLookupService::class)->findUnique($term, somenteAtivos: false);

        if ($produto) {
            $this->selectLancamentoRomaneioProduto((int) $produto->id);

            return;
        }

        if ($this->lancamentoRomaneioProdutos !== []) {
            $this->selectLancamentoRomaneioProduto(
                (int) ($this->lancamentoRomaneioProdutos[$this->lancamentoRomaneioProdutoSelecionado]['id']
                    ?? $this->lancamentoRomaneioProdutos[0]['id']),
            );

            return;
        }

        $this->updatedLancamentoRomaneioProdutoBusca();

        if ($this->lancamentoRomaneioProdutos !== []) {
            $this->lancamentoRomaneioProdutoSelecionado = 0;
            $this->dispatch('erp-compra-romaneio-focus-produto');

            return;
        }

        Notification::make()->title('Produto não encontrado.')->warning()->send();
        $this->dispatch('erp-compra-romaneio-focus-produto');
    }

    public function confirmarLancamentoRomaneioValor(): void
    {
        if ($this->lancamentoRomaneioProdutoPendenteId === null) {
            $this->confirmarLancamentoRomaneioProduto();

            return;
        }

        $valor = BrDecimal::parse($this->lancamentoRomaneioValorUnitario, 2);
        if ($valor <= 0) {
            Notification::make()->title('Informe o valor de compra.')->warning()->send();
            $this->dispatch('erp-compra-romaneio-focus-valor');

            return;
        }

        $this->lancamentoRomaneioValorUnitario = number_format($valor, 2, ',', '.');
        $this->addLancamentoRomaneioProduto($this->lancamentoRomaneioProdutoPendenteId);
    }

    public function addLancamentoRomaneioProduto(int $productId): void
    {
        if (! $this->lancamentoModalCompraId || ! $this->lancamentoRomaneio) {
            return;
        }

        $produto = Product::query()->find($productId);
        $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);

        if (! $produto || ! $compra || $compra->status !== Compra::STATUS_ABERTA) {
            return;
        }

        $quantidade = max(0.001, BrDecimal::parse($this->lancamentoRomaneioQtd, 3));
        $custo = max(0, BrDecimal::parse($this->lancamentoRomaneioValorUnitario, 2));
        $itemExistente = $compra->itens()
            ->where('product_id', $produto->id)
            ->first();

        if ($itemExistente) {
            $novaQuantidade = round((float) $itemExistente->quantidade + $quantidade, 3);
            $itemExistente->update([
                'quantidade' => $novaQuantidade,
                'valor_unitario' => $custo,
                'total' => round($novaQuantidade * $custo, 2),
            ]);
        } else {
            $compra->itens()->create([
                'product_id' => $produto->id,
                'quantidade' => $quantidade,
                'valor_unitario' => $custo,
                'total' => round($quantidade * $custo, 2),
            ]);
        }

        $compra->refresh()->load(['itens' => fn ($query) => $query->latest('id')->with('product')]);
        $this->lancamentoModalRows = $this->sincronizarDescricoesProdutoLancamento(
            $this->buildLancamentoModalRows($compra, $this->lancamentoModalRows),
        );
        $this->lancamentoModalTotais = $this->buildLancamentoModalTotais($compra);
        $this->sincronizarTotalRomaneio();
        $this->lancamentoModalItemIndex = 0;
        $this->lancamentoGridEpoch++;
        $this->lancamentoRomaneioProdutoBusca = '';
        $this->lancamentoRomaneioProdutos = [];
        $this->lancamentoRomaneioProdutoPendenteId = null;
        $this->lancamentoRomaneioQtd = '1,000';
        $this->lancamentoRomaneioValorUnitario = '0,00';
        $this->lancamentoRomaneioTotalItem = '0,00';
        $this->dispatch('erp-masks-refresh');
        $this->dispatch('erp-compra-romaneio-focus-produto');
    }

    protected function recalcularLancamentoRomaneioTotalItem(): void
    {
        $quantidade = max(0, BrDecimal::parse($this->lancamentoRomaneioQtd, 3));
        $unitario = max(0, BrDecimal::parse($this->lancamentoRomaneioValorUnitario, 2));
        $this->lancamentoRomaneioTotalItem = number_format(round($quantidade * $unitario, 2), 2, ',', '.');
    }

    protected function romaneioPrecoCompra(Product $produto): float
    {
        return max(0, (float) ($produto->preco_compra ?: $produto->preco_custo ?: $produto->ult_compra));
    }

    protected function isCompraRomaneio(Compra $compra): bool
    {
        return mb_strtoupper(trim((string) $compra->numero_nota), 'UTF-8') === 'ROMANEIO';
    }

    public function selectLancamentoItem(int $index): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $this->lancamentoSkipPrecoBlur = false;

        $this->lancamentoModalItemIndex = $index;
        $this->refreshLancamentoMargemFromRows();
        // Seleção e painel de margem já foram atualizados no navegador.
        $this->skipRender();
    }

    public function openLancamentoPrecificacao(int $index): void
    {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            Notification::make()
                ->title('Compra não editável')
                ->body('Abra a compra em modo Alterando para precificar.')
                ->warning()
                ->send();

            return;
        }

        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $row = $this->lancamentoModalRows[$index];
        $productId = (int) ($row['product_id'] ?? 0);
        $product = $productId > 0 ? Product::query()->find($productId) : null;

        if (! $product) {
            Notification::make()
                ->title('Produto não vinculado')
                ->body('Não é possível precificar um item sem produto.')
                ->warning()
                ->send();

            return;
        }

        $vlCustoBase = isset($row['vl_custo_base'])
            ? (float) $row['vl_custo_base']
            : BrDecimal::parse($row['vl_custo'] ?? 0, 4);
        $vlCusto = BrDecimal::parse($row['vl_custo'] ?? 0, 4);
        if ($vlCustoBase <= 0) {
            $vlCustoBase = $vlCusto > 0
                ? $vlCusto
                : (float) ($product->preco_compra ?? $product->preco_custo ?? 0);
        }
        if ($vlCusto <= 0) {
            $vlCusto = (float) ($product->preco_custo ?? $product->preco_compra ?? $vlCustoBase);
        }

        $extrasUnitarios = $this->lancamentoExtrasUnitariosDaLinha($row);

        $this->lancamentoPrecificacaoRowIndex = $index;
        $this->lancamentoModalItemIndex = $index;

        $snapshot = $row['precificacao_snapshot'] ?? null;
        if (is_array($snapshot) && $snapshot !== [] && isset($snapshot['niveis'])) {
            $this->precificacao = $snapshot;
            $this->resetPrecificacaoEnterGuard();
            // Mg% da grade e Margem da modal são o mesmo campo: alinha a modal à grade.
            $this->sincronizarMargemModalComGradeLancamento($index);
            $this->touchPrecificacao();
            $this->productPrecificacaoOpen = true;
            $this->dispatch('erp-precif-focus', id: 'precif-compra');
            $this->dispatchLancamentoPrecificacaoHtml();

            return;
        }

        $this->openProductPrecificacaoFromData([
            'codigo' => (string) ($product->codigo ?? ''),
            'codigo_barras' => (string) ($product->codigo_barras ?? ''),
            'referencia' => (string) ($product->referencia ?? ''),
            'descricao' => (string) ($product->descricao ?? $row['produto'] ?? ''),
            // Pr. Compra = custo da nota (sem extras); Frete/Seguro/Outras vêm do rateio.
            'preco_compra' => $vlCustoBase,
            'preco_custo' => $vlCusto,
            'frete_rs' => $extrasUnitarios['frete'],
            'seguro_rs' => $extrasUnitarios['seguro'],
            'outras_desp' => $extrasUnitarios['outras'],
            'pct_custos' => (float) ($product->pct_custos ?? 0),
            // Mg% da própria linha do lançamento (não o % antigo do cadastro).
            'pct_lucro' => BrDecimal::parse($row['margem_varejo'] ?? $product->pct_lucro ?? 0, 2),
            'comissao_pct' => BrDecimal::parse($product->comissao_pct ?? 0, 2),
            'preco_venda' => BrDecimal::parse($row['preco_venda'] ?? $product->preco_venda ?? 0, 2),
            'preco_atacado' => BrDecimal::parse($row['preco_atacado'] ?? $product->preco_atacado ?? 0, 2),
            'preco_especial' => BrDecimal::parse($row['preco_especial'] ?? $product->preco_especial ?? 0, 2),
        ]);
        $this->dispatchLancamentoPrecificacaoHtml();
    }

    /**
     * Abre a precificação sem remontar a grade do lançamento.
     */
    protected function dispatchLancamentoPrecificacaoHtml(): void
    {
        if (! $this->productPrecificacaoOpen) {
            return;
        }

        $this->skipRender();
        $this->dispatch(
            'erp-lanc-precif-html',
            html: $this->renderLancamentoPrecificacaoModalHtml(),
        );
    }

    protected function renderLancamentoPrecificacaoModalHtml(): string
    {
        $extend = app(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::class);
        $extend->startLivewireRendering($this);

        try {
            return view('filament.components.erp.produtos.form.precificacao-modal')->render();
        } finally {
            $extend->endLivewireRendering();
        }
    }

    /**
     * Frete / Seguro / Outras (unitário) da linha, a partir do rateio dos totais do lançamento.
     *
     * @param  array<string, mixed>  $row
     * @return array{frete: float, seguro: float, outras: float}
     */
    protected function lancamentoExtrasUnitariosDaLinha(array $row): array
    {
        $empty = ['frete' => 0.0, 'seguro' => 0.0, 'outras' => 0.0];
        $qtd = (float) ($row['qtd_num'] ?? 0);
        $totalLinha = (float) ($row['total_num'] ?? 0);
        $baseCusto = isset($row['vl_custo_base'])
            ? (float) $row['vl_custo_base']
            : BrDecimal::parse($row['vl_custo'] ?? 0, 4);
        $custoAtual = BrDecimal::parse($row['vl_custo'] ?? 0, 4);

        $freteTotal = BrDecimal::parse($this->lancamentoModalTotais['frete'] ?? 0, 2);
        $seguroTotal = BrDecimal::parse($this->lancamentoModalTotais['seguro'] ?? 0, 2);
        $outrasTotal = BrDecimal::parse($this->lancamentoModalTotais['outras'] ?? 0, 2);
        $extrasTotal = round($freteTotal + $seguroTotal + $outrasTotal, 2);

        if ($extrasTotal <= 0 || $qtd <= 0) {
            return $empty;
        }

        // Preferência: diferença já rateada no V. Custo (bate com a grade).
        $extrasUnit = max(0.0, round($custoAtual - $baseCusto, 4));
        if ($extrasUnit <= 0) {
            $baseSum = 0.0;
            foreach ($this->lancamentoModalRows as $r) {
                $baseSum += (float) ($r['total_num'] ?? 0);
            }
            if ($baseSum <= 0) {
                return $empty;
            }
            $extrasUnit = round(($extrasTotal * ($totalLinha / $baseSum)) / $qtd, 4);
        }

        $freteUnit = round($extrasUnit * ($freteTotal / $extrasTotal), 2);
        $seguroUnit = round($extrasUnit * ($seguroTotal / $extrasTotal), 2);
        $outrasUnit = round($extrasUnit - $freteUnit - $seguroUnit, 2);

        return [
            'frete' => max(0.0, $freteUnit),
            'seguro' => max(0.0, $seguroUnit),
            'outras' => max(0.0, $outrasUnit),
        ];
    }

    public function aplicarProductPrecificacao(): void
    {
        if ($this->lancamentoPrecificacaoRowIndex === null
            || ! isset($this->lancamentoModalRows[$this->lancamentoPrecificacaoRowIndex])) {
            Notification::make()
                ->title('Não foi possível aplicar a precificação.')
                ->body('Abra a precificação pela linha do lançamento e tente novamente.')
                ->danger()
                ->send();

            return;
        }

        // Alinha praticado/sugerido à margem digitada (mesmo sem Enter/blur antes do Aplicar).
        foreach (['varejo', 'atacado', 'especial'] as $nivel) {
            $this->recalcularNivelPrecificacao($nivel, 'margem');
        }

        // Lançamento: não recalcular custo pelas linhas % da modal (muitas vezes 0
        // enquanto a margem/praticado já estão preenchidos) — isso zerava o Aplicar.
        $before = $this->snapshotLancamentoGridValues();
        $this->applyPrecificacaoToHost();
        $this->closeProductPrecificacao();
        $this->dispatchLancamentoGridPatch($before, false);

        Notification::make()
            ->title('Precificação aplicada.')
            ->body($this->precificacaoAplicadaBody())
            ->success()
            ->send();

        $this->handlePrecificacaoReplicaAposAplicar();
    }

    protected function applyPrecificacaoToHost(): void
    {
        $index = $this->lancamentoPrecificacaoRowIndex;
        if ($index === null || ! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $custo = BrDecimal::parse($this->precificacao['preco_custo'] ?? 0, 2);
        $margemVarejo = BrDecimal::parse($this->precificacao['niveis']['varejo']['margem'] ?? 0, 2);
        $varejo = BrDecimal::parse($this->precificacao['niveis']['varejo']['praticado'] ?? 0, 2);
        $atacado = BrDecimal::parse($this->precificacao['niveis']['atacado']['praticado'] ?? 0, 2);
        $especial = BrDecimal::parse($this->precificacao['niveis']['especial']['praticado'] ?? 0, 2);

        // Se o praticado não sincronizou no Livewire, monta a partir da margem + custo.
        if ($varejo <= 0 && $margemVarejo > 0 && $custo > 0) {
            $varejo = round($custo * (1 + ($margemVarejo / 100)), 2);
        }

        $this->lancamentoSuppressRowSync = true;

        try {
            // Snapshot da formação completa (frete/comissao/margem da modal) para reabrir igual.
            $this->lancamentoModalRows[$index]['precificacao_snapshot'] = json_decode(
                json_encode($this->precificacao),
                true
            ) ?? [];

            if ($custo > 0) {
                $this->lancamentoModalRows[$index]['vl_custo'] = number_format($custo, 2, ',', '.');
            }

            $this->lancamentoModalRows[$index]['preco_venda'] = number_format(max(0, $varejo), 2, ',', '.');
            $this->lancamentoModalRows[$index]['preco_venda_base'] = number_format(max(0, $varejo), 2, '.', '');
            $this->lancamentoModalRows[$index]['preco_atacado'] = number_format(max(0, $atacado), 2, ',', '.');
            $this->lancamentoModalRows[$index]['preco_especial'] = number_format(max(0, $especial), 2, ',', '.');

            // Mg% da grade = mesmas % gravadas na precificação (varejo/atacado/especial).
            $margemAtacado = BrDecimal::parse($this->precificacao['niveis']['atacado']['margem'] ?? 0, 2);
            $margemEspecial = BrDecimal::parse($this->precificacao['niveis']['especial']['margem'] ?? 0, 2);
            $this->lancamentoModalRows[$index]['margem_varejo'] = number_format(max(0, $margemVarejo), 2, ',', '.');
            $this->lancamentoModalRows[$index]['margem_atacado'] = number_format(max(0, $margemAtacado), 2, ',', '.');
            $this->lancamentoModalRows[$index]['margem_especial'] = number_format(max(0, $margemEspecial), 2, ',', '.');
        } finally {
            $this->lancamentoSuppressRowSync = false;
        }

        $this->lancamentoGridRevision++;
        $this->refreshLancamentoMargemFromRows();
        $this->lancamentoPrecificacaoRowIndex = null;
        $this->dispatch('erp-masks-refresh');
        $this->autosaveLancamentoDraft();
    }

    /**
     * Copia Mg% da grade para a Margem da modal e recalcula os níveis (mesmo campo).
     */
    protected function sincronizarMargemModalComGradeLancamento(int $index): void
    {
        if (! isset($this->lancamentoModalRows[$index], $this->precificacao['niveis'])) {
            return;
        }

        $mapa = [
            'varejo' => 'margem_varejo',
            'atacado' => 'margem_atacado',
            'especial' => 'margem_especial',
        ];

        foreach ($mapa as $nivel => $campoGrade) {
            if (! isset($this->precificacao['niveis'][$nivel])) {
                continue;
            }

            $margemGrade = BrDecimal::parse($this->lancamentoModalRows[$index][$campoGrade] ?? 0, 2);
            $this->precificacao['niveis'][$nivel]['margem'] = $this->formatBrDecimal($margemGrade, 2);
            $this->recalcularNivelPrecificacao($nivel, 'margem');
        }
    }

    protected function precificacaoAplicadaBody(): string
    {
        return 'Preços atualizados no lançamento. Finalize a compra para gravar no cadastro.';
    }

    protected function handlePrecificacaoReplicaAposAplicar(): void
    {
        // Lançamento não replica preços entre empresas.
    }

    public function closeProductPrecificacao(): void
    {
        $this->productPrecificacaoOpen = false;
        $this->precificacao = [];
        $this->lancamentoPrecificacaoRowIndex = null;
        $this->resetPrecificacaoEnterGuard();
        $this->dispatch('erp-precif-reset');

        if (! $this->lancamentoModalOpen) {
            return;
        }

        $this->skipRender();
        $this->dispatch('erp-lanc-precif-close');
    }

    protected function formatBrDecimal(mixed $value, int $decimals = 2): string
    {
        if ($value === null || $value === '') {
            return $decimals > 0 ? '0,'.str_repeat('0', $decimals) : '0';
        }

        $number = is_numeric($value) && ! is_string($value)
            ? (float) $value
            : BrDecimal::parse($value, $decimals);

        return number_format($number, $decimals, ',', '.');
    }

    /** Margem % = (preço ÷ vL.custo × 100) − 100 */
    public function lancamentoMargemPctLabel(mixed $preco, mixed $vlCusto): string
    {
        $custo = BrDecimal::parse($vlCusto ?? 0, 4);
        $valor = BrDecimal::parse($preco ?? 0, 2);

        if ($custo <= 0 || $valor <= 0) {
            return '0,00';
        }

        return number_format(round((($valor * 100) / $custo) - 100, 2), 2, ',', '.');
    }

    public function recalcularVlCustoLancamentoItem(int $index): void
    {
        if ($this->lancamentoSkipQtdBlur) {
            $this->lancamentoSkipQtdBlur = false;

            return;
        }

        $this->commitQtdAndGoNext(
            $index,
            (string) ($this->lancamentoModalRows[$index]['qtd'] ?? '0')
        );
    }

    /**
     * Enter na grade (via wire:keydown.enter) — grava e não remonta (foco no JS).
     */
    public function lancamentoGridEnter(int $index, string $col, string $value): void
    {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            return;
        }

        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $next = $this->proximoCampoLancamento($col, $index);

        if ($col === 'produto') {
            $this->commitLancamentoDescricao($index, $value);
        } elseif ($col === 'qtd') {
            $this->commitQtdAndGoNext($index, $value);
        } else {
            $this->commitLancamentoPrecoAndGoNext(
                $index,
                $col,
                $value,
                $next['col'] ?? $col,
                $next['index'] ?? $index,
            );
        }
    }

    /**
     * @return array{col: string, index: int}|null
     */
    protected function proximoCampoLancamento(string $col, int $rowIndex): ?array
    {
        $last = count($this->lancamentoModalRows) - 1;
        $existe = fn (int $i): bool => $i >= 0 && $i <= $last;

        return match ($col) {
            'produto' => ['col' => 'qtd', 'index' => $rowIndex],
            'qtd' => ['col' => 'mg_venda', 'index' => $rowIndex],
            'mg_venda' => ['col' => 'venda', 'index' => $rowIndex],
            'venda' => $existe($rowIndex + 1)
                ? ['col' => 'mg_venda', 'index' => $rowIndex + 1]
                : $this->proximoGrupoAposVenda($last),
            'mg_atacado' => ['col' => 'atacado', 'index' => $rowIndex],
            'atacado' => $existe($rowIndex + 1)
                ? ['col' => 'mg_atacado', 'index' => $rowIndex + 1]
                : $this->proximoGrupoAposAtacado($last),
            'mg_especial' => ['col' => 'especial', 'index' => $rowIndex],
            'especial' => $existe($rowIndex + 1)
                ? ['col' => 'mg_especial', 'index' => $rowIndex + 1]
                : null,
            default => null,
        };
    }

    /**
     * @return array{col: string, index: int}|null
     */
    protected function proximoGrupoAposVenda(int $last): ?array
    {
        if ($last < 0) {
            return null;
        }

        if (! $this->lancamentoGridColAtacadoOculta) {
            return ['col' => 'mg_atacado', 'index' => 0];
        }

        return $this->proximoGrupoAposAtacado($last);
    }

    /**
     * @return array{col: string, index: int}|null
     */
    protected function proximoGrupoAposAtacado(int $last): ?array
    {
        if ($last < 0 || $this->lancamentoGridColEspecialOculta) {
            return null;
        }

        return ['col' => 'mg_especial', 'index' => 0];
    }

    public function podeEditarDescricaoProdutoLancamento(): bool
    {
        return $this->erpCan('produtos.update');
    }

    /**
     * Grava a descrição só na grade/rascunho. O cadastro muda apenas no Finalizar.
     */
    public function commitLancamentoDescricao(int $index, string $value): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            return;
        }

        if (! $this->podeEditarDescricaoProdutoLancamento()) {
            $this->skipRender();

            return;
        }

        $anterior = trim((string) ($this->lancamentoModalRows[$index]['produto'] ?? ''));
        $descricao = $this->normalizarDescricaoProdutoLancamento($value);

        if ($descricao === '') {
            Notification::make()
                ->title('Descrição obrigatória')
                ->body('A descrição do produto não pode ficar vazia.')
                ->warning()
                ->send();
            $this->dispatchLancamentoDescricaoPatch();
            $this->skipRender();

            return;
        }

        if (mb_strlen($descricao) > FinalizarCompraLancamentoService::DESCRICAO_MAX) {
            Notification::make()
                ->title('Descrição longa demais')
                ->body('A descrição do produto deve ter no máximo '.FinalizarCompraLancamentoService::DESCRICAO_MAX.' caracteres.')
                ->warning()
                ->send();
            $this->dispatchLancamentoDescricaoPatch();
            $this->skipRender();

            return;
        }

        $productId = (int) ($this->lancamentoModalRows[$index]['product_id'] ?? 0);
        if ($productId <= 0) {
            $this->skipRender();

            return;
        }

        if ($descricao === $anterior) {
            $this->aplicarDescricaoProdutoNasLinhas($productId, $descricao);
            $this->skipRender();

            return;
        }

        $before = $this->snapshotLancamentoGridValues();
        $this->aplicarDescricaoProdutoNasLinhas($productId, $descricao);
        $this->lancamentoModalItemIndex = $index;
        $this->dispatchLancamentoGridPatch($before, false);
        $this->autosaveLancamentoDraft();
        $this->skipRender();
    }

    /**
     * Enter/blur em Qtd.Compra: formata 0,000 e recalcula V. Custo = Preço ÷ Qtd (+ frete).
     * Não mexe em preços de venda — só quantidade, custo e Mg% derivada.
     */
    public function commitQtdAndGoNext(int $index, string $qtd): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            return;
        }

        // Evita commit duplo no mesmo request (vários listeners de Enter).
        if ($this->lancamentoQtdCommitting) {
            return;
        }
        $this->lancamentoQtdCommitting = true;

        $this->lancamentoSkipQtdBlur = true;
        $before = $this->snapshotLancamentoGridValues();
        $this->lancamentoModalRows[$index]['qtd'] = $qtd;
        $this->aplicarRecalculoVlCustoItem($index);
        $this->aplicarRateioExtrasNoVlCusto();
        $this->sincronizarTotalRomaneio();
        $this->lancamentoModalItemIndex = $index;
        $this->refreshLancamentoMargemFromRows();
        $this->dispatchLancamentoGridPatch($before, true);
        $this->autosaveLancamentoDraft();
        $this->skipRender();
    }

    /**
     * Enter em Varejo/Atacado/Especial ou Mg%: formata, sincroniza preço↔margem e foca o próximo.
     */
    public function commitLancamentoPrecoAndGoNext(
        int $index,
        string $col,
        string $value,
        string $nextCol,
        int $nextIndex,
    ): void {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            return;
        }

        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $this->lancamentoSkipPrecoBlur = true;

        $before = $this->snapshotLancamentoGridValues();

        if (str_starts_with($col, 'mg_')) {
            $nivel = match ($col) {
                'mg_venda' => 'varejo',
                'mg_atacado' => 'atacado',
                'mg_especial' => 'especial',
                default => null,
            };

            if ($nivel === null) {
                return;
            }

            $this->aplicarMargemPctNaLinha($index, $nivel, $value);
        } else {
            $campo = match ($col) {
                'venda' => 'preco_venda',
                'atacado' => 'preco_atacado',
                'especial' => 'preco_especial',
                default => null,
            };

            if ($campo === null) {
                return;
            }

            $parsed = BrDecimal::parse($value, 2);
            $formatted = number_format($parsed, 2, ',', '.');
            $this->lancamentoModalRows[$index][$campo] = $formatted;

            if ($col === 'venda') {
                $this->lancamentoModalRows[$index]['preco_venda_base'] = number_format($parsed, 2, '.', '');
            }

            $this->sincronizarMargemDaLinha($index, $col);

            if ($col === 'venda') {
                $this->reaplicarPrecoPelaMargemAtual($index, 'atacado', $parsed);
                $this->reaplicarPrecoPelaMargemAtual($index, 'especial', $parsed);
            }
        }

        $focusIndex = isset($this->lancamentoModalRows[$nextIndex]) ? $nextIndex : $index;
        $this->lancamentoModalItemIndex = $focusIndex;
        $this->refreshLancamentoMargemFromRows();
        $this->dispatchLancamentoGridPatch($before, false);
        $this->autosaveLancamentoDraft();
        // Sem remount: o JS já atualizou o DOM e o foco — evita travada no Enter
        $this->skipRender();
    }

    public function updatedLancamentoModalRows(mixed $value, ?string $key = null): void
    {
        if ($key === null || $this->lancamentoSuppressRowSync) {
            return;
        }

        if (preg_match('/^(\d+)\.(margem_varejo|margem_atacado|margem_especial)$/', $key, $matches)) {
            $index = (int) $matches[1];
            $field = $matches[2];

            if (! isset($this->lancamentoModalRows[$index])) {
                return;
            }

            if ($this->lancamentoSkipPrecoBlur) {
                $this->lancamentoSkipPrecoBlur = false;
                $this->skipRender();

                return;
            }

            $nivel = match ($field) {
                'margem_varejo' => 'varejo',
                'margem_atacado' => 'atacado',
                'margem_especial' => 'especial',
                default => null,
            };

            if ($nivel === null) {
                return;
            }

            $this->aplicarMargemPctNaLinha($index, $nivel, (string) $value);
            $this->lancamentoModalItemIndex = $index;
            $this->refreshLancamentoMargemFromRows();
            $this->dispatch('erp-masks-refresh');
            $this->autosaveLancamentoDraft();

            return;
        }

        if (! preg_match('/^(\d+)\.(preco_venda|preco_atacado|preco_especial)$/', $key, $matches)) {
            return;
        }

        $index = (int) $matches[1];
        $field = $matches[2];

        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        if ($this->lancamentoSkipPrecoBlur) {
            $this->lancamentoSkipPrecoBlur = false;
            $this->skipRender();

            return;
        }

        $parsed = BrDecimal::parse($value, 2);
        $formatted = number_format($parsed, 2, ',', '.');
        $this->lancamentoModalRows[$index][$field] = $formatted;

        if ($field === 'preco_venda') {
            $this->lancamentoModalRows[$index]['preco_venda_base'] = number_format($parsed, 2, '.', '');
            $this->sincronizarMargemDaLinha($index, 'venda');
            $this->reaplicarPrecoPelaMargemAtual($index, 'atacado', $parsed);
            $this->reaplicarPrecoPelaMargemAtual($index, 'especial', $parsed);
        } else {
            $col = match ($field) {
                'preco_atacado' => 'atacado',
                'preco_especial' => 'especial',
                default => null,
            };

            if ($col !== null) {
                $this->sincronizarMargemDaLinha($index, $col);
            }
        }

        $this->lancamentoModalItemIndex = $index;
        $this->refreshLancamentoMargemFromRows();
        $this->dispatch('erp-masks-refresh');
        $this->autosaveLancamentoDraft();
    }
    protected function aplicarMargemPctNaLinha(int $index, string $nivel, string $pctRaw): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $campoPreco = match ($nivel) {
            'varejo' => 'preco_venda',
            'atacado' => 'preco_atacado',
            'especial' => 'preco_especial',
            default => null,
        };
        $campoMargem = match ($nivel) {
            'varejo' => 'margem_varejo',
            'atacado' => 'margem_atacado',
            'especial' => 'margem_especial',
            default => null,
        };

        if ($campoPreco === null || $campoMargem === null) {
            return;
        }

        $pct = BrDecimal::parse($pctRaw, 2);
        $base = $this->basePrecoMargemLinha($index, $nivel);
        $preco = round($base * (1 + ($pct / 100)), 2);

        $this->lancamentoModalRows[$index][$campoMargem] = number_format($pct, 2, ',', '.');
        $this->lancamentoModalRows[$index][$campoPreco] = number_format($preco, 2, ',', '.');

        if ($nivel === 'varejo') {
            $this->lancamentoModalRows[$index]['preco_venda_base'] = number_format($preco, 2, '.', '');
            $this->reaplicarPrecoPelaMargemAtual($index, 'atacado', $preco);
            $this->reaplicarPrecoPelaMargemAtual($index, 'especial', $preco);
        }
    }

    /**
     * Mantém a Mg% já aplicada e recalcula o preço sobre o varejo novo.
     * Preço ainda zerado permanece zerado.
     */
    protected function reaplicarPrecoPelaMargemAtual(int $index, string $nivel, float $varejo): void
    {
        if (! isset($this->lancamentoModalRows[$index]) || $varejo <= 0) {
            return;
        }

        $campoPreco = $nivel === 'atacado' ? 'preco_atacado' : 'preco_especial';
        $campoMargem = $nivel === 'atacado' ? 'margem_atacado' : 'margem_especial';
        $atual = BrDecimal::parse($this->lancamentoModalRows[$index][$campoPreco] ?? 0, 2);

        if ($atual <= 0) {
            return;
        }

        $pct = BrDecimal::parse($this->lancamentoModalRows[$index][$campoMargem] ?? 0, 2);
        $novo = round($varejo * (1 + ($pct / 100)), 2);
        $this->lancamentoModalRows[$index][$campoPreco] = number_format($novo, 2, ',', '.');
    }

    /** Base da margem: Varejo = V. Custo; Atacado/Especial = Varejo (nunca custo). */
    protected function basePrecoMargemLinha(int $index, string $nivel): float
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return 0.0;
        }

        if ($nivel === 'varejo') {
            return BrDecimal::parse($this->lancamentoModalRows[$index]['vl_custo'] ?? 0, 4);
        }

        return BrDecimal::parse($this->lancamentoModalRows[$index]['preco_venda'] ?? 0, 2);
    }

    /** Atualiza Mg% a partir do preço da coluna. */
    protected function sincronizarMargemDaLinha(int $index, string $col): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        match ($col) {
            'venda' => $this->lancamentoModalRows[$index]['margem_varejo'] = $this->lancamentoMargemPctLabel(
                $this->lancamentoModalRows[$index]['preco_venda'] ?? 0,
                $this->lancamentoModalRows[$index]['vl_custo'] ?? 0,
            ),
            'atacado' => $this->lancamentoModalRows[$index]['margem_atacado'] = $this->lancamentoMargemPctLabel(
                $this->lancamentoModalRows[$index]['preco_atacado'] ?? 0,
                $this->lancamentoModalRows[$index]['preco_venda'] ?? 0,
            ),
            'especial' => $this->lancamentoModalRows[$index]['margem_especial'] = $this->lancamentoMargemPctLabel(
                $this->lancamentoModalRows[$index]['preco_especial'] ?? 0,
                $this->lancamentoModalRows[$index]['preco_venda'] ?? 0,
            ),
            default => null,
        };
    }

    protected function sincronizarTodasMargensDaLinha(int $index): void
    {
        $this->sincronizarMargemDaLinha($index, 'venda');
        $this->sincronizarMargemDaLinha($index, 'atacado');
        $this->sincronizarMargemDaLinha($index, 'especial');
    }

    protected function aplicarRecalculoVlCustoItem(int $index): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $qtd = BrDecimal::parse($this->lancamentoModalRows[$index]['qtd'] ?? 0, 3);
        if ($qtd < 0) {
            $qtd = 0.0;
        }

        $valorCheio = BrDecimal::parse($this->lancamentoModalRows[$index]['preco'] ?? 0, 4);
        $vlCustoBase = $qtd > 0 ? round($valorCheio / $qtd, 4) : 0.0;

        $this->lancamentoModalRows[$index]['qtd'] = number_format($qtd, 3, ',', '.');
        $this->lancamentoModalRows[$index]['qtd_num'] = number_format($qtd, 3, '.', '');
        $this->lancamentoModalRows[$index]['vl_custo_base'] = number_format($vlCustoBase, 4, '.', '');
        $this->lancamentoModalRows[$index]['vl_custo'] = number_format($vlCustoBase, 2, ',', '.');
        $this->lancamentoModalRows[$index]['total_num'] = number_format($valorCheio, 2, '.', '');
        $this->sincronizarTodasMargensDaLinha($index);
    }

    public function closeCompraLancamento(): void
    {
        // Autosave silencioso — evita toast duplicado ao fechar e reabrir.
        $this->persistLancamentoDraft(notify: false);

        $this->lancamentoModalOpen = false;
        $this->lancamentoModalCompraId = null;
        $this->lancamentoDanfeNotaId = null;
        $this->lancamentoRomaneio = false;
        $this->lancamentoRomaneioFornecedorBusca = '';
        $this->lancamentoRomaneioFornecedores = [];
        $this->lancamentoRomaneioFornecedorSelecionado = 0;
        $this->lancamentoRomaneioFornecedorConfirmado = false;
        $this->lancamentoRomaneioProdutoBusca = '';
        $this->lancamentoRomaneioProdutos = [];
        $this->lancamentoModalStatus = '';
        $this->lancamentoModalHeader = [];
        $this->lancamentoModalRows = [];
        $this->lancamentoModalValorCompra = '0,00';
        $this->lancamentoModalValorMargemVarejo = '0,00';
        $this->lancamentoModalValorVarejo = '0,00';
        $this->lancamentoModalValorMargemAtacado = '0,00';
        $this->lancamentoModalValorAtacado = '0,00';
        $this->lancamentoModalValorMargemEspecial = '0,00';
        $this->lancamentoModalValorEspecial = '0,00';
        $this->lancamentoModalTotais = [];
        $this->lancamentoMargemEscopo = 'item';
        $this->lancamentoMargemPercentVarejo = '0,00';
        $this->lancamentoMargemPercentAtacado = '0,00';
        $this->lancamentoMargemPercentEspecial = '0,00';
        $this->lancamentoParamAjustaPreco = true;
        $this->lancamentoParamGerarFinanceiro = true;
        $this->lancamentoParamGeraEstoque = true;
        $this->lancamentoModalItemIndex = 0;
        $this->lancamentoFinalizando = false;
        $this->lancamentoSkipQtdBlur = false;
        $this->lancamentoSkipTotaisBlur = false;
        $this->lancamentoSkipPrecoBlur = false;
        $this->productPrecificacaoOpen = false;
        $this->precificacao = [];
        $this->lancamentoPrecificacaoRowIndex = null;
        $this->lancamentoFinalizarConfirmOpen = false;
        $this->lancamentoParcelasOpen = false;
        $this->lancamentoParcelasRows = [];
        $this->lancamentoParcelasSelectedIndex = null;
        $this->lancamentoParcelasSubtotal = '0,00';
        $this->lancamentoParcelasEntrada = '0,00';
        $this->lancamentoParcelasTotal = '0,00';
        $this->lancamentoParcelasQtd = '1';
        $this->lancamentoParcelasIntervalo = '30';
        $this->lancamentoParcelasErroIndex = null;
        $this->lancamentoParcelasErroCampo = '';
    }

    /**
     * Grava rascunho do lançamento (grade/totais/params). Não dá entrada nem atualiza cadastro.
     */
    public function persistLancamentoDraft(bool $notify = false): bool
    {
        if (! $this->canPersistLancamentoDraft()) {
            return false;
        }

        $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);

        if (! $compra || $compra->status !== Compra::STATUS_ABERTA) {
            return false;
        }

        $service = new CompraLancamentoDraftService();
        $payload = $service->buildPayload(
            $this->lancamentoModalRows,
            $this->lancamentoModalTotais,
            [
                'ajusta_preco' => $this->lancamentoParamAjustaPreco,
                'gerar_financeiro' => $this->lancamentoParamGerarFinanceiro,
                'gera_estoque' => $this->lancamentoParamGeraEstoque,
                'margem_escopo' => $this->lancamentoMargemEscopo,
                'margem_percent_varejo' => $this->lancamentoMargemPercentVarejo,
                'margem_percent_atacado' => $this->lancamentoMargemPercentAtacado,
                'margem_percent_especial' => $this->lancamentoMargemPercentEspecial,
                'item_index' => $this->lancamentoModalItemIndex,
            ],
        );

        try {
            $service->save($compra, $payload);
        } catch (\Throwable $e) {
            report($e);

            if ($notify) {
                Notification::make()
                    ->title('Não foi possível salvar o rascunho')
                    ->body($e->getMessage())
                    ->danger()
                    ->send();
            }

            return false;
        }

        if ($notify) {
            Notification::make()
                ->title('Rascunho salvo')
                ->body('Ao reabrir esta compra, a grade retoma de onde parou. Cadastro e estoque só atualizam ao Finalizar.')
                ->success()
                ->send();
        }

        return true;
    }

    protected function canPersistLancamentoDraft(): bool
    {
        return $this->lancamentoModalCompraId !== null
            && in_array($this->lancamentoModalStatus, ['ALTERANDO', 'ROMANEIO'], true)
            && $this->lancamentoModalRows !== [];
    }

    /**
     * Autosave silencioso após edições relevantes (queda de energia / fechar sem querer).
     */
    protected function autosaveLancamentoDraft(): void
    {
        $this->persistLancamentoDraft(notify: false);
    }

    protected function restoreLancamentoDraftIfAny(Compra $compra): void
    {
        if ($compra->status !== Compra::STATUS_ABERTA) {
            return;
        }

        $service = new CompraLancamentoDraftService();
        $draft = $service->read($compra);

        if ($draft === null) {
            return;
        }

        if (! $service->isCompatible($compra, $draft)) {
            $service->clear($compra);

            Notification::make()
                ->title('Rascunho ignorado')
                ->body('Os itens da compra mudaram desde a última gravação. A grade foi recarregada do XML/cadastro.')
                ->warning()
                ->send();

            return;
        }

        $estadoAtual = [
            'rows' => $this->lancamentoModalRows,
            'totais' => $this->lancamentoModalTotais,
            'params' => [
                'ajusta_preco' => $this->lancamentoParamAjustaPreco,
                'gerar_financeiro' => $this->lancamentoParamGerarFinanceiro,
                'gera_estoque' => $this->lancamentoParamGeraEstoque,
            ],
            'margem' => [
                'escopo' => $this->lancamentoMargemEscopo,
                'percent_varejo' => $this->lancamentoMargemPercentVarejo,
                'percent_atacado' => $this->lancamentoMargemPercentAtacado,
                'percent_especial' => $this->lancamentoMargemPercentEspecial,
            ],
        ];

        if (! $this->lancamentoDraftDiffersFromEstado($draft, $estadoAtual)) {
            return;
        }

        $freshRows = array_values($estadoAtual['rows']);
        $draftRows = array_values($draft['rows']);
        $this->lancamentoModalRows = $this->sincronizarDescricoesProdutoLancamento(
            $this->hidratarCodigosExibicaoLancamento(
                $this->mergeLotesFrescosNoDraftRows($draftRows, $freshRows),
                $freshRows,
            ),
            $freshRows,
        );
        $totaisFrescos = $this->lancamentoModalTotais;
        $this->lancamentoModalTotais = is_array($draft['totais'] ?? null) ? $draft['totais'] : $this->lancamentoModalTotais;

        foreach (['frete_xml', 'seguro_xml', 'outras_xml', 'total_xml'] as $chaveXml) {
            if (array_key_exists($chaveXml, $totaisFrescos)) {
                $this->lancamentoModalTotais[$chaveXml] = $totaisFrescos[$chaveXml];
            }
        }

        if (array_key_exists('total_xml', $this->lancamentoModalTotais)) {
            $this->recalcularTotalLancamentoAposExtras();
        }

        $params = is_array($draft['params'] ?? null) ? $draft['params'] : [];
        $this->lancamentoParamAjustaPreco = (bool) ($params['ajusta_preco'] ?? true);
        $this->lancamentoParamGerarFinanceiro = (bool) ($params['gerar_financeiro'] ?? true);
        $this->lancamentoParamGeraEstoque = (bool) ($params['gera_estoque'] ?? true);

        $margem = is_array($draft['margem'] ?? null) ? $draft['margem'] : [];
        $this->lancamentoMargemEscopo = (string) ($margem['escopo'] ?? 'item');
        $this->lancamentoMargemPercentVarejo = (string) ($margem['percent_varejo'] ?? '0,00');
        $this->lancamentoMargemPercentAtacado = (string) ($margem['percent_atacado'] ?? '0,00');
        $this->lancamentoMargemPercentEspecial = (string) ($margem['percent_especial'] ?? '0,00');

        $itemIndex = (int) ($draft['item_index'] ?? 0);
        $this->lancamentoModalItemIndex = isset($this->lancamentoModalRows[$itemIndex]) ? $itemIndex : 0;
        $this->lancamentoGridEpoch++;
        $this->refreshLancamentoMargemFromRows();

        $savedLabel = $this->formatLancamentoDraftSavedLabel((string) ($draft['saved_at'] ?? ''));

        Notification::make()
            ->title('Precificação retomada')
            ->body($savedLabel !== ''
                ? 'Grade restaurada conforme a última gravação ('.$savedLabel.').'
                : 'Grade restaurada conforme a última gravação.')
            ->success()
            ->send();
    }

    protected function formatLancamentoDraftSavedLabel(string $savedAt): string
    {
        if ($savedAt === '') {
            return '';
        }

        try {
            return \App\Support\Erp\ErpTimezone::toLocal($savedAt)->format('d/m/Y \à\s H:i');
        } catch (\Throwable) {
            return $savedAt;
        }
    }

    /**
     * Se o rascunho não tem lotes na linha e a grade fresca (XML) tem, preserva os lotes frescos.
     *
     * @param  list<array<string, mixed>>  $draftRows
     * @param  list<array<string, mixed>>  $freshRows
     * @return list<array<string, mixed>>
     */
    protected function mergeLotesFrescosNoDraftRows(array $draftRows, array $freshRows): array
    {
        foreach ($draftRows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }

            if ((int) ($row['compra_item_id'] ?? 0) <= 0 && isset($freshRows[$i]['compra_item_id'])) {
                $draftRows[$i]['compra_item_id'] = $freshRows[$i]['compra_item_id'];
            }

            if ($this->lancamentoRowLotesTemConteudo($row['lotes'] ?? null)) {
                continue;
            }

            $fresh = $freshRows[$i] ?? null;
            if (! is_array($fresh) || ! $this->lancamentoRowLotesTemConteudo($fresh['lotes'] ?? null)) {
                continue;
            }

            $draftRows[$i]['lotes'] = $fresh['lotes'];
            if (! array_key_exists('controla_lote_validade', $draftRows[$i]) && array_key_exists('controla_lote_validade', $fresh)) {
                $draftRows[$i]['controla_lote_validade'] = $fresh['controla_lote_validade'];
            }
        }

        return $draftRows;
    }

    protected function normalizarDescricaoProdutoLancamento(string $value): string
    {
        $descricao = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return mb_strtoupper($descricao, 'UTF-8');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>|null  $freshRows
     * @return list<array<string, mixed>>
     */
    protected function sincronizarDescricoesProdutoLancamento(array $rows, ?array $freshRows = null): array
    {
        $freshByItem = [];

        foreach ($freshRows ?? [] as $fresh) {
            if (! is_array($fresh)) {
                continue;
            }

            $itemId = (int) ($fresh['compra_item_id'] ?? 0);
            if ($itemId > 0) {
                $freshByItem[$itemId] = $fresh;
            }
        }

        $porProduto = [];

        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }

            $descricao = $this->normalizarDescricaoProdutoLancamento((string) ($row['produto'] ?? ''));
            if ($descricao === '') {
                $itemId = (int) ($row['compra_item_id'] ?? 0);
                $fresh = $itemId > 0 ? ($freshByItem[$itemId] ?? null) : null;
                $descricao = $this->normalizarDescricaoProdutoLancamento((string) ($fresh['produto'] ?? ''));
            }

            $rows[$i]['produto'] = $descricao !== '' ? $descricao : (string) ($row['produto'] ?? '');

            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId > 0 && $descricao !== '') {
                $porProduto[$productId] = $descricao;
            }
        }

        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }

            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId > 0 && isset($porProduto[$productId])) {
                $rows[$i]['produto'] = $porProduto[$productId];
            }

            $itemId = (int) ($row['compra_item_id'] ?? 0);
            $fresh = $itemId > 0 ? ($freshByItem[$itemId] ?? null) : null;
            if (is_array($fresh) && array_key_exists('produto_origem', $fresh)) {
                $rows[$i]['produto_origem'] = (string) $fresh['produto_origem'];
            } elseif (! isset($rows[$i]['produto_origem']) || trim((string) $rows[$i]['produto_origem']) === '') {
                $rows[$i]['produto_origem'] = (string) ($rows[$i]['produto'] ?? '');
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function lancamentoDescricaoProdutoAlterada(array $row): bool
    {
        $atual = $this->normalizarDescricaoProdutoLancamento((string) ($row['produto'] ?? ''));
        $origem = $this->normalizarDescricaoProdutoLancamento((string) ($row['produto_origem'] ?? $atual));

        return $atual !== '' && $origem !== '' && $atual !== $origem;
    }

    protected function aplicarDescricaoProdutoNasLinhas(int $productId, string $descricao): void
    {
        foreach ($this->lancamentoModalRows as $i => $row) {
            if ((int) ($row['product_id'] ?? 0) !== $productId) {
                continue;
            }

            $this->lancamentoModalRows[$i]['produto'] = $descricao;
        }
    }

    protected function dispatchLancamentoDescricaoPatch(): void
    {
        $this->dispatchLancamentoGridPatch([], false);
    }

    protected function validarDescricoesLancamentoAntesDeFinalizar(): ?string
    {
        if (! $this->podeEditarDescricaoProdutoLancamento()) {
            return null;
        }

        foreach ($this->lancamentoModalRows as $row) {
            if ((int) ($row['product_id'] ?? 0) <= 0) {
                continue;
            }

            $descricao = $this->normalizarDescricaoProdutoLancamento((string) ($row['produto'] ?? ''));
            if ($descricao === '') {
                return 'A descrição do produto não pode ficar vazia.';
            }

            if (mb_strlen($descricao) > FinalizarCompraLancamentoService::DESCRICAO_MAX) {
                return 'A descrição do produto deve ter no máximo '.FinalizarCompraLancamentoService::DESCRICAO_MAX.' caracteres.';
            }
        }

        return null;
    }

    /**
     * Recoloca código/referência/barras do cadastro na grade. Não altera o produto.
     *
     * @param  list<array<string, mixed>>  $draftRows
     * @param  list<array<string, mixed>>  $freshRows
     * @return list<array<string, mixed>>
     */
    protected function hidratarCodigosExibicaoLancamento(array $draftRows, array $freshRows): array
    {
        $freshByItem = [];

        foreach ($freshRows as $fresh) {
            if (! is_array($fresh)) {
                continue;
            }

            $itemId = (int) ($fresh['compra_item_id'] ?? 0);
            if ($itemId > 0) {
                $freshByItem[$itemId] = $fresh;
            }
        }

        foreach ($draftRows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }

            $itemId = (int) ($row['compra_item_id'] ?? 0);
            $fresh = $itemId > 0 ? ($freshByItem[$itemId] ?? null) : ($freshRows[$i] ?? null);

            if (! is_array($fresh)) {
                continue;
            }

            foreach (['codigo', 'codigo_interno', 'codigo_barras', 'referencia', 'produto_origem'] as $campo) {
                if (array_key_exists($campo, $fresh)) {
                    $draftRows[$i][$campo] = $fresh[$campo];
                }
            }
        }

        return $draftRows;
    }

    protected function restaurarLancamentoGridCodigoPreferencias(): void
    {
        $prefs = CompraLancamentoGridCodigoPreferences::load();
        $this->lancamentoGridColCodigo = $prefs[CompraLancamentoGridCodigoPreferences::COL_CODIGO];
        $this->lancamentoGridColReferencia = $prefs[CompraLancamentoGridCodigoPreferences::COL_REFERENCIA];
        $this->lancamentoGridColCodigoOculta = (bool) $prefs[CompraLancamentoGridCodigoPreferences::HIDE_CODIGO];
        $this->lancamentoGridColReferenciaOculta = (bool) $prefs[CompraLancamentoGridCodigoPreferences::HIDE_REFERENCIA];
        $this->lancamentoGridColLotesOculta = (bool) $prefs[CompraLancamentoGridCodigoPreferences::HIDE_LOTES];
        $this->lancamentoGridColAtacadoOculta = (bool) $prefs[CompraLancamentoGridCodigoPreferences::HIDE_ATACADO];
        $this->lancamentoGridColEspecialOculta = (bool) $prefs[CompraLancamentoGridCodigoPreferences::HIDE_ESPECIAL];
    }

    public function salvarLancamentoGridColunaCodigo(string $coluna, string $modo): void
    {
        $coluna = $coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            ? CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            : CompraLancamentoGridCodigoPreferences::COL_CODIGO;

        if ($modo === CompraLancamentoGridCodigoPreferences::MODO_OCULTAR) {
            $this->ocultarLancamentoGridColuna($coluna);

            return;
        }

        $fallback = $coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            ? CompraLancamentoGridCodigoPreferences::MODO_REFERENCIA
            : CompraLancamentoGridCodigoPreferences::MODO_INTERNO;

        $modo = CompraLancamentoGridCodigoPreferences::normalizeModo($modo, $fallback);

        if ($coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA) {
            $this->lancamentoGridColReferencia = $modo;
            $this->lancamentoGridColReferenciaOculta = false;
        } else {
            $this->lancamentoGridColCodigo = $modo;
            $this->lancamentoGridColCodigoOculta = false;
        }

        $this->persistirLancamentoGridCodigoPreferencias();
        $this->skipRender();
    }

    public function ocultarLancamentoGridColuna(string $coluna): void
    {
        $this->definirLancamentoGridColunaOculta($coluna, true);
        $this->persistirLancamentoGridCodigoPreferencias();
        $this->skipRender();
    }

    public function restaurarLancamentoGridColuna(string $coluna): void
    {
        if ($coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            || $coluna === CompraLancamentoGridCodigoPreferences::COL_CODIGO
            || $coluna === CompraLancamentoGridCodigoPreferences::COL_LOTES
            || $coluna === CompraLancamentoGridCodigoPreferences::COL_ATACADO
            || $coluna === CompraLancamentoGridCodigoPreferences::COL_ESPECIAL
        ) {
            $this->definirLancamentoGridColunaOculta($coluna, false);
        } else {
            $this->lancamentoGridColCodigoOculta = false;
            $this->lancamentoGridColReferenciaOculta = false;
            $this->lancamentoGridColLotesOculta = false;
            $this->lancamentoGridColAtacadoOculta = false;
            $this->lancamentoGridColEspecialOculta = false;
        }

        $this->persistirLancamentoGridCodigoPreferencias();
        $this->skipRender();
    }

    public function alternarLancamentoGridColuna(string $coluna): void
    {
        $oculta = match ($coluna) {
            CompraLancamentoGridCodigoPreferences::COL_REFERENCIA => $this->lancamentoGridColReferenciaOculta,
            CompraLancamentoGridCodigoPreferences::COL_LOTES => $this->lancamentoGridColLotesOculta,
            CompraLancamentoGridCodigoPreferences::COL_ATACADO => $this->lancamentoGridColAtacadoOculta,
            CompraLancamentoGridCodigoPreferences::COL_ESPECIAL => $this->lancamentoGridColEspecialOculta,
            default => $this->lancamentoGridColCodigoOculta,
        };

        $this->definirLancamentoGridColunaOculta($coluna, ! $oculta);
        $this->persistirLancamentoGridCodigoPreferencias();
        $this->skipRender();
    }

    protected function definirLancamentoGridColunaOculta(string $coluna, bool $oculta): void
    {
        match ($coluna) {
            CompraLancamentoGridCodigoPreferences::COL_REFERENCIA => $this->lancamentoGridColReferenciaOculta = $oculta,
            CompraLancamentoGridCodigoPreferences::COL_LOTES => $this->lancamentoGridColLotesOculta = $oculta,
            CompraLancamentoGridCodigoPreferences::COL_ATACADO => $this->lancamentoGridColAtacadoOculta = $oculta,
            CompraLancamentoGridCodigoPreferences::COL_ESPECIAL => $this->lancamentoGridColEspecialOculta = $oculta,
            default => $this->lancamentoGridColCodigoOculta = $oculta,
        };
    }

    protected function persistirLancamentoGridCodigoPreferencias(): void
    {
        CompraLancamentoGridCodigoPreferences::save(
            $this->lancamentoGridColCodigo,
            $this->lancamentoGridColReferencia,
            $this->lancamentoGridColCodigoOculta,
            $this->lancamentoGridColReferenciaOculta,
            null,
            null,
            $this->lancamentoGridColLotesOculta,
            $this->lancamentoGridColAtacadoOculta,
            $this->lancamentoGridColEspecialOculta,
        );
    }

    public function lancamentoGridColunaTitulo(string $coluna): string
    {
        $modo = $coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            ? $this->lancamentoGridColReferencia
            : $this->lancamentoGridColCodigo;

        return CompraLancamentoGridCodigoPreferences::label($modo);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function lancamentoGridColunaValor(array $row, string $coluna): string
    {
        $modo = $coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            ? $this->lancamentoGridColReferencia
            : $this->lancamentoGridColCodigo;

        return CompraLancamentoGridCodigoPreferences::cellValue($row, $modo);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function lancamentoGridColunaTitleAttr(array $row, string $coluna): string
    {
        $modo = $coluna === CompraLancamentoGridCodigoPreferences::COL_REFERENCIA
            ? $this->lancamentoGridColReferencia
            : $this->lancamentoGridColCodigo;

        return CompraLancamentoGridCodigoPreferences::titleValue($row, $modo);
    }

    protected function lancamentoRowLotesTemConteudo(mixed $lotes): bool
    {
        if (! is_array($lotes) || $lotes === []) {
            return false;
        }

        foreach ($lotes as $lote) {
            if (! is_array($lote)) {
                continue;
            }

            if (trim((string) ($lote['lote'] ?? '')) !== '' || trim((string) ($lote['data_validade'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array{
     *     rows: list<array<string, mixed>>,
     *     totais: array<string, mixed>,
     *     params: array{ajusta_preco: bool, gerar_financeiro: bool, gera_estoque: bool},
     *     margem: array{escopo: string, percent_varejo: string, percent_atacado: string, percent_especial: string}
     * }  $estadoAtual
     */
    protected function lancamentoDraftDiffersFromEstado(array $draft, array $estadoAtual): bool
    {
        $draftRows = array_values($draft['rows'] ?? []);
        $currentRows = array_values($estadoAtual['rows'] ?? []);

        if (count($draftRows) !== count($currentRows)) {
            return true;
        }

        $rowKeys = [
            'preco_venda',
            'preco_atacado',
            'preco_especial',
            'margem_varejo',
            'margem_atacado',
            'margem_especial',
            'vl_custo',
            'qtd',
        ];

        foreach ($draftRows as $index => $draftRow) {
            $currentRow = $currentRows[$index] ?? [];

            if (trim((string) ($draftRow['produto'] ?? '')) !== trim((string) ($currentRow['produto'] ?? ''))) {
                return true;
            }

            foreach ($rowKeys as $key) {
                $draftValue = BrDecimal::parse($draftRow[$key] ?? 0, 4);
                $currentValue = BrDecimal::parse($currentRow[$key] ?? 0, 4);

                if (abs($draftValue - $currentValue) > 0.009) {
                    return true;
                }
            }
        }

        $totalKeys = ['frete', 'seguro', 'outras', 'total'];
        $draftTotais = is_array($draft['totais'] ?? null) ? $draft['totais'] : [];
        $currentTotais = $estadoAtual['totais'] ?? [];

        foreach ($totalKeys as $key) {
            $draftValue = BrDecimal::parse($draftTotais[$key] ?? 0, 2);
            $currentValue = BrDecimal::parse($currentTotais[$key] ?? 0, 2);

            if (abs($draftValue - $currentValue) > 0.009) {
                return true;
            }
        }

        $draftParams = is_array($draft['params'] ?? null) ? $draft['params'] : [];
        $currentParams = $estadoAtual['params'];

        foreach (['ajusta_preco', 'gerar_financeiro', 'gera_estoque'] as $flag) {
            if ((bool) ($draftParams[$flag] ?? false) !== (bool) ($currentParams[$flag] ?? false)) {
                return true;
            }
        }

        $draftMargem = is_array($draft['margem'] ?? null) ? $draft['margem'] : [];
        $currentMargem = $estadoAtual['margem'];

        if ((string) ($draftMargem['escopo'] ?? 'item') !== (string) ($currentMargem['escopo'] ?? 'item')) {
            return true;
        }

        foreach (['percent_varejo', 'percent_atacado', 'percent_especial'] as $key) {
            $draftValue = BrDecimal::parse($draftMargem[$key] ?? 0, 2);
            $currentValue = BrDecimal::parse($currentMargem[$key] ?? 0, 2);

            if (abs($draftValue - $currentValue) > 0.009) {
                return true;
            }
        }

        return false;
    }

    public function printCompraDanfe(): void
    {
        if (! $this->lancamentoModalCompraId) {
            Notification::make()
                ->title('Nenhuma compra selecionada.')
                ->warning()
                ->send();

            return;
        }

        $this->skipRender();
        $this->dispatch(
            'erp-compras-open-danfe',
            url: $this->urlDanfeLancamento(),
        );
    }

    public function urlDanfeLancamento(): string
    {
        if ($this->lancamentoDanfeNotaId) {
            return route('erp.reports.nota-fornecedor-danfe', ['nota' => $this->lancamentoDanfeNotaId]);
        }

        return route('erp.reports.compra-danfe', ['compra' => $this->lancamentoModalCompraId]);
    }

    /**
     * Localiza a nota com XML original, sem carregar o longText.
     */
    protected function resolveLancamentoDanfeNotaId(Compra $compra): ?int
    {
        $comXml = NotaFornecedor::query()
            ->select('id')
            ->whereNotNull('xml')
            ->where('xml', '!=', '');

        $porCompra = (clone $comXml)
            ->where('compra_id', $compra->id)
            ->orderByDesc('id')
            ->value('id');

        if ($porCompra) {
            return (int) $porCompra;
        }

        $chave = preg_replace('/\D/', '', (string) ($compra->chave_nfe ?? '')) ?? '';

        if ($chave === '') {
            return null;
        }

        $porChave = $comXml
            ->where('chave', $chave)
            ->orderByDesc('id')
            ->value('id');

        return $porChave ? (int) $porChave : null;
    }

    public function finalizarCompraLancamento(): void
    {
        if (! $this->lancamentoModalCompraId) {
            Notification::make()
                ->title('Nenhuma compra selecionada.')
                ->warning()
                ->send();

            return;
        }

        if ($this->lancamentoModalStatus === 'FECHADA') {
            Notification::make()
                ->title('Compra já finalizada')
                ->body('Esta compra já está fechada.')
                ->warning()
                ->send();

            return;
        }

        if ($this->lancamentoParamGeraEstoque) {
            $erroLotes = $this->validarLotesLancamentoAntesDeFinalizar();
            if ($erroLotes !== null) {
                Notification::make()
                    ->title('Lotes / validade')
                    ->body($erroLotes)
                    ->danger()
                    ->send();

                return;
            }
        }

        $erroDescricao = $this->validarDescricoesLancamentoAntesDeFinalizar();
        if ($erroDescricao !== null) {
            Notification::make()
                ->title('Descrição do produto')
                ->body($erroDescricao)
                ->danger()
                ->send();

            return;
        }
        if ($this->lancamentoModalStatus === 'CANCELADA') {
            Notification::make()
                ->title('Compra cancelada')
                ->body('Não é possível finalizar uma compra cancelada.')
                ->warning()
                ->send();

            return;
        }

        if ($this->lancamentoRomaneio) {
            if (! $this->lancamentoRomaneioFornecedorConfirmado) {
                Notification::make()
                    ->title('Informe o fornecedor do romaneio.')
                    ->warning()
                    ->send();

                return;
            }

            if ($this->lancamentoModalRows === []) {
                Notification::make()
                    ->title('Adicione ao menos um produto ao romaneio.')
                    ->warning()
                    ->send();

                return;
            }
        }

        $this->lancamentoFinalizarConfirmOpen = true;
        $this->skipRender();
        $this->dispatch('erp-compras-finalizar-confirm', open: true);
    }

    public function cancelarFinalizarCompraLancamento(): void
    {
        $this->lancamentoFinalizarConfirmOpen = false;
        $this->skipRender();
        $this->dispatch('erp-compras-finalizar-confirm', open: false);
    }

    public function confirmarFinalizarCompraLancamento(): void
    {
        $this->lancamentoFinalizarConfirmOpen = false;
        $this->dispatch('erp-compras-finalizar-confirm', open: false);

        // Clique repetido / Enter enfileirado após a compra já ter sido finalizada e fechada.
        if (! $this->lancamentoPodeConfirmarFinalizacao()) {
            return;
        }

        if ($this->lancamentoParamGerarFinanceiro) {
            $this->abrirLancamentoParcelasModal();

            return;
        }

        $this->executarFinalizarCompraLancamento(null);
    }

    protected function lancamentoPodeConfirmarFinalizacao(): bool
    {
        return ! $this->lancamentoFinalizando
            && $this->lancamentoModalOpen
            && $this->lancamentoModalCompraId
            && ! in_array(mb_strtoupper((string) $this->lancamentoModalStatus, 'UTF-8'), ['FECHADA', 'CANCELADA'], true);
    }

    protected function abrirLancamentoParcelasModal(): void
    {
        if (! $this->lancamentoParamGerarFinanceiro || ! $this->lancamentoPodeConfirmarFinalizacao()) {
            return;
        }

        $fromXml = $this->parcelasFinanceiroDoXmlCompra();
        $somaXml = 0.0;
        foreach ($fromXml as $row) {
            $somaXml += BrDecimal::parse($row['valor'] ?? 0, 2);
        }

        $subtotal = $this->resolverSubtotalLancamentoParcelas();
        if ($subtotal <= 0 && $somaXml > 0) {
            $subtotal = round($somaXml, 2);
        }

        $this->lancamentoParcelasSubtotal = number_format($subtotal, 2, ',', '.');
        $this->lancamentoParcelasEntrada = '0,00';
        $this->sincronizarBasesLancamentoParcelas();
        $this->lancamentoParcelasQtd = '1';
        $this->lancamentoParcelasIntervalo = '30';
        $this->lancamentoParcelasSelectedIndex = null;
        $this->lancamentoParcelasRows = [];
        $this->limparErroLancamentoParcela();

        if ($fromXml !== []) {
            $this->lancamentoParcelasRows = $fromXml;
            $this->lancamentoParcelasQtd = (string) count($fromXml);
            $this->lancamentoParcelasSelectedIndex = 0;
        } else {
            $this->gerarLancamentoParcelas();
        }

        $this->lancamentoParcelasOpen = true;
    }

    public function cancelarLancamentoParcelas(): void
    {
        $this->lancamentoParcelasOpen = false;
        $this->lancamentoParcelasRows = [];
        $this->lancamentoParcelasSelectedIndex = null;
        $this->limparErroLancamentoParcela();
    }

    public function updatedLancamentoParcelasSubtotal(): void
    {
        $this->sincronizarBasesLancamentoParcelas();
    }

    public function updatedLancamentoParcelasEntrada(): void
    {
        $this->sincronizarBasesLancamentoParcelas();
    }

    public function gerarLancamentoParcelas(?array $tela = null): void
    {
        $this->aplicarTelaParcelas($tela);
        $this->limparErroLancamentoParcela();
        $this->sincronizarBasesLancamentoParcelas();

        $entrada = BrDecimal::parse($this->lancamentoParcelasEntrada, 2);
        $financiado = BrDecimal::parse($this->lancamentoParcelasTotal, 2);

        $qtd = max(1, min(120, (int) preg_replace('/\D/', '', $this->lancamentoParcelasQtd) ?: 1));
        $intervalo = max(0, min(3650, (int) preg_replace('/\D/', '', $this->lancamentoParcelasIntervalo) ?: 0));
        $this->lancamentoParcelasQtd = (string) $qtd;
        $this->lancamentoParcelasIntervalo = (string) $intervalo;

        $formaDinheiroId = (string) ($this->formaPagamentoIdPorTipo('dinheiro') ?? '');
        $baseDate = now()->startOfDay();
        $rows = [];

        if ($entrada > 0) {
            $rows[] = [
                'documento' => 'ENTRADA',
                'vencimento' => $baseDate->format('d/m/Y'),
                'forma_pagamento_id' => $formaDinheiroId,
                'caixa_conta_id' => '',
                'valor' => number_format($entrada, 2, ',', '.'),
            ];
        }

        if ($financiado > 0) {
            $centavos = (int) round($financiado * 100);
            $base = $qtd > 0 ? intdiv($centavos, $qtd) : 0;
            $acumulado = 0;

            $partes = [];
            for ($i = 0; $i < $qtd; $i++) {
                if ($i === $qtd - 1) {
                    $parte = $centavos - $acumulado;
                } else {
                    $parte = $base;
                    $acumulado += $parte;
                }

                if ($parte <= 0) {
                    continue;
                }

                $partes[] = [
                    'centavos' => $parte,
                    'ordem' => $i,
                ];
            }

            $emitidas = count($partes);
            foreach ($partes as $n => $parte) {
                $i = $parte['ordem'];
                $venc = $intervalo === 0
                    ? $baseDate->copy()
                    : $baseDate->copy()->addDays($intervalo * ($i + 1));

                $rows[] = [
                    'documento' => ($n + 1).'/'.$emitidas,
                    'vencimento' => $venc->format('d/m/Y'),
                    'forma_pagamento_id' => '',
                    'caixa_conta_id' => '',
                    'valor' => number_format($parte['centavos'] / 100, 2, ',', '.'),
                ];
            }
        }

        $this->lancamentoParcelasRows = $rows;
        $this->lancamentoParcelasSelectedIndex = $rows !== [] ? 0 : null;
    }

    public function selectLancamentoParcela(int $index): void
    {
        if (! isset($this->lancamentoParcelasRows[$index])) {
            return;
        }

        $this->lancamentoParcelasSelectedIndex = $index;
    }

    public function excluirLancamentoParcelaSelecionada(?array $tela = null): void
    {
        $this->aplicarTelaParcelas($tela);
        $index = $this->lancamentoParcelasSelectedIndex;
        if ($index === null || ! isset($this->lancamentoParcelasRows[$index])) {
            return;
        }

        $rows = $this->lancamentoParcelasRows;
        array_splice($rows, $index, 1);
        $parcelasNormais = 0;
        foreach ($rows as $row) {
            if (mb_strtoupper(trim((string) ($row['documento'] ?? '')), 'UTF-8') !== 'ENTRADA') {
                $parcelasNormais++;
            }
        }
        $seq = 1;
        foreach ($rows as $i => $row) {
            if (mb_strtoupper(trim((string) ($row['documento'] ?? '')), 'UTF-8') === 'ENTRADA') {
                continue;
            }
            $rows[$i]['documento'] = $seq.'/'.max(1, $parcelasNormais);
            $seq++;
        }
        $this->lancamentoParcelasRows = $rows;
        $this->lancamentoParcelasQtd = (string) max(1, $parcelasNormais > 0 ? $parcelasNormais : count($rows));
        $this->lancamentoParcelasSelectedIndex = $rows !== []
            ? min($index, count($rows) - 1)
            : null;
    }

    public function updatedLancamentoParcelasRows(mixed $value, ?string $key = null): void
    {
        if (! is_string($key)) {
            return;
        }

        $parts = explode('.', $key);
        $index = (int) ($parts[0] ?? -1);
        if ($index < 0 || ! isset($this->lancamentoParcelasRows[$index])) {
            return;
        }

        if (str_ends_with($key, '.forma_pagamento_id')) {
            $formaId = (int) ($this->lancamentoParcelasRows[$index]['forma_pagamento_id'] ?? 0);
            if (! $this->lancamentoParcelaExigeSubcaixa($formaId)) {
                $this->lancamentoParcelasRows[$index]['caixa_conta_id'] = '';
            } elseif ((int) ($this->lancamentoParcelasRows[$index]['caixa_conta_id'] ?? 0) <= 0) {
                $padrao = $this->lancamentoParcelasCaixaPadraoId($formaId);
                if ($padrao) {
                    $this->lancamentoParcelasRows[$index]['caixa_conta_id'] = (string) $padrao;
                }
            }

            return;
        }

        if (str_ends_with($key, '.valor')) {
            $this->recalcularSaldoLancamentoParcelas($index);
        }
    }

    protected function recalcularSaldoLancamentoParcelas(int $alteradaIndex): void
    {
        $rows = $this->lancamentoParcelasRows;
        if (! isset($rows[$alteradaIndex]) || $this->lancamentoParcelaEhEntrada($rows[$alteradaIndex])) {
            return;
        }

        $indicesAjustaveis = [];
        foreach ($rows as $index => $row) {
            if (! $this->lancamentoParcelaEhEntrada($row)) {
                $indicesAjustaveis[] = $index;
            }
        }

        if (count($indicesAjustaveis) < 2) {
            return;
        }

        $indiceSaldo = $indicesAjustaveis[array_key_last($indicesAjustaveis)];
        if ($indiceSaldo === $alteradaIndex) {
            $indiceSaldo = $indicesAjustaveis[count($indicesAjustaveis) - 2];
        }

        $total = BrDecimal::parse($this->lancamentoParcelasTotal, 2);
        $valorAlterado = BrDecimal::parse($rows[$alteradaIndex]['valor'] ?? 0, 2);
        $rows[$alteradaIndex]['valor'] = number_format(max(0, $valorAlterado), 2, ',', '.');
        $somaSemSaldo = 0.0;

        foreach ($indicesAjustaveis as $index) {
            if ($index === $indiceSaldo) {
                continue;
            }

            $somaSemSaldo += BrDecimal::parse($rows[$index]['valor'] ?? 0, 2);
        }

        $saldo = round(max(0, $total - $somaSemSaldo), 2);
        $rows[$indiceSaldo]['valor'] = number_format($saldo, 2, ',', '.');
        $this->lancamentoParcelasRows = $rows;
    }

    public function concluirLancamentoParcelas(?array $tela = null): void
    {
        if (! $this->lancamentoParcelasOpen
            || ! $this->lancamentoParamGerarFinanceiro
            || ! $this->lancamentoPodeConfirmarFinalizacao()) {
            return;
        }

        $this->aplicarTelaParcelas($tela);
        $this->limparErroLancamentoParcela();
        $this->sincronizarBasesLancamentoParcelas();

        if ($this->lancamentoParcelasRows === []) {
            Notification::make()
                ->title('Gere as parcelas')
                ->body('Informe parcelas/intervalo e clique em Gerar, ou use as duplicatas do XML.')
                ->warning()
                ->send();

            return;
        }

        foreach ($this->lancamentoParcelasRows as $i => $row) {
            $linha = $this->rotuloLancamentoParcela($row, $i);
            $vencimento = trim((string) ($row['vencimento'] ?? ''));

            if (! $this->lancamentoParcelaVencimentoValido($vencimento)) {
                $this->recusarLancamentoParcela(
                    $i,
                    'vencimento',
                    'Vencimento obrigatório',
                    'Informe o vencimento da '.$linha.' no formato dd/mm/aaaa.',
                );

                return;
            }

            if (BrDecimal::parse($row['valor'] ?? 0, 2) <= 0) {
                $this->recusarLancamentoParcela(
                    $i,
                    'valor',
                    'Valor inválido',
                    'A '.$linha.' precisa ter valor maior que zero.',
                );

                return;
            }

            $formaId = (int) ($row['forma_pagamento_id'] ?? 0);

            if ($formaId <= 0) {
                $this->recusarLancamentoParcela(
                    $i,
                    'forma',
                    'Meio de pagamento obrigatório',
                    'Informe o meio de pagamento da '.$linha.'.',
                );

                return;
            }

            if ($this->lancamentoParcelaExigeSubcaixa($formaId) && (int) ($row['caixa_conta_id'] ?? 0) <= 0) {
                $this->recusarLancamentoParcela(
                    $i,
                    'caixa',
                    'Subcaixa obrigatória',
                    'Selecione o subcaixa de onde sai o dinheiro na '.$linha.'.',
                );

                return;
            }
        }

        $esperado = round(BrDecimal::parse($this->lancamentoParcelasTotal, 2), 2);
        $somaParcelado = round($this->somarParcelasLancamento(false), 2);

        if (abs($somaParcelado - $esperado) > 0.009) {
            $indice = $this->indiceUltimaParcelaLancamento();
            $this->recusarLancamentoParcela(
                $indice ?? 0,
                'valor',
                'Total das parcelas divergente',
                'A soma do saldo parcelado ('.number_format($somaParcelado, 2, ',', '.')
                    .') difere do Total ('.number_format($esperado, 2, ',', '.')
                    .'). Use Gerar para recalcular.',
            );

            return;
        }

        $entrada = round(BrDecimal::parse($this->lancamentoParcelasEntrada, 2), 2);
        $somaEntrada = round($this->somarParcelasLancamento(true), 2);

        if (abs($somaEntrada - $entrada) > 0.009) {
            $this->lancamentoParcelasErroIndex = null;
            $this->lancamentoParcelasErroCampo = 'entrada';

            Notification::make()
                ->title('Entrada divergente')
                ->body('A linha de entrada ('.number_format($somaEntrada, 2, ',', '.')
                    .') difere do campo Entrada ('.number_format($entrada, 2, ',', '.')
                    .'). Use Gerar para recalcular.')
                ->warning()
                ->send();

            $this->js(<<<'JS'
                requestAnimationFrame(() => {
                    const el = document.getElementById('erp-parcela-entrada');
                    if (!el) return;
                    el.removeAttribute('readonly');
                    el.focus();
                    el.select();
                });
            JS);

            return;
        }

        $parcelas = [];
        foreach ($this->lancamentoParcelasRows as $row) {
            $parcelas[] = [
                'documento' => (string) ($row['documento'] ?? ''),
                'vencimento' => (string) ($row['vencimento'] ?? ''),
                'valor' => (string) ($row['valor'] ?? '0'),
                'forma_pagamento_id' => (int) ($row['forma_pagamento_id'] ?? 0),
                'caixa_conta_id' => (int) ($row['caixa_conta_id'] ?? 0) ?: null,
            ];
        }

        $this->executarFinalizarCompraLancamento($parcelas);
    }

    public function lancamentoParcelasTotalParcelas(): string
    {
        return number_format(round($this->somarParcelasLancamento(false), 2), 2, ',', '.');
    }

    /**
     * Total da compra/NF-e. Não usa a soma das duplicatas como segunda base.
     */
    protected function resolverSubtotalLancamentoParcelas(): float
    {
        foreach (['total', 'total_xml'] as $chave) {
            $valor = BrDecimal::parse($this->lancamentoModalTotais[$chave] ?? 0, 2);
            if ($valor > 0) {
                return round($valor, 2);
            }
        }

        if ($this->lancamentoModalCompraId) {
            $totalCompra = (float) ($this->scopedCompraQuery()
                ->whereKey($this->lancamentoModalCompraId)
                ->value('total') ?? 0);
            if ($totalCompra > 0) {
                return round($totalCompra, 2);
            }
        }

        $somaItens = 0.0;
        foreach ($this->lancamentoModalRows as $row) {
            $somaItens += (float) ($row['total_num'] ?? 0);
        }
        if ($somaItens > 0) {
            return round($somaItens, 2);
        }

        return round(max(0, BrDecimal::parse($this->lancamentoModalTotais['subtotal'] ?? 0, 2)), 2);
    }

    protected function sincronizarBasesLancamentoParcelas(): void
    {
        $subtotal = round(max(0, BrDecimal::parse($this->lancamentoParcelasSubtotal, 2)), 2);
        $entrada = round(max(0, BrDecimal::parse($this->lancamentoParcelasEntrada, 2)), 2);
        if ($entrada > $subtotal) {
            $entrada = $subtotal;
        }

        $this->lancamentoParcelasSubtotal = number_format($subtotal, 2, ',', '.');
        $this->lancamentoParcelasEntrada = number_format($entrada, 2, ',', '.');
        $this->lancamentoParcelasTotal = number_format(round($subtotal - $entrada, 2), 2, ',', '.');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function lancamentoParcelaEhEntrada(array $row): bool
    {
        return mb_strtoupper(trim((string) ($row['documento'] ?? '')), 'UTF-8') === 'ENTRADA';
    }

    protected function somarParcelasLancamento(bool $somenteEntrada): float
    {
        $soma = 0.0;
        foreach ($this->lancamentoParcelasRows as $row) {
            $ehEntrada = $this->lancamentoParcelaEhEntrada($row);
            if ($somenteEntrada !== $ehEntrada) {
                continue;
            }

            $soma += BrDecimal::parse($row['valor'] ?? 0, 2);
        }

        return $soma;
    }

    protected function indiceUltimaParcelaLancamento(): ?int
    {
        $ultimo = null;
        foreach ($this->lancamentoParcelasRows as $index => $row) {
            if (! $this->lancamentoParcelaEhEntrada($row)) {
                $ultimo = $index;
            }
        }

        return $ultimo;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function rotuloLancamentoParcela(array $row, int $index): string
    {
        $documento = trim((string) ($row['documento'] ?? ''));

        return $documento !== ''
            ? 'linha '.($index + 1).' ('.$documento.')'
            : 'linha '.($index + 1);
    }

    protected function lancamentoParcelaVencimentoValido(string $valor): bool
    {
        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $valor) !== 1) {
            return false;
        }

        $data = \DateTime::createFromFormat('!d/m/Y', $valor);

        return $data instanceof \DateTime && $data->format('d/m/Y') === $valor;
    }

    protected function limparErroLancamentoParcela(): void
    {
        $this->lancamentoParcelasErroIndex = null;
        $this->lancamentoParcelasErroCampo = '';
    }

    protected function recusarLancamentoParcela(int $index, string $campo, string $titulo, string $mensagem): void
    {
        $this->lancamentoParcelasErroIndex = $index;
        $this->lancamentoParcelasErroCampo = $campo;
        $this->lancamentoParcelasSelectedIndex = $index;

        Notification::make()
            ->title($titulo)
            ->body($mensagem)
            ->warning()
            ->send();

        $campoJs = preg_replace('/[^a-z]/', '', $campo) ?: 'valor';

        $this->js(sprintf(
            "requestAnimationFrame(() => { const el = document.querySelector('[data-erp-parcela-index=\"%d\"][data-erp-parcela-field=\"%s\"]'); if (!el) return; el.removeAttribute('readonly'); el.focus(); if (typeof el.select === 'function') el.select(); })",
            $index,
            $campoJs,
        ));
    }

    #[Computed]
    public function lancamentoParcelasPodeConcluir(): bool
    {
        if ($this->lancamentoParcelasRows === []) {
            return false;
        }

        foreach ($this->lancamentoParcelasRows as $row) {
            $formaId = (int) ($row['forma_pagamento_id'] ?? 0);

            if ($formaId <= 0) {
                return false;
            }

            if ($this->lancamentoParcelaExigeSubcaixa($formaId)
                && (int) ($row['caixa_conta_id'] ?? 0) <= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{id: int, label: string, tipo: string|null}>
     */
    #[Computed]
    public function lancamentoParcelasFormasOptions(): array
    {
        return FormaPagamento::query()
            ->where('ativo', true)
            ->orderBy('codigo')
            ->orderBy('descricao')
            ->get(['id', 'codigo', 'descricao', 'tipo', 'tipo_movimento', 'conta_destino_id'])
            ->map(function (FormaPagamento $forma): array {
                $codigo = (int) ($forma->codigo ?? 0);
                $descricao = trim((string) ($forma->descricao ?? ''));
                $label = $codigo > 0
                    ? str_pad((string) $codigo, 2, '0', STR_PAD_LEFT).' — '.($descricao !== '' ? $descricao : 'Sem descrição')
                    : ($descricao !== '' ? $descricao : 'Forma #'.$forma->id);

                return [
                    'id' => (int) $forma->id,
                    'label' => $label,
                    'tipo' => $forma->tipo,
                    'tipo_movimento' => $forma->tipo_movimento,
                    'caixa_conta_id' => filled($forma->conta_destino_id) ? (int) $forma->conta_destino_id : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function lancamentoParcelasSubcaixasOptions(): array
    {
        return CaixaConta::query()
            ->visiveisNaEmpresa()
            ->where('ativo', true)
            ->where('tipo', CaixaConta::TIPO_SUBCAIXA)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nome'])
            ->map(fn (CaixaConta $caixa): array => [
                'id' => (int) $caixa->id,
                'label' => trim((string) $caixa->codigo).' — '.mb_strtoupper((string) $caixa->nome, 'UTF-8'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function lancamentoParcelasFormasCaixaIds(): array
    {
        return array_map('intval', array_keys($this->mapaFormasExigemSubcaixa()));
    }

    public function lancamentoParcelaExigeSubcaixa(int $formaPagamentoId): bool
    {
        return $formaPagamentoId > 0 && isset($this->mapaFormasExigemSubcaixa()[$formaPagamentoId]);
    }

    /**
     * Subcaixa sugerido pela conta destino da forma de pagamento.
     *
     * @return array<int, int>
     */
    public function lancamentoParcelasCaixaPadraoMapa(): array
    {
        $subcaixas = array_map(
            static fn (array $caixa): int => (int) $caixa['id'],
            $this->lancamentoParcelasSubcaixasOptions,
        );
        $mapa = [];

        foreach ($this->lancamentoParcelasFormasOptions as $forma) {
            $formaId = (int) $forma['id'];
            $destino = (int) ($forma['caixa_conta_id'] ?? 0);

            if ($this->lancamentoParcelaExigeSubcaixa($formaId) && $destino > 0 && in_array($destino, $subcaixas, true)) {
                $mapa[$formaId] = $destino;
            }
        }

        return $mapa;
    }

    public function lancamentoParcelasCaixaPadraoId(int $formaPagamentoId): ?int
    {
        $id = $this->lancamentoParcelasCaixaPadraoMapa()[$formaPagamentoId] ?? null;

        return $id ? (int) $id : null;
    }

    /**
     * Uma consulta por request, reusada por todas as linhas.
     *
     * @return array<int, true>
     */
    protected function mapaFormasExigemSubcaixa(): array
    {
        if ($this->lancamentoFormasCaixaMapa !== null) {
            return $this->lancamentoFormasCaixaMapa;
        }

        $mapa = [];
        foreach ($this->lancamentoParcelasFormasOptions as $forma) {
            $tipo = mb_strtolower(trim((string) ($forma['tipo'] ?? '')), 'UTF-8');
            $movimento = mb_strtolower(trim((string) ($forma['tipo_movimento'] ?? '')), 'UTF-8');
            if ($movimento === 'caixa' || $tipo === 'dinheiro') {
                $mapa[(int) $forma['id']] = true;
            }
        }

        $this->lancamentoFormasCaixaMapa = $mapa;

        return $mapa;
    }

    /**
     * Copia o que está visível na modal antes de Gerar, Excluir, ajustar valor ou Concluir.
     *
     * @param  array<string, mixed>|null  $tela
     */
    protected function aplicarTelaParcelas(?array $tela): void
    {
        if (! is_array($tela)) {
            return;
        }

        foreach ([
            'subtotal' => 'lancamentoParcelasSubtotal',
            'entrada' => 'lancamentoParcelasEntrada',
            'qtd' => 'lancamentoParcelasQtd',
            'intervalo' => 'lancamentoParcelasIntervalo',
        ] as $chave => $propriedade) {
            if (array_key_exists($chave, $tela) && is_scalar($tela[$chave])) {
                $this->{$propriedade} = trim((string) $tela[$chave]);
            }
        }

        if (array_key_exists('selecionada', $tela)) {
            $selecionada = $tela['selecionada'];
            $this->lancamentoParcelasSelectedIndex = ($selecionada === null || $selecionada === '')
                ? null
                : (int) $selecionada;
        }

        $linhas = $tela['rows'] ?? null;
        if (! is_array($linhas)) {
            return;
        }

        foreach ($linhas as $row) {
            if (! is_array($row)) {
                continue;
            }

            $index = (int) ($row['index'] ?? -1);
            if ($index < 0 || ! isset($this->lancamentoParcelasRows[$index])) {
                continue;
            }

            foreach (['documento', 'vencimento', 'forma_pagamento_id', 'caixa_conta_id', 'valor'] as $campo) {
                if (array_key_exists($campo, $row) && is_scalar($row[$campo])) {
                    $this->lancamentoParcelasRows[$index][$campo] = trim((string) $row[$campo]);
                }
            }

            $formaId = (int) ($this->lancamentoParcelasRows[$index]['forma_pagamento_id'] ?? 0);
            if (! $this->lancamentoParcelaExigeSubcaixa($formaId)) {
                $this->lancamentoParcelasRows[$index]['caixa_conta_id'] = '';
            } elseif ((int) ($this->lancamentoParcelasRows[$index]['caixa_conta_id'] ?? 0) <= 0) {
                $padrao = $this->lancamentoParcelasCaixaPadraoId($formaId);
                if ($padrao) {
                    $this->lancamentoParcelasRows[$index]['caixa_conta_id'] = (string) $padrao;
                }
            }
        }
    }

    /**
     * @return array{subtotal: string, entrada: string, total: string}
     */
    public function atualizarBasesLancamentoParcelas(?array $tela = null): array
    {
        $this->aplicarTelaParcelas($tela);
        $this->sincronizarBasesLancamentoParcelas();
        $this->skipRender();

        return [
            'subtotal' => $this->lancamentoParcelasSubtotal,
            'entrada' => $this->lancamentoParcelasEntrada,
            'total' => $this->lancamentoParcelasTotal,
        ];
    }

    /**
     * @return array{valores: array<int, string>, total_parcelas: string}
     */
    public function atualizarValorLancamentoParcela(int $index, ?array $tela = null): array
    {
        $this->aplicarTelaParcelas($tela);

        if (isset($this->lancamentoParcelasRows[$index]) && is_array($tela['rows'] ?? null)) {
            foreach ($tela['rows'] as $row) {
                if (! is_array($row) || (int) ($row['index'] ?? -1) !== $index) {
                    continue;
                }

                $bruto = is_scalar($row['valor'] ?? null) ? (string) $row['valor'] : '0';
                $this->lancamentoParcelasRows[$index]['valor'] = number_format(
                    max(0, BrDecimal::parse($bruto, 2)),
                    2,
                    ',',
                    '.',
                );
                $this->recalcularSaldoLancamentoParcelas($index);
                break;
            }
        }

        $this->skipRender();

        $valores = [];
        foreach ($this->lancamentoParcelasRows as $i => $row) {
            $valores[$i] = (string) ($row['valor'] ?? '');
        }

        return [
            'valores' => $valores,
            'total_parcelas' => $this->lancamentoParcelasTotalParcelas(),
        ];
    }

    protected function formaPagamentoIdPorTipo(string $tipo): ?int
    {
        $id = FormaPagamento::query()
            ->where('ativo', true)
            ->where('tipo', $tipo)
            ->orderBy('codigo')
            ->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * @param  list<array{documento?: string, vencimento: string, valor: float|string, forma_pagamento_id?: int|null, caixa_conta_id?: int|null}>|null  $parcelasFinanceiro
     */
    protected function executarFinalizarCompraLancamento(?array $parcelasFinanceiro): void
    {
        if ($this->lancamentoFinalizando) {
            return;
        }

        if (! $this->lancamentoModalCompraId) {
            return;
        }

        $this->lancamentoFinalizando = true;

        $compra = $this->scopedCompraQuery()
            ->with(['itens.product', 'fornecedor'])
            ->find($this->lancamentoModalCompraId);

        if (! $compra) {
            $this->lancamentoFinalizando = false;

            Notification::make()
                ->title('Compra não encontrada.')
                ->danger()
                ->send();

            return;
        }

        $totalOverride = BrDecimal::parse($this->lancamentoModalTotais['total'] ?? 0, 2);
        if ($totalOverride <= 0) {
            $totalOverride = (float) ($compra->total ?? 0);
        }

        try {
            (new FinalizarCompraLancamentoService())->finalizar(
                $compra,
                $this->lancamentoModalRows,
                $this->lancamentoParamAjustaPreco,
                $this->lancamentoParamGerarFinanceiro,
                $this->lancamentoParamGeraEstoque,
                $parcelasFinanceiro,
                $totalOverride > 0 ? $totalOverride : null,
                $this->podeEditarDescricaoProdutoLancamento(),
            );
        } catch (DomainException|\InvalidArgumentException $e) {
            $this->lancamentoFinalizando = false;

            Notification::make()
                ->title('Não foi possível finalizar')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        } catch (\Throwable $e) {
            // Sem isso a trava ficava presa e a tela não aceitava nova tentativa.
            $this->lancamentoFinalizando = false;
            report($e);

            Notification::make()
                ->title('Erro ao finalizar a compra')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->closeCompraLancamento();
        $this->pushCompraListRefresh();
        $this->dispatch('erp-compras-lancamento-fechado');

        Notification::make()
            ->title('Compra finalizada')
            ->body('Compra #'.$compra->numero.' fechada com sucesso.')
            ->success()
            ->send();
    }

    /**
     * Duplicatas do XML da nota vinculada à compra (se existir).
     *
     * @return list<array{documento: string, vencimento: string, forma_pagamento_id: string, caixa_conta_id: string, valor: string}>
     */
    protected function parcelasFinanceiroDoXmlCompra(): array
    {
        if (! $this->lancamentoModalCompraId) {
            return [];
        }

        $nota = NotaFornecedor::query()
            ->where('compra_id', $this->lancamentoModalCompraId)
            ->whereNotNull('xml')
            ->orderByDesc('id')
            ->first();

        if (! $nota || ! is_string($nota->xml) || trim($nota->xml) === '') {
            return [];
        }

        $parsed = (new NotaFornecedorDanfeReportService())->parseXml($nota->xml);
        if (! is_array($parsed)) {
            return [];
        }

        $duplicatas = is_array($parsed['duplicatas'] ?? null) ? $parsed['duplicatas'] : [];
        if ($duplicatas === []) {
            return [];
        }

        $total = count($duplicatas);
        $rows = [];

        foreach ($duplicatas as $i => $dup) {
            $numero = trim((string) ($dup['numero'] ?? ''));
            $venc = trim((string) ($dup['vencimento'] ?? ''));
            $valor = trim((string) ($dup['valor'] ?? '0,00'));
            if ($venc === '' || $venc === '—') {
                continue;
            }

            $rows[] = [
                'documento' => $numero !== '' ? $numero : (($i + 1).'/'.$total),
                'vencimento' => $venc,
                'forma_pagamento_id' => '',
                'caixa_conta_id' => '',
                'valor' => $valor !== '' ? $valor : '0,00',
            ];
        }

        return $rows;
    }

    /**
     * Marca controla_lote_validade no produto e libera Informar sem sair do lançamento.
     */
    public function habilitarLancamentoLoteProduto(int $index): void
    {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            Notification::make()
                ->title('Compra não editável')
                ->body('Abra a compra em modo Alterando para habilitar lote.')
                ->warning()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        if (! isset($this->lancamentoModalRows[$index])) {
            $this->skipRenderLancamentoLotes();

            return;
        }

        $row = $this->lancamentoModalRows[$index];
        $productId = (int) ($row['product_id'] ?? 0);

        if ($productId <= 0) {
            Notification::make()
                ->title('Produto não vinculado')
                ->body('Vincule um produto na linha antes de habilitar lote/validade.')
                ->warning()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        if (! empty($row['controla_lote_validade'])) {
            $this->abrirLancamentoLotesModal($index);

            return;
        }

        $product = Product::query()->find($productId);

        if (! $product) {
            Notification::make()
                ->title('Produto não encontrado')
                ->danger()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        $product->forceFill(['controla_lote_validade' => true])->save();

        $this->lancamentoModalRows[$index]['controla_lote_validade'] = true;

        if (! $this->lancamentoRowLotesTemConteudo($this->lancamentoModalRows[$index]['lotes'] ?? null)) {
            $xmlLotes = [];
            if ($this->lancamentoModalCompraId) {
                $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);
                if ($compra) {
                    $xmlLotes = $this->lotesDoXmlPorItemCompra($compra)[$index] ?? [];
                }
            }

            if ($this->lancamentoRowLotesTemConteudo($xmlLotes)) {
                $this->lancamentoModalRows[$index]['lotes'] = $xmlLotes;
            } else {
                $this->lancamentoModalRows[$index]['lotes'] = [];
            }
        }

        $this->autosaveLancamentoDraft();

        Notification::make()
            ->title('Lote/validade habilitado')
            ->body('O produto passou a controlar lote. Informe os lotes desta entrada.')
            ->success()
            ->send();

        $this->abrirLancamentoLotesModal($index);
        $this->dispatchLancamentoLotesCelula($index);
    }

    /**
     * Desfaz Habilitar: desliga controla_lote_validade no produto e volta a coluna para Habilitar.
     * Só se ainda não houver lotes preenchidos e o XML não trouxe rastro para o item.
     */
    public function desabilitarLancamentoLoteProduto(?int $index = null): void
    {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            Notification::make()
                ->title('Compra não editável')
                ->body('Abra a compra em modo Alterando para desabilitar lote.')
                ->warning()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        $index ??= $this->lancamentoLotesRowIndex;

        if ($index === null || ! isset($this->lancamentoModalRows[$index])) {
            $this->skipRenderLancamentoLotes();

            return;
        }

        if (! $this->lancamentoLotesPodeDesabilitarNoIndice($index)) {
            $motivo = $this->lancamentoLotesMotivoNaoDesabilitar($index);
            Notification::make()
                ->title('Não é possível desabilitar')
                ->body($motivo ?? 'Informe ou limpe os lotes antes, ou o controle veio do XML.')
                ->warning()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        $row = $this->lancamentoModalRows[$index];
        $productId = (int) ($row['product_id'] ?? 0);

        if ($productId > 0) {
            $product = Product::query()->find($productId);
            if ($product) {
                $product->forceFill(['controla_lote_validade' => false])->save();
            }
        }

        $this->lancamentoModalRows[$index]['controla_lote_validade'] = false;
        $this->lancamentoModalRows[$index]['lotes'] = [];

        $this->fecharLancamentoLotesModal();
        $this->autosaveLancamentoDraft();
        $this->dispatchLancamentoLotesCelula($index);

        Notification::make()
            ->title('Lote/validade desabilitado')
            ->body('O produto deixou de controlar lote nesta entrada. A coluna voltou para Habilitar.')
            ->success()
            ->send();
    }

    public function lancamentoLotesPodeDesabilitarAtual(): bool
    {
        $index = $this->lancamentoLotesRowIndex;

        return $index !== null && $this->lancamentoLotesPodeDesabilitarNoIndice($index);
    }

    protected function lancamentoLotesPodeDesabilitarNoIndice(int $index): bool
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return false;
        }

        $row = $this->lancamentoModalRows[$index];

        if (empty($row['controla_lote_validade'])) {
            return false;
        }

        if ($this->lancamentoRowLotesTemConteudo($row['lotes'] ?? null)) {
            return false;
        }

        if ($this->lancamentoLotesRowIndex === $index
            && $this->lancamentoRowLotesTemConteudo($this->lancamentoLotesDraft)) {
            return false;
        }

        if ($this->lancamentoModalCompraId) {
            $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);
            if ($compra) {
                $xmlLotes = $this->lotesDoXmlPorItemCompra($compra)[$index] ?? [];
                if ($this->lancamentoRowLotesTemConteudo($xmlLotes)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function lancamentoLotesMotivoNaoDesabilitar(int $index): ?string
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return null;
        }

        $row = $this->lancamentoModalRows[$index];

        if ($this->lancamentoModalCompraId) {
            $compra = $this->scopedCompraQuery()->find($this->lancamentoModalCompraId);
            if ($compra) {
                $xmlLotes = $this->lotesDoXmlPorItemCompra($compra)[$index] ?? [];
                if ($this->lancamentoRowLotesTemConteudo($xmlLotes)) {
                    return 'Este item veio com lote/validade no XML da nota; o controle não pode ser desligado aqui.';
                }
            }
        }

        if ($this->lancamentoRowLotesTemConteudo($row['lotes'] ?? null)
            || ($this->lancamentoLotesRowIndex === $index && $this->lancamentoRowLotesTemConteudo($this->lancamentoLotesDraft))) {
            return 'Já há lote informado nesta linha. Remova os lotes salvos antes de desabilitar.';
        }

        return null;
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function abrirLancamentoLotesModal(int $index): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            $this->skipRenderLancamentoLotes();

            return;
        }

        $row = $this->lancamentoModalRows[$index];
        if (empty($row['controla_lote_validade'])) {
            $this->skipRenderLancamentoLotes();

            return;
        }

        $this->lancamentoLotesRowIndex = $index;
        $this->lancamentoLotesProdutoLabel = (string) ($row['produto'] ?? 'Produto');
        $this->lancamentoLotesQtdEsperada = (string) ($row['qtd'] ?? '0,000');

        $lotes = is_array($row['lotes'] ?? null) ? $row['lotes'] : [];
        if ($lotes === []) {
            $lotes = [[
                'lote' => '',
                'data_validade' => '',
                'quantidade' => (string) ($row['qtd'] ?? '0,000'),
            ]];
        }

        $this->lancamentoLotesDraft = array_values(array_map(static function ($l): array {
            return [
                'lote' => (string) ($l['lote'] ?? ''),
                'data_validade' => (string) ($l['data_validade'] ?? ''),
                'quantidade' => (string) ($l['quantidade'] ?? '0,000'),
            ];
        }, $lotes));

        $this->lancamentoLotesModalOpen = true;
        $this->dispatchLancamentoLotesHtml();
    }

    public function fecharLancamentoLotesModal(): void
    {
        $this->lancamentoLotesModalOpen = false;
        $this->lancamentoLotesRowIndex = null;
        $this->lancamentoLotesDraft = [];

        if (! $this->lancamentoModalOpen) {
            return;
        }

        $this->skipRender();
        $this->dispatch('erp-lanc-lotes-close');
    }

    public function adicionarLancamentoLoteLinha(): void
    {
        $this->lancamentoLotesDraft[] = [
            'lote' => '',
            'data_validade' => '',
            'quantidade' => '0,000',
        ];
        $this->dispatchLancamentoLotesHtml();
    }

    public function removerLancamentoLoteLinha(int $index): void
    {
        if (! isset($this->lancamentoLotesDraft[$index])) {
            $this->skipRenderLancamentoLotes();

            return;
        }

        unset($this->lancamentoLotesDraft[$index]);
        $this->lancamentoLotesDraft = array_values($this->lancamentoLotesDraft);

        if ($this->lancamentoLotesDraft === []) {
            $this->adicionarLancamentoLoteLinha();

            return;
        }

        $this->dispatchLancamentoLotesHtml();
    }

    public function salvarLancamentoLotesModal(): void
    {
        $index = $this->lancamentoLotesRowIndex;
        if ($index === null || ! isset($this->lancamentoModalRows[$index])) {
            $this->fecharLancamentoLotesModal();

            return;
        }

        $qtd = BrDecimal::parse($this->lancamentoModalRows[$index]['qtd'] ?? 0, 3);
        $service = new \App\Support\Erp\ProductLoteService();

        try {
            $service->validarLinhasEntrada($qtd, $this->lancamentoLotesDraft);
        } catch (\RuntimeException $e) {
            Notification::make()
                ->title('Lotes / validade')
                ->body($e->getMessage())
                ->danger()
                ->send();
            $this->skipRenderLancamentoLotes();

            return;
        }

        $this->lancamentoModalRows[$index]['lotes'] = array_values(array_map(static function (array $l): array {
            return [
                'lote' => trim((string) ($l['lote'] ?? '')),
                'data_validade' => trim((string) ($l['data_validade'] ?? '')),
                'quantidade' => (string) ($l['quantidade'] ?? '0'),
            ];
        }, $this->lancamentoLotesDraft));

        $this->fecharLancamentoLotesModal();
        $this->autosaveLancamentoDraft();
        $this->dispatchLancamentoLotesCelula($index);

        Notification::make()
            ->title('Lotes gravados na linha')
            ->success()
            ->send();
    }

    protected function skipRenderLancamentoLotes(): void
    {
        if ($this->lancamentoModalOpen) {
            $this->skipRender();
        }
    }

    protected function dispatchLancamentoLotesHtml(): void
    {
        if (! $this->lancamentoLotesModalOpen) {
            return;
        }

        $this->skipRender();
        $this->dispatch(
            'erp-lanc-lotes-html',
            html: $this->renderLancamentoLotesModalHtml(),
        );
    }

    protected function renderLancamentoLotesModalHtml(): string
    {
        $extend = app(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::class);
        $extend->startLivewireRendering($this);

        try {
            return view('filament.components.erp.compras.lotes-modal')->render();
        } finally {
            $extend->endLivewireRendering();
        }
    }

    protected function dispatchLancamentoLotesCelula(int $index): void
    {
        if (! isset($this->lancamentoModalRows[$index])) {
            return;
        }

        $row = $this->lancamentoModalRows[$index];
        $controla = ! empty($row['controla_lote_validade']);
        $count = is_array($row['lotes'] ?? null) ? count($row['lotes']) : 0;

        $this->skipRenderLancamentoLotes();
        $this->dispatch(
            'erp-lanc-lotes-celula',
            index: $index,
            controla: $controla,
            product: (int) ($row['product_id'] ?? 0) > 0,
            label: $controla ? ($count > 0 ? $count.' lote(s)' : 'Informar') : 'Habilitar',
        );
    }

    protected function validarLotesLancamentoAntesDeFinalizar(): ?string
    {
        $service = new \App\Support\Erp\ProductLoteService();

        foreach ($this->lancamentoModalRows as $row) {
            if (empty($row['controla_lote_validade'])) {
                continue;
            }

            $qtd = BrDecimal::parse($row['qtd'] ?? 0, 3);
            if ($qtd <= 0) {
                continue;
            }

            $lotes = is_array($row['lotes'] ?? null) ? $row['lotes'] : [];
            $produto = (string) ($row['produto'] ?? 'produto');

            try {
                $service->validarLinhasEntrada($qtd, $lotes);
            } catch (\RuntimeException $e) {
                return $produto.': '.$e->getMessage();
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>|null  $preserveFrom  linhas atuais (não sobrescrever lotes já informados)
     * @return list<array<string, mixed>>
     */
    protected function buildLancamentoModalRows(Compra $compra, ?array $preserveFrom = null): array
    {
        $rows = [];
        $index = 1;
        $xmlParsed = $this->xmlParsedDaCompra($compra);
        $xmlLotesByIndex = $this->lotesDoXmlPorItemCompra($compra, $xmlParsed);
        $custosBaseXml = $this->custosBaseXmlPorCompraItem($compra, $xmlParsed);
        $preservedByKey = $this->indexPreservedLancamentoLotes($preserveFrom);

        foreach ($compra->itens as $item) {
            $codigo = $item->product?->codigo;
            $codigoInterno = trim((string) ($codigo ?? ''));
            $codigoFormatado = '—';

            if ($codigo !== null && $codigo !== '') {
                $trimmed = ltrim((string) $codigo, '0');
                $codigoFormatado = $trimmed !== '' ? $trimmed : '0';
            }

            $referencia = trim((string) ($item->product?->referencia ?? ''));
            $codigoBarras = trim((string) ($item->product?->codigo_barras ?? ''));
            $productId = (int) ($item->product_id ?? 0);

            $qtd = (float) $item->quantidade;
            $valorCheio = (float) $item->total;
            $vlCusto = (float) $item->valor_unitario;
            if (isset($custosBaseXml[(int) $item->id])) {
                $vlCusto = $custosBaseXml[(int) $item->id];
            } elseif ($qtd > 0 && $valorCheio > 0) {
                $vlCusto = round($valorCheio / $qtd, 4);
            }
            $precoVendaBase = (float) ($item->product?->preco_venda ?? 0);
            $precoAtacado = (float) ($item->product?->preco_atacado ?? 0);
            $precoEspecial = (float) ($item->product?->preco_especial ?? 0);
            $controlaLoteProduto = (bool) ($item->product?->controla_lote_validade ?? false);
            $controlaLote = $controlaLoteProduto;
            $rowIndex = $index - 1;
            $lotes = [];
            $xmlLotes = $xmlLotesByIndex[$rowIndex] ?? [];
            $temLotesXml = $this->lancamentoRowLotesTemConteudo($xmlLotes);

            // XML com rastro: mostra os lotes na grade. O cadastro do produto só muda em Habilitar ou na finalização.
            if ($temLotesXml) {
                $controlaLote = true;
            }

            if ($controlaLote) {
                $preserveKey = $productId.'#'.$rowIndex;
                if (isset($preservedByKey[$preserveKey])) {
                    $lotes = $preservedByKey[$preserveKey];
                } elseif ($temLotesXml) {
                    $lotes = $xmlLotes;
                }
            }

            $produtoOrigem = (string) ($item->product?->descricao ?? '—');
            $produto = $produtoOrigem;
            $preserveItemId = (int) $item->id;
            if (is_array($preserveFrom)) {
                foreach ($preserveFrom as $preservedRow) {
                    if (! is_array($preservedRow)) {
                        continue;
                    }
                    if ((int) ($preservedRow['compra_item_id'] ?? 0) !== $preserveItemId) {
                        continue;
                    }
                    $preservedDesc = $this->normalizarDescricaoProdutoLancamento((string) ($preservedRow['produto'] ?? ''));
                    if ($preservedDesc !== '') {
                        $produto = $preservedDesc;
                    }
                    break;
                }
            }

            $rows[] = [
                'item' => (string) $index++,
                'compra_item_id' => (int) $item->id,
                'product_id' => (string) $productId,
                'codigo' => $codigoFormatado,
                'codigo_interno' => $codigoInterno,
                'codigo_barras' => $codigoBarras,
                'referencia' => $referencia,
                'produto' => $produto,
                'produto_origem' => $produtoOrigem,
                'qtd' => number_format($qtd, 3, ',', '.'),
                'qtd_num' => number_format($qtd, 3, '.', ''),
                // Preço = valor cheio da nota (linha).
                'preco' => number_format($valorCheio, 2, ',', '.'),
                // vL. custo base (sem frete/seguro/outras) = valor cheio ÷ Qtd.Compra.
                'vl_custo_base' => number_format($vlCusto, 4, '.', ''),
                'vl_custo' => number_format($vlCusto, 2, ',', '.'),
                'total_num' => number_format($valorCheio, 2, '.', ''),
                'preco_venda_base' => number_format($precoVendaBase, 2, '.', ''),
                'preco_venda' => number_format($precoVendaBase, 2, ',', '.'),
                'preco_atacado' => number_format($precoAtacado, 2, ',', '.'),
                'preco_especial' => number_format($precoEspecial, 2, ',', '.'),
                'margem_varejo' => $this->lancamentoMargemPctLabel($precoVendaBase, $vlCusto),
                'margem_atacado' => $this->lancamentoMargemPctLabel($precoAtacado, $precoVendaBase),
                'margem_especial' => $this->lancamentoMargemPctLabel($precoEspecial, $precoVendaBase),
                'controla_lote_validade' => $controlaLote,
                'lotes' => $lotes,
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, list<array{lote: string, data_validade: string, quantidade: string}>>
     */
    protected function lotesDoXmlPorItemCompra(Compra $compra, ?array $parsed = null): array
    {
        $parsed ??= $this->xmlParsedDaCompra($compra);
        if ($parsed === null) {
            return [];
        }

        $itens = is_array($parsed['itens'] ?? null) ? $parsed['itens'] : [];
        $byIndex = [];

        foreach ($itens as $i => $item) {
            if (! is_array($item)) {
                continue;
            }

            $lotes = is_array($item['lotes'] ?? null) ? $item['lotes'] : [];
            $normalizados = [];

            foreach ($lotes as $lote) {
                if (! is_array($lote)) {
                    continue;
                }

                $codigoLote = trim((string) ($lote['lote'] ?? ''));
                $validade = trim((string) ($lote['data_validade'] ?? ''));
                $quantidade = trim((string) ($lote['quantidade'] ?? ''));

                if ($codigoLote === '' && $validade === '' && ($quantidade === '' || $quantidade === '0,000')) {
                    continue;
                }

                $normalizados[] = [
                    'lote' => $codigoLote,
                    'data_validade' => $validade,
                    'quantidade' => $quantidade !== '' ? $quantidade : '0,000',
                ];
            }

            $byIndex[(int) $i] = $normalizados;
        }

        return $byIndex;
    }

    /**
     * vL. custo base por compra_item com o vUnCom original do XML.
     * A Qtd. Compra só tem 3 casas; o fator de conversão é deduzido do qCom e o custo sai do vUnCom.
     *
     * @return array<int, float>
     */
    protected function custosBaseXmlPorCompraItem(Compra $compra, ?array $parsed): array
    {
        if ($parsed === null) {
            return [];
        }

        $itensXml = [];
        foreach ((is_array($parsed['itens'] ?? null) ? $parsed['itens'] : []) as $item) {
            if (is_array($item) && (int) ($item['item'] ?? 0) > 0) {
                $itensXml[(int) $item['item']] = $item;
            }
        }

        $notaItemIds = $compra->itens->pluck('nota_fornecedor_item_id')->filter()->unique()->values()->all();
        if ($itensXml === [] || $notaItemIds === []) {
            return [];
        }

        $nItemPorNotaItem = NotaFornecedorItem::query()
            ->whereIn('id', $notaItemIds)
            ->pluck('n_item', 'id')
            ->all();

        $custos = [];

        foreach ($compra->itens as $item) {
            $xmlItem = $itensXml[(int) ($nItemPorNotaItem[(int) $item->nota_fornecedor_item_id] ?? 0)] ?? null;
            if ($xmlItem === null) {
                continue;
            }

            $qCom = (float) ($xmlItem['quant_num'] ?? 0);
            $vUnCom = (float) ($xmlItem['valor_unit_num'] ?? 0);
            $vProd = round((float) ($xmlItem['valor_total_num'] ?? 0), 2);
            $qtd = (float) $item->quantidade;
            $total = round((float) $item->total, 2);

            if ($qCom <= 0 || $vUnCom <= 0 || $qtd <= 0 || $total <= 0) {
                continue;
            }

            $qtdComercial = abs($total - $vProd) < 0.005 ? $qCom : $total / $vUnCom;
            $fator = ItemXmlValorComercial::fatorConversao($qtd, $qtdComercial);

            if ($fator !== null) {
                $custos[(int) $item->id] = round($vUnCom / $fator, 4);
            }
        }

        return $custos;
    }

    protected function xmlParsedDaCompra(Compra $compra): ?array
    {
        $nota = NotaFornecedor::query()
            ->where('compra_id', $compra->id)
            ->whereNotNull('xml')
            ->orderByDesc('id')
            ->first();

        if (! $nota) {
            $chave = preg_replace('/\D/', '', (string) ($compra->chave_nfe ?? '')) ?? '';
            if ($chave !== '') {
                $nota = NotaFornecedor::query()
                    ->where('chave', $chave)
                    ->whereNotNull('xml')
                    ->orderByDesc('id')
                    ->first();
            }
        }

        $xml = is_string($nota?->xml) ? trim($nota->xml) : '';
        if ($xml === '') {
            return null;
        }

        $parsed = (new NotaFornecedorDanfeReportService())->parseXml($xml);

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * @param  list<array<string, mixed>>|null  $rows
     * @return array<string, list<array{lote: string, data_validade: string, quantidade: string}>>
     */
    protected function indexPreservedLancamentoLotes(?array $rows): array
    {
        if ($rows === null || $rows === []) {
            return [];
        }

        $indexed = [];

        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }

            $lotes = is_array($row['lotes'] ?? null) ? $row['lotes'] : [];
            if ($lotes === []) {
                continue;
            }

            $temConteudo = false;
            $normalizados = [];

            foreach ($lotes as $lote) {
                if (! is_array($lote)) {
                    continue;
                }

                $codigoLote = trim((string) ($lote['lote'] ?? ''));
                $validade = trim((string) ($lote['data_validade'] ?? ''));
                $quantidade = trim((string) ($lote['quantidade'] ?? '0,000'));
                $normalizados[] = [
                    'lote' => $codigoLote,
                    'data_validade' => $validade,
                    'quantidade' => $quantidade !== '' ? $quantidade : '0,000',
                ];

                if ($codigoLote !== '' || $validade !== '') {
                    $temConteudo = true;
                }
            }

            if (! $temConteudo) {
                continue;
            }

            $productId = (int) ($row['product_id'] ?? 0);
            $indexed[$productId.'#'.(int) $i] = $normalizados;
        }

        return $indexed;
    }

    public function lancamentoTotaisEnter(string $key, string $value): void
    {
        if (! in_array($key, ['frete', 'seguro', 'outras'], true)) {
            return;
        }

        $this->lancamentoSkipTotaisBlur = true;
        $this->commitLancamentoTotaisExtra($key, $value);
        $this->skipRender();
    }

    public function lancamentoTotaisBlur(string $key, string $value): void
    {
        if (! in_array($key, ['frete', 'seguro', 'outras'], true)) {
            return;
        }

        if ($this->lancamentoSkipTotaisBlur) {
            $this->lancamentoSkipTotaisBlur = false;
            $this->skipRender();

            return;
        }

        $this->commitLancamentoTotaisExtra($key, $value);
        $this->skipRender();
    }

    protected function commitLancamentoTotaisExtra(string $key, mixed $value): void
    {
        $before = $this->snapshotLancamentoGridValues();
        $parsed = BrDecimal::parse($value, 2);
        $this->lancamentoModalTotais[$key] = number_format($parsed, 2, ',', '.');
        $this->recalcularTotalLancamentoAposExtras();
        $this->aplicarRateioExtrasNoVlCusto();
        $this->dispatchLancamentoGridPatch($before, true);
        $this->autosaveLancamentoDraft();
    }

    protected function sincronizarTotalRomaneio(): void
    {
        if (! $this->lancamentoRomaneio || ! $this->lancamentoModalCompraId) {
            return;
        }

        $subtotal = 0.0;

        foreach ($this->lancamentoModalRows as $row) {
            $subtotal += BrDecimal::parse($row['preco'] ?? 0, 2);
        }

        $frete = BrDecimal::parse($this->lancamentoModalTotais['frete'] ?? 0, 2);
        $seguro = BrDecimal::parse($this->lancamentoModalTotais['seguro'] ?? 0, 2);
        $outras = BrDecimal::parse($this->lancamentoModalTotais['outras'] ?? 0, 2);
        $total = round($subtotal + $frete + $seguro + $outras, 2);

        $this->lancamentoModalTotais['subtotal'] = number_format($subtotal, 2, ',', '.');
        $this->lancamentoModalTotais['total'] = number_format($total, 2, ',', '.');
        $this->lancamentoModalValorCompra = number_format($total, 2, ',', '.');

        $this->scopedCompraQuery()
            ->whereKey($this->lancamentoModalCompraId)
            ->update(['total' => $total]);
    }

    /**
     * Rateia frete + seguro + outras + ST + IPI no V. Custo (preço de compra) de cada item,
     * e desconta o desconto proporcional. Usa vl_custo_base para não acumular em edições.
     */
    protected function aplicarRateioExtrasNoVlCusto(): void
    {
        if ($this->lancamentoModalRows === []) {
            return;
        }

        $acrescimos = BrDecimal::parse($this->lancamentoModalTotais['frete'] ?? 0, 2)
            + BrDecimal::parse($this->lancamentoModalTotais['seguro'] ?? 0, 2)
            + BrDecimal::parse($this->lancamentoModalTotais['outras'] ?? 0, 2)
            + BrDecimal::parse($this->lancamentoModalTotais['valor_st'] ?? 0, 2)
            + BrDecimal::parse($this->lancamentoModalTotais['valor_ipi'] ?? 0, 2);
        $desconto = BrDecimal::parse($this->lancamentoModalTotais['desconto'] ?? 0, 2);

        $baseSum = 0.0;
        foreach ($this->lancamentoModalRows as $row) {
            $baseSum += (float) ($row['total_num'] ?? 0);
        }

        $rateadoAcrescimo = 0.0;
        $rateadoDesconto = 0.0;
        $lastIndex = array_key_last($this->lancamentoModalRows);

        foreach ($this->lancamentoModalRows as $index => &$row) {
            $totalLinha = (float) ($row['total_num'] ?? 0);
            $qtd = (float) ($row['qtd_num'] ?? 0);
            $baseCusto = isset($row['vl_custo_base'])
                ? (float) $row['vl_custo_base']
                : ($qtd > 0 ? round($totalLinha / $qtd, 4) : 0.0);

            if ($baseSum <= 0 || $qtd <= 0) {
                $row['vl_custo'] = number_format(max(0.0, $baseCusto), 2, ',', '.');

                continue;
            }

            $proporcao = $totalLinha / $baseSum;

            if ($acrescimos > 0) {
                if ($index === $lastIndex) {
                    $shareAcrescimo = round($acrescimos - $rateadoAcrescimo, 2);
                } else {
                    $shareAcrescimo = round($acrescimos * $proporcao, 2);
                    $rateadoAcrescimo += $shareAcrescimo;
                }
            } else {
                $shareAcrescimo = 0.0;
            }

            if ($desconto > 0) {
                if ($index === $lastIndex) {
                    $shareDesconto = round($desconto - $rateadoDesconto, 2);
                } else {
                    $shareDesconto = round($desconto * $proporcao, 2);
                    $rateadoDesconto += $shareDesconto;
                }
            } else {
                $shareDesconto = 0.0;
            }

            $ajusteUnitario = round(($shareAcrescimo - $shareDesconto) / $qtd, 4);
            $row['vl_custo'] = number_format(max(0.0, $baseCusto + $ajusteUnitario), 2, ',', '.');
        }
        unset($row);

        foreach (array_keys($this->lancamentoModalRows) as $rowIndex) {
            $this->sincronizarTodasMargensDaLinha((int) $rowIndex);
        }

        $this->refreshLancamentoMargemFromRows();
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function snapshotLancamentoGridValues(): array
    {
        $snap = [];

        foreach ($this->lancamentoModalRows as $index => $row) {
            $snap[(int) $index] = $this->lancamentoGridRowDisplayValues($row);
        }

        return $snap;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, string>
     */
    protected function lancamentoGridRowDisplayValues(array $row): array
    {
        return [
            'produto' => (string) ($row['produto'] ?? ''),
            'qtd' => (string) ($row['qtd'] ?? ''),
            'vl_custo' => (string) ($row['vl_custo'] ?? ''),
            'preco_venda' => (string) ($row['preco_venda'] ?? ''),
            'preco_atacado' => (string) ($row['preco_atacado'] ?? ''),
            'preco_especial' => (string) ($row['preco_especial'] ?? ''),
            'margem_varejo' => (string) ($row['margem_varejo'] ?? ''),
            'margem_atacado' => (string) ($row['margem_atacado'] ?? ''),
            'margem_especial' => (string) ($row['margem_especial'] ?? ''),
        ];
    }

    /**
     * @param  array<int, array<string, string>>  $before
     */
    protected function dispatchLancamentoGridPatch(array $before, bool $withTotais, bool $changedFieldsOnly = false): void
    {
        $rows = [];

        foreach ($this->lancamentoModalRows as $index => $row) {
            $display = $this->lancamentoGridRowDisplayValues($row);
            $previous = $before[(int) $index] ?? null;
            if ($previous === $display) {
                continue;
            }

            if ($changedFieldsOnly) {
                $changed = ['i' => (int) $index];
                foreach ($display as $campo => $valor) {
                    if (! is_array($previous) || ($previous[$campo] ?? null) !== $valor) {
                        $changed[$campo] = $valor;
                    }
                }
                if (count($changed) === 1) {
                    continue;
                }
                $rows[] = $changed;

                continue;
            }

            $rows[] = ['i' => (int) $index] + $display;
        }

        $this->lancamentoGridPatchSeq++;
        $seq = $this->lancamentoGridPatchSeq;

        if ($withTotais) {
            $this->dispatch('erp-lanc-grid-patch', rows: $rows, totais: $this->lancamentoModalTotais, seq: $seq);

            return;
        }

        if ($changedFieldsOnly) {
            $this->dispatch('erp-lanc-grid-patch', rows: $rows, seq: $seq, margem: true);

            return;
        }

        $this->dispatch('erp-lanc-grid-patch', rows: $rows, seq: $seq);
    }

    /**
     * Recalcula o Total da nota após editar frete/seguro/outras,
     * preservando impostos já carregados do XML.
     */
    protected function recalcularTotalLancamentoAposExtras(): void
    {
        $frete = BrDecimal::parse($this->lancamentoModalTotais['frete'] ?? 0, 2);
        $seguro = BrDecimal::parse($this->lancamentoModalTotais['seguro'] ?? 0, 2);
        $outras = BrDecimal::parse($this->lancamentoModalTotais['outras'] ?? 0, 2);

        if (array_key_exists('total_xml', $this->lancamentoModalTotais)) {
            $total = round(
                BrDecimal::parse($this->lancamentoModalTotais['total_xml'] ?? 0, 2)
                - BrDecimal::parse($this->lancamentoModalTotais['frete_xml'] ?? 0, 2)
                - BrDecimal::parse($this->lancamentoModalTotais['seguro_xml'] ?? 0, 2)
                - BrDecimal::parse($this->lancamentoModalTotais['outras_xml'] ?? 0, 2)
                + $frete + $seguro + $outras,
                2,
            );
        } else {
            $subtotal = BrDecimal::parse($this->lancamentoModalTotais['subtotal'] ?? 0, 2);
            $desconto = BrDecimal::parse($this->lancamentoModalTotais['desconto'] ?? 0, 2);
            $ipi = BrDecimal::parse($this->lancamentoModalTotais['valor_ipi'] ?? 0, 2);
            $st = BrDecimal::parse($this->lancamentoModalTotais['valor_st'] ?? 0, 2);
            $total = round($subtotal - $desconto + $frete + $seguro + $outras + $ipi + $st, 2);
        }

        $this->lancamentoModalTotais['total'] = number_format(max(0, $total), 2, ',', '.');
    }

    protected function refreshLancamentoMargemFromRows(): void
    {
        $index = $this->lancamentoModalItemIndex ?? 0;
        $row = $this->lancamentoModalRows[$index] ?? $this->lancamentoModalRows[0] ?? null;

        if ($row === null) {
            return;
        }

        $valorCompra = BrDecimal::parse($row['vl_custo'] ?? $row['preco'] ?? 0, 4);
        $varejo = BrDecimal::parse($row['preco_venda'] ?? 0, 2);
        $atacado = BrDecimal::parse($row['preco_atacado'] ?? 0, 2);
        $especial = BrDecimal::parse($row['preco_especial'] ?? 0, 2);

        $this->lancamentoModalValorCompra = number_format($valorCompra, 2, ',', '.');
        $this->lancamentoModalValorVarejo = number_format($varejo, 2, ',', '.');
        $this->lancamentoModalValorAtacado = number_format($atacado, 2, ',', '.');
        $this->lancamentoModalValorEspecial = number_format($especial, 2, ',', '.');
        // Varejo: % sobre V. Custo | Atacado/Especial: % sobre Varejo (nunca custo)
        $this->lancamentoModalValorMargemVarejo = $this->lancamentoMargemPctLabel($varejo, $valorCompra);
        $this->lancamentoModalValorMargemAtacado = $this->lancamentoMargemPctLabel($atacado, $varejo);
        $this->lancamentoModalValorMargemEspecial = $this->lancamentoMargemPctLabel($especial, $varejo);
    }

    /**
     * Aplica % de margem sobre V. Custo no nível informado (varejo|atacado|especial).
     * $pctInformado vem do campo na hora do clique, sem esperar o blur.
     */
    public function aplicarLancamentoMargem(string $nivel, mixed $pctInformado = null): void
    {
        if ($this->lancamentoModalStatus === 'FECHADA' || $this->lancamentoModalStatus === 'CANCELADA') {
            $this->dispatch('erp-lanc-margem-done');
            $this->skipRender();

            return;
        }

        if (! in_array($nivel, ['varejo', 'atacado', 'especial'], true)) {
            $this->dispatch('erp-lanc-margem-done');
            $this->skipRender();

            return;
        }

        if (is_string($pctInformado) || is_numeric($pctInformado)) {
            $pctDigitado = trim((string) $pctInformado);
            if ($pctDigitado !== '') {
                match ($nivel) {
                    'varejo' => $this->lancamentoMargemPercentVarejo = $pctDigitado,
                    'atacado' => $this->lancamentoMargemPercentAtacado = $pctDigitado,
                    'especial' => $this->lancamentoMargemPercentEspecial = $pctDigitado,
                    default => null,
                };
            }
        }

        $pctRaw = match ($nivel) {
            'varejo' => $this->lancamentoMargemPercentVarejo,
            'atacado' => $this->lancamentoMargemPercentAtacado,
            'especial' => $this->lancamentoMargemPercentEspecial,
            default => '0,00',
        };

        $indices = $this->lancamentoMargemEscopo === 'todos'
            ? array_keys($this->lancamentoModalRows)
            : [max(0, (int) ($this->lancamentoModalItemIndex ?? 0))];

        $before = $this->snapshotLancamentoGridValues();

        foreach ($indices as $index) {
            $this->aplicarMargemPctNaLinha((int) $index, $nivel, (string) $pctRaw);
        }

        $this->refreshLancamentoMargemFromRows();
        $this->dispatchLancamentoGridPatch($before, false, true);
        $this->autosaveLancamentoDraft();
        $this->skipRender();
        $this->dispatch('erp-lanc-margem-done');

        Notification::make()
            ->title(match ($nivel) {
                'varejo' => 'Margem varejo aplicada.',
                'atacado' => 'Margem atacado aplicada.',
                'especial' => 'Margem especial aplicada.',
                default => 'Margem aplicada.',
            })
            ->success()
            ->send();
    }

    /**
     * @return array{compra: string, margem: string, venda: string}
     */
    protected function buildLancamentoModalMargem(Compra $compra): array
    {
        $item = $compra->itens->first();

        if (! $item) {
            return [
                'compra' => '0,00',
                'margem' => '0,00',
                'venda' => '0,00',
            ];
        }

        $valorCompra = (float) $item->valor_unitario;
        $valorVenda = (float) ($item->product?->preco_venda ?? $valorCompra);
        $valorMargem = $valorVenda - $valorCompra;

        return [
            'compra' => number_format($valorCompra, 2, ',', '.'),
            'margem' => number_format($valorMargem, 2, ',', '.'),
            'venda' => number_format($valorVenda, 2, ',', '.'),
        ];
    }

    /**
     * Totais do lançamento a partir do ICMSTot do XML da nota vinculada.
     *
     * @return array<string, string>
     */
    protected function buildLancamentoModalTotais(Compra $compra): array
    {
        $zero = '0,00';
        $defaults = [
            'subtotal' => $zero,
            'base_icms' => $zero,
            'valor_icms' => $zero,
            'base_ipi' => $zero,
            'valor_ipi' => $zero,
            'base_cofins' => $zero,
            'valor_cofins' => $zero,
            'base_pis' => $zero,
            'valor_pis' => $zero,
            'base_st' => $zero,
            'valor_st' => $zero,
            'desconto' => $zero,
            'frete' => $zero,
            'seguro' => $zero,
            'outras' => $zero,
            'total' => $zero,
        ];

        $fromXml = $this->totaisFromNotaXml($compra);

        if ($fromXml !== null) {
            $totais = array_merge($defaults, $fromXml);

            // Itens alterados na importação: mesma regra da geração (vNF + diferença dos itens sobre o vProd).
            $subtotalItens = round((float) $compra->itens->sum('total'), 2);
            $subtotalXml = BrDecimal::parse($totais['subtotal'], 2);
            $vnf = BrDecimal::parse($totais['total'], 2);
            $ajusteItens = round($subtotalItens - $subtotalXml, 2);

            if ($subtotalItens > 0 && $subtotalXml > 0 && $vnf > 0 && abs($ajusteItens) >= 0.01) {
                $totalAjustado = round($vnf + $ajusteItens, 2);

                if ($totalAjustado > 0) {
                    $totais['subtotal'] = number_format($subtotalItens, 2, ',', '.');
                    $totais['total'] = number_format($totalAjustado, 2, ',', '.');
                }
            }

            $totais['frete_xml'] = $totais['frete'];
            $totais['seguro_xml'] = $totais['seguro'];
            $totais['outras_xml'] = $totais['outras'];
            $totais['total_xml'] = $totais['total'];

            return $totais;
        }

        $subtotal = (float) $compra->itens->sum('total');
        $total = (float) $compra->total;

        return array_merge($defaults, [
            'subtotal' => number_format($subtotal, 2, ',', '.'),
            'total' => number_format($total > 0 ? $total : $subtotal, 2, ',', '.'),
        ]);
    }

    /**
     * Lê ICMSTot do XML da NotaFornecedor ligada à compra.
     *
     * @return array<string, string>|null
     */
    protected function totaisFromNotaXml(Compra $compra): ?array
    {
        $nota = NotaFornecedor::query()
            ->where('compra_id', $compra->id)
            ->first();

        $xml = is_string($nota?->xml) ? trim($nota->xml) : '';

        if ($xml === '') {
            return null;
        }

        $parsed = (new NotaFornecedorDanfeReportService())->parseXml($xml);
        $totais = is_array($parsed['totais'] ?? null) ? $parsed['totais'] : null;

        if ($totais === null) {
            return null;
        }

        $pick = static function (array $src, string ...$keys) use ($totais): string {
            foreach ($keys as $key) {
                $value = trim((string) ($src[$key] ?? ''));
                if ($value !== '' && $value !== '—') {
                    return $value;
                }
            }

            return '0,00';
        };

        return [
            // vProd
            'subtotal' => $pick($totais, 'subtotal', 'total_produtos'),
            // vBC / vICMS
            'base_icms' => $pick($totais, 'base_icms'),
            'valor_icms' => $pick($totais, 'total_icms', 'valor_icms'),
            // IPI
            'base_ipi' => $pick($totais, 'base_ipi'),
            'valor_ipi' => $pick($totais, 'total_ipi'),
            // PIS / COFINS
            'base_pis' => $pick($totais, 'base_pis'),
            'valor_pis' => $pick($totais, 'total_pis'),
            'base_cofins' => $pick($totais, 'base_cofins'),
            'valor_cofins' => $pick($totais, 'total_cofins'),
            // ST
            'base_st' => $pick($totais, 'base_st', 'base_icms_st'),
            'valor_st' => $pick($totais, 'total_st', 'valor_icms_st'),
            // vDesc / vFrete / vSeg / vOutro
            'desconto' => $pick($totais, 'desconto'),
            'frete' => $pick($totais, 'frete'),
            'seguro' => $pick($totais, 'seguro'),
            'outras' => $pick($totais, 'outras', 'despesas'),
            // vNF
            'total' => $pick($totais, 'total', 'total_nota'),
        ];
    }

    /**
     * @return array{modelo: string, serie: string}
     */
    protected function extractNfeKeyParts(?string $chave): array
    {
        $digits = preg_replace('/\D/', '', (string) $chave) ?? '';

        if (strlen($digits) !== 44) {
            return [
                'modelo' => '—',
                'serie' => '—',
            ];
        }

        $modelo = ltrim(substr($digits, 20, 2), '0');
        $serie = ltrim(substr($digits, 22, 3), '0');

        return [
            'modelo' => $modelo !== '' ? $modelo : '0',
            'serie' => $serie !== '' ? $serie : '0',
        ];
    }

    protected function formatCompraNumero(?string $numero): string
    {
        if ($numero === null || $numero === '') {
            return '—';
        }

        $trimmed = ltrim($numero, '0');

        return $trimmed !== '' ? $trimmed : '0';
    }

    protected function formatCpfCnpj(?string $value): string
    {
        if (! filled($value)) {
            return '—';
        }

        $digits = preg_replace('/\D/', '', $value) ?? '';

        if (strlen($digits) === 14) {
            return preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $digits) ?: $value;
        }

        if (strlen($digits) === 11) {
            return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $digits) ?: $value;
        }

        return $value;
    }

    protected function normalizeStatusFilter(mixed $value): string
    {
        $allowed = [
            'todas',
            Compra::STATUS_ABERTA,
            Compra::STATUS_FECHADA,
            Compra::STATUS_CANCELADA,
        ];

        return in_array($value, $allowed, true) ? (string) $value : 'todas';
    }

    public function setStatusFilter(string $filter): void
    {
        $this->statusFilter = $this->normalizeStatusFilter($filter);
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function setSearchColumn(string $column): void
    {
        if (! $this->erpToggleDualSearchField(
            $column,
            $this->compraSearchColumns(),
            $this->compraSearchFieldsSessionKey(),
        )) {
            return;
        }

        $this->pruneLocalSearchByField();

        if (! $this->hasDateSearchField()) {
            $this->localSearchDe = '';
            $this->localSearchAte = '';
        }

        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true, skipParentRender: false);
    }

    public function clearSearch(): void
    {
        $this->localSearch = '';
        $this->localSearchDe = '';
        $this->localSearchAte = '';
        $this->localSearchByField = [];
        $this->erpApplyDualSearchFields(['fornecedor'], $this->compraSearchFieldsSessionKey());
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true, skipParentRender: false);
    }

    public function updatedLocalSearchByField(): void
    {
        $this->pruneLocalSearchByField();
        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function updatedLocalSearch(): void
    {
        if ($this->hasDateSearchField() && $this->normalizedCompraSearchFields() === []) {
            return;
        }

        $this->hydrateLocalSearchByFieldFromLegacy();
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function updatedLocalSearchDe(): void
    {
        if (! $this->hasDateSearchField()) {
            return;
        }

        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function updatedLocalSearchAte(): void
    {
        if (! $this->hasDateSearchField()) {
            return;
        }

        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->clearListSelection();
        $this->pushCompraListRefresh();
    }

    public function search(): void
    {
        $this->clearListSelection();
        $this->pushCompraListRefresh(resetSort: true);
    }

    public function createCompra(): void
    {
        if (! $this->erpAuthorizeOrNotify('compras.import_xml')) {
            return;
        }

        // Entrada XML cria nova compra — não depende da linha selecionada (mesmo se devolvida).
        $this->openImportarXmlModalVazio();
    }

    public function editCompra(int | string | null $recordId = null): void
    {
        $resolvedId = filled($recordId) ? (int) $recordId : $this->highlightedRecordId;

        if (! $resolvedId) {
            $this->highlightedRecordIdOrNotify('edit');

            return;
        }

        if ($this->compraIsDevolvida($resolvedId)) {
            Notification::make()
                ->title('Compra devolvida')
                ->body('Não é possível alterar uma compra que possui devolução finalizada.')
                ->warning()
                ->send();

            return;
        }

        $compra = $this->scopedCompraQuery()->find($resolvedId);

        if (! $compra) {
            return;
        }

        if ($compra->status === Compra::STATUS_FECHADA) {
            Notification::make()
                ->title('Compra fechada')
                ->body('Para alterar, use F7 Reabrir.')
                ->warning()
                ->send();

            return;
        }

        if ($compra->status === Compra::STATUS_CANCELADA) {
            Notification::make()
                ->title('Compra cancelada')
                ->body('Não é possível alterar uma compra cancelada.')
                ->warning()
                ->send();

            return;
        }

        $this->openCompraLancamento($resolvedId, 'alterando');
    }

    public function cancelCompra(): void
    {
        $recordId = $this->highlightedRecordIdOrNotify('cancel');

        if (! $recordId) {
            return;
        }

        if ($this->abortIfHighlightedCompraDevolvida('cancelar')) {
            return;
        }

        $compra = $this->scopedCompraQuery()->find($recordId);

        if (! $compra) {
            return;
        }

        if ($compra->status === Compra::STATUS_FECHADA) {
            Notification::make()
                ->title('Compra fechada')
                ->body('Use F7 Reabrir para estornar estoque/financeiro; depois cancele.')
                ->warning()
                ->send();

            return;
        }

        try {
            (new CancelarCompraService())->cancelar($compra);
        } catch (DomainException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->warning()
                ->send();

            return;
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Não foi possível cancelar a compra.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->clearListSelection();
        $this->pushCompraListRefresh();

        Notification::make()
            ->title('Compra cancelada.')
            ->body('Se havia nota vinculada, ela voltou para Aceita e pode gerar compra novamente.')
            ->success()
            ->send();
    }

    public function reabrirCompra(): void
    {
        $recordId = $this->highlightedRecordIdOrNotify('reabrir');

        if (! $recordId) {
            return;
        }

        if ($this->abortIfHighlightedCompraDevolvida('reabrir')) {
            return;
        }

        $compra = $this->scopedCompraQuery()->find($recordId);

        if (! $compra) {
            return;
        }

        if ($compra->status !== Compra::STATUS_FECHADA) {
            Notification::make()
                ->title('Compra não está fechada')
                ->body('Só é possível reabrir compras com situação Fechada.')
                ->warning()
                ->send();

            return;
        }

        $this->reabrirConfirmCompraId = (int) $compra->id;
    }

    public function cancelarReabrirCompra(): void
    {
        $this->reabrirConfirmCompraId = null;
    }

    public function confirmarReabrirCompra(): void
    {
        $compraId = (int) ($this->reabrirConfirmCompraId ?? 0);
        $this->reabrirConfirmCompraId = null;
        $this->dispatch('erp-compras-reabrir-fechado');

        $compra = $compraId > 0 ? $this->scopedCompraQuery()->find($compraId) : null;

        if (! $compra) {
            return;
        }

        try {
            (new ReabrirCompraLancamentoService())->reabrir($compra);
        } catch (DomainException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->warning()
                ->send();

            return;
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Não foi possível reabrir a compra.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->clearListSelection();
        $this->pushCompraListRefresh();

        Notification::make()
            ->title('Compra reaberta')
            ->body('Estoque, preços e financeiro da finalização foram estornados. Use Alterar (F3) para editar.')
            ->success()
            ->send();
    }

    #[On('erp-compra-open-lancamento')]
    public function onErpCompraOpenLancamento(int $compraId): void
    {
        $this->openCompraLancamento($compraId);
    }

    public function refreshTable(): void
    {
        $this->pushCompraListRefresh();

        Notification::make()
            ->title('Lista atualizada.')
            ->success()
            ->send();
    }

    public function resetTable(): void
    {
        $this->pushCompraListRefresh();
    }

    protected function compraIsDevolvida(int $compraId): bool
    {
        return $this->scopedCompraQuery()
            ->whereKey($compraId)
            ->whereHas(
                'devolucoes',
                fn (Builder $query): Builder => $query->where(
                    'situacao',
                    \App\Models\DevolucaoCompra::SITUACAO_FINALIZADA,
                ),
            )
            ->exists();
    }

    protected function pushCompraListRefresh(bool $resetSort = false, bool $skipParentRender = true): void
    {
        $builder = $this->listQueryBuilder();
        $total = $builder->sumFilteredTotal();
        $totalDevolvido = $builder->sumFilteredValorDevolvido();
        $totalLiquido = round($total - $totalDevolvido, 2);

        $this->dispatch(
            'erp-compra-list-refresh',
            statusFilter: $this->statusFilter,
            searchColumn: $this->searchColumn,
            localSearch: $this->localSearch,
            localSearchDe: $this->localSearchDe,
            localSearchAte: $this->localSearchAte,
            searchFieldsActive: $this->normalizedCompraSearchFields(),
            localSearchByField: $this->localSearchByField,
            perPage: (int) ($this->tableRecordsPerPage ?? 50),
            resetSort: $resetSort,
        )->to(CompraListTable::class);

        if ($skipParentRender) {
            $this->skipRender();
        }

        $this->js(sprintf(
            '(() => {
                const el = document.querySelector(".erp-compras__total-value--compras");
                if (el) el.textContent = %s;
                const elDev = document.querySelector(".erp-compras__total-value--devolvido");
                if (elDev) elDev.textContent = %s;
                const elLiq = document.querySelector(".erp-compras__total-value--liquido");
                if (elLiq) elLiq.textContent = %s;
            })()',
            json_encode('R$ '.number_format($total, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
            json_encode('R$ '.number_format($totalDevolvido, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
            json_encode('R$ '.number_format($totalLiquido, 2, ',', '.'), JSON_UNESCAPED_UNICODE),
        ));
    }
}
