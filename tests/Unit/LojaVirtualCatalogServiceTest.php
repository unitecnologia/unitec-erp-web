<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\EstoqueReserva;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\PriceTable;
use App\Models\Product;
use App\Models\ProductEmpresaPreco;
use App\Models\ProductEstoqueSaldo;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\LojaVirtual\LojaVirtualCatalogService;
use App\Support\Erp\LojaVirtual\LojaVirtualPrecoResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Schema mínimo (sem MigratesSqliteMemory): migrate :memory: completo
 * ainda quebra em migration legada neste ambiente.
 */
class LojaVirtualCatalogServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->criarSchemaMinimo();
    }

    public function test_build_payload_inclui_produto_ativo_e_tombstone_incremental(): void
    {
        [$empresa, $estoque] = $this->criarEmpresaComEstoque('EMPRESA LOJA VIRTUAL TEST');

        $produtoAtivo = $this->criarProduto('LV-1', 'COMPUTADOR TESTE', 1500, 5);
        $produtoInativo = $this->criarProduto('LV-2', 'IMPRESSORA OFF', 800, 2);

        $loja = $this->criarLoja($empresa, $estoque, 'SITE UNITEC', 'https://unitecnologiasc.com.br');

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produtoAtivo->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $linkOff = LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produtoInativo->id,
            'ativo' => false,
            'ordem' => 1,
        ]);

        $service = app(LojaVirtualCatalogService::class);

        $full = $service->buildPayload($loja);

        $this->assertSame((string) $loja->uuid, $full['meta']['loja_uuid']);
        $this->assertSame((int) $empresa->id, $full['meta']['empresa_id']);
        $this->assertNotEmpty($full['signature']);
        $this->assertCount(1, $full['products']);
        $this->assertTrue((bool) $full['products'][0]['ativo']);
        $this->assertSame('LV-1', $full['products'][0]['codigo']);
        $this->assertArrayHasKey('preco', $full['products'][0]);
        $this->assertArrayHasKey('estoque_disponivel', $full['products'][0]);
        $this->assertSame('INFORMATICA', $full['grupos'][0]['nome'] ?? null);

        $linkOff->forceFill(['updated_at' => now()])->save();

        $since = Carbon::now()->subMinute();
        $delta = $service->buildPayload($loja, $since);

        $ids = collect($delta['products'])->pluck('id')->all();
        $this->assertContains((int) $produtoAtivo->id, $ids);
        $this->assertContains((int) $produtoInativo->id, $ids);

        $tombstone = collect($delta['products'])->firstWhere('id', (int) $produtoInativo->id);
        $this->assertNotNull($tombstone);
        $this->assertFalse((bool) $tombstone['ativo']);
        $this->assertArrayNotHasKey('preco', $tombstone);
    }

    public function test_credencial_fica_cifrada_e_oculta_na_serializacao(): void
    {
        [$empresa] = $this->criarEmpresaComEstoque('EMPRESA CRYPTO LOJA', criarEstoque: false);

        $loja = LojaVirtual::query()->create([
            'empresa_id' => $empresa->id,
            'nome' => 'LOJA CRYPTO',
            'url' => 'https://example.com',
            'credencial' => 'plain-secret-value',
            'ativo' => true,
        ]);

        $raw = DB::table('lojas_virtuais')->where('id', $loja->id)->value('credencial');

        $this->assertNotSame('plain-secret-value', $raw);
        $this->assertSame('plain-secret-value', $loja->fresh()->credencial);
        $this->assertArrayNotHasKey('credencial', $loja->fresh()->toArray());
    }

    public function test_duas_empresas_tem_catalogos_e_precos_isolados(): void
    {
        [$empresaA, $estoqueA] = $this->criarEmpresaComEstoque('EMPRESA A');
        [$empresaB, $estoqueB] = $this->criarEmpresaComEstoque('EMPRESA B');

        $produto = $this->criarProduto('SKU-1', 'SISTEMA UNI', 100, 10);

        ProductEmpresaPreco::query()->create([
            'product_id' => $produto->id,
            'empresa_id' => $empresaA->id,
            'preco_venda' => 199.90,
            'preco_atacado' => 0,
            'preco_especial' => 0,
        ]);

        ProductEmpresaPreco::query()->create([
            'product_id' => $produto->id,
            'empresa_id' => $empresaB->id,
            'preco_venda' => 249.90,
            'preco_atacado' => 0,
            'preco_especial' => 0,
        ]);

        ProductEstoqueSaldo::query()->create([
            'product_id' => $produto->id,
            'estoque_id' => $estoqueA->id,
            'quantidade' => 3,
        ]);

        ProductEstoqueSaldo::query()->create([
            'product_id' => $produto->id,
            'estoque_id' => $estoqueB->id,
            'quantidade' => 7,
        ]);

        $lojaA = $this->criarLoja($empresaA, $estoqueA, 'LOJA A', 'https://a.example.com');
        $lojaB = $this->criarLoja($empresaB, $estoqueB, 'LOJA B', 'https://b.example.com');

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $lojaA->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $lojaB->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $service = app(LojaVirtualCatalogService::class);
        $payloadA = $service->buildPayload($lojaA);
        $payloadB = $service->buildPayload($lojaB);

        $this->assertSame((int) $empresaA->id, $payloadA['meta']['empresa_id']);
        $this->assertSame((int) $empresaB->id, $payloadB['meta']['empresa_id']);
        $this->assertNotSame($payloadA['meta']['loja_uuid'], $payloadB['meta']['loja_uuid']);

        $this->assertSame(199.90, $payloadA['products'][0]['preco']);
        $this->assertSame(249.90, $payloadB['products'][0]['preco']);
        $this->assertSame(3.0, $payloadA['products'][0]['estoque']);
        $this->assertSame(7.0, $payloadB['products'][0]['estoque']);
    }

    public function test_estoque_disponivel_desconta_reserva_do_deposito_origem(): void
    {
        [$empresa, $estoque] = $this->criarEmpresaComEstoque('EMPRESA ESTOQUE');
        $produto = $this->criarProduto('PC-1', 'COMPUTADOR', 1000, 0);

        ProductEstoqueSaldo::query()->create([
            'product_id' => $produto->id,
            'estoque_id' => $estoque->id,
            'quantidade' => 10,
        ]);

        EstoqueReserva::query()->create([
            'product_id' => $produto->id,
            'estoque_id' => $estoque->id,
            'quantidade' => 4,
            'status' => EstoqueReserva::STATUS_ATIVA,
        ]);

        $loja = $this->criarLoja($empresa, $estoque, 'LOJA ESTOQUE', 'https://estoque.example.com');

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $row = app(LojaVirtualCatalogService::class)->buildPayload($loja)['products'][0];

        $this->assertSame(10.0, $row['estoque']);
        $this->assertSame(4.0, $row['estoque_reservado']);
        $this->assertSame(6.0, $row['estoque_disponivel']);
    }

    public function test_preco_respeita_tabela_atacado_da_loja(): void
    {
        [$empresa, $estoque] = $this->criarEmpresaComEstoque('EMPRESA TABELA');
        $produto = $this->criarProduto('IMP-1', 'IMPRESSORA', 500, 1, precoAtacado: 420);

        ProductEmpresaPreco::query()->create([
            'product_id' => $produto->id,
            'empresa_id' => $empresa->id,
            'preco_venda' => 500,
            'preco_atacado' => 420,
            'preco_especial' => 0,
        ]);

        $tabelaAtacado = PriceTable::query()->create([
            'codigo' => '2',
            'descricao' => 'ATACADO',
            'ativo' => true,
        ]);

        $loja = $this->criarLoja($empresa, $estoque, 'LOJA ATACADO', 'https://atacado.example.com', $tabelaAtacado->id);

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $row = app(LojaVirtualCatalogService::class)->buildPayload($loja)['products'][0];

        $this->assertSame(420.0, $row['preco']);
    }

    public function test_lookup_e_grade_apresentam_mesmo_preco_da_empresa_e_tabela(): void
    {
        [$empresa] = $this->criarEmpresaComEstoque('EMPRESA LOOKUP PRECO');

        // Master com preço 0 — o bug do lookup aparecia ao selecionar só id/codigo/descricao.
        $produto = Product::query()->create([
            'codigo' => 'SKU-990',
            'descricao' => 'PRODUTO LOOKUP',
            'grupo' => 'INFORMATICA',
            'unidade' => 'UN',
            'ativo' => true,
            'preco_venda' => 0,
            'preco_atacado' => 0,
            'preco_especial' => 0,
            'estoque' => 1,
        ]);

        ProductEmpresaPreco::query()->create([
            'product_id' => $produto->id,
            'empresa_id' => $empresa->id,
            'preco_venda' => 9.90,
            'preco_atacado' => 8.50,
            'preco_especial' => 0,
        ]);

        $tabelaAtacado = PriceTable::query()->create([
            'codigo' => '2',
            'descricao' => 'ATACADO',
            'ativo' => true,
        ]);

        $resolver = app(LojaVirtualPrecoResolver::class);

        // Simula o select enxuto do lookup (antes faltavam as colunas de preço).
        $lookupRows = Product::query()
            ->whereKey($produto->id)
            ->get(['id', 'codigo', 'descricao', 'preco_venda', 'preco_atacado', 'preco_especial']);

        $precoLookup = $resolver->resolveMany(
            $lookupRows,
            (int) $empresa->id,
            (int) $tabelaAtacado->id,
        )[(int) $produto->id] ?? null;

        $gradeProduct = Product::query()
            ->whereKey($produto->id)
            ->first(['id', 'codigo', 'descricao', 'grupo', 'preco_venda', 'preco_atacado', 'preco_especial']);

        $precoGrade = $resolver->resolve(
            $gradeProduct,
            (int) $empresa->id,
            (int) $tabelaAtacado->id,
        );

        $this->assertSame(8.50, $precoLookup);
        $this->assertSame(8.50, $precoGrade);
        $this->assertSame(ErpMoney::formatBr(8.50), ErpMoney::formatBr($precoLookup));
        $this->assertSame(ErpMoney::formatBr($precoLookup), ErpMoney::formatBr($precoGrade));

        // Overlay varejo da empresa (sem tabela) — também deve bater lookup × grade.
        $lookupVarejo = Product::query()
            ->whereKey($produto->id)
            ->get(['id', 'codigo', 'descricao', 'preco_venda', 'preco_atacado', 'preco_especial']);

        $precoLookupVarejo = $resolver->resolveMany($lookupVarejo, (int) $empresa->id, null)[(int) $produto->id];
        $precoGradeVarejo = $resolver->resolve($gradeProduct->fresh(), (int) $empresa->id, null);

        $this->assertSame(9.90, $precoLookupVarejo);
        $this->assertSame(9.90, $precoGradeVarejo);
    }

    public function test_alteracao_de_reserva_entra_no_delta_e_muda_assinatura(): void
    {
        [$empresa, $estoque] = $this->criarEmpresaComEstoque('EMPRESA DELTA');
        $produto = $this->criarProduto('UNI-1', 'SISTEMA UNI', 100, 5);
        $loja = $this->criarLoja($empresa, $estoque, 'LOJA DELTA', 'https://delta.example.com');

        LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $service = app(LojaVirtualCatalogService::class);
        $antes = $service->buildPayload($loja);
        $since = Carbon::parse($antes['server_time'])->addSecond();

        // Delta sem mudanças relevantes deve ficar vazio.
        Carbon::setTestNow($since->copy()->addSeconds(2));
        $vazio = $service->buildPayload($loja, $since);
        $this->assertSame([], $vazio['products']);

        EstoqueReserva::query()->create([
            'product_id' => $produto->id,
            'estoque_id' => $estoque->id,
            'quantidade' => 2,
            'status' => EstoqueReserva::STATUS_ATIVA,
            'created_at' => $since->copy()->addSeconds(5),
            'updated_at' => $since->copy()->addSeconds(5),
        ]);

        $depois = $service->buildPayload($loja, $since);
        $this->assertCount(1, $depois['products']);
        $this->assertSame(3.0, $depois['products'][0]['estoque_disponivel']);
        $this->assertNotSame($antes['signature'], $service->buildPayload($loja)['signature']);

        Carbon::setTestNow();
    }

    public function test_despublicacao_do_vinculo_gera_tombstone_sem_apagar_linha(): void
    {
        [$empresa, $estoque] = $this->criarEmpresaComEstoque('EMPRESA TOMBSTONE');
        $produto = $this->criarProduto('TOMB-1', 'PRODUTO TOMB', 50, 1);
        $loja = $this->criarLoja($empresa, $estoque, 'LOJA TOMB', 'https://tomb.example.com');

        $link = LojaVirtualProduto::query()->create([
            'loja_virtual_id' => $loja->id,
            'product_id' => $produto->id,
            'ativo' => true,
            'ordem' => 0,
        ]);

        $service = app(LojaVirtualCatalogService::class);
        $this->assertCount(1, $service->buildPayload($loja)['products']);

        $link->update(['ativo' => false]);

        $full = $service->buildPayload($loja);
        $this->assertSame([], $full['products']);

        $delta = $service->buildPayload($loja, Carbon::now()->subMinute());
        $tomb = collect($delta['products'])->firstWhere('id', (int) $produto->id);

        $this->assertNotNull($tomb);
        $this->assertFalse((bool) $tomb['ativo']);
        $this->assertTrue(
            LojaVirtualProduto::query()->whereKey($link->id)->where('ativo', false)->exists()
        );
    }

    /**
     * @return array{0: Empresa, 1: ?Estoque}
     */
    private function criarEmpresaComEstoque(string $nome, bool $criarEstoque = true): array
    {
        $empresa = Empresa::query()->create([
            'nome' => $nome,
            'ativo' => true,
        ]);

        if (! $criarEstoque) {
            return [$empresa, null];
        }

        $estoque = Estoque::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => '1',
            'nome' => 'PRINCIPAL',
            'ativo' => true,
        ]);

        return [$empresa, $estoque];
    }

    private function criarProduto(
        string $codigo,
        string $descricao,
        float $preco,
        float $estoque,
        float $precoAtacado = 0,
    ): Product {
        return Product::query()->create([
            'codigo' => $codigo,
            'descricao' => $descricao,
            'grupo' => 'INFORMATICA',
            'unidade' => 'UN',
            'ativo' => true,
            'preco_venda' => $preco,
            'preco_atacado' => $precoAtacado,
            'estoque' => $estoque,
        ]);
    }

    private function criarLoja(
        Empresa $empresa,
        ?Estoque $estoque,
        string $nome,
        string $url,
        ?int $priceTableId = null,
    ): LojaVirtual {
        return LojaVirtual::query()->create([
            'empresa_id' => $empresa->id,
            'nome' => $nome,
            'url' => $url,
            'credencial' => 'secret-'.$nome,
            'estoque_id' => $estoque?->id,
            'price_table_id' => $priceTableId,
            'ativo' => true,
        ]);
    }

    private function criarSchemaMinimo(): void
    {
        Schema::dropIfExists('loja_virtual_produtos');
        Schema::dropIfExists('lojas_virtuais');
        Schema::dropIfExists('product_estoque_saldos');
        Schema::dropIfExists('product_empresa_precos');
        Schema::dropIfExists('estoque_reservas');
        Schema::dropIfExists('price_tables');
        Schema::dropIfExists('grupos');
        Schema::dropIfExists('products');
        Schema::dropIfExists('estoques');
        Schema::dropIfExists('empresas');

        Schema::create('empresas', function (Blueprint $table): void {
            $table->id();
            $table->string('nome')->nullable();
            $table->string('razao_social')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('estoques', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('codigo')->nullable();
            $table->string('nome')->nullable();
            $table->boolean('ativo')->default(true);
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
            $table->boolean('usa_tab_preco')->default(false);
            $table->string('foto_path')->nullable();
            $table->decimal('preco_venda', 15, 2)->default(0);
            $table->decimal('preco_atacado', 15, 2)->default(0);
            $table->decimal('preco_especial', 15, 2)->default(0);
            $table->decimal('estoque', 15, 3)->default(0);
            $table->timestamps();
        });

        Schema::create('price_tables', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo')->nullable();
            $table->string('descricao')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('grupos', function (Blueprint $table): void {
            $table->id();
            $table->string('nome');
            $table->boolean('ativo')->default(true);
            $table->boolean('mostrar_no_app')->default(true);
            $table->timestamps();
        });

        Schema::create('product_empresa_precos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('empresa_id');
            $table->decimal('preco_compra', 15, 2)->default(0);
            $table->decimal('pct_custos', 15, 2)->default(0);
            $table->decimal('preco_custo', 15, 2)->default(0);
            $table->decimal('pct_lucro', 15, 2)->default(0);
            $table->decimal('preco_venda', 15, 2)->default(0);
            $table->decimal('preco_atacado', 15, 2)->default(0);
            $table->decimal('preco_especial', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('product_estoque_saldos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('estoque_id');
            $table->decimal('quantidade', 15, 3)->default(0);
            $table->timestamps();
        });

        Schema::create('estoque_reservas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('estoque_id')->nullable();
            $table->decimal('quantidade', 15, 3)->default(0);
            $table->string('status')->default('ativa');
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

        Schema::create('loja_virtual_produtos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('loja_virtual_id');
            $table->unsignedBigInteger('product_id');
            $table->boolean('ativo')->default(true);
            $table->unsignedInteger('ordem')->default(0);
            $table->timestamps();
            $table->unique(['loja_virtual_id', 'product_id']);
        });
    }
}
