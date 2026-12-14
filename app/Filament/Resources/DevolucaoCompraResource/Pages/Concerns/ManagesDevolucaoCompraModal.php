<?php

namespace App\Filament\Resources\DevolucaoCompraResource\Pages\Concerns;

use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\DevolucaoCompra;
use App\Models\DevolucaoCompraItem;
use App\Support\Erp\Compras\CompraDevolucaoIndicadorService;
use App\Support\Erp\Compras\FinalizarDevolucaoCompraService;
use App\Support\Erp\Compras\GravarDevolucaoCompraService;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

trait ManagesDevolucaoCompraModal
{
    /** Só o que a seleção/lookup de compras exibe (a compra tem colunas pesadas, como o rascunho). */
    private const COLUNAS_SELECAO_COMPRA = [
        'id', 'numero', 'numero_nota', 'data_entrada', 'data_emissao', 'fornecedor_id', 'total', 'status',
    ];

    public bool $lancamentoModalOpen = false;

    // Estado de negócio do lançamento: só o servidor altera (#[Locked] bloqueia adulteração pelo navegador).
    #[Locked]
    public ?int $lancamentoId = null;

    public string $formCompraNumero = '';

    #[Locked]
    public string $formEmpresa = '';

    #[Locked]
    public string $formFornecedor = '';

    public string $formObservacoes = '';

    public bool $formTrocaEmGarantia = false;

    public string $formData = '';

    #[Locked]
    public string $formSituacao = 'aberta';

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $formItens = [];

    #[Locked]
    public float $formTotal = 0.0;

    public string $compraSearch = '';

    public bool $compraLookupOpen = false;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $compraLookupResults = [];

    public bool $compraSelecionarModalOpen = false;

    public string $compraSelecionarBusca = '';

    public int $compraSelecionarPagina = 1;

    #[Locked]
    public int $compraSelecionarTotal = 0;

    /** Busca para a qual o total já foi contado (a página seguinte não conta de novo). */
    #[Locked]
    public ?string $compraSelecionarTermoContado = null;

    #[Locked]
    public int $compraSelecionarPorPagina = 15;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $compraSelecionarResults = [];

    #[Locked]
    public ?int $formCompraId = null;

    #[Locked]
    public ?int $formFornecedorId = null;

    #[Locked]
    public ?int $formEmpresaId = null;

    public ?int $selectedItemIndex = null;

