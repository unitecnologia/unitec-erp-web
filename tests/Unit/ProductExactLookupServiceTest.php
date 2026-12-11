<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Support\Erp\ProductExactLookupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductExactLookupServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite.database' => ':memory:']);
        config(['database.connections.sqlite.prefix' => '']);

        $this->app['db']->purge();
        $this->app['db']->reconnect();

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo')->nullable();
            $table->string('codigo_barras')->nullable();
            $table->string('codigo_barras_caixa')->nullable();
            $table->string('referencia')->nullable();
            $table->string('descricao')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });
    }

    public function test_prioriza_codigo_sobre_referencia(): void
    {
        Product::query()->create([
            'codigo' => '50',
            'codigo_barras' => '7891149200504',
            'referencia' => '53',
            'descricao' => 'SKOL',
            'ativo' => true,
        ]);
        Product::query()->create([
            'codigo' => '53',
            'codigo_barras' => '2000400021281',
            'referencia' => '56',
            'descricao' => 'COCA',
            'ativo' => true,
        ]);

        $result = app(ProductExactLookupService::class)->lookup('53');

        $this->assertTrue($result->isUnique());
        $this->assertSame('codigo', $result->matchedBy);
        $this->assertSame('53', $result->product?->codigo);
        $this->assertSame('COCA', $result->product?->descricao);
    }

    public function test_preserva_zeros_a_esquerda_no_codigo_de_barras(): void
    {
        Product::query()->create([
            'codigo' => '1',
            'codigo_barras' => '000123',
            'descricao' => 'COM ZERO',
            'ativo' => true,
        ]);

        $result = app(ProductExactLookupService::class)->lookup('000123');

        $this->assertTrue($result->isUnique());
        $this->assertSame('codigo_barras', $result->matchedBy);
        $this->assertSame('000123', $result->product?->codigo_barras);

        $semZero = app(ProductExactLookupService::class)->lookup('123');
        $this->assertTrue($semZero->isNotFound());
    }

    public function test_ambiguo_no_mesmo_nivel_nao_escolhe(): void
    {
        Product::query()->create([
            'codigo' => 'X',
            'codigo_barras' => 'DUP',
            'descricao' => 'A',
            'ativo' => true,
        ]);
        Product::query()->create([
            'codigo' => 'Y',
            'codigo_barras' => 'DUP',
            'descricao' => 'B',
            'ativo' => true,
        ]);

        $result = app(ProductExactLookupService::class)->lookup('DUP');

        $this->assertTrue($result->isAmbiguous());
        $this->assertNull($result->productOrNull());
        $this->assertSame('codigo_barras', $result->matchedBy);
        $this->assertCount(2, $result->candidates);
    }
}
