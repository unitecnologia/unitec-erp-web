<?php

namespace Tests\Unit;

use App\Filament\Resources\ForcaVendasMonitorResource;
use App\Models\Empresa;
use App\Models\EstoqueReserva;
use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\Pedido;
use App\Models\Person;
use App\Models\Product;
use App\Models\User;
use App\Support\TikTokShop\LojaVirtualTiktokProdutosService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Shop — Etapa 3 (importação de pedidos para o Monitor de Pedidos). Schema real em SQLite :memory:,
 * credenciais fictícias e nenhuma chamada real (Http::fake).
 */
class TiktokPedidosTest extends TestCase
{
    private static ?\PDO $pdoMemoria = null;

    private const BUSCA = '/order/202309/orders/search';

    private LojaVirtual $loja;

    private Product $produtoA;

    private Product $produtoB;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private array $chamadas = [];

    /** @var list<array{orders: list<array<string, mixed>>, next?: string}> respostas da busca, uma por chamada */
    private array $fila = [];

    private bool $buscaFalha = false;

    /** @var array<string, string>|null resposta do ViaCEP (null = consulta de CEP indisponível) */
    private ?array $cepResposta = null;

    private int $cepChamadas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararSchemaSqliteMemoria();

        Cache::flush();
        config(['tiktok.pedidos_max_paginas' => 10, 'tiktok.pedidos_espera_erro_minutos' => 3]);

        $empresa = Empresa::query()->create(['nome' => 'EMPRESA TIKTOK', 'ativo' => true]);
        User::factory()->create(['empresa_id' => $empresa->id, 'ativo' => true]);

        $this->loja = $this->criarLojaConectada((int) $empresa->id);
        $this->produtoA = $this->produto('A1', 10.0, 10);
        $this->produtoB = $this->produto('B2', 5.5, 10);
        $this->vincular($this->produtoA, 'P1', 'SKU-A');
        $this->vincular($this->produtoB, 'P2', 'SKU-B');

