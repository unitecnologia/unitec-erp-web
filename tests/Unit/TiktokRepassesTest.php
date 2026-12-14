<?php

namespace Tests\Unit;

use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokRepasse as Repasse;
use App\Models\LojaVirtualTiktokRepasseItem as Item;
use App\Models\Person;
use App\Support\TikTokShop\TiktokRepassesService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Shop - Etapa 5.1 (consulta e armazenamento dos repasses). Schema real em SQLite :memory:, credenciais
 * ficticias, nenhuma chamada real (Http::fake). Nao ha baixa, estorno nem Livro Caixa para conferir: so leitura/gravacao
 * das duas tabelas novas.
 */
class TiktokRepassesTest extends TestCase
{
    private static ?\PDO $pdoMemoria = null;

    private const LISTA = '/finance/202309/statements';

    private LojaVirtual $loja;

    /** @var list<array{path: string, query: array<string, string>}> */
    private array $chamadas = [];

    /** @var array<string, array<string, mixed>> repasses da API por id */
    private array $statements = [];

    /** @var array<string, list<list<array<string, mixed>>>> paginas de transacoes por repasse */
    private array $paginas = [];

    private bool $falhaApi = false;

    private int $contador = 0;

    private int $hoje;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararSchemaSqliteMemoria();

        Cache::flush();
        config([
            'tiktok.repasses_intervalo_minutos' => 180,
            'tiktok.repasses_intervalo_represado_minutos' => 10,
            'tiktok.repasses_espera_erro_minutos' => 30,
            'tiktok.repasses_janela_inicial_dias' => 30,
            'tiktok.repasses_max_requisicoes' => 25,
        ]);

