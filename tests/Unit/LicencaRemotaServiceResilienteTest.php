<?php

namespace Tests\Unit;

use App\Support\Erp\License\LicencaAutorizacaoPersistente;
use App\Support\Erp\License\LicencaRemotaService;
use App\Support\Erp\License\LicencaSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LicencaRemotaServiceResilienteTest extends TestCase
{
    private string $tmpRoot;

    private string $cnpj = '22469772000100';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'unitec-licenca-svc-'.uniqid('', true);
        File::ensureDirectoryExists($this->tmpRoot.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'app');

        config([
            'unitec.licenca_api.enabled' => true,
            'unitec.licenca_api.base_url' => 'https://unitecnologiasc.digital',
            'unitec.licenca_api.timeout' => 2,
            'unitec.licenca_api.grace_days' => 2,
            'unitec.licenca_api.emergency_days' => 7,
            'unitec.licenca_api.cache_seconds' => 600,
            'unitec.licenca_api.grace_hours' => 24,
            'unitec.licenca_api.storage_root' => $this->tmpRoot,
        ]);

        $cnpj = $this->cnpj;
        $this->app->instance(LicencaRemotaService::class, new class($cnpj) extends LicencaRemotaService
        {
            public function __construct(private readonly string $forcedCnpj) {}

            public function currentCnpj(): ?string
            {
                return $this->forcedCnpj;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if (is_dir($this->tmpRoot)) {
            File::deleteDirectory($this->tmpRoot);
        }
        parent::tearDown();
    }

    public function test_http_404_html_generico_e_indisponibilidade(): void
    {
        Http::fake([
            'unitecnologiasc.digital/api/licenca/*' => Http::response('<html>maintenance</html>', 404, [
                'Content-Type' => 'text/html',
            ]),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $service = app(LicencaRemotaService::class);
        $snapshot = $service->checkCnpj($this->cnpj, forceRefresh: true);

        $this->assertTrue($snapshot->isAllowed());
        $this->assertNotSame(LicencaSnapshot::STATUS_NAO_ENCONTRADO, $snapshot->status);
        $this->assertTrue($service->resolveAccess($snapshot)['allowed']);
    }

    public function test_http_404_nao_bloqueia_e_faz_bootstrap_emergencia(): void
    {
        Http::fake([
            'unitecnologiasc.digital/api/licenca/*' => Http::response(['erro' => 'Cliente não encontrado'], 404),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $service = app(LicencaRemotaService::class);
        $snapshot = $service->checkCnpj($this->cnpj, forceRefresh: true);

        $this->assertTrue($snapshot->isAllowed());
        $this->assertNotSame(LicencaSnapshot::STATUS_NAO_ENCONTRADO, $snapshot->status);

        $decision = $service->resolveAccess($snapshot);
        $this->assertTrue($decision['allowed']);

        $auth = $service->persistente()->load($this->cnpj);
        $this->assertNotNull($auth);
        $this->assertTrue((bool) ($auth['bootstrap_unproven'] ?? false));
    }

    public function test_emergencia_respeita_mensalidade_vencida_sem_confirmar_bloqueio(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $service = app(LicencaRemotaService::class);
        $service->persistente()->saveFromSnapshot(
            $this->cnpj,
            new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_ATIVO,
                quantidadeComputadores: 2,
                quantidadeTelefones: 1,
            ),
            '2026-11-10',
            false,
            null,
            true,
        );

        $service->rememberMensalidadeGate('2026-11-10', null, null, $this->cnpj);

        $local = $service->persistente()->toSnapshot($service->persistente()->load($this->cnpj));
        $this->assertNotNull($local);

        $snapshot = $service->applyMensalidadeExpiry($local);
        $this->assertSame(LicencaSnapshot::STATUS_ATIVO, $snapshot->status);

        $decision = $service->resolveAccess($snapshot);
        $this->assertTrue($decision['allowed']);
        $this->assertSame('offline_emergency_overrides_mensalidade_calendar', $decision['field']);
        $this->assertFalse($service->persistente()->hasConfirmedFinanceiroBlock(
            $service->persistente()->load($this->cnpj)
        ));
    }

    public function test_portal_ativo_com_mensalidade_vencida_confirma_bloqueio_financeiro(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $service = app(LicencaRemotaService::class);
        $service->persistente()->saveFromSnapshot(
            $this->cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_ATIVO),
            '2026-11-10',
            false,
            null,
            true,
        );
        $service->rememberMensalidadeGate('2026-11-10', null, null, $this->cnpj);

        $fresh = new LicencaSnapshot(
            status: LicencaSnapshot::STATUS_ATIVO,
            fromCache: false,
        );
        $blocked = $service->applyMensalidadeExpiry($fresh);
        $this->assertSame(LicencaSnapshot::STATUS_BLOQUEADO, $blocked->status);
        $this->assertTrue($service->persistente()->hasConfirmedFinanceiroBlock(
            $service->persistente()->load($this->cnpj)
        ));
    }

    public function test_portal_bloqueado_valido_confirma_admin(): void
    {
        Http::fake([
            'unitecnologiasc.digital/api/licenca/*' => Http::response([
                'status' => 'bloqueado',
                'nome' => 'Cliente',
                'quantidade_computadores' => 2,
                'quantidade_telefones' => 1,
            ], 200),
        ]);

        $service = app(LicencaRemotaService::class);
        $snapshot = $service->checkCnpj($this->cnpj, forceRefresh: true);

        $this->assertSame(LicencaSnapshot::STATUS_BLOQUEADO, $snapshot->status);
        $this->assertFalse($service->resolveAccess($snapshot)['allowed']);
        $this->assertSame('admin_bloqueado_api', $service->resolveAccess($snapshot)['field']);
        $this->assertTrue($service->persistente()->hasConfirmedAdminBlock(
            $service->persistente()->load($this->cnpj)
        ));
    }

    public function test_falha_http_nao_renova_nem_rebootstrap_apos_emergencia_expirada(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 10:00:00'));
        $service = app(LicencaRemotaService::class);
        $service->persistente()->saveFromSnapshot(
            $this->cnpj,
            new LicencaSnapshot(status: LicencaSnapshot::STATUS_ATIVO, quantidadeComputadores: 3),
            null,
            false,
            null,
            true,
        );
        $expires = $service->persistente()->load($this->cnpj)['offline_expires_at'] ?? null;

        Http::fake([
            'unitecnologiasc.digital/api/licenca/*' => Http::response('manutencao', 503),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:01'));
        $snapshot = $service->checkCnpj($this->cnpj, forceRefresh: true);

        $this->assertSame(LicencaSnapshot::STATUS_BLOQUEADO, $snapshot->status);
        $decision = $service->resolveAccess($snapshot);
        $this->assertFalse($decision['allowed']);
        $this->assertSame('offline_emergency_expired', $decision['field']);

        $auth = $service->persistente()->load($this->cnpj);
        $this->assertSame($expires, $auth['offline_expires_at'] ?? null);
        $this->assertFalse((bool) ($auth['bootstrap_unproven'] ?? false));
        $this->assertSame(3, $auth['quantidade_computadores'] ?? null);
    }

    public function test_quotas_sobrevivem_no_arquivo_persistente(): void
    {
        $service = app(LicencaRemotaService::class);
        $service->persistente()->saveFromSnapshot(
            '54644503000129',
            new LicencaSnapshot(
                status: LicencaSnapshot::STATUS_ATIVO,
                quantidadeComputadores: 5,
                quantidadeTelefones: 4,
                modoAtualizacao: 'hotfix',
            ),
            null,
            false,
            null,
            true,
        );

        $snap = $service->persistente()->toSnapshot($service->persistente()->load('54644503000129'));
        $this->assertSame(5, $snap?->quantidadeComputadores);
        $this->assertSame(4, $snap?->quantidadeTelefones);
        $this->assertSame('hotfix', $snap?->modoAtualizacao);
    }
}
