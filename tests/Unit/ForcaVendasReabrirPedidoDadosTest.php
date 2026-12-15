<?php

namespace Tests\Unit;

use App\Models\ForcaVendasOrder;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Support\ForcaVendas\ForcaVendasFaturamentoService;
use App\Support\ForcaVendas\ForcaVendasMonitorCancelamentoService;
use App\Support\ForcaVendas\ForcaVendasSyncService;
use Tests\Concerns\PreparaEdicaoFvSchema;
use Tests\TestCase;

/**
 * Reabertura de pedido pelo App FV: dados devolvidos ao app e bloqueios do ERP
 * enquanto o pedido estiver EM EDIÇÃO NO FV (sem banco de dados).
 */
class ForcaVendasReabrirPedidoDadosTest extends TestCase
{
    use PreparaEdicaoFvSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepararEdicaoFvSchema();
    }

    protected function tearDown(): void
    {
        // Não vaza o cache estático (colunas) para os demais testes do processo.
        $this->limparCachesEdicaoFv();

        parent::tearDown();
    }

    private function pedidoComItens(array $itens): Pedido
    {
        $pedido = new Pedido(['numero' => 123, 'observacoes' => 'obs', 'desconto_valor' => 5]);
        $pedido->setRelation('itens', collect(array_map(
            static fn (array $a): PedidoItem => (new PedidoItem)->forceFill($a),
            $itens,
        )));

        return $pedido;
    }

    public function test_pedido_para_app_devolve_tabela_frete_transportadora_e_prazo_do_payload(): void
    {
        $order = new ForcaVendasOrder([
            'uuid' => 'uuid-1',
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
            'total' => 95,
            'payload' => [
                'frete' => 12.5,
                'transportadora_id' => 7,
                'transportadora_nome' => 'Rapido',
                'tabela_prazo_id' => 3,
                'tabela_prazo_dias' => '30,60',
                'condicao_pagamento' => '30/60',
                'price_table_id' => 4,
                'forma_pagamento_id' => 2,
                'percentual_desconto' => 5,
                // Campos que NÃO devem ir para o app.
                'latitude' => -1.5,
                'credito_motivo' => 'x',
                'itens' => [
                    [
                        'product_id' => 10,
                        'quantidade' => 2,
                        'preco_unitario' => 50,
                        'preco_original' => 60,
                        'desconto_unitario' => 1.5,
                        'tabela_nivel' => 'atacado',
                    ],
                ],
            ],
        ]);
        $order->setRelation('pedido', $this->pedidoComItens([
            ['product_id' => 10, 'descricao' => 'Item', 'quantidade' => 2, 'preco_unitario' => 50, 'desconto' => 3, 'price_table_id' => 4],
        ]));
        $order->setRelation('orcamento', null);
        $order->setRelation('venda', null);

        $dados = app(ForcaVendasSyncService::class)->pedidoFvParaApp($order);

        $this->assertSame('uuid-1', $dados['uuid']);
        $this->assertSame(123, (int) $dados['numero']);
        $this->assertSame(12.5, $dados['extra']['frete']);
        $this->assertSame(7, $dados['extra']['transportadora_id']);
        $this->assertSame(3, $dados['extra']['tabela_prazo_id']);
        $this->assertSame('30,60', $dados['extra']['tabela_prazo_dias']);
        $this->assertSame(4, $dados['extra']['price_table_id']);
        $this->assertSame(2, $dados['extra']['forma_pagamento_id']);
        $this->assertArrayNotHasKey('latitude', $dados['extra']);
        $this->assertArrayNotHasKey('credito_motivo', $dados['extra']);

        $item = $dados['itens'][0];
        $this->assertSame(4, $item['price_table_id']);
        $this->assertSame('atacado', $item['tabela_nivel']);
        $this->assertSame(60, $item['preco_original']);
        $this->assertSame(1.5, $item['desconto_unitario']);
        $this->assertSame(50.0, $item['preco_unitario']);
    }

    public function test_pedido_para_app_ignora_extras_do_item_alterado_no_erp(): void
    {
        $order = new ForcaVendasOrder([
            'uuid' => 'uuid-2',
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'payload' => [
                'itens' => [
                    ['product_id' => 10, 'quantidade' => 2, 'preco_unitario' => 50, 'desconto_unitario' => 1.5],
                ],
            ],
        ]);
        // Preço alterado no ERP depois do envio: o extra do payload não vale mais.
        $order->setRelation('pedido', $this->pedidoComItens([
            ['product_id' => 10, 'descricao' => 'Item', 'quantidade' => 2, 'preco_unitario' => 45, 'desconto' => 0],
        ]));
        $order->setRelation('orcamento', null);
        $order->setRelation('venda', null);

        $dados = app(ForcaVendasSyncService::class)->pedidoFvParaApp($order);

        $this->assertArrayNotHasKey('desconto_unitario', $dados['itens'][0]);
        $this->assertSame(45.0, $dados['itens'][0]['preco_unitario']);
        $this->assertSame([], $dados['extra']);
    }

    public function test_monitor_nao_cancela_nem_reabre_pedido_em_edicao_no_fv(): void
    {
        $order = new ForcaVendasOrder([
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
        ]);
        $order->forceFill(['em_edicao_fv' => true]);

        $servico = new ForcaVendasMonitorCancelamentoService;

        try {
            $servico->cancelar($order, 'motivo de teste', '1', false);
            $this->fail('Cancelar deveria ser bloqueado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EM EDIÇÃO NO FV', $e->getMessage());
        }

        try {
            $servico->reabrir($order, '1', false);
            $this->fail('Reabrir deveria ser bloqueado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EM EDIÇÃO NO FV', $e->getMessage());
        }
    }

    public function test_cancelar_pendente_e_liberar_financeiro_bloqueiam_pedido_em_edicao_no_fv(): void
    {
        $order = new ForcaVendasOrder([
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'situacao' => ForcaVendasOrder::SITUACAO_FINANCEIRO,
        ]);
        $order->forceFill(['em_edicao_fv' => true]);

        $faturamento = new ForcaVendasFaturamentoService;

        try {
            $faturamento->cancelarPendente($order);
            $this->fail('Cancelar pendente deveria ser bloqueado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EM EDIÇÃO NO FV', $e->getMessage());
        }

        try {
            $faturamento->liberarFinanceiro($order);
            $this->fail('Liberar financeiro deveria ser bloqueado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EM EDIÇÃO NO FV', $e->getMessage());
        }
    }
}
