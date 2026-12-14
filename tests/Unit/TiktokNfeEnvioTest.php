<?php

namespace Tests\Unit;

use App\Filament\Resources\ForcaVendasMonitorResource;
use App\Models\Empresa;
use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokNfeEnvio as Envio;
use App\Models\LojaVirtualTiktokPacote;
use App\Models\Person;
use App\Support\TikTokShop\TiktokNfeEnvioService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Shop — Etapa 4.1 (envio automático da NF-e). Schema real em SQLite :memory:, credenciais fictícias,
 * nenhuma chamada real (Http::fake).
 */
class TiktokNfeEnvioTest extends TestCase
{
    private static ?\PDO $pdoMemoria = null;

    private const PEDIDOS = '/order/202309/orders';

    private const UPLOAD = '/fulfillment/202502/invoice/upload';

    private LojaVirtual $loja;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private array $chamadas = [];

    /** @var array<string, array<string, mixed>> pedido da TikTok por id (resposta da consulta) */
    private array $pedidosApi = [];

    /** Resposta do upload: array HTTP-body ou null = sucesso. */
    private ?array $uploadResposta = null;

    private bool $consultaFalha = false;

    private int $contador = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararSchemaSqliteMemoria();

        Cache::flush();
        config([
            'tiktok.pedidos_espera_erro_minutos' => 3,
            'tiktok.nfe_max_tentativas' => 3,
            'tiktok.nfe_espera_minutos' => [1, 5, 15],
            'tiktok.nfe_confirmacao_minutos' => 10,
        ]);

