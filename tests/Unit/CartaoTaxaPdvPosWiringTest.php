<?php

namespace Tests\Unit;

use App\Filament\Pages\Concerns\ManagesPdvFinalizarCartaoCanhoto;
use App\Support\Erp\Pdv\CartaoTaxaCalculoService;
use Tests\TestCase;

class CartaoTaxaPdvPosWiringTest extends TestCase
{
    public function test_service_origens_e_contrato(): void
    {
        $this->assertSame('matriz', CartaoTaxaCalculoService::ORIGEM_MATRIZ);
        $this->assertSame('nao_cadastrada', CartaoTaxaCalculoService::ORIGEM_NAO_CADASTRADA);
    }

    public function test_canhoto_pos_tem_preview_de_taxa(): void
    {
        $this->assertTrue(trait_exists(ManagesPdvFinalizarCartaoCanhoto::class));
        $this->assertTrue(property_exists(
            new class
            {
                use ManagesPdvFinalizarCartaoCanhoto;
            },
            'finalizarCartaoTaxaPreview'
        ));
    }

    public function test_view_ativa_exibe_taxa_liquido_no_canhoto(): void
    {
        $blade = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));

        $this->assertStringContainsString('erp-pdv-canhoto-taxa', $blade);
        $this->assertStringContainsString('finalizarCartaoTaxaPreview', $blade);
        $this->assertStringContainsString('valor_liquido', $blade);
        $this->assertStringContainsString('Taxa não cadastrada', $blade);
        $this->assertStringContainsString('wire:model.live="finalizarCartaoMaquininha"', $blade);
        $this->assertStringContainsString('wire:model.live="finalizarCartaoBandeira"', $blade);
    }

    public function test_view_ativa_tem_consultar_taxas_ao_lado_do_f2(): void
    {
        $blade = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));
        $canhoto = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));
        $service = (string) file_get_contents(app_path('Support/Erp/Pdv/CartaoTaxaCalculoService.php'));

        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $blade);
        $this->assertStringContainsString('Consultar taxas', $blade);
        $this->assertStringContainsString('finalizarCartaoConsultarTaxasDisponivel', $blade);
        $this->assertStringContainsString('erp-pdv-cartao-consulta-taxas', $blade);
        $this->assertStringContainsString('wire:dblclick="aplicarConsultaTaxaCartaoCanhoto"', $blade);
        $this->assertStringContainsString('listarTaxasCadastradasParaPos', $canhoto);
        $this->assertStringContainsString('comboPossuiTaxasCadastradas', $service);
        $this->assertStringContainsString('aplicarConsultaTaxaCartaoCanhoto', $canhoto);
    }

    public function test_calculo_bruto_inalterado_na_formula(): void
    {
        // Contrato sem repasse: líquido = bruto - round(bruto * pct/100, 2); bruto da venda não muda.
        $bruto = 199.90;
        $pct = 2.99;
        $taxa = round($bruto * ($pct / 100), 2);
        $liquido = round($bruto - $taxa, 2);

        $this->assertSame(5.98, $taxa);
        $this->assertSame(193.92, $liquido);
        $this->assertSame(199.90, $bruto);
    }

    public function test_repasse_integral_gross_up(): void
    {
        $service = new CartaoTaxaCalculoService();

        $calc = $service->calcularRepasseIntegral(100.0, 2.0);
        $this->assertNotNull($calc);
        $this->assertSame(100.0, $calc['valor_base']);
        $this->assertSame(102.04, $calc['valor_cobrado']);
        $this->assertSame(2.04, $calc['valor_taxa']);
        $this->assertSame(100.0, $calc['valor_liquido']);

        $this->assertNull($service->calcularRepasseIntegral(100.0, 0.0));
        $this->assertNull($service->calcularRepasseIntegral(100.0, 100.0));
        $this->assertNull($service->calcularRepasseIntegral(0.0, 2.0));
    }

    public function test_view_e_trait_tem_repasse_opcional(): void
    {
        $blade = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));
        $cadastro = (string) file_get_contents(base_path('resources/views/filament/components/erp/formas-pagamento/modal.blade.php'));
        $canhoto = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));

        $this->assertStringContainsString('finalizarCartaoRepasseMarcado', $blade);
        $this->assertStringContainsString('Repassar taxa ao consumidor', $blade);
        $this->assertStringContainsString('repasse_taxa_cartao', $cadastro);
        $this->assertStringContainsString('repasseTaxaCartaoLabels', $cadastro);
        $this->assertStringContainsString('calcularRepasseIntegral', $canhoto);
        $this->assertStringContainsString('desfazerRepasseCartaoCanhoto', $canhoto);
        $this->assertStringContainsString('resolverBaseOriginalRepasseCartao', $canhoto);
        $this->assertStringContainsString('regenerarParcelasAposRepasseCartao', $canhoto);
        $this->assertSame('Repassar automaticamente', \App\Models\FormaPagamento::repasseTaxaCartaoLabels()['automatico']);
    }

    public function test_sem_maquininha_ou_bandeira_nao_calcula_taxa(): void
    {
        $src = (string) file_get_contents(app_path('Support/Erp/Pdv/CartaoTaxaCalculoService.php'));
        $this->assertStringContainsString('Sem maquininha/bandeira: não exibe nem calcula.', $src);
        $this->assertStringContainsString('ORIGEM_NAO_CADASTRADA', $src);
        // Não usa o campo legado formas_pagamento.taxa_cartao como fallback do POS.
        $this->assertStringNotContainsString("->value('taxa_cartao')", $src);
        $this->assertStringNotContainsString("['taxa_cartao']", $src);

        $canhoto = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));
        $this->assertStringContainsString('canhotoPosMaquininhaBandeiraInformados', $canhoto);
        $this->assertStringContainsString('Selecione maquininha e bandeira.', $canhoto);
    }
}
