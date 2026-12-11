<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Baixa CR: taxas/lupa/repasse reutilizam o trait e o CartaoTaxaCalculoService.
 * Só pagamento novo em cartão — não reaplica em título já cartão.
 */
class ContaReceberBaixaCartaoTaxasWiringTest extends TestCase
{
    public function test_formas_baixa_carregam_flags_de_controle(): void
    {
        $svc = (string) file_get_contents(app_path('Support/Erp/Financeiro/ContaReceberBaixaService.php'));

        $this->assertStringContainsString("'controle_taxas_cartao'", $svc);
        $this->assertStringContainsString("'repasse_taxa_cartao'", $svc);
        $this->assertStringContainsString("'usa_pos'", $svc);
        $this->assertStringContainsString('normalizeRepasseTaxaCartao', $svc);
        $this->assertStringContainsString('aplicarCanhotoTaxaNaConta', $svc);
        $this->assertStringContainsString('contaJaEhCartaoExistente', $svc);
        $this->assertStringContainsString('BAIXA POS', $svc);
        $this->assertStringContainsString('LIQ R$', $svc);
        $this->assertStringContainsString('REPASSE R$', $svc);
        $this->assertStringContainsString('registrarAcrescimoNoHistorico', $svc);
        $this->assertStringContainsString('ACRESCIMO R$', $svc);
        $this->assertStringContainsString('acrescimo_editado', $svc);
        $this->assertStringContainsString('saldoComJuros - $desconto + $acrescimo', $svc);
    }

