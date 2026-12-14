<?php

namespace Tests\Unit;

use App\Models\Compra;
use App\Support\Erp\Compras\CompraDevolucaoIndicadorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Filtro "compras com quantidade devolvível" deve funcionar com e sem DB_PREFIX.
 * Usa conexão SQLite :memory: própria (não toca o banco do .env).
 */
class CompraDevolucaoFiltroPrefixoTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function prefixos(): array
    {
        return [
            'sem prefixo' => [''],
            'prefixo unitec_' => ['unitec_'],
        ];
    }

    #[DataProvider('prefixos')]
    public function test_filtro_quantidade_devolvivel_executa_com_e_sem_prefixo(string $prefix): void
    {
        $name = 'filtro_dev_'.($prefix === '' ? 'np' : 'p');
        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => $prefix,
            'foreign_key_constraints' => false,
        ]]);
        DB::purge($name);

        $schema = Schema::connection($name);
        $schema->create('compras', function (Blueprint $t): void {
            $t->id();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('empresa_id')->nullable();
        });
        $schema->create('compra_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('compra_id');
            $t->decimal('quantidade', 15, 4)->default(0);
            $t->unsignedBigInteger('nota_fornecedor_item_id')->nullable();
        });
        $schema->create('nota_fornecedor_itens', function (Blueprint $t): void {
            $t->id();
            $t->decimal('quantidade', 15, 4)->default(0);
        });
        $schema->create('devolucoes_compra', function (Blueprint $t): void {
            $t->id();
            $t->string('situacao')->nullable();
        });
        $schema->create('devolucao_compra_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('devolucao_compra_id');
            $t->unsignedBigInteger('compra_item_id')->nullable();
            $t->decimal('qtd', 15, 4)->default(0);
        });

        $db = DB::connection($name);
        $p = $prefix;

        // Compra 1: 10 un, 4 devolvidas (finalizada) -> ainda devolvível.
        // Compra 2: 5 un totalmente devolvidas (finalizada) -> não aparece.
        // Compra 3: 8 un via nota fornecedor (nfi=6), 6 devolvidas -> não aparece.
        // Compra 4: 3 un, devolução apenas aberta -> aparece.
        $db->table('compras')->insert([
            ['id' => 1, 'status' => 'fechada', 'empresa_id' => 1],
            ['id' => 2, 'status' => 'fechada', 'empresa_id' => 1],
            ['id' => 3, 'status' => 'fechada', 'empresa_id' => 1],
            ['id' => 4, 'status' => 'fechada', 'empresa_id' => 1],
        ]);
        $db->table('nota_fornecedor_itens')->insert(['id' => 1, 'quantidade' => 6]);
        $db->table('compra_itens')->insert([
            ['id' => 1, 'compra_id' => 1, 'quantidade' => 10, 'nota_fornecedor_item_id' => null],
            ['id' => 2, 'compra_id' => 2, 'quantidade' => 5, 'nota_fornecedor_item_id' => null],
            ['id' => 3, 'compra_id' => 3, 'quantidade' => 8, 'nota_fornecedor_item_id' => 1],
            ['id' => 4, 'compra_id' => 4, 'quantidade' => 3, 'nota_fornecedor_item_id' => null],
        ]);
        $db->table('devolucoes_compra')->insert([
            ['id' => 1, 'situacao' => 'finalizada'],
            ['id' => 2, 'situacao' => 'aberta'],
        ]);
        $db->table('devolucao_compra_itens')->insert([
            ['devolucao_compra_id' => 1, 'compra_item_id' => 1, 'qtd' => 4],
            ['devolucao_compra_id' => 1, 'compra_item_id' => 2, 'qtd' => 5],
            ['devolucao_compra_id' => 1, 'compra_item_id' => 3, 'qtd' => 6],
            ['devolucao_compra_id' => 2, 'compra_item_id' => 4, 'qtd' => 3],
        ]);

        $query = (new Compra)->setConnection($name)->newQuery()->where('status', 'fechada');
        app(CompraDevolucaoIndicadorService::class)->aplicarFiltroComQuantidadeDevolvivel($query);

        $this->assertStringContainsString("as \"{$p}ci\"", $query->toSql());
        $this->assertStringContainsString("{$p}ci.quantidade", $query->toSql());
        $this->assertSame([1, 4], $query->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(2, (clone $query)->count());
    }
}
