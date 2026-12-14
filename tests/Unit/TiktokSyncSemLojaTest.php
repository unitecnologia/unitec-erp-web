<?php

namespace Tests\Unit;

use App\Console\Commands\TiktokSyncProdutosCommand;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Support\TikTokShop\LojaVirtualTiktokProdutosService;
use App\Support\TikTokShop\LojaVirtualTiktokPublicacaoService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A sincronização da TikTok Shop encerra após UMA consulta local quando não há loja TikTok ativa e
 * conectada (nada de serviços, credenciais, produtos nem rede). SQLite :memory: com schema mínimo.
 */
class TiktokSyncSemLojaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['loja_virtual_tiktok', 'loja_virtual_produtos', 'lojas_virtuais'] as $tabela) {
            Schema::dropIfExists($tabela);
        }

        Schema::create('lojas_virtuais', function (Blueprint $table): void {
            $table->id();
            $table->string('plataforma', 20)->default('site');
            $table->boolean('ativo')->default(true);
        });
        Schema::create('loja_virtual_tiktok', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('loja_virtual_id');
            $table->string('status', 20)->default('nao_conectada');
            $table->string('shop_id', 32)->nullable();
        });

        // Se a rotina tentar montar serviços, o teste falha.
        foreach ([LojaVirtualTiktokProdutosService::class, LojaVirtualTiktokPublicacaoService::class] as $servico) {
            $this->app->bind($servico, static function () use ($servico): never {
                throw new \LogicException($servico.' não deveria ser resolvido sem loja conectada.');
            });
        }
    }

    public function test_sem_nenhuma_loja_encerra_com_uma_unica_consulta(): void
    {
        $consultas = [];
        DB::listen(static function ($q) use (&$consultas): void {
            $consultas[] = $q->sql;
        });

        $this->artisan('tiktok:sync-produtos')->assertSuccessful();

        $this->assertCount(1, $consultas, implode(' | ', $consultas));
    }

    public function test_lojas_inativas_desconectadas_ou_de_outra_plataforma_nao_contam(): void
    {
        $this->loja('tiktok_shop', ativo: false, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: 'S1');
        $this->loja('tiktok_shop', ativo: true, status: 'nao_conectada', shop: 'S2');
        $this->loja('tiktok_shop', ativo: true, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: null);
        $this->loja('site', ativo: true, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: 'S4');

        $this->assertSame([], TiktokSyncProdutosCommand::lojasConectadasIds());

        $consultas = 0;
        DB::listen(static function () use (&$consultas): void {
            $consultas++;
        });
        $this->artisan('tiktok:sync-produtos')->assertSuccessful();
        $this->assertSame(1, $consultas);
    }

    public function test_loja_ativa_e_conectada_e_encontrada_e_o_filtro_por_loja_funciona(): void
    {
        $id = $this->loja('tiktok_shop', ativo: true, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: 'S5');
        $outra = $this->loja('tiktok_shop', ativo: true, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: 'S6');

        $this->assertEqualsCanonicalizing([$id, $outra], TiktokSyncProdutosCommand::lojasConectadasIds());
        $this->assertSame([$outra], TiktokSyncProdutosCommand::lojasConectadasIds($outra));
        $this->assertCount(1, TiktokSyncProdutosCommand::lojasConectadasIds(null, 1));
    }

    public function test_falha_de_banco_na_checagem_so_encerra(): void
    {
        Schema::drop('loja_virtual_tiktok');

        $this->assertSame([], TiktokSyncProdutosCommand::lojasConectadasIds());
        $this->artisan('tiktok:sync-produtos')->assertSuccessful();
    }

    public function test_agendador_so_dispara_o_comando_com_loja_conectada(): void
    {
        $evento = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e): bool => str_contains((string) $e->command, 'tiktok:sync-produtos'));

        $this->assertNotNull($evento);
        $this->assertFalse($evento->filtersPass($this->app), 'sem loja: o processo nem é iniciado');

        $this->loja('tiktok_shop', ativo: true, status: LojaVirtualTiktok::STATUS_CONECTADA, shop: 'S7');
        $this->assertTrue($evento->filtersPass($this->app));
    }

    private function loja(string $plataforma, bool $ativo, string $status, ?string $shop): int
    {
        $id = (int) DB::table('lojas_virtuais')->insertGetId(['plataforma' => $plataforma, 'ativo' => $ativo]);
        DB::table('loja_virtual_tiktok')->insert(['loja_virtual_id' => $id, 'status' => $status, 'shop_id' => $shop]);

        return $id;
    }
}
