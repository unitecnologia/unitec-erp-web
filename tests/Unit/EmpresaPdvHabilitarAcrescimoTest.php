<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\Pdv\PdvConfig;
use Tests\TestCase;

class EmpresaPdvHabilitarAcrescimoTest extends TestCase
{
    public function test_parametro_no_catalogo_abaixo_do_desconto_grupo_pdv(): void
    {
        $fields = EmpresaParametros::permissionFields();
        $keys = array_keys($fields);

        $this->assertArrayHasKey('param_pdv_habilitar_acrescimo', $fields);
        $this->assertSame('Habilitar Acréscimo no PDV', $fields['param_pdv_habilitar_acrescimo']['label']);
        $this->assertFalse($fields['param_pdv_habilitar_acrescimo']['default']);
        $this->assertSame('pdv', EmpresaParametros::permissionGroupForField('param_pdv_habilitar_acrescimo'));

        $idxDesconto = array_search('param_pdv_habilitar_desconto', $keys, true);
        $idxAcrescimo = array_search('param_pdv_habilitar_acrescimo', $keys, true);
        $this->assertNotFalse($idxDesconto);
        $this->assertNotFalse($idxAcrescimo);
        $this->assertSame($idxDesconto + 1, $idxAcrescimo);
    }

    public function test_acrescimo_maximo_permanece_no_comercial(): void
    {
        $this->assertArrayHasKey('param_acrescimo_maximo', EmpresaParametros::numericFields());
        $this->assertSame('Acréscimo Máximo', EmpresaParametros::numericFields()['param_acrescimo_maximo']['label']);
        $this->assertContains('param_acrescimo_maximo', EmpresaParametros::parametrosTopoBlocos()[0]['numeric']);
    }

    public function test_pdv_config_le_flag_existente(): void
    {
        $off = new Empresa();
        $off->setAttribute('param_pdv_habilitar_acrescimo', false);
        $this->assertFalse((new PdvConfig($off))->habilitarAcrescimoVenda());

        $on = new Empresa();
        $on->setAttribute('param_pdv_habilitar_acrescimo', true);
        $this->assertTrue((new PdvConfig($on))->habilitarAcrescimoVenda());
    }
}
