<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PdvAtalhoIsolamentoJsContractTest extends TestCase
{
    public function test_f7_nao_despacha_atalhos_da_tela_principal(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');

        $this->assertStringContainsString('function pdvUiElementVisible', $pdv);
        $this->assertStringContainsString('function pdvQueryVisible', $pdv);
        $this->assertStringContainsString('function pdvHasBlockingUi', $pdv);
        $this->assertStringContainsString('function pdvMainScreenShortcutsLocked', $pdv);
        $this->assertStringContainsString('function blockPdvMainFunctionKeys', $pdv);
        $this->assertStringContainsString('function pdvShouldIgnoreShortcutRepeat', $pdv);
        $this->assertStringContainsString('if (pdvMainScreenShortcutsLocked())', $pdv);
        $this->assertStringContainsString('return pdvHasBlockingUi(pdvRoot);', $pdv);
        $this->assertStringContainsString('if (pdvHasBlockingUi(pdvRoot))', $this->functionBody($pdv, 'handlePdvKeydown'));
        $this->assertStringContainsString('const modalLocked = pdvHasBlockingUi(pdvRoot);', $pdv);
        $this->assertStringContainsString('Não vazar F4/F5/F6/F7 da tela principal', $pdv);

        $finalizarFn = $this->functionBody($pdv, 'handlePdvFinalizarModalKeydown');
        $this->assertStringNotContainsString('dispatchPdvShortcut(event, component)', $finalizarFn);

        $modalFn = $this->functionBody($pdv, 'handlePdvModalKeydown');
        $this->assertStringNotContainsString('dispatchPdvShortcut(event, component)', $modalFn);
    }

    public function test_repeat_e_ctrl_nao_disparam_acao_duplicada(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');

        $this->assertStringContainsString('if (pdvShouldIgnoreShortcutRepeat(event))', $pdv);
        $this->assertStringContainsString('if (event.repeat && (letter || event.code === \'KeyD\'))', $pdv);
        $this->assertStringContainsString('if (atalhos.has(tecla) && ! event.repeat)', $pdv);
        $this->assertStringContainsString('if (event.__erpPdvCtrlHandled)', $pdv);
    }

    public function test_overlay_superior_nao_usa_classe_compartilhada_do_canhoto(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');
        $finalizarFn = $this->functionBody($pdv, 'handlePdvFinalizarModalKeydown');

        $this->assertStringContainsString("document.getElementById('erp-pdv-pix-qr-title')", $finalizarFn);
        $this->assertStringContainsString("document.getElementById('erp-pdv-supertef-title')", $finalizarFn);
        $this->assertStringContainsString("document.getElementById('erp-pdv-canhoto-title')", $finalizarFn);
        $this->assertStringNotContainsString("querySelector('.erp-pdv-canhoto-overlay') !== null", $finalizarFn);
    }

    public function test_php_ignora_importar_busca_e_cancelar_com_modal_aberto(): void
    {
        $ui = $this->js('app/Filament/Pages/Concerns/ManagesPdvUi.php');
        $importar = $this->js('app/Filament/Pages/Concerns/ManagesPdvImportar.php');
        $busca = $this->js('app/Filament/Pages/Concerns/ManagesPdvBuscaAvancada.php');
        $venda = $this->js('app/Filament/Pages/Concerns/ManagesPdvVenda.php');
        $desconto = $this->js('app/Filament/Pages/Concerns/ManagesPdvDesconto.php');

        $this->assertStringContainsString('function pdvAtalhosTelaPrincipalBloqueados', $ui);
        $this->assertStringContainsString('pdvAtalhosTelaPrincipalBloqueados()', $importar);
        $this->assertStringContainsString('pdvAtalhosTelaPrincipalBloqueados()', $busca);
        $this->assertStringContainsString('pdvAtalhosTelaPrincipalBloqueados()', $venda);
        $this->assertStringContainsString('pdvAtalhosTelaPrincipalBloqueados()', $desconto);
    }

    public function test_atalhos_proprios_do_f7_permanecem(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');
        $finalizarFn = $this->functionBody($pdv, 'handlePdvFinalizarModalKeydown');

        $this->assertStringContainsString("['F3', 'F4', 'F5', 'F6'].includes(event.key)", $finalizarFn);
        $this->assertStringContainsString('triggerFinalizarOperacao', $finalizarFn);
        $this->assertStringContainsString('commitAndConfirmFinalizarVenda', $finalizarFn);
        $this->assertStringContainsString('focusPdvFinalizarDescontoPct', $this->js('public/js/erp-pdv.js'));
        $this->assertStringContainsString('dispatchPdvFinalizarAtalho', $finalizarFn);
        $this->assertStringContainsString("component.call('handlePdvEscape')", $finalizarFn);
    }

    public function test_lock_da_tela_principal_ignora_overlay_oculto(): void
    {
        $pdv = $this->js('public/js/erp-pdv.js');
        $visible = $this->functionBody($pdv, 'pdvUiElementVisible');
        $hasBlocking = $this->functionBody($pdv, 'pdvHasBlockingUi');
        $keydown = $this->functionBody($pdv, 'handlePdvKeydown');
        $finalizarOpen = $this->functionBody($pdv, 'isPdvFinalizarModalOpen');

        $this->assertStringContainsString('el.hidden', $visible);
        $this->assertStringContainsString("style.display !== 'none'", $visible);
        $this->assertStringContainsString('pdvQueryVisible(', $hasBlocking);
        $this->assertStringContainsString('.erp-pdv-confirm-overlay', $hasBlocking);
        $this->assertStringContainsString('pdvQueryVisible(pdvRoot, \'.erp-pdv-overlay\')', $keydown);
        $this->assertStringContainsString('handlePdvModalKeydown(event, component, isFormModal)', $keydown);
        $this->assertStringContainsString('launchQtdFocused || launchPrecoFocused', $keydown);
        $this->assertStringContainsString('pdvUiElementVisible', $finalizarOpen);
        $this->assertStringNotContainsString("pdvRoot.querySelector('.erp-pdv-overlay') !== null", $keydown);
    }

    private function functionBody(string $src, string $name): string
    {
        $start = strpos($src, 'function '.$name.'(');
        $this->assertNotFalse($start, $name.' não encontrado');

        $next = strpos($src, "\nfunction ", $start + 1);
        if ($next === false) {
            return substr($src, $start);
        }

        return substr($src, $start, $next - $start);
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
