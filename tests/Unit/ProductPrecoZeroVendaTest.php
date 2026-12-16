<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Support\Erp\Pdv\PdvConfig;
use App\Support\Erp\Pdv\PdvItemValidator;
use App\Support\Erp\Pdv\PdvProductPriceService;
use App\Support\Erp\ProductFormValidator;
use App\Support\Erp\ProductPriceCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductPrecoZeroVendaTest extends TestCase
{
    use DatabaseTransactions;

    public function test_cadastro_persiste_preco_zero_com_custo_e_margem_e_rejeita_negativo(): void
    {
        $dados = ProductPriceCalculator::recalculateBeforeSave([
            'descricao' => 'PRODUTO PRECO ZERO TESTE',
            'unidade' => 'UN',
            'cst_icms' => '000',
            'preco_compra' => '10,00',
            'pct_custos' => '0,00',
            'pct_lucro' => '50,00',
            'preco_custo' => '0,00',
            'preco_venda' => '0,00',
        ]);

        ProductFormValidator::validateBeforeSave($dados);

        $product = Product::query()->create([
            'codigo' => Product::nextCodigo(),
            'descricao' => $dados['descricao'],
            'unidade' => 'UN',
            'preco_compra' => 10,
            'preco_custo' => $dados['preco_custo'],
            'pct_lucro' => 50,
            'preco_venda' => 0,
            'ativo' => true,
        ]);

        $product->refresh();

        $this->assertSame('0.00', number_format((float) $product->preco_venda, 2, '.', ''));
        $this->assertSame('10.00', number_format((float) $product->preco_custo, 2, '.', ''));
        $this->assertSame('50.00', number_format((float) $product->pct_lucro, 2, '.', ''));

        $precos = new PdvProductPriceService(PdvConfig::make());
        $this->assertTrue($precos->precoDeVendaZerado($product));

        $validator = new PdvItemValidator(PdvConfig::make(), $precos);
        $this->assertSame('Produto está com o preço inválido.', $validator->validaPreco($product, 0, 1));
        $this->assertNull($validator->validaPreco($product, 12.5, 1));

        $product->refresh();
        $this->assertSame('0.00', number_format((float) $product->preco_venda, 2, '.', ''));

        try {
            ProductFormValidator::validateBeforeSave([
                'descricao' => 'PRODUTO PRECO NEGATIVO',
                'unidade' => 'UN',
                'cst_icms' => '000',
                'preco_venda' => -1,
            ]);
            $this->fail('Preço negativo deveria ser recusado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('preco_venda', $e->errors());
        }
    }
}
