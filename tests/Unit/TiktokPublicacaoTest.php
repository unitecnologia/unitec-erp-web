<?php

namespace Tests\Unit;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokPublicacao;
use App\Models\Product;
use App\Support\TikTokShop\LojaVirtualTiktokPublicacaoService;
use App\Http\Controllers\Erp\TiktokMidiaUploadController;
use App\Http\Controllers\Erp\TiktokMidiaVisualizarController;
use App\Models\User;
use App\Support\Erp\ErpContext;
use App\Support\TikTokShop\TiktokMidiaTemporaria;
use App\Support\TikTokShop\TiktokSigner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * TikTok Shop - publicação de produtos (Create Product). SQLite :memory: com schema mínimo, credenciais
 * fictícias e nenhuma chamada real (Http::fake).
 */
class TiktokPublicacaoTest extends TestCase
{
    private LojaVirtual $loja;

    /** @var list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>, multipart: bool}> */
    private array $chamadas = [];

    /** @var list<array<string, mixed>> produtos que já existem na TikTok (resposta do search) */
    private array $remoto = [];

    /** Comportamento do POST /products: 'ok' | 'rede' | 'recusa' | 'duplicado'. */
    private string $criacao = 'ok';

    /** @var list<array<string, mixed>> atributos devolvidos pelo Get Attributes */
    private array $atributos = [];

    /** @var array<string, array<string, mixed>> GET /products/{id} */
    private array $detalhes = [];

    /** @var list<int> códigos de erro a devolver (em ordem) nas chamadas de categorias */
    private array $errosCategoria = [];

    /** @var list<array<string, mixed>>|null  resposta de GET /categories (null = a padrão do fake) */
    private ?array $categoriasFake = null;

    private int $contadorCriacao = 0;

    /** Força a recusa dos uploads de imagem/vídeo (simula falha da TikTok). */
    private bool $uploadRecusado = false;

