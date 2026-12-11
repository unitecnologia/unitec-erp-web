<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Tela de Venda (FV Web): taxas/lupa/repasse reutilizam o trait e o CartaoTaxaCalculoService do PDV.
 * UI leve: skipRender + props públicas Alpine (sem remorph da TV).
 */
class TelaVendaCartaoTaxasWiringTest extends TestCase
{
    public function test_meios_carregam_flags_de_controle_e_repasse(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        $this->assertStringContainsString("'forma_pagamento_id' => \$id", $page);
        $this->assertStringContainsString("'controle_taxas_cartao'", $page);
        $this->assertStringContainsString("'repasse_taxa_cartao'", $page);
        $this->assertStringContainsString('normalizeRepasseTaxaCartao', $page);
    }

    public function test_adapters_tv_reusam_calculo_do_pdv_sem_duplicar_service(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        $this->assertStringContainsString('recalcularTaxaCartaoCanhotoPos', $page);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $page);
        $this->assertStringContainsString('aplicarRepasseCartaoCanhoto', $page);
        $this->assertStringContainsString('desfazerRepasseCartaoCanhoto', $page);
        $this->assertStringContainsString('canhotoPosControleTaxasAtivo', $page);
        $this->assertStringContainsString('atualizarValorPagamentoCartaoCanhoto', $page);
        $this->assertStringContainsString('gravarAcrescimoFormSemDeltaRepasse', $page);
        $this->assertStringContainsString('motivoImpedimentoRepasseCartao', $page);
        $this->assertStringContainsString('fvCanhotoTaxaPctLabel', $page);
        $this->assertStringContainsString('fvCanhotoTaxaValorLabel', $page);
        $this->assertStringContainsString('fvCanhotoTaxaLiquidoLabel', $page);
        $this->assertStringContainsString('$this->skipRender()', $page);
        $this->assertStringNotContainsString('class CartaoTaxaCalculoService', $page);
        $this->assertStringNotContainsString('function calcularParaPos', $page);
    }

    public function test_lupa_nao_lista_matriz_antes_do_clique(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        $this->assertStringContainsString('protected function atualizarConsultarTaxasDisponivel(): void', $page);
        $this->assertStringContainsString('lupa sem listar a matriz no banco', $page);
        $this->assertStringContainsString('syncFvCanhotoConsultaTaxasRowsUi', $page);
        // Listagem completa só no abrirConsulta (trait / clique).
        $this->assertStringContainsString('pdvAbrirConsultaTaxasCartaoCanhoto', $page);
    }

    public function test_repasse_sincroniza_totais_da_finalizacao_sem_remorph(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));
        $screen = (string) file_get_contents(resource_path(
            'views/filament/components/erp/forca-vendas/tela-venda/screen.blade.php'
        ));
        $fin = (string) file_get_contents(resource_path(
            'views/filament/components/erp/forca-vendas/tela-venda/finalizacao.blade.php'
        ));

        $this->assertStringContainsString('dispatchFvFinTotaisAposRepasseCartao', $page);
        $this->assertStringContainsString('erp-fv-sync-fin-apos-repasse-cartao', $page);
        $this->assertStringContainsString('acrescimoPedidoValor', $page);
        $this->assertStringContainsString('erpFvSyncFinAposRepasseCartao', $screen);
        $this->assertStringContainsString('acrescimo-pct', $screen);
        $this->assertStringContainsString('data-erp-fv-total-pagar', $screen);
        $this->assertStringContainsString('erp-fv-sync-fin-apos-repasse-cartao.window', $fin);
    }

    public function test_repasse_tv_espelha_acrescimo_pedido_no_finalizar_form_do_trait(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        // Evita F7 zerar acréscimo (fórmula do trait lia finalizarForm vazio → 0 − Δ + Δ = 0).
        $this->assertStringContainsString('syncFvFinalizarFormAcrescimoFromPedido', $page);
        $this->assertStringContainsString('pdvAplicarRepasseCartaoCanhoto', $page);
        $this->assertStringContainsString('pdvDesfazerRepasseCartaoCanhoto', $page);
        $this->assertStringContainsString("'acrescimo_venda' => '0,00'", $page);
        $this->assertStringContainsString('F7 reaplicava', $page);
    }

    public function test_blade_canhoto_tv_usa_alpine_e_props_de_taxa(): void
    {
        $blade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/forca-vendas/tela-venda/finalizacao-canhoto.blade.php'
        ));

        $this->assertStringContainsString('wire:model.live="finalizarCartaoMaquininha"', $blade);
        $this->assertStringContainsString('wire:model.live="finalizarCartaoBandeira"', $blade);
        $this->assertStringContainsString('wire:model.live.debounce.300ms="finalizarCartaoParcelasQtd"', $blade);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $blade);
        $this->assertStringContainsString('fvCanhotoLupaVisivel', $blade);
        $this->assertStringContainsString('fvCanhotoTaxaPctLabel', $blade);
        $this->assertStringContainsString('fvCanhotoTaxaValorLabel', $blade);
        $this->assertStringContainsString('fvCanhotoTaxaLiquidoLabel', $blade);
        $this->assertStringContainsString('Taxa não cadastrada', $blade);
        $this->assertStringContainsString('Repassar taxa ao consumidor', $blade);
        $this->assertStringContainsString('fvCanhotoConsultaTaxasRowsUi', $blade);
        $this->assertStringContainsString('x-show="$wire.finalizarCartaoCanhotoAberta"', $blade);
        $this->assertStringNotContainsString('@foreach ($this->finalizarCartaoConsultaTaxasRows', $blade);
    }

    public function test_payload_canhoto_ja_inclui_snapshot_de_taxa_via_trait(): void
    {
        $trait = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));
        $faturamento = (string) file_get_contents(app_path('Support/ForcaVendas/ForcaVendasFaturamentoService.php'));

        $this->assertStringContainsString("\$payload[\"taxa\"]", $trait);
        $this->assertStringContainsString('finalizarCartaoCanhotoPayload()', $page);
        $this->assertStringContainsString("'cartao_canhoto' => \$canhoto", $page);
        $this->assertStringContainsString("\$canhoto['taxa']", $faturamento);
        $this->assertStringContainsString('LIQ R$', $faturamento);
    }
}
