<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Pdv\VendasMigradasReparo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Valida o reparo de vendas migradas em MariaDB/MySQL real (scratch), sem SQLite e sem tocar unitec_erp.
 */
class VendasMigradasReparoMariaDbTest extends ScratchMariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->criarSchemaVendas();
    }

    private function criarSchemaVendas(): void
    {
        foreach ([
            'venda_itens', 'vendas', 'venda_numero_sequencias', 'pdv_venda_pagamentos',
            'pdv_venda_itens', 'pdv_vendas', 'pdv_caixa_sessoes', 'people',
        ] as $t) {
            Schema::dropIfExists($t);
        }

        Schema::create('people', function (Blueprint $t): void {
            $t->id();
            $t->string('codigo', 40)->nullable();
            $t->string('nome_razao')->nullable();
        });
        Schema::create('pdv_caixa_sessoes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id');
        });
        Schema::create('pdv_vendas', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('pdv_caixa_sessao_id');
            $t->string('origem')->nullable();
            $t->string('numero')->nullable();
            $t->unsignedBigInteger('person_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->string('vendedor_nome')->nullable();
            $t->decimal('total', 12, 2)->default(0);
            $t->decimal('troco', 12, 2)->default(0);
            $t->string('forma_pagamento')->nullable();
            $t->boolean('fiscal')->default(false);
            $t->string('situacao', 1)->default('F');
            $t->dateTime('fechado_em')->nullable();
            $t->dateTime('aberto_em')->nullable();
            $t->unsignedBigInteger('venda_id')->nullable();
        });
        Schema::create('pdv_venda_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('pdv_venda_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->decimal('quantidade', 12, 3);
            $t->decimal('preco_unitario', 12, 2);
            $t->decimal('total', 12, 2);
        });
        Schema::create('pdv_venda_pagamentos', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('pdv_venda_id');
            $t->string('forma');
            $t->decimal('valor', 12, 2);
        });
        Schema::create('vendas', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->string('numero', 20)->unique();
            $t->date('data');
            $t->string('hora')->nullable();
            $t->string('hora_abertura')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedBigInteger('vendedor_id')->nullable();
            $t->string('vendedor_nome')->nullable();
            $t->decimal('total', 12, 2);
            $t->string('forma_pagamento')->nullable();
            $t->string('status');
            $t->string('tipo');
            $t->string('plataforma');
            $t->timestamps();
        });
        Schema::create('venda_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('venda_id');
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantidade', 12, 3);
            $t->decimal('valor_item', 12, 2);
            $t->decimal('total', 12, 2);
            $t->timestamps();
        });
        Schema::create('venda_numero_sequencias', function (Blueprint $t): void {
            $t->id();
            $t->string('chave', 40)->unique();
            $t->unsignedBigInteger('ultimo_numero')->default(0);
            $t->timestamps();
        });

        DB::table('people')->insert(['id' => 9, 'codigo' => 'CF', 'nome_razao' => 'CONSUMIDOR FINAL']);
        DB::table('pdv_caixa_sessoes')->insert(['id' => 1, 'empresa_id' => 7]);
        DB::table('venda_numero_sequencias')->insert([
            'chave' => 'global',
            'ultimo_numero' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function pdv(string $numero, string $sit, float $total, array $pagamentos, array $extra = []): int
    {
        $id = DB::table('pdv_vendas')->insertGetId($extra + [
            'pdv_caixa_sessao_id' => 1,
            'origem' => 'scv',
            'numero' => $numero,
            'person_id' => 9,
            'total' => $total,
            'situacao' => $sit,
            'fechado_em' => '2025-03-10 14:30:00',
            'aberto_em' => '2025-03-10 14:30:00',
        ]);
        foreach ($pagamentos as [$forma, $valor]) {
            DB::table('pdv_venda_pagamentos')->insert(['pdv_venda_id' => $id, 'forma' => $forma, 'valor' => $valor]);
        }
        DB::table('pdv_venda_itens')->insert([
            'pdv_venda_id' => $id,
            'product_id' => 5,
            'quantidade' => 2,
            'preco_unitario' => $total / 2,
            'total' => $total,
        ]);

        return $id;
    }

    public function test_maria_db_espelha_scv_corrige_troco_e_preserva_vendas_do_erp(): void
    {
        $this->assertSame('unitec_scratch_update_test', DB::connection()->getDatabaseName());
        $this->assertSame('t_', (string) config('database.connections.mysql.prefix'));

        // venda migrada com troco como linha DINHEIRO
        $comTroco = $this->pdv('17850001', 'F', 116.80, [['DINHEIRO', 200.00], ['DINHEIRO', 83.20]]);
        $normal = $this->pdv('17850002', 'F', 100.00, [['PIX', 60.00], ['DINHEIRO', 40.00]]);
        $cancelada = $this->pdv('17850003', 'C', 50.00, [['PIX', 50.00]]);
        $aberta = $this->pdv('17850004', 'A', 30.00, [], ['fechado_em' => null]);

        // venda nova do Unitec ERP (origem vazia) — não pode ser tocada
        $erpId = DB::table('pdv_vendas')->insertGetId([
            'pdv_caixa_sessao_id' => 1,
            'origem' => null,
            'numero' => '12',
            'person_id' => 9,
            'total' => 99.00,
            'troco' => 1.00,
            'situacao' => 'F',
            'fechado_em' => '2026-12-14 10:00:00',
            'aberto_em' => '2026-12-14 10:00:00',
            'venda_id' => null,
        ]);
        DB::table('pdv_venda_pagamentos')->insert(['pdv_venda_id' => $erpId, 'forma' => 'DINHEIRO', 'valor' => 100.00]);
        DB::table('vendas')->insert([
            'empresa_id' => 7,
            'numero' => '12',
            'data' => '2026-12-14',
            'hora' => '10:00:00',
            'cliente_id' => 9,
            'total' => 99.00,
            'forma_pagamento' => 'DINHEIRO',
            'status' => 'fechado',
            'tipo' => 'pedido',
            'plataforma' => 'pdv',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $vendaErp = (int) DB::table('vendas')->where('numero', '12')->value('id');
        DB::table('pdv_vendas')->where('id', $erpId)->update(['venda_id' => $vendaErp]);

        $reparo = new VendasMigradasReparo();
        $prot = $reparo->contagemProtecao('scv');
        $this->assertSame(1, $prot['erp_sem_origem']);
        $this->assertSame(1, $prot['erp_com_venda_id']);
        $this->assertSame(3, $prot['migradas_pendentes']);

        $this->artisan('unitec:vendas-migradas-espelhar', ['--origem' => 'scv'])
            ->assertSuccessful();
        $this->assertSame(2, DB::table('pdv_venda_pagamentos')->where('pdv_venda_id', $comTroco)->count(), 'simulação não grava');

        $this->artisan('unitec:vendas-migradas-espelhar', [
            '--origem' => 'scv',
            '--aplicar' => true,
        ])->assertFailed();

        $this->artisan('unitec:vendas-migradas-espelhar', [
            '--origem' => 'scv',
            '--aplicar' => true,
            '--confirmar' => 'SIM',
        ])->assertSuccessful();

        $this->assertEqualsWithDelta(83.20, (float) DB::table('pdv_vendas')->where('id', $comTroco)->value('troco'), 0.001);
        $this->assertEqualsWithDelta(200.00, (float) DB::table('pdv_venda_pagamentos')->where('pdv_venda_id', $comTroco)->sum('valor'), 0.001);
        $this->assertSame(3, DB::table('vendas')->whereIn('numero', ['17850001', '17850002', '17850003'])->count());
        $this->assertSame('fechado', DB::table('vendas')->where('numero', '17850001')->value('status'));
        $this->assertSame('cancelado', DB::table('vendas')->where('numero', '17850003')->value('status'));
        $this->assertNotNull(DB::table('pdv_vendas')->where('id', $comTroco)->value('venda_id'));
        $this->assertNotNull(DB::table('pdv_vendas')->where('id', $normal)->value('venda_id'));
        $this->assertNull(DB::table('pdv_vendas')->where('id', $aberta)->value('venda_id'));

        // ERP intacto
        $this->assertSame($vendaErp, (int) DB::table('pdv_vendas')->where('id', $erpId)->value('venda_id'));
        $this->assertEqualsWithDelta(1.00, (float) DB::table('pdv_vendas')->where('id', $erpId)->value('troco'), 0.001);
        $this->assertSame(1, DB::table('pdv_venda_pagamentos')->where('pdv_venda_id', $erpId)->count());
        $this->assertSame(99.00, (float) DB::table('vendas')->where('id', $vendaErp)->value('total'));

        $this->assertGreaterThanOrEqual(17850003, (int) DB::table('venda_numero_sequencias')->where('chave', 'global')->value('ultimo_numero'));

        // idempotente
        $this->artisan('unitec:vendas-migradas-espelhar', [
            '--origem' => 'scv',
            '--aplicar' => true,
            '--confirmar' => 'SIM',
        ])->assertSuccessful();
        $this->assertSame(4, DB::table('vendas')->count());
    }
}