    public function openCreateModal(): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.create')) {
            return;
        }

        $this->resetLancamentoForm();

        $empresa = ErpContext::currentEmpresa();
        $this->formEmpresaId = $empresa?->id ? (int) $empresa->id : ErpContext::currentEmpresaId();
        $this->formEmpresa = (string) ($empresa?->fantasia ?: $empresa?->nome ?: $empresa?->razao_social ?: '—');
        $this->formData = ErpTimezone::toLocal()->format('Y-m-d');
        $this->formSituacao = DevolucaoCompra::SITUACAO_ABERTA;
        $this->lancamentoModalOpen = true;
    }

    public function openEditModal(int $id): void
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'devolucoes_compra.update')) {
            return;
        }

        $devolucao = DevolucaoCompra::query()
            ->with(['itens.product', 'empresa', 'fornecedor', 'compra'])
            ->when(
                ErpContext::currentEmpresaId(),
                fn ($query, int $empresaId) => $query->where('empresa_id', $empresaId),
            )
            ->find($id);

        if (! $devolucao) {
            Notification::make()->title('Devolução não encontrada.')->warning()->send();

            return;
        }

        if (! $devolucao->isEditable()) {
            Notification::make()
                ->title('Somente devolução aberta pode ser alterada.')
                ->warning()
                ->send();

            return;
        }

        $this->resetLancamentoForm();

        $this->lancamentoId = (int) $devolucao->id;
        $this->formCompraId = $devolucao->compra_id ? (int) $devolucao->compra_id : null;
        $this->formCompraNumero = (string) ($devolucao->compra_numero ?? '');
        $this->formEmpresaId = $devolucao->empresa_id ? (int) $devolucao->empresa_id : null;
        $this->formEmpresa = (string) (
            $devolucao->empresa?->fantasia
            ?: $devolucao->empresa?->nome
            ?: $devolucao->empresa?->razao_social
            ?: '—'
        );
        $this->formFornecedorId = $devolucao->fornecedor_id ? (int) $devolucao->fornecedor_id : null;
        $this->formFornecedor = $devolucao->fornecedorNome();
        $this->formObservacoes = (string) ($devolucao->observacoes ?? '');
        $this->formTrocaEmGarantia = (bool) ($devolucao->troca_em_garantia ?? false);
        $this->formData = $devolucao->data?->format('Y-m-d') ?? ErpTimezone::toLocal()->format('Y-m-d');
        $this->formSituacao = (string) ($devolucao->situacao ?: DevolucaoCompra::SITUACAO_ABERTA);

        $this->formItens = $devolucao->itens
            ->sortBy('item')
            ->values()
            ->map(fn (DevolucaoCompraItem $item): array => [
                'id' => $item->id,
                'compra_item_id' => $item->compra_item_id ? (int) $item->compra_item_id : null,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'produto_codigo' => (string) ($item->produto_codigo ?: $item->product?->codigo ?? ''),
                'produto_descricao' => (string) ($item->produto_descricao ?: $item->product?->descricao ?? ''),
                'qtd_comprada' => round((float) $item->qtd_comprada, 3),
                'qtd' => round((float) $item->qtd, 3),
                'preco' => round((float) $item->preco, 4),
                'total' => round((float) $item->total, 2),
            ])
            ->all();

        $this->recalcularTotais();
        $this->lancamentoModalOpen = true;
    }

    /**
     * Lançamento aberto, devolução aberta e permissão de gravar (incluir/alterar).
     * Vale para todo método que mexe no lançamento: o navegador pode chamar qualquer
     * método público do Livewire, então a tela esconder o botão não basta.
     */
    protected function lancamentoEditavel(): bool
    {
        if (! $this->lancamentoModalOpen || $this->formSituacao !== DevolucaoCompra::SITUACAO_ABERTA) {
            return false;
        }

        return ErpAccess::currentCan(
            $this->lancamentoId ? 'devolucoes_compra.update' : 'devolucoes_compra.create'
        );
    }

    public function closeLancamentoModal(): void
    {
        // Esc/Sair com a seleção de compra por cima: fecha só o modal superior.
        if ($this->compraSelecionarModalOpen) {
            $this->closeCompraSelecionarModal();

            return;
        }

        $this->lancamentoModalOpen = false;
        $this->resetLancamentoForm();
    }

    public function updatedFormCompraNumero(): void
    {
        $this->compraSearch = $this->formCompraNumero;
        $this->searchCompras();
    }

    public function openCompraSelecionarModal(): void
    {
        if (! $this->lancamentoEditavel()) {
            return;
        }

        $this->compraLookupOpen = false;
        $this->compraLookupResults = [];
        $this->compraSelecionarBusca = '';
        $this->compraSelecionarPagina = 1;
        $this->compraSelecionarTermoContado = null;
        $this->loadCompraSelecionarResults();
        $this->compraSelecionarModalOpen = true;
    }

    public function closeCompraSelecionarModal(): void
    {
        $this->compraSelecionarModalOpen = false;
        // Não carrega a lista fechada no estado do componente a cada requisição.
        $this->compraSelecionarResults = [];
    }

    public function updatedCompraSelecionarBusca(): void
    {
        $this->compraSelecionarPagina = 1;
        $this->loadCompraSelecionarResults();
    }

    public function compraSelecionarPaginaAnterior(): void
    {
        if ($this->compraSelecionarPagina <= 1) {
            return;
        }

        $this->compraSelecionarPagina--;
        $this->loadCompraSelecionarResults();
    }

    public function compraSelecionarProximaPagina(): void
    {
        $totalPages = max(1, (int) ceil($this->compraSelecionarTotal / $this->compraSelecionarPorPagina));

        if ($this->compraSelecionarPagina >= $totalPages) {
            return;
        }

        $this->compraSelecionarPagina++;
        $this->loadCompraSelecionarResults();
    }

    public function selectCompraFromSelecionarModal(int $id): void
    {
        $this->closeCompraSelecionarModal();
        $this->selectCompra($id);
    }

    protected function loadCompraSelecionarResults(): void
    {
        if (! $this->lancamentoEditavel()) {
            $this->compraSelecionarResults = [];

            return;
        }

        $term = trim($this->compraSelecionarBusca);
        $query = app(CompraDevolucaoIndicadorService::class)
            ->queryComprasElegiveis(ErpContext::currentEmpresaId())
            ->with('fornecedor:id,nome_razao');

        if ($term !== '') {
            $like = '%'.mb_strtoupper($term, 'UTF-8').'%';

            $query->where(function ($q) use ($term, $like): void {
                $q->where('numero', 'like', $like)
                    ->orWhere('numero_nota', 'like', $like)
                    ->orWhere('chave_nfe', 'like', $like)
                    ->orWhereHas('fornecedor', fn ($fornecedor) => $fornecedor->where('nome_razao', 'like', $like));

                if (is_numeric($term) && ltrim($term, '0') !== '') {
                    $q->orWhere('numero', 'like', '%'.ltrim($term, '0').'%');
                }
            });
        }

        $porPagina = $this->compraSelecionarPorPagina;
        $this->compraSelecionarPagina = max(1, $this->compraSelecionarPagina);

        $buscarPagina = fn () => (clone $query)
            ->orderByDesc('data_entrada')
            ->orderByDesc('data_emissao')
            ->orderByDesc('id')
            ->forPage($this->compraSelecionarPagina, $porPagina)
            ->get(self::COLUNAS_SELECAO_COMPRA);

        $linhas = $buscarPagina();

        // A contagem é a parte cara (avalia a elegibilidade de todas as compras). Só é feita
        // quando a página não permite saber o total: página cheia ou além do fim, e uma vez por busca.
        if ($linhas->isNotEmpty() && $linhas->count() < $porPagina) {
            $this->compraSelecionarTotal = ($this->compraSelecionarPagina - 1) * $porPagina + $linhas->count();
        } elseif ($linhas->isEmpty() && $this->compraSelecionarPagina === 1) {
            $this->compraSelecionarTotal = 0;
        } elseif ($linhas->isEmpty() || $this->compraSelecionarTermoContado !== $term) {
            $this->compraSelecionarTotal = (int) $query->count();
            $this->compraSelecionarTermoContado = $term;
            $totalPages = max(1, (int) ceil($this->compraSelecionarTotal / $porPagina));

            if ($this->compraSelecionarPagina > $totalPages) {
                $this->compraSelecionarPagina = $totalPages;
                $linhas = $buscarPagina();
            }
        }

        $this->compraSelecionarResults = $linhas
            ->map(fn (Compra $compra): array => [
                'id' => (int) $compra->id,
                'numero' => (string) $compra->numero,
                'numero_nota' => (string) ($compra->numero_nota ?? '—'),
                'data' => $compra->data_entrada?->format('d/m/Y')
                    ?? $compra->data_emissao?->format('d/m/Y')
                    ?? '—',
                'fornecedor' => (string) ($compra->fornecedor?->nome_razao ?? '—'),
                'total' => ErpMoney::formatBr((float) $compra->total),
                'status' => Compra::statusLabels()[$compra->status] ?? mb_strtoupper((string) $compra->status, 'UTF-8'),
            ])
            ->all();
    }

    public function searchCompras(): void
    {
        if (! $this->lancamentoEditavel()) {
            $this->compraLookupResults = [];
            $this->compraLookupOpen = false;

            return;
        }

        $term = trim($this->compraSearch !== '' ? $this->compraSearch : $this->formCompraNumero);

        if (mb_strlen($term) < 1) {
            $this->compraLookupResults = [];
            $this->compraLookupOpen = false;

            return;
        }

        $like = '%'.mb_strtoupper($term, 'UTF-8').'%';

        $query = app(CompraDevolucaoIndicadorService::class)
            ->queryComprasElegiveis(ErpContext::currentEmpresaId())
            ->with('fornecedor:id,nome_razao')
            ->where(function ($q) use ($like, $term): void {
                $q->where('numero', 'like', $like);
                if (is_numeric($term) && ltrim($term, '0') !== '') {
                    $q->orWhere('numero', 'like', '%'.ltrim($term, '0').'%');
                }
                $q->orWhereHas('fornecedor', fn ($f) => $f->where('nome_razao', 'like', $like));
            })
            ->orderByDesc('data_entrada')
            ->orderByDesc('id')
            ->limit(20);

        $this->compraLookupResults = $query->get(self::COLUNAS_SELECAO_COMPRA)->map(fn (Compra $compra): array => [
            'id' => (int) $compra->id,
            'numero' => (string) $compra->numero,
            'data' => $compra->data_entrada?->format('d/m/Y')
                ?? $compra->data_emissao?->format('d/m/Y')
                ?? '',
            'fornecedor' => (string) ($compra->fornecedor?->nome_razao ?? '—'),
            'total' => ErpMoney::formatBr((float) $compra->total),
        ])->all();

        $this->compraLookupOpen = $this->compraLookupResults !== [];
    }

    public function selectCompra(int $id): void
    {
        $this->compraLookupOpen = false;
        $this->compraLookupResults = [];
        $this->closeCompraSelecionarModal();
        // Empresa, status fechada e saldo devolvível são validados em importarCompra().
        $this->importarCompra($id);
    }

    public function importarCompra(?int $compraId = null): void
    {
        if (! $this->lancamentoEditavel()) {
            return;
        }

        // Única regra de elegibilidade (lista, pesquisa e Enter): empresa atual,
        // compra finalizada e com saldo devolvível.
        $query = app(CompraDevolucaoIndicadorService::class)
            ->queryComprasElegiveis(ErpContext::currentEmpresaId())
            ->with(['itens.product:id,codigo,descricao', 'itens.notaFornecedorItem', 'fornecedor:id,nome_razao', 'empresa']);

        $compra = null;

        if ($compraId) {
            $compra = $query->whereKey($compraId)->first();
        } elseif (filled($this->formCompraNumero)) {
            $numero = trim($this->formCompraNumero);

            $compra = $query
                ->where(function ($q) use ($numero): void {
                    $q->where('numero', $numero);
                    if (is_numeric($numero)) {
                        $q->orWhere('numero', str_pad($numero, 6, '0', STR_PAD_LEFT))
                            ->orWhere('numero', ltrim($numero, '0'));
                    }
                })
                ->orderByDesc('id')
                ->first();
        }

        if (! $compra) {
            Notification::make()
                ->title('Compra não encontrada ou não elegível para devolução.')
                ->body('Somente compras finalizadas da empresa atual, com saldo a devolver.')
                ->warning()
                ->send();

            return;
        }

        $fiscalDevolucao = app(\App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService::class);

        $this->formCompraId = (int) $compra->id;
        $this->formCompraNumero = (string) $compra->numero;
        $this->formFornecedorId = $compra->fornecedor_id ? (int) $compra->fornecedor_id : null;
        $this->formFornecedor = (string) ($compra->fornecedor?->nome_razao ?? '—');

        if ($compra->empresa) {
            $this->formEmpresaId = (int) $compra->empresa_id;
            $this->formEmpresa = (string) (
                $compra->empresa->fantasia
                ?: $compra->empresa->nome
                ?: $compra->empresa->razao_social
                ?: '—'
            );
        }

        // Saldo já devolvido de todos os itens em 2 consultas (não 2 por item).
        $jaDevolvidas = $fiscalDevolucao->quantidadesJaDevolvidas(
            $compra->itens,
            $this->lancamentoId ? (int) $this->lancamentoId : null,
        );

        $this->formItens = $compra->itens->values()->map(function ($item) use ($fiscalDevolucao, $jaDevolvidas): ?array {
            // qtd_original = nota_fornecedor_itens.quantidade quando houver vínculo
            $qtdOriginal = $fiscalDevolucao->quantidadeOriginal($item);
            $disponivel = $fiscalDevolucao->quantidadeDevolvivel(
                $item,
                $this->lancamentoId ? (int) $this->lancamentoId : null,
                $jaDevolvidas[(int) $item->id] ?? 0.0,
            );

            if ($disponivel <= 0) {
                return null;
            }

            $preco = round((float) $item->valor_unitario, 4);

            return [
                'id' => null,
                'compra_item_id' => (int) $item->id,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'produto_codigo' => (string) ($item->product?->codigo ?? ''),
                'produto_descricao' => (string) ($item->product?->descricao ?? 'ITEM'),
                'qtd_comprada' => $qtdOriginal,
                'qtd' => $disponivel,
                'preco' => $preco,
                'total' => round($disponivel * $preco, 2),
            ];
        })->filter()->values()->all();

        if ($this->formItens === []) {
            Notification::make()
                ->title('Esta compra já foi totalmente devolvida.')
                ->warning()
                ->send();

            $this->formCompraId = null;
            $this->formCompraNumero = '';
            $this->formFornecedorId = null;
            $this->formFornecedor = '';
            $this->formItens = [];
            $this->formTotal = 0;

            return;
        }

        $this->recalcularTotais();
        $this->compraLookupOpen = false;
        $this->compraLookupResults = [];
        $this->selectedItemIndex = $this->formItens !== [] ? 0 : null;

        Notification::make()
            ->title('Itens da compra importados.')
            ->success()
            ->send();
    }

    public function updateItemQtd(int $index, mixed $qtd): void
    {
        if (! isset($this->formItens[$index]) || ! $this->lancamentoEditavel() || $this->compraSelecionarModalOpen) {
            return;
        }

        $valor = is_numeric($qtd)
            ? (float) $qtd
            : ErpMoney::parseBr($qtd, 3);

        $max = round((float) ($this->formItens[$index]['qtd_comprada'] ?? 0), 4);
        $compraItemId = (int) ($this->formItens[$index]['compra_item_id'] ?? 0);

        if ($compraItemId > 0) {
            $compraItem = CompraItem::query()->with('notaFornecedorItem')->find($compraItemId);

            if ($compraItem) {
                $max = app(\App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService::class)
                    ->quantidadeDevolvivel(
                        $compraItem,
                        $this->lancamentoId ? (int) $this->lancamentoId : null,
                    );
            }
        }

        if ($valor < 0) {
            $valor = 0;
        }

        if (round($valor, 3) > $max) {
            Notification::make()
                ->title('Quantidade acima do saldo disponível.')
                ->body(sprintf(
                    '%s: informado %s, disponível %s. A quantidade foi ajustada para o saldo.',
                    (string) ($this->formItens[$index]['produto_descricao'] ?? 'Item'),
                    number_format($valor, 3, ',', '.'),
                    number_format($max, 3, ',', '.'),
                ))
                ->warning()
                ->send();

            $valor = $max;
        }

        $preco = round((float) ($this->formItens[$index]['preco'] ?? 0), 4);
        $this->formItens[$index]['qtd'] = round($valor, 3);
        $this->formItens[$index]['total'] = round($valor * $preco, 2);
        $this->recalcularTotais();
    }

    public function removeItem(int $index): void
    {
        if (! isset($this->formItens[$index]) || ! $this->lancamentoEditavel() || $this->compraSelecionarModalOpen) {
            return;
        }

        unset($this->formItens[$index]);
        $this->formItens = array_values($this->formItens);
        $this->selectedItemIndex = $this->formItens !== []
            ? min($index, count($this->formItens) - 1)
            : null;
        $this->recalcularTotais();
    }

    public function selectItem(int $index): void
    {
        if (! isset($this->formItens[$index])) {
            return;
        }

        $this->selectedItemIndex = $index;
    }

    public function removeSelectedItem(): void
    {
        if ($this->selectedItemIndex === null) {
            return;
        }

        $this->removeItem($this->selectedItemIndex);
    }

    public function recalcularTotais(): void
    {
        $total = 0.0;

        foreach ($this->formItens as $row) {
            $total += (float) ($row['total'] ?? 0);
        }

        $this->formTotal = round($total, 2);
    }

    public function saveLancamento(bool $finalizar = false): void
    {
        // Atalhos F2/F3 do lançamento não valem com a seleção de compra aberta por cima.
        if ($this->compraSelecionarModalOpen || ! $this->lancamentoModalOpen) {
            return;
        }

        $permission = $this->lancamentoId
            ? 'devolucoes_compra.update'
            : 'devolucoes_compra.create';

        if (! ErpAccess::authorizeOrNotify(Auth::user(), $permission)) {
            return;
        }

        if ($this->formSituacao !== DevolucaoCompra::SITUACAO_ABERTA && $this->lancamentoId) {
            Notification::make()
                ->title('Somente devolução aberta pode ser gravada.')
                ->warning()
                ->send();

            return;
        }

        if (! $this->formCompraId) {
            Notification::make()->title('Informe e importe a compra de origem.')->warning()->send();

            return;
        }

        // Do navegador só vale compra de origem + quantidades. Empresa, fornecedor, produto,
        // preço, total e saldo são recalculados/validados no servidor (GravarDevolucaoCompraService).
        $qtdPorItem = [];
        foreach ($this->formItens as $row) {
            $compraItemId = filled($row['compra_item_id'] ?? null) ? (int) $row['compra_item_id'] : 0;
            $qtd = round((float) ($row['qtd'] ?? 0), 3);

            if ($compraItemId <= 0 || $qtd <= 0) {
                continue;
            }

            $qtdPorItem[$compraItemId] = round(($qtdPorItem[$compraItemId] ?? 0) + $qtd, 3);
        }

        if ($qtdPorItem === []) {
            Notification::make()->title('Informe ao menos um item com quantidade.')->warning()->send();

            return;
        }

        try {
            $gravarService = app(GravarDevolucaoCompraService::class);
            $record = $gravarService->gravar(
                $this->lancamentoId ? (int) $this->lancamentoId : null,
                (int) $this->formCompraId,
                $qtdPorItem,
                [
                    'data' => $this->formData,
                    'observacoes' => $this->formObservacoes,
                    'troca_em_garantia' => (bool) $this->formTrocaEmGarantia,
                ],
                ErpContext::currentEmpresaId(),
                Auth::id() ? (int) Auth::id() : null,
            );
        } catch (DomainException $exception) {
            Notification::make()
                ->title('Não foi possível salvar a devolução.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Não foi possível salvar a devolução.')
                ->body('Erro inesperado. Verifique os dados e tente novamente.')
                ->danger()
                ->send();

            return;
        }

        foreach ($gravarService->avisos() as $aviso) {
            Notification::make()
                ->title('Atenção: outras devoluções abertas.')
                ->body($aviso)
                ->warning()
                ->send();
        }

        $recordId = (int) $record->id;
        $this->lancamentoId = $recordId;
        $this->formTotal = round((float) $record->total, 2);

        if ($finalizar) {
            try {
                $finalizarService = new FinalizarDevolucaoCompraService();
                $finalizarService->finalizar($record);
                $this->formSituacao = DevolucaoCompra::SITUACAO_FINALIZADA;
            } catch (DomainException $exception) {
                Notification::make()
                    ->title('Devolução gravada, mas não finalizada.')
                    ->body($exception->getMessage())
                    ->warning()
                    ->send();

                $this->resetTable();

                return;
            } catch (\Throwable $exception) {
                report($exception);

                Notification::make()
                    ->title('Devolução gravada, mas falhou ao finalizar.')
                    ->body('Erro inesperado. Verifique o estoque e tente novamente.')
                    ->danger()
                    ->send();

                $this->resetTable();

                return;
            }

            Notification::make()
                ->title('Devolução finalizada.')
                ->body($finalizarService->descricaoResultado() ?: 'Devolução finalizada com sucesso.')
                ->success()
                ->send();

            $this->closeLancamentoModal();
            $this->clearListSelection();
            $this->resetTable();

            return;
        }

        Notification::make()
            ->title('Devolução gravada com sucesso!')
            ->success()
            ->send();

        $this->closeLancamentoModal();
        $this->clearListSelection();
        $this->resetTable();
    }

    public function finalizeLancamento(): void
    {
        $this->saveLancamento(true);
    }

    protected function resetLancamentoForm(): void
    {
        $this->lancamentoId = null;
        $this->formCompraNumero = '';
        $this->formEmpresa = '';
        $this->formFornecedor = '';
        $this->formObservacoes = '';
        $this->formTrocaEmGarantia = false;
        $this->formData = '';
        $this->formSituacao = DevolucaoCompra::SITUACAO_ABERTA;
        $this->formItens = [];
        $this->formTotal = 0.0;
        $this->compraSearch = '';
        $this->compraLookupOpen = false;
        $this->compraLookupResults = [];
        $this->compraSelecionarModalOpen = false;
        $this->compraSelecionarBusca = '';
        $this->compraSelecionarPagina = 1;
        $this->compraSelecionarTotal = 0;
        $this->compraSelecionarTermoContado = null;
        $this->compraSelecionarResults = [];
        $this->formCompraId = null;
        $this->formFornecedorId = null;
        $this->formEmpresaId = null;
        $this->selectedItemIndex = null;
    }
}
