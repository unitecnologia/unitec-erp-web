<?php

namespace App\Support\Erp\Pdv;

use App\Models\Product;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\Erp\ProductLoteService;

final class PdvItemValidator
{
    public function __construct(
        private readonly PdvConfig $config,
        private readonly PdvProductPriceService $priceService,
    ) {}

    public function validaEstoque(
        Product $product,
        float $quantidade,
        ?int $productGradeId = null,
        ?int $estoqueId = null,
    ): ?string {
        if ($product->is_servico) {
            return null;
        }

        $stockService = new PdvStockService();

        if ($msg = $stockService->validaEstoqueGrade($product, $productGradeId, $quantidade)) {
            return $msg;
        }

        if ($product->is_composicao) {
            return $stockService->validaEstoqueComposicao($product, $quantidade, $estoqueId);
        }

        $bloquearNegativo = $this->config->bloquearEstoqueNegativo();

        if ($product->controla_lote_validade) {
            $lotes = new ProductLoteService();
            if (! $lotes->possuiLotes($product)) {
                return 'Produto "'.$product->descricao.'" controla lote/validade, mas não há lotes cadastrados.';
            }
            if ($bloquearNegativo) {
                $saldoLotes = $lotes->saldoDisponivel($product);
                if ($saldoLotes + 0.0005 < $quantidade) {
                    return 'Estoque por lote insuficiente para "'.$product->descricao.'". Disponível em lotes: '
                        .number_format($saldoLotes, 3, ',', '.').'.';
                }
            }
        }

        if (! $bloquearNegativo) {
            return null;
        }

        // Reusa a regra de disponível da Tela de Vendas (físico − reservas), sem criar reserva no PDV.
        $disponivel = $estoqueId !== null && $estoqueId > 0
            ? app(EstoqueReservaService::class)->disponivel($product, null, $estoqueId)
            : (float) app(ProductEstoqueSaldoService::class)->fisico((int) $product->id, null);

        if ($disponivel < 0) {
            return 'Estoque negativo!';
        }

        if ($disponivel + 0.0005 < $quantidade) {
            return 'Estoque insuficiente!'
                .($estoqueId ? ' (depósito selecionado)' : '')
                .' Disponível: '.number_format(max(0, $disponivel), 3, ',', '.');
        }

        return null;
    }

    public function validaQuantidade(float $quantidade): ?string
    {
        if ($quantidade <= 0) {
            return 'Quantidade inválida.';
        }

        if ($quantidade > 9999) {
            return 'Quantidade maior que o permitido.';
        }

        return null;
    }

    public function validaPreco(Product $product, float $preco, float $quantidade): ?string
    {
        if ($preco <= 0) {
            return 'Produto está com o preço inválido.';
        }

        return $this->priceService->validaPrecoInformado($product, $preco, $quantidade);
    }
}
