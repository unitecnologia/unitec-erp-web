<?php

namespace App\Filament\Resources\EstoqueTransferenciaResource\Pages\Concerns;

use App\Models\Estoque;
use App\Models\EstoqueMovimentacao;
use App\Models\EstoqueTransferencia;
use App\Models\PlanoConta;
use App\Models\Product;
use App\Models\RhFuncionario;
use App\Support\Erp\BrDecimal;
use App\Support\Erp\ErpContext;
use App\Support\Erp\EstoqueTransferenciaException;
use App\Support\Erp\EstoqueTransferenciaPreco;
use App\Support\Erp\EstoqueTransferenciaSaldoCompat;
use App\Support\Erp\EstoqueTransferenciaService;
use App\Support\Erp\EstoqueTransferenciaSugestaoService;
use App\Support\Erp\ProductExactLookupService;
use App\Support\Erp\Reports\EstoqueTransferenciaReport;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

trait ManagesEstoqueTransferenciaForm
{
    public bool $showTransferForm = false;

    public bool $transferConfirmando = false;

    public bool $transferFormSomenteLeitura = false;

    public ?int $transferFormId = null;

    /** @var array<string, mixed> */
    public array $transferForm = [];

    /**
     * @var list<array{
     *     product_id:int,
     *     codigo:string,
     *     descricao:string,
     *     unidade:string,
     *     saldo_origem:string,
     *     saldo_destino:string,
     *     saldo_origem_n:float,
     *     saldo_destino_n:float,
     *     qtd:string,
     *     valor_unitario:string,
     *     valor_unitario_n:float,
     *     valor_total:string
     * }>
     */
    public array $transferItens = [];

    /** @var list<array{id:int,codigo:string,descricao:string,disponivel:string}> */
    public array $produtoSugestoes = [];

    public int $selectedProdutoSugestaoIndex = 0;

    public int $transferInclusaoProductId = 0;

    public string $transferInclusaoQtd = '1';

    public string $transferInclusaoValor = '0,00';

    /** @var list<array{data:string,tipo:string,qtd:string,deposito:string,saldo_antes:string,saldo_depois:string,obs:string}> */
    public array $transferMovimentacoes = [];

    /** @var list<array{id:int,label:string}> */
    public array $transferFuncionarios = [];

    /** @var list<array{id:int,label:string}> */
    public array $transferPlanosContas = [];

    public function createTransferencia(): void
    {
        if ($this->showTransferForm) {
            return;
        }

        if (! $this->erpCan('ajuste_estoque.access')
            && ! $this->erpCan('ajuste_estoque.create')
            && ! $this->erpCan('transferencia_estoque.access')
            && ! $this->erpCan('transferencia_estoque.create')) {
            Notification::make()->title('Sem permissão para transferir estoque.')->warning()->send();

            return;
        }

        $depositos = $this->depositosEmpresaAtiva();
        if (count($depositos) < 2) {
            Notification::make()
                ->title('Cadastre ao menos dois depósitos ativos nesta empresa.')
                ->body('A transferência interna move estoque entre depósitos do mesmo estabelecimento.')
                ->warning()
                ->send();

            return;
        }

        $this->resetTransferForm();
        $this->carregarOpcoesCabecalhoTransferencia();
        $this->transferForm['numero'] = EstoqueTransferencia::nextNumero((int) (ErpContext::currentEmpresaId() ?? 0));
        $this->transferForm['data'] = now('America/Sao_Paulo')->format('Y-m-d');
        $this->transferForm['situacao'] = 'Nova';
        $this->transferForm['estoque_origem_id'] = (string) $depositos[0]['id'];
        $this->transferForm['estoque_destino_id'] = (string) $depositos[1]['id'];
        $this->transferForm['funcionario_id'] = $this->funcionarioPadraoTransferencia();
        $this->showTransferForm = true;
        $this->transferFormSomenteLeitura = false;
        $this->dispatch('erp-transf-focus-busca');
    }

    public function viewTransferencia(): void
    {
        if ($this->showTransferForm) {
            return;
        }

        $recordId = $this->highlightedRecordIdOrNotify('edit');
        if (! $recordId) {
            return;
        }

        $this->abrirTransferencia((int) $recordId, somenteLeitura: true);
    }

    public function closeTransferForm(): void
    {
        $this->showTransferForm = false;
        $this->transferFormId = null;
        $this->transferFormSomenteLeitura = false;
        $this->fecharSugestoesProduto();
        $this->resetTransferForm();
        $this->transferMovimentacoes = [];
    }

    public function handleTransferEscape(): void
    {
        if ($this->produtoSugestoes !== []) {
            $this->fecharSugestoesProduto();
            $this->dispatch('erp-transf-sugestoes', itens: []);

            return;
        }

        $this->closeTransferForm();
    }

    public function inverterDepositos(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $origem = (string) ($this->transferForm['estoque_origem_id'] ?? '');
        $destino = (string) ($this->transferForm['estoque_destino_id'] ?? '');
        $this->transferForm['estoque_origem_id'] = $destino;
        $this->transferForm['estoque_destino_id'] = $origem;
        $this->atualizarSaldosItens();
    }

    public function updatedTransferFormEstoqueOrigemId(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $this->atualizarSaldosItens();
    }

    public function updatedTransferFormEstoqueDestinoId(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $this->atualizarSaldosItens();
    }

    public function updatedTransferFormTipoPreco(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $this->transferForm['tipo_preco'] = EstoqueTransferenciaPreco::normalizar(
            (string) ($this->transferForm['tipo_preco'] ?? '')
        );
        $this->reaplicarPrecosItens();
        $this->reaplicarPrecoInclusao();
    }

