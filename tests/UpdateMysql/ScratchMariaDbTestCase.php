<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\OperacoesEmAndamento;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

/**
 * Base dos testes em MariaDB/MySQL real. Trabalha SOMENTE no banco descartavel abaixo;
 * se o banco/prefixo efetivo for outro, aborta antes de qualquer consulta.
 */
abstract class ScratchMariaDbTestCase extends TestCase
{
    public const SCRATCH_DATABASE = 'unitec_scratch_update_test';

    public const SCRATCH_PREFIX = 't_';

    protected string $storageTmp = '';

    protected function setUp(): void
    {
        parent::setUp();

        $conn = (string) config('database.default');
        $cfg = (array) config("database.connections.{$conn}");

        $this->assertContains((string) ($cfg['driver'] ?? ''), ['mysql', 'mariadb'], 'Estes testes exigem MySQL/MariaDB.');
        $this->assertSame(self::SCRATCH_DATABASE, (string) ($cfg['database'] ?? ''), 'ABORTADO: banco efetivo nao e o scratch.');
        $this->assertSame(self::SCRATCH_PREFIX, (string) ($cfg['prefix'] ?? ''), 'ABORTADO: prefixo efetivo nao e o scratch.');

        $this->criarBancoScratch($cfg);
        DB::purge($conn);
        $this->assertSame(self::SCRATCH_DATABASE, DB::connection()->getDatabaseName());

        // Storage isolado: nenhum marcador/estado real do DEV e tocado.
        $this->storageTmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'unitec_scratch_storage_'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storageTmp.DIRECTORY_SEPARATOR.'framework');
        File::ensureDirectoryExists($this->storageTmp.DIRECTORY_SEPARATOR.'logs');
        File::ensureDirectoryExists($this->storageTmp.DIRECTORY_SEPARATOR.'app');
        $this->app->useStoragePath($this->storageTmp);

        $this->prepararSchema();
        $this->resetarEstado();
    }

    protected function tearDown(): void
    {
        $this->resetarEstado();
        if ($this->storageTmp !== '' && is_dir($this->storageTmp)) {
            File::deleteDirectory($this->storageTmp);
        }

        parent::tearDown();
    }

    protected function definirPapel(string $papel): void
    {
        config(['unitec.node.role' => $papel]);
        NodeRole::esquecer();
    }

    protected function resetarEstado(): void
    {
        config(['unitec.node.role' => 'servidor']);
        NodeRole::esquecer();
        AmbienteEstado::esquecer();
        OperacoesEmAndamento::esquecer();

        foreach (['erp_schema_estado', 'erp_cupons_ativos', 'pdv_vendas', 'pdv_caixa_sessoes', 'pdv_venda_nfce', 'nfce_tentativas', 'tef_intencoes', 'pix_cobrancas'] as $t) {
            if (Schema::hasTable($t)) {
                DB::table($t)->delete();
            }
        }
    }

    /** @param array<string, mixed> $cfg */
    private function criarBancoScratch(array $cfg): void
    {
        $dsn = 'mysql:host='.($cfg['host'] ?? '127.0.0.1').';port='.($cfg['port'] ?? 3306);
        $pdo = new PDO($dsn, (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''));
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `'.self::SCRATCH_DATABASE.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    private function prepararSchema(): void
    {
        if (! Schema::hasTable('erp_schema_estado') || ! Schema::hasTable('erp_cupons_ativos')) {
            (require database_path('migrations/2026_12_14_220000_create_erp_schema_estado_table.php'))->up();
            (require database_path('migrations/2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos.php'))->up();
        }

        if (! Schema::hasTable('pdv_caixa_sessoes')) {
            Schema::create('pdv_caixa_sessoes', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->timestamp('aberto_em')->nullable();
                $t->timestamp('fechado_em')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pdv_vendas')) {
            Schema::create('pdv_vendas', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->unsignedBigInteger('pdv_caixa_sessao_id')->nullable();
                $t->string('situacao', 1)->default('F');
                $t->timestamps();
            });
        } elseif (! Schema::hasColumn('pdv_vendas', 'pdv_caixa_sessao_id')) {
            Schema::table('pdv_vendas', function (Blueprint $t): void {
                $t->unsignedBigInteger('pdv_caixa_sessao_id')->nullable();
            });
        }
        if (! Schema::hasTable('pdv_venda_nfce')) {
            Schema::create('pdv_venda_nfce', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('pdv_venda_id');
                $t->string('status', 20)->default('simulada');
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('nfce_tentativas')) {
            Schema::create('nfce_tentativas', function (Blueprint $t): void {
                $t->id();
                $t->string('status', 20)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        if (! Schema::hasTable('tef_intencoes')) {
            Schema::create('tef_intencoes', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('pdv_venda_id')->nullable();
                $t->string('status', 24)->default('criada');
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('pix_cobrancas')) {
            Schema::create('pix_cobrancas', function (Blueprint $t): void {
                $t->id();
                $t->string('status', 20)->default('pendente');
                $t->timestamp('expira_em')->nullable();
                $t->timestamps();
            });
        } elseif (! Schema::hasColumn('pix_cobrancas', 'expira_em')) {
            Schema::table('pix_cobrancas', function (Blueprint $t): void {
                $t->timestamp('expira_em')->nullable();
            });
        }
    }

    /** Caixa aberto (fechado_em nulo) para o usuario; devolve o id da sessao. */
    protected function abrirCaixa(int $userId, bool $aberto = true): int
    {
        return (int) DB::table('pdv_caixa_sessoes')->insertGetId([
            'user_id' => $userId,
            'aberto_em' => now(),
            'fechado_em' => $aberto ? null : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