        $this->chamadas = [];
        $this->fila = [];
        $this->buscaFalha = false;
        $this->cepChamadas = 0;
        $this->cepResposta = ['cep' => '01310-100', 'logradouro' => 'Avenida Paulista', 'bairro' => 'Bela Vista', 'localidade' => 'São Paulo', 'uf' => 'SP', 'ibge' => '3550308'];
        $this->fakeApi();
    }

    public function test_importa_pedido_elegivel_no_monitor_com_origem_loja_vinculo_e_reserva_no_deposito_da_loja(): void
    {
        $deposito = \App\Models\Estoque::query()->create(['empresa_id' => $this->loja->empresa_id, 'codigo' => '7', 'nome' => 'LOJA VIRTUAL', 'ativo' => true]);
        $this->loja->forceFill(['estoque_id' => $deposito->id])->save();
        $this->loja = $this->loja->fresh();

        // 3 unidades (a API não tem quantidade: cada linha é uma unidade) + 1 linha cancelada que não conta.
        $this->fila[] = ['orders' => [$this->pedido('5001', 'AWAITING_SHIPMENT', 1000, [
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-B', 'B2', '5.50'),
            $this->linha('SKU-B', 'B2', '5.50', 'CANCELLED'),
        ])]];

        $r = $this->servico()->importarPedidos($this->loja);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $r['data']['importados']);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '5001')->firstOrFail();
        $this->assertSame((int) $this->loja->id, (int) $fv->loja_virtual_id);
        $this->assertSame(ForcaVendasOrder::TIPO_PEDIDO, $fv->tipo);
        $this->assertSame(ForcaVendasOrder::SITUACAO_PENDENTE, $fv->situacao);
        $this->assertSame(ForcaVendasOrder::STATUS_IMPORTADO, $fv->status);
        $this->assertNull($fv->integracao_pendencia);
        $this->assertSame('tiktok_shop', $fv->payload['origem']);
        $this->assertSame('TIKTOK SHOP', mb_strtoupper((string) $fv->payload['forma_pagamento']), 'usa a forma do cadastro financeiro da integração');
        $this->assertEqualsWithDelta(25.5, (float) $fv->total, 0.001);
        $this->assertSame('TikTok Shop', ForcaVendasMonitorResource::plataformaLabel($fv));

        $pedido = Pedido::query()->findOrFail($fv->pedido_id);
        $this->assertSame('tiktok', $pedido->plataforma);
        $this->assertSame('TikTok Shop', $pedido->forma_pagamento);
        $itens = $pedido->itens()->orderBy('item')->get();
        $this->assertCount(2, $itens);
        $this->assertEqualsWithDelta(2.0, (float) $itens[0]->quantidade, 0.001);
        $this->assertSame((int) $this->produtoA->id, (int) $itens[0]->product_id);
        $this->assertEqualsWithDelta(1.0, (float) $itens[1]->quantidade, 0.001);

        $reservas = EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->orderBy('product_id')->get();
        $this->assertCount(2, $reservas);
        $this->assertSame(EstoqueReserva::STATUS_ATIVA, $reservas[0]->status);
        $this->assertSame((int) $deposito->id, (int) $reservas[0]->estoque_id, 'reserva no depósito da Loja Virtual');
        $this->assertEqualsWithDelta(2.0, (float) $reservas[0]->quantidade, 0.001);

        // Uma única requisição: a busca já traz os pedidos completos.
        $this->assertCount(1, $this->chamadas);
        $this->assertSame(self::BUSCA, $this->chamadas[0]['path']);
        $this->assertSame('update_time', $this->chamadas[0]['query']['sort_field']);
        $this->assertSame('ASC', $this->chamadas[0]['query']['sort_order']);
        $this->assertSame('100', $this->chamadas[0]['query']['page_size']);
        $this->assertSame('ROW_cipher', $this->chamadas[0]['query']['shop_cipher']);
        $this->assertIsInt($this->chamadas[0]['body']['update_time_ge']);
    }

    public function test_pedido_nao_duplica_nem_com_cursor_perdido_e_pedido_sem_mudanca_e_ignorado(): void
    {
        $pedido = $this->pedido('5002', 'AWAITING_SHIPMENT', 2000, [$this->linha('SKU-A', 'A1', '10.00')]);
        $this->fila[] = ['orders' => [$pedido]];
        $this->servico()->importarPedidos($this->loja);

        // Rodada seguinte e cursor perdido: a TikTok devolve o mesmo pedido de novo.
        $this->fila[] = ['orders' => [$pedido]];
        Cache::flush();
        $r = $this->servico()->importarPedidos($this->loja);

        $this->assertSame(0, $r['data']['novidades']);
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '5002')->count());
        $this->assertSame(1, Pedido::query()->where('plataforma', 'tiktok')->count());
        $this->assertSame(1, EstoqueReserva::query()->where('product_id', $this->produtoA->id)->count());

        // O mesmo número de pedido em outra loja é outro pedido (unicidade é por loja).
        $outra = $this->criarLojaConectada((int) $this->loja->empresa_id, '7000000000000002');
        $this->assertNotSame(
            ForcaVendasOrder::query()->where('tiktok_order_id', '5002')->value('uuid'),
            (new \ReflectionMethod(LojaVirtualTiktokProdutosService::class, 'uuidPedidoTiktok'))->invoke($this->servico(), $outra, '5002'),
        );
    }

    public function test_estados_somente_pedidos_pagos_entram_e_mudanca_de_estado_nao_recria(): void
    {
        $this->fila[] = ['orders' => [
            $this->pedido('6001', 'UNPAID', 3000, [$this->linha('SKU-A', 'A1', '10.00')]),
            $this->pedido('6002', 'CANCELLED', 3001, [$this->linha('SKU-A', 'A1', '10.00')]),
            $this->pedido('6003', 'ON_HOLD', 3002, [$this->linha('SKU-A', 'A1', '10.00')]),
            $this->pedido('6004', 'COMPLETED', 3003, [$this->linha('SKU-B', 'B2', '5.50')]),
        ]];

        $r = $this->servico()->importarPedidos($this->loja);

        $this->assertSame(2, $r['data']['importados']);
        $this->assertEqualsCanonicalizing(['6003', '6004'], ForcaVendasOrder::query()->whereNotNull('tiktok_order_id')->pluck('tiktok_order_id')->all());

        // O pedido enviado muda de estado: apenas o controle é atualizado.
        $this->fila[] = ['orders' => [$this->pedido('6003', 'IN_TRANSIT', 3100, [$this->linha('SKU-A', 'A1', '10.00')])]];
        $r = $this->servico()->importarPedidos($this->loja);

        $this->assertSame(1, $r['data']['atualizados']);
        $this->assertSame(0, $r['data']['novidades']);
        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '6003')->firstOrFail();
        $this->assertSame('IN_TRANSIT', $fv->payload['tiktok_status']);
        $this->assertSame(3100, (int) $fv->tiktok_atualizado_em);
        $this->assertSame(2, ForcaVendasOrder::query()->whereNotNull('tiktok_order_id')->count());
    }

    public function test_sincronizacao_atualiza_situacao_e_rastreio_de_pedido_faturado_sem_mudar_o_status_interno(): void
    {
        $linhas = [$this->linha('SKU-A', 'A1', '10.00')];
        $this->fila[] = ['orders' => [$this->pedido('6201', 'AWAITING_SHIPMENT', 5000, $linhas, ['packages' => [['id' => 'PK6201']]])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '6201')->firstOrFail();
        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_FATURADO])->save();

        // Depois do envio a TikTok informa transportadora e rastreio: a mesma rodada de 1 minuto atualiza tudo.
        $this->fila[] = ['orders' => [$this->pedido('6201', 'IN_TRANSIT', 5100, $linhas, [
            'packages' => [['id' => 'PK6201']], 'tracking_number' => 'BR123456789', 'shipping_provider' => 'Correios',
        ])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertSame('IN_TRANSIT', $fv->payload['tiktok_status']);
        $this->assertSame(ForcaVendasOrder::SITUACAO_FATURADO, $fv->situacao, 'o status interno da venda não muda');
        $this->assertSame('Em trânsito', ForcaVendasMonitorResource::statusTiktok($fv)['label']);
        $pacote = \App\Models\LojaVirtualTiktokPacote::query()->where('package_id', 'PK6201')->firstOrFail();
        $this->assertSame('BR123456789', $pacote->tracking_number);
        $this->assertSame('Correios', $pacote->shipping_provider);

        // Rodada seguinte sem rastreio na resposta não apaga o que já foi gravado.
        $this->fila[] = ['orders' => [$this->pedido('6201', 'DELIVERED', 5200, $linhas, ['packages' => [['id' => 'PK6201']]])]];
        $this->servico()->importarPedidos($this->loja);

        $this->assertSame('Entregue', ForcaVendasMonitorResource::statusTiktok($fv->fresh())['label']);
        $pacote = $pacote->fresh();
        $this->assertSame('BR123456789', $pacote->tracking_number);
        $this->assertSame('Correios', $pacote->shipping_provider);
    }

    public function test_item_sem_vinculo_vira_pendencia_sem_perder_o_pedido_e_se_resolve_ao_vincular(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('7001', 'AWAITING_SHIPMENT', 4000, [
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-X', 'DESCONHECIDO', '9.90'),
        ])]];

        $r = $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '7001')->firstOrFail();
        $this->assertSame(1, $r['data']['pendencias']);
        $this->assertSame(ForcaVendasOrder::PENDENCIA_SEM_VINCULO, $fv->integracao_pendencia);
        $this->assertSame(ForcaVendasOrder::STATUS_ERRO, $fv->status);
        $this->assertNull($fv->pedido_id, 'nada de pedido pela metade');
        $this->assertSame(0, EstoqueReserva::query()->count());
        $this->assertStringContainsString('DESCONHECIDO', (string) $fv->erro);
        $this->assertSame('Itens sem vínculo de SKU', $fv->pendenciaLabel());
        $this->assertSame(['Sem vínculo', 'danger'], [ForcaVendasMonitorResource::statusTiktok($fv)['label'], ForcaVendasMonitorResource::statusTiktok($fv)['color']]);
        $this->assertStringContainsString('sem vínculo', (string) $fv->bloqueioFaturamentoTiktok());

        // Rodadas seguintes sem novidade na TikTok não regravam nem pedem nada além da busca.
        $atualizado = $fv->fresh()->updated_at;
        $this->servico()->importarPedidos($this->loja);
        $this->assertEquals($atualizado, $fv->fresh()->updated_at);

        // O usuário vincula o produto: a rotina refaz o pedido sozinha, a partir do que já tem (sem nova consulta de pedido).
        $produtoX = $this->produto('X9', 9.9, 5);
        $this->vincular($produtoX, 'P9', 'SKU-X');
        $antes = count($this->chamadas);

        $r = $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertNull($fv->integracao_pendencia);
        $this->assertSame(ForcaVendasOrder::STATUS_IMPORTADO, $fv->status);
        $this->assertNotNull($fv->pedido_id);
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '7001')->count());
        $this->assertSame(2, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->count());
        $this->assertSame(1, $r['data']['importados']);
        $this->assertSame($antes + 1, count($this->chamadas), 'só a busca incremental');
    }

    public function test_falha_na_reserva_mantem_o_pedido_com_pendencia_e_resolve_depois_sem_duplicar(): void
    {
        User::query()->update(['ativo' => false]); // ninguém para registrar a reserva

        $this->fila[] = ['orders' => [$this->pedido('8001', 'AWAITING_SHIPMENT', 5000, [
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-B', 'B2', '5.50'),
        ])]];

        $r = $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8001')->firstOrFail();
        $this->assertSame(ForcaVendasOrder::PENDENCIA_RESERVA, $fv->integracao_pendencia);
        $this->assertSame(ForcaVendasOrder::STATUS_IMPORTADO, $fv->status);
        $this->assertNotNull($fv->pedido_id, 'o pedido não se perde');
        $this->assertSame(0, EstoqueReserva::query()->count(), 'nenhuma reserva pela metade');
        $this->assertSame(1, $r['data']['pendencias']);
        $this->assertSame('Reserva de estoque pendente', $fv->pendenciaLabel());
        $this->assertStringContainsString('usuário ativo', (string) $fv->pendenciaDetalhe());
        $this->assertStringContainsString('Pedido TikTok: 8001', (string) ForcaVendasMonitorResource::plataformaDetalhe($fv));
        $this->assertStringContainsString('Reserva de estoque pendente', (string) $fv->bloqueioFaturamentoTiktok());
        $this->tentarFaturar($fv, 'Reserva de estoque pendente');
        $this->assertSame(['Reserva pendente', 'danger'], $this->statusSelo($fv));
        $this->assertStringContainsString('usuário ativo', (string) ForcaVendasMonitorResource::statusTiktok($fv)['detalhe']);
        $this->assertSame('info', ForcaVendasMonitorResource::plataformaColor($fv));
        $this->assertStringNotContainsString('usuário ativo', (string) ForcaVendasMonitorResource::plataformaDetalhe($fv), 'Plataforma sem detalhe de pendência');

        // Ainda sem usuário: repete sem regravar nem duplicar.
        $atualizado = $fv->fresh()->updated_at;
        $this->servico()->importarPedidos($this->loja);
        $this->assertEquals($atualizado, $fv->fresh()->updated_at);

        // Problema resolvido: a próxima rodada reserva (local, sem consultar a TikTok de novo além da busca).
        User::query()->update(['ativo' => true]);
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertNull($fv->integracao_pendencia);
        $this->assertSame(2, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_ATIVA)->count());
        $this->assertSame(1, Pedido::query()->where('plataforma', 'tiktok')->count());
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '8001')->count());
        $this->assertNull($fv->pendenciaLabel());
        $this->assertNull($fv->bloqueioFaturamentoTiktok(), 'reserva feita: faturamento liberado');
        $this->assertSame(['Aguardando envio', 'info'], $this->statusSelo($fv), 'resolvido: situação atual da TikTok');
    }

    public function test_selo_de_status_mostra_a_situacao_atual_da_tiktok_sem_pendencia(): void
    {
        $esperado = [
            'AWAITING_SHIPMENT' => ['Aguardando envio', 'info'],
            'AWAITING_COLLECTION' => ['Aguardando coleta', 'info'],
            'PARTIALLY_SHIPPING' => ['Envio parcial', 'info'],
            'IN_TRANSIT' => ['Em trânsito', 'primary'],
            'DELIVERED' => ['Entregue', 'info'],
            'COMPLETED' => ['Concluído', 'info'],
        ];
        $n = 0;
        $pedidos = [];

        foreach (array_keys($esperado) as $estado) {
            $pedidos[] = $this->pedido('87'.(++$n), $estado, 7000 + $n, [$this->linha('SKU-A', 'A1', '10.00')]);
        }

        $this->fila[] = ['orders' => $pedidos];
        $this->servico()->importarPedidos($this->loja);

        $n = 0;

        foreach ($esperado as $estado => $selo) {
            $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '87'.(++$n))->firstOrFail();
            $this->assertSame($selo, $this->statusSelo($fv), $estado);
            $this->assertStringContainsString('Status no ERP: Pendente', (string) ForcaVendasMonitorResource::statusTiktok($fv)['detalhe']);
            $this->assertSame('TikTok Shop', ForcaVendasMonitorResource::plataformaLabel($fv));
            $this->assertSame('info', ForcaVendasMonitorResource::plataformaColor($fv));
        }

        // Prioridades: faturado/financeiro seguem o padrão do Monitor; pendência e bloqueio vêm antes do estado.
        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '871')->firstOrFail();
        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_FATURADO])->save();
        // Faturado no ERP: o selo acompanha a logística da TikTok; o status interno segue "Faturado".
        $this->assertSame(['Em expedição', 'info'], $this->statusSelo($fv));
        $this->assertSame('Faturado', $fv->fresh()->situacaoLabel());

        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_FINANCEIRO])->save();
        $this->assertSame(['Financeiro', 'warning'], $this->statusSelo($fv));

        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_PENDENTE, 'integracao_pendencia' => ForcaVendasOrder::PENDENCIA_RESERVA])->save();
        $this->assertSame(['Reserva pendente', 'danger'], $this->statusSelo($fv));

        $fv->forceFill(['integracao_pendencia' => ForcaVendasOrder::PENDENCIA_CONFERIR])->save();
        $this->assertSame(['Conferir', 'warning'], $this->statusSelo($fv));
    }

    public function test_on_hold_importa_e_reserva_mas_bloqueia_o_faturamento_ate_a_liberacao(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8101', 'ON_HOLD', 5500, [$this->linha('SKU-A', 'A1', '10.00')])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8101')->firstOrFail();
        $this->assertNotNull($fv->pedido_id);
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_ATIVA)->count());
        $this->assertTrue($fv->tiktokEmEspera());
        $this->assertSame('Em espera na TikTok: aguarde a liberação', $fv->pendenciaLabel());
        $this->assertSame('info', ForcaVendasMonitorResource::plataformaColor($fv), 'Plataforma: só a origem');
        $this->assertSame(['Em espera', 'warning'], $this->statusSelo($fv));
        $this->assertStringContainsString('Situação na TikTok: Em espera', (string) ForcaVendasMonitorResource::statusTiktok($fv)['detalhe']);
        $this->assertStringContainsString('ON_HOLD', (string) $fv->bloqueioFaturamentoTiktok());
        $this->tentarFaturar($fv, 'ON_HOLD');

        // Liberado pela plataforma: o mesmo pedido, sem duplicar, passa a poder faturar (continua manual).
        $this->fila[] = ['orders' => [$this->pedido('8101', 'AWAITING_SHIPMENT', 5600, [$this->linha('SKU-A', 'A1', '10.00')])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertFalse($fv->tiktokEmEspera());
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
        $this->assertNull($fv->pendenciaLabel());
        $this->assertSame('info', ForcaVendasMonitorResource::plataformaColor($fv));
        $this->assertSame(['Aguardando envio', 'info'], $this->statusSelo($fv), 'liberado: situação atual da TikTok');
        $this->assertStringContainsString('Aguardando envio', (string) ForcaVendasMonitorResource::statusTiktok($fv)['detalhe']);
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '8101')->count());
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->count());
        $this->assertSame(ForcaVendasOrder::SITUACAO_PENDENTE, $fv->situacao, 'nada é faturado sozinho');
    }

    public function test_politica_de_estoque_negativo_da_empresa_vale_no_agendador_sem_sessao(): void
    {
        $empresa = Empresa::query()->findOrFail($this->loja->empresa_id);
        $this->assertNull(\App\Support\Erp\ErpContext::currentEmpresaId(), 'sem sessão/usuário logado, como no agendador');

        $this->produtoA->forceFill(['estoque' => 1])->save();
        $empresa->forceFill(['param_geral_bloquear_estoque_negativo' => true])->save();

        // Parâmetro ligado: 2 unidades com 1 em estoque não reservam; o pedido fica com a pendência.
        $this->fila[] = ['orders' => [$this->pedido('8201', 'AWAITING_SHIPMENT', 5700, [
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-A', 'A1', '10.00'),
        ])]];
        $r = $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8201')->firstOrFail();
        $this->assertSame(ForcaVendasOrder::PENDENCIA_RESERVA, $fv->integracao_pendencia);
        $this->assertStringContainsString('Estoque insuficiente', (string) $fv->pendenciaDetalhe());
        $this->assertSame(0, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->count());
        $this->assertNotNull($fv->pedido_id, 'o pedido não se perde');
        $this->assertSame(1, $r['data']['pendencias']);
        $this->tentarFaturar($fv, 'Reserva de estoque pendente');

        // Entrou estoque: a rodada seguinte reserva sozinha, sem duplicar.
        $this->produtoA->forceFill(['estoque' => 5])->save();
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertNull($fv->integracao_pendencia);
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->count());
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '8201')->count());

        // Parâmetro desligado: reserva mesmo sem saldo (comportamento de sempre do ERP).
        $empresa->forceFill(['param_geral_bloquear_estoque_negativo' => false])->save();
        $this->produtoB->forceFill(['estoque' => 0])->save();
        $this->fila[] = ['orders' => [$this->pedido('8202', 'AWAITING_SHIPMENT', 5800, [$this->linha('SKU-B', 'B2', '5.50')])]];
        $this->servico()->importarPedidos($this->loja);

        $fv2 = ForcaVendasOrder::query()->where('tiktok_order_id', '8202')->firstOrFail();
        $this->assertNull($fv2->integracao_pendencia);
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv2->id)->count());
    }

    public function test_valores_consideram_descontos_cupons_e_frete_conforme_a_api(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8301', 'AWAITING_SHIPMENT', 5900, [
            $this->linha('SKU-A', 'A1', '90.00', 'AWAITING_SHIPMENT', ['original_price' => '100.00', 'seller_discount' => '10.00', 'platform_discount' => '0.00']),
            $this->linha('SKU-B', 'B2', '45.00', 'AWAITING_SHIPMENT', ['original_price' => '50.00', 'seller_discount' => '0.00', 'platform_discount' => '5.00']),
        ], ['payment' => [
            'currency' => 'BRL',
            'original_total_product_price' => '150.00',
            'seller_discount' => '10.00',
            'platform_discount' => '5.00',
            'sub_total' => '135.00',
            'original_shipping_fee' => '20.00',
            'shipping_fee_seller_discount' => '3.00',
            'shipping_fee_platform_discount' => '5.00',
            'shipping_fee' => '12.00',
            'tax' => '0.00',
            'total_amount' => '147.00',
        ]])]];

        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8301')->firstOrFail();
        $pedido = Pedido::query()->findOrFail($fv->pedido_id);

        $this->assertEqualsWithDelta(150.0, (float) $pedido->subtotal, 0.001, 'preço de tabela × quantidade');
        $this->assertEqualsWithDelta(10.0, (float) $pedido->desconto_valor, 0.001, 'só o desconto do vendedor reduz a receita');
        $this->assertEqualsWithDelta(140.0, (float) $pedido->total, 0.001, 'receita do lojista: a parte da plataforma não é descontada');
        $this->assertEqualsWithDelta(140.0, (float) $fv->total, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $pedido->itens()->sum('desconto'), 0.001, 'desconto só no cabeçalho (não desconta duas vezes)');
        $this->assertEqualsWithDelta(150.0, (float) $pedido->itens()->sum('total'), 0.001);
        $this->assertNull($fv->integracao_pendencia);
        $this->assertNull($fv->bloqueioFaturamentoTiktok());

        $v = $fv->payload['valores'];
        $this->assertEqualsWithDelta(10.0, $v['desconto_vendedor'], 0.001);
        $this->assertEqualsWithDelta(5.0, $v['desconto_plataforma'], 0.001);
        $this->assertEqualsWithDelta(12.0, $v['frete_pago'], 0.001, 'frete pago pelo comprador: só registrado');
        $this->assertEqualsWithDelta(20.0, $v['frete_original'], 0.001);
        $this->assertEqualsWithDelta(147.0, $v['total_pago_comprador'], 0.001);
        $this->assertEqualsWithDelta(5.0, $v['recebivel_plataforma'], 0.001, 'cupom financiado pela TikTok: a receber dela');
        $this->assertEqualsWithDelta(135.0, $v['pago_comprador_produtos'], 0.001, 'valor pago pelo comprador preservado');
        $this->assertEqualsWithDelta(150.0, (float) $v['original_total_api'], 0.001);
        $this->assertEqualsWithDelta(135.0, (float) $v['sub_total_api'], 0.001);

        // Valores originais da API preservados no pedido guardado.
        $api = $fv->payload['tiktok_pedido']['payment'];
        $this->assertSame('150.00', $api['original_total_product_price']);
        $this->assertSame('135.00', $api['sub_total']);
        $this->assertSame('20.00', $api['original_shipping_fee']);
        $this->assertSame('147.00', $api['total_amount']);
        $this->assertSame('90.00', $fv->payload['tiktok_pedido']['line_items'][0]['sale_price']);
        $this->assertSame('5.00', $fv->payload['tiktok_pedido']['line_items'][1]['platform_discount']);
    }

    public function test_so_desconto_da_plataforma_nao_reduz_a_receita_do_lojista(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8303', 'AWAITING_SHIPMENT', 6050, [
            $this->linha('SKU-A', 'A1', '90.00', 'AWAITING_SHIPMENT', ['original_price' => '100.00', 'seller_discount' => '0.00', 'platform_discount' => '10.00']),
        ], ['payment' => ['currency' => 'BRL', 'original_total_product_price' => '100.00', 'seller_discount' => '0.00', 'platform_discount' => '10.00', 'sub_total' => '90.00', 'shipping_fee' => '0.00', 'total_amount' => '90.00']])]];

        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8303')->firstOrFail();
        $pedido = Pedido::query()->findOrFail($fv->pedido_id);
        $this->assertEqualsWithDelta(100.0, (float) $pedido->total, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $pedido->desconto_valor, 0.001);
        $this->assertEqualsWithDelta(90.0, (float) $fv->payload['valores']['pago_comprador_produtos'], 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $fv->payload['valores']['recebivel_plataforma'], 0.001);
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
    }

    public function test_diferenca_ate_cinco_centavos_nao_bloqueia(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8304', 'AWAITING_SHIPMENT', 6060, [
            $this->linha('SKU-A', 'A1', '10.00', 'AWAITING_SHIPMENT', ['original_price' => '10.00']),
        ], ['payment' => ['currency' => 'BRL', 'original_total_product_price' => '10.00', 'sub_total' => '10.05', 'shipping_fee' => '0.00', 'total_amount' => '10.05']])]];

        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8304')->firstOrFail();
        $this->assertNull($fv->tiktokValoresDivergentes());
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
    }

    public function test_divergencia_acima_de_cinco_centavos_bloqueia_o_faturamento_mas_importa_e_reserva(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8302', 'AWAITING_SHIPMENT', 6000, [
            $this->linha('SKU-A', 'A1', '100.00'),
        ], ['payment' => ['currency' => 'BRL', 'sub_total' => '80.00', 'total_amount' => '90.00', 'shipping_fee' => '10.00']])]];

        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8302')->firstOrFail();
        $this->assertNotNull($fv->pedido_id, 'o pedido não se perde');
        $this->assertEqualsWithDelta(100.0, (float) $fv->total, 0.001, 'valor calculado pelos itens; o pago pelo comprador fica preservado');
        $this->assertEqualsWithDelta(80.0, (float) $fv->payload['valores']['pago_comprador_produtos'], 0.001);
        $this->assertNull($fv->integracao_pendencia);
        $this->assertSame('Valores divergentes: conferir antes de faturar', $fv->pendenciaLabel());
        $this->assertSame(['Valores divergentes', 'danger'], $this->statusSelo($fv));
        $this->assertSame('info', ForcaVendasMonitorResource::plataformaColor($fv));
        $this->assertStringContainsString('Divergência de valores', (string) $fv->pendenciaDetalhe());
        $this->assertStringContainsString('Divergência de valores', (string) $fv->bloqueioFaturamentoTiktok());
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->count());
        $this->tentarFaturar($fv, 'Divergência de valores');

        // A TikTok corrige/atualiza o pedido e os valores passam a fechar: o bloqueio sai sem recriar nada.
        $this->fila[] = ['orders' => [$this->pedido('8302', 'AWAITING_SHIPMENT', 6100, [
            $this->linha('SKU-A', 'A1', '100.00'),
        ], ['payment' => ['currency' => 'BRL', 'sub_total' => '100.00', 'total_amount' => '110.00', 'shipping_fee' => '10.00']])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertNull($fv->tiktokValoresDivergentes());
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
        $this->assertSame(1, ForcaVendasOrder::query()->where('tiktok_order_id', '8302')->count());
    }

    public function test_divergencia_nao_some_quando_a_reserva_pendente_e_resolvida(): void
    {
        User::query()->update(['ativo' => false]);
        $this->fila[] = ['orders' => [$this->pedido('8305', 'AWAITING_SHIPMENT', 6070, [
            $this->linha('SKU-A', 'A1', '100.00'),
        ], ['payment' => ['currency' => 'BRL', 'sub_total' => '50.00', 'shipping_fee' => '0.00', 'total_amount' => '50.00']])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8305')->firstOrFail();
        $this->assertSame(ForcaVendasOrder::PENDENCIA_RESERVA, $fv->integracao_pendencia);

        User::query()->update(['ativo' => true]);
        $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertNull($fv->integracao_pendencia);
        $this->assertStringContainsString('Divergência de valores', (string) $fv->bloqueioFaturamentoTiktok(), 'reserva resolvida não libera valores divergentes');
    }

    public function test_valores_alterados_na_tiktok_depois_da_importacao_bloqueiam_sem_reescrever_o_pedido(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('8306', 'AWAITING_SHIPMENT', 6080, [
            $this->linha('SKU-A', 'A1', '10.00'),
        ])]];
        $this->servico()->importarPedidos($this->loja);

        $this->fila[] = ['orders' => [$this->pedido('8306', 'IN_TRANSIT', 6180, [
            $this->linha('SKU-A', 'A1', '10.00', 'AWAITING_SHIPMENT', ['original_price' => '10.00', 'seller_discount' => '4.00']),
        ], ['payment' => ['currency' => 'BRL', 'original_total_product_price' => '10.00', 'seller_discount' => '4.00', 'sub_total' => '6.00', 'shipping_fee' => '0.00', 'total_amount' => '6.00']])]];
        $r = $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '8306')->firstOrFail();
        $this->assertSame(1, $r['data']['conferir']);
        $this->assertEqualsWithDelta(10.0, (float) $fv->total, 0.001, 'o pedido do ERP não foi reescrito');
        $this->assertStringContainsString('mudaram na TikTok', (string) $fv->bloqueioFaturamentoTiktok());
    }

    public function test_pedido_de_outra_origem_nunca_e_bloqueado_pelas_regras_tiktok(): void
    {
        $fv = new ForcaVendasOrder();
        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_PENDENTE, 'integracao_pendencia' => ForcaVendasOrder::PENDENCIA_RESERVA, 'payload' => ['tiktok_status' => 'ON_HOLD', 'valores' => ['divergencia' => 'x']]]);

        $this->assertNull($fv->bloqueioFaturamentoTiktok());
        $this->assertNull($fv->tiktokValoresDivergentes());
        $this->assertFalse($fv->tiktokEmEspera());
    }

    public function test_comprador_nao_se_perde_ao_refazer_pedido_sem_vinculo(): void
    {
        $cpf = '52998224725';
        $cliente = Person::query()->create(['codigo' => 'C-TT-2', 'nome_razao' => 'Joana Compradora', 'pessoa_tipo' => Person::PESSOA_FISICA, 'cpf_cnpj' => $cpf, 'is_cliente' => true, 'ativo' => true]);

        $this->fila[] = ['orders' => [$this->pedido('8401', 'AWAITING_SHIPMENT', 6100, [
            $this->linha('SKU-X', 'X9', '9.90'),
        ], ['cpf' => $cpf])]];
        $this->servico()->importarPedidos($this->loja);
        $this->assertSame(ForcaVendasOrder::PENDENCIA_SEM_VINCULO, ForcaVendasOrder::query()->where('tiktok_order_id', '8401')->value('integracao_pendencia'));

        $this->vincular($this->produto('X9', 9.9, 5), 'P9', 'SKU-X');
        $this->servico()->importarPedidos($this->loja);

        $this->assertSame((int) $cliente->id, (int) ForcaVendasOrder::query()->where('tiktok_order_id', '8401')->value('cliente_id'));
    }

    public function test_apresentacao_tiktok_so_vale_com_tiktok_order_id_preenchido(): void
    {
        $outros = [
            [],                                   // sem origem (ex.: App FV)
            ['meli_order_id' => 'ML-1'],          // Mercado Livre
            ['tiktok_order_id' => ''],            // vazio não conta
        ];

        foreach ($outros as $campos) {
            $fv = new ForcaVendasOrder();
            $fv->forceFill($campos + [
                'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
                // Mesmo com sinais de TikTok no payload/pendência, sem tiktok_order_id nada muda.
                'integracao_pendencia' => ForcaVendasOrder::PENDENCIA_RESERVA,
                'payload' => ['tiktok_status' => 'IN_TRANSIT', 'valores' => ['divergencia' => 'x']],
            ]);

            $this->assertFalse(ForcaVendasMonitorResource::isTiktokShop($fv));
            $this->assertNull(ForcaVendasMonitorResource::plataformaDetalhe($fv));
            $this->assertNotSame('TikTok Shop', ForcaVendasMonitorResource::plataformaLabel($fv));
            $this->assertSame('Pendente', $fv->situacaoLabel());
            $this->assertSame('gray', $fv->situacaoColor());
        }

        $this->assertSame('Mercado Livre', ForcaVendasMonitorResource::plataformaLabel((new ForcaVendasOrder())->forceFill(['meli_order_id' => 'ML-1'])));
    }

    public function test_filtros_do_monitor_nao_referenciam_a_coluna_tiktok_quando_ela_nao_existe(): void
    {
        $pagina = new \App\Filament\Resources\ForcaVendasMonitorResource\Pages\ListForcaVendasMonitor();
        $filtrar = new \ReflectionMethod($pagina, 'aplicarFiltroPlataforma');

        $sql = function (string $plataforma) use ($pagina, $filtrar): string {
            $pagina->plataformaFilter = $plataforma;
            $query = ForcaVendasOrder::query();
            $filtrar->invoke($pagina, $query);

            return $query->toSql();
        };

        // Sem a coluna: nenhum pedido é TikTok e a consulta nem cita a coluna.
        Cache::put('erp:fvo:tem_tiktok_order_id', 0, now()->addMinutes(10));
        $this->assertStringNotContainsString('tiktok_order_id', $sql('tiktok'));
        $this->assertStringNotContainsString('tiktok_order_id', $sql('mobile'));
        $this->assertStringContainsString('meli_order_id', $sql('mobile'), 'demais exclusões continuam iguais');

        // Com a coluna: filtros usam a coluna.
        Cache::put('erp:fvo:tem_tiktok_order_id', 1);
        $this->assertStringContainsString('tiktok_order_id', $sql('tiktok'));
        $this->assertStringContainsString('tiktok_order_id', $sql('mobile'));

        // Outras plataformas nunca a consultam.
        $this->assertStringNotContainsString('tiktok_order_id', $sql('meli'));
    }

    public function test_deteccao_da_coluna_usa_cache_e_nao_consulta_o_schema_a_cada_chamada(): void
    {
        Cache::forget('erp:fvo:tem_tiktok_order_id');
        $this->assertTrue(ForcaVendasOrder::temColunaTiktok());
        $this->assertSame(1, (int) Cache::get('erp:fvo:tem_tiktok_order_id'), 'existe: guardado');

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();

        for ($i = 0; $i < 5; $i++) {
            ForcaVendasOrder::temColunaTiktok();
        }

        $this->assertSame([], \Illuminate\Support\Facades\DB::getQueryLog(), 'nenhuma consulta ao banco nas próximas chamadas');
    }

    public function test_cancelamento_antes_do_faturamento_libera_a_reserva(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9001', 'AWAITING_SHIPMENT', 6000, [$this->linha('SKU-A', 'A1', '10.00')])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9001')->firstOrFail();
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_ATIVA)->count());

        $this->fila[] = ['orders' => [$this->pedido('9001', 'CANCELLED', 6100, [$this->linha('SKU-A', 'A1', '10.00', 'CANCELLED')])]];
        $r = $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertSame(1, $r['data']['cancelados']);
        $this->assertSame(ForcaVendasOrder::SITUACAO_CANCELADO, $fv->situacao);
        $this->assertNotNull($fv->canceled_at);
        $this->assertSame(Pedido::STATUS_CANCELADO, Pedido::query()->findOrFail($fv->pedido_id)->status);
        $this->assertSame(0, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_ATIVA)->count());
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_LIBERADA)->count());
        $this->assertNull($fv->pendenciaLabel());
        $this->assertSame(['Cancelado', 'danger'], $this->statusSelo($fv));

        // Cancelado de novo (mesma resposta): nada a fazer.
        $this->fila[] = ['orders' => [$this->pedido('9001', 'CANCELLED', 6100, [])]];
        $r = $this->servico()->importarPedidos($this->loja);
        $this->assertSame(0, $r['data']['novidades']);
    }

    public function test_cancelamento_depois_do_faturamento_so_sinaliza_para_conferencia(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9101', 'AWAITING_SHIPMENT', 7000, [$this->linha('SKU-A', 'A1', '10.00')])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9101')->firstOrFail();
        // Faturamento (manual, no Monitor): situação faturado e reserva consumida.
        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_FATURADO, 'faturado_at' => now()])->save();
        EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->update(['status' => EstoqueReserva::STATUS_CONSUMIDA]);

        $this->fila[] = ['orders' => [$this->pedido('9101', 'CANCELLED', 7100, [])]];
        $r = $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $this->assertSame(1, $r['data']['conferir']);
        $this->assertSame(ForcaVendasOrder::SITUACAO_FATURADO, $fv->situacao, 'nada é estornado');
        $this->assertSame(ForcaVendasOrder::PENDENCIA_CANCELADO_FATURADO, $fv->integracao_pendencia);
        $this->assertSame('Cancelado na plataforma após faturar: conferir', $fv->pendenciaLabel());
        $this->assertSame(1, EstoqueReserva::query()->where('forca_vendas_order_id', $fv->id)->where('status', EstoqueReserva::STATUS_CONSUMIDA)->count());
        $this->assertSame(['Cancelado na TikTok', 'danger'], $this->statusSelo($fv));
        $this->assertSame('TikTok Shop', ForcaVendasMonitorResource::plataformaLabel($fv));
    }

    public function test_cursor_so_avanca_depois_de_processar_e_falha_da_api_o_preserva(): void
    {
        $chave = 'tiktok:pedidos:cursor:'.$this->loja->id;
        $antes = now()->getTimestamp();

        // Falha da API: cursor não é criado, espera antes de tentar de novo (sem nova requisição).
        $this->buscaFalha = true;
        $r = $this->servico()->importarPedidos($this->loja);
        $this->assertFalse($r['ok']);
        $this->assertCount(1, $this->chamadas);
        $this->assertLessThan($antes - 6 * 86400, (int) Cache::get($chave), 'falha da API: cursor fica na janela inicial, não avança');

        $this->servico()->importarPedidos($this->loja);
        $this->assertCount(1, $this->chamadas, 'aguarda o intervalo de espera');
        Cache::forget('tiktok:pedidos:espera:'.$this->loja->id);

        // Primeira consulta: janela inicial (7 dias) por padrão.
        $this->buscaFalha = false;
        $this->servico()->importarPedidos($this->loja);
        $this->assertLessThan($antes - 6 * 86400, $this->chamadas[1]['body']['update_time_ge']);
        $this->assertGreaterThanOrEqual($antes, (int) Cache::get($chave), 'terminou: cursor vai até o início da rodada');

        // Rodada seguinte parte do cursor (com folga), sem repetir a janela inicial.
        $this->servico()->importarPedidos($this->loja);
        $this->assertGreaterThan($antes - 3600, $this->chamadas[2]['body']['update_time_ge']);
        $this->assertLessThanOrEqual($antes + 5, $this->chamadas[2]['body']['update_time_ge']);
    }

    public function test_paginas_truncadas_avancam_o_cursor_so_ate_o_ultimo_pedido_processado(): void
    {
        config(['tiktok.pedidos_max_paginas' => 1]);
        $agora = now()->getTimestamp();

        $this->fila[] = [
            'orders' => [$this->pedido('9301', 'AWAITING_SHIPMENT', $agora - 600, [$this->linha('SKU-A', 'A1', '10.00')])],
            'next' => 'TOKEN-2',
        ];

        $this->servico()->importarPedidos($this->loja);

        $this->assertSame($agora - 600, (int) Cache::get('tiktok:pedidos:cursor:'.$this->loja->id), 'não pula o que ficou para a próxima rodada');
        $this->assertCount(1, $this->chamadas);

        // Próxima rodada continua dali.
        $this->fila[] = ['orders' => [$this->pedido('9302', 'AWAITING_SHIPMENT', $agora - 300, [$this->linha('SKU-B', 'B2', '5.50')])]];
        $this->servico()->importarPedidos($this->loja);

        $this->assertLessThanOrEqual($agora - 600, $this->chamadas[1]['body']['update_time_ge']);
        $this->assertGreaterThan($agora - 600 - 300, $this->chamadas[1]['body']['update_time_ge']);
        $this->assertSame(2, ForcaVendasOrder::query()->whereNotNull('tiktok_order_id')->count());
    }

    public function test_comprador_reaproveita_cliente_pelo_cpf_e_nome_mascarado_vai_para_consumidor_final(): void
    {
        $cpf = '52998224725';
        $cliente = Person::query()->create(['codigo' => 'C-TT-1', 'nome_razao' => 'Maria Compradora', 'pessoa_tipo' => Person::PESSOA_FISICA, 'cpf_cnpj' => $cpf, 'is_cliente' => true, 'ativo' => true]);

        $this->fila[] = ['orders' => [
            $this->pedido('9401', 'AWAITING_SHIPMENT', 8000, [$this->linha('SKU-A', 'A1', '10.00')], ['cpf' => $cpf, 'recipient_address' => ['name' => 'M*** C***']]),
            $this->pedido('9402', 'AWAITING_SHIPMENT', 8001, [$this->linha('SKU-B', 'B2', '5.50')], ['cpf' => '11144477735', 'recipient_address' => ['name' => 'J*** S***']]),
            $this->pedido('9403', 'AWAITING_SHIPMENT', 8002, [$this->linha('SKU-B', 'B2', '5.50')], ['cpf' => '123', 'recipient_address' => ['name' => 'Fulano']]),
        ]];

        $pessoasAntes = Person::query()->count();
        $this->servico()->importarPedidos($this->loja);

        $this->assertSame((int) $cliente->id, (int) ForcaVendasOrder::query()->where('tiktok_order_id', '9401')->value('cliente_id'));

        $consumidor = Person::resolveConsumidorFinal();
        $this->assertSame((int) $consumidor->id, (int) ForcaVendasOrder::query()->where('tiktok_order_id', '9402')->value('cliente_id'), 'nome mascarado: nunca cria cadastro');
        $this->assertSame((int) $consumidor->id, (int) ForcaVendasOrder::query()->where('tiktok_order_id', '9403')->value('cliente_id'), 'CPF inválido ignorado');
        $this->assertFalse(Person::query()->where('nome_razao', 'like', '%*%')->exists());
        $this->assertLessThanOrEqual($pessoasAntes + 1, Person::query()->whereRaw('UPPER(nome_razao) != ?', ['TIKTOK SHOP'])->count(), 'no máximo o Consumidor Final (fora o cadastro financeiro da TikTok Shop)');

        // Dados pessoais de contato não são guardados no pedido.
        $guardado = json_encode(ForcaVendasOrder::query()->where('tiktok_order_id', '9401')->value('payload'));
        $this->assertStringNotContainsString('recipient_address', (string) $guardado);
        $this->assertStringNotContainsString('buyer_email', (string) $guardado);
    }

    // ------------------------------------------------------------------ comprador (CPF + cpf_name + CEP) e repasse

    public function test_comprador_e_cadastrado_pelo_cpf_com_cpf_name_e_endereco_completado_pelo_cep(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9501', 'AWAITING_SHIPMENT', 9000, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];

        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9501')->firstOrFail();
        $pessoa = Person::query()->findOrFail($fv->cliente_id);

        $this->assertSame('MARIA DA SILVA SANTOS', $pessoa->nome_razao, 'nome fiscal = cpf_name, não o nome curto do destinatário');
        $this->assertSame('52998224725', preg_replace('/\D/', '', (string) $pessoa->cpf_cnpj));
        $this->assertSame('AVENIDA PAULISTA', $pessoa->endereco);
        $this->assertSame('BELA VISTA', $pessoa->bairro);
        $this->assertSame('SÃO PAULO', $pessoa->cidade_nome);
        $this->assertSame('SP', $pessoa->uf);
        $this->assertSame('3550308', (string) $pessoa->cidade_codigo);
        $this->assertSame('01310-100', $pessoa->cep);
        $this->assertSame('S/N', $pessoa->numero, 'número só quando inequívoco');
        $this->assertTrue((bool) $pessoa->is_cliente);

        $this->assertSame((int) $pessoa->id, (int) Pedido::query()->findOrFail($fv->pedido_id)->cliente_id);
        $this->assertTrue($fv->payload['comprador_nfe']['exigida']);
        $this->assertFalse($fv->payload['comprador_nfe']['pendente']);
        $this->assertNull($fv->bloqueioFaturamentoTiktok());

        // Telefone, e-mail e endereço completo continuam fora do pedido.
        $guardado = (string) json_encode($fv->payload);
        foreach (['recipient_address', 'buyer_email', 'phone_number', 'address_line', 'Paulista'] as $proibido) {
            $this->assertStringNotContainsString($proibido, $guardado);
        }
    }

    public function test_comprador_e_atualizado_ao_sair_de_on_hold_antes_do_faturamento(): void
    {
        // ON_HOLD: a TikTok só informa o CPF (sem nome fiscal nem endereço) e ainda não exige nota.
        $this->fila[] = ['orders' => [$this->pedido('9502', 'ON_HOLD', 9100, [$this->linha('SKU-A', 'A1', '10.00')], ['cpf' => '52998224725'])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9502')->firstOrFail();
        $cf = Person::resolveConsumidorFinal();
        $this->assertSame((int) $cf->id, (int) $fv->cliente_id);
        $this->assertTrue($fv->tiktokEmEspera());

        // Liberado: chegam cpf_name, endereço e a exigência de nota.
        $this->fila[] = ['orders' => [$this->pedido('9502', 'AWAITING_SHIPMENT', 9200, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];
        $r = $this->servico()->importarPedidos($this->loja);

        $fv = $fv->fresh();
        $pessoa = Person::query()->where('cpf_cnpj', '52998224725')->firstOrFail();
        $this->assertSame(1, $r['data']['atualizados']);
        $this->assertSame((int) $pessoa->id, (int) $fv->cliente_id, 'cliente do pedido trocado do Consumidor Final para o comprador');
        $this->assertSame((int) $pessoa->id, (int) Pedido::query()->findOrFail($fv->pedido_id)->cliente_id);
        $this->assertSame((int) $pessoa->id, (int) $fv->payload['cliente_id']);
        $this->assertFalse($fv->payload['comprador_nfe']['pendente']);
        $this->assertSame('MARIA DA SILVA SANTOS', $pessoa->nome_razao);
        $this->assertSame('3550308', (string) $pessoa->cidade_codigo);
    }

    public function test_cadastro_existente_nao_e_sobrescrito_e_cep_diferente_nao_e_misturado(): void
    {
        $completo = Person::query()->create([
            'codigo' => 'C-TT-10', 'nome_razao' => 'NOME JÁ CADASTRADO', 'pessoa_tipo' => Person::PESSOA_FISICA, 'cpf_cnpj' => '52998224725',
            'is_cliente' => true, 'ativo' => true, 'cep' => '20040-020', 'endereco' => 'RUA DO CLIENTE', 'numero' => '10', 'bairro' => 'CENTRO',
            'cidade_nome' => 'RIO DE JANEIRO', 'uf' => 'RJ', 'cidade_codigo' => '3304557',
        ]);

        $this->fila[] = ['orders' => [$this->pedido('9503', 'AWAITING_SHIPMENT', 9300, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];
        $this->servico()->importarPedidos($this->loja);

        $completo->refresh();
        $this->assertSame('NOME JÁ CADASTRADO', $completo->nome_razao, 'nome fiscal da TikTok não troca o cadastro');
        $this->assertSame('RUA DO CLIENTE', $completo->endereco);
        $this->assertSame('RJ', $completo->uf);
        $this->assertSame('10', $completo->numero);
        $this->assertSame(0, $this->cepChamadas, 'cadastro completo: nem consulta o CEP');
        $this->assertSame(1, Person::query()->where('cpf_cnpj', '52998224725')->count());

        // Cadastro com campos vazios: preenche só o que falta, e só se o CEP for o mesmo (ou vazio).
        $parcial = Person::query()->create([
            'codigo' => 'C-TT-11', 'nome_razao' => 'PARCIAL', 'pessoa_tipo' => Person::PESSOA_FISICA, 'cpf_cnpj' => '11144477735',
            'is_cliente' => true, 'ativo' => true, 'endereco' => 'RUA ESCOLHIDA PELO CLIENTE',
        ]);
        $this->fila[] = ['orders' => [$this->pedido('9504', 'AWAITING_SHIPMENT', 9400, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi(['cpf' => '11144477735']))]];
        $this->servico()->importarPedidos($this->loja);

        $parcial->refresh();
        $this->assertSame('RUA ESCOLHIDA PELO CLIENTE', $parcial->endereco, 'dado válido não é sobrescrito');
        $this->assertSame('BELA VISTA', $parcial->bairro, 'campo vazio completado pelo CEP');
        $this->assertSame('3550308', (string) $parcial->cidade_codigo);
        $this->assertSame(1, $this->cepChamadas);
    }

    public function test_cep_que_contradiz_a_uf_do_pedido_nao_preenche_nada(): void
    {
        $this->cepResposta['uf'] = 'RJ'; // o pedido diz SP

        $this->fila[] = ['orders' => [$this->pedido('9505', 'AWAITING_SHIPMENT', 9500, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9505')->firstOrFail();
        $pessoa = Person::query()->findOrFail($fv->cliente_id);

        $this->assertSame('MARIA DA SILVA SANTOS', $pessoa->nome_razao);
        $this->assertEmpty($pessoa->endereco);
        $this->assertTrue($fv->payload['comprador_nfe']['pendente']);
    }

    public function test_dados_incompletos_sinalizam_no_status_bloqueiam_o_faturamento_e_somem_ao_completar_o_cadastro(): void
    {
        $this->cepResposta = null; // consulta de CEP indisponível

        $this->fila[] = ['orders' => [$this->pedido('9506', 'AWAITING_SHIPMENT', 9600, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9506')->firstOrFail();
        $this->assertTrue($fv->payload['comprador_nfe']['pendente']);
        $this->assertContains('endereço', $fv->payload['comprador_nfe']['faltando']);
        $this->assertSame(['Dados incompletos', 'warning'], $this->statusSelo($fv));
        $this->assertSame('Dados do comprador incompletos (NF-e)', $fv->pendenciaLabel());
        $this->assertStringContainsString('endereço', (string) $fv->pendenciaDetalhe());
        $this->assertNull($fv->integracao_pendencia, 'status interno e pendências existentes não mudam');
        $this->tentarFaturar($fv, 'Dados do comprador incompletos');

        // O usuário completa o cadastro: o faturamento reavalia na hora (sem esperar a rotina).
        Person::query()->findOrFail($fv->cliente_id)->forceFill([
            'cep' => '01310-100', 'endereco' => 'AVENIDA PAULISTA', 'numero' => '1000', 'bairro' => 'BELA VISTA',
            'cidade_nome' => 'SÃO PAULO', 'uf' => 'SP', 'cidade_codigo' => '3550308',
        ])->save();

        $this->prepararFaturamento($fv);
        $resultado = (new \App\Support\ForcaVendas\ForcaVendasFaturamentoService())->faturar($fv->fresh(), $fv->fresh()->pedido);

        $this->assertSame((int) $fv->cliente_id, (int) $resultado['venda']->cliente_id);
        $this->assertFalse($fv->fresh()->payload['comprador_nfe']['pendente']);
    }

    public function test_rotina_reavalia_comprador_pendente_sem_chamar_a_tiktok_nem_o_cep_a_cada_minuto(): void
    {
        $this->cepResposta = null;
        $this->fila[] = ['orders' => [$this->pedido('9507', 'AWAITING_SHIPMENT', 9700, [$this->linha('SKU-A', 'A1', '10.00')], $this->compradorApi())]];
        $this->servico()->importarPedidos($this->loja);
        $cepAntes = $this->cepChamadas;
        $this->assertGreaterThan(0, $cepAntes);

        // Rodadas seguintes: nova consulta de CEP só depois da espera.
        $this->servico()->importarPedidos($this->loja);
        $this->servico()->importarPedidos($this->loja);
        $this->assertSame($cepAntes, $this->cepChamadas);

        // Cadastro completado pelo usuário: a rotina limpa o aviso só pelo banco.
        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9507')->firstOrFail();
        Person::query()->findOrFail($fv->cliente_id)->forceFill([
            'cep' => '01310-100', 'endereco' => 'AVENIDA PAULISTA', 'numero' => '1', 'bairro' => 'BELA VISTA',
            'cidade_nome' => 'SÃO PAULO', 'uf' => 'SP', 'cidade_codigo' => '3550308',
        ])->save();
        $this->servico()->importarPedidos($this->loja);

        $this->assertFalse($fv->fresh()->payload['comprador_nfe']['pendente']);
        $this->assertSame($cepAntes, $this->cepChamadas);
    }

    public function test_sem_exigencia_de_nota_comprador_incompleto_nao_bloqueia_e_fica_no_consumidor_final(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9508', 'AWAITING_SHIPMENT', 9800, [$this->linha('SKU-A', 'A1', '10.00')], ['cpf' => '', 'need_upload_invoice' => 'NO_NEED'])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9508')->firstOrFail();
        $this->assertSame((int) Person::resolveConsumidorFinal()->id, (int) $fv->cliente_id);
        $this->assertFalse($fv->payload['comprador_nfe']['exigida']);
        $this->assertFalse($fv->payload['comprador_nfe']['pendente']);
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
        $this->assertNull($fv->tiktokDadosCompradorPendentes());
    }

    public function test_nota_exigida_com_consumidor_final_fica_pendente(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9509', 'AWAITING_SHIPMENT', 9900, [$this->linha('SKU-A', 'A1', '10.00')], ['cpf' => '', 'need_upload_invoice' => 'NEED_INVOICE'])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9509')->firstOrFail();
        $this->assertTrue($fv->payload['comprador_nfe']['pendente']);
        $this->assertStringContainsString('Dados do comprador incompletos', (string) $fv->bloqueioFaturamentoTiktok());
    }

    public function test_dados_do_comprador_nao_alteram_pedido_de_outra_origem(): void
    {
        $fv = new ForcaVendasOrder();
        $fv->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_PENDENTE, 'payload' => ['comprador_nfe' => ['pendente' => true, 'faltando' => ['CEP']]]]);

        $this->assertNull($fv->tiktokDadosCompradorPendentes());
        $this->assertNull($fv->bloqueioFaturamentoTiktok());
    }

    public function test_numero_do_endereco_so_e_aceito_quando_inequivoco(): void
    {
        $numero = static fn (array $linhas): ?string => \App\Support\TikTokShop\TiktokCompradorService::numeroDoEndereco($linhas);

        $this->assertSame('S/N', $numero(['address_line3' => 's/n']));
        $this->assertSame('S/N', $numero(['address_line2' => 'SN']));
        $this->assertSame('123', $numero(['address_line1' => 'Rua das Flores', 'address_line2' => '123']));
        $this->assertSame('45A', $numero(['address_line3' => 'nº 45a']));
        $this->assertNull($numero(['address_line1' => 'Rua das Flores 123', 'address_line2' => 'apto 4']));
        $this->assertNull($numero(['address_line1' => '12*', 'address_line2' => '']));
        $this->assertNull($numero([]));
    }

    public function test_rotina_cria_pessoa_e_forma_tiktok_shop_de_forma_idempotente_e_sem_mexer_nos_existentes(): void
    {
        $this->assertNull(\App\Models\FormaPagamento::query()->whereRaw('UPPER(descricao) = ?', ['TIKTOK SHOP'])->first());

        $this->servico()->importarPedidos($this->loja);
        $this->servico()->importarPedidos($this->loja);
        Cache::flush();
        $this->servico()->importarPedidos($this->loja);

        $formas = \App\Models\FormaPagamento::query()->whereRaw('UPPER(descricao) = ?', ['TIKTOK SHOP'])->get();
        $pessoas = Person::query()->whereRaw('UPPER(nome_razao) = ?', ['TIKTOK SHOP'])->get();
        $this->assertCount(1, $formas);
        $this->assertCount(1, $pessoas);
        $this->assertSame('contas_receber', $formas[0]->tipo_movimento);
        $this->assertFalse((bool) $formas[0]->aparece_venda, 'não aparece nas vendas/PDV');
        $this->assertFalse((bool) $formas[0]->disponivel_mobile);
        $this->assertTrue((bool) $formas[0]->ativo);
        $this->assertNull($pessoas[0]->cpf_cnpj, 'nenhum CNPJ inventado');
        $this->assertTrue((bool) $pessoas[0]->is_cliente);

        // Cadastro alterado pelo usuário não é reescrito.
        $formas[0]->forceFill(['atalho' => 'T'])->save();
        Cache::flush();
        $this->servico()->importarPedidos($this->loja);
        $this->assertSame('T', $formas[0]->fresh()->atalho);
    }

    public function test_sem_loja_tiktok_nada_e_criado_no_cadastro_financeiro(): void
    {
        $this->assertSame(0, Person::query()->whereRaw('UPPER(nome_razao) = ?', ['TIKTOK SHOP'])->count());
        $this->assertSame(0, \App\Models\FormaPagamento::query()->whereRaw('UPPER(descricao) = ?', ['TIKTOK SHOP'])->count());
    }

    public function test_faturamento_gera_contas_a_receber_em_nome_da_tiktok_shop_e_mantem_o_comprador_na_venda(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9601', 'AWAITING_SHIPMENT', 11000, [
            $this->linha('SKU-A', 'A1', '10.00', 'AWAITING_SHIPMENT', ['original_price' => '12.00', 'seller_discount' => '2.00']),
        ], $this->compradorApi() + ['payment' => ['currency' => 'BRL', 'original_total_product_price' => '12.00', 'seller_discount' => '2.00', 'sub_total' => '10.00', 'shipping_fee' => '3.00', 'total_amount' => '13.00']])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9601')->firstOrFail();
        $comprador = Person::query()->findOrFail($fv->cliente_id);
        $this->prepararFaturamento($fv);

        $resultado = (new \App\Support\ForcaVendas\ForcaVendasFaturamentoService())->faturar($fv->fresh(), $fv->fresh()->pedido);

        $venda = $resultado['venda'];
        $this->assertSame((int) $comprador->id, (int) $venda->cliente_id, 'o comprador continua na venda (e na NF-e)');

        $tiktok = Person::query()->whereRaw('UPPER(nome_razao) = ?', ['TIKTOK SHOP'])->firstOrFail();
        $contas = \App\Models\ContaReceber::query()->where('documento', 'FV-'.$fv->id)->get();
        $this->assertCount(1, $contas);
        $this->assertCount(1, $resultado['contas_receber']);
        $this->assertSame((int) $tiktok->id, (int) $contas[0]->cliente_id);
        $this->assertNotSame((int) $comprador->id, (int) $contas[0]->cliente_id);
        $this->assertSame('PEDIDO TIKTOK SHOP', $contas[0]->historico);
        $this->assertSame(\App\Models\ContaReceber::FORMA_TIKTOK, $contas[0]->forma);
        $this->assertNotSame(\App\Models\ContaReceber::FORMA_CARTEIRA, $contas[0]->forma);
        $this->assertEqualsWithDelta((float) $venda->total, (float) $contas[0]->valor, 0.001, 'valor bruto previsto = total da venda');
        $this->assertEqualsWithDelta(10.0, (float) $contas[0]->valor, 0.001, 'sem frete, taxas ou comissões inventadas');
        $this->assertSame('TikTok Shop', $contas[0]->formaLabel());
        $this->assertSame(0, \App\Models\ContaReceber::query()->where('cliente_id', $comprador->id)->count());
        $this->assertSame(ForcaVendasOrder::SITUACAO_FATURADO, $fv->fresh()->situacao);
    }

    public function test_faturamento_com_comprador_consumidor_final_sem_nota_exigida_nao_gera_titulo_para_o_consumidor_final(): void
    {
        $this->fila[] = ['orders' => [$this->pedido('9602', 'AWAITING_SHIPMENT', 11100, [$this->linha('SKU-A', 'A1', '10.00')], ['cpf' => '', 'need_upload_invoice' => 'NO_NEED'])]];
        $this->servico()->importarPedidos($this->loja);

        $fv = ForcaVendasOrder::query()->where('tiktok_order_id', '9602')->firstOrFail();
        $cf = Person::resolveConsumidorFinal();
        $this->prepararFaturamento($fv);

        $resultado = (new \App\Support\ForcaVendas\ForcaVendasFaturamentoService())->faturar($fv->fresh(), $fv->fresh()->pedido);

        $this->assertSame((int) $cf->id, (int) $resultado['venda']->cliente_id);
        $this->assertSame(0, \App\Models\ContaReceber::query()->where('cliente_id', $cf->id)->count());
        $tiktok = Person::query()->whereRaw('UPPER(nome_razao) = ?', ['TIKTOK SHOP'])->firstOrFail();
        $this->assertSame([(int) $tiktok->id], \App\Models\ContaReceber::query()->where('documento', 'FV-'.$fv->id)->pluck('cliente_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_app_sem_escopo_de_pedidos_nao_consulta_a_tiktok(): void
    {
        $this->loja->tiktok->forceFill(['granted_scopes' => ['seller.product.basic']])->save();

        $r = $this->servico()->importarPedidos($this->loja->fresh());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('seller.order.info', $r['message']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_rotina_importa_sem_produtos_vinculados_e_pedidos_vem_antes_do_estoque(): void
    {
        // Loja só com pedidos: sem vínculo algum, a importação ainda roda (e não toca produtos).
        LojaVirtualProduto::query()->toBase()->update(['externo_sku_id' => null, 'externo_produto_id' => null, 'externo_sku' => null]);

        $this->fila[] = ['orders' => []];
        $this->artisan('tiktok:sync-produtos')->assertSuccessful();

        $this->assertCount(1, $this->chamadas);
        $this->assertSame(self::BUSCA, $this->chamadas[0]['path']);

        // Com vínculo e base de envio: o pedido é importado/reservado ANTES do estoque seguir (já descontado).
        $this->vincular($this->produtoA, 'P1', 'SKU-A');
        LojaVirtualProduto::query()->where('product_id', $this->produtoA->id)->toBase()->update([
            'externo_moeda' => 'BRL', 'externo_deposito_id' => 'W1', 'sync_preco' => 10.0, 'sync_estoque' => 10, 'sync_em' => now(),
        ]);
        $inicio = now()->getTimestamp();
        Cache::put('tiktok:sync:marca:'.$this->loja->id, [
            'desde' => $inicio - 60,
            'completa_em' => $inicio,
            'config' => md5(implode('|', [(int) $this->loja->empresa_id, (int) $this->loja->price_table_id, (int) $this->loja->estoque_id, (int) $this->loja->ativo])),
            'pendentes' => [],
        ], now()->addDay());
        Cache::forget('tiktok:pedidos:cursor:'.$this->loja->id);

        $this->chamadas = [];
        $this->fila[] = ['orders' => [$this->pedido('9501', 'AWAITING_SHIPMENT', $inicio, [
            $this->linha('SKU-A', 'A1', '10.00'),
            $this->linha('SKU-A', 'A1', '10.00'),
        ])]];

        $this->artisan('tiktok:sync-produtos')->assertSuccessful();

        $this->assertSame(
            [self::BUSCA, '/product/202309/products/P1/inventory/update'],
            array_column($this->chamadas, 'path'),
            'primeiro pedidos e reservas; depois o estoque',
        );
        $this->assertSame(8, $this->chamadas[1]['body']['skus'][0]['inventory'][0]['quantity'], 'estoque já sem as 2 unidades vendidas');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Schema real só em SQLite :memory: (nunca o banco de dev). Algumas migrations antigas usam sintaxe só do MySQL
     * (ex.: UPDATE ... JOIN) e não rodam em SQLite; aqui elas são ignoradas, pois nada disso é usado nestes testes.
     */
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
                    // incompatível com SQLite: ignorada de propósito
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

    private function servico(): LojaVirtualTiktokProdutosService
    {
        return app(LojaVirtualTiktokProdutosService::class);
    }

    /**
     * @return array{0: string, 1: string} selo da coluna Status [texto, cor]
     */
    private function statusSelo(ForcaVendasOrder $fv): array
    {
        $s = ForcaVendasMonitorResource::statusTiktok($fv->fresh());

        return [$s['label'], $s['color']];
    }

    /**
     * Campos da API para um comprador liberado (CPF, cpf_name, endereço com CEP/UF e nota exigida).
     *
     * @param  array<string, mixed>  $sobre
     * @return array<string, mixed>
     */
    private function compradorApi(array $sobre = []): array
    {
        return $sobre + [
            'cpf' => '52998224725',
            'cpf_name' => 'Maria da Silva Santos',
            'need_upload_invoice' => 'NEED_INVOICE',
            'recipient_address' => [
                'name' => 'Mar',
                'phone_number' => '(+55)11*****99',
                'postal_code' => '01310-100',
                'address_line1' => 'Avenida',
                'address_line2' => 'Paulista',
                'address_line3' => 's/n',
                'address_line4' => 'bela vista',
                'district_info' => [
                    ['address_level' => 'L0', 'address_name' => 'Brasil', 'iso_code' => 'BR'],
                    ['address_level' => 'L1', 'address_name' => 'SP', 'iso_code' => 'SP'],
                    ['address_level' => 'L2', 'address_name' => 'Sao Paulo'],
                ],
            ],
        ];
    }

    /** Sessão da empresa do pedido (o faturamento recusa empresa diferente da ativa). */
    private function prepararFaturamento(ForcaVendasOrder $fv): void
    {
        session(['erp_empresa_id' => (int) $fv->empresa_id]);
        \App\Support\Erp\ErpContext::clearMemo();

        // CAIXA GERAL aberto da empresa (pré-requisito de qualquer faturamento do Monitor).
        \App\Models\CaixaLivroMovimento::query()->create([
            'empresa_id' => (int) $fv->empresa_id,
            'caixa_conta_id' => (int) \App\Models\CaixaConta::ensureCaixaGeral()->id,
            'status' => \App\Models\CaixaLivroMovimento::STATUS_ABERTO,
            'aberto_em' => now(),
            'aberto_por' => (int) User::query()->value('id'),
            'saldo_abertura' => 0,
        ]);
    }

    private function tentarFaturar(ForcaVendasOrder $fv, string $trecho): void
    {
        $fv = $fv->fresh()->load('pedido');

        try {
            (new \App\Support\ForcaVendas\ForcaVendasFaturamentoService())->faturar($fv, $fv->pedido);
            $this->fail('O faturamento deveria ser bloqueado.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($trecho, $e->getMessage());
        }

        $this->assertNull($fv->fresh()->venda_id);
        $this->assertSame(ForcaVendasOrder::SITUACAO_PENDENTE, $fv->fresh()->situacao);
    }

    private function criarLojaConectada(int $empresaId, string $shopId = '7000000000000001'): LojaVirtual
    {
        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => $empresaId, 'nome' => 'TIKTOK '.$shopId, 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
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
            'open_id' => 'OPENID-'.$shopId,
            'access_token' => 'TTP_ACCESS_1',
            'refresh_token' => 'TTP_REFRESH_1',
            'access_expira_em' => now()->addDays(7),
            'refresh_expira_em' => now()->addDays(300),
            'shop_id' => $shopId,
            'shop_region' => 'BR',
            'shops' => [['id' => $shopId, 'name' => 'Loja', 'region' => 'BR', 'code' => 'BR1', 'cipher' => 'ROW_cipher', 'seller_type' => 'LOCAL']],
            'granted_scopes' => ['seller.order.info', 'seller.product.basic', 'seller.product.write'],
        ])->save();

        return $loja->fresh();
    }

    private function produto(string $codigo, float $preco, float $estoque): Product
    {
        $p = new Product;
        $p->forceFill(['codigo' => $codigo, 'descricao' => 'PRODUTO '.$codigo, 'ativo' => true, 'preco_venda' => $preco, 'estoque' => $estoque])->save();
        LojaVirtualProduto::query()->create(['loja_virtual_id' => $this->loja->id, 'product_id' => $p->id, 'ativo' => true, 'ordem' => 0]);

        return $p;
    }

    private function vincular(Product $p, string $produtoId, string $skuId): void
    {
        LojaVirtualProduto::query()->where('loja_virtual_id', $this->loja->id)->where('product_id', $p->id)->toBase()->update([
            'externo_produto_id' => $produtoId, 'externo_sku_id' => $skuId, 'externo_sku' => $p->codigo,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function pedido(string $id, string $status, int $atualizadoEm, array $linhas, array $extra = []): array
    {
        $subTotal = array_sum(array_map(
            static fn (array $l): float => ($l['display_status'] ?? '') === 'CANCELLED' ? 0.0 : (float) $l['sale_price'],
            $linhas,
        ));

        return $extra + [
            'id' => $id,
            'status' => $status,
            'create_time' => $atualizadoEm - 100,
            'update_time' => $atualizadoEm,
            'paid_time' => $atualizadoEm - 90,
            'buyer_email' => 'x@chat.seller.tiktok.com',
            'recipient_address' => ['name' => 'D*** K***', 'phone_number' => '(+55)11***1234', 'full_address' => 'Rua Fictícia 1'],
            'payment' => ['currency' => 'BRL', 'sub_total' => number_format($subTotal, 2, '.', ''), 'total_amount' => number_format($subTotal + 5, 2, '.', ''), 'shipping_fee' => '5.00'],
            'line_items' => $linhas,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function linha(string $skuId, string $sellerSku, string $preco, string $situacao = 'AWAITING_SHIPMENT', array $extra = []): array
    {
        return $extra + [
            'id' => 'L'.random_int(1000, 999999),
            'sku_id' => $skuId,
            'seller_sku' => $sellerSku,
            'product_id' => 'PX',
            'product_name' => 'Produto '.$sellerSku,
            'sale_price' => $preco,
            'original_price' => $preco,
            'display_status' => $situacao,
        ];
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            // Consulta de CEP do ERP (ViaCEP; a AwesomeAPI de reserva também fica indisponível nos testes).
            if (str_contains($request->url(), 'viacep.com.br')) {
                $this->cepChamadas++;

                return $this->cepResposta !== null ? Http::response($this->cepResposta) : Http::response([], 500);
            }

            if (str_contains($request->url(), 'awesomeapi.com.br')) {
                return Http::response([], 500);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $caminho = (string) parse_url($request->url(), PHP_URL_PATH);

            $this->chamadas[] = [
                'method' => $request->method(),
                'path' => $caminho,
                'query' => $query,
                'body' => $request->method() === 'POST' ? (array) json_decode($request->body(), true) : [],
            ];

            if ($caminho === self::BUSCA) {
                if ($this->buscaFalha) {
                    return Http::response(['code' => 36009004, 'message' => 'Falha simulada'], 400);
                }

                $resposta = array_shift($this->fila) ?? ['orders' => []];

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => [
                    'orders' => $resposta['orders'],
                    'next_page_token' => $resposta['next'] ?? '',
                    'total_count' => count($resposta['orders']),
                ]]);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []]);
        });
    }
}
