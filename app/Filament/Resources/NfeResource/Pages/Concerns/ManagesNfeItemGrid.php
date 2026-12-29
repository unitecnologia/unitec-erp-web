<?php

namespace App\Filament\Resources\NfeResource\Pages\Concerns;

use Unitec\FiscalEngine\Util\XmlHelper;

use App\Models\Cfop;
use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\Product;
use App\Support\Erp\DescontoReaisItemCalculator;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\EstoqueNegativoPolicy;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\Nfe\NfeCalculoService;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

trait ManagesNfeItemGrid
{
    public string $nfeItemCodigoInput = '';

    public string $nfeItemProdutoSearch = '';

    public ?int $nfeItemPendingProductId = null;

    public string $nfeItemEntryCfop = '';

    public string $nfeItemEntryCst = '';

    public string $nfeItemEntryPreco = '';

    public string $nfeItemEntryQtd = '1,000';

    public string $nfeItemEntryUnidade = 'UN';

    public string $nfeItemEntryTotalDisplay = '';

    public string $nfeItemEntryDesconto = '0,00';

    public string $nfeItemEntryOutros = '0,00';

    public bool $nfeDescontoModalOpen = false;

    public bool $nfeInfoAdicionaisModalOpen = false;

    public ?int $nfeInfoAdicionaisRowIndex = null;

    public string $nfeInfoAdicionaisDraft = '';

    /** @var array{index: int, field: string}|null */
    public ?array $nfeImpostoCalcHint = null;

    /** @var 'form'|'grid'|null */
    public ?string $nfeItemAjusteAlvo = null;

    public ?int $nfeItemAjusteRowIndex = null;

    /** @var 'desconto'|'acrescimo' */
    public string $nfeItemAjusteTipo = 'desconto';

    /** @var 'percentual'|'valor' */
    public string $nfeItemAjusteModo = 'percentual';

    public string $nfeItemAjusteValor = '0,00';

    public bool $nfeProdutoLookupOpen = false;

    /** @var array<int, array<string, mixed>> */
    public array $nfeProdutoResults = [];

    public ?int $nfeSelectedProdutoIndex = null;

    public ?string $nfeProdutoPreviewFotoUrl = null;

    public ?string $nfeSelectedRowFotoUrl = null;

    public ?int $nfeItemDeleteConfirmIndex = null;

    public function selectNfeRow(int $index): void
    {
        if ($index >= 0 && $index < count($this->nfeModalRows)) {
            $this->nfeSelectedRowIndex = $index;
            $this->syncNfeSelectedRowFotoFromGrid();
        }
    }

    public function moveNfeSelectedRow(int $delta): void
    {
        if ($this->nfeModalRows === [] || $delta === 0) {
            return;
        }

        $count = count($this->nfeModalRows);
        $index = min(max(0, (int) $this->nfeSelectedRowIndex), $count - 1);
        $newIndex = max(0, min($count - 1, $index + $delta));

        if ($newIndex === $index) {
            return;
        }

        $this->selectNfeRow($newIndex);
        $this->dispatch('erp-nfe-scroll-item-selection');
    }

    public function updatedNfeSelectedRowIndex(): void
    {
        $this->syncNfeSelectedRowFotoFromGrid();
    }

    public function requestDeleteNfeSelectedItem(): void
    {
        if ($this->nfeModalRows === []) {
            return;
        }

        $index = min(max(0, (int) $this->nfeSelectedRowIndex), count($this->nfeModalRows) - 1);
        $this->requestDeleteNfeItem($index);
    }

    public function requestDeleteNfeItem(int $index): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        if (! isset($this->nfeModalRows[$index])) {
            Notification::make()
                ->title('Selecione um item para excluir.')
                ->warning()
                ->send();

            return;
        }

