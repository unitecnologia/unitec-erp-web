<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PdvFinalizarMoneyMaskJsContractTest extends TestCase
{
    public function test_refresh_nao_formata_input_focado(): void
    {
        $src = $this->js('public/js/erp-masks.js');

        $this->assertStringContainsString('Nunca finalizar/sobrescrever enquanto digita', $src);
        $this->assertStringContainsString('if (focused) {', $src);
        $this->assertStringContainsString('Remount com foco (F7)', $src);
        $this->assertStringContainsString('document.activeElement === input', $src);
    }

    public function test_f7_nao_sincroniza_livewire_a_cada_tecla(): void
    {
        $masks = $this->js('public/js/erp-masks.js');
        $ajuste = $this->js('public/js/erp-fin-ajuste.js');

        $this->assertStringContainsString("this.apply(input, isPdvFinValor ? { sync: false } : {});", $masks);
        $this->assertStringContainsString('Sem sync Livewire a cada tecla', $ajuste);
        $this->assertStringNotContainsString('syncPagamentoLivewire(el, el.value);', $ajuste);
    }

    public function test_enter_envia_valor_do_dom_e_concluir_faz_flush(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');

        $this->assertStringContainsString("component.call('handlePdvFinalizarValorEnter', input instanceof HTMLInputElement ? input.value : null);", $pdv);
        $this->assertStringContainsString('flushPdvFinAjusteBeforeConfirm', $pdv);
        $this->assertStringContainsString('commitPdvFinalizarValor', $pdv);
    }

    public function test_ctrl_d_no_f7_foca_percentual_e_enter_nao_conclui(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');
        $blade = (string) file_get_contents(dirname(__DIR__, 2)
            .DIRECTORY_SEPARATOR.'packages'.DIRECTORY_SEPARATOR.'unitec-pdv-ui'
            .DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'views'
            .DIRECTORY_SEPARATOR.'modals'.DIRECTORY_SEPARATOR.'finalizar.blade.php');

        $this->assertStringContainsString('Ctrl+D - DESCONTO:', $blade);
        $this->assertStringContainsString('function isPdvFinalizarModalOpen', $pdv);
        $this->assertStringContainsString('function focusPdvFinalizarDescontoPct', $pdv);
        $this->assertStringContainsString('[data-erp-fv-ajuste="desconto-pct"]', $pdv);
        $this->assertStringContainsString('function applyPdvFinalizarAjusteAndReturnToPay', $pdv);
        $this->assertStringContainsString('focusPdvFinalizarPagamentoSelecionado', $pdv);
        $this->assertStringContainsString("event.key === 'Enter' && ajusteFocused", $pdv);
        $this->assertStringContainsString('event.__erpPdvCtrlHandled = true', $pdv);
        $this->assertStringContainsString('isPdvFinalizarModalOpen()', $pdv);
        $this->assertStringContainsString('openPdvDescontoFromShortcut()', $pdv);
        $this->assertStringContainsString('bloquear favorito do Chrome', $pdv);
    }

    public function test_atalho_letra_funciona_com_foco_no_valor(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');
        $tv = (string) file_get_contents(dirname(__DIR__, 2)
            .DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'views'
            .DIRECTORY_SEPARATOR.'filament'.DIRECTORY_SEPARATOR.'components'
            .DIRECTORY_SEPARATOR.'erp'.DIRECTORY_SEPARATOR.'forca-vendas'
            .DIRECTORY_SEPARATOR.'tela-venda'.DIRECTORY_SEPARATOR.'finalizacao.blade.php');

        $this->assertStringContainsString('Valor, % e R$ de desconto/acréscimo: letra dispara atalho', $pdv);
        $this->assertStringContainsString('numericFocused && isLetra', $pdv);
        $this->assertStringContainsString('function dispatchPdvFinalizarAtalho', $pdv);
        $this->assertStringContainsString("component.call('selectPagamentoByAtalho', tecla, transferirDe, sessao)", $pdv);
        $this->assertStringNotContainsString('&& ! cpfFocused && ! informacoesFocused && ! ajusteFocused', $pdv);
        $this->assertStringContainsString('inAjuste = !! t?.dataset?.erpFvAjuste', $tv);
        $this->assertStringContainsString('erpFvSelectPagamentoByAtalhoLocal', $tv);
        $this->assertStringContainsString('erpFvRecalcAjusteLocal', $tv);
    }

    public function test_campos_numericos_do_fechamento_rejeitam_letra_e_colagem(): void
    {
        $ajuste = $this->js('public/js/erp-fin-ajuste.js');
        $pdv = $this->js('public/js/erp-pdv.js');

        $this->assertStringContainsString('function isClosingNumericInput', $ajuste);
        $this->assertStringContainsString("replace(/[^\\d.,\\-]/g, '')", $ajuste);
        $this->assertStringContainsString("event.inputType !== 'insertText'", $ajuste);
        $this->assertStringContainsString('insertClosingNumericText', $ajuste);
        $this->assertStringContainsString("letter === 'a' || letter === 'c' || letter === 'v' || letter === 'x'", $ajuste);
        $this->assertStringContainsString('function dispatchPdvFinalizarAtalho', $pdv);
        $this->assertStringContainsString('erpPdvFlushFinAjuste', $pdv);
        $this->assertStringContainsString('erp-pdv-finalizar-cliente', $pdv);
        $this->assertStringContainsString('erp-pdv-finalizar-informacoes', $pdv);
    }

    public function test_morph_preserva_foco_e_valores_digitados(): void
    {
        $ajuste = $this->js('public/js/erp-fin-ajuste.js');

        $this->assertStringContainsString('function snapshotFocusedPagamento', $ajuste);
        $this->assertStringContainsString('function restoreFocusedPagamento', $ajuste);
        $this->assertStringContainsString("global.Livewire.hook('morph'", $ajuste);
        $this->assertStringContainsString('restorePayManualFlags', $ajuste);
        $this->assertStringContainsString('payTypedValues', $ajuste);
    }

    private function js(string $relative): string
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $this->assertFileExists($path);

        $src = file_get_contents($path);
        $this->assertIsString($src);
        $this->assertNotSame('', $src);

        return $src;
    }
}
