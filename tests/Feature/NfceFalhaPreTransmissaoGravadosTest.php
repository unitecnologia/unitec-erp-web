<?php

namespace Tests\Feature;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceListAvisoRodape;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\PdvVendaNfceService;
use App\Support\Fiscal\NfceNumeracao;
use App\Support\Fiscal\NfceTerminalSequencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CriaCenarioNfceFalhaPreTransmissao;
use Tests\Concerns\MigratesSqliteMemory;
use Tests\TestCase;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

class NfceFalhaPreTransmissaoGravadosTest extends TestCase
{
    use CriaCenarioNfceFalhaPreTransmissao;
    use MigratesSqliteMemory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMigratesSqliteMemory();
    }

    protected function tearDown(): void
    {
        $this->limparCenarioNfceFalhaPreTransmissao();
        parent::tearDown();
    }

    public function test_cst_vazio_grava_nfce_pendente_com_numero_consumido_e_erro_real(): void
    {
        $cenario = $this->montarCenarioNfceFalhaPreTransmissao(certificadoValido: true, cstVazio: true);
        $movimentosAntes = $this->contarMovimentosEstoque();
        $vendasAntes = PdvVenda::query()->count();

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda'],
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('A emissão deveria falhar por CST vazio.');
        } catch (FiscalEngineException $exception) {
            $this->assertStringContainsString('informe CST de PIS e CST de COFINS', $exception->getMessage());
        }

        $this->assertPendenciaGravada(
            $cenario['venda']->id,
            (int) $cenario['empresa']->id,
            'informe CST de PIS e CST de COFINS',
        );
        $this->assertSame($vendasAntes, PdvVenda::query()->count());
        $this->assertSame($movimentosAntes, $this->contarMovimentosEstoque());

        $nfce = PdvVendaNfce::query()->where('pdv_venda_id', $cenario['venda']->id)->first();
        $this->assertNotNull($nfce);

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda']->fresh(['itens.product', 'pagamentos']),
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('Nova emissão da mesma venda deveria ser bloqueada.');
        } catch (FiscalEngineException $exception) {
            $this->assertStringContainsString('já possui NFC-e', $exception->getMessage());
        }

        $this->assertSame(1, PdvVendaNfce::query()->where('pdv_venda_id', $cenario['venda']->id)->count());
        $this->assertSame(1, $this->contarNumerosUsados((int) $cenario['empresa']->id, (int) $nfce->numero));
    }

    public function test_falha_de_certificado_grava_nfce_pendente_com_numero_consumido_e_erro_real(): void
    {
        $cenario = $this->montarCenarioNfceFalhaPreTransmissao(certificadoValido: false, cstVazio: false);
        $movimentosAntes = $this->contarMovimentosEstoque();

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda'],
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('A emissão deveria falhar por certificado inválido.');
        } catch (FiscalEngineException $exception) {
            $this->assertNotSame('', trim($exception->getMessage()));
        }

        $nfce = $this->assertPendenciaGravada(
            $cenario['venda']->id,
            (int) $cenario['empresa']->id,
            null,
        );
        $this->assertTrue(
            str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'certificado')
            || str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'pfx')
            || str_contains(mb_strtolower((string) $nfce->motivo_rejeicao), 'senha'),
            'Motivo deveria ser o erro real do certificado: '.$nfce->motivo_rejeicao,
        );
        $this->assertSame($movimentosAntes, $this->contarMovimentosEstoque());
        $this->assertNull($nfce->chave);
        $this->assertNull($nfce->xml);
        $this->assertFalse((bool) $nfce->simulada);
    }

    public function test_precheck_sem_certificado_grava_pendencia_sem_consumir_numero(): void
    {
        $cenario = $this->montarCenarioNfceFalhaPreTransmissao(certificadoValido: false, cstVazio: false);
        $cenario['parametros']->forceFill([
            'caminho_certificado' => '',
            'senha_certificado' => null,
        ])->save();

        $contadorAntes = $this->ultimoNumeroContador((int) $cenario['empresa']->id);

        try {
            (new PdvVendaNfceService())->registrar(
                $cenario['venda'],
                $cenario['empresa'],
                PdvFinalizarOperacao::NFCE_TRANSMITIR,
            );
            $this->fail('O pré-check deveria recusar certificado ausente.');
        } catch (FiscalEngineException $exception) {
            $this->assertStringContainsString('Certificado digital não configurado', $exception->getMessage());
        }

        $nfce = PdvVendaNfce::query()->where('pdv_venda_id', $cenario['venda']->id)->first();
        $this->assertNotNull($nfce);
        $this->assertSame(PdvVendaNfce::STATUS_PENDENTE, $nfce->status);
        $this->assertStringContainsString('Certificado digital não configurado', (string) $nfce->motivo_rejeicao);
        $this->assertTrue(blank($nfce->numero));
        $this->assertSame($contadorAntes, $this->ultimoNumeroContador((int) $cenario['empresa']->id));
        $this->assertContains($nfce->status, PdvVendaNfce::statusesForTab(PdvVendaNfce::TAB_GRAVADOS));

        $aviso = NfceListAvisoRodape::fromRecord($nfce, PdvVendaNfce::TAB_GRAVADOS);
        $this->assertNotNull($aviso);
        $this->assertStringContainsString('Certificado digital não configurado', $aviso['motivo']);
        $this->assertStringContainsString('F5', $aviso['ajuda']);
    }

    private function assertPendenciaGravada(int $pdvVendaId, int $empresaId, ?string $trechoMotivo): PdvVendaNfce
    {
        $nfce = PdvVendaNfce::query()->where('pdv_venda_id', $pdvVendaId)->first();
        $this->assertNotNull($nfce, 'A NFC-e deveria aparecer em Gravados após a falha pré-transmissão.');
        $this->assertSame(PdvVendaNfce::STATUS_PENDENTE, $nfce->status);
        $this->assertSame($pdvVendaId, (int) $nfce->pdv_venda_id);
        $this->assertSame($empresaId, (int) $nfce->empresa_id);
        $this->assertNotNull($nfce->numero);
        $this->assertGreaterThan(0, (int) $nfce->numero);
        $this->assertTrue(blank($nfce->chave));
        $this->assertTrue(blank($nfce->xml));
        $this->assertContains($nfce->status, PdvVendaNfce::statusesForTab(PdvVendaNfce::TAB_GRAVADOS));
        $this->assertFalse(
            PdvVendaNfce::query()
                ->where('empresa_id', $empresaId)
                ->where('numero', $nfce->numero)
                ->where('id', '!=', $nfce->id)
                ->exists()
        );

        if ($trechoMotivo !== null) {
            $this->assertStringContainsString($trechoMotivo, (string) $nfce->motivo_rejeicao);
        }

        $livro = DB::table('nfce_numeros_usados')
            ->where('empresa_id', $empresaId)
            ->where('numero', $nfce->numero)
            ->first();
        $this->assertNotNull($livro, 'O número consumido deveria permanecer no livro.');
        $this->assertSame((int) $nfce->id, (int) $livro->pdv_venda_nfce_id);

        $aviso = NfceListAvisoRodape::fromRecord($nfce, PdvVendaNfce::TAB_GRAVADOS);
        $this->assertNotNull($aviso);
        $this->assertSame((string) $nfce->motivo_rejeicao, $aviso['motivo']);
        $this->assertStringContainsString('mesmo número', $aviso['ajuda']);

        $this->assertFalse(blank($nfce->numero), 'F5 deve reutilizar o número já gravado.');
        $this->assertTrue(blank($nfce->chave), 'Sem chave, o F5 remonta sem consultar a SEFAZ.');

        return $nfce;
    }

    private function contarMovimentosEstoque(): int
    {
        if (! Schema::hasTable('estoque_movimentacoes')) {
            return 0;
        }

        return (int) DB::table('estoque_movimentacoes')->count();
    }

    private function contarNumerosUsados(int $empresaId, int $numero): int
    {
        return (int) DB::table('nfce_numeros_usados')
            ->where('empresa_id', $empresaId)
            ->where('numero', $numero)
            ->count();
    }

    private function ultimoNumeroContador(int $empresaId): int
    {
        if (! NfceNumeracao::disponivel()) {
            return 0;
        }

        $seq = NfceTerminalSequencia::sequenciaConnectionName();

        return (int) (DB::connection($seq)->table('nfce_numeracoes')
            ->where('empresa_id', $empresaId)
            ->value('ultimo_numero') ?? 0);
    }
}