        $this->nfeSelectedRowIndex = $index;
        $this->nfeItemDeleteConfirmIndex = $index;
        $this->dispatch('erp-nfe-item-delete-opened');
    }

    public function confirmDeleteNfeItem(): void
    {
        if ($this->nfeItemDeleteConfirmIndex === null || ! isset($this->nfeModalRows[$this->nfeItemDeleteConfirmIndex])) {
            $this->nfeItemDeleteConfirmIndex = null;

            return;
        }

        $this->nfeSelectedRowIndex = $this->nfeItemDeleteConfirmIndex;
        $this->nfeItemDeleteConfirmIndex = null;
        $this->deleteNfeSelectedItem();
        $this->dispatch('erp-nfe-focus-item-produto');
    }

    public function cancelDeleteNfeItem(): void
    {
        $this->nfeItemDeleteConfirmIndex = null;
    }

    public function handleNfeItemCodigoEnter(): void
    {
        if (blank(trim($this->nfeItemCodigoInput))) {
            $this->dispatch('erp-nfe-focus-item-produto');

            return;
        }

        $this->submitNfeItemByCodigo(confirm: false);
        $this->dispatch('erp-nfe-focus-item-quantidade');
    }

    public function confirmarNfeInclusaoProduto(?string $termFromInput = null): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        // Enter manda o valor do input (evita perder o código pelo debounce do wire:model).
        if ($termFromInput !== null) {
            $fromInput = mb_strtoupper(trim($termFromInput), 'UTF-8');

            if ($fromInput !== '') {
                $this->nfeItemProdutoSearch = $fromInput;
            }
        }

        $term = mb_strtoupper(trim($this->nfeItemProdutoSearch), 'UTF-8');

        if ($term === '') {
            Notification::make()->title('Informe o código, barras ou nome do produto.')->warning()->send();
            $this->dispatch('erp-nfe-focus-item-produto');

            return;
        }

        // Já confirmado (campo mostra a descrição): só avança para quantidade.
        if ($this->nfeItemPendingProductId !== null) {
            $pendingNome = $this->nfePendingProductNome();

            if ($pendingNome !== '' && $term === $pendingNome) {
                $this->dispatch('erp-nfe-focus-item-quantidade');

                return;
            }
        }

        $this->nfeItemProdutoSearch = $term;
        $this->nfeItemCodigoInput = $term;

        // Código/barras exato tem prioridade (leitor / Enter rápido).
        $byCodigo = $this->findNfeProductByCodigo($term);

        if ($byCodigo) {
            $this->stageNfeProductForEntry($byCodigo);

            return;
        }

        // Código numérico sem match exato: não confirma sugestão "parecida" (ex.: 13 → 133).
        if ($this->nfeTermLooksLikeProductCode($term)) {
            $this->nfeProdutoLookupOpen = true;
            $this->refreshNfeProdutoResults();

            Notification::make()
                ->title('Código não encontrado.')
                ->body('Nenhum produto com o código "'.$term.'". Digite o nome para buscar por descrição.')
                ->warning()
                ->send();
            $this->dispatch('erp-nfe-focus-item-produto');

            return;
        }

        // Lista aberta por nome: confirma a sugestão selecionada (↑ ↓ + Enter).
        if ($this->nfeProdutoLookupOpen && $this->nfeProdutoResults !== []) {
            $index = $this->nfeSelectedProdutoIndex;

            if ($index === null || ! isset($this->nfeProdutoResults[$index])) {
                $index = 0;
            }

            $this->selectNfeProdutoResult((int) $index);

            return;
        }

        $this->nfeProdutoLookupOpen = true;
        $this->refreshNfeProdutoResults();

        if ($this->nfeProdutoResults === []) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->body('Verifique o código, barras ou nome informado.')
                ->warning()
                ->send();
            $this->dispatch('erp-nfe-focus-item-produto');

            return;
        }

        if (count($this->nfeProdutoResults) === 1) {
            $this->selectNfeProdutoResult(0);

            return;
        }

        $this->nfeSelectedProdutoIndex = 0;
        $this->syncNfeProdutoPreviewFotoFromSelection();
        Notification::make()->title('Selecione o produto na lista (↑ ↓ + Enter).')->info()->send();
        $this->dispatch('erp-nfe-focus-item-produto');
    }

    public function focoNfeInclusaoPrecoAposQtd(?string $qtdFromInput = null): void
    {
        if ($qtdFromInput !== null && trim($qtdFromInput) !== '') {
            $this->nfeItemEntryQtd = trim($qtdFromInput);
        }

        if ($this->nfeItemPendingProductId === null) {
            $this->confirmarNfeInclusaoProduto();

            return;
        }

        $qtd = ErpMoney::tryParseBr($this->nfeItemEntryQtd, 3);

        if ($qtd === null || $qtd <= 0) {
            Notification::make()->title('Quantidade inválida.')->warning()->send();
            $this->dispatch('erp-nfe-focus-item-quantidade');

            return;
        }

        $this->nfeItemEntryQtd = ErpMoney::formatBr($qtd, 3);
        $this->recalcNfeEntryRowPreview();
        $this->dispatch('erp-nfe-focus-item-preco');
    }

    public function confirmarNfeInclusaoPreco(?string $precoFromInput = null): void
    {
        if ($precoFromInput !== null && trim($precoFromInput) !== '') {
            $this->nfeItemEntryPreco = trim($precoFromInput);
        }

        if ($this->nfeItemPendingProductId === null) {
            $this->confirmarNfeInclusaoProduto();

            return;
        }

        $preco = ErpMoney::tryParseBr($this->nfeItemEntryPreco, 3);

        if ($preco === null || $preco <= 0) {
            Notification::make()->title('Informe o valor unitário.')->warning()->send();
            $this->dispatch('erp-nfe-focus-item-preco');

            return;
        }

        $this->nfeItemEntryPreco = ErpMoney::formatBr($preco, 3);
        $this->confirmPendingNfeItemEntry();
    }

    public function abrirNfeModalDescontoItem(?string $origem = null): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        if ($this->nfeDescontoModalOpen) {
            return;
        }

        $precoForm = ErpMoney::parseBr($this->nfeItemEntryPreco, 3);
        $temForm = $this->nfeItemPendingProductId !== null && $precoForm > 0;
        $temGrid = $this->nfeModalRows !== []
            && array_key_exists((int) $this->nfeSelectedRowIndex, $this->nfeModalRows);

        // Ao lançar (produto na barra) → sempre o item em digitação.
        // Sem pendência → item selecionado na grade.
        if ($origem === 'grid') {
            if (! $temGrid) {
                Notification::make()
                    ->title('Selecione um item na grade para desconto/acréscimo.')
                    ->warning()
                    ->send();

                return;
            }
            $this->nfeItemAjusteAlvo = 'grid';
            $this->nfeItemAjusteRowIndex = (int) $this->nfeSelectedRowIndex;
        } elseif ($origem === 'form' || $temForm) {
            if (! $temForm) {
                Notification::make()
                    ->title('Informe o produto na barra de inclusão para aplicar desconto.')
                    ->warning()
                    ->send();

                return;
            }
            $this->nfeItemAjusteAlvo = 'form';
            $this->nfeItemAjusteRowIndex = null;
        } elseif ($temGrid) {
            $this->nfeItemAjusteAlvo = 'grid';
            $this->nfeItemAjusteRowIndex = (int) $this->nfeSelectedRowIndex;
        } else {
            Notification::make()
                ->title('Informe o produto (ou selecione um item) para desconto/acréscimo.')
                ->warning()
                ->send();

            return;
        }

        $seed = $this->seedNfeItemAjusteModal();
        $this->nfeItemAjusteTipo = $seed['tipo'];
        $this->nfeItemAjusteModo = 'percentual';
        $this->nfeItemAjusteValor = $seed['pct'];
        $this->nfeDescontoModalOpen = true;
        $this->dispatch('erp-nfe-focus-desconto-item');
    }

    public function fecharNfeModalDescontoItem(): void
    {
        $this->nfeDescontoModalOpen = false;
        $this->nfeItemAjusteAlvo = null;
        $this->nfeItemAjusteRowIndex = null;
    }

    /**
     * @return array{descricao: string, baseRaw: float, qtdRaw: float, tipo: string, pct: string, reais: string, modoReais: string}
     */
    public function getNfeItemAjusteModalProperty(): array
    {
        $ctx = $this->contextoNfeItemAjuste();
        $seed = $this->seedNfeItemAjusteModal();

        return [
            'descricao' => $ctx['descricao'] ?? '',
            'baseRaw' => (float) ($ctx['preco'] ?? 0),
            'qtdRaw' => (float) ($ctx['quantidade'] ?? 0),
            'tipo' => $seed['tipo'],
            'pct' => $seed['pct'],
            'reais' => $seed['reais'],
            'modoReais' => EmpresaParametros::descontoReaisItemModo(),
        ];
    }

    /**
     * @return array{tipo: string, pct: string, reais: string}
     */
    protected function seedNfeItemAjusteModal(): array
    {
        $ctx = $this->contextoNfeItemAjuste();
        $preco = (float) ($ctx['preco'] ?? 0);
        $qtd = (float) ($ctx['quantidade'] ?? 0);
        $bruto = max(0.0, round($preco * $qtd, 2));
        $ajuste = 0.0;
        $tipo = 'desconto';

        if ($this->nfeItemAjusteAlvo === 'form') {
            $desc = ErpMoney::parseBr($this->nfeItemEntryDesconto, 2);
            $acr = ErpMoney::parseBr($this->nfeItemEntryOutros, 2);
            if ($acr > 0.0001) {
                $tipo = 'acrescimo';
                $ajuste = $acr;
            } elseif ($desc > 0.0001) {
                $ajuste = $desc;
            }
        } elseif ($this->nfeItemAjusteAlvo === 'grid') {
            $index = $this->nfeItemAjusteRowIndex !== null
                ? (int) $this->nfeItemAjusteRowIndex
                : (int) $this->nfeSelectedRowIndex;
            if (isset($this->nfeModalRows[$index])) {
                $item = $this->nfeModalRows[$index];
                $desc = ErpMoney::parseBr($item['desconto'] ?? 0, 2);
                $acr = ErpMoney::parseBr($item['outros'] ?? 0, 2);
                if ($acr > 0.0001) {
                    $tipo = 'acrescimo';
                    $ajuste = $acr;
                } elseif ($desc > 0.0001) {
                    $ajuste = $desc;
                }
            }
        }

        $pct = $bruto > 0 && $ajuste > 0 ? round(($ajuste / $bruto) * 100, 2) : 0.0;

        return [
            'tipo' => $tipo,
            'pct' => ErpMoney::formatBr($pct, 2),
            'reais' => ErpMoney::formatBr($ajuste, 2),
        ];
    }

    public function abrirNfeInfoAdicionaisModal(int $index): void
    {
        if (! array_key_exists($index, $this->nfeModalRows)) {
            return;
        }

        $this->nfeInfoAdicionaisRowIndex = $index;
        $this->nfeInfoAdicionaisDraft = (string) ($this->nfeModalRows[$index]['info_adicionais'] ?? '');
        $this->nfeInfoAdicionaisModalOpen = true;
        $this->dispatch('erp-nfe-focus-info-adicionais');
    }

    public function fecharNfeInfoAdicionaisModal(): void
    {
        $this->nfeInfoAdicionaisModalOpen = false;
        $this->nfeInfoAdicionaisRowIndex = null;
        $this->nfeInfoAdicionaisDraft = '';
    }

    public function confirmarNfeInfoAdicionaisModal(): void
    {
        $index = $this->nfeInfoAdicionaisRowIndex;

        if ($index !== null && array_key_exists($index, $this->nfeModalRows)) {
            $original = trim($this->nfeInfoAdicionaisDraft);
            $sanitized = XmlHelper::sanitizeInfAdProd($original, 100);

            if ($original !== '' && $sanitized === '') {
                Notification::make()
                    ->title('Texto inválido para a SEFAZ.')
                    ->body('Remova quebras de linha e caracteres especiais (<, >, &, aspas, barra). Use texto corrido.')
                    ->warning()
                    ->send();
            }

            $this->nfeModalRows[$index]['info_adicionais'] = $sanitized;
        }

        $this->fecharNfeInfoAdicionaisModal();
    }

    public function carregarNfeInfoAdicionaisDoProduto(): void
    {
        $index = $this->nfeInfoAdicionaisRowIndex;

        if ($index === null || ! array_key_exists($index, $this->nfeModalRows)) {
            return;
        }

        $productId = (int) ($this->nfeModalRows[$index]['product_id'] ?? 0);

        if ($productId <= 0) {
            Notification::make()
                ->title('Item sem produto vinculado.')
                ->warning()
                ->send();

            return;
        }

        $product = Product::query()->find($productId);

        if (! $product) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->warning()
                ->send();

            return;
        }

        $texto = XmlHelper::sanitizeInfAdProd(trim((string) ($product->info_adicionais ?? '')), 100);

        if ($texto === '') {
            Notification::make()
                ->title('O cadastro deste produto não possui informações adicionais.')
                ->info()
                ->send();

            return;
        }

        $this->nfeInfoAdicionaisDraft = mb_substr($texto, 0, 100);
        $this->dispatch('erp-nfe-focus-info-adicionais');
    }

    public function handleNfeModalEscape(): void
    {
        if ($this->nfeAjusteEstornoBuscaOpen ?? false) {
            $this->closeNfeAjusteModals();

            return;
        }

        if ($this->nfeAjusteTipoOpen ?? false) {
            $this->closeNfeAjusteTipoModal();

            return;
        }

        if ($this->nfeInfoAdicionaisModalOpen) {
            $this->fecharNfeInfoAdicionaisModal();

            return;
        }

        if ($this->nfeDescontoModalOpen) {
            $this->fecharNfeModalDescontoItem();

            return;
        }

        if ($this->nfeNaturezaSugestoesOpen) {
            $this->fecharNfeSugestoesNatureza();

            return;
        }

        if ($this->nfeClienteSugestoesOpen) {
            $this->fecharNfeSugestoesCliente();

            return;
        }

        if ($this->overlayProductOpen ?? false) {
            $this->closeProductOverlay();

            return;
        }

        if ($this->overlayPersonOpen ?? false) {
            $this->closePersonOverlay();

            return;
        }

        if ($this->transportadoraModalOpen ?? false) {
            $this->closeTransportadoraModal();

            return;
        }

        if ($this->nfeTransportadoraSugestoesOpen) {
            $this->fecharNfeSugestoesTransportadora();

            return;
        }

        if (($this->embedsInPdv ?? false) && filled($this->nfeFiscalOverlayTitulo ?? null)) {
            $this->closeNfeFiscalOverlay();

            return;
        }

        $this->closeNfeModal();
    }

    public function confirmarNfeItemAjuste(
        ?string $valorInformado = null,
        ?string $modoEntrada = null,
        ?string $tipoInformado = null,
    ): void {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            $this->fecharNfeModalDescontoItem();

            return;
        }

        if ($tipoInformado !== null && $tipoInformado !== '') {
            $this->nfeItemAjusteTipo = $tipoInformado === 'acrescimo' ? 'acrescimo' : 'desconto';
        }
        if ($modoEntrada !== null && $modoEntrada !== '') {
            $this->nfeItemAjusteModo = $modoEntrada === 'valor' ? 'valor' : 'percentual';
        }
        if ($valorInformado !== null && trim($valorInformado) !== '') {
            $raw = preg_replace('/[^\d,.\-]/', '', $valorInformado) ?? '';
            $this->nfeItemAjusteValor = $raw === '' ? '0,00' : $raw;
        }

        $ctx = $this->contextoNfeItemAjuste();

        if ($ctx === null) {
            $this->fecharNfeModalDescontoItem();

            return;
        }

        $calc = $this->calcularNfeItemAjuste($ctx['preco'], $ctx['quantidade']);
        $ajusteLinha = (float) $calc['ajusteLinha'];

        if ($this->nfeItemAjusteTipo === 'desconto' && $calc['novoPreco'] < 0) {
            Notification::make()->title('Desconto inválido.')->warning()->send();

            return;
        }

        if (abs($ajusteLinha) < 0.005) {
            Notification::make()->title('Informe um valor de desconto/acréscimo.')->warning()->send();

            return;
        }

        $alvo = $this->nfeItemAjusteAlvo;
        $tipo = $this->nfeItemAjusteTipo;
        $this->nfeDescontoModalOpen = false;

        if ($alvo === 'form') {
            if ($tipo === 'desconto') {
                $this->nfeItemEntryDesconto = ErpMoney::formatBr($ajusteLinha, 2);
                $this->nfeItemEntryOutros = '0,00';
            } else {
                $this->nfeItemEntryOutros = ErpMoney::formatBr($ajusteLinha, 2);
                $this->nfeItemEntryDesconto = '0,00';
            }

            $this->recalcNfeEntryRowPreview();
            $this->fecharNfeModalDescontoItem();
            // Lança na grade com DESC./ACRE. (não unifica linha com ajuste).
            $this->confirmPendingNfeItemEntry();
        } else {
            $index = $this->nfeItemAjusteRowIndex !== null
                ? (int) $this->nfeItemAjusteRowIndex
                : (int) $this->nfeSelectedRowIndex;

            if (! isset($this->nfeModalRows[$index])) {
                $this->fecharNfeModalDescontoItem();

                return;
            }

            if ($tipo === 'desconto') {
                $this->nfeModalRows[$index]['desconto'] = ErpMoney::formatBr($ajusteLinha, 2);
                $this->nfeModalRows[$index]['outros'] = ErpMoney::formatBr(0, 2);
            } else {
                $this->nfeModalRows[$index]['outros'] = ErpMoney::formatBr($ajusteLinha, 2);
                $this->nfeModalRows[$index]['desconto'] = ErpMoney::formatBr(0, 2);
            }

            $this->recalculateNfeTotais();
            $this->fecharNfeModalDescontoItem();
        }

        Notification::make()
            ->title($tipo === 'acrescimo' ? 'Acréscimo aplicado.' : 'Desconto aplicado.')
            ->body('Valor: R$ '.ErpMoney::formatBr($ajusteLinha, 2))
            ->success()
            ->send();
    }

    /**
     * @return array{descricao: string, preco: float, quantidade: float}|null
     */
    protected function contextoNfeItemAjuste(): ?array
    {
        if ($this->nfeItemAjusteAlvo === 'form' && $this->nfeItemPendingProductId) {
            return [
                'descricao' => (string) $this->nfeItemProdutoSearch,
                'preco' => ErpMoney::parseBr($this->nfeItemEntryPreco, 3),
                'quantidade' => max(0.0, ErpMoney::parseBr($this->nfeItemEntryQtd, 3)),
            ];
        }

        if ($this->nfeItemAjusteAlvo === 'grid') {
            $index = $this->nfeItemAjusteRowIndex !== null
                ? (int) $this->nfeItemAjusteRowIndex
                : (int) $this->nfeSelectedRowIndex;

            if (! isset($this->nfeModalRows[$index])) {
                return null;
            }

            $item = $this->nfeModalRows[$index];

            return [
                'descricao' => (string) ($item['descricao'] ?? ''),
                'preco' => ErpMoney::parseBr($item['valor_unitario'] ?? 0, 3),
                'quantidade' => ErpMoney::parseBr($item['quantidade'] ?? 0, 3),
            ];
        }

        return null;
    }

    /**
     * @return array{base: float, deltaUnit: float, ajusteLinha: float, novoPreco: float, total: float}
     */
    protected function calcularNfeItemAjuste(float $base, float $quantidade): array
    {
        // NF-e: R$ digitado = vDesc/vOutro da linha (sempre total da linha).
        return DescontoReaisItemCalculator::calcular(
            $base,
            $quantidade,
            ErpMoney::parseBr($this->nfeItemAjusteValor, 2),
            $this->nfeItemAjusteTipo,
            $this->nfeItemAjusteModo,
            EmpresaParametros::DESCONTO_REAIS_ITEM_LINHA,
        );
    }

    public function handleNfeItemProdutoEnter(?string $term = null): void
    {
        if ($term !== null) {
            $term = mb_strtoupper(trim($term), 'UTF-8');

            if ($term !== '' && $term !== $this->nfeItemProdutoSearch) {
                $this->nfeItemProdutoSearch = $term;
            }
        }

        if ($this->nfeProdutoLookupOpen && $this->nfeProdutoResults !== []) {
            if (count($this->nfeProdutoResults) === 1) {
                $this->selectNfeProdutoResult(0);
                $this->confirmPendingNfeItemEntry();

                return;
            }

            if ($this->nfeSelectedProdutoIndex !== null && isset($this->nfeProdutoResults[$this->nfeSelectedProdutoIndex])) {
                $this->confirmNfeProdutoSelection();
                $this->confirmPendingNfeItemEntry();

                return;
            }

            return;
        }

        if ($this->nfeItemPendingProductId !== null) {
            $this->closeNfeProdutoLookup();
            $this->confirmPendingNfeItemEntry();

            return;
        }

        $this->submitNfeItemProdutoSearch(confirm: true);
    }

    public function advanceNfeEntryField(string $from): void
    {
        if ($this->nfeItemPendingProductId === null) {
            return;
        }

        match ($from) {
            'cfop' => $this->dispatch('erp-nfe-focus-item-cst'),
            'cst' => $this->dispatch('erp-nfe-focus-item-preco'),
            'preco' => $this->dispatch('erp-nfe-focus-item-quantidade'),
            'qtd' => $this->dispatch('erp-nfe-focus-item-unidade'),
            'unid' => $this->confirmPendingNfeItemEntry(),
            default => null,
        };
    }

    public function submitNfeItemByCodigo(bool $confirm = false): void
    {
        $codigo = mb_strtoupper(trim($this->nfeItemCodigoInput), 'UTF-8');

        if ($codigo === '') {
            return;
        }

        $product = $this->findNfeProductByCodigo($codigo);

        if (! $product) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->body('Verifique o código informado.')
                ->warning()
                ->send();
            $this->dispatch('erp-nfe-focus-item-codigo');

            return;
        }

        $this->stageNfeProductForEntry($product);

        if ($confirm) {
            $this->confirmPendingNfeItemEntry();
        }
    }

    public function updatedNfeItemProdutoSearch(string $value): void
    {
        // Não usa trim() aqui: remove espaços enquanto digita ("HOT " → "HOT") e o cursor volta.
        $upper = mb_strtoupper($value, 'UTF-8');
        $term = trim($upper);

        if ($this->nfeItemProdutoSearch !== $upper) {
            $this->nfeItemProdutoSearch = $upper;
        }

        // Produto já confirmado e campo ainda com a descrição: não limpa preço/qtde.
        if ($this->nfeItemPendingProductId !== null) {
            $pendingNome = $this->nfePendingProductNome();

            if ($term === '' || ($pendingNome !== '' && $term === $pendingNome)) {
                $this->closeNfeProdutoLookup();

                return;
            }

            // Digitou algo diferente da descrição confirmada → nova busca.
            $this->clearNfePendingKeepSearchTerm();
        }

        if ($term === '') {
            $this->closeNfeProdutoLookup();
            $this->nfeProdutoResults = [];
            $this->nfeSelectedProdutoIndex = null;

            return;
        }

        $this->nfeProdutoLookupOpen = true;
        $this->refreshNfeProdutoResults();
    }

    public function openNfeProdutoLookup(): void
    {
        $term = trim($this->nfeItemProdutoSearch);

        if ($term === '') {
            return;
        }

        if ($this->nfeItemPendingProductId !== null) {
            $pendingNome = $this->nfePendingProductNome();

            if ($pendingNome !== '' && mb_strtoupper($term, 'UTF-8') === $pendingNome) {
                return;
            }
        }

        $this->nfeProdutoLookupOpen = true;
        $this->refreshNfeProdutoResults();
    }

    protected function clearNfePendingKeepSearchTerm(): void
    {
        $this->nfeItemPendingProductId = null;
        $this->nfeItemCodigoInput = '';
        $this->nfeItemEntryCfop = '';
        $this->nfeItemEntryCst = '';
        $this->nfeItemEntryPreco = '';
        $this->nfeItemEntryQtd = '1,000';
        $this->nfeItemEntryUnidade = 'UN';
        $this->nfeItemEntryDesconto = '0,00';
        $this->nfeItemEntryOutros = '0,00';
        $this->nfeItemEntryTotalDisplay = '0,000';
    }

    protected function nfePendingProductNome(): string
    {
        if ($this->nfeItemPendingProductId === null) {
            return '';
        }

        $product = Product::query()->find($this->nfeItemPendingProductId);

        return $product ? mb_strtoupper(trim((string) $product->descricao), 'UTF-8') : '';
    }

    public function refreshNfeProdutoResults(): void
    {
        $term = mb_strtoupper(trim($this->nfeItemProdutoSearch), 'UTF-8');

        if ($term === '') {
            $this->nfeProdutoResults = [];
            $this->nfeSelectedProdutoIndex = null;
            $this->clearNfeProdutoPreviewFoto();

            return;
        }

        $buscaPorCodigo = $this->nfeTermLooksLikeProductCode($term);
        $tokens = $buscaPorCodigo
            ? [$term]
            : $this->nfeProdutoSearchTokens($term);
        $firstToken = $tokens[0] ?? $term;
        $reservas = app(EstoqueReservaService::class)->totaisReservadosAtivos(null);

        $produtos = Product::query()
            ->where('ativo', true)
            ->where(function ($query) use ($term, $buscaPorCodigo, $tokens): void {
                if ($buscaPorCodigo) {
                    // Digita só número/código: busca o código em si (não "contém" 13 em 133).
                    $query->where('codigo', $term)
                        ->orWhere('referencia', $term)
                        ->orWhere('codigo_barras', $term)
                        ->orWhere('codigo_barras_caixa', $term);

                    return;
                }

                // Busca inteligente: "HOT PETRO" casa cada palavra (AND), em qualquer ordem.
                foreach ($tokens as $token) {
                    $like = '%'.$this->escapeNfeProdutoLike($token).'%';
                    $query->where(function ($tokenQuery) use ($like): void {
                        $tokenQuery->where('codigo', 'like', $like)
                            ->orWhere('descricao', 'like', $like)
                            ->orWhere('referencia', 'like', $like)
                            ->orWhere('codigo_barras', 'like', $like)
                            ->orWhere('codigo_barras_caixa', 'like', $like);
                    });
                }
            })
            ->orderByRaw(
                'CASE WHEN codigo = ? THEN 0 WHEN codigo_barras = ? OR codigo_barras_caixa = ? OR referencia = ? THEN 1 WHEN descricao LIKE ? THEN 2 WHEN descricao LIKE ? THEN 3 ELSE 4 END',
                [$term, $term, $term, $term, $term.'%', $firstToken.'%'],
            )
            ->orderBy('descricao')
            ->limit(12)
            ->get(['id', 'codigo', 'descricao', 'preco_venda', 'estoque']);

        $this->nfeProdutoResults = $produtos
            ->map(function (Product $product) use ($reservas): array {
                $atual = (float) ($product->estoque ?? 0);
                $reservado = (float) ($reservas[$product->id] ?? 0);
                $preco = (float) ($product->preco_venda ?? 0);
                $nome = mb_strtoupper((string) ($product->descricao ?? ''), 'UTF-8');

                return [
                    'id' => (int) $product->id,
                    'codigo' => mb_strtoupper((string) ($product->codigo ?? ''), 'UTF-8'),
                    'descricao' => $nome,
                    'nome' => $nome,
                    'atual' => ErpMoney::formatBr($atual, 3),
                    'reservado' => ErpMoney::formatBr($reservado, 3),
                    'disponivel' => ErpMoney::formatBr($atual - $reservado, 3),
                    'preco' => ErpMoney::formatBr($preco, 2),
                ];
            })
            ->values()
            ->all();

        $this->nfeSelectedProdutoIndex = $this->nfeProdutoResults === [] ? null : 0;
        $this->syncNfeProdutoPreviewFotoFromSelection();
    }

    /**
     * @return list<string>
     */
    protected function nfeProdutoSearchTokens(string $term): array
    {
        $parts = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                $tokens[] = $part;
            }
        }

        return $tokens !== [] ? $tokens : [$term];
    }

    protected function escapeNfeProdutoLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Termo que parece código/barras (só dígitos): busca exata, sem LIKE %código%.
     */
    protected function nfeTermLooksLikeProductCode(string $term): bool
    {
        $term = trim($term);

        if ($term === '') {
            return false;
        }

        return ctype_digit($term);
    }

    public function selecionarNfeProdutoInclusao(int $id): void
    {
        $product = Product::query()->where('ativo', true)->find($id);

        if (! $product) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();

            return;
        }

        $this->stageNfeProductForEntry($product);
    }

    public function moveNfeProdutoSelection(int $delta): void
    {
        if (! $this->nfeProdutoLookupOpen || $this->nfeProdutoResults === []) {
            return;
        }

        $index = ($this->nfeSelectedProdutoIndex ?? 0) + $delta;
        $count = count($this->nfeProdutoResults);
        $this->nfeSelectedProdutoIndex = max(0, min($count - 1, $index));
        $this->syncNfeProdutoPreviewFotoFromSelection();
        $this->dispatch('erp-nfe-scroll-produto-selection');
    }

    public function selectNfeProdutoResult(int $index, bool $advanceToCfop = false): void
    {
        if (! isset($this->nfeProdutoResults[$index])) {
            return;
        }

        $this->nfeSelectedProdutoIndex = $index;
        $this->syncNfeProdutoPreviewFotoFromSelection();
        $this->confirmNfeProdutoSelection(advanceToCfop: $advanceToCfop);
    }

    public function confirmNfeProdutoSelection(bool $advanceToCfop = false): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        $index = $this->nfeSelectedProdutoIndex;

        if ($index === null || ! isset($this->nfeProdutoResults[$index])) {
            return;
        }

        $product = Product::query()->find($this->nfeProdutoResults[$index]['id']);

        if (! $product) {
            return;
        }

        $this->stageNfeProductForEntry($product, advanceToCfop: $advanceToCfop);
    }

    public function submitNfeItemProdutoSearch(bool $advanceToCfop = false, bool $confirm = false): void
    {
        $term = trim($this->nfeItemProdutoSearch);

        if ($term === '') {
            return;
        }

        $this->refreshNfeProdutoResults();

        if ($this->nfeProdutoResults === []) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->body('Verifique o código ou a descrição informada.')
                ->warning()
                ->send();
            $this->dispatch('erp-nfe-focus-item-produto');

            return;
        }

        if (count($this->nfeProdutoResults) === 1) {
            $this->selectNfeProdutoResult(0, advanceToCfop: $advanceToCfop && ! $confirm);

            if ($confirm) {
                $this->confirmPendingNfeItemEntry();
            }

            return;
        }

        if ($this->nfeSelectedProdutoIndex !== null && isset($this->nfeProdutoResults[$this->nfeSelectedProdutoIndex])) {
            $this->confirmNfeProdutoSelection(advanceToCfop: $advanceToCfop && ! $confirm);

            if ($confirm) {
                $this->confirmPendingNfeItemEntry();
            }

            return;
        }

        $this->nfeProdutoLookupOpen = true;
        $this->nfeSelectedProdutoIndex = 0;
        $this->dispatch('erp-nfe-focus-item-produto');
    }

    public function closeNfeProdutoLookup(): void
    {
        $this->nfeProdutoLookupOpen = false;
        $this->clearNfeProdutoPreviewFoto();
    }

    public function updatedNfeItemEntryQtd(): void
    {
        $this->recalcNfeEntryRowPreview();
    }

    public function updatedNfeItemEntryPreco(): void
    {
        $this->recalcNfeEntryRowPreview();
    }

    public function confirmPendingNfeItemEntry(): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            $this->clearNfeItemEntryRow();

            return;
        }

        if ($this->nfeItemPendingProductId === null) {
            return;
        }

        $product = Product::query()->find($this->nfeItemPendingProductId);

        if (! $product) {
            $this->clearNfeItemEntryRow();

            return;
        }

        $qtd = ErpMoney::parseBr($this->nfeItemEntryQtd, 3);

        if ($qtd <= 0) {
            Notification::make()->title('Informe a quantidade do item.')->warning()->send();
            $this->dispatch('erp-nfe-focus-item-quantidade');

            return;
        }

        if ($this->nfeBloqueiaLancamentoPorEstoque($product, $qtd)) {
            $this->dispatch('erp-nfe-focus-item-quantidade');

            return;
        }

        $cfop = trim($this->nfeItemEntryCfop);
        $preco = ErpMoney::parseBr($this->nfeItemEntryPreco, 3);
        $existingIndex = $this->findNfeModalRowIndexToUnify((int) $product->id, $cfop, $preco);

        if ($existingIndex !== null) {
            $existingQtd = ErpMoney::parseBr($this->nfeModalRows[$existingIndex]['quantidade'] ?? '0', 3);
            $this->nfeModalRows[$existingIndex]['quantidade'] = ErpMoney::formatBr($existingQtd + $qtd, 3);

            $existingDesconto = ErpMoney::parseBr($this->nfeModalRows[$existingIndex]['desconto'] ?? '0', 2);
            $entryDesconto = ErpMoney::parseBr($this->nfeItemEntryDesconto, 2);
            if ($entryDesconto > 0) {
                $this->nfeModalRows[$existingIndex]['desconto'] = ErpMoney::formatBr($existingDesconto + $entryDesconto, 2);
            }

            $existingOutros = ErpMoney::parseBr($this->nfeModalRows[$existingIndex]['outros'] ?? '0', 2);
            $entryOutros = ErpMoney::parseBr($this->nfeItemEntryOutros, 2);
            if ($entryOutros > 0) {
                $this->nfeModalRows[$existingIndex]['outros'] = ErpMoney::formatBr($existingOutros + $entryOutros, 2);
            }

            $this->nfeSelectedRowIndex = $existingIndex;
            $this->clearNfeItemEntryRow();
            $this->recalculateNfeTotais();
            $this->dispatch('erp-nfe-focus-item-codigo');

            return;
        }

        // Último lançado fica no topo (item 1), logo abaixo da barra de inclusão.
        array_unshift($this->nfeModalRows, [
            'key' => 'new-' . Str::uuid()->toString(),
            'product_id' => $product->id,
            'codigo' => (string) $product->codigo,
            'referencia' => trim((string) ($product->referencia ?? '')),
            'descricao' => mb_strtoupper(trim($this->nfeItemProdutoSearch), 'UTF-8'),
            'cfop' => $cfop,
            'quantidade' => ErpMoney::formatBr($qtd, 3),
            'valor_unitario' => ErpMoney::formatBr($preco, 3),
            'unidade' => mb_strtoupper(trim($this->nfeItemEntryUnidade) ?: 'UN', 'UTF-8'),
            'desconto' => ErpMoney::formatBr(ErpMoney::parseBr($this->nfeItemEntryDesconto, 2), 2),
            'outros' => ErpMoney::formatBr(ErpMoney::parseBr($this->nfeItemEntryOutros, 2), 2),
            'info_adicionais' => '',
        ]);

        $this->nfeModalRows = array_values($this->nfeModalRows);
        $this->nfeSelectedRowIndex = 0;
        $this->syncNfeSelectedRowFotoFromGrid();
        $this->clearNfeItemEntryRow();
        $this->recalculateNfeTotais();
        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    /**
     * Crítica no lançamento (igual Tela de Venda), quando bloqueio + NF-e baixa estoque.
     * Retorna true se bloqueou o lançamento.
     */
    protected function nfeBloqueiaLancamentoPorEstoque(Product $product, float $qtdAdicional): bool
    {
        if ($qtdAdicional <= 0 || $product->is_servico) {
            return false;
        }

        if (($this->nfeForm['movimento'] ?? 'saida') === 'entrada') {
            return false;
        }

        if (! EstoqueNegativoPolicy::ativo()) {
            return false;
        }

        $empresaId = $this->resolveEmpresaId();
        $empresa = $empresaId ? Empresa::query()->find($empresaId) : null;

        if (
            $empresa
            && Schema::hasColumn('empresas', 'param_fiscal_nfe_baixa_estoque')
            && ! (bool) ($empresa->param_fiscal_nfe_baixa_estoque ?? true)
        ) {
            return false;
        }

        $jaNaNota = 0.0;
        foreach ($this->nfeModalRows as $row) {
            if ((int) ($row['product_id'] ?? 0) === (int) $product->id) {
                $jaNaNota += ErpMoney::parseBr($row['quantidade'] ?? '0', 3);
            }
        }

        $estoqueId = null;
        if ($empresaId) {
            $estoqueId = Estoque::query()
                ->where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->orderBy('codigo')
                ->value('id');
            $estoqueId = $estoqueId ? (int) $estoqueId : null;
        }

        $disponivel = app(EstoqueReservaService::class)->disponivel($product, null, $estoqueId);

        if ($disponivel >= ($jaNaNota + $qtdAdicional)) {
            return false;
        }

        Notification::make()
            ->title(
                'Estoque insuficiente para '.$product->descricao
                .' (disponível: '.ErpMoney::formatBr($disponivel, 3).').'
                .' Bloqueio de estoque negativo está ativo.'
            )
            ->danger()
            ->send();

        return true;
    }

    /**
     * Mesmo produto + CFOP + preço unitário → soma quantidade na linha existente.
     */
    protected function findNfeModalRowIndexToUnify(int $productId, string $cfop, float $preco): ?int
    {
        if ($productId <= 0) {
            return null;
        }

        // Com desconto/acréscimo na inclusão, nunca unifica: o valor é da linha,
        // e somar qty+DESC. em item já lançado distorce o total.
        $entryDesconto = ErpMoney::parseBr($this->nfeItemEntryDesconto, 2);
        $entryOutros = ErpMoney::parseBr($this->nfeItemEntryOutros, 2);
        if ($entryDesconto > 0.0005 || $entryOutros > 0.0005) {
            return null;
        }

        $cfopNorm = preg_replace('/\D/', '', $cfop) ?: '';
        $precoNorm = round($preco, 3);

        foreach ($this->nfeModalRows as $index => $row) {
            if ((int) ($row['product_id'] ?? 0) !== $productId) {
                continue;
            }

            $rowDesconto = ErpMoney::parseBr($row['desconto'] ?? '0', 2);
            $rowOutros = ErpMoney::parseBr($row['outros'] ?? '0', 2);
            if ($rowDesconto > 0.0005 || $rowOutros > 0.0005) {
                continue;
            }

            $rowCfop = preg_replace('/\D/', '', (string) ($row['cfop'] ?? '')) ?: '';
            if ($cfopNorm !== '' && $rowCfop !== '' && $cfopNorm !== $rowCfop) {
                continue;
            }

            $rowPreco = round(ErpMoney::parseBr($row['valor_unitario'] ?? '0', 3), 3);
            if (abs($rowPreco - $precoNorm) > 0.0005) {
                continue;
            }

            return (int) $index;
        }

        return null;
    }

    public function resolveNfeItemProductFromCodigo(int $index): void
    {
        if (! isset($this->nfeModalRows[$index])) {
            return;
        }

        $codigo = mb_strtoupper(trim((string) ($this->nfeModalRows[$index]['codigo'] ?? '')), 'UTF-8');

        if ($codigo === '') {
            return;
        }

        $product = $this->findNfeProductByCodigo($codigo);

        if (! $product) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();

            return;
        }

        $qtd = ErpMoney::parseBr($this->nfeModalRows[$index]['quantidade'] ?? '1', 3);
        $this->applyProductToNfeRow($index, $product, max(0.0001, $qtd));
        $this->recalculateNfeTotais();
    }

    public function nfeItemGridEnter(int $index, string $field, mixed $value): void
    {
        $this->commitNfeItemGridField($index, $field, $value);
    }

    public function nfeItemGridBlur(int $index, string $field, mixed $value): void
    {
        $this->commitNfeItemGridField($index, $field, $value);
    }

    protected function commitNfeItemGridField(int $index, string $field, mixed $value): void
    {
        if ($this->nfeModalStatus !== 'ABERTA' || ! isset($this->nfeModalRows[$index])) {
            return;
        }

        $allowed = [
            'cfop', 'cst', 'valor_unitario', 'desconto', 'outros', 'quantidade', 'unidade',
        ];

        if (! in_array($field, $allowed, true)) {
            return;
        }

        if (
            method_exists($this, 'nfeOrigemPdvComercialTravada')
            && $this->nfeOrigemPdvComercialTravada()
            && ! in_array($field, ['cfop', 'cst'], true)
        ) {
            if (method_exists($this, 'recusarAlteracaoComercialNfePdv')) {
                $this->recusarAlteracaoComercialNfePdv();
            }

            return;
        }

        $raw = trim((string) $value);

        if (in_array($field, ['valor_unitario', 'quantidade'], true)) {
            $this->nfeModalRows[$index][$field] = ErpMoney::formatBr(ErpMoney::parseBr($raw, 3), 3);
        } elseif (in_array($field, ['desconto', 'outros'], true)) {
            $this->nfeModalRows[$index][$field] = ErpMoney::formatBr(ErpMoney::parseBr($raw, 2), 2);
        } elseif ($field === 'unidade') {
            $this->nfeModalRows[$index][$field] = mb_strtoupper($raw !== '' ? $raw : 'UN', 'UTF-8');
        } else {
            $this->nfeModalRows[$index][$field] = $raw;
        }

        $this->recalculateNfeTotais();

        if ($field === 'cfop') {
            $digits = preg_replace('/\D/', '', $raw) ?: '';
            $codigo = (int) $digits;
            if (strlen($digits) === 4 && $codigo >= 1000 && Cfop::query()->where('codigo', $codigo)->exists()) {
                $this->syncNfeNaturezaOperacaoAposAlterarCfopItem($codigo);
            }
        }
    }

    public function resolveNfeItemCfop(int $index, ?string $cfopFromInput = null): void
    {
        if (! isset($this->nfeModalRows[$index])) {
            return;
        }

        if ($cfopFromInput !== null) {
            $this->nfeModalRows[$index]['cfop'] = trim($cfopFromInput);
        }

        $raw = trim((string) ($this->nfeModalRows[$index]['cfop'] ?? ''));
        $digits = preg_replace('/\D/', '', $raw) ?: '';

        if ($digits === '') {
            Notification::make()->title('Informe o código CFOP.')->warning()->send();

            return;
        }

        $codigo = (int) $digits;
        $tipo = ($this->nfeForm['movimento'] ?? 'saida') === 'entrada'
            ? Cfop::TIPO_ENTRADA
            : Cfop::TIPO_SAIDA;

        $cfop = Cfop::query()
            ->where('codigo', $codigo)
            ->where('tipo', $tipo)
            ->first(['codigo', 'descricao']);

        if (! $cfop) {
            $cfop = Cfop::query()->where('codigo', $codigo)->first(['codigo', 'descricao']);
        }

        if (! $cfop) {
            Notification::make()->title('CFOP não encontrado.')->warning()->send();

            return;
        }

        $this->nfeModalRows[$index]['cfop'] = (string) $cfop->codigo;
        $this->recalculateNfeTotais();
        $this->syncNfeNaturezaOperacaoAposAlterarCfopItem((int) $cfop->codigo);
    }

    public function updating($property, $value): void
    {
        if (! preg_match('/^nfeModalRows\.(\d+)\.(base_icms|aliq_icms|valor_icms|aliq_ipi|valor_ipi|aliq_pis_icms|valor_pis_icms|aliq_cofins_icms|valor_cofins_icms)$/', (string) $property, $matches)) {
            return;
        }

        $this->nfeImpostoCalcHint = [
            'index' => (int) $matches[1],
            'field' => $matches[2],
        ];
    }

    public function updatedNfeModalRows(): void
    {
        foreach (array_keys($this->nfeModalRows) as $index) {
            if (isset($this->nfeModalRows[$index]['descricao'])) {
                $this->nfeModalRows[$index]['descricao'] = mb_strtoupper(
                    trim((string) $this->nfeModalRows[$index]['descricao']),
                    'UTF-8',
                );
            }

            if (isset($this->nfeModalRows[$index]['unidade'])) {
                $this->nfeModalRows[$index]['unidade'] = mb_strtoupper(
                    trim((string) $this->nfeModalRows[$index]['unidade']) ?: 'UN',
                    'UTF-8',
                );
            }
        }

        $this->recalculateNfeTotais();
    }

    public function deleteNfeSelectedItem(): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        if ($this->nfeModalRows === []) {
            return;
        }

        $index = min(max(0, (int) $this->nfeSelectedRowIndex), count($this->nfeModalRows) - 1);
        array_splice($this->nfeModalRows, $index, 1);
        $this->nfeModalRows = array_values($this->nfeModalRows);
        $this->nfeSelectedRowIndex = max(0, $index - 1);

        if ($this->nfeModalRows === []) {
            $this->nfeSelectedRowIndex = 0;
        }

        $this->recalculateNfeTotais();
        $this->syncNfeSelectedRowFotoFromGrid();
    }

    /**
     * Duplo clique no nome do produto: remove da grade e recoloca na barra de inclusão.
     */
    public function puxarNfeItemParaInclusao(int $index): void
    {
        if (method_exists($this, 'recusarAlteracaoComercialNfePdv') && $this->recusarAlteracaoComercialNfePdv()) {
            return;
        }

        if (! isset($this->nfeModalRows[$index])) {
            return;
        }

        $row = $this->nfeModalRows[$index];
        $productId = (int) ($row['product_id'] ?? 0);
        $product = $productId > 0 ? Product::query()->find($productId) : null;

        $this->nfeItemPendingProductId = $product?->id;
        $this->nfeItemCodigoInput = (string) ($row['codigo'] ?? ($product?->codigo ?? ''));
        $this->nfeItemProdutoSearch = mb_strtoupper(
            trim((string) ($row['descricao'] ?? ($product?->descricao ?? ''))),
            'UTF-8',
        );
        $this->nfeItemEntryCfop = trim((string) ($row['cfop'] ?? ''));
        $this->nfeItemEntryCst = trim((string) (($row['csosn'] ?? '') ?: ($row['cst'] ?? '')));
        $this->nfeItemEntryPreco = ErpMoney::formatBr(ErpMoney::parseBr($row['valor_unitario'] ?? '0', 3), 3);
        $this->nfeItemEntryQtd = ErpMoney::formatBr(ErpMoney::parseBr($row['quantidade'] ?? '1', 3), 3);
        $this->nfeItemEntryUnidade = mb_strtoupper(
            trim((string) ($row['unidade'] ?? ($product?->unidade ?: 'UN'))) ?: 'UN',
            'UTF-8',
        );
        $this->nfeItemEntryDesconto = ErpMoney::formatBr(ErpMoney::parseBr($row['desconto'] ?? '0', 2), 2);
        $this->nfeItemEntryOutros = ErpMoney::formatBr(ErpMoney::parseBr($row['outros'] ?? '0', 2), 2);
        $this->recalcNfeEntryRowPreview();
        $this->nfeProdutoLookupOpen = false;
        $this->nfeProdutoResults = [];
        $this->nfeSelectedProdutoIndex = null;
        $this->clearNfeProdutoPreviewFoto();

        array_splice($this->nfeModalRows, $index, 1);
        $this->nfeModalRows = array_values($this->nfeModalRows);
        $this->nfeSelectedRowIndex = $this->nfeModalRows === []
            ? 0
            : min($index, count($this->nfeModalRows) - 1);

        $this->recalculateNfeTotais();
        $this->dispatch('erp-nfe-focus-item-quantidade');
    }

    protected function stageNfeProductForEntry(Product $product, bool $advanceToCfop = false): void
    {
        $preview = $this->previewNfeProductRow($product, 1.0);

        $this->nfeItemPendingProductId = $product->id;
        $this->nfeItemCodigoInput = (string) $product->codigo;
        $this->nfeItemProdutoSearch = mb_strtoupper($product->descricao, 'UTF-8');
        $this->nfeItemEntryCfop = (string) ($preview['cfop'] ?? '');
        $this->nfeItemEntryCst = (string) (($preview['csosn'] ?? '') ?: ($preview['cst'] ?? ''));
        $preco = (float) ($preview['valor_unitario'] ?? 0);
        if ($preco <= 0) {
            $preco = (float) ($product->preco_venda ?? 0);
        }
        $this->nfeItemEntryPreco = ErpMoney::formatBr($preco, 3);
        $this->nfeItemEntryQtd = ErpMoney::formatBr(1, 3);
        $this->nfeItemEntryUnidade = mb_strtoupper((string) ($preview['unidade'] ?? $product->unidade ?: 'UN'), 'UTF-8');
        $this->nfeItemEntryDesconto = '0,00';
        $this->nfeItemEntryOutros = '0,00';
        $this->recalcNfeEntryRowPreview();
        $this->nfeProdutoLookupOpen = false;
        $this->nfeProdutoResults = [];
        $this->nfeSelectedProdutoIndex = null;
        $this->clearNfeProdutoPreviewFoto();
        $this->dispatch('erp-nfe-focus-item-quantidade');
    }

    protected function applyProductToNfeRow(int $index, Product $product, float $qtd): void
    {
        $preview = $this->previewNfeProductRow($product, $qtd);

        $this->nfeModalRows[$index]['product_id'] = $product->id;
        $this->nfeModalRows[$index]['codigo'] = (string) $product->codigo;
        $this->nfeModalRows[$index]['referencia'] = trim((string) ($product->referencia ?? ''));
        $this->nfeModalRows[$index]['descricao'] = mb_strtoupper($product->descricao, 'UTF-8');
        $this->nfeModalRows[$index]['cfop'] = (string) ($preview['cfop'] ?? '');
        unset($this->nfeModalRows[$index]['cst'], $this->nfeModalRows[$index]['csosn']);
        $this->nfeModalRows[$index]['quantidade'] = ErpMoney::formatBr($qtd, 3);
        $this->nfeModalRows[$index]['valor_unitario'] = ErpMoney::formatBr((float) ($preview['valor_unitario'] ?? $product->preco_venda), 3);
        $this->nfeModalRows[$index]['unidade'] = mb_strtoupper((string) ($preview['unidade'] ?? $product->unidade ?: 'UN'), 'UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    protected function previewNfeProductRow(Product $product, float $qtd): array
    {
        $empresaId = $this->resolveEmpresaId();
        $calculated = app(NfeCalculoService::class)->calcular(
            [[
                'product_id' => $product->id,
                'descricao' => $product->descricao,
                'quantidade' => $qtd,
                'valor_unitario' => (float) $product->preco_venda,
                'desconto' => 0.0,
            ]],
            $empresaId ? Empresa::query()->find($empresaId) : null,
            $this->nfeForm['uf'] ?? null,
        );

        return $calculated['rows'][0] ?? [];
    }

    protected function recalcNfeEntryRowPreview(): void
    {
        // Não reescreve Qtde/Vlr. unit. enquanto o usuário digita/apaga —
        // só atualiza o total. A formatação ocorre na confirmação (Enter).
        $qtd = ErpMoney::tryParseBr($this->nfeItemEntryQtd, 3);
        $preco = ErpMoney::tryParseBr($this->nfeItemEntryPreco, 3);
        $desconto = max(0.0, ErpMoney::parseBr($this->nfeItemEntryDesconto, 2));
        $outros = max(0.0, ErpMoney::parseBr($this->nfeItemEntryOutros, 2));

        $qtdCalc = ($qtd !== null && $qtd > 0) ? $qtd : 0.0;
        $precoCalc = ($preco !== null && $preco > 0) ? $preco : 0.0;

        $this->nfeItemEntryTotalDisplay = ErpMoney::formatBr(
            round(($qtdCalc * $precoCalc) + $outros - $desconto, 3),
            3,
        );
    }

    protected function clearNfeItemEntryRow(): void
    {
        $this->nfeItemPendingProductId = null;
        $this->nfeItemCodigoInput = '';
        $this->nfeItemProdutoSearch = '';
        $this->nfeItemEntryCfop = '';
        $this->nfeItemEntryCst = '';
        $this->nfeItemEntryPreco = '';
        $this->nfeItemEntryQtd = '1,000';
        $this->nfeItemEntryUnidade = 'UN';
        $this->nfeItemEntryDesconto = '0,00';
        $this->nfeItemEntryOutros = '0,00';
        $this->nfeItemEntryTotalDisplay = '0,000';
        $this->nfeDescontoModalOpen = false;
        $this->nfeItemAjusteAlvo = null;
        $this->nfeProdutoLookupOpen = false;
        $this->nfeProdutoResults = [];
        $this->nfeSelectedProdutoIndex = null;
        $this->clearNfeProdutoPreviewFoto();
    }

    protected function syncNfeProdutoPreviewFotoFromSelection(): void
    {
        $index = $this->nfeSelectedProdutoIndex;

        if ($index === null || ! isset($this->nfeProdutoResults[$index])) {
            $this->clearNfeProdutoPreviewFoto();

            return;
        }

        $productId = (int) $this->nfeProdutoResults[$index]['id'];
        $this->nfeProdutoPreviewFotoUrl = Product::query()->find($productId)?->fotoUrl();
    }

    protected function clearNfeProdutoPreviewFoto(): void
    {
        $this->nfeProdutoPreviewFotoUrl = null;
    }

    protected function syncNfeSelectedRowFotoFromGrid(): void
    {
        if ($this->nfeModalRows === []) {
            $this->clearNfeSelectedRowFoto();

            return;
        }

        $index = min(max(0, (int) $this->nfeSelectedRowIndex), count($this->nfeModalRows) - 1);
        $productId = (int) ($this->nfeModalRows[$index]['product_id'] ?? 0);

        if ($productId <= 0) {
            $this->clearNfeSelectedRowFoto();

            return;
        }

        $this->nfeSelectedRowFotoUrl = Product::query()->find($productId)?->fotoUrl();
    }

    protected function clearNfeSelectedRowFoto(): void
    {
        $this->nfeSelectedRowFotoUrl = null;
    }

    protected function findNfeProductByCodigo(string $codigo): ?Product
    {
        $codigo = trim($codigo);

        if ($codigo === '') {
            return null;
        }

        return Product::query()
            ->where('ativo', true)
            ->where(function ($query) use ($codigo): void {
                $query->where('codigo', $codigo)
                    ->orWhere('referencia', $codigo)
                    ->orWhere('codigo_barras', $codigo)
                    ->orWhere('codigo_barras_caixa', $codigo);

                // Alguns cadastros gravam código numérico sem zero à esquerda / tipagem mista.
                if (ctype_digit($codigo)) {
                    $query->orWhereRaw('CAST(codigo AS CHAR) = ?', [$codigo]);
                }
            })
            ->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function formatNfeModalRowsForDisplay(array $rows, ?\App\Models\Empresa $empresa = null): array
    {
        $regime = strtolower((string) ($empresa?->regime_tributario ?? 'simples'));
        $isSimples = $empresa === null
            || in_array($regime, ['simples', 'mei', 'simei'], true);

        $money2 = [
            'desconto', 'frete', 'seguro', 'outros',
            'base_icms', 'valor_icms', 'base_desoneracao', 'desc_desoneracao', 'valor_desoneracao',
            'base_ipi', 'valor_ipi', 'base_pis_icms', 'valor_pis_icms', 'base_cofins_icms', 'valor_cofins_icms',
            'v_ibs_mun', 'v_ibs_uf', 'v_cbs', 'bc_ibs',
            'aliq_pis_icms', 'aliq_ipi', 'aliq_cofins_icms', 'aliq_icms',
            'base_icms_st', 'aliq_icms_st', 'valor_icms_st',
            'vfcp', 'v_bc_fcp', 'v_bc_fcp_st', 'v_fcp_st',
            'base_icms_st_ret', 'valor_icms_st_ret', 'v_icms_substituto',
            'v_bc_fcp_st_ret', 'v_fcp_st_ret',
        ];
        $money3 = [
            'total', 'quantidade', 'valor_unitario',
        ];
        $money4 = [
            'alq_cbs', 'alq_ibs_mun', 'alq_ibs_uf',
            'p_mva_st', 'p_red_bc_st', 'p_fcp', 'p_fcp_st', 'p_st_ret', 'p_fcp_st_ret',
        ];

        return array_map(function (array $row) use ($money2, $money3, $money4, $isSimples): array {
            foreach ($money2 as $field) {
                $row[$field] = ErpMoney::formatBr(ErpMoney::parseBr($row[$field] ?? 0, 2), 2);
            }

            foreach ($money3 as $field) {
                $row[$field] = ErpMoney::formatBr(ErpMoney::parseBr($row[$field] ?? 0, 3), 3);
            }

            foreach ($money4 as $field) {
                $row[$field] = ErpMoney::formatBr(ErpMoney::parseBr($row[$field] ?? 0, 4), 4);
            }

            $row['cst'] = $isSimples
                ? (string) ($row['csosn'] ?? '')
                : (string) (($row['cst'] ?? '') ?: ($row['csosn'] ?? ''));
            $row['info_adicionais'] = XmlHelper::sanitizeInfAdProd((string) ($row['info_adicionais'] ?? ''), 100);
            $row['motivo_desoneracao'] = (string) ($row['motivo_desoneracao'] ?? '');
            $row['class_trib'] = (string) ($row['class_trib'] ?? '');
            $row['cst_ibs_cbs'] = (string) ($row['cst_ibs_cbs'] ?? '');

            return $row;
        }, $rows);
    }
}
