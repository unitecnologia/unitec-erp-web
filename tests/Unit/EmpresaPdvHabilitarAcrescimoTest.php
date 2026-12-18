<?php

namespace Tests\Unit;

use App\Support\Erp\EmpresaParametros;
use Tests\TestCase;

class EmpresaPdvHabilitarAcrescimoTest extends TestCase
{
    public function test_parametros_de_acrescimo_do_pdv_foram_removidos(): void
    {
        $permissions = EmpresaParametros::permissionFields();
        $numeric = EmpresaParametros::numericFields();

        $this->assertArrayNotHasKey('param_pdv_habilitar_acrescimo', $permissions);
        $this->assertArrayNotHasKey('param_acrescimo_maximo', $numeric);
        $this->assertArrayHasKey('param_pdv_habilitar_desconto', $permissions);
        $this->assertArrayHasKey('param_desconto_maximo', $numeric);
        $this->assertNotContains('param_acrescimo_maximo', EmpresaParametros::parametrosTopoBlocos()[0]['numeric']);
        $this->assertContains('param_desconto_maximo', EmpresaParametros::parametrosTopoBlocos()[0]['numeric']);
    }

    public function test_pdv_nao_consulta_mais_os_parametros_de_acrescimo(): void
    {
        $config = (string) file_get_contents(app_path('Support/Erp/Pdv/PdvConfig.php'));
        $totais = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarTotais.php'));
        $canhoto = (string) file_get_contents(app_path('Filament/Pages/Concerns/ManagesPdvFinalizarCartaoCanhoto.php'));
        $blade = (string) file_get_contents(base_path('packages/unitec-pdv-ui/resources/views/modals/finalizar.blade.php'));

        $this->assertStringNotContainsString('param_pdv_habilitar_acrescimo', $config);
        $this->assertStringNotContainsString('param_acrescimo_maximo', $config);
        $this->assertStringNotContainsString('habilitarAcrescimoVenda', $totais);
        $this->assertStringNotContainsString('acrescimoMaximo', $totais);
        $this->assertStringNotContainsString('habilitarAcrescimoVenda', $canhoto);
        $this->assertStringNotContainsString('acrescimoMaximo', $canhoto);
        $this->assertStringNotContainsString('pdvHabilitarAcrescimoVenda', $blade);
        $this->assertStringContainsString('data-erp-fv-ajuste="acrescimo-valor"', $blade);
        $this->assertStringContainsString('pdvHabilitarDescontoVenda', $blade);
    }
}
