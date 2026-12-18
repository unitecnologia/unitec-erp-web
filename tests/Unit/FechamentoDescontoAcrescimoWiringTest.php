<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Desconto/acréscimo do fechamento da Tela de Vendas e da OS.
 * Não cobre o PDV: o F7 e o JS compartilhado ficam de fora.
 */
class FechamentoDescontoAcrescimoWiringTest extends TestCase
{
    public function test_os_calcula_ajuste_no_navegador_e_respeita_habilitacao(): void
    {
        $modal = (string) file_get_contents(resource_path(
            'views/filament/components/erp/ordens-servico/form/faturamento-modal.blade.php'
        ));
        $js = (string) file_get_contents(public_path('js/erp-os-faturamento.js'));
        $php = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ErpOrdemServicoFormPage.php'
        ));

        $this->assertStringNotContainsString('wire:model.live.debounce.300ms="osAcrescimoPct"', $modal);
        $this->assertStringNotContainsString('wire:model.live.debounce.300ms="osDescontoPct"', $modal);
        $this->assertStringContainsString('data-erp-os-ajuste="acrescimo-pct"', $modal);
        $this->assertStringContainsString('data-erp-os-ajuste="desconto-pct"', $modal);
        $this->assertStringContainsString('osHabilitarDescontoFechamento()', $modal);
        $this->assertStringContainsString('data-erp-os-ajuste-base', $modal);

        $this->assertStringContainsString('erpOsRecalcAjusteLocal', $js);
        $this->assertStringContainsString('erpOsCollectAjustePayload', $js);
        $this->assertStringContainsString('faturarOsComFlush', $js);
        $this->assertStringContainsString('data-erp-os-ajuste', $js);
        $this->assertStringContainsString('__erpOsAjusteMorphHook', $js);
        $this->assertStringContainsString('erpOsRecalcAjusteLocal?.(null)', $js);
        $this->assertStringContainsString(".erp-os-actions [data-erp-key=\"Escape\"]", $js);
        $this->assertStringContainsString('erpOsFecharFaturamentoInstantaneo', $js);

        $this->assertStringContainsString('function osHabilitarDescontoFechamento', $php);
        $this->assertStringContainsString('function validarDescontoFechamentoOs', $php);
        $this->assertStringContainsString('param_pdv_habilitar_desconto', $php);
        $this->assertStringContainsString('param_desconto_maximo', $php);
        $this->assertStringContainsString('Desconto maior que o máximo permitido', $php);
    }

    public function test_tela_de_vendas_oculta_desconto_desligado_e_aplica_teto(): void
    {
        $blade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/forca-vendas/tela-venda/finalizacao.blade.php'
        ));
        $screen = (string) file_get_contents(resource_path(
            'views/filament/components/erp/forca-vendas/tela-venda/screen.blade.php'
        ));
        $php = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));

        $this->assertStringContainsString('@if ($this->fvDescontoVendaHabilitado())', $blade);
        $this->assertStringContainsString('data-erp-fv-ajuste="acrescimo-pct"', $blade);
        $this->assertStringContainsString('data-erp-fv-ajuste="desconto-pct"', $blade);
        $this->assertStringNotContainsString('wire:model.live=', $blade);

        $this->assertStringContainsString("if (! pctAcr || ! valAcr) return;", $screen);
        $this->assertStringContainsString("erpFvAjusteEl(root, 'acrescimo-pct')", $screen);

        $this->assertStringContainsString('function validarDescontoFechamentoPedido', $php);
        $this->assertStringContainsString('fvDescontoImportadoValor', $php);
        $this->assertStringContainsString('param_desconto_maximo', $php);
        $this->assertStringContainsString('Desconto maior que o máximo permitido', $php);
    }

    public function test_js_compartilhado_do_pdv_nao_recebe_a_rotina_da_os(): void
    {
        $ajuste = (string) file_get_contents(public_path('js/erp-fin-ajuste.js'));
        $pdv = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));

        $this->assertStringNotContainsString('erpOsRecalcAjusteLocal', $ajuste);
        $this->assertStringNotContainsString('osHabilitarDescontoFechamento', $pdv);
        $this->assertStringContainsString('pdvHabilitarDescontoVenda', $pdv);
        $this->assertStringContainsString("finRoot()?.closest?.('.erp-fv-fin')", $ajuste);
        $this->assertStringContainsString("component.call('aplicarAjusteFinalizarDoDom', payload)", $ajuste);
        $this->assertStringNotContainsString('class="erp-fv-fin"', $pdv);
    }
}