    public function repetirUltimaTransferencia(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        [$origemId, $destinoId] = $this->depositosSelecionadosOuAviso();
        if ($origemId <= 0) {
            return;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $ultima = app(EstoqueTransferenciaSugestaoService::class)
            ->ultimaConfirmada($empresaId, $origemId, $destinoId);

        if ($ultima === null) {
            Notification::make()
                ->title('Nenhuma transferência confirmada entre estes depósitos.')
                ->warning()
                ->send();

            return;
        }

        $this->carregarGradePorQuantidades($ultima['itens']);
        if ($this->transferItens === []) {
            Notification::make()
                ->title('A última transferência não pôde ser carregada.')
                ->body('Os itens estão inativos ou com saldo inconsistente.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Última transferência carregada.')
            ->body('Nº '.$ultima['numero'].' — ajuste as quantidades se precisar.')
            ->success()
            ->send();
    }

    public function reporSaidasDestino(): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        [$origemId, $destinoId] = $this->depositosSelecionadosOuAviso();
        if ($origemId <= 0) {
            return;
        }

        $svc = app(EstoqueTransferenciaSugestaoService::class);
        [$de, $ate] = $svc->resolverPeriodo(
            (string) ($this->transferForm['reposicao_periodo'] ?? 'hoje'),
            (string) ($this->transferForm['reposicao_de'] ?? ''),
            (string) ($this->transferForm['reposicao_ate'] ?? ''),
        );

        if ($de > $ate) {
            Notification::make()->title('Período inválido.')->warning()->send();

            return;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $itens = $svc->reposicaoSaidas($empresaId, $destinoId, $de, $ate);
        if ($itens === []) {
            Notification::make()
                ->title('Nada a repor neste período.')
                ->body('Vendas, devoluções, estornos e reposições já feitas não deixaram saldo pendente.')
                ->warning()
                ->send();

            return;
        }

        $this->carregarGradePorQuantidades($itens);
        if ($this->transferItens === []) {
            Notification::make()
                ->title('Nenhum item pôde ser sugerido.')
                ->body('Os produtos estão inativos ou com saldo inconsistente.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Reposição sugerida.')
            ->body('Período '.$this->fmtDataBr($de).' a '.$this->fmtDataBr($ate).' — ajuste as quantidades se precisar.')
            ->success()
            ->send();
    }

    public function pesquisarSugestoesTransferencia(string $term): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $term = mb_strtoupper(trim($term), 'UTF-8');
        $this->transferForm['busca'] = $term;
        $this->carregarSugestoesProduto($term);
        $this->dispatch('erp-transf-sugestoes', itens: $this->produtoSugestoes, selected: $this->selectedProdutoSugestaoIndex);
        $this->skipRender();
    }

    public function incluirPorBuscaTransferencia(?string $term = null): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $term = trim((string) ($term ?? $this->transferForm['busca'] ?? ''));
        if ($term === '') {
            $this->skipRender();

            return;
        }

        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        if ($origemId <= 0 || $destinoId <= 0 || $origemId === $destinoId) {
            Notification::make()->title('Selecione depósitos de origem e destino diferentes.')->warning()->send();
            $this->skipRender();

            return;
        }

        $exact = app(ProductExactLookupService::class);
        $lookup = $exact->lookup($term);
        $upper = mb_strtoupper($term, 'UTF-8');
        if ($lookup->isNotFound() && $upper !== $term) {
            $lookup = $exact->lookup($upper);
        }
        if ($lookup->isAmbiguous()) {
            Notification::make()->title('Código ambíguo.')->body('Há mais de um produto com este código.')->warning()->send();
            $this->skipRender();

            return;
        }

        $product = $lookup->productOrNull();
        if ($product === null) {
            $this->carregarSugestoesProduto(mb_strtoupper($term, 'UTF-8'));
            if (count($this->produtoSugestoes) === 1) {
                $product = Product::query()
                    ->whereKey((int) $this->produtoSugestoes[0]['id'])
                    ->where('ativo', true)
                    ->first($this->colunasProdutoTransferencia());
            } elseif ($this->produtoSugestoes !== []) {
                $index = $this->selectedProdutoSugestaoIndex;
                if (! isset($this->produtoSugestoes[$index])) {
                    $index = 0;
                }
                $product = Product::query()
                    ->whereKey((int) $this->produtoSugestoes[$index]['id'])
                    ->where('ativo', true)
                    ->first($this->colunasProdutoTransferencia());
            }
        }

        if ($product === null) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();
            $this->skipRender();

            return;
        }

        $this->prepararInclusaoProduto((int) $product->id);
    }

