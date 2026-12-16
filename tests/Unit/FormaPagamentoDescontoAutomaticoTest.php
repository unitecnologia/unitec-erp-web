<?php

namespace Tests\Unit;

use App\Support\Erp\Pdv\FormaPagamentoDescontoAutomatico;
use Tests\TestCase;

class FormaPagamentoDescontoAutomaticoTest extends TestCase
{
    public function test_flag_desligada_nao_aplica_mesmo_com_percentual(): void
    {
        $pag = [
            'desconto_automatico' => false,
            'desconto_automatico_percentual' => 10,
        ];

        $this->assertFalse(FormaPagamentoDescontoAutomatico::formaTemDescontoAutomatico($pag));
        $this->assertFalse(FormaPagamentoDescontoAutomatico::deveAplicar($pag, true, false, 1));
    }

    public function test_flag_ligada_com_percentual_aplica(): void
    {
        $pag = [
            'desconto_automatico' => true,
            'desconto_automatico_percentual' => 5,
        ];

        $this->assertTrue(FormaPagamentoDescontoAutomatico::formaTemDescontoAutomatico($pag));
        $this->assertTrue(FormaPagamentoDescontoAutomatico::deveAplicar($pag, true, false, 1));
    }

    public function test_percentual_zero_nao_aplica(): void
    {
        $pag = [
            'desconto_automatico' => true,
            'desconto_automatico_percentual' => 0,
        ];

        $this->assertFalse(FormaPagamentoDescontoAutomatico::formaTemDescontoAutomatico($pag));
    }

    public function test_desconto_venda_desabilitado_nao_aplica(): void
    {
        $pag = [
            'desconto_automatico' => true,
            'desconto_automatico_percentual' => 8,
        ];

        $this->assertFalse(FormaPagamentoDescontoAutomatico::deveAplicar($pag, false, false, 1));
    }

    public function test_cabecalho_travado_nao_aplica(): void
    {
        $pag = [
            'desconto_automatico' => true,
            'desconto_automatico_percentual' => 8,
        ];

        $this->assertFalse(FormaPagamentoDescontoAutomatico::deveAplicar($pag, true, true, 1));
    }

    public function test_pagamento_misto_nao_aplica(): void
    {
        $pag = [
            'desconto_automatico' => true,
            'desconto_automatico_percentual' => 8,
        ];

        $this->assertFalse(FormaPagamentoDescontoAutomatico::deveAplicar($pag, true, false, 2));
    }

    public function test_calcular_respeita_teto_da_empresa(): void
    {
        $calc = FormaPagamentoDescontoAutomatico::calcular(200, 20, 10);

        $this->assertEqualsWithDelta(20.0, $calc['valor'], 0.001);
        $this->assertEqualsWithDelta(10.0, $calc['pct'], 0.001);
    }

    public function test_calcular_percentual_da_forma(): void
    {
        $calc = FormaPagamentoDescontoAutomatico::calcular(100, 5, 0);

        $this->assertEqualsWithDelta(5.0, $calc['valor'], 0.001);
        $this->assertEqualsWithDelta(5.0, $calc['pct'], 0.001);
    }

    public function test_index_dinheiro_pelo_tipo_nao_indice_zero(): void
    {
        $pagamentos = [
            ['tipo' => 'pix', 'forma' => 'PIX'],
            ['tipo' => 'dinheiro', 'forma' => 'DINHEIRO'],
            ['tipo' => 'cartao_debito', 'forma' => 'DEBITO'],
        ];

        $this->assertSame(1, FormaPagamentoDescontoAutomatico::indexDinheiro($pagamentos));
        $this->assertNull(FormaPagamentoDescontoAutomatico::indexDinheiro([
            ['tipo' => 'pix'],
            ['tipo' => 'cartao_credito'],
        ]));
    }

    public function test_digitacao_integral_so_quando_cobre_o_total(): void
    {
        $this->assertTrue(FormaPagamentoDescontoAutomatico::digitacaoIntegral(100, 100));
        $this->assertTrue(FormaPagamentoDescontoAutomatico::digitacaoIntegral(100.5, 100));
        $this->assertFalse(FormaPagamentoDescontoAutomatico::digitacaoIntegral(50, 100));
        $this->assertFalse(FormaPagamentoDescontoAutomatico::digitacaoIntegral(0, 100));
    }

    public function test_cadastro_preserva_percentual_ao_desmarcar(): void
    {
        $save = (string) file_get_contents(app_path(
            'Filament/Resources/FormaPagamentoResource/Pages/ListFormasPagamento.php'
        ));

        $this->assertStringNotContainsString(
            "\$payload['desconto_automatico_percentual'] = 0;",
            $save
        );
    }

    public function test_cadastro_flag_e_percentual_na_mesma_linha(): void
    {
        $blade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/formas-pagamento/modal.blade.php'
        ));

        $this->assertStringContainsString('erp-fpgto-desconto-auto', $blade);
        $this->assertStringContainsString('wire:model.live="form.desconto_automatico"', $blade);
        $this->assertStringContainsString("wire:model=\"form.desconto_automatico_percentual\"", $blade);
        $this->assertStringContainsString("@disabled(empty(\$this->form['desconto_automatico']))", $blade);
    }

    public function test_pdv_usa_helper_e_nao_indice_zero(): void
    {
        $venda = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvVenda.php'));
        $totais = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarTotais.php'));

        $this->assertStringContainsString('FormaPagamentoDescontoAutomatico::indexDinheiro', $venda);
        $this->assertStringContainsString('aplicarDescontoAutomaticoNaDigitacaoFinalizadora', $venda);
        $this->assertStringContainsString('finalizarDescontoCabecalhoTravado', $totais);
        $this->assertStringContainsString('FormaPagamentoDescontoAutomatico::deveAplicar', $totais);
        $this->assertStringContainsString('aplicarDescontoAutomaticoNaDigitacaoFinalizadora', $totais);
        $this->assertStringNotContainsString('aplicarDescontoAutomaticoDaForma(0, false)', $venda);
    }

    public function test_tela_vendas_carrega_flag_e_reusa_helper(): void
    {
        $src = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        $this->assertStringContainsString("'desconto_automatico'", $src);
        $this->assertStringContainsString("'desconto_automatico_percentual'", $src);
        $this->assertStringContainsString('aplicarDescontoAutomaticoFvNaForma', $src);
        $this->assertStringContainsString('aplicarDescontoAutomaticoFvNaDigitacao', $src);
        $this->assertStringContainsString('FormaPagamentoDescontoAutomatico::deveAplicar', $src);
        $this->assertStringContainsString('fvDescontoCabecalhoTravado', $src);
    }

    public function test_mascara_f7_nao_volta_a_sincronizar_a_cada_tecla(): void
    {
        $ajuste = (string) file_get_contents(base_path('public/js/erp-fin-ajuste.js'));
        $pdv = (string) file_get_contents(base_path('public/js/erp-pdv.js'));

        $this->assertStringContainsString('Sem sync Livewire a cada tecla', $ajuste);
        $this->assertStringNotContainsString('syncPagamentoLivewire(el, el.value);', $ajuste);
        $this->assertStringContainsString("component.call('handlePdvFinalizarValorEnter'", $pdv);
        $this->assertStringContainsString('erpFvSyncFinDesconto', $ajuste);
    }
}
