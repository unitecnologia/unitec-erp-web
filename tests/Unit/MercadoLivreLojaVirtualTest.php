<?php

namespace Tests\Unit;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualMeli;
use App\Support\MercadoLivre\LojaVirtualMeliService;
use App\Support\MercadoLivre\MeliApiClient;
use App\Support\MercadoLivre\MeliOAuthService;
use App\Support\MercadoLivre\MeliOrderIngestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Mercado Livre dentro de Lojas Virtuais: migração das configurações da empresa, conexão (hub e OAuth direto),
 * renovação de token e identificação da loja pelo webhook. Schema mínimo em SQLite :memory:, sem rede real.
 */
class MercadoLivreLojaVirtualTest extends TestCase
{
    private const SEGREDO = 'SEGREDO-ML-FICTICIO';

    private const TOKEN = 'APP_USR-token-ficticio-123';

    private const REFRESH = 'TG-refresh-ficticio-456';

    protected function setUp(): void
    {
        parent::setUp();

        config(['meli.oauth_state_ttl_minutes' => 15, 'app.url' => 'https://cliente.exemplo.com']);
        Cache::flush();

        foreach (['forca_vendas_orders', 'loja_virtual_meli', 'lojas_virtuais', 'estoques', 'empresas'] as $tabela) {
            Schema::dropIfExists($tabela);
        }

        Schema::create('empresas', function (Blueprint $table): void {
            $table->id();
            $table->string('nome')->nullable();
            $table->boolean('param_meli_habilitar')->default(false);
            $table->boolean('param_meli_is_hub')->default(false);
            $table->text('param_meli_client_id')->nullable();
            $table->text('param_meli_client_secret')->nullable();
            $table->text('param_meli_redirect_uri')->nullable();
            $table->text('param_meli_app_url')->nullable();
            $table->text('param_meli_hub_url')->nullable();
            $table->string('param_meli_user_id', 32)->nullable();
            $table->string('param_meli_nickname', 120)->nullable();
            $table->text('param_meli_access_token')->nullable();
            $table->text('param_meli_refresh_token')->nullable();
            $table->timestamp('param_meli_token_expires_at')->nullable();
            $table->timestamp('param_meli_vinculado_em')->nullable();
            $table->timestamps();
        });

        Schema::create('estoques', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('codigo', 20)->nullable();
            $table->boolean('ativo')->default(true);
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
            $table->string('plataforma', 20)->default('site');
            $table->timestamp('catalogo_sincronizado_em')->nullable();
            $table->string('catalogo_assinatura', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('forca_vendas_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('meli_order_id')->nullable();
            $table->string('status')->nullable();
        });

        $this->migration()->up();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_12_150000_move_mercado_livre_to_lojas_virtuais.php');
    }

    /** @param  array<string, mixed>  $extra */
    private function empresa(int $id, array $extra = []): int
    {
        DB::table('empresas')->insert(array_merge(['id' => $id, 'nome' => 'EMPRESA '.$id], $extra));

        return $id;
    }

    private function lojaMeli(int $empresaId = 1, bool $ativo = true, array $meli = []): LojaVirtual
    {
        DB::table('empresas')->insertOrIgnore(['id' => $empresaId, 'nome' => 'EMPRESA '.$empresaId]);

        $loja = LojaVirtual::query()->create([
            'empresa_id' => $empresaId,
            'nome' => 'ML '.$empresaId,
            'url' => LojaVirtual::MERCADO_LIVRE_URL_PADRAO,
            'credencial' => 'x',
            'ativo' => $ativo,
            'plataforma' => LojaVirtual::PLATAFORMA_MERCADO_LIVRE,
        ]);

        $loja->meli()->create($meli);

        return $loja->fresh('meli');
    }

    // ───────────────────────── Migração ─────────────────────────

    public function test_migracao_copia_configuracao_credenciais_tokens_e_vinculo_da_empresa(): void
    {
        DB::table('estoques')->insert([['empresa_id' => 7, 'codigo' => '002', 'ativo' => true], ['empresa_id' => 7, 'codigo' => '001', 'ativo' => true]]);
        $this->empresa(7, [
            'param_meli_habilitar' => true,
            'param_meli_client_id' => '123456789',
            'param_meli_client_secret' => self::SEGREDO,
            'param_meli_redirect_uri' => 'https://cliente.exemplo.com/admin/meli/oauth/callback',
            'param_meli_app_url' => 'HTTPS://CLIENTE.EXEMPLO.COM/',
            'param_meli_hub_url' => 'HTTPS://UNITECNOLOGIASC.COM.BR',
            'param_meli_user_id' => '555111',
            'param_meli_nickname' => 'Loja do João',
            'param_meli_access_token' => self::TOKEN,
            'param_meli_refresh_token' => self::REFRESH,
            'param_meli_token_expires_at' => '2026-12-12 10:00:00',
            'param_meli_vinculado_em' => '2026-12-01 09:30:00',
        ]);
        // Empresa só com os padrões antigos (nunca configurou ML): não vira loja.
        $this->empresa(8, ['param_meli_app_url' => 'HTTP://127.0.0.1:8000', 'param_meli_hub_url' => 'HTTPS://UNITECNOLOGIASC.COM.BR']);

        $this->migration()->up();

        $this->assertSame(1, LojaVirtual::query()->count());

        $loja = LojaVirtual::query()->with('meli')->firstOrFail();
        $this->assertSame(LojaVirtual::PLATAFORMA_MERCADO_LIVRE, $loja->plataforma);
        $this->assertSame(7, (int) $loja->empresa_id);
        $this->assertTrue($loja->ativo, 'habilitar vira ativa');
        $this->assertSame('MERCADO LIVRE - LOJA DO JOÃO', $loja->nome);
        $this->assertSame(LojaVirtual::MERCADO_LIVRE_URL_PADRAO, $loja->url);
        $this->assertSame(DB::table('estoques')->where('codigo', '001')->value('id'), $loja->estoque_id);

        $meli = $loja->meli;
        $this->assertSame('123456789', $meli->client_id);
        $this->assertSame(self::SEGREDO, $meli->client_secret);
        $this->assertSame(self::TOKEN, $meli->access_token);
        $this->assertSame(self::REFRESH, $meli->refresh_token);
        $this->assertSame('555111', $meli->user_id);
        $this->assertSame('Loja do João', $meli->nickname);
        $this->assertSame('https://cliente.exemplo.com', $meli->app_url);
        $this->assertSame('https://unitecnologiasc.com.br', $meli->hub_url);
        $this->assertSame('https://cliente.exemplo.com/admin/meli/oauth/callback', $meli->redirect_uri);
        $this->assertSame('2026-12-12 10:00:00', $meli->token_expires_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 09:30:00', $meli->vinculado_em->format('Y-m-d H:i:s'));
        $this->assertTrue($meli->estaConectada());

        // Segredo e tokens ficam cifrados no banco.
        $bruto = (array) DB::table('loja_virtual_meli')->first();
        foreach (['client_secret', 'access_token', 'refresh_token'] as $campo) {
            $this->assertNotEmpty($bruto[$campo]);
            $this->assertStringNotContainsString(self::SEGREDO, (string) $bruto[$campo]);
            $this->assertStringNotContainsString(self::TOKEN, (string) $bruto[$campo]);
        }

        // Colunas antigas ficam intactas (cópia de segurança).
        $this->assertSame(self::TOKEN, DB::table('empresas')->where('id', 7)->value('param_meli_access_token'));
        $this->assertSame(1, (int) DB::table('empresas')->where('id', 7)->value('param_meli_habilitar'));
    }

    public function test_migracao_e_idempotente_e_preserva_hub_so_com_credenciais(): void
    {
        $this->empresa(1, [
            'param_meli_is_hub' => true,
            'param_meli_client_id' => '999',
            'param_meli_client_secret' => self::SEGREDO,
        ]);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, LojaVirtual::query()->count());
        $this->assertSame(1, LojaVirtualMeli::query()->count());

        $loja = LojaVirtual::query()->with('meli')->firstOrFail();
        $this->assertFalse($loja->ativo, 'sem habilitar, loja inativa');
        $this->assertSame('MERCADO LIVRE', $loja->nome);
        $this->assertTrue($loja->meli->is_hub);
        $this->assertFalse($loja->meli->estaConectada());
        $this->assertSame(self::SEGREDO, $loja->meli->client_secret);
        $this->assertNull($loja->estoque_id);
    }

    public function test_migracao_nao_toca_lojas_de_outras_plataformas(): void
    {
        $this->empresa(1);
        $site = LojaVirtual::query()->create(['empresa_id' => 1, 'nome' => 'SITE', 'url' => 'https://x.com', 'credencial' => 'c']);
        DB::table('empresas')->where('id', 1)->update(['param_meli_habilitar' => true, 'param_meli_client_id' => '1']);

        $this->migration()->up();

        $this->assertSame(2, LojaVirtual::query()->count());
        $this->assertSame('site', $site->fresh()->plataforma);
    }

    // ───────────────────────── Configuração ─────────────────────────

    public function test_configuracao_valida_cifra_o_secret_e_nao_o_expoe(): void
    {
        $loja = $this->lojaMeli();
        $servico = app(LojaVirtualMeliService::class);

        $this->assertFalse($servico->salvarConfig($loja, ['client_secret' => 'curto'])['ok']);
        $this->assertFalse($servico->salvarConfig($loja, ['app_url' => 'ftp://x'])['ok']);
        $this->assertFalse($servico->salvarConfig($loja, ['hub_url' => 'nao é url'])['ok']);
        $this->assertFalse($servico->salvarConfig($this->lojaSite(), ['client_id' => '1'])['ok']);

        $ok = $servico->salvarConfig($loja, [
            'is_hub' => true,
            'app_url' => 'https://cliente.exemplo.com/',
            'hub_url' => 'https://hub.exemplo.com',
            'client_id' => '123',
            'client_secret' => self::SEGREDO,
            'redirect_uri' => 'http://127.0.0.1:8000/admin/meli/oauth/callback',
        ]);
        $this->assertTrue($ok['ok'], $ok['message']);

        $meli = $loja->fresh('meli')->meli;
        $this->assertSame(self::SEGREDO, $meli->client_secret);
        $this->assertStringNotContainsString(self::SEGREDO, (string) DB::table('loja_virtual_meli')->value('client_secret'));
        $this->assertSame('https://cliente.exemplo.com', $meli->app_url);
        // redirect para localhost não serve ao ML: é trocado pelo calculado a partir do APP URL.
        $this->assertSame('https://cliente.exemplo.com/admin/meli/oauth/callback', $meli->redirect_uri);

        // Secret em branco mantém o salvo.
        $servico->salvarConfig($loja->fresh('meli'), ['client_id' => '456', 'client_secret' => '']);
        $this->assertSame(self::SEGREDO, $loja->fresh('meli')->meli->client_secret);
        $this->assertSame('456', $loja->fresh('meli')->meli->client_id);

        $resumo = $servico->resumo($loja->fresh('meli'));
        $this->assertTrue($resumo['tem_secret']);
        $this->assertStringNotContainsString(self::SEGREDO, json_encode($resumo));
        $this->assertArrayNotHasKey('client_secret', $loja->fresh('meli')->meli->toArray());
    }

    // ───────────────────────── Conexão ─────────────────────────

    public function test_oauth_direto_no_servidor_hub_gera_link_com_pkce_e_conclui_conexao(): void
    {
        $loja = $this->lojaMeli(1, false, [
            'is_hub' => true, 'client_id' => '123', 'client_secret' => self::SEGREDO,
            'app_url' => 'https://cliente.exemplo.com', 'hub_url' => 'https://cliente.exemplo.com',
        ]);

        $iniciar = fn (): array => app(LojaVirtualMeliService::class)->iniciar($loja->fresh('meli'), 77);
        $resultado = $iniciar();

        $this->assertTrue($resultado['ok'], $resultado['message']);
        $this->assertSame('redirect', $resultado['data']['tipo']);

        $partes = parse_url($resultado['data']['url']);
        parse_str($partes['query'], $query);
        $this->assertSame('auth.mercadolivre.com.br', $partes['host']);
        $this->assertSame('123', $query['client_id']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://cliente.exemplo.com/admin/meli/oauth/callback', $query['redirect_uri']);

        Http::fake([
            'https://api.mercadolibre.com/oauth/token' => Http::response(['access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'expires_in' => 21600]),
            'https://api.mercadolibre.com/users/me' => Http::response(['id' => 555111, 'nickname' => 'LOJADOJOAO']),
        ]);

        $oauth = app(MeliOAuthService::class);

        // Outro usuário logado não conclui a autorização iniciada pelo usuário 77 (e o state é descartado).
        $this->assertFalse($oauth->completeAuthorization('CODE', $query['state'], 99)['ok']);
        Http::assertNothingSent();

        parse_str(parse_url($iniciar()['data']['url'], PHP_URL_QUERY), $query);
        $concluido = $oauth->completeAuthorization('CODE', $query['state'], 77);
        $this->assertTrue($concluido['ok'], $concluido['message']);
        $this->assertSame((int) $loja->id, $concluido['data']['loja_virtual_id']);

        // O state só vale uma vez.
        $this->assertFalse($oauth->completeAuthorization('CODE', $query['state'], 77)['ok']);

        $this->assertTrue(app(LojaVirtualMeliService::class)->registrarConexao($loja, [
            'user_id' => $concluido['data']['user_id'],
            'nickname' => $concluido['data']['nickname'],
            'access_token' => $concluido['data']['access_token'],
            'refresh_token' => $concluido['data']['refresh_token'],
            'expires_at' => $concluido['data']['expires_at'],
        ])['ok']);

        $loja = $loja->fresh('meli');
        $this->assertTrue($loja->ativo, 'conectar habilita a loja');
        $this->assertSame('555111', $loja->meli->user_id);
        $this->assertSame(self::TOKEN, $loja->meli->access_token);

        Http::assertSent(fn (Request $r): bool => $r->url() === 'https://api.mercadolibre.com/oauth/token' && $r['code_verifier'] !== '' && $r['client_secret'] === self::SEGREDO);
    }

    public function test_conexao_via_hub_cria_pareamento_e_conclui_no_poll(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('https://cliente.exemplo.com/admin/lojas-virtuais'));

        $loja = $this->lojaMeli(1, false, ['app_url' => 'https://cliente.exemplo.com', 'hub_url' => 'https://hub.exemplo.com']);
        $empresaId = (int) $loja->empresa_id;

        Http::fake([
            'https://hub.exemplo.com/api/meli/hub/pair' => Http::response(['ok' => true, 'data' => ['uuid' => 'uuid-1', 'connect_url' => 'https://hub.exemplo.com/meli/hub/connect?pair=uuid-1']]),
            'https://hub.exemplo.com/api/meli/hub/pair/uuid-1' => Http::sequence()
                ->push(['ok' => true, 'data' => ['status' => 'pending']])
                ->push(['ok' => true, 'data' => ['status' => 'authorized', 'meli_user_id' => '555111', 'nickname' => 'LOJADOJOAO', 'access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'token_expires_at' => '2026-12-12T20:00:00-03:00']]),
        ]);

        $servico = app(LojaVirtualMeliService::class);
        $inicio = $servico->iniciar($loja, 1);

        $this->assertTrue($inicio['ok'], $inicio['message']);
        $this->assertSame('pareamento', $inicio['data']['tipo']);
        $this->assertSame('uuid-1', $inicio['data']['uuid']);
        Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/api/meli/hub/pair') && (int) $r['empresa_id'] === $empresaId);

        $pendente = $servico->consultarPareamento($loja, 'uuid-1');
        $this->assertSame('pending', $pendente['data']['status']);
        $this->assertFalse($loja->fresh('meli')->meli->estaConectada());

        $autorizado = $servico->consultarPareamento($loja, 'uuid-1');
        $this->assertTrue($autorizado['ok'], $autorizado['message']);
        $this->assertSame('authorized', $autorizado['data']['status']);

        $loja = $loja->fresh('meli');
        $this->assertTrue($loja->ativo);
        $this->assertSame('555111', $loja->meli->user_id);
        $this->assertSame(self::REFRESH, $loja->meli->refresh_token);
        $this->assertNotNull($loja->meli->vinculado_em);
    }

    public function test_conexao_pelo_localhost_e_recusada_com_mensagem(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('http://127.0.0.1:8000/admin/lojas-virtuais'));
        $loja = $this->lojaMeli(1, false, ['app_url' => 'http://127.0.0.1:8000', 'hub_url' => 'https://hub.exemplo.com']);

        Http::fake();
        $resultado = app(LojaVirtualMeliService::class)->iniciar($loja, 1);

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('localhost', $resultado['message']);
        Http::assertNothingSent();
    }

    public function test_mesma_conta_ml_nao_conecta_em_duas_lojas_e_desvincular_limpa_tudo(): void
    {
        $a = $this->lojaMeli(1);
        $b = $this->lojaMeli(2);
        $servico = app(LojaVirtualMeliService::class);
        $dados = ['user_id' => '555111', 'nickname' => 'X', 'access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'expires_at' => now()->addHours(6)];

        $this->assertTrue($servico->registrarConexao($a, $dados)['ok']);
        $recusa = $servico->registrarConexao($b, $dados);
        $this->assertFalse($recusa['ok']);
        $this->assertFalse($b->fresh('meli')->meli->estaConectada());
        $this->assertFalse($servico->registrarConexao($b, array_merge($dados, ['access_token' => '']))['ok']);

        $this->assertTrue($servico->desvincular($a->fresh('meli'))['ok']);
        $a = $a->fresh('meli');
        $this->assertFalse($a->ativo);
        $this->assertNull($a->meli->access_token);
        $this->assertNull($a->meli->refresh_token);
        $this->assertNull($a->meli->user_id);
        $this->assertNull($a->meli->vinculado_em);

        // Liberada, a conta pode ser conectada na outra loja.
        $this->assertTrue($servico->registrarConexao($b, $dados)['ok']);
    }

    public function test_testar_conexao_usa_o_token_da_loja(): void
    {
        $loja = $this->lojaMeli(1, true, ['access_token' => self::TOKEN, 'token_expires_at' => now()->addHours(5)]);
        Http::fake(['https://api.mercadolibre.com/users/me' => Http::response(['id' => 1, 'nickname' => 'LOJADOJOAO'])]);

        $ok = app(LojaVirtualMeliService::class)->testar($loja);

        $this->assertTrue($ok['ok']);
        $this->assertStringContainsString('LOJADOJOAO', $ok['message']);
        Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer '.self::TOKEN));

        $this->assertFalse(app(LojaVirtualMeliService::class)->testar($this->lojaMeli(2))['ok'], 'sem token');
    }

    // ───────────────────────── Tokens ─────────────────────────

    public function test_token_valido_nao_renova_e_vencido_renova_uma_vez_com_rotacao(): void
    {
        Http::fake(['https://api.mercadolibre.com/oauth/token' => Http::response(['access_token' => 'NOVO-TOKEN', 'refresh_token' => 'NOVO-REFRESH', 'expires_in' => 21600])]);

        $valida = $this->lojaMeli(1, true, ['client_id' => '1', 'client_secret' => self::SEGREDO, 'access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'token_expires_at' => now()->addHours(2)]);
        $this->assertSame(self::TOKEN, app(MeliApiClient::class)->accessTokenFor($valida->meli));
        Http::assertNothingSent();

        $vencida = $this->lojaMeli(2, true, ['client_id' => '1', 'client_secret' => self::SEGREDO, 'access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'token_expires_at' => now()->subMinute()]);
        $this->assertSame('NOVO-TOKEN', app(MeliApiClient::class)->accessTokenFor($vencida->meli));
        $this->assertSame('NOVO-TOKEN', app(MeliApiClient::class)->accessTokenFor($vencida->fresh('meli')->meli), 'segunda chamada usa o token já renovado');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === self::REFRESH && $r['client_secret'] === self::SEGREDO);

        $meli = $vencida->fresh('meli')->meli;
        $this->assertSame('NOVO-REFRESH', $meli->refresh_token);
        $this->assertTrue($meli->token_expires_at->isFuture());
    }

    public function test_renovacao_recusada_ou_sem_credenciais_nao_devolve_token(): void
    {
        Http::fake(['https://api.mercadolibre.com/oauth/token' => Http::response(['message' => 'invalid_grant'], 400)]);

        $recusada = $this->lojaMeli(1, true, ['client_id' => '1', 'client_secret' => self::SEGREDO, 'access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'token_expires_at' => now()->subHour()]);
        $this->assertNull(app(MeliApiClient::class)->accessTokenFor($recusada->meli));
        $this->assertSame(self::REFRESH, $recusada->fresh('meli')->meli->refresh_token, 'refresh preservado');

        $semCredenciais = $this->lojaMeli(2, true, ['access_token' => self::TOKEN, 'refresh_token' => self::REFRESH, 'token_expires_at' => now()->subHour()]);
        $this->assertNull(app(MeliApiClient::class)->accessTokenFor($semCredenciais->meli));

        Http::assertSentCount(1);
    }

    // ───────────────────────── Webhook / pedidos ─────────────────────────

    public function test_webhook_identifica_a_loja_pela_conta_ml_e_respeita_ativa(): void
    {
        $ingest = app(MeliOrderIngestService::class);

        $this->assertFalse($ingest->ingestNotification('orders_v2', '/orders/1', '')['ok']);
        $this->assertStringContainsString('Nenhuma loja', $ingest->ingestNotification('orders_v2', '/orders/1', '999')['message']);

        $inativa = $this->lojaMeli(1, false, ['user_id' => '555111', 'access_token' => self::TOKEN, 'token_expires_at' => now()->addHours(3)]);
        $desabilitada = $ingest->ingestNotification('orders_v2', '/orders/1', '555111');
        $this->assertFalse($desabilitada['ok']);
        $this->assertStringContainsString('desabilitada', $desabilitada['message']);

        $inativa->forceFill(['ativo' => true])->save();
        Http::fake(['https://api.mercadolibre.com/orders/1' => Http::response(['id' => 1, 'status' => 'cancelled'])]);

        $ignorado = $ingest->ingestNotification('orders_v2', '/orders/1', '555111');
        $this->assertTrue($ignorado['ok'], $ignorado['message']);
        $this->assertStringContainsString('ignorado', $ignorado['message']);
        Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer '.self::TOKEN));

        $semPedido = $ingest->ingestNotification('questions', '/questions/9', '555111');
        $this->assertTrue($semPedido['ok']);
        $this->assertStringContainsString('ignorada', $semPedido['message']);
    }

    public function test_webhook_sem_token_na_loja_nao_acha_conta(): void
    {
        $this->lojaMeli(1, true, ['user_id' => '555111']); // desvinculada: sem access_token

        $resultado = app(MeliOrderIngestService::class)->ingestNotification('orders_v2', '/orders/1', '555111');

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('Nenhuma loja', $resultado['message']);
    }

    public function test_comando_de_sincronizacao_percorre_so_lojas_ml_ativas_conectadas(): void
    {
        $this->artisan('erp:meli-sync-orders')->expectsOutputToContain('Nenhuma loja virtual com Mercado Livre conectado')->assertSuccessful();

        $this->lojaMeli(1, false, ['user_id' => '10', 'access_token' => self::TOKEN]); // inativa
        $this->lojaMeli(2, true); // sem token
        $this->artisan('erp:meli-sync-orders')->expectsOutputToContain('Nenhuma loja virtual')->assertSuccessful();

        $this->lojaMeli(3, true, ['user_id' => '555111', 'access_token' => self::TOKEN, 'token_expires_at' => now()->addHours(3)]);
        Http::fake([
            'https://api.mercadolibre.com/orders/search*' => Http::response(['results' => [['id' => 77]]]),
            'https://api.mercadolibre.com/orders/77' => Http::response(['id' => 77, 'status' => 'cancelled']),
        ]);

        $this->artisan('erp:meli-sync-orders', ['--empresa' => 3])->expectsOutputToContain('Novos pedidos: 0')->assertSuccessful();

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), '/orders/search') && $r['seller'] === '555111');
    }

    private function lojaSite(): LojaVirtual
    {
        $this->empresa(50);

        return LojaVirtual::query()->create(['empresa_id' => 50, 'nome' => 'SITE', 'url' => 'https://x.com', 'credencial' => 'c']);
    }
}
