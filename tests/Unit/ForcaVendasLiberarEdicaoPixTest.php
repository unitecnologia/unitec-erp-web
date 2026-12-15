<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\ForcaVendas\PixController;
use App\Models\ErpOperacaoLog;
use App\Models\ForcaVendasOrder;
use App\Models\PixCobranca;
use App\Models\User;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\ForcaVendas\ForcaVendasEdicaoLiberadaException;
use App\Support\ForcaVendas\ForcaVendasEdicaoLockService;
use App\Support\ForcaVendas\ForcaVendasSyncService;
use App\Support\Pix\PixCobrancaService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Concerns\PreparaEdicaoFvSchema;
use Tests\TestCase;

/**
 * Pendências da reabertura de pedidos no FV: liberação do bloqueio pelo administrador
 * (com histórico e descarte da edição antiga) e preservação do Pix já pago.
 * SQLite em memória com tabelas mínimas (sem migrations).
 */
class ForcaVendasLiberarEdicaoPixTest extends TestCase
{
    use PreparaEdicaoFvSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEdicaoFvSchema();

        Schema::create('erp_operacao_logs', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('ocorrido_em')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_nome')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('operacao')->nullable();
            $table->string('origem')->nullable();
            $table->string('documento_tipo')->nullable();
            $table->unsignedBigInteger('documento_id')->nullable();
            $table->string('documento_numero')->nullable();
            $table->string('resultado')->nullable();
            $table->text('resumo')->nullable();
            $table->text('detalhes')->nullable();
            $table->timestamps();
        });

        Schema::create('pix_cobrancas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('origem')->nullable();
            $table->string('order_uuid')->nullable();
            $table->string('status')->nullable();
            $table->decimal('valor', 12, 2)->default(0);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->limparCachesEdicaoFv();

        parent::tearDown();
    }

    private function pedidoBloqueado(string $device = 'device-a', string $uuid = 'uuid-1'): ForcaVendasOrder
    {
        $order = (new ForcaVendasOrder(['uuid' => $uuid, 'empresa_id' => 1]))->forceFill([
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
            'em_edicao_fv' => true,
            'em_edicao_fv_at' => now(),
            'em_edicao_device_uuid' => $device,
        ]);
        $order->save();

        return $order->fresh();
    }

    private function usuario(bool $admin): User
    {
        $user = (new User)->forceFill(['name' => 'Fulano', 'is_admin' => $admin]);
        $user->id = 7;

        return $user;
    }

    private function pixPago(string $uuid, float $valor, string $status = PixCobranca::STATUS_PAGO): void
    {
        PixCobranca::query()->create([
            'origem' => PixCobranca::ORIGEM_PEDIDO,
            'order_uuid' => $uuid,
            'status' => $status,
            'valor' => $valor,
        ]);
    }

    public function test_administrador_libera_bloqueio_e_registra_no_historico(): void
    {
        $order = $this->pedidoBloqueado();

        $r = app(ForcaVendasEdicaoLockService::class)->liberarPeloAdmin($order, $this->usuario(true));

        $this->assertTrue($r['ok']);

        $depois = $order->fresh();
        $this->assertFalse((bool) $depois->em_edicao_fv);
        $this->assertNull($depois->em_edicao_device_uuid);
        $this->assertNull($depois->em_edicao_fv_at);

        $log = ErpOperacaoLog::query()->first();
        $this->assertNotNull($log);
        $this->assertSame('FV_EDICAO_LIBERADA_ADMIN', $log->operacao);
        $this->assertSame('monitor_fv', $log->origem);
        $this->assertSame((int) $order->id, (int) $log->documento_id);
        $this->assertSame(7, (int) $log->user_id);
        $this->assertSame('device-a', $log->detalhes['aparelho']);
    }

    public function test_usuario_comum_nao_libera_bloqueio(): void
    {
        $order = $this->pedidoBloqueado();

        $r = app(ForcaVendasEdicaoLockService::class)->liberarPeloAdmin($order, $this->usuario(false));

        $this->assertFalse($r['ok']);
        $this->assertSame('forbidden', $r['code']);
        $this->assertTrue((bool) $order->fresh()->em_edicao_fv);
        $this->assertSame(0, ErpOperacaoLog::query()->count());
    }

    public function test_pedido_livre_nao_gera_historico(): void
    {
        $order = $this->pedidoBloqueado();
        $order->forceFill(['em_edicao_fv' => false])->save();

        $r = app(ForcaVendasEdicaoLockService::class)->liberarPeloAdmin($order, $this->usuario(true));

        $this->assertFalse($r['ok']);
        $this->assertSame('livre', $r['code']);
        $this->assertSame(0, ErpOperacaoLog::query()->count());
    }

    public function test_edicao_antiga_do_aparelho_nao_e_aplicada_apos_a_liberacao(): void
    {
        $locks = app(ForcaVendasEdicaoLockService::class);
        $order = $this->pedidoBloqueado('device-a');

        // Antes da liberação o aparelho dono do bloqueio pode sincronizar.
        $locks->assertPodeAplicarReabertura($order, 'device-a');

        $locks->liberarPeloAdmin($order, $this->usuario(true));

        try {
            $locks->assertPodeAplicarReabertura($order->fresh(), 'device-a');
            $this->fail('A edição antiga não pode ser aplicada depois da liberação.');
        } catch (ForcaVendasEdicaoLiberadaException $e) {
            $this->assertSame('fv_edicao_liberada', ForcaVendasEdicaoLiberadaException::CODIGO);
        }

        // Mesmo que outro aparelho passe a editar, a edição antiga continua recusada.
        $order->fresh()->forceFill([
            'em_edicao_fv' => true,
            'em_edicao_device_uuid' => 'device-b',
        ])->save();

        $this->expectException(ForcaVendasEdicaoLiberadaException::class);
        $locks->assertPodeAplicarReabertura($order->fresh(), 'device-a');
    }

    public function test_push_da_edicao_antiga_devolve_codigo_para_o_app_descartar(): void
    {
        $locks = app(ForcaVendasEdicaoLockService::class);
        $order = $this->pedidoBloqueado('device-a');
        $locks->liberarPeloAdmin($order, $this->usuario(true));

        $user = (new User(['empresa_id' => 1]))->forceFill([]);
        $user->id = 7;

        $metodo = new ReflectionMethod(ForcaVendasSyncService::class, 'updateOrderExistente');
        $metodo->setAccessible(true);
        $resultado = $metodo->invoke(
            app(ForcaVendasSyncService::class),
            $order->fresh(),
            ['uuid' => 'uuid-1', 'reabertura' => true, 'device_uuid' => 'device-a'],
            $user,
            'device-a',
        );

        $this->assertSame('erro', $resultado['status']);
        $this->assertSame('fv_edicao_liberada', $resultado['codigo']);
        // Nada foi alterado no pedido por causa da edição recusada.
        $this->assertFalse((bool) $order->fresh()->em_edicao_fv);
    }

    public function test_total_da_reabertura_precisa_igualar_o_pix_pago(): void
    {
        $this->pixPago('uuid-1', 100.00);
        $order = $this->pedidoBloqueado();

        $metodo = new ReflectionMethod(ForcaVendasSyncService::class, 'assertTotalCompativelComPixPago');
        $metodo->setAccessible(true);
        $svc = app(ForcaVendasSyncService::class);

        // Mesmo total (e com frete somado ao total, como o app gera o Pix): passa.
        $metodo->invoke($svc, $order, 100.00, 0.0);
        $metodo->invoke($svc, $order, 90.00, 10.00);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/já pago via Pix/i');
        $metodo->invoke($svc, $order, 120.00, 0.0);
    }

    public function test_sem_pix_pago_o_total_da_reabertura_e_livre(): void
    {
        $this->pixPago('uuid-1', 100.00, PixCobranca::STATUS_PENDENTE);
        $order = $this->pedidoBloqueado();

        $metodo = new ReflectionMethod(ForcaVendasSyncService::class, 'assertTotalCompativelComPixPago');
        $metodo->setAccessible(true);
        $metodo->invoke(app(ForcaVendasSyncService::class), $order, 250.00, 0.0);

        $this->assertTrue(true);
    }

    public function test_pedido_para_reabertura_devolve_o_pix_pago_ao_app(): void
    {
        $order = $this->pedidoBloqueado();
        $order->setRelation('pedido', null);
        $order->setRelation('orcamento', null);
        $order->setRelation('venda', null);

        $svc = app(ForcaVendasSyncService::class);

        $this->assertArrayNotHasKey('pix_pago', $svc->pedidoFvParaReabertura($order)['extra']);

        $this->pixPago('uuid-1', 100.00);
        $extra = $svc->pedidoFvParaReabertura($order)['extra'];

        $this->assertTrue($extra['pix_pago']);
        $this->assertSame(100.0, $extra['pix_valor']);
        $this->assertGreaterThan(0, $extra['pix_cobranca_id']);
    }

    public function test_api_pix_nao_cria_nova_cobranca_para_pedido_ja_pago(): void
    {
        $this->pixPago('uuid-1', 100.00);

        $servico = $this->createMock(PixCobrancaService::class);
        $servico->expects($this->never())->method('criarParaPedido');

        $request = Request::create('/api/pix', 'POST', [
            'origem' => 'pedido',
            'ref' => 'uuid-1',
            'valor' => 100,
        ]);

        $resposta = (new PixController($servico))->store($request);

        $this->assertSame(422, $resposta->getStatusCode());
        $this->assertSame('pix_ja_pago', $resposta->getData(true)['code']);
    }
}
