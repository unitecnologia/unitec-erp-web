<?php

namespace Tests\Unit;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\Product;
use App\Support\TikTokShop\LojaVirtualTiktokProdutosService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * TikTok Shop — Etapa 2 (produtos, preço e estoque). SQLite :memory: com schema mínimo;
 * credenciais fictícias e nenhuma chamada real (Http::fake).
 */
class TiktokProdutosTest extends TestCase
{
    private LojaVirtual $loja;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>}> */
    private array $chamadas = [];

    /** @var array<string, array<string, mixed>> */
    private array $remoto = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['tiktok.sync_max_produtos' => 100]);

        foreach (['loja_virtual_tiktok', 'loja_virtual_produtos', 'estoque_reservas', 'products', 'lojas_virtuais', 'empresas'] as $tabela) {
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

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo')->nullable();
            $table->string('codigo_barras')->nullable();
            $table->string('referencia')->nullable();
            $table->string('descricao')->nullable();
            $table->string('unidade')->nullable();
            $table->string('marca')->nullable();
            $table->string('grupo')->nullable();
            $table->boolean('ativo')->default(true);
            $table->string('foto_path')->nullable();
            $table->boolean('usa_tab_preco')->default(false);
            $table->decimal('preco_venda', 12, 2)->default(0);
            $table->decimal('preco_atacado', 12, 2)->default(0);
            $table->decimal('preco_especial', 12, 2)->default(0);
            $table->decimal('estoque', 12, 3)->default(0);
            $table->timestamps();
        });

        Schema::create('loja_virtual_produtos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('loja_virtual_id');
            $table->unsignedBigInteger('product_id');
            $table->boolean('ativo')->default(true);
            $table->unsignedInteger('ordem')->default(0);
            $table->timestamps();
            $table->unique(['loja_virtual_id', 'product_id']);
        });

        Schema::create('estoque_reservas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('estoque_id')->nullable();
            $table->string('status', 20)->default('ativa');
            $table->decimal('quantidade', 12, 3)->default(0);
            $table->timestamps();
        });

        (require database_path('migrations/2026_12_12_130100_add_tiktok_to_lojas_virtuais.php'))->up();
        (require database_path('migrations/2026_12_12_200000_add_vinculo_externo_to_loja_virtual_produtos.php'))->up();

        DB::table('empresas')->insert(['id' => 1, 'nome' => 'EMPRESA', 'created_at' => now(), 'updated_at' => now()]);

        $this->loja = $this->criarLojaConectada();
        $this->chamadas = [];
        $this->remoto = [];
    }

    public function test_vincula_automaticamente_pelo_sku_sem_duplicar_e_sem_ambiguidade(): void
    {
        $a = $this->produto('A1', 10.0, 5);
        $b = $this->produto('B2', 20.0, 5, referencia: 'REF-B2');
        $c = $this->produto('C3', 30.0, 5);
        $d = $this->produto('D4', 40.0, 5);
        foreach ([$a, $b, $c, $d] as $p) {
            $this->publicar($p);
        }

        $this->fakeBusca([
            ['id' => 'P1', 'title' => 'Prod A', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-A', 'seller_sku' => 'a1']]],
            ['id' => 'P2', 'title' => 'Prod B', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-B', 'seller_sku' => 'REF-B2']]],
            // C3 é ambíguo: dois SKUs iguais na TikTok
            ['id' => 'P3', 'title' => 'C x', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-C1', 'seller_sku' => 'C3']]],
            ['id' => 'P4', 'title' => 'C y', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-C2', 'seller_sku' => 'C3']]],
            // produto apagado é ignorado
            ['id' => 'P5', 'title' => 'D', 'status' => 'DELETED', 'skus' => [['id' => 'S-D', 'seller_sku' => 'D4']]],
            // existe só na TikTok
            ['id' => 'P6', 'title' => 'Extra', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-X', 'seller_sku' => 'EXTRA']]],
        ]);

        $r = app(LojaVirtualTiktokProdutosService::class)->vincularAutomatico($this->loja->fresh());

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(2, $r['data']['vinculados']);
        $this->assertSame(1, $r['data']['ambiguos']);
        $this->assertSame(1, $r['data']['sem_correspondencia']);
        $this->assertSame('S-A', $this->link($a)->externo_sku_id);
        $this->assertSame('P2', $this->link($b)->externo_produto_id);
        $this->assertNull($this->link($c)->externo_sku_id);
        $this->assertNull($this->link($d)->externo_sku_id);
        $this->assertContains('EXTRA', $r['data']['tiktok_sem_vinculo_exemplos']);

        // Não cria nem altera produto no ERP.
        $this->assertSame(4, Product::query()->count());
        $this->assertSame(4, LojaVirtualProduto::query()->count());

        // Reexecutar não duplica nem muda nada.
        $r2 = app(LojaVirtualTiktokProdutosService::class)->vincularAutomatico($this->loja->fresh());
        $this->assertSame(0, $r2['data']['vinculados']);
        $this->assertSame(2, $r2['data']['ja_vinculados']);

        // A consulta é só leitura e vai assinada com a loja TikTok vinculada.
        $this->assertSame('POST', $this->chamadas[0]['method']);
        $this->assertSame('/product/202309/products/search', $this->chamadas[0]['path']);
        $this->assertSame('ROW_cipher', $this->chamadas[0]['query']['shop_cipher']);
    }

    public function test_vinculo_manual_valida_sku_e_impede_uso_em_dois_produtos(): void
    {
        $x = $this->produto('X9', 10.0, 5);
        $y = $this->produto('Y8', 10.0, 5);
        $this->publicar($x);
        $this->publicar($y);

        $servico = app(LojaVirtualTiktokProdutosService::class);

        $this->fakeBusca([
            ['id' => 'P9', 'title' => 'Outro nome', 'status' => 'ACTIVATE', 'skus' => [['id' => 'S-9', 'seller_sku' => 'SKU-TIKTOK-9']]],
        ]);

        $this->assertFalse($servico->vincularManual($this->loja->fresh(), $x->id, '  ')['ok']);
        $this->assertFalse($servico->vincularManual($this->loja->fresh(), $x->id, 'NAO-EXISTE')['ok']);
        $this->assertFalse($servico->vincularManual($this->loja->fresh(), 999, 'SKU-TIKTOK-9')['ok'], 'produto fora da loja');

        $this->assertTrue($servico->vincularManual($this->loja->fresh(), $x->id, 'sku-tiktok-9')['ok']);
        $this->assertSame('S-9', $this->link($x)->externo_sku_id);
        $this->assertSame('SKU-TIKTOK-9', $this->link($x)->externo_sku);

        $this->assertFalse($servico->vincularManual($this->loja->fresh(), $y->id, 'SKU-TIKTOK-9')['ok'], 'SKU já em outro produto');

        $this->assertTrue($servico->desvincular($this->loja->fresh(), $x->id)['ok']);
        $this->assertNull($this->link($x)->externo_sku_id);
        $this->assertTrue($servico->vincularManual($this->loja->fresh(), $y->id, 'SKU-TIKTOK-9')['ok']);
    }

    public function test_sincroniza_preco_e_estoque_descontando_reservas_e_so_envia_alteracoes(): void
    {
        $a = $this->produto('A1', 10.0, 20);
        $b = $this->produto('B2', 25.5, 8);
        $this->publicar($a);
        $this->publicar($b);
        $this->vincular($a, 'P1', 'S-A');
        $this->vincular($b, 'P2', 'S-B');

        // Reserva ativa de 5 no produto A: disponível = 20 - 5 = 15.
        DB::table('estoque_reservas')->insert(['product_id' => $a->id, 'status' => 'ativa', 'quantidade' => 5, 'created_at' => now(), 'updated_at' => now()]);

        // Na TikTok: A já está com preço 10,00 e estoque 15 (igual); B está diferente.
        $this->fakeProdutos([
            'P1' => [['id' => 'S-A', 'price' => ['currency' => 'BRL', 'sale_price' => '10.00'], 'inventory' => [['warehouse_id' => 'W1', 'quantity' => 15]]]],
            'P2' => [['id' => 'S-B', 'price' => ['currency' => 'BRL', 'sale_price' => '99.00'], 'inventory' => [['warehouse_id' => 'W2', 'quantity' => 1]]]],
        ]);

        $servico = app(LojaVirtualTiktokProdutosService::class);
        $r = $servico->sincronizar($this->loja->fresh());

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $r['data']['preco_enviado'], 'só o B mudou de preço');
        $this->assertSame(1, $r['data']['estoque_enviado'], 'só o B mudou de estoque');

        $envios = array_values(array_filter($this->chamadas, fn (array $c): bool => $c['method'] === 'POST'));
        $this->assertCount(2, $envios);

        $preco = collect($envios)->firstWhere('path', '/product/202309/products/P2/prices/update');
        $this->assertSame([['id' => 'S-B', 'price' => ['amount' => '25.50', 'currency' => 'BRL']]], $preco['body']['skus']);

        $estoque = collect($envios)->firstWhere('path', '/product/202309/products/P2/inventory/update');
        $this->assertSame([['id' => 'S-B', 'inventory' => [['warehouse_id' => 'W2', 'quantity' => 8]]]], $estoque['body']['skus']);
        $this->assertSame('ROW_cipher', $estoque['query']['shop_cipher']);

        $this->assertSame('15', (string) $this->link($a)->sync_estoque, 'linha de base já igual, sem envio');
        $this->assertNotNull($this->link($b)->sync_em);

        // Segunda rodada sem mudanças: nenhuma requisição.
        $this->chamadas = [];
        $r2 = $servico->sincronizar($this->loja->fresh());
        $this->assertSame([], $this->chamadas);
        $this->assertSame(0, $r2['data']['preco_enviado'] + $r2['data']['estoque_enviado']);

        // Muda só o estoque do A (outra reserva) e o preço do B: um envio de cada, sem reconsultar produto.
        DB::table('estoque_reservas')->insert(['product_id' => $a->id, 'status' => 'ativa', 'quantidade' => 3, 'created_at' => now(), 'updated_at' => now()]);
        Product::query()->whereKey($b->id)->update(['preco_venda' => 30]);

        $r3 = $servico->sincronizar($this->loja->fresh());

        $this->assertSame(1, $r3['data']['preco_enviado']);
        $this->assertSame(1, $r3['data']['estoque_enviado']);
        $caminhos = array_column($this->chamadas, 'path');
        sort($caminhos);
        $this->assertSame([
            '/product/202309/products/P1/inventory/update',
            '/product/202309/products/P2/prices/update',
        ], $caminhos);
        $inventario = collect($this->chamadas)->firstWhere('path', '/product/202309/products/P1/inventory/update');
        $this->assertSame(12, $inventario['body']['skus'][0]['inventory'][0]['quantity'], '20 físico − 5 − 3 reservados');
    }

    /** Dois produtos vinculados, já iguais na TikTok, e uma conferência completa feita (base da rotina incremental). */
    private function cenarioIncremental(bool $precoRecusado = false): array
    {
        $a = $this->produto('A1', 10.0, 20);
        $b = $this->produto('B2', 25.5, 8);
        $this->publicar($a);
        $this->publicar($b);
        $this->vincular($a, 'P1', 'S-A');
        $this->vincular($b, 'P2', 'S-B');

        $this->fakeProdutos([
            'P1' => [['id' => 'S-A', 'price' => ['currency' => 'BRL', 'sale_price' => '10.00'], 'inventory' => [['warehouse_id' => 'W1', 'quantity' => 20]]]],
            'P2' => [['id' => 'S-B', 'price' => ['currency' => 'BRL', 'sale_price' => '25.50'], 'inventory' => [['warehouse_id' => 'W2', 'quantity' => 8]]]],
        ], precoRecusado: $precoRecusado);

        // A conferência completa roda "depois" do cadastro; as alterações dos testes vêm depois dela (relógio simulado).
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(2));
        $servico = app(LojaVirtualTiktokProdutosService::class);
        $this->assertTrue($servico->sincronizar($this->loja->fresh())['ok']);
        $this->chamadas = [];
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(2));

        return [$servico, $a, $b];
    }

    public function test_rotina_automatica_sem_alteracoes_nao_faz_requisicao_nem_consulta_pesada(): void
    {
        [$servico] = $this->cenarioIncremental();

        $consultas = [];
        DB::listen(static function ($q) use (&$consultas): void {
            $consultas[] = $q->sql;
        });

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(0, $r['data']['candidatos']);
        $this->assertSame([], $this->chamadas, 'sem alterações: nenhuma requisição à TikTok');
        $this->assertEmpty(array_filter($consultas, static fn (string $s): bool => stripos($s, 'update ') === 0 || stripos($s, 'insert ') === 0), 'sem gravação no banco');
        $this->assertEmpty(array_filter($consultas, static fn (string $s): bool => str_contains($s, 'product_estoque_saldos') && str_contains($s, 'sum(')), 'sem recalcular saldo/preço de todos');
        $this->assertLessThanOrEqual(8, count($consultas), implode(' | ', $consultas));
    }

    public function test_rotina_automatica_envia_so_o_estoque_quando_so_o_estoque_mudou(): void
    {
        [$servico, $a, $b] = $this->cenarioIncremental();

        DB::table('estoque_reservas')->insert(['product_id' => $a->id, 'status' => 'ativa', 'quantidade' => 4, 'created_at' => now(), 'updated_at' => now()]);

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());

        $this->assertSame(0, $r['data']['preco_enviado']);
        $this->assertSame(1, $r['data']['estoque_enviado']);
        $this->assertSame(['/product/202309/products/P1/inventory/update'], array_column($this->chamadas, 'path'), 'só estoque, só do produto que mudou');
        $this->assertSame(16, $this->chamadas[0]['body']['skus'][0]['inventory'][0]['quantity']);
        $this->assertSame('16', (string) $this->link($a)->sync_estoque);
    }

    public function test_rotina_automatica_envia_so_o_preco_quando_so_o_preco_mudou(): void
    {
        [$servico, $a, $b] = $this->cenarioIncremental();

        Product::query()->whereKey($b->id)->update(['preco_venda' => 31.9]);

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());

        $this->assertSame(1, $r['data']['preco_enviado']);
        $this->assertSame(0, $r['data']['estoque_enviado']);
        $this->assertSame(['/product/202309/products/P2/prices/update'], array_column($this->chamadas, 'path'));
        $this->assertSame('31.90', $this->chamadas[0]['body']['skus'][0]['price']['amount']);
    }

    public function test_varias_alteracoes_do_mesmo_produto_viram_um_envio_com_o_valor_final_ou_nenhum(): void
    {
        [$servico, $a, $b] = $this->cenarioIncremental();

        // Preço muda três vezes e estoque é reservado e liberado: o valor final do preço é o novo; o estoque voltou ao original.
        foreach ([11, 12, 13.5] as $preco) {
            Product::query()->whereKey($a->id)->update(['preco_venda' => $preco]);
        }
        DB::table('estoque_reservas')->insert(['product_id' => $a->id, 'status' => 'ativa', 'quantidade' => 6, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('estoque_reservas')->where('product_id', $a->id)->update(['status' => 'cancelada', 'updated_at' => now()]);

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());

        $this->assertSame(1, $r['data']['preco_enviado']);
        $this->assertSame(0, $r['data']['estoque_enviado'], 'estoque final = último enviado');
        $this->assertSame(['/product/202309/products/P1/prices/update'], array_column($this->chamadas, 'path'));
        $this->assertSame('13.50', $this->chamadas[0]['body']['skus'][0]['price']['amount']);

        // Alterou e voltou ao valor de antes: nada a enviar.
        $this->chamadas = [];
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(2));
        Product::query()->whereKey($b->id)->update(['preco_venda' => 40]);
        Product::query()->whereKey($b->id)->update(['preco_venda' => 25.5]);

        $r2 = $servico->sincronizarAlteracoes($this->loja->fresh());
        $this->assertSame(0, $r2['data']['preco_enviado'] + $r2['data']['estoque_enviado']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_envio_recusado_mantem_o_produto_candidato_e_nao_repete_a_requisicao_sem_mudanca(): void
    {
        [$servico, $a] = $this->cenarioIncremental(precoRecusado: true);

        Product::query()->whereKey($a->id)->update(['preco_venda' => 15]);

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());
        $this->assertSame(0, $r['data']['preco_enviado']);
        $this->assertNotEmpty($this->link($a)->sync_erro);
        $this->assertCount(1, $this->chamadas);

        // Sem nova alteração, a rodada seguinte reavalia só esse produto e respeita a espera: nenhuma requisição.
        $this->chamadas = [];
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(2));
        $r2 = $servico->sincronizarAlteracoes($this->loja->fresh());
        $this->assertSame(1, $r2['data']['adiados']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_conferencia_completa_periodica_e_quando_a_configuracao_da_loja_muda(): void
    {
        [$servico, $a] = $this->cenarioIncremental();

        // Alteração sem rastro por produto (ex.: gravação direta que não toca updated_at): só a conferência completa enxerga.
        DB::table('products')->where('id', $a->id)->update(['preco_venda' => 17.5]);
        $this->assertSame([], $this->chamadas);

        $r = $servico->sincronizarAlteracoes($this->loja->fresh());
        $this->assertSame(0, $r['data']['candidatos']);
        $this->assertSame([], $this->chamadas);

        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes((int) config('tiktok.sync_completa_minutos') + 1));
        $r2 = $servico->sincronizarAlteracoes($this->loja->fresh());
        $this->assertSame(1, $r2['data']['preco_enviado'], 'a conferência completa periódica pega a alteração sem rastro');
    }

    public function test_produto_despublicado_zera_estoque_e_preco_zerado_nao_e_enviado(): void
    {
        $a = $this->produto('A1', 10.0, 7);
        $z = $this->produto('Z0', 0.0, 3);
        $this->publicar($a);
        $this->publicar($z);
        $this->vincular($a, 'P1', 'S-A');
        $this->vincular($z, 'P2', 'S-Z');

        $this->fakeProdutos([
            'P1' => [['id' => 'S-A', 'price' => ['currency' => 'BRL', 'sale_price' => '10.00'], 'inventory' => [['warehouse_id' => 'W1', 'quantity' => 7]]]],
            'P2' => [['id' => 'S-Z', 'price' => ['currency' => 'BRL', 'sale_price' => '5.00'], 'inventory' => [['warehouse_id' => 'W2', 'quantity' => 3]]]],
        ]);

        $servico = app(LojaVirtualTiktokProdutosService::class);
        $servico->sincronizar($this->loja->fresh());

        // Despublica A no ERP → estoque 0 na TikTok.
        LojaVirtualProduto::query()->where('product_id', $a->id)->update(['ativo' => false]);
        $this->chamadas = [];
        $servico->sincronizar($this->loja->fresh());

        $envios = array_values(array_filter($this->chamadas, fn (array $c): bool => $c['method'] === 'POST'));
        $inv = collect($envios)->firstWhere('path', '/product/202309/products/P1/inventory/update');
        $this->assertSame(0, $inv['body']['skus'][0]['inventory'][0]['quantity']);
        $this->assertSame('0', (string) $this->link($a)->sync_estoque);

        $this->assertStringContainsString('Preço zerado', (string) $this->link($z)->sync_erro);
    }

    public function test_erro_da_tiktok_e_registrado_e_nao_e_repetido_sem_mudanca(): void
    {
        $a = $this->produto('A1', 10.0, 7);
        $this->publicar($a);
        $this->vincular($a, 'P1', 'S-A');

        $this->fakeProdutos([
            'P1' => [['id' => 'S-A', 'price' => ['currency' => 'BRL', 'sale_price' => '1.00'], 'inventory' => [['warehouse_id' => 'W1', 'quantity' => 1]]]],
        ], precoRecusado: true);

        $servico = app(LojaVirtualTiktokProdutosService::class);
        $r = $servico->sincronizar($this->loja->fresh());

        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['data']['erros']);
        $this->assertStringContainsString('promoção', (string) $this->link($a)->sync_erro);
        $this->assertSame('7', (string) $this->link($a)->sync_estoque, 'o estoque foi enviado mesmo com o preço recusado');

        // Sem mudança de valores: não reenvia durante a janela de espera.
        $this->chamadas = [];
        $r2 = $servico->sincronizar($this->loja->fresh());
        $this->assertSame([], $this->chamadas);
        $this->assertSame(1, $r2['data']['adiados']);

        // Mudou o preço no ERP: tenta de novo na hora.
        Product::query()->whereKey($a->id)->update(['preco_venda' => 12]);
        $servico->sincronizar($this->loja->fresh());
        $this->assertNotEmpty(array_filter($this->chamadas, fn (array $c): bool => str_ends_with($c['path'], '/prices/update')));
    }

    public function test_exige_conta_conectada_e_nao_mexe_em_outras_plataformas(): void
    {
        $this->loja->tiktok->forceFill(['status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA])->save();

        $r = app(LojaVirtualTiktokProdutosService::class)->sincronizar($this->loja->fresh());

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Conecte', $r['message']);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ helpers

    private function criarLojaConectada(): LojaVirtual
    {
        $loja = new LojaVirtual;
        $loja->fill(['empresa_id' => 1, 'nome' => 'TIKTOK', 'url' => LojaVirtual::TIKTOK_URL_PADRAO, 'ativo' => true]);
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
        ])->save();

        return $loja->fresh();
    }

    private function produto(string $codigo, float $preco, float $estoque, ?string $referencia = null): Product
    {
        $p = new Product;
        $p->forceFill([
            'codigo' => $codigo, 'referencia' => $referencia, 'descricao' => 'PRODUTO '.$codigo,
            'ativo' => true, 'preco_venda' => $preco, 'estoque' => $estoque,
        ])->save();

        return $p;
    }

    private function publicar(Product $p): void
    {
        LojaVirtualProduto::query()->create(['loja_virtual_id' => $this->loja->id, 'product_id' => $p->id, 'ativo' => true, 'ordem' => 0]);
    }

    private function vincular(Product $p, string $produtoId, string $skuId): void
    {
        LojaVirtualProduto::query()->where('product_id', $p->id)->toBase()->update([
            'externo_produto_id' => $produtoId, 'externo_sku_id' => $skuId, 'externo_sku' => $p->codigo,
        ]);
    }

    private function link(Product $p): LojaVirtualProduto
    {
        return LojaVirtualProduto::query()->where('product_id', $p->id)->firstOrFail();
    }

    /**
     * @param  list<array<string, mixed>>  $produtos
     */
    private function fakeBusca(array $produtos): void
    {
        Http::fake(function (Request $request) use ($produtos) {
            $this->registrar($request);

            if (str_contains($request->url(), '/products/search')) {
                $filtro = (array) ($request->data()['seller_skus'] ?? []);
                $lista = $filtro === [] ? $produtos : array_values(array_filter(
                    $produtos,
                    fn (array $p): bool => collect($p['skus'])->contains(fn (array $s): bool => in_array(strtoupper($s['seller_sku']), array_map('strtoupper', $filtro), true)),
                ));

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['products' => $lista, 'total_count' => count($lista)]]);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []]);
        });
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $detalhes  product_id => skus
     */
    private function fakeProdutos(array $detalhes, bool $precoRecusado = false): void
    {
        Http::fake(function (Request $request) use ($detalhes, $precoRecusado) {
            $this->registrar($request);
            $url = $request->url();

            if ($request->method() === 'GET' && preg_match('#/products/(P\d+)\?#', $url, $m)) {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['id' => $m[1], 'skus' => $detalhes[$m[1]] ?? []]]);
            }

            if ($precoRecusado && str_contains($url, '/prices/update')) {
                return Http::response(['code' => 12052901, 'message' => 'O produto participa de uma promoção em andamento.'], 400);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []]);
        });
    }

    private function registrar(Request $request): void
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        $this->chamadas[] = [
            'method' => $request->method(),
            'path' => (string) parse_url($request->url(), PHP_URL_PATH),
            'query' => $query,
            'body' => $request->method() === 'POST' ? (array) json_decode($request->body(), true) : [],
        ];
    }
}
