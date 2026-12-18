<?php

namespace Tests\Feature;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\PdvVendaNfceService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaCenarioNfceFalhaPreTransmissao;
use Tests\TestCase;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

/**
 * Falha pré-transmissão na base MySQL DEV. Não transmite à SEFAZ.
 * A fixture é gravada de fato (a numeração usa outra conexão) e apagada no tearDown.
 * A numeração da EDEMIR não é usada.
 *
 * Rodar: tools\php\php.exe vendor\bin\phpunit -c phpunit.dev-mysql.xml --filter=NfceFalhaPreTransmissaoGravadosDevTest
 */
class NfceFalhaPreTransmissaoGravadosDevTest extends TestCase
{
    use CriaCenarioNfceFalhaPreTransmissao;

    private int $edemirUltimoAntes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            config([
                'database.default' => 'mysql',
                'database.connections.mysql.database' => env('DB_DATABASE', 'unitec_erp'),
            ]);
            DB::purge();
            DB::reconnect('mysql');
        }

        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped(
                'NfceFalhaPreTransmissaoGravadosDevTest exige MySQL DEV. Driver atual: '.DB::getDriverName()
            );
        }

        $this->assertSame('unitec_erp', (string) config('database.connections.mysql.database'));

        $this->edemirUltimoAntes = (int) (DB::table('nfce_numeracoes')
            ->where('empresa_id', 1)
            ->max('ultimo_numero') ?? 0);
    }

    protected function tearDown(): void
    {
        $this->limparCenarioNfceFalhaPreTransmissao();

        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb') {
            $depois = (int) (DB::table('nfce_numeracoes')
                ->where('empresa_id', 1)
                ->max('ultimo_numero') ?? 0);
            $this->assertSame(
                $this->edemirUltimoAntes,
                $depois,
                'O teste não pode consumir numeração NFC-e da empresa EDEMIR no DEV.',
            );
        }

        parent::tearDown();
    }

    public function test_dev_cst_vazio_grava_pendente_sem_transmitir(): void
    {
        $cenario = $this->montarCenarioNfceFalhaPreTransmissao(certificadoValido: true, cstVazio: true);
        $vendasAntes = PdvVenda::query()->count();

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda'],
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('A emissão DEV deveria falhar por CST vazio.');
        } catch (FiscalEngineException $exception) {
            $this->assertStringContainsString('informe CST de PIS e CST de COFINS', $exception->getMessage());
        }

        $nfce = PdvVendaNfce::query()->where('pdv_venda_id', $cenario['venda']->id)->first();
        $this->assertNotNull($nfce);
        $this->assertSame(PdvVendaNfce::STATUS_PENDENTE, $nfce->status);
        $this->assertNotNull($nfce->numero);
        $this->assertStringContainsString('informe CST de PIS e CST de COFINS', (string) $nfce->motivo_rejeicao);
        $this->assertTrue(blank($nfce->chave));
        $this->assertTrue(blank($nfce->xml));
        $this->assertSame($vendasAntes, PdvVenda::query()->count());
        $this->assertContains($nfce->status, PdvVendaNfce::statusesForTab(PdvVendaNfce::TAB_GRAVADOS));

        $livro = DB::table('nfce_numeros_usados')
            ->where('empresa_id', $cenario['empresa']->id)
            ->where('numero', $nfce->numero)
            ->first();
        $this->assertNotNull($livro);
        $this->assertSame((int) $nfce->id, (int) $livro->pdv_venda_nfce_id);
    }

    public function test_dev_falha_certificado_grava_pendente_sem_transmitir(): void
    {
        $cenario = $this->montarCenarioNfceFalhaPreTransmissao(certificadoValido: false, cstVazio: false);

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda'],
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('A emissão DEV deveria falhar por certificado inválido.');
        } catch (FiscalEngineException $exception) {
            $this->assertNotSame('', trim($exception->getMessage()));
        }

        $nfce = PdvVendaNfce::query()->where('pdv_venda_id', $cenario['venda']->id)->first();
        $this->assertNotNull($nfce);
        $this->assertSame(PdvVendaNfce::STATUS_PENDENTE, $nfce->status);
        $this->assertNotNull($nfce->numero);
        $this->assertTrue(
            str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'certificado')
            || str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'pfx')
            || str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'senha'),
            'Motivo deveria ser o erro real do certificado: '.$nfce->motivo_rejeicao,
        );
        $this->assertTrue(blank($nfce->chave));
        $this->assertContains($nfce->status, PdvVendaNfce::statusesForTab(PdvVendaNfce::TAB_GRAVADOS));
    }
}
