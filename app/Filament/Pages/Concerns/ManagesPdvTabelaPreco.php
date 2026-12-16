<?php

namespace App\Filament\Pages\Concerns;

use App\Livewire\Erp\PdvAcessoRapidoModal;
use App\Livewire\Erp\PdvHotPath;
use App\Models\PriceTable;
use App\Models\Product;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ProductTabelaPrecoService;
use Filament\Notifications\Notification;

trait ManagesPdvTabelaPreco
{
    public ?int $pdvPriceTableId = null;

    /** @var array<int, array<string, mixed>> */
    public array $tabelaPrecoResults = [];

    public ?int $selectedTabelaPrecoIndex = null;

    /** Modo item: exige escolha ao lançar produto com usa_tab_preco. */
    public bool $pdvTabelaPrecoItemMode = false;

    public ?int $pdvPendingTabPrecoProductId = null;

    public ?float $pdvPendingTabPrecoQtd = null;

    public ?float $pdvPendingTabPrecoPrecoInformado = null;

    public ?int $pdvPendingTabPrecoGradeId = null;

    public ?int $pdvPendingTabPrecoSerialId = null;

    public ?string $pdvPendingTabPrecoDescricao = null;

    /** Após escolher tabela do item, continua o fluxo normal (qtd/preço) em vez de lançar. */
    public bool $pdvPendingTabPrecoContinuarLaunch = false;

    /** Tabela já confirmada no lançamento atual (evita pedir de novo na confirmação de preço). */
    public ?string $pdvLaunchTabelaNivel = null;

    public ?int $pdvLaunchPriceTableId = null;

    /**
     * Define a tabela atual como VAREJO (identificação por nível — sem ID fixo).
     * Atualiza propriedade e sessão (barra inferior + preços do bip/Acesso Rápido).
     */
    protected function resetPdvPriceTableToVarejo(): void
    {
        $id = app(ProductTabelaPrecoService::class)->tabelaIdDoNivel(
            ProductTabelaPrecoService::NIVEL_VAREJO
        );

        $this->pdvPriceTableId = $id;

        if ($id) {
            session(['erp.pdv.price_table_id' => $id]);
        } else {
            session()->forget('erp.pdv.price_table_id');
        }
    }

    protected function loadPdvPriceTableFromSession(): void
    {
        $sessionId = session('erp.pdv.price_table_id');

        if (filled($sessionId)) {
            $this->pdvPriceTableId = (int) $sessionId;

            return;
        }

        $this->resetPdvPriceTableToVarejo();
    }

    /**
     * Cupom vazio (abertura do PDV / após limpar): sempre inicia em VAREJO.
     * Cupom com itens (F5 no meio da venda): mantém a tabela da sessão.
     */
    protected function ensurePdvPriceTableInicialAposCupom(): void
    {
        if (($this->cupomItens ?? []) === []) {
            $this->resetPdvPriceTableToVarejo();
        }
    }

    public function getPdvHabilitarTabelaPrecoProperty(): bool
    {
        return $this->pdvConfig()->habilitarTabelaPreco();
    }

    public function getPdvTabelaPrecoLabelProperty(): string
    {
        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivel = $tabSvc->nivelDaTabelaId($this->pdvPriceTableId);

        if (! $nivel) {
            return 'VAREJO';
        }

        return mb_strtoupper($tabSvc->labelNivel($nivel), 'UTF-8');
    }

    public function openTabelaPrecoModal(): void
    {
        if (! $this->caixaAberto) {
            $this->notifyPdvError('Caixa fechado.');

            return;
        }

        if (! $this->pdvConfig()->habilitarTabelaPreco()) {
            $this->notifyPdvError('Tabela de preço não habilitada nos parâmetros.');

            return;
        }

        $this->pdvTabelaPrecoItemMode = false;
        $this->refreshTabelaPrecoResults();
        $this->openPdvModal('tabela_preco');
        $this->dispatch('erp-pdv-focus-tabela-preco');
    }