    public function test_adapters_cr_reusam_calculo_sem_duplicar_service(): void
    {
        $concern = (string) file_get_contents(app_path(
            'Filament/Resources/ContaReceberResource/Pages/Concerns/ManagesContaReceberCartaoCanhoto.php'
        ));

        $this->assertStringContainsString('ManagesPdvFinalizarCartaoCanhoto', $concern);
        $this->assertStringContainsString('recalcularTaxaCartaoCanhotoPos', $concern);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $concern);
        $this->assertStringContainsString('aplicarRepasseCartaoCanhoto', $concern);
        $this->assertStringContainsString('baixaDeveAbrirCanhotoCartao', $concern);
        $this->assertStringContainsString('baixaTitulosSaoCartaoExistente', $concern);
        $this->assertStringContainsString('atualizarValorPagamentoCartaoCanhoto', $concern);
        $this->assertStringContainsString('gravarAcrescimoFormSemDeltaRepasse', $concern);
        $this->assertStringContainsString('syncCrFinalizarFormAcrescimoFromBaixa', $concern);
        $this->assertStringContainsString('baixaAcrescimo', $concern);
        $this->assertStringContainsString('recalcularBaixaReceber', $concern);
        $this->assertStringContainsString('ensureBaixaPlanoContaSelecionado', $concern);
        $this->assertStringContainsString('crCanhotoTaxaPctLabel', $concern);
        $this->assertStringContainsString('$this->skipRender()', $concern);
        $this->assertStringContainsString('não mexe em baixaValorRecebido', $concern);
        $this->assertStringContainsString('Sem skipRender: remorph alinha selects', $concern);
        $this->assertStringNotContainsString('class CartaoTaxaCalculoService', $concern);
        $this->assertStringNotContainsString('function calcularParaPos', $concern);
    }

    public function test_baixa_exige_canhoto_e_passa_payload_ao_service(): void
    {
        $modal = (string) file_get_contents(app_path(
            'Filament/Resources/ContaReceberResource/Pages/Concerns/ManagesContaReceberBaixaModal.php'
        ));
        $page = (string) file_get_contents(app_path(
            'Filament/Resources/ContaReceberResource/Pages/ListContasReceber.php'
        ));

        $this->assertStringContainsString('ManagesContaReceberCartaoCanhoto', $page);
        $modalBlade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/receber/baixa-modal.blade.php'
        ));
        $this->assertStringContainsString('baixa-canhoto', $modalBlade);
        $this->assertStringContainsString('erp-receber-focus-baixa-apos-canhoto', $modalBlade);
        $this->assertStringContainsString('validaCartaoCanhotoFinalizar', $modal);
        $this->assertStringContainsString('baixaCartaoCanhotoPayloadParaService', $modal);
        $this->assertStringContainsString("'cartao_canhoto'", $modal);
        $this->assertStringContainsString('syncBaixaCanhotoAposTrocaForma', $modal);
        $this->assertStringContainsString('handleBaixaModalEscape', $modal);
        $this->assertStringContainsString('baixaAcrescimo', $modal);
        $this->assertStringContainsString('baixaPercAcrescimo', $modal);
        $this->assertStringContainsString('sincronizarAcrescimoManualNaBaixa', $modal);
        $this->assertStringContainsString('ensureBaixaPlanoContaSelecionado', $modal);
        $this->assertStringContainsString('Selecione o plano de contas.', $modal);
        $this->assertStringContainsString('baixaConfirmando', $modal);
        $this->assertStringContainsString('finalizarBaixaComSucesso', $modal);
        $this->assertStringContainsString('erp-receber-baixa-concluida', $modal);
        $this->assertStringContainsString("'acrescimo'", $modal);
        $this->assertStringContainsString('Acréscimo %', $modalBlade);
        $this->assertStringContainsString('Acréscimo R$', $modalBlade);
        $this->assertStringContainsString('wire:model.blur="baixaAcrescimo"', $modalBlade);
        $this->assertStringContainsString('wire:model.blur="baixaPercAcrescimo"', $modalBlade);
        $this->assertStringContainsString('wire:model.live="baixaPlanoContaId"', $modalBlade);
        $this->assertStringContainsString('wire:key="erp-receber-baixa-modal"', $modalBlade);
        $this->assertStringContainsString('@disabled($this->baixaConfirmando)', $modalBlade);
    }

    public function test_blade_canhoto_cr_usa_alpine_e_props_de_taxa(): void
    {
        $blade = (string) file_get_contents(resource_path(
            'views/filament/components/erp/receber/baixa-canhoto.blade.php'
        ));

        $this->assertStringContainsString('wire:model.live="finalizarCartaoMaquininha"', $blade);
        $this->assertStringContainsString('wire:model.live="finalizarCartaoBandeira"', $blade);
        $this->assertStringContainsString('abrirConsultaTaxasCartaoCanhoto', $blade);
        $this->assertStringContainsString('crCanhotoLupaVisivel', $blade);
        $this->assertStringContainsString('crCanhotoTaxaPctLabel', $blade);
        $this->assertStringContainsString('Repassar taxa ao consumidor', $blade);
        $this->assertStringContainsString('x-show="$wire.finalizarCartaoCanhotoAberta"', $blade);
        $this->assertStringContainsString('erp-receber-baixa-canhoto-overlay', $blade);
        $this->assertStringContainsString('erp-receber-baixa-consulta-taxas', $blade);
        $this->assertStringNotContainsString('@foreach ($this->finalizarCartaoConsultaTaxasRows', $blade);
    }

    public function test_css_receber_empilha_canhoto_e_consulta_acima_da_baixa(): void
    {
        $css = (string) file_get_contents(public_path('css/erp-receber.css'));
        $assets = (string) file_get_contents(app_path('Support/Erp/ErpPageAssets.php'));

        $this->assertStringContainsString('.erp-receber-baixa-canhoto-overlay', $css);
        $this->assertStringContainsString('.erp-receber-baixa-consulta-taxas', $css);
        $this->assertStringContainsString('z-index: 20', $css);
        $this->assertStringContainsString('z-index: 30', $css);
        $this->assertStringContainsString('não altera PDV/TV/OS', $css);
        $this->assertMatchesRegularExpression(
            "/'contas-receber'\\s*=>\\s*\\[[^\\]]*css\\/erp-pdv\\.css/s",
            $assets
        );
    }

    public function test_pdv_tv_os_nao_foram_alterados(): void
    {
        $tv = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));
        $os = (string) file_get_contents(app_path(
            'Filament/Resources/OrdemServicoResource/Pages/Concerns/ManagesOrdemServicoCartaoCanhoto.php'
        ));
        $pdv = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));

        $this->assertStringContainsString('fvCanhotoTaxaPctLabel', $tv);
        $this->assertStringContainsString('osCanhotoTaxaPctLabel', $os);
        $this->assertStringContainsString('CartaoTaxaCalculoService', $pdv);
        $this->assertStringNotContainsString('ManagesContaReceberCartaoCanhoto', $tv);
        $this->assertStringNotContainsString('ManagesContaReceberCartaoCanhoto', $os);
        $this->assertStringNotContainsString('crCanhotoTaxaPctLabel', $pdv);
    }
}