    public function selecionarProdutoSugestao(int $productId): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        $this->prepararInclusaoProduto($productId);
    }

    public function adicionarItemTransferencia(mixed $qtd = null, mixed $valor = null): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        if ($this->transferInclusaoProductId <= 0) {
            Notification::make()->title('Selecione um produto.')->warning()->send();
            $this->skipRender();

            return;
        }

        $parsedQtd = BrDecimal::tryParse($qtd, 3);
        if ($parsedQtd === null) {
            $parsedQtd = 1.0;
        }
        if ($parsedQtd <= 0) {
            Notification::make()->title('Informe uma quantidade maior que zero.')->warning()->send();
            $this->skipRender();

            return;
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $valorDigitado = null;
        if ($tipo === EstoqueTransferenciaPreco::DIGITADO) {
            $parsedValor = BrDecimal::tryParse($valor, 4);
            if ($parsedValor === null || $parsedValor < 0) {
                Notification::make()->title('Informe um valor unitário válido.')->warning()->send();
                $this->skipRender();

                return;
            }
            $valorDigitado = $parsedValor;
        }

        $this->incluirProdutoTransferencia($this->transferInclusaoProductId, $parsedQtd, $valorDigitado);
    }

    public function moverSugestaoTransferencia(int $delta): void
    {
        if ($this->produtoSugestoes === []) {
            $this->skipRender();

            return;
        }

        $max = count($this->produtoSugestoes) - 1;
        $this->selectedProdutoSugestaoIndex = max(0, min($max, $this->selectedProdutoSugestaoIndex + $delta));
        $this->dispatch('erp-transf-sugestoes', itens: $this->produtoSugestoes, selected: $this->selectedProdutoSugestaoIndex);
        $this->skipRender();
    }

    public function fecharSugestoesProduto(): void
    {
        $this->produtoSugestoes = [];
        $this->selectedProdutoSugestaoIndex = 0;
    }

    public function atualizarQtdItemTransferencia(int $index, mixed $qtd): void
    {
        if ($this->transferFormSomenteLeitura || ! isset($this->transferItens[$index])) {
            $this->skipRender();

            return;
        }

        $parsed = BrDecimal::tryParse($qtd, 3);
        if ($parsed === null || $parsed <= 0) {
            $this->skipRender();

            return;
        }

        $this->transferItens[$index]['qtd'] = $this->fmtQty($parsed);
        $this->recalcularTotalItem($index);
        $this->skipRender();
    }

    public function atualizarPrecoItemTransferencia(int $index, mixed $valor): void
    {
        if ($this->transferFormSomenteLeitura || ! isset($this->transferItens[$index])) {
            $this->skipRender();

            return;
        }

        if (EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? '')) !== EstoqueTransferenciaPreco::DIGITADO) {
            $this->skipRender();

            return;
        }

        $parsed = BrDecimal::tryParse($valor, 4);
        if ($parsed === null || $parsed < 0) {
            $this->skipRender();

            return;
        }

        $this->transferItens[$index]['valor_unitario_n'] = round($parsed, 4);
        $this->transferItens[$index]['valor_unitario'] = $this->fmtMoney($parsed);
        $this->recalcularTotalItem($index);
        $this->skipRender();
    }

    /**
     * @param  array<int|string, mixed>  $qtds
     */
    public function sincronizarQtdsTransferencia(array $qtds): void
    {
        if ($this->transferFormSomenteLeitura) {
            $this->skipRender();

            return;
        }

        foreach ($qtds as $index => $qtd) {
            $idx = (int) $index;
            if (! isset($this->transferItens[$idx])) {
                continue;
            }
            $parsed = BrDecimal::tryParse($qtd, 3);
            if ($parsed === null || $parsed <= 0) {
                continue;
            }
            $this->transferItens[$idx]['qtd'] = $this->fmtQty($parsed);
            $this->recalcularTotalItem($idx);
        }

        $this->skipRender();
    }

    public function removerItemTransferencia(int $index): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        if (! isset($this->transferItens[$index])) {
            $this->skipRender();

            return;
        }

        unset($this->transferItens[$index]);
        $this->transferItens = array_values($this->transferItens);
        $this->dispatch('erp-transf-item-remove', index: $index);
        $this->skipRender();
    }

    /**
     * @param  array<int|string, mixed>|null  $qtds
     * @param  array<int|string, mixed>|null  $precos
     */
    public function imprimirTransferencia(?array $qtds = null, ?array $precos = null): void
    {
        if (! $this->showTransferForm) {
            return;
        }

        $this->aplicarQtdsPrecosTransferencia($qtds, $precos);

        if ($this->transferItens === []) {
            Notification::make()
                ->title('Não foi possível imprimir.')
                ->body('Inclua ao menos um produto na transferência.')
                ->warning()
                ->send();
            $this->dispatch('erp-transf-feedback', tipo: 'erro', texto: 'Inclua ao menos um produto na transferência.');
            $this->skipRender();

            return;
        }

        $token = (string) Str::uuid();
        session([EstoqueTransferenciaReport::SESSION_PREFIX.$token => $this->snapshotImpressaoTransferencia()]);

        $url = route('erp.reports.estoque-transferencia', [
            'token' => $token,
        ]);

        $this->dispatch('erp-transf-feedback', tipo: 'ok', texto: 'Abrindo impressão…');
        $this->dispatch('erp-transf-imprimir', url: $url);
        $this->skipRender();
    }

    public function confirmarTransferencia(?array $qtds = null, ?array $precos = null): void
    {
        if ($this->transferFormSomenteLeitura) {
            return;
        }

        if ($this->transferConfirmando) {
            Notification::make()
                ->title('Confirmação em andamento.')
                ->body('Aguarde o término da confirmação atual.')
                ->warning()
                ->send();
            $this->dispatch('erp-transf-feedback', tipo: 'ok', texto: 'Confirmação em andamento…');

            return;
        }

        $this->transferConfirmando = true;

        try {
            if (is_array($qtds)) {
                foreach ($qtds as $index => $qtd) {
                    $idx = (int) $index;
                    if (! isset($this->transferItens[$idx])) {
                        continue;
                    }
                    $parsed = BrDecimal::tryParse($qtd, 3);
                    if ($parsed === null || $parsed <= 0) {
                        continue;
                    }
                    $this->transferItens[$idx]['qtd'] = $this->fmtQty($parsed);
                }
            }

            if (is_array($precos) && EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? '')) === EstoqueTransferenciaPreco::DIGITADO) {
                foreach ($precos as $index => $valor) {
                    $idx = (int) $index;
                    if (! isset($this->transferItens[$idx])) {
                        continue;
                    }
                    $parsed = BrDecimal::tryParse($valor, 4);
                    if ($parsed === null || $parsed < 0) {
                        continue;
                    }
                    $this->transferItens[$idx]['valor_unitario_n'] = round($parsed, 4);
                    $this->transferItens[$idx]['valor_unitario'] = $this->fmtMoney($parsed);
                }
            }

            foreach (array_keys($this->transferItens) as $idx) {
                $this->recalcularTotalItem((int) $idx);
            }

            $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
            $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
            $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);

            $fiscal = app(EstoqueTransferenciaService::class)->avaliarFluxoFiscal($empresaId, $empresaId);
            if ($fiscal['exige_nfe'] && ! $fiscal['pode_emitir']) {
                Notification::make()
                    ->title('Fluxo fiscal não validado.')
                    ->body($fiscal['rotulo'])
                    ->warning()
                    ->send();
                $this->dispatch('erp-transf-feedback', tipo: 'erro', texto: (string) $fiscal['rotulo']);

                return;
            }

            $itens = [];
            foreach ($this->transferItens as $item) {
                $itens[] = [
                    'product_id' => (int) $item['product_id'],
                    'qtd' => BrDecimal::parse($item['qtd'] ?? 0, 3),
                    'valor_unitario' => (float) ($item['valor_unitario_n'] ?? 0),
                ];
            }

            try {
                $service = app(EstoqueTransferenciaService::class);
                $transf = $service->confirmar([
                    'empresa_id' => $empresaId,
                    'estoque_origem_id' => $origemId,
                    'estoque_destino_id' => $destinoId,
                    'data' => $this->transferFormId
                        ? (string) ($this->transferForm['data'] ?? '')
                        : now('America/Sao_Paulo')->toDateString(),
                    'observacoes' => (string) ($this->transferForm['observacoes'] ?? ''),
                    'idempotencia_token' => (string) ($this->transferForm['idempotencia_token'] ?? Str::uuid()),
                    'transferencia_id' => $this->transferFormId,
                    'tipo_preco' => EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? '')),
                    'funcionario_id' => (int) ($this->transferForm['funcionario_id'] ?? 0),
                    'plano_conta_id' => (int) ($this->transferForm['plano_conta_id'] ?? 0),
                    'itens' => $itens,
                ]);

                $this->closeTransferForm();
                $this->clearListSelection();
                $this->resetTable();

                Notification::make()
                    ->title('Transferência confirmada.')
                    ->body('Nº '.$transf->numero.' — estoque movido entre depósitos.')
                    ->success()
                    ->send();
            } catch (EstoqueTransferenciaException $e) {
                $this->atualizarSaldosItens();
                Notification::make()->title('Não foi possível confirmar.')->body($e->getMessage())->warning()->send();
                $this->dispatch('erp-transf-feedback', tipo: 'erro', texto: $e->getMessage());
            } catch (\Throwable $e) {
                Notification::make()->title('Erro ao confirmar.')->body($e->getMessage())->danger()->send();
                $this->dispatch('erp-transf-feedback', tipo: 'erro', texto: $e->getMessage());
            }
        } finally {
            $this->transferConfirmando = false;
        }
    }

    /**
     * @return list<array{id:int,label:string}>
     */
    public function depositosEmpresaAtiva(): array
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        if ($empresaId <= 0) {
            return [];
        }

        return Estoque::query()
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderByRaw('CAST(codigo AS UNSIGNED)')
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nome'])
            ->map(fn (Estoque $e): array => [
                'id' => (int) $e->id,
                'label' => trim($e->codigo.' — '.$e->nome),
            ])
            ->all();
    }

    public function transferTotais(): array
    {
        $qtd = 0.0;
        $valor = 0.0;
        foreach ($this->transferItens as $item) {
            $qtdItem = BrDecimal::parse($item['qtd'] ?? 0, 3);
            $qtd += $qtdItem;
            $valor += EstoqueTransferenciaPreco::total($qtdItem, (float) ($item['valor_unitario_n'] ?? 0));
        }

        return [
            'produtos' => count($this->transferItens),
            'quantidade' => $this->fmtQty($qtd),
            'valor' => $this->fmtMoney($valor),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function tiposPrecoTransferencia(): array
    {
        return EstoqueTransferenciaPreco::tipos();
    }

    public function fluxoFiscalTransferencia(): array
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        return app(EstoqueTransferenciaService::class)->avaliarFluxoFiscal($empresaId, $empresaId);
    }

    private function prepararInclusaoProduto(int $productId): void
    {
        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        if ($origemId <= 0 || $destinoId <= 0 || $origemId === $destinoId) {
            Notification::make()->title('Selecione depósitos de origem e destino diferentes.')->warning()->send();
            $this->skipRender();

            return;
        }

        $product = Product::query()
            ->whereKey($productId)
            ->where('ativo', true)
            ->first($this->colunasProdutoTransferencia());

        if ($product === null) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();
            $this->skipRender();

            return;
        }

        try {
            $mapa = (new EstoqueTransferenciaSaldoCompat())->mapaSaldosTransferencia([$productId], $origemId, $destinoId);
            $saldo = $mapa[$productId] ?? null;
            if ($saldo === null) {
                throw new EstoqueTransferenciaException('Não foi possível ler o saldo do produto.');
            }
            if ($saldo['bloqueado']) {
                throw new EstoqueTransferenciaException(
                    'Transferência bloqueada para '.trim((string) $product->descricao)
                    .': saldo dos depósitos é maior que o estoque global do produto.'
                );
            }
        } catch (EstoqueTransferenciaException $e) {
            Notification::make()->title('Item bloqueado.')->body($e->getMessage())->warning()->send();
            $this->skipRender();

            return;
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $unitario = EstoqueTransferenciaPreco::unitario($product, $tipo);
        $this->transferInclusaoProductId = $productId;
        $this->transferInclusaoQtd = '1';
        $this->transferInclusaoValor = $this->fmtMoney($unitario);
        $this->fecharSugestoesProduto();
        $this->dispatch('erp-transf-sugestoes', itens: []);
        $this->dispatch(
            'erp-transf-inclusao',
            productId: $productId,
            qtd: $this->transferInclusaoQtd,
            valor: $this->transferInclusaoValor,
            digitado: $tipo === EstoqueTransferenciaPreco::DIGITADO,
        );
        $this->skipRender();
    }

    private function incluirProdutoTransferencia(int $productId, float $qtd, mixed $valorDigitado = null): void
    {
        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);

        $product = Product::query()
            ->whereKey($productId)
            ->where('ativo', true)
            ->first($this->colunasProdutoTransferencia());

        if ($product === null) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();
            $this->skipRender();

            return;
        }

        try {
            $compat = new EstoqueTransferenciaSaldoCompat();
            $mapa = $compat->mapaSaldosTransferencia([$productId], $origemId, $destinoId);
            $saldo = $mapa[$productId] ?? null;
            if ($saldo === null) {
                throw new EstoqueTransferenciaException('Não foi possível ler o saldo do produto.');
            }
            if ($saldo['bloqueado']) {
                throw new EstoqueTransferenciaException(
                    'Transferência bloqueada para '.trim((string) $product->descricao)
                    .': saldo dos depósitos é maior que o estoque global do produto.'
                );
            }

            $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
            $unitarioDigitado = ($tipo === EstoqueTransferenciaPreco::DIGITADO && $valorDigitado !== null)
                ? round((float) $valorDigitado, 4)
                : null;

            foreach ($this->transferItens as $idx => $item) {
                if ((int) $item['product_id'] !== $productId) {
                    continue;
                }

                $novaQtd = round(BrDecimal::parse($item['qtd'], 3) + $qtd, 3);
                if ($novaQtd - $saldo['disponivel_origem'] > 0.0005) {
                    throw new EstoqueTransferenciaException(
                        'Estoque insuficiente na origem para '.trim((string) $product->descricao)
                        .' (disponível: '.$this->fmtQty($saldo['disponivel_origem']).').'
                    );
                }

                $linhaMesclada = $this->montarItemLinha(
                    $product,
                    $saldo['disponivel_origem'],
                    $saldo['destino'],
                    $novaQtd,
                );
                if ($tipo === EstoqueTransferenciaPreco::DIGITADO) {
                    $precoLinha = $unitarioDigitado ?? (float) ($item['valor_unitario_n'] ?? $linhaMesclada['valor_unitario_n']);
                    $linhaMesclada['valor_unitario_n'] = $precoLinha;
                    $linhaMesclada['valor_unitario'] = $this->fmtMoney($precoLinha);
                    $linhaMesclada['valor_total'] = $this->fmtMoney(
                        EstoqueTransferenciaPreco::total($novaQtd, $precoLinha)
                    );
                }
                $this->transferItens[$idx] = $linhaMesclada;
                $this->limparBuscaInclusao();
                $this->dispatch('erp-transf-item-upsert', index: $idx, item: $this->itemParaJs($this->transferItens[$idx], $idx), merged: true);
                $this->dispatch('erp-transf-focus-busca');
                $this->skipRender();

                return;
            }

            if ($qtd - $saldo['disponivel_origem'] > 0.0005) {
                throw new EstoqueTransferenciaException(
                    'Estoque insuficiente na origem para '.trim((string) $product->descricao)
                    .' (disponível: '.$this->fmtQty($saldo['disponivel_origem']).').'
                );
            }

            $linha = $this->montarItemLinha($product, $saldo['disponivel_origem'], $saldo['destino'], $qtd, $unitarioDigitado);
            $this->transferItens[] = $linha;
            $index = count($this->transferItens) - 1;
            $this->limparBuscaInclusao();
            $this->dispatch('erp-transf-item-upsert', index: $index, item: $this->itemParaJs($linha, $index), merged: false);
            $this->dispatch('erp-transf-focus-busca');
            $this->skipRender();
        } catch (EstoqueTransferenciaException $e) {
            Notification::make()->title('Item bloqueado.')->body($e->getMessage())->warning()->send();
            $this->skipRender();
        }
    }

    private function atualizarSaldosItens(): void
    {
        if ($this->transferItens === []) {
            return;
        }

        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        $ids = array_map(static fn (array $item): int => (int) $item['product_id'], $this->transferItens);
        $mapa = (new EstoqueTransferenciaSaldoCompat())->mapaSaldosTransferencia($ids, $origemId, $destinoId);

        foreach ($this->transferItens as $idx => $item) {
            $pid = (int) $item['product_id'];
            $saldo = $mapa[$pid] ?? ['disponivel_origem' => 0.0, 'destino' => 0.0];
            $this->transferItens[$idx]['saldo_origem_n'] = (float) $saldo['disponivel_origem'];
            $this->transferItens[$idx]['saldo_destino_n'] = (float) $saldo['destino'];
            $this->transferItens[$idx]['saldo_origem'] = $this->fmtQty((float) $saldo['disponivel_origem']);
            $this->transferItens[$idx]['saldo_destino'] = $this->fmtQty((float) $saldo['destino']);
        }
    }

    private function abrirTransferencia(int $id, bool $somenteLeitura): void
    {
        $transf = EstoqueTransferencia::query()
            ->with(['itens', 'estoqueOrigem:id,codigo,nome', 'estoqueDestino:id,codigo,nome'])
            ->whereKey($id)
            ->first();

        if ($transf === null) {
            Notification::make()->title('Transferência não encontrada.')->warning()->send();

            return;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        if ((int) $transf->empresa_origem_id !== $empresaId) {
            Notification::make()->title('Transferência de outra empresa.')->warning()->send();

            return;
        }

        $this->resetTransferForm();
        $this->transferFormId = (int) $transf->id;
        $this->transferFormSomenteLeitura = $somenteLeitura || $transf->isConfirmada() || $transf->isCancelada();
        $rels = ['usuario:id,name'];
        if (Schema::hasColumn('estoque_transferencias', 'aceite_por')) {
            $rels[] = 'aceitePorUser:id,name';
        }
        if (Schema::hasColumn('estoque_transferencias', 'funcionario_id')) {
            $rels[] = 'funcionario:id,codigo,nome';
        }
        if (Schema::hasColumn('estoque_transferencias', 'plano_conta_id')) {
            $rels[] = 'planoConta:id,codigo,descricao';
        }
        $transf->loadMissing($rels);
        $this->carregarOpcoesCabecalhoTransferencia();
        $fiscal = $this->fluxoFiscalTransferencia();
        $funcLabel = $transf->funcionario
            ? trim((string) $transf->funcionario->codigo.' — '.(string) $transf->funcionario->nome)
            : '—';
        $planoLabel = $transf->planoConta
            ? trim((string) $transf->planoConta->codigo.' — '.(string) $transf->planoConta->descricao)
            : '—';
        $this->transferForm = [
            'numero' => (string) $transf->numero,
            'data' => $transf->data?->format('Y-m-d') ?? '',
            'estoque_origem_id' => (string) $transf->estoque_origem_id,
            'estoque_destino_id' => (string) $transf->estoque_destino_id,
            'observacoes' => (string) ($transf->observacoes ?? ''),
            'idempotencia_token' => (string) ($transf->idempotencia_token ?? ''),
            'situacao' => $transf->situacaoLabel(),
            'busca' => '',
            'tipo_preco' => EstoqueTransferenciaPreco::normalizar((string) ($transf->tipo_preco ?? '')),
            'funcionario_id' => (string) ((int) ($transf->funcionario_id ?? 0) ?: ''),
            'plano_conta_id' => (string) ((int) ($transf->plano_conta_id ?? 0) ?: ''),
            'funcionario' => $funcLabel,
            'plano_contas' => $planoLabel,
            'usuario' => (string) ($transf->usuario?->name ?? $this->nomeUsuarioAtual()),
            'aceite' => $transf->temAceiteEfetivo()
                ? (string) ($transf->aceitePorUser?->name ?? '—')
                : '—',
            'aceite_em' => $transf->temAceiteEfetivo() && $transf->aceite_em
                ? $transf->aceite_em->timezone('America/Sao_Paulo')->format('d/m/Y H:i')
                : '—',
            'fiscal' => $fiscal['rotulo'],
            'reposicao_periodo' => 'hoje',
            'reposicao_de' => now('America/Sao_Paulo')->toDateString(),
            'reposicao_ate' => now('America/Sao_Paulo')->toDateString(),
        ];

        $productIds = $transf->itens->pluck('product_id')->map(fn ($id): int => (int) $id)->all();
        $produtos = $productIds === []
            ? collect()
            : Product::query()->whereIn('id', $productIds)->get($this->colunasProdutoTransferencia())->keyBy('id');
        $unidades = $produtos->mapWithKeys(fn (Product $p) => [(int) $p->id => (string) ($p->unidade ?? 'UN')]);

        $movPorProduto = [];
        if ($this->transferFormSomenteLeitura) {
            $movs = EstoqueMovimentacao::query()
                ->where('origem_tipo', 'estoque_transferencia')
                ->where('origem_id', (int) $transf->id)
                ->orderBy('id')
                ->limit(400)
                ->get(['produto_id', 'estoque_id', 'quantidade', 'saldo_anterior', 'saldo_atual']);

            foreach ($movs as $mov) {
                $pid = (int) $mov->produto_id;
                $eid = (int) $mov->estoque_id;
                $movPorProduto[$pid][$eid] = [
                    'antes' => (float) $mov->saldo_anterior,
                    'depois' => (float) $mov->saldo_atual,
                ];
            }
        }

        $origemId = (int) $transf->estoque_origem_id;
        $destinoId = (int) $transf->estoque_destino_id;

        $tipoPreco = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $this->transferItens = $transf->itens->map(function ($item) use ($unidades, $produtos, $movPorProduto, $origemId, $destinoId, $tipoPreco): array {
            $pid = (int) $item->product_id;
            $qtd = (float) $item->qtd;
            $origemAntes = $movPorProduto[$pid][$origemId]['antes'] ?? (float) ($item->qtd_disponivel_origem ?? 0);
            $destinoAntes = $movPorProduto[$pid][$destinoId]['antes'] ?? 0.0;
            $product = $produtos->get($pid);
            $unitario = $item->valor_unitario !== null
                ? (float) $item->valor_unitario
                : ($product instanceof Product
                    ? EstoqueTransferenciaPreco::unitario($product, $tipoPreco)
                    : 0.0);

            return [
                'product_id' => $pid,
                'codigo' => (string) ($item->produto_codigo ?? ''),
                'descricao' => (string) ($item->produto_descricao ?? ''),
                'unidade' => (string) ($unidades[$pid] ?? 'UN'),
                'saldo_origem' => $this->fmtQty($origemAntes),
                'saldo_destino' => $this->fmtQty($destinoAntes),
                'saldo_origem_n' => $origemAntes,
                'saldo_destino_n' => $destinoAntes,
                'qtd' => $this->fmtQty($qtd),
                'valor_unitario' => $this->fmtMoney($unitario),
                'valor_unitario_n' => round($unitario, 4),
                'valor_total' => $this->fmtMoney(EstoqueTransferenciaPreco::total($qtd, $unitario)),
            ];
        })->all();

        if (! $this->transferFormSomenteLeitura) {
            $this->atualizarSaldosItens();
        }

        $this->carregarMovimentacoes((int) $transf->id);
        $this->showTransferForm = true;
    }

    private function carregarMovimentacoes(int $transferenciaId): void
    {
        $this->transferMovimentacoes = EstoqueMovimentacao::query()
            ->with('estoque:id,codigo,nome')
            ->where('origem_tipo', 'estoque_transferencia')
            ->where('origem_id', $transferenciaId)
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'data_movimentacao', 'tipo', 'quantidade', 'saldo_anterior', 'saldo_atual', 'estoque_id', 'observacao'])
            ->map(function (EstoqueMovimentacao $mov): array {
                $dep = $mov->estoque;
                $depLabel = $dep
                    ? trim((string) $dep->codigo.' — '.(string) $dep->nome)
                    : '—';

                return [
                    'data' => $mov->data_movimentacao?->format('d/m/Y H:i') ?? '—',
                    'tipo' => EstoqueMovimentacao::tipoLabel((string) $mov->tipo),
                    'qtd' => $this->fmtQty((float) $mov->quantidade),
                    'deposito' => $depLabel,
                    'saldo_antes' => $this->fmtQty((float) $mov->saldo_anterior),
                    'saldo_depois' => $this->fmtQty((float) $mov->saldo_atual),
                    'obs' => (string) ($mov->observacao ?? ''),
                ];
            })
            ->all();
    }

    private function carregarSugestoesProduto(string $term): void
    {
        if (mb_strlen($term) < 2) {
            $this->fecharSugestoesProduto();

            return;
        }

        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        $like = '%'.$term.'%';
        $prefix = $term.'%';
        $somenteDigitos = ctype_digit($term);

        $products = Product::query()
            ->where('ativo', true)
            ->where(function ($query) use ($term, $like, $somenteDigitos): void {
                $query->where('descricao', 'like', $like)
                    ->orWhere('codigo', 'like', $like)
                    ->orWhere('referencia', 'like', $like)
                    ->orWhere('codigo_barras', 'like', $like)
                    ->orWhere('codigo_barras_caixa', 'like', $like);
                if ($somenteDigitos) {
                    $query->orWhere('codigo', $term)
                        ->orWhere('codigo_barras', $term)
                        ->orWhere('codigo_barras_caixa', $term);
                }
            })
            ->orderByRaw(
                'CASE WHEN codigo = ? OR codigo_barras = ? OR codigo_barras_caixa = ? THEN 0 WHEN descricao LIKE ? THEN 1 ELSE 2 END',
                [$term, $term, $term, $prefix]
            )
            ->orderBy('descricao')
            ->limit(12)
            ->get(['id', 'codigo', 'descricao']);

        $ids = $products->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $mapa = (new EstoqueTransferenciaSaldoCompat())->mapaSaldosTransferencia($ids, $origemId, $destinoId);

        $this->produtoSugestoes = $products
            ->map(function (Product $product) use ($mapa): array {
                $disp = (float) ($mapa[(int) $product->id]['disponivel_origem'] ?? 0);

                return [
                    'id' => (int) $product->id,
                    'codigo' => (string) $product->codigo,
                    'descricao' => (string) $product->descricao,
                    'disponivel' => $this->fmtQty($disp),
                ];
            })
            ->all();

        $this->selectedProdutoSugestaoIndex = 0;
    }

    /**
     * @param  array{disponivel_origem?:float,destino?:float}|Product  $product
     */
    private function montarItemLinha(Product $product, float $saldoOrigem, float $saldoDestino, float $qtd, mixed $digitado = null): array
    {
        $unidade = trim((string) ($product->unidade ?? ''));
        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $unitario = EstoqueTransferenciaPreco::unitario($product, $tipo, $digitado);

        return [
            'product_id' => (int) $product->id,
            'codigo' => (string) $product->codigo,
            'descricao' => (string) $product->descricao,
            'unidade' => $unidade !== '' ? $unidade : 'UN',
            'saldo_origem' => $this->fmtQty($saldoOrigem),
            'saldo_destino' => $this->fmtQty($saldoDestino),
            'saldo_origem_n' => $saldoOrigem,
            'saldo_destino_n' => $saldoDestino,
            'qtd' => $this->fmtQty($qtd),
            'valor_unitario' => $this->fmtMoney($unitario),
            'valor_unitario_n' => $unitario,
            'valor_total' => $this->fmtMoney(EstoqueTransferenciaPreco::total($qtd, $unitario)),
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function itemParaJs(array $item, int $index): array
    {
        $qtd = BrDecimal::parse($item['qtd'] ?? 0, 3);
        $origem = (float) ($item['saldo_origem_n'] ?? 0);
        $destino = (float) ($item['saldo_destino_n'] ?? 0);

        return [
            'index' => $index,
            'product_id' => (int) $item['product_id'],
            'codigo' => (string) $item['codigo'],
            'descricao' => (string) $item['descricao'],
            'unidade' => (string) $item['unidade'],
            'saldo_origem' => (string) $item['saldo_origem'],
            'saldo_destino' => (string) $item['saldo_destino'],
            'saldo_origem_n' => $origem,
            'saldo_destino_n' => $destino,
            'qtd' => (string) $item['qtd'],
            'final_origem' => $this->fmtQty($origem - $qtd),
            'final_destino' => $this->fmtQty($destino + $qtd),
            'valor_unitario' => (string) ($item['valor_unitario'] ?? '0,00'),
            'valor_unitario_n' => (float) ($item['valor_unitario_n'] ?? 0),
            'valor_total' => (string) ($item['valor_total'] ?? '0,00'),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function depositosSelecionadosOuAviso(): array
    {
        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        if ($origemId <= 0 || $destinoId <= 0 || $origemId === $destinoId) {
            Notification::make()->title('Selecione depósitos de origem e destino diferentes.')->warning()->send();

            return [0, 0];
        }

        return [$origemId, $destinoId];
    }

    /**
     * @param  array<int, float>  $qtdsPorProduto
     */
    private function carregarGradePorQuantidades(array $qtdsPorProduto): void
    {
        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        $ids = array_keys($qtdsPorProduto);
        if ($ids === []) {
            $this->transferItens = [];

            return;
        }

        $products = Product::query()
            ->whereIn('id', $ids)
            ->where('ativo', true)
            ->get(array_values(array_unique([...$this->colunasProdutoTransferencia(), 'is_servico'])))
            ->keyBy('id');

        $mapa = (new EstoqueTransferenciaSaldoCompat())->mapaSaldosTransferencia($ids, $origemId, $destinoId);
        $linhas = [];
        $ignorados = 0;

        foreach ($qtdsPorProduto as $productId => $qtd) {
            $productId = (int) $productId;
            $qtd = round((float) $qtd, 3);
            $product = $products->get($productId);
            $saldo = $mapa[$productId] ?? null;
            if ($product === null || (bool) $product->is_servico || $qtd <= 0.0005 || $saldo === null || $saldo['bloqueado']) {
                $ignorados++;
                continue;
            }

            $linhas[] = $this->montarItemLinha(
                $product,
                (float) $saldo['disponivel_origem'],
                (float) $saldo['destino'],
                $qtd,
            );
        }

        $this->transferItens = $linhas;
        $this->limparBuscaInclusao();

        if ($ignorados > 0) {
            Notification::make()
                ->title($ignorados.' item(ns) ficaram de fora.')
                ->body('Produto inativo, serviço ou saldo inconsistente entre depósitos.')
                ->warning()
                ->send();
        }
    }

    private function fmtDataBr(string $iso): string
    {
        $partes = explode('-', $iso);
        if (count($partes) !== 3) {
            return $iso;
        }

        return $partes[2].'/'.$partes[1].'/'.$partes[0];
    }

    private function limparBuscaInclusao(): void
    {
        $this->transferForm['busca'] = '';
        $this->limparProdutoInclusao();
        $this->fecharSugestoesProduto();
        $this->dispatch('erp-transf-sugestoes', itens: []);
        $this->dispatch('erp-transf-limpar-busca');
        $this->dispatch('erp-transf-inclusao-limpar');
    }

    private function limparProdutoInclusao(): void
    {
        $this->transferInclusaoProductId = 0;
        $this->transferInclusaoQtd = '1';
        $this->transferInclusaoValor = '0,00';
    }

    private function reaplicarPrecoInclusao(): void
    {
        if ($this->transferInclusaoProductId <= 0) {
            return;
        }

        $product = Product::query()
            ->whereKey($this->transferInclusaoProductId)
            ->where('ativo', true)
            ->first($this->colunasProdutoTransferencia());

        if ($product === null) {
            $this->limparProdutoInclusao();

            return;
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $digitado = $tipo === EstoqueTransferenciaPreco::DIGITADO
            ? $this->transferInclusaoValor
            : null;
        $unitario = EstoqueTransferenciaPreco::unitario($product, $tipo, $digitado);
        $this->transferInclusaoValor = $this->fmtMoney($unitario);
    }

    private function resetTransferForm(): void
    {
        $this->transferFormId = null;
        $this->transferItens = [];
        $this->transferMovimentacoes = [];
        $this->limparProdutoInclusao();
        $this->transferForm = [
            'numero' => '(novo)',
            'data' => now('America/Sao_Paulo')->format('Y-m-d'),
            'estoque_origem_id' => '',
            'estoque_destino_id' => '',
            'observacoes' => '',
            'idempotencia_token' => (string) Str::uuid(),
            'situacao' => 'Nova',
            'busca' => '',
            'tipo_preco' => EstoqueTransferenciaPreco::CUSTO,
            'funcionario_id' => '',
            'plano_conta_id' => '',
            'funcionario' => '—',
            'plano_contas' => '—',
            'usuario' => $this->nomeUsuarioAtual(),
            'aceite' => '—',
            'aceite_em' => '—',
            'fiscal' => $this->fluxoFiscalTransferencia()['rotulo'],
            'reposicao_periodo' => 'hoje',
            'reposicao_de' => now('America/Sao_Paulo')->toDateString(),
            'reposicao_ate' => now('America/Sao_Paulo')->toDateString(),
        ];
        $this->fecharSugestoesProduto();
    }

    /**
     * @return list<string>
     */
    private function colunasProdutoTransferencia(): array
    {
        $cols = ['id', 'codigo', 'descricao', 'unidade', 'ativo'];
        foreach (['preco_custo', 'e_medio', 'preco_venda', 'preco_compra', 'ult_compra'] as $col) {
            if (Schema::hasColumn('products', $col)) {
                $cols[] = $col;
            }
        }

        return $cols;
    }

    private function reaplicarPrecosItens(): void
    {
        if ($this->transferItens === []) {
            return;
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $ids = [];
        foreach ($this->transferItens as $item) {
            $ids[] = (int) $item['product_id'];
        }

        $products = Product::query()
            ->whereIn('id', $ids)
            ->get($this->colunasProdutoTransferencia())
            ->keyBy('id');

        foreach ($this->transferItens as $idx => $item) {
            $product = $products->get((int) $item['product_id']);
            if (! $product instanceof Product) {
                continue;
            }

            $digitado = $tipo === EstoqueTransferenciaPreco::DIGITADO
                ? ($item['valor_unitario_n'] ?? null)
                : null;
            $unitario = EstoqueTransferenciaPreco::unitario($product, $tipo, $digitado);
            $this->transferItens[$idx]['valor_unitario_n'] = $unitario;
            $this->transferItens[$idx]['valor_unitario'] = $this->fmtMoney($unitario);
            $this->recalcularTotalItem((int) $idx);
        }
    }

    private function recalcularTotalItem(int $index): void
    {
        if (! isset($this->transferItens[$index])) {
            return;
        }

        $qtd = BrDecimal::parse($this->transferItens[$index]['qtd'] ?? 0, 3);
        $unitario = (float) ($this->transferItens[$index]['valor_unitario_n'] ?? 0);
        $this->transferItens[$index]['valor_total'] = $this->fmtMoney(
            EstoqueTransferenciaPreco::total($qtd, $unitario)
        );
    }

    private function carregarOpcoesCabecalhoTransferencia(): void
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $this->transferFuncionarios = [];
        $this->transferPlanosContas = [];

        if ($empresaId > 0 && Schema::hasTable('rh_funcionarios')) {
            $this->transferFuncionarios = RhFuncionario::query()
                ->where('ativo', true)
                ->whereNull('data_demissao')
                ->where(function ($q) use ($empresaId): void {
                    $q->where('empresa_id', $empresaId)->orWhereNull('empresa_id');
                })
                ->orderBy('nome')
                ->limit(200)
                ->get(['id', 'codigo', 'nome'])
                ->map(static fn (RhFuncionario $f): array => [
                    'id' => (int) $f->id,
                    'label' => trim((string) $f->codigo.' — '.(string) $f->nome),
                ])
                ->all();
        }

        if (Schema::hasTable('planos_contas')) {
            $this->transferPlanosContas = PlanoConta::query()
                ->where('ativo', true)
                ->orderBy('codigo')
                ->limit(300)
                ->get(['id', 'codigo', 'descricao'])
                ->map(static fn (PlanoConta $p): array => [
                    'id' => (int) $p->id,
                    'label' => trim((string) $p->codigo.' — '.(string) $p->descricao),
                ])
                ->all();
        }
    }

    private function funcionarioPadraoTransferencia(): string
    {
        $userId = (int) (Auth::id() ?? 0);
        if ($userId <= 0 || ! Schema::hasTable('rh_funcionarios') || ! Schema::hasColumn('rh_funcionarios', 'user_id')) {
            return '';
        }

        $id = (int) (RhFuncionario::query()
            ->where('user_id', $userId)
            ->where('ativo', true)
            ->value('id') ?? 0);

        return $id > 0 ? (string) $id : '';
    }

    private function nomeUsuarioAtual(): string
    {
        $user = Auth::user();
        $nome = trim((string) ($user?->name ?? ''));

        return $nome !== '' ? $nome : '—';
    }

    /**
     * @param  array<int|string, mixed>|null  $qtds
     * @param  array<int|string, mixed>|null  $precos
     */
    private function aplicarQtdsPrecosTransferencia(?array $qtds, ?array $precos): void
    {
        if (is_array($qtds)) {
            foreach ($qtds as $index => $qtd) {
                $idx = (int) $index;
                if (! isset($this->transferItens[$idx])) {
                    continue;
                }
                $parsed = BrDecimal::tryParse($qtd, 3);
                if ($parsed === null || $parsed <= 0) {
                    continue;
                }
                $this->transferItens[$idx]['qtd'] = $this->fmtQty($parsed);
            }
        }

        if (is_array($precos) && EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? '')) === EstoqueTransferenciaPreco::DIGITADO) {
            foreach ($precos as $index => $valor) {
                $idx = (int) $index;
                if (! isset($this->transferItens[$idx])) {
                    continue;
                }
                $parsed = BrDecimal::tryParse($valor, 4);
                if ($parsed === null || $parsed < 0) {
                    continue;
                }
                $this->transferItens[$idx]['valor_unitario_n'] = round($parsed, 4);
                $this->transferItens[$idx]['valor_unitario'] = $this->fmtMoney($parsed);
            }
        }

        foreach (array_keys($this->transferItens) as $idx) {
            $this->recalcularTotalItem((int) $idx);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotImpressaoTransferencia(): array
    {
        if ($this->transferFormSomenteLeitura && $this->transferFormId) {
            $transf = EstoqueTransferencia::query()
                ->with(['itens.product', 'estoqueOrigem', 'estoqueDestino', 'funcionario'])
                ->find($this->transferFormId);

            if ($transf !== null) {
                return EstoqueTransferenciaReport::snapshotFromTransferencia($transf);
            }
        }

        $origemId = (int) ($this->transferForm['estoque_origem_id'] ?? 0);
        $destinoId = (int) ($this->transferForm['estoque_destino_id'] ?? 0);
        $funcId = (int) ($this->transferForm['funcionario_id'] ?? 0);
        $origem = $origemId > 0 ? Estoque::query()->find($origemId) : null;
        $destino = $destinoId > 0 ? Estoque::query()->find($destinoId) : null;
        $funcionario = $funcId > 0 ? RhFuncionario::query()->find($funcId) : null;
        $situacao = (string) ($this->transferForm['situacao'] ?? 'Nova');
        $situacaoNorm = mb_strtolower($situacao, 'UTF-8');
        $provisoria = ! in_array($situacaoNorm, ['confirmada', 'confirmado', 'cancelada', 'cancelado'], true);
        $dataIso = (string) ($this->transferForm['data'] ?? '');
        $dataBr = $dataIso;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dataIso, $partes) === 1) {
            $dataBr = $partes[3].'/'.$partes[2].'/'.$partes[1];
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $itens = [];
        foreach ($this->transferItens as $item) {
            $itens[] = [
                'codigo' => (string) ($item['codigo'] ?? ''),
                'descricao' => (string) ($item['descricao'] ?? ''),
                'unidade' => (string) ($item['unidade'] ?? 'UN'),
                'qtd' => BrDecimal::parse($item['qtd'] ?? 0, 3),
                'valor_unitario' => (float) ($item['valor_unitario_n'] ?? 0),
                'valor_total' => BrDecimal::parse($item['valor_total'] ?? 0, 2),
            ];
        }

        return [
            'provisoria' => $provisoria,
            'numero' => (string) ($this->transferForm['numero'] ?? ''),
            'data' => $dataBr,
            'situacao' => $provisoria ? 'Provisória' : $situacao,
            'origem' => EstoqueTransferenciaReport::depositoLabel($origem),
            'destino' => EstoqueTransferenciaReport::depositoLabel($destino),
            'responsavel' => EstoqueTransferenciaReport::funcionarioNome($funcionario),
            'observacoes' => (string) ($this->transferForm['observacoes'] ?? ''),
            'tipo_preco' => EstoqueTransferenciaPreco::tipos()[$tipo] ?? $tipo,
            'itens' => $itens,
        ];
    }

    private function fmtQty(float $value): string
    {
        return number_format($value, 3, ',', '.');
    }

    private function fmtMoney(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }
}
