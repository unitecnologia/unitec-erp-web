<?php

namespace Tests\Unit;

use App\Models\ForcaVendasOrder;
use App\Models\User;
use App\Models\VendasInternasOrder;
use App\Support\ForcaVendas\ForcaVendasTelaVendaService;
use App\Support\VendasInternas\VendasInternasEdicaoLockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;
use Tests\Concerns\PreparaEdicaoFvSchema;
use Tests\TestCase;

class TelaVendaTravaEdicaoTest extends TestCase
{
    use PreparaEdicaoFvSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEdicaoFvSchema();
        $this->prepararVendasInternasSchema();
    }

    public function test_dono_com_trava_valida_pode_renovar_sem_mudar_updated_at(): void
    {
        $order = $this->pedidoComTrava(userId: 7, minutosAtras: 4);
        $antes = (string) $order->updated_at;

        app(ForcaVendasTelaVendaService::class)->renovarTravasTelaVenda($order, $this->usuario(7));

        $order->refresh();
        $this->assertSame($antes, (string) $order->updated_at);
        $this->assertTrue($order->em_edicao_erp_at->greaterThan(now()->subMinute()));
    }

    public function test_trava_vencida_nao_e_renovada_nem_retomada(): void
    {
        $order = $this->pedidoComTrava(userId: 7, minutosAtras: 31);
        $marcado = $order->em_edicao_erp_at?->toDateTimeString();

        try {
            app(ForcaVendasTelaVendaService::class)->renovarTravasTelaVenda($order, $this->usuario(7));
            $this->fail('Trava vencida não pode ser renovada.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('expirou', $e->getMessage());
        }

        $order->refresh();
        $this->assertTrue((bool) $order->em_edicao_erp);
        $this->assertSame(7, (int) $order->em_edicao_erp_user_id);
        $this->assertSame($marcado, $order->em_edicao_erp_at?->toDateTimeString());
    }

    public function test_outro_operador_nao_grava_com_trava_alheia(): void
    {
        $order = $this->pedidoComTrava(userId: 7, minutosAtras: 2);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outro usuário');

        app(ForcaVendasTelaVendaService::class)->assertTravasPropriasTelaVenda($order, $this->usuario(9));
    }

    public function test_trava_vi_de_outro_operador_bloqueia_a_tela_de_vendas(): void
    {
        $order = $this->pedidoComTrava(userId: 7, minutosAtras: 2);

        VendasInternasOrder::query()->create([
            'forca_vendas_order_id' => $order->id,
            'em_edicao_erp' => true,
            'em_edicao_erp_at' => now()->subMinutes(2),
            'em_edicao_erp_user_id' => 9,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outro usuário');

        app(ForcaVendasTelaVendaService::class)->assertTravasPropriasTelaVenda($order->fresh(), $this->usuario(7));
    }

    public function test_tela_de_vendas_nao_renova_trava_a_cada_item(): void
    {
        $page = (string) file_get_contents(app_path('Filament/Pages/ForcaVendasTelaVendaPage.php'));
        $js = (string) file_get_contents(public_path('js/erp-fv-tela-venda-guard.js'));
        $service = (string) file_get_contents(app_path('Support/ForcaVendas/ForcaVendasTelaVendaService.php'));

        $this->assertStringContainsString('conferirPedidoAbertoSemRenovar', $page);
        $this->assertStringContainsString('renovarTravaPedidoEmEdicao', $page);
        $this->assertStringContainsString('assertTravasPropriasTelaVenda($order, $user)', $service);
        $this->assertStringContainsString('300000', $js);
        $this->assertStringNotContainsString(
            'assertEditavel($orderEdicao)',
            $page,
        );
    }

    private function pedidoComTrava(int $userId, int $minutosAtras): ForcaVendasOrder
    {
        $id = ForcaVendasOrder::query()->insertGetId([
            'uuid' => 'tv-trava-'.$userId.'-'.$minutosAtras,
            'empresa_id' => 1,
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
            'em_edicao_erp' => true,
            'em_edicao_erp_at' => now()->subMinutes($minutosAtras),
            'em_edicao_erp_user_id' => $userId,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        return ForcaVendasOrder::query()->findOrFail($id);
    }

    private function usuario(int $id): User
    {
        $user = new User();
        $user->id = $id;

        return $user;
    }

    private function prepararVendasInternasSchema(): void
    {
        $prop = new ReflectionProperty(VendasInternasEdicaoLockService::class, 'colunasErpOk');
        $prop->setAccessible(true);
        $prop->setValue(null, null);

        if (! Schema::hasTable('vendas_internas_orders')) {
            Schema::create('vendas_internas_orders', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('forca_vendas_order_id')->nullable();
                $table->boolean('em_edicao_vi')->default(false);
                $table->boolean('em_edicao_erp')->default(false);
                $table->timestamp('em_edicao_erp_at')->nullable();
                $table->unsignedBigInteger('em_edicao_erp_user_id')->nullable();
                $table->timestamps();
            });
        }
    }
}
