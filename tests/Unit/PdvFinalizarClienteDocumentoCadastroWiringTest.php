<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * F7 do PDV: Enter com CPF/CNPJ não encontrado oferece cadastro e reusa o overlay existente.
 */
class PdvFinalizarClienteDocumentoCadastroWiringTest extends TestCase
{
    public function test_lookup_pdv_enter_pesquisa_documento(): void
    {
        $js = (string) file_get_contents(public_path('js/erp-fin-cliente-lookup.js'));

        $this->assertStringContainsString("cfg.key === 'pdv' || cfg.key === 'fv'", $js);
        $this->assertStringContainsString("pesquisarClienteFinalizarPorDocumento", $js);
        $this->assertStringContainsString("key: 'fv'", $js);
        $this->assertStringContainsString('erpFvFinClienteHoldRestore', $js);
    }

    public function test_fechamento_pdv_tem_confirmacao_e_metodos(): void
    {
        $blade = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));
        $venda = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvVenda.php'));
        $ui = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvUi.php'));
        $create = (string) file_get_contents(app_path('Filament/Resources/PersonResource/Pages/CreatePerson.php'));
        $pdvJs = (string) file_get_contents(public_path('js/erp-pdv.js'));

        $this->assertStringContainsString('Cliente não encontrado. Deseja cadastrá-lo agora?', $blade);
        $this->assertStringContainsString('confirmarCadastrarClienteFinalizar', $blade);
        $this->assertStringContainsString('cancelarCadastrarClienteFinalizar', $blade);
        $this->assertStringContainsString('btn-cadastrar-cliente', $blade);

        $this->assertStringContainsString('function pesquisarClienteFinalizarPorDocumento', $venda);
        $this->assertStringContainsString('DocumentoBrasileiroValidator::mensagemCpfCnpj', $venda);
        $this->assertStringContainsString('aplicarClienteFinalizarPorId', $venda);

        $this->assertStringContainsString('personOverlayPrefillCpfCnpj', $ui);
        $this->assertStringContainsString('cpf_cnpj=', $ui);
        $this->assertStringContainsString('erp-pdv-focus-finalizar-cliente', $ui);

        $this->assertStringContainsString('preencherDocumentoPrefillDoOverlay', $create);
        $this->assertStringContainsString("query('cpf_cnpj'", $create);

        $this->assertStringContainsString('erp-pdv-finalizar-cadastro-cliente-opened', $pdvJs);
        $this->assertStringContainsString('erp-pdv-finalizar-title', $pdvJs);
    }
}
