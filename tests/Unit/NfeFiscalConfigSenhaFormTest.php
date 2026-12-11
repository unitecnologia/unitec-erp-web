<?php

namespace Tests\Unit;

use App\Models\VendasParametro;
use App\Support\Erp\Nfe\NfeFiscalConfig;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NfeFiscalConfigSenhaFormTest extends TestCase
{
    #[Test]
    public function to_form_array_carrega_senha_mesmo_sem_caminho_pfx(): void
    {
        $params = new VendasParametro;
        $params->forceFill([
            'empresa_id' => 1,
            'caminho_certificado' => null,
            'certificado_pfx' => null,
            'senha_certificado' => 'segredo12',
            'numero_serie_certificado' => '008B036A86A070D823B40D',
        ]);
        $params->syncOriginal();

        $form = NfeFiscalConfig::toFormArray($params);

        $this->assertSame('segredo12', $form['senha_certificado']);
        $this->assertSame('008B036A86A070D823B40D', $form['numero_serie_certificado']);
        $this->assertSame('', $form['caminho_certificado']);
    }

    #[Test]
    public function to_form_array_mantem_senha_vazia_quando_nao_cadastrada(): void
    {
        $params = new VendasParametro;
        $params->forceFill([
            'empresa_id' => 1,
            'caminho_certificado' => null,
            'senha_certificado' => null,
        ]);
        $params->syncOriginal();

        $form = NfeFiscalConfig::toFormArray($params);

        $this->assertSame('', $form['senha_certificado']);
    }
}