    /**
     * Exige escolha de tabela ao lançar produto com usa_tab_preco.
     *
     * @return bool true se o modal foi aberto (lançamento adiado)
     */
    protected function maybeRequireTabelaPrecoForProduct(
        Product $product,
        float $quantidade,
        ?float $preco = null,
        ?int $productGradeId = null,
        ?int $productSerialId = null,
        ?string $descricaoOverride = null,
        bool $continuarLaunch = false,
    ): bool {
        if (! ($product->usa_tab_preco ?? false)) {
            return false;
        }

        $tabSvc = app(ProductTabelaPrecoService::class);
        $tabSvc->carregarItens($product);
        $opcoes = $tabSvc->opcoesParaProduto($product, max(0.001, $quantidade));

        if ($opcoes === []) {
            $this->notifyPdvError('Produto com Tab. Preço sem tabelas habilitadas. Revise o cadastro.');

            return true;
        }

        $this->pdvTabelaPrecoItemMode = true;
        $this->pdvPendingTabPrecoProductId = (int) $product->id;
        $this->pdvPendingTabPrecoQtd = max(0.001, $quantidade);
        $this->pdvPendingTabPrecoPrecoInformado = $preco;
        $this->pdvPendingTabPrecoGradeId = $productGradeId;
        $this->pdvPendingTabPrecoSerialId = $productSerialId;
        $this->pdvPendingTabPrecoDescricao = $descricaoOverride;
        $this->pdvPendingTabPrecoContinuarLaunch = $continuarLaunch;

        $this->tabelaPrecoResults = collect($opcoes)
            ->map(fn (array $op): array => [
                'price_table_id' => $op['price_table_id'],
                'nivel' => $op['nivel'],
                'codigo' => $op['codigo'],
                'descricao' => $op['descricao'],
                'preco' => $op['preco'],
                'label' => $op['label'].' — R$ '.ErpMoney::formatBr($op['preco']),
            ])
            ->values()
            ->all();

        $selectedIndex = 0;

        foreach ($this->tabelaPrecoResults as $index => $row) {
            if ((int) ($row['price_table_id'] ?? 0) === (int) $this->pdvPriceTableId) {
                $selectedIndex = $index;
                break;
            }
        }

        $this->selectedTabelaPrecoIndex = $selectedIndex;
        $this->openPdvModal('tabela_preco');
        $this->dispatch('erp-pdv-focus-tabela-preco');

        return true;
    }

    public function refreshTabelaPrecoResults(): void
    {
        $tabSvc = app(ProductTabelaPrecoService::class);
        $ids = $tabSvc->tabelasPadraoIds();

        $this->tabelaPrecoResults = PriceTable::query()
            ->whereIn('id', array_values($ids))
            ->where('ativo', true)
            ->orderBy('codigo')
            ->get()
            ->map(fn (PriceTable $table): array => [
                'price_table_id' => $table->id,
                'nivel' => $tabSvc->nivelDaTabela($table),
                'codigo' => $table->codigo,
                'descricao' => mb_strtoupper($table->descricao, 'UTF-8'),
                'label' => trim($table->codigo.' — '.mb_strtoupper($table->descricao, 'UTF-8')),
            ])
            ->values()
            ->all();

        $selectedIndex = null;

        foreach ($this->tabelaPrecoResults as $index => $row) {
            if ((int) ($row['price_table_id'] ?? 0) === (int) $this->pdvPriceTableId) {
                $selectedIndex = $index;
                break;
            }
        }

        $this->selectedTabelaPrecoIndex = $selectedIndex ?? ($this->tabelaPrecoResults === [] ? null : 0);
    }

    public function selectTabelaPrecoRow(int $index): void
    {
        if (isset($this->tabelaPrecoResults[$index])) {
            $this->selectedTabelaPrecoIndex = $index;
        }
    }

    public function moveTabelaPrecoSelection(int $delta): void
    {
        if ($this->tabelaPrecoResults === []) {
            return;
        }

        $count = count($this->tabelaPrecoResults);
        $index = ($this->selectedTabelaPrecoIndex ?? 0) + $delta;
        $this->selectedTabelaPrecoIndex = max(0, min($count - 1, $index));
        // Setas no modal usam navegação local (JS); este método fica como fallback.
        $this->skipRender();
    }

    /** Confirma a linha escolhida no cliente (setas sem round-trip). */
    public function confirmTabelaPrecoAt(int $index): void
    {
        $this->selectTabelaPrecoRow($index);
        $this->confirmTabelaPreco();
    }

