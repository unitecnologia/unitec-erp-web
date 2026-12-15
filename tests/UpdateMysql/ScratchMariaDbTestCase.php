<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Node\NodeRole;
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

        if (Schema::hasTable('erp_schema_estado')) {
            DB::table('erp_schema_estado')->delete();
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
        if (! Schema::hasTable('erp_schema_estado') || ! Schema::hasColumn('erp_schema_estado', 'pacote_token')) {
            (require database_path('migrations/2026_12_14_220000_create_erp_schema_estado_table.php'))->up();
            (require database_path('migrations/2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos.php'))->up();
        }
    }
}