    /** @var list<array<string, mixed>>|null */
    private ?array $remotoAposErro = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['tiktok.publicar_max_por_rodada' => 10]);
        Storage::fake('public');
        Storage::fake('local');
        ErpContext::clearMemo();

        foreach (['loja_virtual_tiktok_grupos', 'loja_virtual_tiktok_publicacoes', 'loja_virtual_tiktok', 'loja_virtual_produtos', 'estoque_reservas', 'products', 'lojas_virtuais', 'empresas'] as $tabela) {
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
            $table->decimal('peso_kg', 10, 3)->nullable();
            $table->decimal('largura_cm', 8, 2)->nullable();
            $table->decimal('comprimento_cm', 8, 2)->nullable();
            $table->decimal('altura_cm', 8, 2)->nullable();
            $table->text('info_adicionais')->nullable();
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
        (require database_path('migrations/2026_12_12_220000_create_loja_virtual_tiktok_publicacoes.php'))->up();
        (require database_path('migrations/2026_12_12_231000_add_midias_to_loja_virtual_tiktok_publicacoes.php'))->up();
        (require database_path('migrations/2026_12_12_232000_create_loja_virtual_tiktok_grupos.php'))->up();

        DB::table('empresas')->insert(['id' => 1, 'nome' => 'EMPRESA', 'created_at' => now(), 'updated_at' => now()]);

        $this->loja = $this->criarLojaConectada();
        $this->chamadas = [];
        $this->remoto = [];
        $this->criacao = 'ok';
        $this->atributos = [];
        $this->detalhes = [];
        $this->errosCategoria = [];
        $this->contadorCriacao = 0;
        $this->remotoAposErro = null;
    }

    public function test_publica_com_dados_do_cadastro_e_vincula_os_ids_retornados(): void
    {
        $p = $this->produtoCompleto('A1', codigoBarras: '7891000100103');
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $r['data']['criados']);

        $criacoes = $this->chamadasDe('POST', '/product/202309/products');
        $this->assertCount(1, $criacoes);
        $corpo = $criacoes[0]['body'];

        $this->assertSame('LISTING', $corpo['save_mode']);
        $this->assertSame('PRODUTO A1', $corpo['title']);
        $this->assertStringContainsString('<p>PRODUTO A1</p>', $corpo['description']);
        $this->assertSame('600001', $corpo['category_id']);
        $this->assertSame([['uri' => 'tos/img-1']], $corpo['main_images']);
        $this->assertArrayNotHasKey('video', $corpo); // sem mídias extras: só a foto do ERP
        $this->assertSame('A1', $corpo['skus'][0]['seller_sku']); // código interno = SKU
        $this->assertSame(['amount' => '25.90', 'currency' => 'BRL'], $corpo['skus'][0]['price']);
        $this->assertSame([['warehouse_id' => 'W1', 'quantity' => 7]], $corpo['skus'][0]['inventory']);
        $this->assertSame(['code' => '7891000100103', 'type' => 'EAN'], $corpo['skus'][0]['identifier_code']);
        $this->assertSame(['value' => '0.350', 'unit' => 'KILOGRAM'], $corpo['package_weight']);
        $this->assertSame(['length' => '20', 'width' => '10', 'height' => '5', 'unit' => 'CENTIMETER'], $corpo['package_dimensions']);
        $this->assertNotEmpty($corpo['idempotency_key']);
        $this->assertStringStartsWith('unitec-', $corpo['external_product_id']);
        $this->assertArrayHasKey('shop_cipher', $criacoes[0]['query']);

        // IDs retornados vinculados + baseline de preço/estoque (a sincronização só envia o que mudar).
        $link = $this->link($p);
        $this->assertSame('P900', $link->externo_produto_id);
        $this->assertSame('S900', $link->externo_sku_id);
        $this->assertSame('A1', $link->externo_sku);
        $this->assertSame('W1', $link->externo_deposito_id);
        $this->assertSame(25.90, (float) $link->sync_preco);
        $this->assertSame(7, (int) $link->sync_estoque);

        $pub = $this->pub($p);
        $this->assertSame(LojaVirtualTiktokPublicacao::EM_ANALISE, $pub->situacao);
        $this->assertNotNull($pub->chave_idempotencia);
        $this->assertSame('tos/img-1', $pub->imagem_uri);
    }

    public function test_nao_publica_sem_dados_obrigatorios_e_nao_chama_a_tiktok(): void
    {
        $semTudo = $this->produto('B2', 10.0, 5); // sem foto, categoria, peso e dimensões
        $this->fakeTiktok();

        $diag = $this->servico()->diagnosticar($this->loja, [$semTudo->id]);
        $this->assertContains('produto sem foto', $diag[$semTudo->id]['bloqueios']);
        $this->assertEqualsCanonicalizing(['categoria', 'peso', 'dimensoes'], $diag[$semTudo->id]['campos']);

        $r = $this->servico()->publicar($this->loja, [$semTudo->id]);

        $this->assertFalse($r['ok']);
        $this->assertSame(1, $r['data']['erros']);
        $this->assertSame([], $this->chamadas);
        $this->assertSame(LojaVirtualTiktokPublicacao::ERRO, $this->pub($semTudo)->situacao);
        $this->assertStringContainsString('Faltam dados', (string) $this->pub($semTudo)->erro);
    }

    public function test_so_pede_o_que_falta_peso_do_cadastro_dispensa_o_campo(): void
    {
        $p = $this->produtoCompleto('C3', comDimensoes: false, comCategoria: false);
        $this->fakeTiktok();

        $diag = $this->servico()->diagnosticar($this->loja, [$p->id]);

        $this->assertSame([], $diag[$p->id]['bloqueios']);
        $this->assertEqualsCanonicalizing(['categoria', 'dimensoes'], $diag[$p->id]['campos']); // peso veio do cadastro
    }

    public function test_atributos_em_portugues_preservam_os_ids_da_api(): void
    {
        $this->atributos = [
            ['id' => '100001', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
            ['id' => '100002', 'name' => 'Ingredient list', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
            ['id' => '100003', 'name' => 'Color', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => false, 'values' => [['id' => '7', 'name' => 'Black'], ['id' => '8', 'name' => 'Teal']]],
        ];
        $this->fakeTiktok();

        $a = $this->servico()->atributosObrigatorios($this->loja, '600001')['data']['atributos'];

        $this->assertSame(['100001', '100002', '100003'], array_column($a, 'id'));
        $this->assertSame(['Código de barras', 'Lista de ingredientes', 'Cor'], array_column($a, 'nome'));
        $this->assertSame(['UPC number', 'Ingredient list', 'Color'], array_column($a, 'nome_original'));
        $this->assertSame([['id' => '7', 'nome' => 'Preto'], ['id' => '8', 'nome' => 'Teal']], $a[2]['valores']); // sem tradução: mantém o nome da TikTok

        // Segunda leitura vem do cache e continua traduzida (o cache guarda os nomes originais).
        $b = $this->servico()->atributosObrigatorios($this->loja, '600001')['data']['atributos'];
        $this->assertSame('Código de barras', $b[0]['nome']);
    }

    public function test_so_os_atributos_marcados_como_obrigatorios_pela_api_sao_exigidos(): void
    {
        // Categoria "Refrigerantes" (Coca-Cola publicada): só o UPC é obrigatório; ingredientes são opcionais.
        $this->atributos = [
            ['id' => '101594', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
            ['id' => '100346', 'name' => 'Ingredientes', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => false, 'is_customizable' => true, 'values' => [['id' => '1', 'name' => 'Água']]],
            ['id' => '100347', 'name' => 'Ingredient list', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => 'false', 'is_customizable' => true, 'values' => []],
            ['id' => '100348', 'name' => 'Sem flag', 'type' => 'PRODUCT_PROPERTY', 'is_customizable' => true, 'values' => []],
            ['id' => '100092', 'name' => 'Sabor', 'type' => 'SALES_PROPERTY', 'is_requried' => true, 'values' => []],
        ];
        $this->fakeTiktok();

        $a = $this->servico()->atributosObrigatorios($this->loja, '916872')['data']['atributos'];
        $this->assertSame(['101594'], array_column($a, 'id'));

        // Categoria genérica "Bebidas": a API marca a lista de ingredientes como obrigatória (ortografia correta também vale).
        $this->atributos = [
            ['id' => '101594', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
            ['id' => '100347', 'name' => 'Ingredient list', 'type' => 'PRODUCT_PROPERTY', 'is_required' => true, 'is_customizable' => true, 'values' => []],
        ];
        $b = $this->servico()->atributosObrigatorios($this->loja, '819344')['data']['atributos'];
        $this->assertSame(['101594', '100347'], array_column($b, 'id'));
    }

    public function test_upc_number_usa_o_codigo_de_barras_valido_do_cadastro_e_pede_so_o_que_falta(): void
    {
        $p = $this->produtoCompleto('U1', codigoBarras: '7891000100103');
        $this->atributos = [
            ['id' => '100001', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
            ['id' => '100002', 'name' => 'Ingredient list', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
        ];
        $this->fakeTiktok();

        // Sem ingredientes no cadastro: continua pedindo só a lista de ingredientes.
        $r = $this->servico()->publicar($this->loja, [$p->id]);
        $this->assertFalse($r['ok']);
        $erro = (string) $this->pub($p)->erro;
        $this->assertStringContainsString('Lista de ingredientes', $erro);
        $this->assertStringNotContainsString('Código de barras', $erro);

        $this->servico()->salvarDados($this->loja, [$p->id], ['atributos' => ['100002' => ['name' => 'Água, sal']]]);
        $r2 = $this->servico()->publicar($this->loja, [$p->id]);
        $this->assertTrue($r2['ok'], $r2['message']);

        $attrs = $this->chamadasDe('POST', '/product/202309/products')[0]['body']['product_attributes'];
        $this->assertSame([
            ['id' => '100001', 'values' => [['name' => '7891000100103']]],
            ['id' => '100002', 'values' => [['name' => 'Água, sal']]],
        ], $attrs);
    }

    public function test_upc_com_codigo_de_barras_invalido_continua_sendo_pedido(): void
    {
        $p = $this->produtoCompleto('U2', codigoBarras: '7891000100104'); // dígito verificador errado
        $this->atributos = [
            ['id' => '100001', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
        ];
        $this->fakeTiktok();

        $a = $this->servico()->atributosObrigatorios($this->loja, '600001')['data']['atributos'];
        $this->assertSame([], $this->servico()->completarValores($p->id, $a, []));

        $r = $this->servico()->publicar($this->loja, [$p->id]);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Código de barras', (string) $this->pub($p)->erro);
    }

    public function test_formulario_preenche_so_o_vazio_e_nao_sobrescreve_o_que_o_usuario_informou(): void
    {
        $p = $this->produtoCompleto('U3', codigoBarras: '7891000100103');
        $this->atributos = [
            ['id' => '100001', 'name' => 'UPC number', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []],
        ];
        $this->fakeTiktok();
        $a = $this->servico()->atributosObrigatorios($this->loja, '600001')['data']['atributos'];

        $this->assertSame(['100001' => ['name' => '7891000100103']], $this->servico()->completarValores($p->id, $a, ['100001' => ['id' => '', 'name' => '']]));
        $this->assertSame(['100001' => ['name' => '123']], $this->servico()->completarValores($p->id, $a, ['100001' => ['name' => '123']]));
    }

    public function test_medidas_do_formulario_vem_do_cadastro_e_da_publicacao(): void
    {
        $p = $this->produtoCompleto('C3B', comDimensoes: false, comCategoria: false);

        $m = $this->servico()->medidasDe($this->loja, $p->id);
        $this->assertNotSame('', $m['peso']); // peso do cadastro
        $this->assertSame(['c' => '', 'l' => '', 'a' => ''], ['c' => $m['c'], 'l' => $m['l'], 'a' => $m['a']]);

        $this->servico()->salvarDados($this->loja, [$p->id], ['peso_kg' => '0.75', 'comprimento_cm' => '20', 'largura_cm' => '10', 'altura_cm' => '5']);
        $m = $this->servico()->medidasDe($this->loja, $p->id);
        $this->assertSame(['peso' => '0.75', 'c' => '20', 'l' => '10', 'a' => '5'], $m);
    }

    public function test_sku_que_ja_existe_na_tiktok_nao_e_criado_de_novo_e_so_vincula(): void
    {
        $p = $this->produtoCompleto('D4');
        $this->remoto = [['id' => 'P77', 'status' => 'ACTIVATE', 'title' => 'x', 'skus' => [['id' => 'S77', 'seller_sku' => 'd4']]]];
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $r['data']['vinculados']);
        $this->assertSame(0, $r['data']['criados']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'));
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/images/upload'));

        $link = $this->link($p);
        $this->assertSame('P77', $link->externo_produto_id);
        $this->assertSame('S77', $link->externo_sku_id);
        $this->assertSame(LojaVirtualTiktokPublicacao::PUBLICADO, $this->pub($p)->situacao);
    }

    public function test_falha_de_rede_mantem_a_chave_e_a_nova_tentativa_nao_duplica(): void
    {
        $p = $this->produtoCompleto('E5');
        $this->criacao = 'rede';
        $this->fakeTiktok();

        $r1 = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertFalse($r1['ok']);
        $pub = $this->pub($p);
        $this->assertSame(LojaVirtualTiktokPublicacao::ERRO, $pub->situacao);
        $this->assertStringContainsString('Sem confirmação', (string) $pub->erro);
        $chave = $pub->chave_idempotencia;
        $this->assertNotEmpty($chave);
        $this->assertNull($this->link($p)->externo_produto_id);

        // A TikTok chegou a criar o produto (resposta perdida): a nova tentativa confere o SKU e só vincula.
        $this->remoto = [['id' => 'P55', 'status' => 'PENDING', 'title' => 'x', 'skus' => [['id' => 'S55', 'seller_sku' => 'E5']]]];
        $this->chamadas = [];

        $r2 = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r2['ok'], $r2['message']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'));
        $this->assertSame('P55', $this->link($p)->externo_produto_id);
        $this->assertSame(LojaVirtualTiktokPublicacao::EM_ANALISE, $this->pub($p)->situacao);
    }

    public function test_nova_tentativa_sem_produto_na_tiktok_reutiliza_a_mesma_chave_e_a_imagem(): void
    {
        $p = $this->produtoCompleto('F6');
        $this->criacao = 'rede';
        $this->fakeTiktok();

        $this->servico()->publicar($this->loja, [$p->id]);
        $chave1 = $this->chamadasDe('POST', '/product/202309/products')[0]['body']['idempotency_key'];

        $this->criacao = 'ok';
        $this->chamadas = [];
        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r['ok'], $r['message']);
        $criacoes = $this->chamadasDe('POST', '/product/202309/products');
        $this->assertCount(1, $criacoes);
        $this->assertSame($chave1, $criacoes[0]['body']['idempotency_key']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/images/upload'), 'a imagem já enviada não é reenviada');
    }

    public function test_recusa_definitiva_da_tiktok_registra_erro_e_gera_chave_nova_na_proxima(): void
    {
        $p = $this->produtoCompleto('G7');
        $this->criacao = 'recusa';
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertFalse($r['ok']);
        $pub = $this->pub($p);
        $this->assertSame(LojaVirtualTiktokPublicacao::ERRO, $pub->situacao);
        $this->assertStringContainsString('12052104', (string) $pub->erro);
        $this->assertNull($pub->chave_idempotencia);
        $this->assertNull($this->link($p)->externo_produto_id);

        $this->criacao = 'ok';
        $this->chamadas = [];
        $r2 = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r2['ok'], $r2['message']);
        $this->assertNotEmpty($this->pub($p)->chave_idempotencia);
    }

    public function test_external_id_duplicado_na_tiktok_vincula_em_vez_de_duplicar(): void
    {
        $p = $this->produtoCompleto('H8');
        $this->criacao = 'duplicado';
        $this->fakeTiktok();
        // Na conferência inicial ainda não aparece (atraso da busca); depois do erro 12052996 aparece.
        $this->remotoAposErro = [['id' => 'P88', 'status' => 'PENDING', 'title' => 'x', 'skus' => [['id' => 'S88', 'seller_sku' => 'H8']]]];

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('S88', $this->link($p)->externo_sku_id);
        $this->assertCount(1, $this->chamadasDe('POST', '/product/202309/products'));
    }

    public function test_produto_ja_vinculado_e_ignorado(): void
    {
        $p = $this->produtoCompleto('I9');
        LojaVirtualProduto::query()->where('product_id', $p->id)->toBase()->update([
            'externo_produto_id' => 'P1', 'externo_sku_id' => 'S1', 'externo_sku' => 'I9',
        ]);
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertSame(1, $r['data']['ignorados']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_atributos_obrigatorios_da_categoria_bloqueiam_ate_serem_informados(): void
    {
        $p = $this->produtoCompleto('J1');
        $this->atributos = [
            ['id' => '100392', 'name' => 'Marca de fábrica', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => false, 'values' => [['id' => '1001', 'name' => 'Genérica']]],
            ['id' => '100500', 'name' => 'Cor', 'type' => 'SALES_PROPERTY', 'values' => []],
            ['id' => '100600', 'name' => 'Opcional', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => false, 'values' => []],
        ];
        $this->fakeTiktok();

        $obrig = $this->servico()->atributosObrigatorios($this->loja, '600001');
        $this->assertCount(1, $obrig['data']['atributos']);
        $this->assertSame('100392', $obrig['data']['atributos'][0]['id']);

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Marca de fábrica', (string) $this->pub($p)->erro);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'));

        $this->servico()->salvarDados($this->loja, [$p->id], ['atributos' => ['100392' => ['id' => '1001']]]);
        $r2 = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r2['ok'], $r2['message']);
        $corpo = $this->chamadasDe('POST', '/product/202309/products')[0]['body'];
        $this->assertSame([['id' => '100392', 'values' => [['id' => '1001']]]], $corpo['product_attributes']);
    }

    public function test_limita_a_quantidade_por_rodada(): void
    {
        config(['tiktok.publicar_max_por_rodada' => 2]);
        $a = $this->produtoCompleto('K1');
        $b = $this->produtoCompleto('K2');
        $c = $this->produtoCompleto('K3');
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$a->id, $b->id, $c->id]);

        $this->assertSame(2, $r['data']['criados']);
        $this->assertSame(1, $r['data']['restantes']);
        $this->assertCount(2, $this->chamadasDe('POST', '/product/202309/products'));
        $this->assertNull($this->link($c)->externo_produto_id);
    }

    public function test_conferencia_remota_em_lotes_de_ate_10_skus(): void
    {
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $this->produtoCompleto('L'.$i)->id;
        }
        config(['tiktok.publicar_max_por_rodada' => 12]);
        $this->fakeTiktok();

        $this->servico()->publicar($this->loja, $ids);

        $buscas = $this->chamadasDe('POST', '/product/202309/products/search');
        $this->assertCount(2, $buscas);
        $this->assertCount(10, $buscas[0]['body']['seller_skus']);
        $this->assertCount(2, $buscas[1]['body']['seller_skus']);
        $this->assertCount(1, $this->chamadasDe('GET', '/logistics/202309/warehouses'), 'depósito consultado uma vez');
    }

    public function test_atualiza_a_situacao_de_em_analise_para_publicado_ou_erro(): void
    {
        $ok = $this->produtoCompleto('M1');
        $ruim = $this->produtoCompleto('M2');
        $this->fakeTiktok();
        $this->servico()->publicar($this->loja, [$ok->id, $ruim->id]);

        $this->detalhes = [
            $this->link($ok)->externo_produto_id => ['status' => 'ACTIVATE'],
            $this->link($ruim)->externo_produto_id => ['status' => 'FAILED', 'audit' => ['status' => 'FAILED', 'audit_failed_reasons' => [['reasons' => ['x'], 'suggestions' => ['Imagem com marca d\'água.']]]]],
        ];

        $r = $this->servico()->atualizarSituacoes($this->loja);

        $this->assertTrue($r['ok']);
        $this->assertSame(LojaVirtualTiktokPublicacao::PUBLICADO, $this->pub($ok)->situacao);
        $this->assertSame(LojaVirtualTiktokPublicacao::ERRO, $this->pub($ruim)->situacao);
        $this->assertStringContainsString('marca d\'água', (string) $this->pub($ruim)->erro);

        // Publicado não é consultado de novo sem pedir.
        $this->chamadas = [];
        $this->servico()->atualizarSituacoes($this->loja);
        $this->assertSame([], $this->chamadas);
    }

    public function test_busca_categorias_filtra_folhas_disponiveis_e_corrige_a_versao_da_arvore(): void
    {
        $this->errosCategoria = [12052217]; // 1ª chamada recusada: versão errada
        $this->fakeTiktok();

        $r = $this->servico()->buscarCategorias($this->loja, 'fone');

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame([['id' => '700001', 'nome' => 'Fones de ouvido', 'caminho' => 'Eletrônicos › Fones de ouvido']], $r['data']['categorias']);
        $chamadas = $this->chamadasDe('GET', '/product/202309/categories');
        $this->assertCount(2, $chamadas);
        $this->assertNotSame($chamadas[0]['query']['category_version'], $chamadas[1]['query']['category_version']);
        $this->assertSame($chamadas[1]['query']['category_version'], $r['data']['versao']);
    }

    public function test_busca_mostra_o_caminho_completo_e_prioriza_a_categoria_especifica_do_produto(): void
    {
        $this->categoriasFake = [
            ['id' => '819344', 'parent_id' => '700437', 'local_name' => 'Bebidas', 'is_leaf' => true, 'permission_statuses' => ['AVAILABLE']],
            ['id' => '880016', 'parent_id' => '844168', 'local_name' => 'Máquina de fazer refrigerante', 'is_leaf' => true, 'permission_statuses' => ['AVAILABLE']],
            ['id' => '843536', 'parent_id' => '914824', 'local_name' => 'Refrigerante e água com gás', 'is_leaf' => true, 'permission_statuses' => ['AVAILABLE']],
            ['id' => '916872', 'parent_id' => '914824', 'local_name' => 'Refrigerantes', 'is_leaf' => true, 'permission_statuses' => ['AVAILABLE']],
            ['id' => '700437', 'parent_id' => '0', 'local_name' => 'Alimentos e bebidas', 'is_leaf' => false],
            ['id' => '914824', 'parent_id' => '700437', 'local_name' => 'Bebidas', 'is_leaf' => false],
            ['id' => '600942', 'parent_id' => '0', 'local_name' => 'Eletrodomésticos', 'is_leaf' => false],
            ['id' => '844168', 'parent_id' => '600942', 'local_name' => 'Eletrodomésticos de cozinha', 'is_leaf' => false],
        ];
        $p = $this->produtoCompleto('R1', comCategoria: false);
        Product::query()->whereKey($p->id)->update(['descricao' => 'REFRIGERANTE FANTA GUARANA 200ML', 'grupo' => 'BEBIDAS']);
        $this->fakeTiktok();

        $r = $this->servico()->buscarCategorias($this->loja, 'refrigerante', $p->id);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertCount(1, $this->chamadasDe('GET', '/product/202309/categories')); // caminho sem chamadas extras
        $por = collect($r['data']['categorias'])->keyBy('id');
        $this->assertSame('Alimentos e bebidas › Bebidas › Refrigerantes', $por['916872']['caminho']);
        $this->assertSame('Alimentos e bebidas › Bebidas', $por['819344']['caminho']);
        $this->assertSame('Refrigerantes', $por['916872']['nome']);
        // Específicas do ramo certo primeiro; a máquina (eletrodomésticos) e a genérica "Bebidas" ficam depois.
        $this->assertSame(['843536', '916872', '880016', '819344'], array_column($r['data']['categorias'], 'id'));
    }

    public function test_sugestao_mostra_o_caminho_da_cadeia_recomendada(): void
    {
        $p = $this->produtoCompleto('R2', comCategoria: false);
        $this->fakeTiktok();

        $r = $this->servico()->sugerirCategoria($this->loja, $p->id);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('Eletrônicos › Fones de ouvido', $r['data']['categorias'][0]['caminho']);
        $this->assertCount(1, $this->chamadasDe('POST', '/product/202309/categories/recommend'));
    }

    public function test_sugere_categoria_pelo_produto(): void
    {
        $p = $this->produtoCompleto('N1', comCategoria: false);
        $this->fakeTiktok();

        $r = $this->servico()->sugerirCategoria($this->loja, $p->id);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame('700001', $r['data']['categorias'][0]['id']);
        $envio = $this->chamadasDe('POST', '/product/202309/categories/recommend')[0]['body'];
        $this->assertSame('PRODUTO N1', $envio['product_title']);
    }

    public function test_exige_conta_conectada_e_nao_envia_nada(): void
    {
        $p = $this->produtoCompleto('O1');
        $this->loja->tiktok->forceFill(['status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA])->save();
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja->fresh(), [$p->id]);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Conecte', $r['message']);
        $this->assertSame([], $this->chamadas);
    }

    public function test_foto_pequena_nao_e_enviada_e_vira_erro_claro(): void
    {
        $p = $this->produtoCompleto('P1', fotoLado: 200);
        $this->fakeTiktok();

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('300x300', (string) $this->pub($p)->erro);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/images/upload'));
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'));
    }

    public function test_identificador_valida_digito_verificador_e_tamanho(): void
    {
        $this->assertSame(['code' => '7891000100103', 'type' => 'EAN'], LojaVirtualTiktokPublicacaoService::identificador('7891000100103'));
        $this->assertSame(['code' => '96385074', 'type' => 'EAN'], LojaVirtualTiktokPublicacaoService::identificador('96385074'));
        $this->assertSame(['code' => '036000291452', 'type' => 'UPC'], LojaVirtualTiktokPublicacaoService::identificador('036000291452'));
        $this->assertNull(LojaVirtualTiktokPublicacaoService::identificador('7891000100104')); // dígito inválido
        $this->assertNull(LojaVirtualTiktokPublicacaoService::identificador('12345'));
        $this->assertNull(LojaVirtualTiktokPublicacaoService::identificador('0000000000000'));
        $this->assertNull(LojaVirtualTiktokPublicacaoService::identificador(''));
    }

    public function test_mapeia_a_situacao_da_tiktok_para_as_quatro_do_erp(): void
    {
        $m = fn (string $s): string => LojaVirtualTiktokPublicacaoService::mapearSituacao($s)['situacao'];

        $this->assertSame('publicado', $m('ACTIVATE'));
        $this->assertSame('em_analise', $m('PENDING'));
        $this->assertSame('erro', $m('FAILED'));
        $this->assertSame('erro', $m('PLATFORM_DEACTIVATED'));
        $this->assertSame('Não publicado', LojaVirtualTiktokPublicacao::rotulo(null));
        $this->assertSame('Em análise', LojaVirtualTiktokPublicacao::rotulo('em_analise'));
        $this->assertSame('Publicado', LojaVirtualTiktokPublicacao::rotulo('publicado'));
        $this->assertSame('Erro', LojaVirtualTiktokPublicacao::rotulo('erro'));
    }

    public function test_listagem_do_painel_mostra_so_produtos_sem_vinculo(): void
    {
        $livre = $this->produtoCompleto('Q1');
        $vinc = $this->produtoCompleto('Q2');
        LojaVirtualProduto::query()->where('product_id', $vinc->id)->toBase()->update(['externo_produto_id' => 'P', 'externo_sku_id' => 'S']);

        $linhas = $this->servico()->linhas($this->loja);

        $this->assertSame(1, $linhas['total']);
        $this->assertSame($livre->id, $linhas['linhas'][0]['product_id']);
        $this->assertSame('Não publicado', $linhas['linhas'][0]['rotulo']);
    }

    // ------------------------------------------------------------------ helpers

    // ------------------------------------------------------------------ mídias adicionais (fotos + vídeo)

    public function test_recebe_foto_em_blocos_valida_e_lista_como_temporaria(): void
    {
        $p = $this->produtoCompleto('M1');
        $bytes = $this->jpeg(400);

        $r = $this->enviarEmBlocos($p->id, 'foto', 'Minha Foto 1.JPG', $bytes, 700);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertTrue($r['concluido']);
        $lista = TiktokMidiaTemporaria::listar($this->loja->id, $p->id);
        $this->assertCount(1, $lista['fotos']);
        $this->assertSame('minha-foto-1.jpg', $lista['fotos'][0]['nome']);
        $this->assertSame(strlen($bytes), $lista['fotos'][0]['tamanho']);
        $this->assertNull($lista['video']);
        $this->assertSame([], glob(Storage::disk('local')->path('tiktok-midia/'.$this->loja->id.'/'.$p->id).'/*.part') ?: [], 'nada de .part sobrando');
        // Nada vai para a pasta de fotos do ERP nem para o cadastro do produto.
        $this->assertSame(['produtos/M1.jpg'], Storage::disk('public')->allFiles());
        $this->assertSame('produtos/M1.jpg', Product::query()->find($p->id)->foto_path);
    }

    public function test_rejeita_formato_tamanho_foto_pequena_bloco_fora_de_ordem_e_excesso_de_fotos(): void
    {
        $p = $this->produtoCompleto('M2');

        $this->assertFalse($this->enviarEmBlocos($p->id, 'foto', 'doc.pdf', 'x', 10)['ok']);
        $this->assertFalse($this->enviarEmBlocos($p->id, 'video', 'filme.exe', 'x', 10)['ok']);

        $grande = TiktokMidiaTemporaria::receberBloco($this->loja->id, $p->id, 'foto', str_repeat('a', 32), 'a.jpg', 10 * 1024 * 1024 + 1, 0, 'x');
        $this->assertFalse($grande['ok']);
        $grandeVideo = TiktokMidiaTemporaria::receberBloco($this->loja->id, $p->id, 'video', str_repeat('b', 32), 'a.mp4', 100 * 1024 * 1024 + 1, 0, 'x');
        $this->assertFalse($grandeVideo['ok']);

        $pequena = $this->enviarEmBlocos($p->id, 'foto', 'p.jpg', $this->jpeg(100), 5000);
        $this->assertFalse($pequena['ok']);
        $this->assertStringContainsString('300x300', $pequena['message']);

        $fora = TiktokMidiaTemporaria::receberBloco($this->loja->id, $p->id, 'foto', str_repeat('c', 32), 'f.jpg', 1000, 500, str_repeat('z', 100));
        $this->assertSame(409, $fora['http']);

        for ($i = 1; $i <= 8; $i++) {
            $this->assertTrue($this->enviarEmBlocos($p->id, 'foto', 'f'.$i.'.jpg', $this->jpeg(320), 5000)['ok']);
        }

        $nona = $this->enviarEmBlocos($p->id, 'foto', 'f9.jpg', $this->jpeg(320), 5000);
        $this->assertFalse($nona['ok']);
        $this->assertStringContainsString('8 fotos', $nona['message']);
        $this->assertCount(8, TiktokMidiaTemporaria::listar($this->loja->id, $p->id)['fotos']);
    }

    public function test_so_um_video_o_novo_substitui_o_anterior_e_remover_so_aceita_nome_gerado(): void
    {
        $p = $this->produtoCompleto('M3');

        $this->enviarEmBlocos($p->id, 'video', 'um.mp4', str_repeat('v', 3000), 1000);
        $this->enviarEmBlocos($p->id, 'video', 'dois.mov', str_repeat('w', 2000), 1000);

        $lista = TiktokMidiaTemporaria::listar($this->loja->id, $p->id);
        $this->assertSame('dois.mov', $lista['video']['nome']);
        $this->assertCount(1, Storage::disk('local')->files('tiktok-midia/'.$this->loja->id.'/'.$p->id));

        $this->assertFalse(TiktokMidiaTemporaria::remover($this->loja->id, $p->id, '../../../.env'));
        $this->assertTrue(TiktokMidiaTemporaria::remover($this->loja->id, $p->id, $lista['video']['arquivo']));
        $this->assertNull(TiktokMidiaTemporaria::listar($this->loja->id, $p->id)['video']);
    }

    public function test_limpa_temporarios_esquecidos(): void
    {
        $p = $this->produtoCompleto('M4');
        $this->enviarEmBlocos($p->id, 'foto', 'velha.jpg', $this->jpeg(320), 5000);
        $dir = 'tiktok-midia/'.$this->loja->id.'/'.$p->id;
        $arquivo = Storage::disk('local')->files($dir)[0];

        TiktokMidiaTemporaria::limparAntigas();
        $this->assertNotEmpty(Storage::disk('local')->files($dir), 'recente não é apagado');

        touch(Storage::disk('local')->path($arquivo), time() - 13 * 3600);
        TiktokMidiaTemporaria::limparAntigas();

        $this->assertFalse(Storage::disk('local')->exists($dir));
    }

    public function test_falha_no_upload_de_midia_preserva_os_temporarios_para_nova_tentativa(): void
    {
        $p = $this->produtoCompleto('M5F');
        $this->fakeTiktok();
        $this->enviarEmBlocos($p->id, 'foto', 'lado.jpg', $this->jpeg(320), 5000);
        $this->enviarEmBlocos($p->id, 'video', 'demo.mp4', str_repeat('v', 4000), 1500);
        $this->uploadRecusado = true;

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertSame(0, $r['data']['criados'] ?? 0);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'), 'nada é criado sem as imagens');
        $lista = TiktokMidiaTemporaria::listar($this->loja->id, $p->id);
        $this->assertCount(1, $lista['fotos']);
        $this->assertNotNull($lista['video']);

        $this->uploadRecusado = false;
        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertSame(1, $r['data']['criados'], $r['message']);
        $this->assertFalse(Storage::disk('local')->exists('tiktok-midia/'.$this->loja->id.'/'.$p->id));
    }

    public function test_publica_com_fotos_adicionais_e_video_e_apaga_os_temporarios_so_depois_do_envio(): void
    {
        $p = $this->produtoCompleto('M5');
        $this->fakeTiktok();
        $this->enviarEmBlocos($p->id, 'foto', 'lado.jpg', $this->jpeg(320), 5000);
        $this->enviarEmBlocos($p->id, 'foto', 'costas.png', $this->jpeg(320, 'png'), 5000);
        $this->enviarEmBlocos($p->id, 'video', 'demo.mp4', str_repeat('v', 4000), 1500);

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertTrue($r['ok'], $r['message']);
        $this->assertSame(1, $r['data']['criados']);
        $this->assertCount(3, $this->chamadasDe('POST', '/product/202309/images/upload')); // ERP + 2 adicionais
        $videos = $this->chamadasDe('POST', '/product/202309/files/upload');
        $this->assertCount(1, $videos);
        $this->assertTrue($videos[0]['multipart']);

        // Upload de imagem/vídeo não leva shop_cipher (36009004) e a assinatura é calculada sem ele.
        foreach ([...$this->chamadasDe('POST', '/product/202309/images/upload'), ...$videos] as $upload) {
            $this->assertArrayNotHasKey('shop_cipher', $upload['query']);
            $this->assertEqualsCanonicalizing(['app_key', 'timestamp', 'sign'], array_keys($upload['query']));
            $this->assertSame(
                TiktokSigner::assinar($upload['path'], array_diff_key($upload['query'], ['sign' => 1]), 'SEGREDO-FICTICIO-DO-APP', ''),
                $upload['query']['sign'],
            );
        }
        $this->assertArrayHasKey('shop_cipher', $this->chamadasDe('POST', '/product/202309/products')[0]['query'], 'criação do produto continua com shop_cipher');

        $corpo = $this->chamadasDe('POST', '/product/202309/products')[0]['body'];
        $this->assertSame([['uri' => 'tos/img-1'], ['uri' => 'tos/img-2'], ['uri' => 'tos/img-3']], $corpo['main_images']);
        $this->assertSame(['id' => 'v-1'], $corpo['video']);

        // Temporários apagados; só ficam os identificadores; foto original do ERP intacta.
        $this->assertFalse(Storage::disk('local')->exists('tiktok-midia/'.$this->loja->id.'/'.$p->id));
        $this->assertSame(['produtos/M5.jpg'], Storage::disk('public')->allFiles());
        $midias = $this->pub($p)->midias;
        $this->assertSame(['tos/img-2', 'tos/img-3'], array_values($midias['fotos']));
        $this->assertSame('v-1', $midias['video']['id']);
        $this->assertSame(['fotos', 'video'], array_keys($midias));
    }

    public function test_falha_de_rede_mantem_os_temporarios_e_a_nova_tentativa_nao_reenvia_midias(): void
    {
        $p = $this->produtoCompleto('M6');
        $this->fakeTiktok();
        $this->enviarEmBlocos($p->id, 'foto', 'lado.jpg', $this->jpeg(320), 5000);
        $this->enviarEmBlocos($p->id, 'video', 'demo.mp4', str_repeat('v', 4000), 1500);

        $this->criacao = 'rede';
        $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertNotEmpty(Storage::disk('local')->files('tiktok-midia/'.$this->loja->id.'/'.$p->id), 'sem confirmação: arquivos ficam para a nova tentativa');
        $this->assertCount(2, $this->chamadasDe('POST', '/product/202309/images/upload'));
        $this->assertCount(1, $this->chamadasDe('POST', '/product/202309/files/upload'));

        $this->criacao = 'ok';
        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertSame(1, $r['data']['criados'], $r['message']);
        $this->assertCount(2, $this->chamadasDe('POST', '/product/202309/images/upload'), 'nada reenviado');
        $this->assertCount(1, $this->chamadasDe('POST', '/product/202309/files/upload'), 'vídeo não reenviado');
        $criacoes = $this->chamadasDe('POST', '/product/202309/products');
        $this->assertSame($criacoes[0]['body']['main_images'], $criacoes[1]['body']['main_images']);
        $this->assertSame($criacoes[0]['body']['video'], $criacoes[1]['body']['video']);
        $this->assertFalse(Storage::disk('local')->exists('tiktok-midia/'.$this->loja->id.'/'.$p->id));
    }

    public function test_produto_que_ja_existe_na_tiktok_descarta_as_midias_sem_envia_las(): void
    {
        $p = $this->produtoCompleto('M7');
        $this->remoto = [['id' => 'PX', 'status' => 'ACTIVATE', 'skus' => [['id' => 'SX', 'seller_sku' => 'M7']]]];
        $this->fakeTiktok();
        $this->enviarEmBlocos($p->id, 'foto', 'lado.jpg', $this->jpeg(320), 5000);

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertSame(1, $r['data']['vinculados']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/images/upload'));
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/files/upload'));
        $this->assertFalse(Storage::disk('local')->exists('tiktok-midia/'.$this->loja->id.'/'.$p->id));
        $this->assertStringContainsString('não foram enviados', $r['message']);
    }

    public function test_foto_adicional_invalida_vira_erro_claro_e_nada_e_criado(): void
    {
        $p = $this->produtoCompleto('M8');
        $this->fakeTiktok();
        Storage::disk('local')->put('tiktok-midia/'.$this->loja->id.'/'.$p->id.'/foto-aaaaaaaaaaaa-pequena.jpg', $this->jpeg(100));

        $r = $this->servico()->publicar($this->loja, [$p->id]);

        $this->assertFalse($r['ok']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'));
        $this->assertStringContainsString('Foto adicional', (string) $this->pub($p)->erro);
    }

    public function test_sincronizacao_de_preco_e_estoque_nunca_envia_midias(): void
    {
        foreach (['LojaVirtualTiktokProdutosService.php'] as $arquivo) {
            $fonte = (string) file_get_contents(app_path('Support/TikTokShop/'.$arquivo));
            $this->assertStringNotContainsString('images/upload', $fonte);
            $this->assertStringNotContainsString('files/upload', $fonte);
            $this->assertStringNotContainsString('main_images', $fonte);
            $this->assertStringNotContainsString('TiktokMidiaTemporaria', $fonte);
            $this->assertStringNotContainsString('enviarArquivo', $fonte);
        }
    }

    public function test_corpo_do_create_product_limita_a_9_imagens(): void
    {
        $extras = array_map(static fn (int $i): string => 'tos/x'.$i, range(1, 12));
        $corpo = LojaVirtualTiktokPublicacaoService::montarCorpo([
            'titulo' => 'T', 'descricao' => 'D', 'categoria_id' => '1', 'categoria_versao' => null, 'imagem_uri' => 'tos/main',
            'imagens_extras' => $extras, 'video_id' => 'v1',
            'sku' => 'A', 'preco' => 1.0, 'moeda' => 'BRL', 'deposito_id' => 'W', 'quantidade' => 1, 'identificador' => null,
            'peso_kg' => 1.0, 'dimensoes' => ['c' => 1, 'l' => 1, 'a' => 1], 'atributos' => [], 'external_id' => 'e', 'chave' => 'k',
        ]);

        $this->assertCount(9, $corpo['main_images']);
        $this->assertSame('tos/main', $corpo['main_images'][0]['uri']);
        $this->assertSame(['id' => 'v1'], $corpo['video']);
    }

    // ------------------------------------------------------------------ grupo do ERP → categoria da TikTok

    public function test_memoriza_a_categoria_por_grupo_e_reaproveita_nos_proximos_produtos_sem_api(): void
    {
        $a = $this->produtoCompleto('G1', comCategoria: false);
        $b = $this->produtoCompleto('G2', comCategoria: false);
        $c = $this->produtoCompleto('G3', comCategoria: false);
        $this->definirGrupo($a, 'Fones de Ouvido');
        $this->definirGrupo($b, '  fones   de ouvido ');
        $this->definirGrupo($c, 'Capas');
        $this->fakeTiktok();

        $r = $this->servico()->salvarDados($this->loja, [$a->id], [
            'categoria_id' => '700001', 'categoria_nome' => 'Fones', 'categoria_versao' => 'v1',
            'atributos' => ['100' => ['id' => 'v1']], 'lembrar_grupo' => true,
        ]);

        $this->assertSame(['Fones de Ouvido'], $r['data']['grupos']);
        $this->assertSame(1, DB::table('loja_virtual_tiktok_grupos')->count());

        $diag = $this->servico()->diagnosticar($this->loja, [$a->id, $b->id, $c->id]);
        $this->assertNotContains('categoria', $diag[$b->id]['campos'], 'mesmo grupo (mesmo com caixa/espaços): categoria aplicada');
        $this->assertContains('categoria', $diag[$c->id]['campos'], 'outro grupo sem vínculo: pede categoria');

        $pubB = $this->pub($b);
        $this->assertSame('700001', $pubB->categoria_id);
        $this->assertSame('Fones', $pubB->categoria_nome);
        $this->assertTrue($pubB->categoria_do_grupo);
        $this->assertNull($pubB->atributos, 'atributos (marca, volume, tamanho...) não são replicados pelo grupo');
        $this->assertNull(DB::table('loja_virtual_tiktok_grupos')->value('atributos'), 'o vínculo guarda só a categoria');
        $this->assertSame(['100' => ['id' => 'v1']], $this->pub($a)->atributos, 'o produto onde foram informados mantém os seus');

        // Atributos de um produto não vazam para os outros do grupo.
        $this->servico()->salvarDados($this->loja, [$b->id], ['atributos' => ['100' => ['id' => 'v9']]]);
        $this->assertSame(['100' => ['id' => 'v9']], $this->pub($b)->atributos);
        $this->assertSame('700001', $this->pub($b)->categoria_id, 'salvar só atributos não troca a categoria');
        $this->assertSame(['100' => ['id' => 'v1']], $this->pub($a)->atributos);

        $linhas = collect($this->servico()->linhas($this->loja)['linhas'])->keyBy('product_id');
        $this->assertSame('Fones', $linhas[$b->id]['categoria']);
        $this->assertTrue($linhas[$b->id]['categoria_do_grupo']);
        $this->assertSame('', $linhas[$c->id]['categoria']);

        $this->assertSame([], $this->chamadas, 'nenhuma chamada à API para reaproveitar a categoria');
    }

    public function test_produto_do_grupo_exige_atributos_proprios_e_a_opcao_de_lembrar_vem_desmarcada(): void
    {
        $a = $this->produtoCompleto('G11', comCategoria: false);
        $b = $this->produtoCompleto('G12', comCategoria: false);
        $this->definirGrupo($a, 'Perfumes');
        $this->definirGrupo($b, 'Perfumes');
        $this->atributos = [['id' => '100', 'name' => 'Volume', 'type' => 'PRODUCT_PROPERTY', 'is_requried' => true, 'is_customizable' => true, 'values' => []]];
        $this->fakeTiktok();

        $this->servico()->salvarDados($this->loja, [$a->id], [
            'categoria_id' => '800', 'categoria_nome' => 'Perfumes', 'categoria_versao' => 'v1',
            'atributos' => ['100' => ['name' => '100 ml']], 'lembrar_grupo' => true,
        ]);

        $r = $this->servico()->publicar($this->loja, [$b->id]);

        $this->assertSame(0, $r['data']['criados']);
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/products'), 'sem o atributo do produto nada é enviado');
        $this->assertStringContainsString('Volume', (string) $this->pub($b)->erro);

        $this->servico()->salvarDados($this->loja, [$b->id], ['atributos' => ['100' => ['name' => '50 ml']]]);
        $r = $this->servico()->publicar($this->loja, [$b->id]);

        $this->assertSame(1, $r['data']['criados'], $r['message']);
        $corpo = $this->chamadasDe('POST', '/product/202309/products')[0]['body'];
        $this->assertSame('800', $corpo['category_id']);
        $this->assertSame([['id' => '100', 'values' => [['name' => '50 ml']]]], $corpo['product_attributes']);

        $this->assertFalse((new \ReflectionProperty(\App\Filament\Resources\LojaVirtualResource\Pages\ListLojasVirtuais::class, 'tiktokPubLembrarGrupo'))->getDefaultValue());
    }

    public function test_produto_do_grupo_publica_com_a_categoria_memorizada(): void
    {
        $a = $this->produtoCompleto('G4', comCategoria: false);
        $b = $this->produtoCompleto('G5', comCategoria: false);
        $this->definirGrupo($a, 'Cabos');
        $this->definirGrupo($b, 'Cabos');
        $this->fakeTiktok();

        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '600009', 'categoria_nome' => 'Cabos USB', 'categoria_versao' => 'v1', 'lembrar_grupo' => true]);
        $r = $this->servico()->publicar($this->loja, [$b->id]);

        $this->assertSame(1, $r['data']['criados'], $r['message']);
        $corpo = $this->chamadasDe('POST', '/product/202309/products')[0]['body'];
        $this->assertSame('600009', $corpo['category_id']);
        $this->assertSame([], $this->chamadasDe('GET', '/product/202309/categories'), 'sem busca de categoria');
        $this->assertSame([], $this->chamadasDe('POST', '/product/202309/categories/recommend'));
    }

    public function test_categoria_individual_tem_prioridade_e_nao_altera_o_vinculo_do_grupo(): void
    {
        $a = $this->produtoCompleto('G6', comCategoria: false);
        $b = $this->produtoCompleto('G7', comCategoria: false);
        $c = $this->produtoCompleto('G8', comCategoria: false);
        foreach ([$a, $b, $c] as $p) {
            $this->definirGrupo($p, 'Eletro');
        }

        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '111', 'categoria_nome' => 'Cat A', 'lembrar_grupo' => true]);
        $this->servico()->diagnosticar($this->loja, [$b->id, $c->id]); // aplica a do grupo
        $this->assertSame('111', $this->pub($b)->categoria_id);

        // Alteração individual (sem lembrar): só o produto B muda; o grupo continua com a 111.
        $this->servico()->salvarDados($this->loja, [$b->id], ['categoria_id' => '222', 'categoria_nome' => 'Cat B', 'lembrar_grupo' => false]);
        $this->assertSame('222', $this->pub($b)->categoria_id);
        $this->assertFalse($this->pub($b)->categoria_do_grupo);
        $this->assertSame('111', DB::table('loja_virtual_tiktok_grupos')->value('categoria_id'));

        // Trocar o vínculo do grupo propaga só para quem herdou do grupo (C), nunca para o escolhido à mão (B).
        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '333', 'categoria_nome' => 'Cat Nova', 'lembrar_grupo' => true]);
        $this->servico()->diagnosticar($this->loja, [$b->id, $c->id]);
        $this->assertSame('222', $this->pub($b)->categoria_id);
        $this->assertSame('333', $this->pub($c)->categoria_id);
        $this->assertSame(1, DB::table('loja_virtual_tiktok_grupos')->count(), 'um vínculo por grupo');
    }

    public function test_sem_lembrar_nao_cria_vinculo_e_esquecer_remove_so_o_vinculo(): void
    {
        $a = $this->produtoCompleto('G9', comCategoria: false);
        $this->definirGrupo($a, 'Diversos');

        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '1', 'categoria_nome' => 'X', 'lembrar_grupo' => false]);
        $this->assertSame(0, DB::table('loja_virtual_tiktok_grupos')->count());

        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '1', 'categoria_nome' => 'X', 'lembrar_grupo' => true]);
        $mapa = $this->servico()->mapeamentosDeGrupo($this->loja);
        $this->assertCount(1, $mapa);

        $this->assertTrue($this->servico()->esquecerGrupo($this->loja, (int) array_values($mapa)[0]['id']));
        $this->assertSame([], $this->servico()->mapeamentosDeGrupo($this->loja));
        $this->assertSame('1', $this->pub($a)->categoria_id, 'o produto já preenchido continua como está');
    }

    public function test_vinculo_de_grupo_e_por_loja(): void
    {
        $a = $this->produtoCompleto('G10', comCategoria: false);
        $this->definirGrupo($a, 'Geral');
        $this->servico()->salvarDados($this->loja, [$a->id], ['categoria_id' => '9', 'categoria_nome' => 'Z', 'lembrar_grupo' => true]);

        $outra = new LojaVirtual;
        $outra->id = $this->loja->id + 1;
        $this->assertSame([], $this->servico()->mapeamentosDeGrupo($outra));
    }

    public function test_rota_de_envio_de_midias_exige_login(): void
    {
        $this->assertSame('/admin/erp/tiktok/midia', route('erp.tiktok.midia', [], false));
        $middlewares = app('router')->getRoutes()->getByName('erp.tiktok.midia')->gatherMiddleware();
        $this->assertContains('auth', $middlewares);
        $this->assertContains('web', $middlewares);
    }

    public function test_controlador_recusa_sem_permissao_e_aceita_bloco_binario_do_usuario_autorizado(): void
    {
        $p = $this->produtoCompleto('M9');
        $cabecalhos = static fn (array $extra = []): array => $extra + [
            'HTTP_X_TT_LOJA' => (string) 1, 'HTTP_X_TT_PRODUTO' => (string) 1, 'HTTP_X_TT_TIPO' => 'foto',
            'HTTP_X_TT_UPLOAD' => str_repeat('ab', 16), 'HTTP_X_TT_NOME' => rawurlencode('Foto Lado.jpg'),
            'HTTP_X_TT_OFFSET' => '0', 'CONTENT_TYPE' => 'application/octet-stream',
        ];
        $bytes = $this->jpeg(320);
        $requisicao = fn (array $extra = []) => HttpRequest::create('/admin/erp/tiktok/midia', 'POST', [], [], [], $cabecalhos($extra + ['HTTP_X_TT_TOTAL' => (string) strlen($bytes)]), $bytes);
        $controlador = app(TiktokMidiaUploadController::class);

        $this->assertSame(403, $controlador($requisicao())->getStatusCode(), 'sem login');

        $admin = new User(['name' => 'Admin']);
        $admin->forceFill(['is_admin' => true, 'ativo' => true, 'id' => 1, 'empresa_id' => 1]);
        $this->actingAs($admin);
        ErpContext::clearMemo();

        $this->assertSame(404, $controlador($requisicao(['HTTP_X_TT_PRODUTO' => '999']))->getStatusCode(), 'produto de outra loja');

        $resposta = $controlador($requisicao());
        $this->assertSame(200, $resposta->getStatusCode(), (string) $resposta->getContent());
        $this->assertTrue((bool) $resposta->getData(true)['concluido']);
        $this->assertCount(1, TiktokMidiaTemporaria::listar($this->loja->id, $p->id)['fotos']);
    }

    public function test_visualizacao_de_midias_gera_miniatura_leve_e_so_entrega_o_arquivo_completo_sob_demanda(): void
    {
        $p = $this->produtoCompleto('V1');
        $foto = $this->enviarEmBlocos($p->id, 'foto', 'Foto Muito Comprida Do Produto Lado A.jpg', $this->jpeg(600), 1024 * 1024);
        $video = $this->enviarEmBlocos($p->id, 'video', 'filme.mp4', 'fake-video-bytes', 1024 * 1024);
        $this->assertTrue($foto['ok'] && $video['ok']);

        $this->assertNull(TiktokMidiaTemporaria::caminho($this->loja->id, $p->id, '../../.env'), 'só nomes do padrão gerado');

        $origem = TiktokMidiaTemporaria::caminho($this->loja->id, $p->id, $foto['arquivo']);
        $this->assertNotNull($origem);
        $mini = TiktokMidiaTemporaria::miniaturaFoto($this->loja->id, $p->id, $foto['arquivo'], $origem);
        $this->assertNotNull($mini);
        $this->assertSame([140, 140], array_slice(getimagesize($mini), 0, 2));
        $this->assertLessThan(filesize($origem), filesize($mini));
        $this->assertCount(1, TiktokMidiaTemporaria::listar($this->loja->id, $p->id)['fotos'], 'miniatura não vira foto da lista');

        // Capa do vídeo: só JPEG pequeno e só para vídeo existente.
        $this->assertFalse(TiktokMidiaTemporaria::salvarCapaVideo($this->loja->id, $p->id, $video['arquivo'], 'não é imagem')['ok']);
        $this->assertFalse(TiktokMidiaTemporaria::salvarCapaVideo($this->loja->id, $p->id, $foto['arquivo'], $this->jpeg(140))['ok'], 'foto não recebe capa');
        $this->assertTrue(TiktokMidiaTemporaria::salvarCapaVideo($this->loja->id, $p->id, $video['arquivo'], $this->jpeg(140))['ok']);
        $this->assertNotNull(TiktokMidiaTemporaria::capaVideo($this->loja->id, $p->id, $video['arquivo']));

        $admin = new User(['name' => 'Admin']);
        $admin->forceFill(['is_admin' => true, 'ativo' => true, 'id' => 1, 'empresa_id' => 1]);
        $this->actingAs($admin);
        ErpContext::clearMemo();
        $c = app(TiktokMidiaVisualizarController::class);
        $req = fn (array $q) => HttpRequest::create('/admin/erp/tiktok/midia/ver', 'GET', ['loja' => $this->loja->id, 'produto' => $p->id] + $q);

        $this->assertSame('image/jpeg', $c->ver($req(['arq' => $foto['arquivo'], 'mini' => 1]))->headers->get('Content-Type'));
        $this->assertSame(200, $c->ver($req(['arq' => $video['arquivo'], 'mini' => 1]))->getStatusCode(), 'capa do vídeo');
        $this->assertSame(200, $c->ver($req(['arq' => $video['arquivo']]))->getStatusCode(), 'vídeo completo só ao pedir');

        Storage::disk('public')->put('produtos/V1.jpg', $this->jpeg(500));
        $principal = $c->ver($req(['arq' => 'principal', 'mini' => 1]));
        $this->assertSame([140, 140], array_slice(getimagesize($principal->getFile()->getPathname()), 0, 2), 'miniatura da foto do ERP');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $c->ver($req(['arq' => 'foto-aaaaaaaaaaaa-nao-existe.jpg']));
    }

    public function test_remover_midia_apaga_tambem_a_miniatura_e_a_capa(): void
    {
        $p = $this->produtoCompleto('V2');
        $video = $this->enviarEmBlocos($p->id, 'video', 'filme.mp4', 'fake-video-bytes', 1024 * 1024);
        TiktokMidiaTemporaria::salvarCapaVideo($this->loja->id, $p->id, $video['arquivo'], $this->jpeg(140));
        $this->assertNotNull(TiktokMidiaTemporaria::capaVideo($this->loja->id, $p->id, $video['arquivo']));

        TiktokMidiaTemporaria::remover($this->loja->id, $p->id, $video['arquivo']);

        $this->assertNull(TiktokMidiaTemporaria::capaVideo($this->loja->id, $p->id, $video['arquivo']));
        $this->assertNull(TiktokMidiaTemporaria::listar($this->loja->id, $p->id)['video']);
    }

    /**
     * @return array{ok: bool, http: int, message: string, concluido: bool, arquivo: string}
     */
    private function enviarEmBlocos(int $produtoId, string $tipo, string $nome, string $bytes, int $bloco): array
    {
        usleep(3000); // a ordem das mídias segue o instante da conclusão (ms)
        $id = bin2hex(random_bytes(16));
        $total = strlen($bytes);
        $r = ['ok' => true, 'http' => 200, 'message' => 'OK', 'concluido' => false, 'arquivo' => ''];

        for ($offset = 0; $offset < $total; $offset += $bloco) {
            $r = TiktokMidiaTemporaria::receberBloco($this->loja->id, $produtoId, $tipo, $id, $nome, $total, $offset, substr($bytes, $offset, $bloco));

            if (! $r['ok']) {
                return $r;
            }
        }

        return $r;
    }

    private function jpeg(int $lado, string $formato = 'jpeg'): string
    {
        ob_start();
        $img = imagecreatetruecolor($lado, $lado);
        $formato === 'png' ? imagepng($img) : imagejpeg($img);

        return (string) ob_get_clean();
    }

    private function servico(): LojaVirtualTiktokPublicacaoService
    {
        return app(LojaVirtualTiktokPublicacaoService::class);
    }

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

    private function produto(string $codigo, float $preco = 25.90, float $estoque = 7, ?string $codigoBarras = null): Product
    {
        $p = new Product;
        $p->forceFill([
            'codigo' => $codigo, 'codigo_barras' => $codigoBarras, 'descricao' => 'PRODUTO '.$codigo,
            'ativo' => true, 'preco_venda' => $preco, 'estoque' => $estoque,
        ])->save();

        LojaVirtualProduto::query()->create(['loja_virtual_id' => $this->loja->id, 'product_id' => $p->id, 'ativo' => true, 'ordem' => 0]);

        return $p;
    }

    private function produtoCompleto(string $codigo, ?string $codigoBarras = null, bool $comDimensoes = true, bool $comCategoria = true, int $fotoLado = 400): Product
    {
        $p = $this->produto($codigo, 25.90, 7, $codigoBarras);

        ob_start();
        $img = imagecreatetruecolor($fotoLado, $fotoLado);
        imagejpeg($img);
        Storage::disk('public')->put('produtos/'.$codigo.'.jpg', (string) ob_get_clean());

        Product::query()->whereKey($p->id)->update(['foto_path' => 'produtos/'.$codigo.'.jpg', 'peso_kg' => 0.35]);

        $dados = [];

        if ($comCategoria) {
            $dados += ['categoria_id' => '600001', 'categoria_nome' => 'Acessórios', 'categoria_versao' => 'v1'];
        }

        if ($comDimensoes) {
            $dados += ['comprimento_cm' => 20, 'largura_cm' => 10, 'altura_cm' => 5];
        }

        if ($dados !== []) {
            LojaVirtualTiktokPublicacao::query()->create(['loja_virtual_id' => $this->loja->id, 'product_id' => $p->id])->forceFill($dados)->save();
        }

        return $p->fresh();
    }

    private function definirGrupo(Product $p, string $grupo): void
    {
        Product::query()->whereKey($p->id)->update(['grupo' => $grupo]);
    }

    private function link(Product $p): LojaVirtualProduto
    {
        return LojaVirtualProduto::query()->where('product_id', $p->id)->firstOrFail();
    }

    private function pub(Product $p): LojaVirtualTiktokPublicacao
    {
        return LojaVirtualTiktokPublicacao::query()->where('product_id', $p->id)->firstOrFail();
    }

    /**
     * @return list<array{method: string, path: string, query: array<string, string>, body: array<string, mixed>, multipart: bool}>
     */
    private function chamadasDe(string $metodo, string $path): array
    {
        return array_values(array_filter($this->chamadas, fn (array $c): bool => $c['method'] === $metodo && $c['path'] === $path));
    }

    private function fakeTiktok(): void
    {
        $contadorImagem = 0;
        $contadorVideo = 0;

        Http::fake(function (Request $request) use (&$contadorImagem, &$contadorVideo) {
            $this->registrar($request);

            $metodo = $request->method();
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $corpo = $metodo === 'POST' && ! $request->isMultipart() ? (array) json_decode($request->body(), true) : [];

            if ($metodo === 'POST' && $path === '/product/202309/products/search') {
                $filtro = array_map('strtoupper', (array) ($corpo['seller_skus'] ?? []));
                $lista = array_values(array_filter(
                    $this->remoto,
                    fn (array $p): bool => collect($p['skus'])->contains(fn (array $s): bool => in_array(strtoupper($s['seller_sku']), $filtro, true)),
                ));

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['products' => $lista]]);
            }

            if ($metodo === 'POST' && in_array($path, ['/product/202309/images/upload', '/product/202309/files/upload'], true)) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $consulta);

                if (isset($consulta['shop_cipher']) || $this->uploadRecusado) {
                    // Como a TikTok real: upload não aceita shop_cipher.
                    return Http::response(['code' => 36009004, 'message' => "The 'shop_cipher' query parameter is not required for this request."], 400);
                }
            }

            if ($metodo === 'POST' && $path === '/product/202309/images/upload') {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['uri' => 'tos/img-'.(++$contadorImagem), 'url' => 'https://x/y']]);
            }

            if ($metodo === 'POST' && $path === '/product/202309/files/upload') {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['id' => 'v-'.(++$contadorVideo), 'url' => 'https://x/v', 'name' => 'video.mp4', 'format' => 'MP4']]);
            }

            if ($metodo === 'GET' && $path === '/logistics/202309/warehouses') {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['warehouses' => [
                    ['id' => 'WR', 'type' => 'RETURN_WAREHOUSE', 'effect_status' => 'ENABLED', 'is_default' => true],
                    ['id' => 'WX', 'type' => 'SALES_WAREHOUSE', 'effect_status' => 'DISABLED', 'is_default' => false],
                    ['id' => 'W1', 'type' => 'SALES_WAREHOUSE', 'effect_status' => 'ENABLED', 'is_default' => true],
                ]]]);
            }

            if ($metodo === 'GET' && preg_match('#^/product/202309/categories/\d+/attributes$#', $path)) {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['attributes' => $this->atributos]]);
            }

            if ($metodo === 'GET' && $path === '/product/202309/categories') {
                if ($this->errosCategoria !== []) {
                    $codigo = array_shift($this->errosCategoria);

                    return Http::response(['code' => $codigo, 'message' => 'All region shops must use V2 categories.'], 400);
                }

                return Http::response(['code' => 0, 'message' => 'Success', 'data' => ['categories' => $this->categoriasFake ?? [
                    ['id' => '700001', 'parent_id' => '700', 'local_name' => 'Fones de ouvido', 'is_leaf' => true, 'permission_statuses' => ['AVAILABLE']],
                    ['id' => '700', 'parent_id' => '0', 'local_name' => 'Eletrônicos', 'is_leaf' => false, 'permission_statuses' => ['AVAILABLE']],
                    ['id' => '700002', 'parent_id' => '700', 'local_name' => 'Fones restritos', 'is_leaf' => true, 'permission_statuses' => ['INVITE_ONLY']],
                ]]]);
            }

            if ($metodo === 'POST' && $path === '/product/202309/categories/recommend') {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => [
                    'leaf_category_id' => '700001',
                    'categories' => [
                        ['id' => '700001', 'is_leaf' => true, 'level' => 2, 'name' => 'Fones de ouvido'],
                        ['id' => '700', 'is_leaf' => false, 'level' => 1, 'name' => 'Eletrônicos'],
                    ],
                ]]);
            }

            if ($metodo === 'POST' && $path === '/product/202309/products') {
                return $this->responderCriacao($corpo);
            }

            if ($metodo === 'GET' && preg_match('#^/product/202309/products/(\w+)$#', $path, $m)) {
                return Http::response(['code' => 0, 'message' => 'Success', 'data' => $this->detalhes[$m[1]] ?? ['status' => 'PENDING']]);
            }

            return Http::response(['code' => 0, 'message' => 'Success', 'data' => []]);
        });
    }

    /**
     * @param  array<string, mixed>  $corpo
     */
    private function responderCriacao(array $corpo)
    {
        if ($this->criacao === 'rede') {
            throw new ConnectionException('cURL error 28: timeout');
        }

        if ($this->criacao === 'recusa') {
            return Http::response(['code' => 12052104, 'message' => 'property is required'], 400);
        }

        if ($this->criacao === 'duplicado') {
            if ($this->remotoAposErro !== null) {
                $this->remoto = $this->remotoAposErro;
            }

            return Http::response(['code' => 12052996, 'message' => 'external_id duplicated'], 400);
        }

        $n = $this->contadorCriacao++;
        $sku = (string) ($corpo['skus'][0]['seller_sku'] ?? '');

        return Http::response(['code' => 0, 'message' => 'Success', 'data' => [
            'product_id' => 'P'.(900 + $n),
            'skus' => [['id' => 'S'.(900 + $n), 'seller_sku' => $sku]],
        ]]);
    }

    private function registrar(Request $request): void
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        $this->chamadas[] = [
            'method' => $request->method(),
            'path' => (string) parse_url($request->url(), PHP_URL_PATH),
            'query' => $query,
            'body' => $request->method() === 'POST' && ! $request->isMultipart() ? (array) json_decode($request->body(), true) : [],
            'multipart' => $request->isMultipart(),
        ];
    }
}
