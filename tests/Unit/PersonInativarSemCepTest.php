<?php

namespace Tests\Unit;

use App\Filament\Resources\PersonResource\Pages\Concerns\ManagesPersonLookup;
use Tests\TestCase;

class PersonInativarSemCepTest extends TestCase
{
    public function test_cadastro_inativo_nao_conta_como_ativo(): void
    {
        $pagina = new class
        {
            use ManagesPersonLookup;

            /** @var array<string, mixed> */
            public array $data = [];

            public function estaAtivo(): bool
            {
                return $this->personCadastroEstaAtivo();
            }
        };

        foreach ([false, 0, '0', 'false', 'off'] as $inativo) {
            $pagina->data = ['ativo' => $inativo];
            $this->assertFalse($pagina->estaAtivo(), 'valor inativo: '.var_export($inativo, true));
        }

        foreach ([true, 1, '1', 'true', 'on'] as $ativo) {
            $pagina->data = ['ativo' => $ativo];
            $this->assertTrue($pagina->estaAtivo(), 'valor ativo: '.var_export($ativo, true));
        }

        $pagina->data = [];
        $this->assertTrue($pagina->estaAtivo());
    }

    public function test_gravacao_so_exige_cep_com_cadastro_ativo(): void
    {
        $fonte = (string) file_get_contents(app_path(
            'Filament/Resources/PersonResource/Pages/Concerns/ErpPersonFormPage.php'
        ));

        $this->assertStringContainsString(
            'if ($this->personHasRelevantAddress() && $this->personCadastroEstaAtivo())',
            $fonte,
        );
    }
}