        $this->hoje = (int) strtotime('today 00:00:00 UTC');
        $empresa = Empresa::query()->create(['nome' => 'EMPRESA REPASSE', 'ativo' => true]);
        $this->loja = $this->criarLojaConectada((int) $empresa->id);
        $this->chamadas = [];
        $this->statements = [];
        $this->paginas = [];
        $this->falhaApi = false;
        $this->fakeApi();
    }

    public function test_sem_loja_conectada_nao_executa_nem_faz_requisicao(): void
    {
        $this->loja->tiktok->forceFill(['status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA])->save();

        $r = $this->servico()->processar($this->loja->fresh(), true);

        $this->assertTrue($r['ok']);
        $this->assertSame([], $this->chamadas);
        $this->assertSame(0, Repasse::query()->count());
    }

    public function test_sem_escopo_financeiro_nao_consulta(): void
    {
        $this->loja->tiktok->forceFill(['granted_scopes' => ['seller.order.info']])->save();

        $r = $this->servico()->processar($this->loja->fresh());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('seller.finance.info', $r['message']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_primeira_rodada_grava_repasses_transacoes_valores_e_vinculos(): void
    {
        $cr = $this->pedidoComTitulo('5001');
        $this->repasseApi('9001', $this->hoje - 2 * 86400, 'PAID', pagoEm: $this->hoje - 86400);
        $this->repasseApi('9002', $this->hoje - 86400, 'PROCESSING');
        $this->paginas['9001'] = [
            [
                $this->transacaoOrder('T1', '5001', liquido: 88.00, bruto: 100.00, taxas: -10.00, frete: -2.00, comissao: -8.00, itemFee: -2.00, descontoVendedor: -5.00),
                $this->transacaoOrder('T2', '5002', liquido: 40.00, bruto: 50.00, taxas: -6.00, frete: -4.00),
            ],
            [
                ['id' => 'T3', 'type' => 'RESERVE', 'reserve_id' => 'R1', 'reserve_amount' => '-12.30', 'associated_order_id' => '5001', 'reserve_status' => 'COLLECTED', 'estimated_release_time' => (string) ($this->hoje + 5 * 86400)],
            ],
        ];
        $this->paginas['9002'] = [[['id' => 'T4', 'type' => 'PLATFORM_PENALTY', 'adjustment_id' => 'A1', 'adjustment_amount' => '-15.00', 'settlement_amount' => '-15.00']]];

        $r = $this->servico()->processar($this->loja);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(2, Repasse::query()->count());
        $this->assertSame(4, Item::query()->count());

        $pago = Repasse::query()->where('statement_id', '9001')->firstOrFail();
        $this->assertSame('PAID', $pago->status_pagamento);
        $this->assertSame('PAY-9001', $pago->payment_id);
        $this->assertNotNull($pago->pago_em);
        $this->assertSame('128.00', (string) $pago->valor_liquido);
        $this->assertSame(3, (int) $pago->itens_total);
        $this->assertSame(3, (int) $pago->itens_gravados);
        $this->assertNotNull($pago->itens_completos_em);
        $this->assertSame('-12.30', (string) $pago->valor_reserva);
        $this->assertSame('115.70', (string) $pago->valor_a_pagar);

        $pedido = Item::query()->where('chave', 'T1')->firstOrFail();
        $this->assertSame('ORDER', $pedido->tipo);
        $this->assertSame('5001', $pedido->tiktok_order_id);
        $this->assertSame($cr->id, (int) $pedido->conta_receber_id);
        $this->assertNotNull($pedido->forca_vendas_order_id);
        $this->assertSame('100.00', (string) $pedido->valor_bruto);
        $this->assertSame('-5.00', (string) $pedido->valor_desconto);
        $this->assertSame('-10.00', (string) $pedido->valor_taxas);
        $this->assertSame('-8.00', (string) $pedido->valor_comissao);
        $this->assertSame('-2.00', (string) $pedido->valor_taxa_item);
        $this->assertSame('-2.00', (string) $pedido->valor_frete);
        $this->assertSame('88.00', (string) $pedido->valor_liquido);
        $this->assertSame(-8.0, (float) ($pedido->detalhe['taxas']['platform_commission_amount'] ?? 0));
        $this->assertFalse((bool) $pedido->ajuste_posterior);

        // pedido que nao existe no ERP: guardado, sem vinculo
        $this->assertNull(Item::query()->where('chave', 'T2')->value('conta_receber_id'));

        $reserva = Item::query()->where('chave', 'T3')->firstOrFail();
        $this->assertSame('RESERVE', $reserva->tipo);
        $this->assertSame('5001', $reserva->tiktok_order_id);
        $this->assertSame('COLLECTED', $reserva->reserva_status);
        $this->assertSame('-12.30', (string) $reserva->valor_reserva);
        $this->assertSame($cr->id, (int) $reserva->conta_receber_id);

        $ajuste = Item::query()->where('chave', 'T4')->firstOrFail();
        $this->assertSame('PLATFORM_PENALTY', $ajuste->tipo);
        $this->assertSame('-15.00', (string) $ajuste->valor_ajuste);
        $this->assertNull($ajuste->tiktok_order_id);

        // endpoints vigentes, paginacao e incremental
        $this->assertSame(self::LISTA, $this->chamadas[0]['path']);
        $this->assertSame('statement_time', $this->chamadas[0]['query']['sort_field']);
        $this->assertSame('100', $this->chamadas[0]['query']['page_size']);
        $this->assertEqualsWithDelta(time() - 30 * 86400, (int) $this->chamadas[0]['query']['statement_time_ge'], 120, 'primeira consulta: janela inicial');
        $transacoes = array_values(array_filter($this->chamadas, static fn (array $c): bool => str_contains($c['path'], 'statement_transactions')));
        $this->assertCount(3, $transacoes); // 9001 (2 paginas) + 9002 (1)
        $this->assertSame('/finance/202501/statements/9001/statement_transactions', $transacoes[0]['path']);
        $this->assertSame('order_create_time', $transacoes[0]['query']['sort_field']);
        $this->assertSame('P2', $transacoes[1]['query']['page_token']);

        // o titulo do Contas a Receber nao foi tocado
        $titulo = ContaReceber::query()->findOrFail($cr->id);
        $this->assertSame('100.00', (string) $titulo->valor);
        $this->assertSame('0.00', (string) $titulo->valor_recebido);
    }

    public function test_respeita_o_intervalo_de_3_horas(): void
    {
        $this->repasseApi('9001', $this->hoje - 86400, 'PAID');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)]];

        $this->servico()->processar($this->loja);
        $total = count($this->chamadas);
        $this->assertGreaterThan(0, $total);

        $this->servico()->processar($this->loja);
        $this->servico()->processar($this->loja);

        $this->assertCount($total, $this->chamadas, 'dentro do intervalo nao ha requisicao');
    }

    public function test_sem_pendente_e_antes_do_proximo_repasse_nao_consulta_a_lista(): void
    {
        $this->repasseApi('9001', $this->hoje, 'PAID'); // gerado hoje 00:00 UTC; o proximo so amanha
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)]];
        $this->servico()->processar($this->loja);

        $this->chamadas = [];
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $this->servico()->processar($this->loja);

        $this->assertSame([], $this->chamadas);
    }

    /** @return array<string, array{string}> */
    public static function statusPendentes(): array
    {
        return ['PROCESSING' => ['PROCESSING'], 'FAILED' => ['FAILED']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusPendentes')]
    public function test_pendente_que_vira_paid_reconsulta_as_transacoes_uma_vez_sem_duplicar(string $inicial): void
    {
        $cr = $this->pedidoComTitulo('5001');
        $this->repasseApi('9001', $this->hoje, $inicial);
        $this->paginas['9001'] = [[
            $this->transacaoOrder('T1', '5001', 80.0, 100.0, taxas: -20.0),
            $this->transacaoOrder('T2', '5002', 10.0, 10.0),
        ]];
        $this->servico()->processar($this->loja);

        $this->assertSame($inicial, Repasse::query()->firstOrFail()->status_pagamento);
        $this->assertSame(2, Item::query()->count());
        $this->assertSame('80.00', (string) Item::query()->where('chave', 'T1')->value('valor_liquido'));

        // Rodada ainda pendente: a lista e refeita, mas as transacoes NAO sao baixadas de novo.
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $this->chamadas = [];
        $this->servico()->processar($this->loja);
        $this->assertCount(1, $this->chamadas);
        $this->assertSame(self::LISTA, $this->chamadas[0]['path']);

        // Virou PAID com valores definitivos: T1 mudou, T2 saiu, T3 entrou.
        $this->statements['9001']['payment_status'] = 'PAID';
        $this->statements['9001']['payment_time'] = $this->hoje;
        $this->paginas['9001'] = [[
            $this->transacaoOrder('T1', '5001', 78.5, 100.0, taxas: -21.5),
            $this->transacaoOrder('T3', '5003', 20.0, 20.0),
        ]];
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $this->chamadas = [];
        $r = $this->servico()->processar($this->loja);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, (int) $r['data']['atualizados']);
        $this->assertSame(1, (int) $r['data']['reconferir']);
        $this->assertSame(1, (int) $r['data']['removidos']);
        $this->assertCount(2, $this->chamadas, '1 lista + 1 pagina de transacoes');
        $this->assertSame('/finance/202501/statements/9001/statement_transactions', $this->chamadas[1]['path']);

        $repasse = Repasse::query()->firstOrFail();
        $this->assertSame('PAID', $repasse->status_pagamento);
        $this->assertNotNull($repasse->itens_completos_em);
        $this->assertSame(1, Repasse::query()->count());
        $this->assertSame(2, Item::query()->count(), 'sem duplicidade; obsoleto removido');
        $this->assertSame(['T1', 'T3'], Item::query()->orderBy('chave')->pluck('chave')->all());
        $this->assertSame('78.50', (string) Item::query()->where('chave', 'T1')->value('valor_liquido'));
        $this->assertSame('-21.50', (string) Item::query()->where('chave', 'T1')->value('valor_taxas'));
        $this->assertSame($cr->id, (int) Item::query()->where('chave', 'T1')->value('conta_receber_id'));

        // Depois da confirmacao: nenhuma consulta desnecessaria, mesmo com varias rodadas.
        foreach ([1, 2] as $_) {
            Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
            $this->chamadas = [];
            $r = $this->servico()->processar($this->loja);
            $this->assertSame([], $this->chamadas);
            $this->assertSame(0, (int) $r['data']['reconferir']);
        }

        $this->assertSame(2, Item::query()->count());
    }

    public function test_reconferencia_interrompida_retoma_sem_duplicar_nem_apagar_o_que_ja_foi_visto(): void
    {
        $this->repasseApi('9001', $this->hoje, 'PROCESSING');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)], [$this->transacaoOrder('T2', '5002', 10.0, 10.0)], [$this->transacaoOrder('T3', '5003', 10.0, 10.0)]];
        $this->servico()->processar($this->loja);
        $this->assertSame(3, Item::query()->count());

        $this->statements['9001']['payment_status'] = 'PAID';
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 11.0, 11.0)], [$this->transacaoOrder('T2', '5002', 12.0, 12.0)], [$this->transacaoOrder('T3', '5003', 13.0, 13.0)]];
        config(['tiktok.repasses_max_requisicoes' => 3]); // lista + 2 paginas: a reconferencia fica pela metade
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $r = $this->servico()->processar($this->loja);

        $this->assertSame(1, (int) $r['data']['represado']);
        $this->assertNull(Repasse::query()->firstOrFail()->itens_completos_em);
        $this->assertSame(3, Item::query()->count(), 'nada apagado no meio da passada');

        config(['tiktok.repasses_max_requisicoes' => 25]);
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $r = $this->servico()->processar($this->loja);

        $this->assertNotNull(Repasse::query()->firstOrFail()->itens_completos_em);
        $this->assertSame(3, Item::query()->count());
        $this->assertSame('13.00', (string) Item::query()->where('chave', 'T3')->value('valor_liquido'));
        $this->assertSame('11.00', (string) Item::query()->where('chave', 'T1')->value('valor_liquido'));
        $this->assertSame(0, (int) $r['data']['removidos']);
    }

    public function test_rodada_sem_mudanca_nao_conta_como_atualizada(): void
    {
        $this->repasseApi('9001', $this->hoje - 86400, 'PROCESSING');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)]];
        $this->servico()->processar($this->loja);

        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $r = $this->servico()->processar($this->loja);

        $this->assertSame(0, (int) $r['data']['novidades']);
        $this->assertSame(0, (int) $r['data']['atualizados']);
        $this->assertSame(1, Repasse::query()->count());
    }

    public function test_ajuste_posterior_de_pedido_ja_liquidado_e_marcado_e_vinculado(): void
    {
        $cr = $this->pedidoComTitulo('5001');
        $this->repasseApi('9001', $this->hoje - 3 * 86400, 'PAID');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 90.0, 100.0, taxas: -10.0)]];
        $this->servico()->processar($this->loja);

        // Dias depois: reembolso (ORDER negativo), ajuste da plataforma e liberacao de reserva do mesmo pedido.
        $this->repasseApi('9002', $this->hoje - 86400, 'PAID');
        $this->paginas['9002'] = [[
            $this->transacaoOrder('T5', '5001', -30.0, 0.0, taxas: 2.0, reembolso: -40.0, descontoDevolvido: 10.0),
            ['id' => 'T6', 'type' => 'PLATFORM_COMMISSION_ADJUSTMENT', 'adjustment_id' => 'A2', 'adjustment_order_id' => '5001', 'adjustment_amount' => '-1.50', 'settlement_amount' => '-1.50'],
            ['id' => 'T7', 'type' => 'RESERVE', 'reserve_id' => 'R9', 'reserve_amount' => '5.00', 'associated_order_id' => '5001', 'reserve_status' => 'RELEASED'],
        ]];
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $this->servico()->processar($this->loja);

        $this->assertFalse((bool) Item::query()->where('chave', 'T1')->value('ajuste_posterior'));

        $reembolso = Item::query()->where('chave', 'T5')->firstOrFail();
        $this->assertTrue((bool) $reembolso->ajuste_posterior);
        $this->assertSame('-30.00', (string) $reembolso->valor_reembolso);
        $this->assertSame($cr->id, (int) $reembolso->conta_receber_id);

        $ajuste = Item::query()->where('chave', 'T6')->firstOrFail();
        $this->assertTrue((bool) $ajuste->ajuste_posterior);
        $this->assertSame('5001', $ajuste->tiktok_order_id); // pelo adjustment_order_id
        $this->assertSame($cr->id, (int) $ajuste->conta_receber_id);

        $this->assertFalse((bool) Item::query()->where('chave', 'T7')->value('ajuste_posterior'), 'liberar reserva nao e ajuste do pedido');
    }

    public function test_titulo_criado_depois_do_repasse_e_vinculado_na_rodada_seguinte(): void
    {
        $this->repasseApi('9001', $this->hoje, 'PAID');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)]];
        $this->servico()->processar($this->loja);

        $this->assertNull(Item::query()->firstOrFail()->conta_receber_id);

        $cr = $this->pedidoComTitulo('5001');
        $this->chamadas = [];
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $this->servico()->processar($this->loja);

        $this->assertSame([], $this->chamadas);
        $this->assertSame($cr->id, (int) Item::query()->firstOrFail()->conta_receber_id);
    }

    public function test_falha_da_api_espera_e_retoma_sem_duplicar(): void
    {
        $this->repasseApi('9001', $this->hoje - 86400, 'PAID');
        $this->paginas['9001'] = [[$this->transacaoOrder('T1', '5001', 10.0, 10.0)]];

        $this->falhaApi = true;
        $r = $this->servico()->processar($this->loja);
        $this->assertFalse($r['ok']);
        $this->assertSame(0, Repasse::query()->count());

        // Na espera pos-erro nao ha nova requisicao.
        $total = count($this->chamadas);
        $this->servico()->processar($this->loja);
        $this->assertCount($total, $this->chamadas);

        $this->falhaApi = false;
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $r = $this->servico()->processar($this->loja);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, Repasse::query()->count());
        $this->assertSame(1, Item::query()->count());
    }

    public function test_limite_de_requisicoes_represa_e_conclui_nas_rodadas_seguintes(): void
    {
        config(['tiktok.repasses_max_requisicoes' => 3]);
        $this->repasseApi('9001', $this->hoje - 2 * 86400, 'PAID');
        $this->paginas['9001'] = [
            [$this->transacaoOrder('T1', '5001', 10.0, 10.0)],
            [$this->transacaoOrder('T2', '5002', 10.0, 10.0)],
            [$this->transacaoOrder('T3', '5003', 10.0, 10.0)],
        ];

        $r = $this->servico()->processar($this->loja);
        $this->assertSame(1, (int) $r['data']['represado']);
        $this->assertNull(Repasse::query()->firstOrFail()->itens_completos_em);

        // Rodada represada volta em 10 min (nao em 3 h): simulamos a passagem do tempo.
        Cache::forget('tiktok:repasses:gate:'.$this->loja->id);
        $r = $this->servico()->processar($this->loja);

        $this->assertSame(0, (int) $r['data']['represado']);
        $this->assertNotNull(Repasse::query()->firstOrFail()->itens_completos_em);
        $this->assertSame(3, Item::query()->count(), 'retoma da pagina seguinte, sem duplicar');
    }

    // ---------------------------------------------------------------- helpers

    private function servico(): TiktokRepassesService
    {
        return app(TiktokRepassesService::class);
    }

    private function repasseApi(string $id, int $tempo, string $status, ?int $pagoEm = null): void
    {
        $this->statements[$id] = [
            'id' => $id,
            'statement_time' => $tempo,
            'currency' => 'BRL',
            'settlement_amount' => $id === '9001' ? '128.00' : '-15.00',
            'revenue_amount' => '150.00',
            'fee_amount' => '-16.00',
            'shipping_cost_amount' => '-6.00',
            'adjustment_amount' => '0',
            'payment_status' => $status,
            'payment_id' => 'PAY-'.$id,
            'payment_time' => $pagoEm ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    private function transacaoOrder(string $id, string $pedido, float $liquido, float $bruto, float $taxas = 0.0, float $frete = 0.0, float $comissao = 0.0, float $itemFee = 0.0, float $descontoVendedor = 0.0, float $reembolso = 0.0, float $descontoDevolvido = 0.0): array
    {
        return [
            'id' => $id,
            'type' => 'ORDER',
            'order_id' => $pedido,
            'order_create_time' => $this->hoje - 5 * 86400,
            'settlement_amount' => number_format($liquido, 2, '.', ''),
            'revenue_amount' => number_format($bruto + $descontoVendedor, 2, '.', ''),
            'revenue_breakdown' => [
                'subtotal_before_discount_amount' => number_format($bruto, 2, '.', ''),
                'seller_discount_amount' => number_format($descontoVendedor, 2, '.', ''),
                'refund_subtotal_before_discount_amount' => number_format($reembolso, 2, '.', ''),
                'seller_discount_refund_amount' => number_format($descontoDevolvido, 2, '.', ''),
            ],
            'shipping_cost_amount' => number_format($frete, 2, '.', ''),
            'shipping_cost_breakdown' => ['actual_shipping_fee_amount' => number_format($frete, 2, '.', ''), 'supplementary_component' => ['fbm_shipping_cost_amount' => '0']],
            'fee_tax_amount' => number_format($taxas, 2, '.', ''),
            'fee_tax_breakdown' => [
                'fee' => [
                    'platform_commission_amount' => number_format($comissao, 2, '.', ''),
                    'fee_per_item_sold_amount' => number_format($itemFee, 2, '.', ''),
                    'referral_fee_amount' => '0',
                ],
                'tax' => ['iva_amount' => '0'],
            ],
        ];
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            $url = parse_url($request->url());
            $path = (string) ($url['path'] ?? '');
            parse_str((string) ($url['query'] ?? ''), $query);

            $this->chamadas[] = ['path' => $path, 'query' => $query];

            if ($this->falhaApi) {
                return Http::response(['code' => 36009002, 'message' => 'instabilidade', 'data' => []], 200);
            }

            if ($path === self::LISTA) {
                $ge = (int) ($query['statement_time_ge'] ?? 0);
                $lista = array_values(array_filter($this->statements, static fn (array $s): bool => (int) $s['statement_time'] >= $ge));
                usort($lista, static fn (array $a, array $b): int => $a['statement_time'] <=> $b['statement_time']);

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['statements' => $lista, 'next_page_token' => '']], 200);
            }

            if (preg_match('#^/finance/202501/statements/([^/]+)/statement_transactions$#', $path, $m)) {
                $paginas = $this->paginas[$m[1]] ?? [[]];
                $indice = isset($query['page_token']) ? ((int) substr((string) $query['page_token'], 1)) - 1 : 0;
                $total = array_sum(array_map('count', $paginas));
                $proxima = $indice + 1 < count($paginas) ? 'P'.($indice + 2) : '';

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => [
                    'id' => $m[1],
                    'currency' => 'BRL',
                    'payable_amount' => '115.70',
                    'total_reserve_amount' => '-12.30',
                    'total_count' => $total,
                    'transactions' => $paginas[$indice] ?? [],
                    'next_page_token' => $proxima,
                ]], 200);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []], 200);
        });
    }

    private function pedidoComTitulo(string $tiktokId): ContaReceber
    {
        $this->contador++;
        $cliente = Person::query()->create(['codigo' => 'C-REP-'.$this->contador, 'nome_razao' => 'Cliente '.$this->contador, 'pessoa_tipo' => Person::PESSOA_FISICA, 'is_cliente' => true, 'ativo' => true]);
        $vendaId = (int) DB::table('vendas')->insertGetId([
            'numero' => 'R'.str_pad((string) $this->contador, 6, '0', STR_PAD_LEFT), 'data' => now()->toDateString(), 'cliente_id' => $cliente->id,
            'status' => 'fechado', 'tipo' => 'pedido', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $fv = new ForcaVendasOrder;
        $fv->forceFill([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'empresa_id' => $this->loja->empresa_id,
            'loja_virtual_id' => $this->loja->id,
            'tiktok_order_id' => $tiktokId,
            'venda_id' => $vendaId,
            'situacao' => ForcaVendasOrder::SITUACAO_FATURADO,
            'status' => 'importado',
            'tipo' => 'pedido',
            'total' => 100,
            'payload' => [],
        ])->save();

        return ContaReceber::query()->create([
            'empresa_id' => $this->loja->empresa_id,
            'numero' => 'REP'.$this->contador,
            'documento' => 'FV-'.$fv->id,
            'forma' => ContaReceber::FORMA_TIKTOK,
            'emissao' => now()->toDateString(),
            'historico' => 'PEDIDO TIKTOK SHOP',
            'cliente_id' => (int) $cliente->id,
            'valor' => 100.00,
            'vencimento' => now()->toDateString(),
        ]);
    }

    private function criarLojaConectada(int $empresaId): LojaVirtual
    {
        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => $empresaId, 'nome' => 'TIKTOK REPASSES', 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
        $loja->plataforma = LojaVirtual::PLATAFORMA_TIKTOK_SHOP;
        $loja->credencial = str_repeat('x', 48);
        $loja->save();

        $vinculo = new LojaVirtualTiktok;
        $vinculo->forceFill([
            'loja_virtual_id' => $loja->id,
            'status' => LojaVirtualTiktok::STATUS_CONECTADA,
            'app_key' => 'APPKEY1',
            'app_secret' => 'SEGREDO-FICTICIO-DO-APP',
            'service_id' => 'SVC123',
            'open_id' => 'OPENID-1',
            'access_token' => 'TTP_ACCESS_1',
            'refresh_token' => 'TTP_REFRESH_1',
            'access_expira_em' => now()->addDays(7),
            'refresh_expira_em' => now()->addDays(300),
            'shop_id' => '7000000000000001',
            'shop_region' => 'BR',
            'shops' => [['id' => '7000000000000001', 'name' => 'Loja', 'region' => 'BR', 'code' => 'BR1', 'cipher' => 'ROW_cipher', 'seller_type' => 'LOCAL']],
            'granted_scopes' => ['seller.order.info', 'seller.finance.info', 'seller.fulfillment.basic'],
        ])->save();

        return $loja->fresh();
    }

    /** Schema real so em SQLite :memory: (nunca o banco de dev). Migrations incompativeis com SQLite sao ignoradas. */
    private function prepararSchemaSqliteMemoria(): void
    {
        \Tests\Support\ForbidDestructiveDatabaseReset::assertSqliteMemoryOrFail();

        $conexao = $this->app->make('db')->connection();

        if (! self::$pdoMemoria instanceof \PDO) {
            $migrator = $this->app->make('migrator');
            $resolver = new \ReflectionMethod($migrator, 'resolvePath');
            $arquivos = glob(database_path('migrations/*.php')) ?: [];
            sort($arquivos);

            foreach ($arquivos as $arquivo) {
                try {
                    $resolver->invoke($migrator, $arquivo)->up();
                } catch (\Throwable) {
                    // incompativel com SQLite: ignorada de proposito
                }
            }

            self::$pdoMemoria = $conexao->getPdo();
        } else {
            $conexao->setPdo(self::$pdoMemoria);
        }

        $conexao->getPdo()->sqliteCreateFunction('LPAD', static fn (?string $s, int $n, string $p): string => str_pad((string) $s, $n, $p, STR_PAD_LEFT), 3);

        $conexao->beginTransaction();
        $this->beforeApplicationDestroyed(function () use ($conexao): void {
            if ($conexao->transactionLevel() > 0) {
                $conexao->rollBack();
            }
        });
    }
}