    public function confirmTabelaPreco(): void
    {
        $index = $this->selectedTabelaPrecoIndex;

        if ($index === null || ! isset($this->tabelaPrecoResults[$index])) {
            $this->notifyPdvError('Selecione uma tabela de preço.');

            return;
        }

        $row = $this->tabelaPrecoResults[$index];
        $tableId = (int) ($row['price_table_id'] ?? 0);
        $nivel = (string) ($row['nivel'] ?? '');

        if ($tableId <= 0) {
            $this->notifyPdvError('Tabela de preço inválida.');

            return;
        }

        if ($this->pdvTabelaPrecoItemMode) {
            $this->confirmTabelaPrecoItem($tableId, $nivel, $row);

            return;
        }

        $this->pdvPriceTableId = $tableId;
        session(['erp.pdv.price_table_id' => $tableId]);
        $alterados = $this->recheckCupomPricesForTable();
        $this->dispatch('erp-pdv-acesso-rapido-refresh-precos')->to(PdvAcessoRapidoModal::class);
        $this->closePdvModal();

        $body = $this->pdvTabelaPrecoLabel;

        if ($alterados > 0) {
            $body .= $alterados === 1
                ? ' 1 item do cupom foi recalculado.'
                : ' '.$alterados.' itens do cupom foram recalculados.';
        }

        Notification::make()
            ->title('Tabela de preço alterada.')
            ->body($body)
            ->success()
            ->send();

        $this->dispatch('erp-pdv-focus-search');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function confirmTabelaPrecoItem(int $tableId, string $nivel, array $row): void
    {
        $productId = (int) ($this->pdvPendingTabPrecoProductId ?? 0);
        $product = $productId > 0 ? Product::query()->find($productId) : null;

        if (! $product) {
            $this->clearPendingTabelaPrecoItem();
            $this->closePdvModal();
            $this->notifyPdvError('Produto não encontrado.');

            return;
        }

        $quantidade = (float) ($this->pdvPendingTabPrecoQtd ?? 1);
        $preco = (float) ($row['preco'] ?? 0);

        if ($preco <= 0) {
            $preco = app(ProductTabelaPrecoService::class)
                ->resolvePrecoNivel($product, $nivel, $quantidade);
        }

        $this->pdvPriceTableId = $tableId;
        session(['erp.pdv.price_table_id' => $tableId]);
        $this->dispatch('erp-pdv-acesso-rapido-refresh-precos')->to(PdvAcessoRapidoModal::class);

        $continuar = $this->pdvPendingTabPrecoContinuarLaunch;
        $gradeId = $this->pdvPendingTabPrecoGradeId;
        $serialId = $this->pdvPendingTabPrecoSerialId;
        $descricao = $this->pdvPendingTabPrecoDescricao;

        $this->clearPendingTabelaPrecoItem();
        $this->closePdvModal();

        $this->pdvLaunchTabelaNivel = $nivel;
        $this->pdvLaunchPriceTableId = $tableId;

        if ($preco <= 0) {
            $this->pdvPendingLaunchProductId = (int) $product->id;
            $this->pdvLaunchQtd = \App\Support\Erp\ErpMoney::formatBr(max(0.001, $quantidade), 3);
            $this->pdvLaunchPreco = '0,00';
            $this->pdvLaunchGradeId = $gradeId ? (int) $gradeId : null;
            $this->pdvLaunchGradeDescricao = is_string($descricao) ? $descricao : null;
            $this->beginPdvLaunchPriceConfirmation($product);

            return;
        }

        if ($continuar) {
            $this->pdvPendingLaunchProductId = (int) $product->id;
            $this->pdvLaunchPreco = ErpMoney::formatBr($preco);
            $this->beginPdvLaunchQuantityConfirmation($product);

            return;
        }

        $this->confirmAddProduct(
            $product,
            $quantidade,
            $preco,
            $gradeId,
            $serialId,
            $descricao,
            $tableId,
            $nivel,
            skipTabelaPrecoCheck: true,
        );
    }

    protected function clearPendingTabelaPrecoItem(): void
    {
        $this->pdvTabelaPrecoItemMode = false;
        $this->pdvPendingTabPrecoProductId = null;
        $this->pdvPendingTabPrecoQtd = null;
        $this->pdvPendingTabPrecoPrecoInformado = null;
        $this->pdvPendingTabPrecoGradeId = null;
        $this->pdvPendingTabPrecoSerialId = null;
        $this->pdvPendingTabPrecoDescricao = null;
        $this->pdvPendingTabPrecoContinuarLaunch = false;
    }

    /**
     * Recalcula o cupom após troca de tabela (mesmas regras comerciais da Tela de Vendas):
     * - preço manual preservado
     * - nível sem preço cadastrado (> 0) preserva o unitário
     * - desconto/acréscimo de linha preservados
     * - produtos com/sem usa_tab_preco seguem o nível da tabela
     */
    /**
     * @return int quantidade de itens cujo unitário efetivamente mudou
     */
    protected function recheckCupomPricesForTable(): int
    {
        $this->syncCupomFromHotPathSession();

        if ($this->cupomItens === []) {
            return 0;
        }

        $priceService = $this->pdvPriceService();
        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivel = $tabSvc->nivelDaTabelaId($this->pdvPriceTableId)
            ?? ProductTabelaPrecoService::NIVEL_VAREJO;

        $productIds = [];
        foreach ($this->cupomItens as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            if ($pid > 0) {
                $productIds[$pid] = $pid;
            }
        }

        $products = $productIds === []
            ? collect()
            : Product::query()->whereIn('id', array_values($productIds))->get()->keyBy('id');

        $comTab = $products->filter(static fn (Product $p): bool => (bool) ($p->usa_tab_preco ?? false));
        if ($comTab->isNotEmpty()) {
            $tabSvc->carregarItens($comTab->values());
        }

        $alterados = 0;

        foreach ($this->cupomItens as $index => $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $product = $productId > 0 ? $products->get($productId) : null;
            $quantidade = max(0.001, (float) ($item['quantidade'] ?? 1));
            $resolvido = $priceService->resolverUnitarioTrocaTabela(
                $item,
                $product,
                (int) ($this->pdvPriceTableId ?? 0),
                $nivel,
                $quantidade,
            );

            if ($resolvido['preservado']) {
                $this->cupomItens[$index] = $this->pdvRecalcularTotaisItemAposTrocaTabela(
                    $item,
                    (float) ($item['preco_base'] ?? $item['preco'] ?? 0),
                    preserveUnitario: true,
                );
                $this->cupomItens[$index]['price_table_id'] = $this->pdvPriceTableId;
                $this->cupomItens[$index]['tabela_nivel'] = $nivel;

                continue;
            }

            if (! empty($resolvido['alterado'])) {
                $alterados++;
            }

            $novoBase = (float) $resolvido['preco'];
            $this->cupomItens[$index] = $this->pdvRecalcularTotaisItemAposTrocaTabela(
                $item,
                $novoBase,
                preserveUnitario: false,
            );
            $this->cupomItens[$index]['price_table_id'] = $this->pdvPriceTableId;
            $this->cupomItens[$index]['tabela_nivel'] = $nivel;
        }

        $this->persistCupomToSession();

        // Grade/total do bip ficam no HotPath: sem reload a UI permanece com preços antigos.
        if ($this->pdvHotPathEnabled ?? false) {
            $this->dispatch('erp-pdv-hot-reload-cupom')->to(PdvHotPath::class);
        }

        return $alterados;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function pdvRecalcularTotaisItemAposTrocaTabela(
        array $item,
        float $novoBase,
        bool $preserveUnitario,
    ): array {
        $quantidade = max(0.001, (float) ($item['quantidade'] ?? 1));
        $novoBase = round($novoBase, 2);

        if ($preserveUnitario) {
            // Mantém unitário; só garante total coerente com desc/acr de linha.
            if (! empty($item['desconto_linha_fixo']) || ! empty($item['acrescimo_linha_fixo'])) {
                return $this->pdvRecalcularItemPorQuantidade($item, $quantidade);
            }

            $preco = round((float) ($item['preco'] ?? $novoBase), 4);
            $item['total'] = round($quantidade * $preco, 2);

            return $item;
        }

        $item['preco_base'] = $novoBase;

        if (! empty($item['desconto_linha_fixo']) || ! empty($item['acrescimo_linha_fixo'])) {
            return $this->pdvRecalcularItemPorQuantidade($item, $quantidade);
        }

        $descontoUnit = round((float) ($item['desconto'] ?? 0), 4);
        $acrescimoUnit = round((float) ($item['acrescimo'] ?? 0), 4);
        $preco = round($novoBase + $acrescimoUnit - $descontoUnit, 4);
        if ($preco < 0) {
            $preco = 0.0;
        }

        $item['preco'] = $preco;
        $item['total'] = round($quantidade * $preco, 2);

        return $item;
    }

    public function cancelTabelaPreco(): void
    {
        $this->clearPendingTabelaPrecoItem();
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }
}
