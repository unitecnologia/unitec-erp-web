<?php

namespace Tests\Unit;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Support\TikTokShop\LojaVirtualTiktokService;
use App\Support\TikTokShop\TiktokApiClient;
use App\Support\TikTokShop\TiktokConfig;
use App\Support\TikTokShop\TiktokSigner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Integração direta ERP ↔ TikTok Shop (app do próprio cliente). Schema mínimo em SQLite :memory:.
 * Credenciais fictícias; nenhuma chamada real (Http::fake).
 */
class TiktokShopDiretoTest extends TestCase
{
    private const SECRET = 'SEGREDO-FICTICIO-DO-APP';

    protected function setUp(): void
    {
        parent::setUp();

        config(['tiktok.oauth_state_ttl_minutes' => 30]);

        foreach (['loja_virtual_tiktok', 'lojas_virtuais', 'empresas'] as $tabela) {
            Schema::dropIfExists($tabela);
        }

        Schema::create('empresas', function (Blueprint $table): void {
            $table->id();
            $table->string('nome')->nullable();
            $table->timestamps();
        });

        Schema::create('lojas_virtuais', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('empresa_id');
            $table->string('nome', 120);
            $table->string('url', 500);
            $table->text('credencial')->nullable();
            $table->unsignedBigInteger('price_table_id')->nullable();
            $table->unsignedBigInteger('estoque_id')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamp('catalogo_sincronizado_em')->nullable();
            $table->string('catalogo_assinatura', 64)->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_12_130100_add_tiktok_to_lojas_virtuais.php'))->up();
    }

    public function test_assinatura_confere_com_vetor_oficial_da_documentacao(): void
    {
        $sign = TiktokSigner::assinar(
            '/authorization/202309/shops',
            ['timestamp' => '1623812664', 'app_key' => '29a39d', 'sign' => 'ignorado', 'access_token' => 'ignorado'],
            'e59af819cc',
        );

        $this->assertSame('b596b73e0cc6de07ac26f036364178ab16b0a907af13d43f0a0cd2345f582dc8', $sign);
        $this->assertNotSame($sign, TiktokSigner::assinar('/authorization/202309/shops', ['timestamp' => '1623812664', 'app_key' => '29a39d'], 'e59af819cc', '{"a":1}'));
    }

    public function test_credenciais_sao_validadas_e_o_secret_fica_cifrado(): void
    {
        $loja = $this->criarLojaTiktok(1, 'LOJA A');
        $servico = app(LojaVirtualTiktokService::class);

        $this->assertFalse($servico->salvarCredenciais($loja, 'x', self::SECRET, 'SVC123')['ok']);
        $this->assertFalse($servico->salvarCredenciais($loja, 'APPKEY1', self::SECRET, 'sv c')['ok']);
        $this->assertFalse($servico->salvarCredenciais($loja, 'APPKEY1', '', 'SVC123')['ok'], 'secret obrigatório na primeira vez');
        $this->assertFalse($servico->salvarCredenciais($this->criarLojaSite(1), 'APPKEY1', self::SECRET, 'SVC123')['ok']);

        $this->assertTrue($servico->salvarCredenciais($loja, 'APPKEY1', self::SECRET, 'SVC123')['ok']);

        $bruto = (string) DB::table('loja_virtual_tiktok')->value('app_secret');
        $this->assertNotSame('', $bruto);
        $this->assertStringNotContainsString(self::SECRET, $bruto);
        $this->assertSame(self::SECRET, $loja->fresh()->tiktok->app_secret);

        // Em branco mantém o secret salvo.
        $this->assertTrue($servico->salvarCredenciais($loja->fresh(), 'APPKEY2', '', 'SVC123')['ok']);
        $this->assertSame(self::SECRET, $loja->fresh()->tiktok->app_secret);
        $this->assertSame('APPKEY2', $loja->fresh()->tiktok->app_key);

        $resumo = $servico->resumo($loja->fresh());
        $this->assertTrue($resumo['credenciais']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($resumo));
        $this->assertArrayNotHasKey('app_secret', $loja->fresh()->tiktok->toArray());
    }

    public function test_alterar_segredo_com_conta_conectada_preserva_conexao_loja_e_cursor(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $servico = app(LojaVirtualTiktokService::class);

        $cursor = 'tiktok:pedidos:cursor:'.$loja->getKey();
        $espera = 'tiktok:pedidos:espera:'.$loja->getKey();
        Cache::put($cursor, 1797083043, now()->addDay());
        Cache::put($espera, 1, now()->addMinutes(3));
        $antes = DB::table('loja_virtual_tiktok')->first();

        $r = $servico->salvarCredenciais($loja->fresh(), 'APPKEY1', 'NOVO-SEGREDO-FICTICIO', 'SVC123');

        $this->assertTrue($r['ok'], $r['message']);
        $v = $loja->fresh()->tiktok;
        $this->assertSame('NOVO-SEGREDO-FICTICIO', $v->app_secret);
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $v->status);
        $this->assertSame('TTP_ACCESS_1', $v->access_token);
        $this->assertSame('TTP_REFRESH_1', $v->refresh_token);
        $this->assertSame('7000000000000001', $v->shop_id);
        $this->assertSame('ROW_cipher', $v->shopCipher());
        $this->assertSame($antes->open_id, $v->open_id);
        $this->assertNull($v->ultimo_erro);
        $this->assertStringNotContainsString('NOVO-SEGREDO', (string) DB::table('loja_virtual_tiktok')->value('app_secret'));
        $this->assertSame(1797083043, Cache::get($cursor), 'cursor preservado');
        $this->assertFalse(Cache::has($espera), 'espera por falha de assinatura liberada');

        // Segredo em branco mantém o salvo; sem mudanças, nada é gravado.
        $this->assertTrue($servico->alterarCredenciais($loja->fresh(), 'APPKEY1', '', 'SVC123')['ok']);
        $this->assertSame('NOVO-SEGREDO-FICTICIO', $loja->fresh()->tiktok->app_secret);

        // Validações continuam valendo com a conta conectada.
        $this->assertFalse($servico->alterarCredenciais($loja->fresh(), 'x', '', 'SVC123')['ok']);
        $this->assertFalse($servico->alterarCredenciais($loja->fresh(), 'APPKEY1', 'curto', 'SVC123')['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $loja->fresh()->tiktok->status);
    }

    public function test_alterar_chave_exige_reautorizar_e_a_mesma_loja_preserva_vinculos(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $servico = app(LojaVirtualTiktokService::class);
        Cache::put('tiktok:pedidos:cursor:'.$loja->getKey(), 1797083043, now()->addDay());

        $r = $servico->salvarCredenciais($loja->fresh(), 'APPKEY2', 'SEGREDO-DO-APP-NOVO', 'SVC123');

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertTrue($r['data']['reautorizar'] ?? false);
        $v = $loja->fresh()->tiktok;
        $this->assertSame('APPKEY2', $v->app_key);
        $this->assertSame(LojaVirtualTiktok::STATUS_REAUTORIZAR, $v->status);
        $this->assertSame('7000000000000001', $v->shop_id, 'loja TikTok mantida');
        $this->assertSame('ROW_cipher', $v->shopCipher());
        $this->assertSame(1797083043, Cache::get('tiktok:pedidos:cursor:'.$loja->getKey()));

        // Pausada: nenhuma chamada de API com token do app antigo.
        Http::fake();
        $api = app(TiktokApiClient::class)->executar($v, 'GET', '/order/202309/orders');
        $this->assertFalse($api['ok']);
        Http::assertNothingSent();

        // Reautoriza (mesma loja): volta a conectar e mantém shop_id.
        $this->fakeTikTok();
        $inicio = $servico->conectar($loja->fresh(), reautorizar: true);
        $this->assertTrue($inicio['ok'], $inicio['message']);
        parse_str((string) parse_url($inicio['data']['authorize_url'], PHP_URL_QUERY), $q);
        $fim = $servico->concluirAutorizacao('CODE-2', (string) $q['state']);

        $this->assertTrue($fim['ok'], $fim['message']);
        $v = $loja->fresh()->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $v->status);
        $this->assertSame('7000000000000001', $v->shop_id);
        $this->assertSame(1797083043, Cache::get('tiktok:pedidos:cursor:'.$loja->getKey()));
    }

    public function test_reautorizar_com_conta_conectada_so_com_o_parametro_explicito(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $servico = app(LojaVirtualTiktokService::class);

        $this->assertFalse($servico->conectar($loja->fresh())['ok']);
        $this->assertTrue($servico->conectar($loja->fresh(), reautorizar: true)['ok']);
        $this->assertSame('7000000000000001', $loja->fresh()->tiktok->shop_id);
    }

    public function test_reautorizar_com_outra_loja_tiktok_nao_vincula_silenciosamente(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $servico = app(LojaVirtualTiktokService::class);
        $servico->salvarCredenciais($loja->fresh(), 'APPKEY2', 'SEGREDO-DO-APP-NOVO', 'SVC123');

        $outra = [['id' => '7999999999999999', 'name' => 'Outra', 'region' => 'BR', 'code' => 'X', 'cipher' => 'ROW_outra', 'seller_type' => 'LOCAL']];
        // Novo fake (o anterior responderia primeiro): descarta o Factory e refaz com outra loja.
        app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstances();
        $this->fakeTikTok(shops: Http::response(['code' => 0, 'message' => 'Success', 'data' => ['shops' => $outra]]));

        $inicio = $servico->conectar($loja->fresh(), reautorizar: true);
        parse_str((string) parse_url($inicio['data']['authorize_url'], PHP_URL_QUERY), $q);
        $fim = $servico->concluirAutorizacao('CODE-3', (string) $q['state']);

        $this->assertFalse($fim['ok']);
        $v = $loja->fresh()->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $v->status);
        $this->assertSame('7000000000000001', $v->shop_id, 'vínculo original não é sobrescrito');
    }

