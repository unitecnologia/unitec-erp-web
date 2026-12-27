<?php

namespace Tests\Unit;

use App\Models\Person;
use App\Support\Erp\Pdv\PdvNfeModelo55;
use Tests\TestCase;

class PdvNfeModelo55Test extends TestCase
{
    public function test_cnpj_exige_nfe_55(): void
    {
        $pj = new Person([
            'codigo' => '000123',
            'cpf_cnpj' => '12.345.678/0001-95',
            'pessoa_tipo' => Person::PESSOA_JURIDICA,
            'tipo_contribuinte' => 'contribuinte',
            'rg_ie' => '123456789',
        ]);

        $this->assertTrue(PdvNfeModelo55::clienteExigeNfe55($pj));
    }

    public function test_cpf_comum_nao_exige_nfe_55(): void
    {
        $pf = new Person([
            'codigo' => '000124',
            'cpf_cnpj' => '390.533.447-05',
            'pessoa_tipo' => Person::PESSOA_FISICA,
            'tipo_contribuinte' => 'nao_contribuinte',
            'rg_ie' => '1234567',
        ]);

        $this->assertFalse(PdvNfeModelo55::clienteExigeNfe55($pf));
    }

    public function test_produtor_rural_com_ie_exige_nfe_55(): void
    {
        $produtor = new Person([
            'codigo' => '000125',
            'cpf_cnpj' => '390.533.447-05',
            'pessoa_tipo' => Person::PESSOA_FISICA,
            'tipo_contribuinte' => 'contribuinte',
            'rg_ie' => '123.456.789',
        ]);

        $this->assertTrue(PdvNfeModelo55::clienteExigeNfe55($produtor));
    }

    public function test_consumidor_final_nao_exige_nfe_55(): void
    {
        $cf = new Person([
            'codigo' => 'CF',
            'cpf_cnpj' => '',
            'pessoa_tipo' => Person::PESSOA_FISICA,
        ]);

        $this->assertFalse(PdvNfeModelo55::clienteExigeNfe55($cf));
        $this->assertFalse(PdvNfeModelo55::clienteExigeNfe55(null));
    }
}
