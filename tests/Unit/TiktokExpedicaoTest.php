<?php

namespace Tests\Unit;

use App\Filament\Resources\ForcaVendasMonitorResource;
use App\Models\Empresa;
use App\Models\Entrega;
use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokNfeEnvio as Envio;
use App\Models\LojaVirtualTiktokPacote;
use App\Models\Person;
use App\Support\TikTokShop\TiktokExpedicaoService;
use App\Support\TikTokShop\TiktokNfeEnvioService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Shop — Etapa 4.2 (operações logísticas no Controle de Expedição existente). SQLite :memory:, credenciais
 * fictícias, nenhuma chamada real (Http::fake).
 */
class TiktokExpedicaoTest extends TestCase
{
    private static ?\PDO $pdoMemoria = null;

    private const PEDIDOS = '/order/202309/orders';

    private LojaVirtual $loja;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private array $chamadas = [];

    /** @var array<string, array<string, mixed>> */
    private array $pedidosApi = [];

    /** @var array<string, mixed>|null */
    private ?array $envioResposta = null;

    /** @var array<string, mixed>|null */
    private ?array $docResposta = null;

    private ?array $rastreioResposta = null;

    private string $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF";

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararSchemaSqliteMemoria();
        Cache::flush();

        $empresa = Empresa::query()->create(['nome' => 'EMPRESA EXP', 'ativo' => true]);
        $this->loja = $this->criarLojaConectada((int) $empresa->id);
        $this->chamadas = [];
        $this->pedidosApi = [];
        $this->envioResposta = null;
        $this->docResposta = null;
        $this->rastreioResposta = null;
        $this->fakeApi();
    }

    public function test_identifica_so_as_entregas_de_pedido_tiktok_e_traz_nfe_pacote_e_rastreio(): void
    {
        $tt = $this->entregaTiktok('1001', 'INVOICE_UPLOADED');
        $normal = $this->entregaNormal();
        LojaVirtualTiktokPacote::query()->create([
            'loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '1001', 'package_id' => 'PK1',
            'shipping_provider' => 'Correios', 'tracking_number' => 'BR123',
        ]);

        $ctx = $this->servico()->contextos([$tt, $normal]);

        $this->assertSame([(int) $tt->id], array_keys($ctx));
        $this->assertTrue($ctx[(int) $tt->id]['nfe']['liberada']);
        $this->assertSame('Correios', $ctx[(int) $tt->id]['transportadora']);
        $this->assertSame('BR123', $ctx[(int) $tt->id]['rastreio']);
        $this->assertSame([], $this->chamadas, 'identificação só no banco');
        $this->assertSame([], $this->servico()->contextos([$normal]), 'venda normal nunca é TikTok');
    }

    public function test_expedicao_so_e_liberada_com_nfe_aceita_e_vendas_normais_passam_direto(): void
    {
        $this->assertNull($this->servico()->bloqueioDeExpedicao($this->entregaNormal()));

        $semNfe = $this->entregaTiktok('2001', 'NEED_INVOICE');
        $this->assertStringContainsString('NF-e', (string) $this->servico()->bloqueioDeExpedicao($semNfe));

        $aceita = $this->entregaTiktok('2002', 'NEED_INVOICE');
        $this->envio($aceita, '2002', Envio::ACEITO);
        $this->assertNull($this->servico()->bloqueioDeExpedicao($aceita));

        $naoExige = $this->entregaTiktok('2003', 'NO_NEED');
        $this->assertNull($this->servico()->bloqueioDeExpedicao($naoExige));

        $rejeitada = $this->entregaTiktok('2004', 'NEED_INVOICE');
        $this->envio($rejeitada, '2004', Envio::REJEITADO);
        $this->assertStringContainsString('rejeitada', (string) $this->servico()->bloqueioDeExpedicao($rejeitada));
        $this->assertSame([], $this->chamadas, 'sem envio em andamento não consulta a TikTok');
    }

    public function test_nfe_enviada_e_conferida_na_tiktok_antes_de_decidir(): void
    {
        $e = $this->entregaTiktok('2101', 'NEED_INVOICE');
        $envio = $this->envio($e, '2101', Envio::ENVIADO);
        $this->pedidoApi('2101', 'AWAITING_SHIPMENT', 'INVOICE_UPLOADED', 'PK-2101');

        $this->assertNull($this->servico()->bloqueioDeExpedicao($e));
        $this->assertSame(Envio::ACEITO, $envio->fresh()->status);
        $this->assertCount(1, $this->chamadas);
    }

    public function test_solicitar_envio_exige_nfe_aceita_e_nao_chama_ship_sem_ela(): void
    {
        $e = $this->entregaTiktok('3001', 'NEED_INVOICE');
        $this->pedidoApi('3001', 'AWAITING_SHIPMENT', 'NEED_INVOICE', 'PK-3001');

        $r = $this->servico()->solicitarEnvio($e, 'PICKUP');

        $this->assertFalse($r['ok']);
        $this->assertSame([], $this->ships());
    }

    public function test_solicitar_envio_chama_ship_uma_vez_e_registra_coleta(): void
    {
        $e = $this->entregaTiktok('3101', 'INVOICE_UPLOADED');
        $this->pedidoApi('3101', 'AWAITING_SHIPMENT', 'INVOICE_UPLOADED', 'PK-3101');

        $r = $this->servico()->solicitarEnvio($e, 'PICKUP');

        $this->assertTrue($r['ok'], $r['message']);
        $ships = $this->ships();
        $this->assertCount(1, $ships);
        $this->assertSame('/fulfillment/202309/packages/PK-3101/ship', $ships[0]['path']);
        $this->assertSame(['handover_method' => 'PICKUP'], $ships[0]['body']);
        $pacote = LojaVirtualTiktokPacote::query()->where('package_id', 'PK-3101')->firstOrFail();
        $this->assertSame('PICKUP', $pacote->handover_method);
        $this->assertNotNull($pacote->envio_solicitado_em);

        // Segunda tentativa: nunca duplica.
        $r2 = $this->servico()->solicitarEnvio($e->fresh(), 'PICKUP');
        $this->assertFalse($r2['ok']);
        $this->assertCount(1, $this->ships());
    }

    public function test_pedido_que_a_tiktok_ja_registra_como_enviado_nao_chama_ship(): void
    {
        $e = $this->entregaTiktok('3201', 'INVOICE_UPLOADED');
        $this->pedidoApi('3201', 'AWAITING_COLLECTION', 'INVOICE_UPLOADED', 'PK-3201');

        $r = $this->servico()->solicitarEnvio($e, 'DROP_OFF');

        $this->assertTrue($r['ok']);
        $this->assertSame([], $this->ships());
        $this->assertNotNull(LojaVirtualTiktokPacote::query()->where('package_id', 'PK-3201')->firstOrFail()->envio_solicitado_em);
    }

    public function test_recusa_da_tiktok_no_ship_e_pedido_com_varios_pacotes(): void
    {
        $e = $this->entregaTiktok('3301', 'INVOICE_UPLOADED');
        $this->pedidoApi('3301', 'AWAITING_SHIPMENT', 'INVOICE_UPLOADED', 'PK-3301');
        $this->envioResposta = ['code' => 21004006, 'message' => 'invoice not uploaded', 'data' => []];

        $r = $this->servico()->solicitarEnvio($e, 'PICKUP');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('NF-e', $r['message']);
        $this->assertNull(LojaVirtualTiktokPacote::query()->where('package_id', 'PK-3301')->firstOrFail()->envio_solicitado_em);

        $m = $this->entregaTiktok('3302', 'INVOICE_UPLOADED');
        $this->pedidoApi('3302', 'AWAITING_SHIPMENT', 'INVOICE_UPLOADED', 'PK-A');
        $this->pedidosApi['3302']['packages'][] = ['id' => 'PK-B'];
        $this->envioResposta = null;
        $r2 = $this->servico()->solicitarEnvio($m, 'PICKUP');
        $this->assertFalse($r2['ok']);
        $this->assertStringContainsString('2 pacotes', $r2['message']);
    }

    public function test_metodo_invalido_e_pedido_de_outra_origem_nao_chamam_a_tiktok(): void
    {
        $this->assertFalse($this->servico()->solicitarEnvio($this->entregaNormal(), 'PICKUP')['ok']);
        $this->assertFalse($this->servico()->solicitarEnvio($this->entregaTiktok('3401', 'INVOICE_UPLOADED'), 'XYZ')['ok']);
        $this->assertFalse($this->servico()->etiqueta($this->entregaNormal(), 1)['ok']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_etiqueta_oficial_vem_em_pdf_so_para_quem_pediu_e_marca_impressao(): void
    {
        $e = $this->entregaTiktok('4001', 'INVOICE_UPLOADED');
        LojaVirtualTiktokPacote::query()->create(['loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '4001', 'package_id' => 'PK-4001']);
        $this->docResposta = ['code' => 0, 'message' => 'Success', 'data' => ['doc_url' => 'https://cdn.exemplo.test/etiqueta.pdf', 'tracking_number' => 'BR999']];

        $r = $this->servico()->etiqueta($e, 7);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame($this->pdf, TiktokExpedicaoService::etiquetaPdf($r['token'], 7));
        $this->assertNull(TiktokExpedicaoService::etiquetaPdf($r['token'], 8), 'outro usuário não vê a etiqueta');
        $pacote = LojaVirtualTiktokPacote::query()->where('package_id', 'PK-4001')->firstOrFail();
        $this->assertNotNull($pacote->etiqueta_impressa_em);
        $this->assertSame('BR999', $pacote->tracking_number);
        $doc = collect($this->chamadas)->firstWhere('path', '/fulfillment/202309/packages/PK-4001/shipping_documents');
        $this->assertSame('SHIPPING_LABEL', $doc['query']['document_type']);
        $this->assertSame('PDF', $doc['query']['document_format']);
    }

    public function test_etiqueta_antes_do_envio_e_arquivo_invalido_dao_erro_claro(): void
    {
        $e = $this->entregaTiktok('4101', 'INVOICE_UPLOADED');
        LojaVirtualTiktokPacote::query()->create(['loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '4101', 'package_id' => 'PK-4101']);

        $this->docResposta = ['code' => 21042104, 'message' => 'not shipped', 'data' => []];
        $r = $this->servico()->etiqueta($e, 1);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('solicitar o envio', $r['message']);

        $this->docResposta = ['code' => 0, 'message' => 'Success', 'data' => ['doc_url' => 'http://inseguro.test/x.pdf']];
        $this->assertFalse($this->servico()->etiqueta($e, 1)['ok'], 'só https');

        $this->docResposta = ['code' => 0, 'message' => 'Success', 'data' => ['doc_url' => 'https://cdn.exemplo.test/etiqueta.pdf']];
        $this->pdf = '<html>nao e pdf</html>';
        $this->assertFalse($this->servico()->etiqueta($e, 1)['ok']);
        $this->assertNull(LojaVirtualTiktokPacote::query()->where('package_id', 'PK-4101')->firstOrFail()->etiqueta_impressa_em);
    }

    public function test_atualizar_traz_rastreio_e_transportadora_em_uma_consulta_por_loja(): void
    {
        $a = $this->entregaTiktok('5001', 'INVOICE_UPLOADED');
        $b = $this->entregaTiktok('5002', 'INVOICE_UPLOADED');
        $this->pedidoApi('5001', 'AWAITING_COLLECTION', 'INVOICE_UPLOADED', 'PK-5001');
        $this->pedidoApi('5002', 'IN_TRANSIT', 'INVOICE_UPLOADED', 'PK-5002');
        $this->pedidosApi['5001']['tracking_number'] = 'BR-A';
        $this->pedidosApi['5002']['shipping_provider'] = 'Jadlog';

        $r = $this->servico()->atualizar([$a, $b, $this->entregaNormal()]);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertCount(1, $this->chamadas, 'uma consulta para todos');
        $this->assertSame('BR-A', LojaVirtualTiktokPacote::query()->where('package_id', 'PK-5001')->firstOrFail()->tracking_number);
        $this->assertSame('Jadlog', LojaVirtualTiktokPacote::query()->where('package_id', 'PK-5002')->firstOrFail()->shipping_provider);
    }

    public function test_reenvio_da_nfe_parte_do_controle_e_so_vale_para_erro_ou_rejeitada(): void
    {
        $e = $this->entregaTiktok('6001', 'NEED_INVOICE');
        $this->envio($e, '6001', Envio::ACEITO);
        $this->assertFalse($this->servico()->reenviarNfe($e)['ok']);
        $this->assertFalse($this->servico()->reenviarNfe($this->entregaNormal())['ok']);
    }

    public function test_coluna_status_do_monitor_acompanha_expedicao_coleta_transito_entrega_e_conclusao(): void
    {
        $cenarios = [
            ['AWAITING_SHIPMENT', 'Em expedição'],
            ['AWAITING_COLLECTION', 'Aguardando coleta'],
            ['IN_TRANSIT', 'Em trânsito'],
            ['DELIVERED', 'Entregue'],
            ['COMPLETED', 'Concluído'],
        ];

        foreach ($cenarios as $i => [$estado, $rotulo]) {
            $e = $this->entregaTiktok('7'.$i.'01', 'INVOICE_UPLOADED', $estado);
            $fv = ForcaVendasOrder::query()->where('venda_id', $e->venda_id)->firstOrFail();
            $selo = ForcaVendasMonitorResource::statusTiktok($fv);

            $this->assertSame($rotulo, $selo['label'], $estado);
            $this->assertSame(ForcaVendasOrder::SITUACAO_FATURADO, $fv->fresh()->situacao, 'situação interna não muda');
        }

        // Sem liberação fiscal o selo continua mostrando a pendência da NF-e.
        $pend = $this->entregaTiktok('7900', 'NEED_INVOICE', 'AWAITING_SHIPMENT');
        $fvPend = ForcaVendasOrder::query()->where('venda_id', $pend->venda_id)->firstOrFail();
        $this->assertSame('NF-e pendente', ForcaVendasMonitorResource::statusTiktok($fvPend)['label']);

        // Pedido de outra origem faturado continua "Faturado".
        $normal = $this->entregaNormal();
        $fvNormal = ForcaVendasOrder::query()->where('venda_id', $normal->venda_id)->firstOrFail();
        $this->assertSame('Faturado', $fvNormal->situacaoLabel());
    }

    public function test_tela_do_controle_so_mostra_coluna_e_botoes_tiktok_com_pedido_tiktok(): void
    {
        $usuario = \App\Models\User::factory()->create(['empresa_id' => $this->loja->empresa_id, 'ativo' => true, 'is_admin' => true]);
        $this->actingAs($usuario);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());

        $normal = $this->entregaNormal();

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\ExpedicaoResource\Pages\ListExpedicaoControle::class)
            ->set('statusFilter', 'todos')
            ->set('periodoDe', '2000-01-01')->set('periodoAte', '2100-01-01')->call('consultar');
        $pagina->assertSuccessful()->assertDontSee('Plataforma')->assertDontSee('TikTok Shop');
        $this->assertFalse($pagina->instance()->temPlataformaNaPagina());

        $tt = $this->entregaTiktok('8001', 'INVOICE_UPLOADED');
        \Illuminate\Support\Facades\Cache::forget('erp:expedicao:tem-pedido-tiktok');
        LojaVirtualTiktokPacote::query()->create(['loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '8001', 'package_id' => 'PK-8001', 'shipping_provider' => 'Correios', 'tracking_number' => 'BR8001']);

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\ExpedicaoResource\Pages\ListExpedicaoControle::class)
            ->set('statusFilter', 'todos')
            ->set('periodoDe', '2000-01-01')->set('periodoAte', '2100-01-01')->call('consultar');
        // Grade: só identifica a plataforma; nenhum detalhe (NF-e, rastreio) é carregado nem exibido antes do modal.
        $pagina->assertSee('Plataforma')->assertSee('TikTok Shop')->assertDontSee('NF-e aceita')->assertDontSee('BR8001');
        $this->assertSame([$tt->id => 'tiktok'], $pagina->instance()->plataformasDaPagina);
        $this->assertNull($pagina->instance()->acoesEntregaId);

        // Venda normal: não abre modal. A barra inferior não tem mais botões da TikTok.
        $pagina->call('abrirAcoesPlataforma', $normal->id)->assertSet('acoesEntregaId', null);
        $pagina->assertDontSee('Solicitar envio TikTok')->assertDontSee('Etiqueta TikTok');

        // Pedido TikTok: o modal abre com situação fiscal, logística e ações.
        $pagina->call('abrirAcoesPlataforma', $tt->id)->assertSet('acoesEntregaId', $tt->id)
            ->assertSee('NF-e aceita')->assertSee('BR8001')->assertSee('Correios')
            ->assertSee('Solicitar envio')->assertSee('Etiqueta')->assertSee('Atualizar');
        // "Solicitar envio" abre a escolha coleta/agência dentro do próprio modal (nada é enviado antes da escolha).
        $pagina->call('pedirEnvioTiktok')->assertSet('tiktokEnvioModalAberto', true)->assertSee('Solicitar coleta')->assertSee('drop-off');
        $pagina->call('fecharAcoesPlataforma')->assertSet('acoesEntregaId', null)->assertSet('tiktokEnvioModalAberto', false)->assertDontSee('BR8001');
    }

    public function test_acoes_do_modal_agem_so_no_pedido_aberto(): void
    {
        $usuario = \App\Models\User::factory()->create(['empresa_id' => $this->loja->empresa_id, 'ativo' => true, 'is_admin' => true]);
        $this->actingAs($usuario);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());

        $aberto = $this->entregaTiktok('8101', 'NEED_INVOICE');
        $outro = $this->entregaTiktok('8102', 'NEED_INVOICE');
        \Illuminate\Support\Facades\Cache::forget('erp:expedicao:tem-pedido-tiktok');

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\ExpedicaoResource\Pages\ListExpedicaoControle::class)
            ->set('statusFilter', 'todos')
            ->set('periodoDe', '2000-01-01')->set('periodoAte', '2100-01-01')->call('consultar');

        // Sem modal aberto nenhuma operação age em pedido algum.
        Http::fake();
        $pagina->call('solicitarEnvioTiktok', 'PICKUP');
        Http::assertNothingSent();

        $pagina->call('abrirAcoesPlataforma', $aberto->id)->assertSee('NF-e pendente');
        $this->assertSame([$aberto->id], array_keys($pagina->instance()->tiktokAcao));
        $this->assertNotContains($outro->id, array_keys($pagina->instance()->tiktokAcao));
    }

    public function test_cabecalho_do_modal_etiqueta_desabilitada_e_nfe_nao_validada(): void
    {
        $usuario = \App\Models\User::factory()->create(['empresa_id' => $this->loja->empresa_id, 'ativo' => true, 'is_admin' => true]);
        $this->actingAs($usuario);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());

        $presumida = $this->entregaTiktok('8201', 'NEED_INVOICE');
        $this->envio($presumida, '8201', Envio::REJEITADO)->forceFill(['ultimo_erro' => TiktokNfeEnvioService::MOTIVO_NAO_VALIDADA])->save();
        $confirmada = $this->entregaTiktok('8202', 'NEED_INVOICE');
        $this->envio($confirmada, '8202', Envio::REJEITADO)->forceFill(['ultimo_erro' => 'CNPJ divergente'])->save();
        LojaVirtualTiktokPacote::query()->create(['loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '8201', 'package_id' => 'PK-8201']);
        Cache::forget('erp:expedicao:tem-pedido-tiktok');

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\ExpedicaoResource\Pages\ListExpedicaoControle::class)
            ->set('statusFilter', 'todos')
            ->set('periodoDe', '2000-01-01')->set('periodoAte', '2100-01-01')->call('consultar');

        // Rejeição só presumida pelo prazo: nunca afirma rejeição confirmada; reenvio segue disponível.
        $numeroErp = (string) DB::table('vendas')->where('id', $presumida->venda_id)->value('numero');
        $pagina->call('abrirAcoesPlataforma', $presumida->id)
            ->assertSee('NF-e não validada')->assertDontSee('NF-e rejeitada')->assertSee('não é uma rejeição confirmada')
            ->assertSee('Reenviar NF-e')
            // Cabeçalho: nº comercial do ERP, nº original na plataforma (com Copiar) e cliente; o nº original não se repete na Logística.
            ->assertSee('Pedido '.$numeroErp)->assertSee('Pedido TikTok')->assertSee('8201')->assertSee('Copiar')->assertSee('CLIENTE');
        $this->assertSame(1, substr_count($pagina->html(), '>8201<'));
        // Etiqueta: desabilitada até o envio/coleta ser solicitado.
        $this->assertMatchesRegularExpression('/imprimirEtiquetaTiktok"[^>]*\bdisabled/', $pagina->html());
        Http::fake();
        $pagina->call('imprimirEtiquetaTiktok');
        Http::assertNothingSent();

        // Rejeição com motivo informado continua sendo "rejeitada".
        $pagina->call('abrirAcoesPlataforma', $confirmada->id)->assertSee('NF-e rejeitada')->assertDontSee('NF-e não validada');

        $ctx = $this->servico()->contextos([$presumida])[$presumida->id];
        $this->assertFalse($ctx['etiqueta_apta']);
        LojaVirtualTiktokPacote::query()->where('package_id', 'PK-8201')->update(['envio_solicitado_em' => now()]);
        $this->assertTrue($this->servico()->contextos([$presumida])[$presumida->id]['etiqueta_apta']);

        $pagina->call('abrirAcoesPlataforma', $presumida->id);
        $this->assertDoesNotMatchRegularExpression('/imprimirEtiquetaTiktok"[^>]*\bdisabled/', $pagina->html());
    }

    public function test_historico_de_rastreamento_em_portugues_so_sob_demanda(): void
    {
        $tt = $this->entregaTiktok('8301', 'INVOICE_UPLOADED', 'IN_TRANSIT');
        $this->rastreioResposta = ['code' => 0, 'message' => 'Success', 'data' => ['tracking' => [
            ['description' => "Package picked up\n", 'update_time_millis' => 1694600000000, 'action_code' => 1],
            ['description' => "Your package was delivered!\n", 'update_time_millis' => 1694685539000, 'action_code' => 2],
            ['description' => 'Arrived at sorting center', 'update_time_millis' => 1694650000000, 'action_code' => 3],
            ['description' => 'Objeto em trânsito', 'update_time_millis' => 1694660000000, 'action_code' => 4],
            ['description' => 'Some unknown carrier remark', 'update_time_millis' => 1694570000000, 'action_code' => 5],
        ]]];

        $this->assertSame([], $this->chamadas, 'montar o contexto não consulta rastreamento');
        $this->servico()->contextos([$tt]);
        $this->assertSame([], $this->chamadas);

        $r = $this->servico()->historicoRastreamento($tt);

        $this->assertTrue($r['ok']);
        $this->assertSame(
            ['Pacote entregue ao destinatário.', 'Objeto em trânsito', 'Pacote em triagem.', 'Pacote coletado pela transportadora.', 'Some unknown carrier remark'],
            array_column($r['eventos'], 'descricao'),
            'mais recente primeiro, em português; o que não é reconhecido aparece como veio',
        );
        $this->assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}$#', $r['eventos'][0]['data']);
        $this->assertMatchesRegularExpression('#^\d{2}:\d{2}$#', $r['eventos'][0]['hora']);

        $consultas = array_values(array_filter($this->chamadas, static fn (array $c): bool => str_ends_with($c['path'], '/tracking')));
        $this->assertCount(1, $consultas);
        $this->assertSame('GET', $consultas[0]['method']);
        $this->assertStringContainsString('/fulfillment/202309/orders/8301/tracking', $consultas[0]['path']);

        // Sem eventos ainda: mensagem clara. Venda normal: não consulta nada.
        $this->rastreioResposta = ['code' => 0, 'message' => 'Success', 'data' => ['tracking' => []]];
        $vazio = $this->servico()->historicoRastreamento($tt);
        $this->assertTrue($vazio['ok']);
        $this->assertSame([], $vazio['eventos']);
        $this->assertStringContainsString('ainda não registrou', $vazio['message']);

        $antes = count($this->chamadas);
        $normal = $this->servico()->historicoRastreamento($this->entregaNormal());
        $this->assertFalse($normal['ok']);
        $this->assertCount($antes, $this->chamadas);
    }

    public function test_modal_mostra_situacao_da_entrega_e_consulta_o_historico_so_ao_clicar(): void
    {
        $usuario = \App\Models\User::factory()->create(['empresa_id' => $this->loja->empresa_id, 'ativo' => true, 'is_admin' => true]);
        $this->actingAs($usuario);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getDefaultPanel());

        $semEnvio = $this->entregaTiktok('8401', 'INVOICE_UPLOADED', 'AWAITING_SHIPMENT');
        $emTransito = $this->entregaTiktok('8402', 'INVOICE_UPLOADED', 'IN_TRANSIT');
        LojaVirtualTiktokPacote::query()->create([
            'loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '8402', 'package_id' => 'PK-8402',
            'shipping_provider' => 'Correios', 'tracking_number' => 'BR8402', 'envio_solicitado_em' => now(),
        ]);
        Cache::forget('erp:expedicao:tem-pedido-tiktok');
        $this->rastreioResposta = ['code' => 0, 'message' => 'Success', 'data' => ['tracking' => [
            ['description' => 'Out for delivery', 'update_time_millis' => 1694685539000, 'action_code' => 9],
        ]]];

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\ExpedicaoResource\Pages\ListExpedicaoControle::class)
            ->set('statusFilter', 'todos')
            ->set('periodoDe', '2000-01-01')->set('periodoAte', '2100-01-01')->call('consultar');

        // Sem envio solicitado nem rastreio: situação mostrada, histórico desabilitado.
        $pagina->call('abrirAcoesPlataforma', $semEnvio->id)->assertSee('Situação da entrega')->assertSee('Em expedição');
        $this->assertMatchesRegularExpression('/consultarRastreioTiktok"[^>]*class="erp-exp-acoes-modal__btn"\s+disabled/', $pagina->html());

        // Em trânsito: transportadora, rastreio e situação aparecem ao abrir; nenhuma consulta de rastreamento ainda.
        $pagina->call('abrirAcoesPlataforma', $emTransito->id)->assertSee('Em trânsito')->assertSee('Correios')->assertSee('BR8402')
            ->assertSee('Consultar histórico')->assertDontSee('Saiu para entrega');
        $this->assertDoesNotMatchRegularExpression('/consultarRastreioTiktok"[^>]*class="erp-exp-acoes-modal__btn"\s+disabled/', $pagina->html());
        $this->assertSame([], array_filter($this->chamadas, static fn (array $c): bool => str_ends_with($c['path'], '/tracking')));

        $pagina->call('consultarRastreioTiktok')->assertSee('Saiu para entrega ao destinatário.')->assertSee('Atualizar histórico');
        $this->assertCount(1, array_filter($this->chamadas, static fn (array $c): bool => str_ends_with($c['path'], '/tracking')));

        // Trocar de pedido ou fechar zera o histórico exibido.
        $pagina->call('abrirAcoesPlataforma', $semEnvio->id)->assertDontSee('Saiu para entrega')->assertSet('rastreioConsultado', false);
        $pagina->call('fecharAcoesPlataforma')->assertSet('rastreioEventos', []);
    }

    public function test_apenas_para_conferir_estrutura_de_plataformas(): void
    {
        $this->assertArrayHasKey('tiktok', \App\Support\Erp\Expedicao\ExpedicaoPlataformas::catalogo());
        $this->assertNull(\App\Support\Erp\Expedicao\ExpedicaoPlataformas::dados('inexistente'));
        $this->assertNull(\App\Support\Erp\Expedicao\ExpedicaoPlataformas::dados(null));
        $this->assertTrue(view()->exists(\App\Support\Erp\Expedicao\ExpedicaoPlataformas::dados('tiktok')['vista']));
    }

    // ------------------------------------------------------------------ apoio

    private function servico(): TiktokExpedicaoService
    {
        return app(TiktokExpedicaoService::class);
    }

    /** @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private function ships(): array
    {
        return array_values(array_filter($this->chamadas, static fn (array $c): bool => str_ends_with($c['path'], '/ship')));
    }

    private function pedidoApi(string $id, string $status, string $nota, string $pacote): void
    {
        $this->pedidosApi[$id] = [
            'id' => $id, 'status' => $status, 'need_upload_invoice' => $nota, 'packages' => [['id' => $pacote]],
            'shipping_provider' => 'Correios', 'shipping_provider_id' => 'SP1', 'tracking_number' => '',
        ];
    }

    private function envio(Entrega $e, string $tiktokId, string $status): Envio
    {
        $fv = ForcaVendasOrder::query()->where('venda_id', $e->venda_id)->firstOrFail();

        return Envio::query()->create([
            'loja_virtual_id' => $this->loja->id, 'forca_vendas_order_id' => $fv->id, 'tiktok_order_id' => $tiktokId,
            'nfe_id' => 1, 'chave' => str_repeat('3', 44), 'status' => $status, 'enviado_em' => now(),
        ]);
    }

    private function novaVenda(): int
    {
        $this->contador++;
        $cliente = Person::query()->create(['codigo' => 'C-EXP-'.$this->contador, 'nome_razao' => 'Cliente '.$this->contador, 'pessoa_tipo' => Person::PESSOA_FISICA, 'is_cliente' => true, 'ativo' => true]);

        return (int) DB::table('vendas')->insertGetId([
            'numero' => 'V'.str_pad((string) $this->contador, 6, '0', STR_PAD_LEFT), 'data' => now()->toDateString(), 'cliente_id' => $cliente->id,
            'status' => 'fechado', 'tipo' => 'pedido', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function entregaDaVenda(int $vendaId): Entrega
    {
        return Entrega::query()->create([
            'numero' => (string) $vendaId, 'venda_id' => $vendaId, 'cliente_nome' => 'CLIENTE', 'status' => Entrega::STATUS_PENDENTE, 'origem' => Entrega::ORIGEM_MONITOR,
        ]);
    }

    private function entregaTiktok(string $tiktokId, string $nota, string $estado = 'AWAITING_SHIPMENT'): Entrega
    {
        $vendaId = $this->novaVenda();
        (new ForcaVendasOrder)->forceFill([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'empresa_id' => $this->loja->empresa_id, 'loja_virtual_id' => $this->loja->id,
            'tiktok_order_id' => $tiktokId, 'venda_id' => $vendaId, 'situacao' => ForcaVendasOrder::SITUACAO_FATURADO,
            'status' => 'importado', 'tipo' => 'pedido', 'total' => 100,
            'payload' => ['tiktok_status' => $estado, 'tiktok_pedido' => ['nota_fiscal' => $nota]],
        ])->save();

        return $this->entregaDaVenda($vendaId);
    }

    private function entregaNormal(): Entrega
    {
        $vendaId = $this->novaVenda();
        (new ForcaVendasOrder)->forceFill([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'empresa_id' => $this->loja->empresa_id, 'venda_id' => $vendaId,
            'situacao' => ForcaVendasOrder::SITUACAO_FATURADO, 'status' => 'importado', 'tipo' => 'pedido', 'total' => 50, 'payload' => [],
        ])->save();

        return $this->entregaDaVenda($vendaId);
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            $url = parse_url($request->url());
            $path = (string) ($url['path'] ?? '');
            parse_str((string) ($url['query'] ?? ''), $query);
            $corpo = json_decode($request->body(), true);

            if (str_contains($request->url(), 'cdn.exemplo.test')) {
                return Http::response($this->pdf, 200, ['Content-Type' => 'application/pdf']);
            }

            $this->chamadas[] = ['method' => $request->method(), 'path' => $path, 'query' => $query, 'body' => is_array($corpo) ? $corpo : []];

            if ($path === self::PEDIDOS) {
                $ids = array_filter(explode(',', (string) ($query['ids'] ?? '')));
                $orders = array_values(array_filter(array_map(fn (string $i) => $this->pedidosApi[$i] ?? null, $ids)));

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['orders' => $orders]], 200);
            }

            if (str_ends_with($path, '/ship')) {
                return Http::response($this->envioResposta ?? ['code' => 0, 'message' => 'Success', 'data' => []], 200);
            }

            if (str_ends_with($path, '/tracking')) {
                return Http::response($this->rastreioResposta ?? ['code' => 0, 'message' => 'Success', 'data' => ['tracking' => []]], 200);
            }

            if (str_ends_with($path, '/shipping_documents')) {
                return Http::response($this->docResposta ?? ['code' => 0, 'message' => 'Success', 'data' => ['doc_url' => 'https://cdn.exemplo.test/etiqueta.pdf']], 200);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []], 200);
        });
    }

    private function criarLojaConectada(int $empresaId): LojaVirtual
    {
        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => $empresaId, 'nome' => 'TIKTOK EXP', 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
        $loja->plataforma = LojaVirtual::PLATAFORMA_TIKTOK_SHOP;
        $loja->credencial = str_repeat('x', 48);
        $loja->save();

        $vinculo = new LojaVirtualTiktok;
        $vinculo->forceFill([
            'loja_virtual_id' => $loja->id, 'status' => LojaVirtualTiktok::STATUS_CONECTADA,
            'app_key' => 'APPKEY1', 'app_secret' => 'SEGREDO-FICTICIO-DO-APP', 'service_id' => 'SVC123', 'open_id' => 'OPENID-1',
            'access_token' => 'TTP_ACCESS_1', 'refresh_token' => 'TTP_REFRESH_1',
            'access_expira_em' => now()->addDays(7), 'refresh_expira_em' => now()->addDays(300),
            'shop_id' => '7000000000000001', 'shop_region' => 'BR',
            'shops' => [['id' => '7000000000000001', 'name' => 'Loja', 'region' => 'BR', 'code' => 'BR1', 'cipher' => 'ROW_cipher', 'seller_type' => 'LOCAL']],
            'granted_scopes' => ['seller.order.info', 'seller.fulfillment.basic'],
        ])->save();

        return $loja->fresh();
    }

    /** Schema real só em SQLite :memory: (nunca o banco de dev). Migrations incompatíveis com SQLite são ignoradas. */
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
}
