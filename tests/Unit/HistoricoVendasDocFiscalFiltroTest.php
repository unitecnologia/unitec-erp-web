<?php

namespace Tests\Unit;

use App\Models\Nfe;
use App\Models\PdvVendaNfce;
use App\Models\Venda;
use App\Support\Erp\ErpSchema;
use App\Support\Erp\Reports\Tabular\Definitions\HistoricoVendasReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Schema mínimo (sem migrate completo): filtro de documento fiscal do Vendas Geral.
 */
class HistoricoVendasDocFiscalFiltroTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->criarSchemaMinimo();
        ErpSchema::flush();
        $this->semearVendas();
    }

    public function test_tres_marcados_equivalem_a_todos(): void
    {
        $flags = HistoricoVendasReport::docFiscalFlagsFromRequest(Request::create('/r', 'GET', []));
        $this->assertSame(['nfe' => true, 'nfce' => true, 'sem' => true], $flags);
        $this->assertTrue(HistoricoVendasReport::hasDocFiscalSelection(Request::create('/r', 'GET', [])));

        $ids = $this->idsFiltrados([]);
        $this->assertEqualsCanonicalizing([1, 2, 3, 4], $ids);
        $this->assertSame(4, $this->totais([])['qtd']);
        $this->assertEqualsWithDelta(100.0, $this->totais([])['total'], 0.001);
    }

    public function test_legado_doc_tipo_continua_aceito(): void
    {
        $this->assertSame(
            ['nfe' => true, 'nfce' => false, 'sem' => false],
            HistoricoVendasReport::docFiscalFlagsFromRequest(Request::create('/r', 'GET', ['doc_tipo' => 'nfe'])),
        );
        $this->assertEqualsCanonicalizing([1, 4], $this->idsFiltrados(['doc_tipo' => 'nfe']));
    }

    public function test_combinacao_or_nao_duplica_venda_com_nfe_e_nfce(): void
    {
        $params = ['doc_sel' => '1', 'doc_nfe' => '1', 'doc_nfce' => '1'];
        $ids = $this->idsFiltrados($params);

        $this->assertEqualsCanonicalizing([1, 2, 4], $ids);
        $this->assertSame(3, $this->totais($params)['qtd']);
        $this->assertEqualsWithDelta(90.0, $this->totais($params)['total'], 0.001);
        $this->assertSame(1, count(array_keys($ids, 4, true)));
    }

    public function test_somente_sem_documento_e_combinacao_com_nfe(): void
    {
        $this->assertEqualsCanonicalizing([3], $this->idsFiltrados(['doc_sel' => '1', 'doc_sem' => '1']));
        $this->assertEqualsWithDelta(10.0, $this->totais(['doc_sel' => '1', 'doc_sem' => '1'])['total'], 0.001);

        $params = ['doc_sel' => '1', 'doc_nfe' => '1', 'doc_sem' => '1'];
        $this->assertEqualsCanonicalizing([1, 3, 4], $this->idsFiltrados($params));
        $this->assertEqualsWithDelta(70.0, $this->totais($params)['total'], 0.001);
    }

    public function test_nenhum_marcado_nao_retorna_venda(): void
    {
        $request = Request::create('/r', 'GET', ['doc_sel' => '1']);
        $this->assertFalse(HistoricoVendasReport::hasDocFiscalSelection($request));
        $this->assertSame([], $this->idsFiltrados(['doc_sel' => '1']));
        $this->assertSame(0, $this->totais(['doc_sel' => '1'])['qtd']);
        $this->assertEqualsWithDelta(0.0, $this->totais(['doc_sel' => '1'])['total'], 0.001);
    }

    public function test_tela_de_filtros_usa_checkboxes_no_lugar_do_select(): void
    {
        $blade = file_get_contents(base_path('resources/views/reports/vendas-geral-filtros.blade.php'));
        $this->assertIsString($blade);
        $this->assertStringContainsString('name="doc_nfe"', $blade);
        $this->assertStringContainsString('name="doc_nfce"', $blade);
        $this->assertStringContainsString('name="doc_sem"', $blade);
        $this->assertStringContainsString('> NF-e</label>', $blade);
        $this->assertStringContainsString('> NFC-e</label>', $blade);
        $this->assertStringContainsString('> Pedido</label>', $blade);
        $this->assertStringNotContainsString('name="doc_tipo"', $blade);
        $this->assertStringContainsString('Selecione pelo menos um tipo de documento fiscal.', $blade);
    }

    /**
     * @param  array<string, string>  $params
     * @return list<int>
     */
    private function idsFiltrados(array $params): array
    {
        return $this->query($params)
            ->orderBy('vendas.id')
            ->pluck('vendas.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, string>  $params
     * @return array{qtd: int, total: float}
     */
    private function totais(array $params): array
    {
        $row = $this->query($params)->toBase()->selectRaw(
            'COUNT(*) as qtd, COALESCE(SUM(vendas.total), 0) as total'
        )->first();

        return [
            'qtd' => (int) ($row->qtd ?? 0),
            'total' => (float) ($row->total ?? 0),
        ];
    }

    /**
     * @param  array<string, string>  $params
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    private function query(array $params)
    {
        $report = new HistoricoVendasReport;
        $method = new \ReflectionMethod($report, 'baseSalesQuery');
        $method->setAccessible(true);

        return $method->invoke(
            $report,
            Request::create('/r', 'GET', $params + ['status' => 'todos']),
            '2026-12-01',
            '2026-12-31',
        );
    }

    private function criarSchemaMinimo(): void
    {
        Schema::dropIfExists('pdv_venda_nfce');
        Schema::dropIfExists('pdv_vendas');
        Schema::dropIfExists('nfes');
        Schema::dropIfExists('vendas');

        Schema::create('vendas', function (Blueprint $table): void {
            $table->id();
            $table->string('numero', 20);
            $table->date('data');
            $table->decimal('total', 15, 2)->default(0);
            $table->string('status', 20)->default('fechado');
            $table->timestamps();
        });

        Schema::create('nfes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('venda_id')->nullable();
            $table->string('numero', 20)->nullable();
            $table->string('status', 20)->default('aberta');
            $table->timestamps();
        });

        Schema::create('pdv_vendas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('venda_id')->nullable();
            $table->string('origem', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('pdv_venda_nfce', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('pdv_venda_id');
            $table->unsignedInteger('numero')->nullable();
            $table->string('status', 20)->default('simulada');
            $table->timestamps();
        });
    }

    private function semearVendas(): void
    {
        $agora = now();

        DB::table('vendas')->insert([
            ['id' => 1, 'numero' => '1', 'data' => '2026-12-10', 'total' => 20, 'status' => Venda::STATUS_FECHADO, 'created_at' => $agora, 'updated_at' => $agora],
            ['id' => 2, 'numero' => '2', 'data' => '2026-12-10', 'total' => 30, 'status' => Venda::STATUS_FECHADO, 'created_at' => $agora, 'updated_at' => $agora],
            ['id' => 3, 'numero' => '3', 'data' => '2026-12-10', 'total' => 10, 'status' => Venda::STATUS_FECHADO, 'created_at' => $agora, 'updated_at' => $agora],
            ['id' => 4, 'numero' => '4', 'data' => '2026-12-10', 'total' => 40, 'status' => Venda::STATUS_FECHADO, 'created_at' => $agora, 'updated_at' => $agora],
        ]);

        DB::table('nfes')->insert([
            ['venda_id' => 1, 'numero' => '100', 'status' => Nfe::STATUS_TRANSMITIDA, 'created_at' => $agora, 'updated_at' => $agora],
            ['venda_id' => 4, 'numero' => '101', 'status' => Nfe::STATUS_TRANSMITIDA, 'created_at' => $agora, 'updated_at' => $agora],
        ]);

        DB::table('pdv_vendas')->insert([
            ['id' => 20, 'venda_id' => 2, 'origem' => null, 'created_at' => $agora, 'updated_at' => $agora],
            ['id' => 40, 'venda_id' => 4, 'origem' => null, 'created_at' => $agora, 'updated_at' => $agora],
        ]);

        DB::table('pdv_venda_nfce')->insert([
            ['pdv_venda_id' => 20, 'numero' => 200, 'status' => PdvVendaNfce::STATUS_AUTORIZADA, 'created_at' => $agora, 'updated_at' => $agora],
            ['pdv_venda_id' => 40, 'numero' => 201, 'status' => PdvVendaNfce::STATUS_AUTORIZADA, 'created_at' => $agora, 'updated_at' => $agora],
        ]);
    }
}
