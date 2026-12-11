<?php

namespace Tests\Unit;

use App\Support\Erp\License\LicencaAutorizacaoPersistente;
use App\Support\Erp\License\LicencaSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LicencaAutorizacaoPersistenteTest extends TestCase
{
    private string $tmpRoot;

    private LicencaAutorizacaoPersistente $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'unitec-licenca-'.uniqid('', true);
        File::ensureDirectoryExists($this->tmpRoot.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app');
        $this->store = new LicencaAutorizacaoPersistente;
        config(['unitec.licenca_api.emergency_days' => 7]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (is_dir($this->tmpRoot)) {
            File::deleteDirectory($this->tmpRoot);
        }
        parent::tearDown();
    }

    public function test_salva_e_carrega_autorizacao_ativa_com_quotas(): void
    {
        $cnpj = '22469772000100';
        $snapshot = new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_ATIVO,
            validoAte: '2026-12-31',
            nome: 'Cliente Teste',
            quantidadeComputadores: 3,
            quantidadeTelefones: 2,
            modoAtualizacao: LicencaSnapshot::MODO_ATUALIZACAO_NORMAL,
        );

        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $auth = $this->store->saveFromSnapshot($cnpj, $snapshot, '2026-12-10', false, $this->tmpRoot, true);

        $this->assertSame(LicencaAutorizacaoPersistente::STATUS_ATIVO, $auth['status_operacional']);
        $this->assertSame(3, $auth['quantidade_computadores']);
        $this->assertSame(2, $auth['quantidade_telefones']);
        $this->assertSame('2026-12-01 10:00:00', $auth['offline_expires_at']);

        $loaded = $this->store->load($cnpj, $this->tmpRoot);
        $this->assertNotNull($loaded);
        $snap = $this->store->toSnapshot($loaded);
        $this->assertNotNull($snap);
        $this->assertSame(LicencaSnapshot::STATUS_ATIVO, $snap->status);
        $this->assertSame(3, $snap->quantidadeComputadores);
    }

    public function test_emergencia_valida_dentro_de_7_dias(): void
    {
        $cnpj = '22469772000100';
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $this->store->saveFromSnapshot(
            $cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_ATIVO),
            null,
            false,
            $this->tmpRoot,
            true,
        );

        $auth = $this->store->load($cnpj, $this->tmpRoot);
        Carbon::setTestNow(Carbon::parse('2026-11-30 10:00:00'));
        $this->assertTrue($this->store->isEmergencyValid($auth));

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:01'));
        $this->assertFalse($this->store->isEmergencyValid($auth));
    }

    public function test_bloqueio_financeiro_confirmado_nao_entra_em_emergencia(): void
    {
        $cnpj = '22469772000100';
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $this->store->saveFromSnapshot(
            $cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_ATIVO),
            '2026-11-10',
            false,
            $this->tmpRoot,
            true,
        );
        $auth = $this->store->markFinanceiroBloqueado(null, $cnpj, '2026-11-10', $this->tmpRoot);

        $this->assertTrue($this->store->hasConfirmedFinanceiroBlock($auth));
        $this->assertFalse($this->store->isEmergencyValid($auth));

        $snap = $this->store->toSnapshot($auth);
        $this->assertSame(LicencaSnapshot::STATUS_BLOQUEADO, $snap?->status);
    }

    public function test_bloqueio_admin_da_api_persiste(): void
    {
        $cnpj = '22469772000100';
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $auth = $this->store->saveFromSnapshot(
            $cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_BLOQUEADO, mensagem: 'Bloqueado'),
            null,
            false,
            $this->tmpRoot,
        );

        $this->assertTrue($this->store->hasConfirmedAdminBlock($auth));
        $this->assertFalse($this->store->isEmergencyValid($auth));
    }

    public function test_emergencia_expirada_vira_snapshot_bloqueado(): void
    {
        $cnpj = '22469772000100';
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $this->store->saveFromSnapshot(
            $cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_ATIVO),
            null,
            false,
            $this->tmpRoot,
            true,
        );

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:01'));
        $auth = $this->store->load($cnpj, $this->tmpRoot);
        $snap = $this->store->toSnapshot($auth);
        $this->assertSame(LicencaSnapshot::STATUS_BLOQUEADO, $snap?->status);
        $this->assertFalse($this->store->isEmergencyValid($auth));
    }

    public function test_bootstrap_unproven_cria_janela_de_7_dias(): void
    {
        $cnpj = '11222333000181';
        Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00'));
        $auth = $this->store->bootstrapUnproven($cnpj, $this->tmpRoot);

        $this->assertTrue($auth['bootstrap_unproven']);
        $this->assertTrue($this->store->isEmergencyValid($auth));
        $this->assertSame('2026-12-01 12:00:00', $auth['offline_expires_at']);
    }
}