    public function test_conectar_exige_credenciais_e_gera_link_oficial_com_state_de_uso_unico(): void
    {
        $loja = $this->criarLojaTiktok(1, 'LOJA A');
        $servico = app(LojaVirtualTiktokService::class);

        $this->assertFalse($servico->conectar($loja)['ok']);

        $servico->salvarCredenciais($loja, 'APPKEY1', self::SECRET, 'SVC123');
        $resultado = $servico->conectar($loja->fresh());

        $this->assertTrue($resultado['ok'], $resultado['message']);

        $partes = parse_url($resultado['data']['authorize_url']);
        parse_str($partes['query'], $query);

        $this->assertSame('services.tiktokshop.com', $partes['host']);
        $this->assertSame('SVC123', $query['service_id']);
        $this->assertSame(48, strlen($query['state']));

        $vinculo = $loja->fresh()->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_PENDENTE, $vinculo->status);
        $this->assertSame(hash('sha256', $query['state']), DB::table('loja_virtual_tiktok')->value('oauth_state_hash'));
        $this->assertStringNotContainsString($query['state'], json_encode(DB::table('loja_virtual_tiktok')->first()));
    }

    public function test_fluxo_completo_conectar_testar_desvincular(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $servico = app(LojaVirtualTiktokService::class);

        $vinculo = $loja->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $vinculo->status);
        $this->assertSame('7000000000000001', $vinculo->shop_id);
        $this->assertSame('BR', $vinculo->shop_region);
        $this->assertSame('ROW_cipher', $vinculo->shopCipher());
        $this->assertSame([], TiktokConfig::escoposFaltando((array) $vinculo->granted_scopes));

        // Troca de código: app_secret só na query do endpoint de token da TikTok.
        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'auth.tiktok-shops.com/api/v2/token/get')
            && str_contains($r->url(), 'grant_type=authorized_code')
            && str_contains($r->url(), 'auth_code=CODE-1')
            && str_contains($r->url(), 'app_secret='.self::SECRET));

        // Tokens cifrados em repouso e fora das serializações.
        $bruto = DB::table('loja_virtual_tiktok')->first();
        $this->assertStringNotContainsString('TTP_ACCESS_1', (string) $bruto->access_token);
        $this->assertStringNotContainsString('TTP_REFRESH_1', (string) $bruto->refresh_token);
        $this->assertSame('TTP_ACCESS_1', $vinculo->access_token);
        $this->assertArrayNotHasKey('access_token', $vinculo->toArray());

        $resumo = $servico->resumo($loja);
        $this->assertStringNotContainsString('TTP_', json_encode($resumo));
        $this->assertStringNotContainsString(self::SECRET, json_encode($resumo));

        // Testar: 1 chamada direta, assinada, sem App Secret na URL.
        Http::fake(['open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'message' => 'Success', 'data' => ['shops' => $this->shopsFake()]])]);
        $teste = $servico->testar($loja->fresh());

        $this->assertTrue($teste['ok'], $teste['message']);
        $this->assertNotNull($loja->fresh()->tiktok->testado_em);

        Http::assertSent(function (Request $r): bool {
            if (! str_contains($r->url(), 'open-api.tiktokglobalshop.com/authorization/202309/shops')) {
                return false;
            }

            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $sign = $q['sign'] ?? '';
            unset($q['sign']);

            return $r->header('x-tts-access-token') === ['TTP_ACCESS_1']
                && $q['app_key'] === 'APPKEY1'
                && ! isset($q['shop_cipher'])
                && $sign === TiktokSigner::assinar('/authorization/202309/shops', $q, self::SECRET)
                && ! str_contains($r->url(), self::SECRET);
        });

        // Desvincular: apaga conexão e tokens, mantém as credenciais do app.
        $this->assertTrue($servico->desvincular($loja->fresh())['ok']);
        $vinculo = $loja->fresh()->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_NAO_CONECTADA, $vinculo->status);
        $this->assertNull($vinculo->access_token);
        $this->assertNull($vinculo->refresh_token);
        $this->assertNull($vinculo->shop_id);
        $this->assertTrue($vinculo->temCredenciais());
    }

    public function test_state_e_codigo_sao_validados(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $servico = app(LojaVirtualTiktokService::class);
        $state = $this->iniciarAutorizacao($loja);

        $this->assertFalse($servico->concluirAutorizacao('CODE-1', 'state-desconhecido')['ok']);
        $this->assertFalse($servico->concluirAutorizacao('', $state)['ok']);
        $this->assertFalse($servico->concluirAutorizacao('null', $state)['ok']);
        Http::assertNothingSent();

        $this->assertTrue($servico->concluirAutorizacao('CODE-1', $state)['ok']);

        $segunda = $servico->concluirAutorizacao('CODE-1', $state);
        $this->assertFalse($segunda['ok'], 'state só vale uma vez');
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $loja->fresh()->tiktok->status);
    }

    public function test_state_expirado_nao_troca_codigo(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $state = $this->iniciarAutorizacao($loja);

        $loja->tiktok->forceFill(['oauth_state_expira_em' => now()->subMinute()])->save();

        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $state);

        $this->assertFalse($resultado['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $loja->fresh()->tiktok->status);
        Http::assertNothingSent();
    }

    public function test_url_colada_so_vale_para_a_propria_loja(): void
    {
        $this->fakeTikTok();
        $lojaA = $this->criarLojaComCredenciais(1, 'LOJA A');
        $lojaB = $this->criarLojaComCredenciais(2, 'LOJA B');
        $state = $this->iniciarAutorizacao($lojaA);
        $servico = app(LojaVirtualTiktokService::class);
        $url = 'http://127.0.0.1:8765/integracoes/tiktok/callback?code=CODE-1&state='.$state;

        $this->assertFalse($servico->concluirPorUrl($lojaB, $url)['ok'], 'outra empresa/loja não conclui o state alheio');
        $this->assertSame(LojaVirtualTiktok::STATUS_PENDENTE, $lojaA->fresh()->tiktok->status);

        $this->assertTrue($servico->concluirPorUrl($lojaA, $url)['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $lojaA->fresh()->tiktok->status);
        $this->assertFalse($servico->concluirPorUrl($lojaA, 'sem-parametros')['ok']);
    }

    public function test_url_colada_aceita_retorno_real_da_tiktok_e_valida_app_key_e_state(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $servico = app(LojaVirtualTiktokService::class);
        $state = $this->iniciarAutorizacao($loja);

        $base = 'https://erp.exemplo.com.br/integracoes/tiktok/callback?';

        // Em MAIÚSCULAS (como o campo estava convertendo): state diferente do emitido, não conclui nem consome.
        $this->assertFalse($servico->concluirPorUrl($loja, strtoupper($base.'code=CODE-1&state='.$state))['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_PENDENTE, $loja->fresh()->tiktok->status);

        // app_key de outro aplicativo: recusa sem consumir o state.
        $outroApp = $servico->concluirPorUrl($loja, $base.'app_key=OUTROAPP&code=CODE-1&state='.$state);
        $this->assertFalse($outroApp['ok']);
        $this->assertStringContainsString('outro aplicativo', $outroApp['message']);
        $this->assertSame(LojaVirtualTiktok::STATUS_PENDENTE, $loja->fresh()->tiktok->status);

        // Retorno real: locale/shop_region extras, app_key correta, espaços, &amp; e fragmento.
        $url = '  '.$base.'app_key=APPKEY1&amp;code=CODE-1&amp;locale=pt-BR&amp;shop_region=BR&amp;state='.$state.'#fim  ';
        $this->assertTrue($servico->concluirPorUrl($loja, $url)['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $loja->fresh()->tiktok->status);
    }

    public function test_get_lojas_autorizadas_vai_assinado_conforme_a_documentacao_e_106001_orienta_sem_vazar_segredo(): void
    {
        $this->fakeTikTok(shops: Http::response([
            'code' => 106001,
            'message' => "Invalid credentials. The 'sign' query parameter is invalid.",
        ], 401));
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $state = $this->iniciarAutorizacao($loja);

        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $state);

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('Segredo do aplicativo', $resultado['message']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($resultado));
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $loja->fresh()->tiktok->status);

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), '/authorization/202309/shops')) {
                return false;
            }

            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $sign = $q['sign'];
            unset($q['sign']);

            return $r->method() === 'GET'
                && $r->body() === ''
                && ! array_key_exists('access_token', $q)
                && preg_match('/^\d{10}$/', (string) $q['timestamp']) === 1
                && $r->hasHeader('x-tts-access-token')
                && preg_match('/^[0-9a-f]{64}$/', $sign) === 1
                && $sign === hash_hmac('sha256', self::SECRET.'/authorization/202309/shopsapp_keyAPPKEY1timestamp'.$q['timestamp'].self::SECRET, self::SECRET);
        });
    }

    public function test_validade_do_refresh_token_muito_longa_cabe_no_timestamp_do_mysql(): void
    {
        $dados = $this->dadosToken();
        $dados['refresh_token_expire_in'] = 4_900_000_000; // ~ ano 2125, como a TikTok devolveu
        $this->fakeTikTok(token: Http::response(['code' => 0, 'message' => 'success', 'data' => $dados]));
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');

        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $this->iniciarAutorizacao($loja));

        $this->assertTrue($resultado['ok'], $resultado['message']);
        $vinculo = $loja->fresh()->tiktok;
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $vinculo->status);
        $this->assertLessThan(2038, (int) $vinculo->refresh_expira_em->year);
        $this->assertGreaterThan(time(), $vinculo->refresh_expira_em->timestamp);
    }

    public function test_url_colada_aceita_somente_a_query_e_nomes_em_maiusculas(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $state = $this->iniciarAutorizacao($loja);

        $resultado = app(LojaVirtualTiktokService::class)->concluirPorUrl($loja, 'CODE=CODE-1&STATE='.$state);

        $this->assertTrue($resultado['ok'], $resultado['message']);
    }

    public function test_autorizacao_de_nao_vendedor_e_recusada_e_erro_da_troca_marca_erro(): void
    {
        $this->fakeTikTok(token: Http::response(['code' => 0, 'message' => 'success', 'data' => $this->dadosToken(userType: 1)]));
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');

        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $this->iniciarAutorizacao($loja));

        $this->assertFalse($resultado['ok']);
        $this->assertNull($loja->fresh()->tiktok->access_token);

        Http::fake(['auth.tiktok-shops.com/api/v2/token/get*' => Http::response(['code' => 105001, 'message' => 'invalid auth code app_secret='.self::SECRET])]);
        $outra = $this->criarLojaComCredenciais(2, 'LOJA B');
        $erro = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-2', $this->iniciarAutorizacao($outra));

        $this->assertFalse($erro['ok']);
        $this->assertStringNotContainsString(self::SECRET, $erro['message']);
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $outra->fresh()->tiktok->status);
    }

    public function test_escopo_faltando_e_sinalizado(): void
    {
        $dados = $this->dadosToken();
        $dados['granted_scopes'] = array_values(array_diff($dados['granted_scopes'], ['seller.finance.info']));
        $this->fakeTikTok(token: Http::response(['code' => 0, 'message' => 'success', 'data' => $dados]));

        $loja = $this->criarLojaConectada();

        $this->assertSame(['seller.finance.info'], app(LojaVirtualTiktokService::class)->resumo($loja)['escopos_faltando']);
    }

    public function test_token_vigente_nao_renova_e_vencido_renova_uma_vez_com_rotacao(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        $cliente = app(TiktokApiClient::class);

        $this->assertTrue($cliente->tokenValido($loja->tiktok)['ok']);
        Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'token/refresh'));

        $loja->tiktok->forceFill(['access_expira_em' => now()->subHour()])->save();

        $primeira = $cliente->tokenValido($loja->fresh()->tiktok);
        $segunda = $cliente->tokenValido($loja->fresh()->tiktok);

        $this->assertTrue($primeira['ok']);
        $this->assertSame('TTP_ACCESS_2', $primeira['token']);
        $this->assertSame('TTP_ACCESS_2', $segunda['token']);
        $this->assertSame('TTP_REFRESH_2', $loja->fresh()->tiktok->refresh_token);

        // troca de código + lojas autorizadas (conexão) + UMA renovação, apesar de 2 pedidos de token.
        Http::assertSentCount(3);
    }

    public function test_refresh_recusado_marca_reautorizar_e_bloqueia_chamadas(): void
    {
        $this->fakeTikTok(refresh: Http::response(['code' => 105002, 'message' => 'expired', 'data' => []]));
        $loja = $this->criarLojaConectada();
        $loja->tiktok->forceFill(['access_expira_em' => now()->subHour()])->save();

        $resposta = app(TiktokApiClient::class)->executar($loja->fresh()->tiktok, 'GET', '/authorization/202309/shops');

        $this->assertFalse($resposta['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_REAUTORIZAR, $loja->fresh()->tiktok->status);

        $outra = app(LojaVirtualTiktokService::class)->testar($loja->fresh());
        $this->assertFalse($outra['ok']);
        $this->assertStringContainsString('Conecte novamente', $outra['message']);

        // Reconectar é permitido a partir de "reautorizar".
        $this->assertTrue(app(LojaVirtualTiktokService::class)->conectar($loja->fresh())['ok']);
    }

    public function test_erro_transitorio_na_renovacao_nao_exige_reautorizacao(): void
    {
        $this->fakeTikTok(refresh: Http::response('erro', 503));
        $loja = $this->criarLojaConectada();
        $loja->tiktok->forceFill(['access_expira_em' => now()->subHour()])->save();

        $resposta = app(TiktokApiClient::class)->executar($loja->fresh()->tiktok, 'GET', '/authorization/202309/shops');

        $this->assertFalse($resposta['ok']);
        $this->assertTrue($resposta['transitorio']);
        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $loja->fresh()->tiktok->status);
    }

    public function test_rotas_de_loja_injetam_shop_cipher_e_assinam_com_o_corpo(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaConectada();
        Http::fake(['open-api.tiktokglobalshop.com/*' => Http::response(['code' => 0, 'message' => 'Success', 'data' => ['total_count' => 3]])]);

        $json = '{"page_size":10,"texto":"açaí/ok"}';
        $resposta = app(TiktokApiClient::class)->executar(
            $loja->tiktok,
            'POST',
            '/product/202309/products/search',
            ['page_size' => 10],
            ['page_size' => 10, 'texto' => 'açaí/ok'],
        );

        $this->assertTrue($resposta['ok'], $resposta['message']);
        $this->assertSame(3, $resposta['data']['total_count']);

        Http::assertSent(function (Request $r) use ($json): bool {
            if (! str_contains($r->url(), '/product/202309/products/search')) {
                return false;
            }

            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $sign = $q['sign'];
            unset($q['sign']);

            return $q['shop_cipher'] === 'ROW_cipher'
                && $r->body() === $json
                && $sign === TiktokSigner::assinar('/product/202309/products/search', $q, self::SECRET, $json)
                && $r->header('x-tts-access-token') === ['TTP_ACCESS_1'];
        });
    }

    public function test_rota_de_loja_exige_loja_selecionada_e_nao_roda_desconectada(): void
    {
        $dados = $this->shopsFake() + [1 => ['id' => '7000000000000002', 'name' => 'Outra', 'region' => 'BR', 'code' => 'X', 'cipher' => 'C2', 'seller_type' => 'LOCAL']];
        $this->fakeTikTok(shops: Http::response(['code' => 0, 'message' => 'Success', 'data' => ['shops' => $dados]]));
        $loja = $this->criarLojaConectada();

        $this->assertNull($loja->tiktok->shop_id, 'com 2 lojas autorizadas o usuário precisa escolher');
        Http::assertSentCount(2);

        $semLoja = app(TiktokApiClient::class)->executar($loja->tiktok, 'GET', '/order/202309/orders');
        $this->assertFalse($semLoja['ok']);
        $this->assertStringContainsString('Selecione a loja', $semLoja['message']);

        $this->assertFalse(app(LojaVirtualTiktokService::class)->selecionarLoja($loja, '999')['ok']);
        $this->assertTrue(app(LojaVirtualTiktokService::class)->selecionarLoja($loja, '7000000000000002')['ok']);
        $this->assertSame('C2', $loja->fresh()->tiktok->shopCipher());

        app(LojaVirtualTiktokService::class)->desvincular($loja->fresh());
        $this->assertFalse(app(TiktokApiClient::class)->executar($loja->fresh()->tiktok, 'GET', '/authorization/202309/shops')['ok']);
    }

    public function test_mesma_loja_tiktok_nao_liga_em_duas_lojas_do_erp(): void
    {
        $this->fakeTikTok();
        $lojaA = $this->criarLojaConectada(1, 'LOJA A');
        $lojaB = $this->criarLojaComCredenciais(2, 'LOJA B');

        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-9', $this->iniciarAutorizacao($lojaB));

        $this->assertFalse($resultado['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $lojaB->fresh()->tiktok->status);
        $this->assertNull($lojaB->fresh()->tiktok->shop_id);
        $this->assertSame('7000000000000001', $lojaA->fresh()->tiktok->shop_id);
    }

    public function test_falha_de_rede_nao_vaza_app_secret_em_mensagem_nem_log(): void
    {
        Log::spy();
        Http::fake(function (): never {
            throw new ConnectionException('cURL error 6 for https://auth.tiktok-shops.com/api/v2/token/get?app_secret='.self::SECRET);
        });

        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $this->iniciarAutorizacao($loja));

        $this->assertFalse($resultado['ok']);
        $this->assertStringNotContainsString(self::SECRET, $resultado['message']);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $mensagem, array $contexto = []): bool => ! str_contains(json_encode($contexto), self::SECRET)
        );
    }

    public function test_pendente_esquecido_expira_no_polling_local(): void
    {
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $servico = app(LojaVirtualTiktokService::class);
        $this->iniciarAutorizacao($loja);

        $this->assertSame('pendente', $servico->statusPendente($loja->fresh())['data']['status']);

        $loja->tiktok->forceFill(['oauth_state_expira_em' => now()->subMinute()])->save();

        $this->assertFalse($servico->statusPendente($loja->fresh())['ok']);
        $this->assertSame(LojaVirtualTiktok::STATUS_ERRO, $loja->fresh()->tiktok->status);
    }

    public function test_callback_conclui_a_autorizacao_e_recusa_state_invalido(): void
    {
        $this->fakeTikTok();
        $loja = $this->criarLojaComCredenciais(1, 'LOJA A');
        $state = $this->iniciarAutorizacao($loja);

        $this->get('/integracoes/tiktok/callback?code=CODE-1&state='.$state)
            ->assertOk()
            ->assertSee('Conta TikTok Shop autorizada');

        $this->assertSame(LojaVirtualTiktok::STATUS_CONECTADA, $loja->fresh()->tiktok->status);

        $this->get('/integracoes/tiktok/callback?code=CODE-1&state='.$state)->assertStatus(422);
        $this->get('/integracoes/tiktok/callback?code=abc&state=xyz')->assertStatus(422);
        $this->get('/integracoes/tiktok/callback?error=auth_denied&code=null')->assertStatus(422)->assertSee('recusada');
    }

    // ------------------------------------------------------------------ helpers

    private function iniciarAutorizacao(LojaVirtual $loja): string
    {
        $resultado = app(LojaVirtualTiktokService::class)->conectar($loja->fresh());
        $this->assertTrue($resultado['ok'], $resultado['message']);

        parse_str((string) parse_url($resultado['data']['authorize_url'], PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    private function criarLojaComCredenciais(int $empresaId = 1, string $nome = 'LOJA A'): LojaVirtual
    {
        $loja = $this->criarLojaTiktok($empresaId, $nome);
        $resultado = app(LojaVirtualTiktokService::class)->salvarCredenciais($loja, 'APPKEY1', self::SECRET, 'SVC123');
        $this->assertTrue($resultado['ok'], $resultado['message']);

        return $loja->fresh();
    }

    private function criarLojaConectada(int $empresaId = 1, string $nome = 'LOJA A'): LojaVirtual
    {
        $loja = $this->criarLojaComCredenciais($empresaId, $nome);
        $resultado = app(LojaVirtualTiktokService::class)->concluirAutorizacao('CODE-1', $this->iniciarAutorizacao($loja));
        $this->assertTrue($resultado['ok'], $resultado['message']);

        return $loja->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function dadosToken(int $userType = 0, string $access = 'TTP_ACCESS_1', string $refresh = 'TTP_REFRESH_1'): array
    {
        return [
            'access_token' => $access,
            'access_token_expire_in' => time() + 7 * 86400,
            'refresh_token' => $refresh,
            'refresh_token_expire_in' => time() + 365 * 86400,
            'open_id' => 'OPENID-1',
            'seller_name' => 'Vendedor Teste',
            'seller_base_region' => 'BR',
            'user_type' => $userType,
            'granted_scopes' => TiktokConfig::escopos(),
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function shopsFake(): array
    {
        return [[
            'id' => '7000000000000001', 'name' => 'Loja Teste BR', 'region' => 'BR',
            'code' => 'BRLOJA0001', 'cipher' => 'ROW_cipher', 'seller_type' => 'LOCAL',
        ]];
    }

    private function fakeTikTok($token = null, $refresh = null, $shops = null): void
    {
        Http::fake([
            'auth.tiktok-shops.com/api/v2/token/get*' => $token ?? Http::response([
                'code' => 0, 'message' => 'success', 'data' => $this->dadosToken(),
            ]),
            'auth.tiktok-shops.com/api/v2/token/refresh*' => $refresh ?? Http::response([
                'code' => 0, 'message' => 'success', 'data' => $this->dadosToken(access: 'TTP_ACCESS_2', refresh: 'TTP_REFRESH_2'),
            ]),
            'open-api.tiktokglobalshop.com/authorization/202309/shops*' => $shops ?? Http::response([
                'code' => 0, 'message' => 'Success', 'data' => ['shops' => $this->shopsFake()],
            ]),
        ]);
    }

    private function criarLojaTiktok(int $empresaId, string $nome): LojaVirtual
    {
        return $this->criarLoja($empresaId, $nome, LojaVirtual::PLATAFORMA_TIKTOK_SHOP);
    }

    private function criarLojaSite(int $empresaId): LojaVirtual
    {
        return $this->criarLoja($empresaId, 'SITE', LojaVirtual::PLATAFORMA_SITE);
    }

    private function criarLoja(int $empresaId, string $nome, string $plataforma): LojaVirtual
    {
        if (! DB::table('empresas')->where('id', $empresaId)->exists()) {
            DB::table('empresas')->insert(['id' => $empresaId, 'nome' => 'EMPRESA '.$empresaId, 'created_at' => now(), 'updated_at' => now()]);
        }

        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => $empresaId, 'nome' => $nome, 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
        $loja->plataforma = $plataforma;
        $loja->credencial = str_repeat('x', 48);
        $loja->save();

        return $loja->fresh();
    }
}
