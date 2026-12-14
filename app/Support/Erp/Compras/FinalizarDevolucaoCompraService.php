<?php

namespace App\Support\Erp\Compras;

use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\DevolucaoCompra;
use App\Models\DevolucaoCompraItem;
use App\Models\EstoqueMovimentacao;
use App\Models\Product;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\EstoqueMovimentacaoContext;
use App\Support\Erp\EstoqueMovimentacaoDocumento;
use App\Support\Erp\ProductEstoqueSaldoService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Finaliza devolução de compra: baixa estoque (retorno ao fornecedor).
 *
 * Cancelamento de devolução finalizada não é suportado aqui — só aberta
 * (ver ListDevolucoesCompra::cancelDevolucao).
 */
final class FinalizarDevolucaoCompraService
{
    public const OPERACAO = 'FINALIZAR_DEVOLUCAO_COMPRA';

    /** @var array{estoque_movimentou: bool, abatido: float, a_acertar: float}|null */
    private ?array $ultimoResumo = null;

    public function __construct(
        private readonly ProductEstoqueSaldoService $saldos = new ProductEstoqueSaldoService(),
        private readonly ErpOperacaoLogService $operacaoLog = new ErpOperacaoLogService(),
        private readonly DevolucaoCompraEstoquePolicy $politica = new DevolucaoCompraEstoquePolicy(),
        private readonly DevolucaoCompraFinanceiroService $financeiro = new DevolucaoCompraFinanceiroService(),
    ) {}

    /**
     * Aplica efeitos de finalização na devolução já persistida (situacao ainda
     * pode estar aberta; este método marca finalizada ao concluir).
     *
     * Tudo ocorre em uma única transação com a devolução e a compra travadas
     * (lock devolução -> compra, mesma ordem da gravação). Assim uma segunda
     * finalização concorrente espera, relê a situação e não baixa estoque de novo.
     *
     * @throws DomainException
     */
    public function finalizar(DevolucaoCompra $devolucao): DevolucaoCompra
    {
        $devolucaoId = (int) $devolucao->id;
        $empresaContexto = ErpContext::currentEmpresaId();

        $this->ultimoResumo = null;

        /** @var array{0: DevolucaoCompra, 1: bool} $resultado */
        $resultado = DB::transaction(function () use ($devolucaoId, $empresaContexto): array {
            $locked = DevolucaoCompra::query()
                ->whereKey($devolucaoId)
                ->when($empresaContexto, fn ($q, int $eid) => $q->where('empresa_id', $eid))
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw new DomainException('Devolução de compra não encontrada.');
            }

            if ($locked->situacao === DevolucaoCompra::SITUACAO_FINALIZADA) {
                return [$locked, false];
            }

            if ($locked->situacao === DevolucaoCompra::SITUACAO_CANCELADA) {
                throw new DomainException('Devolução cancelada não pode ser finalizada.');
            }

            if ($locked->situacao !== DevolucaoCompra::SITUACAO_ABERTA) {
                throw new DomainException('Somente devolução aberta pode ser finalizada.');
            }

            $compra = $locked->compra_id
                ? Compra::query()->whereKey($locked->compra_id)->lockForUpdate()->first()
                : null;

            if (! $compra) {
                throw new DomainException('Devolução sem compra de origem.');
            }

            if ($compra->status === Compra::STATUS_CANCELADA) {
                throw new DomainException('Não é possível devolver compra cancelada.');
            }

            if ($compra->status !== Compra::STATUS_FECHADA) {
                throw new DomainException('Somente compra finalizada pode ser devolvida.');
            }

            if ($empresaContexto && (int) $compra->empresa_id !== (int) $empresaContexto) {
                throw new DomainException('Devolução de compra não encontrada.');
            }

            $locked->setRelation('compra', $compra);
            $locked->load('itens.product');

            if ($locked->itens->isEmpty()) {
                throw new DomainException('Devolução sem itens.');
            }

            $this->validarQuantidades($locked, $compra);

            $empresaId = $locked->empresa_id
                ? (int) $locked->empresa_id
                : ($compra->empresa_id ? (int) $compra->empresa_id : $empresaContexto);

            // Respeita o que a compra original fez: sem entrada não há baixa; com entrada,
            // baixa no mesmo depósito. Histórico insuficiente/ambíguo bloqueia (DomainException).
            $planoEstoque = $this->politica->planejarBaixa($locked, $compra, $empresaId);

            // Financeiro: abate contas a pagar em aberto da compra (vencimento crescente);
            // pago/à vista vira "a acertar com o fornecedor". Troca em garantia não movimenta.
            $planoFinanceiro = $this->financeiro->abater($locked, $compra, $empresaId);

            $this->baixarEstoque($locked, $planoEstoque, $empresaId);

            $qtdPorItem = [];
            foreach ($locked->itens as $item) {
                $compraItemId = $item->compra_item_id ? (int) $item->compra_item_id : 0;
                $qtd = round((float) $item->qtd, 4);
                if ($compraItemId <= 0 || $qtd <= 0) {
                    continue;
                }
                $qtdPorItem[$compraItemId] = round(($qtdPorItem[$compraItemId] ?? 0) + $qtd, 4);
            }

            $tipo = app(CompraDevolucaoIndicadorService::class)->classificarTipo(
                (int) $compra->id,
                $qtdPorItem,
                (int) $locked->id,
            );

            $locked->update([
                'situacao' => DevolucaoCompra::SITUACAO_FINALIZADA,
                'tipo_devolucao' => $tipo,
            ]);

            $estoqueLog = [
                'movimentou' => $planoEstoque['movimenta'],
                'motivo' => $planoEstoque['motivo'],
                'depositos' => array_values(array_unique(array_filter(
                    $planoEstoque['depositos'],
                    static fn ($id): bool => $id !== null,
                ))),
            ];

            // O log guarda os abatimentos que a reabertura precisa reverter exatamente;
            // por isso é gravado na mesma transação (sem ele, a reversão seria impossível).
            $this->operacaoLog->registrar(
                operacao: self::OPERACAO,
                resumo: $this->resumoLog((string) $locked->numero, $planoEstoque['movimenta'], $planoFinanceiro),
                origem: 'devolucao_compra',
                documentoTipo: 'devolucao_compra',
                documentoId: (int) $locked->id,
                documentoNumero: (string) $locked->numero,
                detalhes: [
                    'compra_id' => $compra->id,
                    'compra_numero' => $compra->numero,
                    'total' => round((float) $locked->total, 2),
                    'estoque' => $estoqueLog,
                    'financeiro' => $planoFinanceiro,
                ],
                empresaId: $empresaId,
            );

            $this->ultimoResumo = [
                'estoque_movimentou' => $planoEstoque['movimenta'],
                'abatido' => $planoFinanceiro['abatido'],
                'a_acertar' => $planoFinanceiro['a_acertar'],
            ];

            return [$locked, true];
        });