        $empresa = Empresa::query()->create(['nome' => 'EMPRESA NFE', 'ativo' => true]);
        $this->loja = $this->criarLojaConectada((int) $empresa->id);
        $this->chamadas = [];
        $this->pedidosApi = [];
        $this->uploadResposta = null;
        $this->consultaFalha = false;
        $this->fakeApi();
    }

    public function test_sem_loja_conectada_nao_executa_nem_faz_requisicao(): void
    {
        $this->pedidoFaturado('1001');
        $this->loja->tiktok->forceFill(['status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA])->save();

        $r = $this->servico()->processar($this->loja->fresh());

        $this->assertTrue($r['ok']);
        $this->assertSame([], $this->chamadas);
        $this->assertSame(0, Envio::query()->count());
    }

    public function test_sem_nfe_pendente_nenhuma_requisicao(): void
    {
        // Pedido faturado sem NF-e; NFC-e (65); NF-e não transmitida; pedido que não exige nota.
        $this->pedidoFaturado('2001', nfe: null);
        $this->pedidoFaturado('2002', nfe: ['modelo' => '65']);
        $this->pedidoFaturado('2003', nfe: ['status' => 'aberta']);
        $this->pedidoFaturado('2004', nota: 'INVOICE_UPLOADED');

        $r = $this->servico()->processar($this->loja);

        $this->assertTrue($r['ok']);
        $this->assertSame([], $this->chamadas, 'sem NF-e 55 autorizada pendente não há requisição');
        $this->assertSame(0, Envio::query()->count());
    }

    public function test_envia_somente_o_xml_da_nfe_55_autorizada_com_pacote_e_pedido(): void
    {
        $fv = $this->pedidoFaturado('3001', chave: $this->chave(1));
        $this->pedidoApi('3001', 'NEED_INVOICE', 'PKG-3001');

        $r = $this->servico()->processar($this->loja);

        $this->assertTrue($r['ok']);
        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::ENVIADO, $envio->status);
        $this->assertSame('PKG-3001', $envio->package_id);
        $this->assertSame($this->chave(1), $envio->chave);
        $this->assertSame((int) $fv->id, (int) $envio->forca_vendas_order_id);
        $this->assertSame(1, (int) $envio->tentativas);
        $this->assertNotNull($envio->enviado_em);

        $upload = $this->uploads();
        $this->assertCount(1, $upload);
        $inv = $upload[0]['body']['invoices'][0];
        $this->assertSame('PKG-3001', $inv['package_id']);
        $this->assertSame(['3001'], $inv['order_ids']);
        $this->assertSame('XML', $inv['file_type']);
        $this->assertSame($this->xml($this->chave(1)), base64_decode($inv['file']));

        // pacote guardado para a futura expedição
        $pacote = LojaVirtualTiktokPacote::query()->firstOrFail();
        $this->assertSame('PKG-3001', $pacote->package_id);
        $this->assertSame('3001', $pacote->tiktok_order_id);
        $this->assertSame('Correios', $pacote->shipping_provider);
        $this->assertSame((int) $fv->id, (int) $pacote->forca_vendas_order_id);
    }

    public function test_nao_duplica_envio_ja_feito_nem_com_varias_passadas(): void
    {
        $this->pedidoFaturado('4001');
        $this->pedidoApi('4001', 'NEED_INVOICE', 'PKG-4001');

        $this->servico()->processar($this->loja);
        $this->chamadas = [];
        Cache::forget('tiktok:nfe:espera:'.$this->loja->id);

        // Segunda passada: enviado e ainda não vencida a confirmação -> só consulta (1 GET), sem novo POST.
        $this->servico()->processar($this->loja);
        $this->servico()->processar($this->loja);

        $this->assertSame([], $this->uploads());
        $this->assertSame(1, Envio::query()->count());
    }

    public function test_confirmacao_vira_processando_e_depois_aceito(): void
    {
        $this->pedidoFaturado('5001');
        $this->pedidoApi('5001', 'NEED_INVOICE', 'PKG-5001');
        $this->servico()->processar($this->loja);
        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::ENVIADO, $envio->status);

        $this->pedidosApi['5001']['need_upload_invoice'] = 'INVOICE_PROCESSING';
        $this->servico()->processar($this->loja);
        $this->assertSame(Envio::PROCESSANDO, $envio->fresh()->status);

        $this->pedidosApi['5001']['need_upload_invoice'] = 'INVOICE_UPLOADED';
        $this->travel(2)->minutes();
        $this->servico()->processar($this->loja);

        $this->assertSame(Envio::ACEITO, $envio->fresh()->status);
        $this->assertNotNull($envio->fresh()->confirmado_em);

        // Aceito: nada mais é consultado nem enviado.
        $this->chamadas = [];
        $this->travel(10)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->chamadas);
    }

    public function test_tiktok_voltou_a_pedir_a_nota_depois_do_prazo_vira_rejeitada_e_nao_reenvia_sozinha(): void
    {
        $this->pedidoFaturado('6001');
        $this->pedidoApi('6001', 'NEED_INVOICE', 'PKG-6001');
        $this->servico()->processar($this->loja);

        // Antes do prazo continua "enviado".
        $this->travel(3)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame(Envio::ENVIADO, Envio::query()->firstOrFail()->status);

        $this->travel(12)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame(Envio::REJEITADO, Envio::query()->firstOrFail()->status);

        $this->chamadas = [];
        $this->travel(10)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->uploads(), 'rejeitada só reenvia manualmente');
        $this->assertSame(1, Envio::query()->count());
    }

    public function test_falha_transitoria_agenda_nova_tentativa_e_esgota_em_erro(): void
    {
        $this->pedidoFaturado('7001');
        $this->pedidoApi('7001', 'NEED_INVOICE', 'PKG-7001');
        $this->uploadResposta = ['code' => 21001028, 'message' => 'Order is being processed', 'data' => []];

        $this->servico()->processar($this->loja);
        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::PENDENTE, $envio->status);
        $this->assertSame(1, (int) $envio->tentativas);
        $this->assertTrue($envio->proxima_tentativa_em->isFuture());

        // Ainda dentro da espera: nenhuma requisição.
        $this->chamadas = [];
        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->chamadas);

        $this->travel(2)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame(2, (int) $envio->fresh()->tentativas);
        $this->assertSame(Envio::PENDENTE, $envio->fresh()->status);

        $this->travel(6)->minutes();
        $this->servico()->processar($this->loja);
        $final = $envio->fresh();
        $this->assertSame(Envio::ERRO, $final->status);
        $this->assertSame(3, (int) $final->tentativas);
        $this->assertStringContainsString('Tentativas esgotadas', (string) $final->ultimo_erro);

        // Erro: não tenta mais sozinho.
        $this->chamadas = [];
        $this->travel(60)->minutes();
        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->chamadas);
    }

    public function test_erro_definitivo_da_api_nao_insiste(): void
    {
        $this->pedidoFaturado('7101');
        $this->pedidoApi('7101', 'NEED_INVOICE', 'PKG-7101');
        $this->uploadResposta = ['code' => 0, 'message' => 'Success', 'data' => ['errors' => [['code' => 10007002, 'message' => 'CNPJ do emitente nao confere']]]];

        $this->servico()->processar($this->loja);

        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::ERRO, $envio->status);
        $this->assertStringContainsString('CNPJ do emitente', (string) $envio->ultimo_erro);
        $this->assertCount(1, $this->uploads());
    }

    public function test_nota_ja_existente_na_tiktok_conta_como_enviada(): void
    {
        $this->pedidoFaturado('7201');
        $this->pedidoApi('7201', 'NEED_INVOICE', 'PKG-7201');
        $this->uploadResposta = ['code' => 0, 'message' => 'Success', 'data' => ['errors' => [['code' => 10007014, 'message' => 'invoice already exists']]]];

        $this->servico()->processar($this->loja);

        $this->assertSame(Envio::ENVIADO, Envio::query()->firstOrFail()->status);
    }

    public function test_pedido_que_a_tiktok_ja_tem_nota_nao_e_reenviado(): void
    {
        $this->pedidoFaturado('7301');
        $this->pedidoApi('7301', 'INVOICE_UPLOADED', 'PKG-7301');

        $this->servico()->processar($this->loja);

        $this->assertSame([], $this->uploads());
        $this->assertSame(Envio::ACEITO, Envio::query()->firstOrFail()->status);
    }

    public function test_pedido_com_varios_pacotes_vira_erro_sem_enviar(): void
    {
        $this->pedidoFaturado('7401');
        $this->pedidoApi('7401', 'NEED_INVOICE', 'PKG-A');
        $this->pedidosApi['7401']['packages'][] = ['id' => 'PKG-B'];

        $this->servico()->processar($this->loja);

        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::ERRO, $envio->status);
        $this->assertStringContainsString('2 pacotes', (string) $envio->ultimo_erro);
        $this->assertSame([], $this->uploads());
        $this->assertSame(2, LojaVirtualTiktokPacote::query()->count());
    }

    public function test_xml_sem_protocolo_de_autorizacao_nao_e_enviado(): void
    {
        $this->pedidoFaturado('7501', xml: '<NFe><infNFe Id="NFe'.$this->chave(1).'"/></NFe>');
        $this->pedidoApi('7501', 'NEED_INVOICE', 'PKG-7501');

        $this->servico()->processar($this->loja);

        $this->assertSame(Envio::ERRO, Envio::query()->firstOrFail()->status);
        $this->assertSame([], $this->chamadas, 'XML inválido: nem consulta nem envio');
    }

    public function test_falha_na_consulta_da_api_nao_envia_e_aplica_espera_da_loja(): void
    {
        $this->pedidoFaturado('7601');
        $this->pedidoApi('7601', 'NEED_INVOICE', 'PKG-7601');
        $this->consultaFalha = true;

        $r = $this->servico()->processar($this->loja);

        $this->assertFalse($r['ok']);
        $this->assertSame([], $this->uploads());
        $this->assertSame(Envio::PENDENTE, Envio::query()->firstOrFail()->status);

        // Espera da loja: a passada seguinte nem consulta.
        $this->chamadas = [];
        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->chamadas);
    }

    public function test_reenvio_manual_so_para_erro_ou_rejeitado_e_envia_na_hora(): void
    {
        $fv = $this->pedidoFaturado('8001');
        $this->pedidoApi('8001', 'NEED_INVOICE', 'PKG-8001');
        $this->uploadResposta = ['code' => 0, 'message' => 'Success', 'data' => ['errors' => [['code' => 10007002, 'message' => 'erro qualquer']]]];
        $this->servico()->processar($this->loja);
        $envio = Envio::query()->firstOrFail();
        $this->assertSame(Envio::ERRO, $envio->status);

        $this->uploadResposta = null;
        $r = $this->servico()->reenviarManual($fv->fresh());

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(Envio::ENVIADO, $envio->fresh()->status);
        $this->assertSame(1, (int) $envio->fresh()->tentativas, 'tentativas zeradas no reenvio manual');
        $this->assertSame(1, Envio::query()->count(), 'mesma linha: sem duplicidade');

        $outra = $this->servico()->reenviarManual($fv->fresh());
        $this->assertFalse($outra['ok'], 'enviado não reenvia manualmente');
    }

    public function test_nova_nfe_com_outra_chave_entra_sozinha_depois_de_rejeicao(): void
    {
        $fv = $this->pedidoFaturado('8101', chave: $this->chave(1));
        Envio::query()->create([
            'loja_virtual_id' => $this->loja->id, 'forca_vendas_order_id' => $fv->id, 'tiktok_order_id' => '8101',
            'nfe_id' => 1, 'chave' => $this->chave(1), 'status' => Envio::REJEITADO,
        ]);
        $this->pedidoApi('8101', 'NEED_INVOICE', 'PKG-8101');

        $this->servico()->processar($this->loja);
        $this->assertSame([], $this->uploads(), 'mesma chave rejeitada não reenvia');

        // Nova NF-e (outra chave) para a mesma venda.
        $this->inserirNfe((int) $fv->venda_id, $this->chave(2));
        $this->servico()->processar($this->loja);

        $this->assertCount(1, $this->uploads());
        $this->assertSame(2, Envio::query()->count());
    }

    public function test_status_do_monitor_mostra_a_pendencia_fiscal_so_do_tiktok(): void
    {
        $semNfe = $this->pedidoFaturado('9001', nfe: null);
        $this->assertSame('NF-e pendente', ForcaVendasMonitorResource::statusTiktok($semNfe->fresh())['label']);

        $fv = $this->pedidoFaturado('9002');
        $mk = fn (string $status, array $extra = []) => Envio::query()->updateOrCreate(
            ['loja_virtual_id' => $this->loja->id, 'tiktok_order_id' => '9002', 'chave' => $this->chave(1)],
            ['forca_vendas_order_id' => $fv->id, 'nfe_id' => 1, 'status' => $status] + $extra,
        );

        $rotulo = fn (): string => ForcaVendasMonitorResource::statusTiktok($fv->fresh())['label'];

        $mk(Envio::PENDENTE);
        $this->assertSame('NF-e: fila de envio', $rotulo());
        $mk(Envio::PENDENTE, ['tentativas' => 1, 'ultimo_erro' => 'falha X']);
        $this->assertSame('NF-e: reenvio agendado', $rotulo());
        $mk(Envio::ENVIADO);
        $this->assertSame('NF-e enviada', $rotulo());
        $mk(Envio::PROCESSANDO);
        $this->assertSame('NF-e em análise', $rotulo());
        $mk(Envio::REJEITADO, ['ultimo_erro' => 'CNPJ']);
        $this->assertSame('NF-e rejeitada', $rotulo());
        $this->assertStringContainsString('CNPJ', (string) ForcaVendasMonitorResource::statusTiktok($fv->fresh())['detalhe']);
        // Rejeição só presumida pelo prazo de espera: mesma descrição do Controle de Expedição.
        $mk(Envio::REJEITADO, ['ultimo_erro' => \App\Support\TikTokShop\TiktokNfeEnvioService::MOTIVO_NAO_VALIDADA]);
        $this->assertSame('NF-e não validada', $rotulo());
        $this->assertStringContainsString('não é uma rejeição confirmada', (string) ForcaVendasMonitorResource::statusTiktok($fv->fresh())['detalhe']);
        $mk(Envio::ERRO);
        $this->assertSame('Erro no envio da NF-e', $rotulo());
        $mk(Envio::ACEITO);
        // NF-e aceita + faturado: a TikTok segue o estado logístico ("Em expedição"); o status interno continua Faturado.
        $this->assertSame('Em expedição', $rotulo());
        $this->assertSame('Faturado', $fv->fresh()->situacaoLabel());

        // Pedido de outra origem (sem tiktok_order_id): nunca recebe pendência fiscal.
        $this->assertNull((new ForcaVendasOrder)->tiktokFiscalStatus());
    }

    public function test_pacotes_sao_gravados_pela_importacao_sem_requisicao_extra(): void
    {
        $fv = $this->pedidoFaturado('9101', nfe: null);

        $n = \App\Support\TikTokShop\TiktokPacoteRegistro::gravar((int) $this->loja->id, [
            'id' => '9101', 'shipping_provider' => 'Correios', 'tracking_number' => 'BR123',
            'rts_sla_time' => 1760000000, 'packages' => [['id' => 'PKX']],
        ]);
        $this->assertSame(1, $n);
        $p = LojaVirtualTiktokPacote::query()->firstOrFail();
        $this->assertSame('BR123', $p->tracking_number);
        $this->assertSame((int) $fv->id, (int) $p->forca_vendas_order_id);

        // Idempotente: mesma chave (loja, pacote).
        \App\Support\TikTokShop\TiktokPacoteRegistro::gravar((int) $this->loja->id, ['id' => '9101', 'packages' => [['id' => 'PKX']], 'tracking_number' => 'BR999']);
        $this->assertSame(1, LojaVirtualTiktokPacote::query()->count());
        $this->assertSame('BR999', LojaVirtualTiktokPacote::query()->firstOrFail()->tracking_number);
        $this->assertSame([], $this->chamadas);
    }

    public function test_escopo_de_fulfillment_ausente_e_avisado_sem_requisicao(): void
    {
        $this->pedidoFaturado('9201');
        $this->loja->tiktok->forceFill(['granted_scopes' => ['seller.order.info']])->save();

        $r = $this->servico()->processar($this->loja->fresh());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('seller.fulfillment.basic', $r['message']);
        $this->assertSame([], $this->chamadas);
    }

    // ------------------------------------------------------------------ apoio

    private function servico(): TiktokNfeEnvioService
    {
        return app(TiktokNfeEnvioService::class);
    }

    /** @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private function uploads(): array
    {
        return array_values(array_filter($this->chamadas, static fn (array $c): bool => $c['path'] === self::UPLOAD));
    }

    private function chave(int $n): string
    {
        return str_pad((string) $n, 44, '3', STR_PAD_LEFT);
    }

    private function xml(string $chave): string
    {
        return '<?xml version="1.0"?><nfeProc><NFe><infNFe Id="NFe'.$chave.'"/></NFe><protNFe><infProt><chNFe>'.$chave.'</chNFe><cStat>100</cStat></infProt></protNFe></nfeProc>';
    }

    /** @param array<string, mixed>|null $nfe null = pedido faturado sem NF-e */
    private function pedidoFaturado(string $tiktokId, ?array $nfe = [], string $nota = 'NEED_INVOICE', ?string $chave = null, ?string $xml = null): ForcaVendasOrder
    {
        $this->contador++;
        $cliente = Person::query()->create(['codigo' => 'C-NFE-'.$this->contador, 'nome_razao' => 'Cliente '.$this->contador, 'pessoa_tipo' => Person::PESSOA_FISICA, 'is_cliente' => true, 'ativo' => true]);
        $vendaId = (int) DB::table('vendas')->insertGetId([
            'numero' => 'V'.str_pad((string) $this->contador, 6, '0', STR_PAD_LEFT), 'data' => now()->toDateString(), 'cliente_id' => $cliente->id,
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
            'payload' => ['tiktok_status' => 'AWAITING_SHIPMENT', 'tiktok_pedido' => ['nota_fiscal' => $nota]],
        ])->save();

        if ($nfe !== null) {
            $this->inserirNfe($vendaId, $chave ?? $this->chave(1), $nfe, $xml);
        }

        return $fv->fresh();
    }

    /** @param array<string, mixed> $campos */
    private function inserirNfe(int $vendaId, string $chave, array $campos = [], ?string $xml = null): void
    {
        DB::table('nfes')->insert($campos + [
            'empresa_id' => $this->loja->empresa_id, 'numero' => (string) random_int(1, 99999), 'serie' => '1',
            'data_emissao' => now()->toDateString(), 'venda_id' => $vendaId, 'chave' => $chave, 'protocolo' => '123',
            'total' => 100, 'status' => 'transmitida', 'modelo' => '55',
            'xml' => $xml ?? $this->xml($chave), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function pedidoApi(string $id, string $nota, string $pacote): void
    {
        $this->pedidosApi[$id] = [
            'id' => $id, 'status' => 'AWAITING_SHIPMENT', 'need_upload_invoice' => $nota,
            'packages' => [['id' => $pacote]],
            'shipping_provider' => 'Correios', 'shipping_provider_id' => 'SP1', 'tracking_number' => '',
            'delivery_option_name' => 'Padrão', 'warehouse_id' => 'W1',
        ];
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            $url = parse_url($request->url());
            $path = (string) ($url['path'] ?? '');
            parse_str((string) ($url['query'] ?? ''), $query);
            $corpo = json_decode($request->body(), true);

            $this->chamadas[] = ['method' => $request->method(), 'path' => $path, 'query' => $query, 'body' => is_array($corpo) ? $corpo : []];

            if ($path === self::PEDIDOS) {
                if ($this->consultaFalha) {
                    return Http::response(['code' => 36009002, 'message' => 'instabilidade', 'data' => []], 200);
                }

                $ids = array_filter(explode(',', (string) ($query['ids'] ?? '')));
                $orders = array_values(array_filter(array_map(fn (string $i) => $this->pedidosApi[$i] ?? null, $ids)));

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['orders' => $orders]], 200);
            }

            if ($path === self::UPLOAD) {
                return Http::response($this->uploadResposta ?? ['code' => 0, 'message' => 'Success', 'data' => ['errors' => []]], 200);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []], 200);
        });
    }

    private function criarLojaConectada(int $empresaId): LojaVirtual
    {
        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => $empresaId, 'nome' => 'TIKTOK NFE', 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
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
            'granted_scopes' => ['seller.order.info', 'seller.fulfillment.basic', 'seller.product.basic'],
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
