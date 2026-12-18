<?php

namespace Tests\Unit;

use App\Models\PdvVendaNfce;
use App\Models\Terminal;
use App\Support\Fiscal\NfceNumeracao;
use App\Support\Fiscal\NfceTerminalSequencia;
use App\Support\Fiscal\PdvNfceEmissionService;
use App\Support\Pdv\PdvRetornoService;
use ReflectionClass;
use Tests\TestCase;

class NfceSerieZeroNumeracaoTest extends TestCase
{
    public function test_serie_int_preserva_zero_e_demais_series(): void
    {
        $this->assertSame(0, NfceNumeracao::serieInt(0));
        $this->assertSame(0, NfceNumeracao::serieInt('0'));
        $this->assertSame(0, NfceNumeracao::serieInt('00'));
        $this->assertSame(0, NfceNumeracao::serieInt('000'));
        $this->assertSame(1, NfceNumeracao::serieInt(null));
        $this->assertSame(1, NfceNumeracao::serieInt(''));
        $this->assertSame(1, NfceNumeracao::serieInt('1'));
        $this->assertSame(1, NfceNumeracao::serieInt('01'));
        $this->assertSame(1, NfceNumeracao::serieInt('001'));
        $this->assertSame(2, NfceNumeracao::serieInt('2'));
        $this->assertSame(15, NfceNumeracao::serieInt('015'));
    }

    public function test_emissao_le_serie_zero_do_documento(): void
    {
        $nfceZero = new PdvVendaNfce(['serie' => '0']);
        $nfceUm = new PdvVendaNfce(['serie' => '1']);
        $nfceVazia = new PdvVendaNfce(['serie' => '']);

        $this->assertSame(0, PdvNfceEmissionService::serieInt($nfceZero));
        $this->assertSame(1, PdvNfceEmissionService::serieInt($nfceUm));
        $this->assertSame(1, PdvNfceEmissionService::serieInt($nfceVazia));
    }

    public function test_series_equivalentes_da_serie_zero(): void
    {
        $this->assertSame(['0', '000'], NfceTerminalSequencia::seriesEquivalentes('0'));
        $this->assertContains('1', NfceTerminalSequencia::seriesEquivalentes('1'));
        $this->assertContains('001', NfceTerminalSequencia::seriesEquivalentes('001'));
    }

    public function test_retorno_offline_preserva_serie_zero(): void
    {
        $service = (new ReflectionClass(PdvRetornoService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass($service))->getMethod('serieNfceRetorno');
        $method->setAccessible(true);

        $this->assertSame('0', $method->invoke($service, '0'));
        $this->assertSame('000', $method->invoke($service, '000'));
        $this->assertSame('1', $method->invoke($service, '1'));
        $this->assertSame('1', $method->invoke($service, null));
        $this->assertSame('1', $method->invoke($service, ''));
    }

    public function test_terminal_web_sem_pdv_nem_caixa_nao_emite_nfce(): void
    {
        $erp = new Terminal([
            'nome' => 'ERP1',
            'pdv' => false,
            'eh_caixa' => false,
            'ativo' => true,
            'categoria_licenca' => 'computador',
            'origens_dispositivo' => ['erp_web'],
        ]);
        $pdv = new Terminal([
            'nome' => 'PDV001',
            'pdv' => true,
            'eh_caixa' => true,
        ]);

        $this->assertFalse($erp->emiteNfce());
        $this->assertTrue($erp->ativo);
        $this->assertTrue($pdv->emiteNfce());
        $this->assertTrue($pdv->ehPdvOffline());
    }
}