        [$locked] = $resultado;

        return $locked->fresh(['itens', 'compra']) ?? $locked;
    }

    /**
     * Texto curto do que a última finalização fez (estoque e financeiro), para a notificação.
     */
    public function descricaoResultado(): string
    {
        $r = $this->ultimoResumo;

        if ($r === null) {
            return '';
        }

        $partes = [$r['estoque_movimentou'] ? 'Estoque baixado.' : 'Esta devolução não movimentou estoque.'];

        if ($r['abatido'] > 0) {
            $partes[] = 'Abatido nas contas a pagar: R$ '.number_format($r['abatido'], 2, ',', '.').'.';
        }

        if ($r['a_acertar'] > 0) {
            $partes[] = 'A acertar com o fornecedor: R$ '.number_format($r['a_acertar'], 2, ',', '.').'.';
        }

        return implode(' ', $partes);
    }

    /**
     * @param  array<string, mixed>  $financeiro
     */
    private function resumoLog(string $numero, bool $movimentouEstoque, array $financeiro): string
    {
        $texto = 'Devolução compra #'.$numero.' finalizada ('
            .($movimentouEstoque ? 'baixa de estoque' : 'sem movimentação de estoque');

        if (($financeiro['abatido'] ?? 0) > 0) {
            $texto .= '; abatido R$ '.number_format((float) $financeiro['abatido'], 2, ',', '.').' em contas a pagar';
        }

        if (($financeiro['a_acertar'] ?? 0) > 0) {
            $texto .= '; a acertar com o fornecedor R$ '.number_format((float) $financeiro['a_acertar'], 2, ',', '.');
        }

        return $texto.').';
    }

    /**
     * Revalida no servidor, com a compra travada: vínculo de cada item com a compra
     * de origem, produto coerente e saldo devolvível (somando linhas repetidas).
     */
    private function validarQuantidades(DevolucaoCompra $devolucao, Compra $compra): void
    {
        $fiscal = app(\App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService::class);

        $ids = $devolucao->itens
            ->pluck('compra_item_id')
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $compraItens = $ids === []
            ? collect()
            : CompraItem::query()
                ->with('notaFornecedorItem')
                ->whereIn('id', $ids)
                ->get()
                ->keyBy(fn (CompraItem $ci): int => (int) $ci->id);

        $somaPorCompraItem = [];
        $descPorCompraItem = [];
        $legadoPorProduto = [];
        $descLegado = [];

        foreach ($devolucao->itens as $item) {
            $qtd = round((float) $item->qtd, 3);
            $desc = $item->produto_descricao ?: ('item #'.$item->item);

            if ($qtd <= 0) {
                throw new DomainException('Item com quantidade inválida na devolução.');
            }

            $compraItemId = $item->compra_item_id ? (int) $item->compra_item_id : 0;
            $compraItem = $compraItemId > 0 ? $compraItens->get($compraItemId) : null;

            // Devolução migrada do legado (codigo_legado) pode ter itens sem vínculo com
            // compra_itens: não altera o dado, mas valida por produto contra a compra de origem.
            // A UI nunca preenche codigo_legado, então não abre brecha para devoluções novas.
            if (! $compraItem && $compraItemId <= 0 && filled($devolucao->codigo_legado)) {
                $produtoId = $item->product_id ? (int) $item->product_id : 0;

                if ($produtoId <= 0) {
                    throw new DomainException("O item \"{$desc}\" da devolução migrada não possui produto cadastrado.");
                }

                $legadoPorProduto[$produtoId] = round(($legadoPorProduto[$produtoId] ?? 0) + $qtd, 3);
                $descLegado[$produtoId] = $desc;

                continue;
            }

            if (! $compraItem) {
                throw new DomainException("O item \"{$desc}\" não possui vínculo com a compra de origem.");
            }

            if ((int) $compraItem->compra_id !== (int) $compra->id) {
                throw new DomainException("O item \"{$desc}\" não pertence à compra de origem.");
            }

            if (
                $item->product_id
                && $compraItem->product_id
                && (int) $item->product_id !== (int) $compraItem->product_id
            ) {
                throw new DomainException("O produto do item \"{$desc}\" difere do produto da compra de origem.");
            }

            $somaPorCompraItem[$compraItemId] = round(($somaPorCompraItem[$compraItemId] ?? 0) + $qtd, 4);
            $descPorCompraItem[$compraItemId] = $desc;
        }

        if ($legadoPorProduto !== []) {
            $this->validarItensLegadoSemVinculo($devolucao, $compra, $legadoPorProduto, $descLegado, $somaPorCompraItem, $compraItens);
        }

        $jaDevolvidas = $fiscal->quantidadesJaDevolvidas(
            $compraItens->only(array_keys($somaPorCompraItem)),
            (int) $devolucao->id,
        );

        foreach ($somaPorCompraItem as $compraItemId => $qtd) {
            try {
                $fiscal->assertQuantidadePermitida(
                    $compraItens->get($compraItemId),
                    $qtd,
                    (int) $devolucao->id,
                    $jaDevolvidas[$compraItemId] ?? 0.0,
                );
            } catch (DomainException $e) {
                throw new DomainException(
                    "Quantidade devolvida de \"{$descPorCompraItem[$compraItemId]}\" excede o disponível. ".$e->getMessage()
                );
            }
        }
    }

    /**
     * Itens migrados do legado sem compra_item_id: sem alterar o dado, exige que o produto
     * conste na compra de origem e que a soma devolvida por produto não passe do comprado
     * (descontando outras devoluções finalizadas da mesma compra).
     *
     * @param  array<int, float>  $legadoPorProduto
     * @param  array<int, string>  $descLegado
     * @param  array<int, float>  $somaPorCompraItem
     * @param  \Illuminate\Support\Collection<int, CompraItem>  $compraItens
     */
    private function validarItensLegadoSemVinculo(
        DevolucaoCompra $devolucao,
        Compra $compra,
        array $legadoPorProduto,
        array $descLegado,
        array $somaPorCompraItem,
        $compraItens,
    ): void {
        $produtoIds = array_keys($legadoPorProduto);

        $comprado = CompraItem::query()
            ->where('compra_id', (int) $compra->id)
            ->whereIn('product_id', $produtoIds)
            ->get(['product_id', 'quantidade'])
            ->groupBy('product_id')
            ->map(fn ($rows): float => round((float) $rows->sum('quantidade'), 3));

        $jaDevolvido = DevolucaoCompraItem::query()
            ->whereIn('product_id', $produtoIds)
            ->whereHas('devolucao', function ($q) use ($compra, $devolucao): void {
                $q->where('compra_id', (int) $compra->id)
                    ->where('situacao', DevolucaoCompra::SITUACAO_FINALIZADA)
                    ->where('id', '!=', (int) $devolucao->id);
            })
            ->get(['product_id', 'qtd'])
            ->groupBy('product_id')
            ->map(fn ($rows): float => round((float) $rows->sum('qtd'), 3));

        $vinculadoNestaDevolucao = [];
        foreach ($somaPorCompraItem as $compraItemId => $qtd) {
            $pid = (int) ($compraItens->get($compraItemId)?->product_id ?? 0);
            if ($pid > 0) {
                $vinculadoNestaDevolucao[$pid] = round(($vinculadoNestaDevolucao[$pid] ?? 0) + $qtd, 3);
            }
        }

        foreach ($legadoPorProduto as $produtoId => $qtd) {
            $desc = $descLegado[$produtoId] ?? ('produto #'.$produtoId);
            $totalComprado = (float) ($comprado->get($produtoId) ?? 0);

            if ($totalComprado <= 0) {
                throw new DomainException("O produto \"{$desc}\" da devolução migrada não consta na compra de origem.");
            }

            $disponivel = round(
                $totalComprado
                - (float) ($jaDevolvido->get($produtoId) ?? 0)
                - (float) ($vinculadoNestaDevolucao[$produtoId] ?? 0),
                3
            );

            if ($qtd > $disponivel + 0.0005) {
                throw new DomainException(
                    "Quantidade devolvida de \"{$desc}\" (devolução migrada) excede o disponível na compra de origem ({$disponivel})."
                );
            }
        }
    }

    /**
     * @param  array{movimenta: bool, motivo: string, depositos: array<int, int|null>}  $plano
     */
    private function baixarEstoque(DevolucaoCompra $devolucao, array $plano, ?int $empresaId = null): void
    {
        if (! $plano['movimenta']) {
            return;
        }

        $empresa = $empresaId ? \App\Models\Empresa::query()->find($empresaId) : null;

        foreach ($devolucao->itens as $item) {
            if (! $item->product_id || ! array_key_exists((int) $item->id, $plano['depositos'])) {
                continue;
            }

            $estoqueId = $plano['depositos'][(int) $item->id];

            $product = $item->product ?? Product::query()->find($item->product_id);

            if (! $product || $product->is_servico) {
                continue;
            }

            $doc = EstoqueMovimentacaoDocumento::fromDevolucaoCompra($devolucao);
            $qtd = (float) $item->qtd;
            $ctx = EstoqueMovimentacaoContext::make(
                EstoqueMovimentacao::TIPO_DEVOLUCAO_COMPRA,
                empresaId: $empresaId,
                origemTipo: $doc['origemTipo'],
                origemId: $doc['origemId'],
                origemNumero: $doc['origemNumero'],
                docFiscalTipo: $doc['docFiscalTipo'],
                docFiscalNumero: $doc['docFiscalNumero'],
            );

            try {
                DB::transaction(function () use ($product, $qtd, $estoqueId, $empresa, $ctx, $item): void {
                    if ($product->controla_lote_validade) {
                        $lotes = new \App\Support\Erp\ProductLoteService();
                        $permitirNegativo = ! \App\Support\Erp\EstoqueNegativoPolicy::ativo($empresa);
                        $fatias = $lotes->consumirFefo($product, $qtd, $permitirNegativo);
                        $lotes->registrarSaidas($product, $fatias, 'devolucao_compra_item', (int) $item->id);
                    }

                    $this->saldos->decrementar(
                        (int) $product->id,
                        $qtd,
                        $estoqueId,
                        $empresa,
                        $ctx,
                    );
                });
            } catch (\RuntimeException $e) {
                throw new DomainException($e->getMessage(), 0, $e);
            }
        }
    }
}
