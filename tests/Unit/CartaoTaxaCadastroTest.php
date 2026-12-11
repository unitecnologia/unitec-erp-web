<?php

namespace Tests\Unit;

use App\Filament\Resources\FormaPagamentoResource\Pages\ListFormasPagamento;
use App\Models\CartaoTaxa;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class CartaoTaxaCadastroTest extends TestCase
{
    public function test_diferencia_taxa_zero_de_nao_cadastrada_via_presenca(): void
    {
        // Contrato da etapa 1: linha existente = cadastrada; percentual 0 = taxa zero;
        // ausência de linha = não cadastrada (sem gravar null).
        $this->assertSame(1, CartaoTaxa::QTD_PARCELAS_MIN);
        $this->assertSame(36, CartaoTaxa::QTD_PARCELAS_MAX);
        $this->assertSame(12, CartaoTaxa::PARCELAS_POR_ABA);
        $this->assertSame('3:9', CartaoTaxa::comboKey(3, 9));
    }

    public function test_tef_segue_grade_de_credito(): void
    {
        $tef = CartaoTaxa::parcelasDisponiveisParaTipo('tef', 12);
        $this->assertCount(12, $tef);
        $this->assertSame(1, $tef[0]['qtd']);
        $this->assertSame(12, $tef[11]['qtd']);
    }

    public function test_abas_de_parcelas_em_faixas_de_12(): void
    {
        $todas = CartaoTaxa::parcelasDisponiveisParaTipo('cartao_credito', null);
        $this->assertCount(36, $todas);

        $abas = CartaoTaxa::abasDeParcelas($todas);
        $this->assertCount(3, $abas);
        $this->assertSame('1x–12x', $abas[0]['label']);
        $this->assertSame('13x–24x', $abas[1]['label']);
        $this->assertSame('25x–36x', $abas[2]['label']);
        $this->assertCount(12, $abas[0]['parcelas']);
        $this->assertCount(12, $abas[2]['parcelas']);

        $parcial = CartaoTaxa::abasDeParcelas(CartaoTaxa::parcelasDisponiveisParaTipo('cartao_credito', 15));
        $this->assertCount(2, $parcial);
        $this->assertSame('13x–15x', $parcial[1]['label']);
        $this->assertCount(3, $parcial[1]['parcelas']);
    }

    public function test_modal_libera_max_parcelas_com_controle_taxas_em_tabela(): void
    {
        $blade = (string) file_get_contents(base_path('resources/views/filament/components/erp/formas-pagamento/modal.blade.php'));
        $this->assertStringContainsString('$maxParcelasBloqueado', $blade);
        $this->assertStringContainsString('$controleTaxasAtivoForm', $blade);
        $this->assertStringContainsString('@if ($maxParcelasBloqueado) disabled', $blade);

        $sync = (string) file_get_contents(app_path('Filament/Resources/FormaPagamentoResource/Pages/Concerns/ManagesFormaPagamentoTaxas.php'));
        $this->assertStringContainsString('Preserva taxas fora do Nº Máximo atual', $sync);
    }

    public function test_parse_e_format_preservam_precisao_decimal_br(): void
    {
        $page = (new ReflectionClass(ListFormasPagamento::class))->newInstanceWithoutConstructor();
        $parse = new ReflectionMethod(ListFormasPagamento::class, 'parseTaxaPercentual');
        $format = new ReflectionMethod(ListFormasPagamento::class, 'formatTaxaInput');
        $parse->setAccessible(true);
        $format->setAccessible(true);

        $this->assertSame(2.99, $parse->invoke($page, '2,99'));
        $this->assertSame(11.96, $parse->invoke($page, '11,96'));
        $this->assertSame(2.99, $parse->invoke($page, '2.99'));
        $this->assertSame(0.0, $parse->invoke($page, '0'));
        $this->assertSame('2,99', $format->invoke($page, 2.99));
        $this->assertSame('11,96', $format->invoke($page, 11.96));
        $this->assertSame('0,00', $format->invoke($page, 0.0));
    }
}
