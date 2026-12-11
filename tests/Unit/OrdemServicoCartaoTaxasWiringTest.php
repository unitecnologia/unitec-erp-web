<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * OS faturamento: taxas/lupa/repasse reutilizam o trait e o CartaoTaxaCalculoService do PDV.
 * UI leve: skipRender + props públicas Alpine (sem remorph do form da OS).
 */
class OrdemServicoCartaoTaxasWiringTest extends TestCase
{
    public function test_meios_carregam_flags_de_controle_e_repasse(): void
    {
        $page = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ErpOrdemServicoFormPage.php'
        ));

        $this->assertStringContainsString("'forma_pagamento_id' => \$id", $page);
        $this->assertStringContainsString("'controle_taxas_cartao'", $page);
        $this->assertStringContainsString("'repasse_taxa_cartao'", $page);
        $this->assertStringContainsString('normalizeRepasseTaxaCartao', $page);
        $this->assertStringContainsString('ManagesOrdemServicoCartaoCanhoto', $page);
    }

    public function test_adapters_os_reusam_calculo_do_pdv_sem_duplicar_service(): void
    {
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));

        $this->assertStringContainsString('recalcularTaxaCartaoCanhotoPos', $concern);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $concern);
        $this->assertStringContainsString('aplicarRepasseCartaoCanhoto', $concern);
        $this->assertStringContainsString('desfazerRepasseCartaoCanhoto', $concern);
        $this->assertStringContainsString('canhotoPosControleTaxasAtivo', $concern);
        $this->assertStringContainsString('atualizarValorPagamentoCartaoCanhoto', $concern);
        $this->assertStringContainsString('gravarAcrescimoFormSemDeltaRepasse', $concern);
        $this->assertStringContainsString('motivoImpedimentoRepasseCartao', $concern);
        $this->assertStringContainsString('osCanhotoTaxaPctLabel', $concern);
        $this->assertStringContainsString('osCanhotoTaxaValorLabel', $concern);
        $this->assertStringContainsString('osCanhotoTaxaLiquidoLabel', $concern);
        $this->assertStringContainsString('$this->skipRender()', $concern);
        $this->assertStringNotContainsString('class CartaoTaxaCalculoService', $concern);
        $this->assertStringNotContainsString('function calcularParaPos', $concern);
    }

    public function test_lupa_nao_lista_matriz_antes_do_clique(): void
    {
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));

        $this->assertStringContainsString('protected function atualizarConsultarTaxasDisponivel(): void', $concern);
        $this->assertStringContainsString('lupa sem listar a matriz no banco', $concern);
        $this->assertStringContainsString('syncOsCanhotoConsultaTaxasRowsUi', $concern);
        $this->assertStringContainsString('pdvAbrirConsultaTaxasCartaoCanhoto', $concern);
    }

    public function test_repasse_sincroniza_totais_do_faturamento_sem_remorph(): void
    {
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));
        $js = (string) file_get_contents(public_path('js/erp-os-faturamento.js'));
        $modal = (string) file_get_contents(resource_path(
            'views/filament/components/erp/ordens-servico/form/faturamento-modal.blade.php'
        ));

        $this->assertStringContainsString('dispatchOsFinTotaisAposRepasseCartao', $concern);
        $this->assertStringContainsString('erp-os-sync-fin-apos-repasse-cartao', $concern);
        $this->assertStringContainsString('osAcrescimoValor', $concern);
        $this->assertStringContainsString('erpOsSyncFinAposRepasseCartao', $js);
        $this->assertStringContainsString('data-erp-os-acrescimo-pct', $modal);
        $this->assertStringContainsString('data-erp-os-total-pagar', $modal);
        $this->assertStringContainsString('erp-os-sync-fin-apos-repasse-cartao.window', $modal);
    }

    public function test_repasse_os_espelha_acrescimo_no_finalizar_form_do_trait(): void
    {
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));

        $this->assertStringContainsString('syncOsFinalizarFormAcrescimoFromPedido', $concern);
        $this->assertStringContainsString('pdvAplicarRepasseCartaoCanhoto', $concern);
        $this->assertStringContainsString('pdvDesfazerRepasseCartaoCanhoto', $concern);
        $this->assertStringContainsString("'acrescimo_venda' => '0,00'", $concern);
    }

    public function test_blade_canhoto_os_usa_alpine_e_props_de_taxa(): void
    {
        $blade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/ordens-servico/form/faturamento-canhoto.blade.php'
        ));

        $this->assertStringContainsString('wire:model.live="finalizarCartaoMaquininha"', $blade);
        $this->assertStringContainsString('wire:model.live="finalizarCartaoBandeira"', $blade);
        $this->assertStringContainsString('wire:model.live.debounce.300ms="finalizarCartaoParcelasQtd"', $blade);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $blade);
        $this->assertStringContainsString('osCanhotoLupaVisivel', $blade);
        $this->assertStringContainsString('osCanhotoTaxaPctLabel', $blade);
        $this->assertStringContainsString('osCanhotoTaxaValorLabel', $blade);
        $this->assertStringContainsString('osCanhotoTaxaLiquidoLabel', $blade);
        $this->assertStringContainsString('Taxa não cadastrada', $blade);
        $this->assertStringContainsString('Repassar taxa ao consumidor', $blade);
        $this->assertStringContainsString('osCanhotoConsultaTaxasRowsUi', $blade);
        $this->assertStringContainsString('x-show="$wire.finalizarCartaoCanhotoAberta"', $blade);
        $this->assertStringNotContainsString('@foreach ($this->finalizarCartaoConsultaTaxasRows', $blade);
    }

    public function test_payload_canhoto_persiste_no_faturamento_os(): void
    {
        $page = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ErpOrdemServicoFormPage.php'
        ));
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));
        $svc = (string) file_get_contents(app_path('Support/Erp/Os/OsFaturamentoService.php'));

        $this->assertStringContainsString('osMeiosComCartaoCanhotoPayload', $page);
        $this->assertStringContainsString('finalizarCartaoCanhotoPayload()', $concern);
        $this->assertStringContainsString("'cartao_canhoto'", $concern);
        $this->assertStringContainsString('LIQ R$', $svc);
        $this->assertStringContainsString("'cartao_nsu'", $svc);
        $this->assertStringContainsString('cartao_canhoto', $svc);
    }

    public function test_pdv_e_tv_nao_foram_alterados_por_este_wiring(): void
    {
        $tv = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));
        $pdvTrait = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));

        $this->assertStringContainsString('ManagesPdvFinalizarCartaoCanhoto', $tv);
        $this->assertStringContainsString('fvCanhotoTaxaPctLabel', $tv);
        $this->assertStringContainsString('CartaoTaxaCalculoService', $pdvTrait);
        $this->assertStringNotContainsString('ManagesOrdemServicoCartaoCanhoto', $tv);
        $this->assertStringNotContainsString('osCanhotoTaxaPctLabel', $pdvTrait);
    }
}
