<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\OrdemServico;
use App\Models\OrdemServicoItem;
use App\Models\UnitecOsDevice;
use App\Models\User;
use App\Models\Vendedor;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MigratesSqliteMemory;
use Tests\TestCase;

/**
 * Garante que a API Unitec OS não finaliza/cancela OS via PUT status
 * e ignora "Em faturamento" sem a flag finalizar (compatibilidade com apps antigos).
 */
class UnitecOsStatusMutacaoTest extends TestCase
{
    use MigratesSqliteMemory;

    public function test_rejeita_status_finalizada_sem_fluxo_oficial(): void
    {
        $ctx = $this->osEmAndamento();

        $response = $this->putOs($ctx, [
            'status' => 'Finalizada',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(
            OrdemServico::SITUACAO_ANDAMENTO,
            $ctx['os']->fresh()->situacao
        );
    }

    public function test_rejeita_status_cancelada_sem_fluxo_oficial(): void
    {
        $ctx = $this->osEmAndamento();

        $response = $this->putOs($ctx, [
            'status' => 'Cancelada',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(
            OrdemServico::SITUACAO_ANDAMENTO,
            $ctx['os']->fresh()->situacao
        );
    }

    public function test_ignora_em_faturamento_sem_finalizar_e_preserva_andamento(): void
    {
        $ctx = $this->osEmAndamento();

        $response = $this->putOs($ctx, [
            'status' => 'Em faturamento',
            'servico_realizado' => 'LAUDO PARCIAL',
        ]);

        $response->assertOk();

        $os = $ctx['os']->fresh();
        $this->assertSame(OrdemServico::SITUACAO_ANDAMENTO, $os->situacao);
        $this->assertNull($os->data_termino);
        $this->assertSame('LAUDO PARCIAL', $os->laudo);
    }

    public function test_finalizar_true_encaminha_para_faturamento(): void
    {
        $ctx = $this->osEmAndamento(comServico: true);

        $response = $this->putOs($ctx, [
            'finalizar' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.status', 'Em faturamento');

        $os = $ctx['os']->fresh();
        $this->assertSame(OrdemServico::SITUACAO_ABERTA, $os->situacao);
        $this->assertNotNull($os->data_termino);
        $this->assertTrue($os->aguardandoFaturamento());
    }

    /**
     * @return array{user: User, device: UnitecOsDevice, os: OrdemServico}
     */
    private function osEmAndamento(bool $comServico = false): array
    {
        $empresa = Empresa::query()->create([
            'codigo' => (string) (Empresa::query()->count() + 1),
            'nome' => 'EMPRESA OS STATUS',
        ]);

        $vendedor = Vendedor::query()->create([
            'codigo' => (string) (Vendedor::query()->count() + 1),
            'nome' => 'TECNICO STATUS',
            'ativo' => true,
            'empresa_id' => $empresa->id,
        ]);

        $user = User::factory()->create([
            'empresa_id' => $empresa->id,
            'vendedor_id' => $vendedor->id,
        ]);

        $device = UnitecOsDevice::query()->create([
            'device_uuid' => 'device-status-'.substr(md5((string) microtime(true)), 0, 8),
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'status' => UnitecOsDevice::STATUS_APROVADO,
            'approved_at' => now(),
        ]);

        $os = OrdemServico::query()->create([
            'empresa_id' => $empresa->id,
            'numero' => (string) random_int(10000, 99999),
            'situacao' => OrdemServico::SITUACAO_ANDAMENTO,
            'atendente_id' => $vendedor->id,
            'usuario_id' => $user->id,
            'nome' => 'CLIENTE STATUS',
            'data_inicio' => now()->toDateString(),
            'hora_inicio' => '09:00:00',
        ]);

        if ($comServico) {
            OrdemServicoItem::query()->create([
                'ordem_servico_id' => $os->id,
                'tipo' => 'S',
                'funcionario_id' => $vendedor->id,
                'discriminacao' => 'SERVICO TESTE',
                'qtd' => 1,
                'preco' => 100,
                'desconto' => 0,
                'acrescimo' => 0,
                'total' => 100,
            ]);
        }

        return [
            'user' => $user,
            'device' => $device,
            'os' => $os,
        ];
    }

    /**
     * @param  array{user: User, device: UnitecOsDevice, os: OrdemServico}  $ctx
     * @param  array<string, mixed>  $payload
     */
    private function putOs(array $ctx, array $payload): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($ctx['user']);

        return $this->withHeader('X-OS-Device', $ctx['device']->device_uuid)
            ->putJson('/api/v1/unitec-os/ordens/'.$ctx['os']->id, $payload);
    }
}
