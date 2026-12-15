<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Database\MigrateGuard;
use App\Support\Erp\Database\TolerantMigrateRunner;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\DB;
use PDO;

class NodeRoleEMigrateGuardTest extends ScratchMariaDbTestCase
{
    public function test_papel_explicito_e_auto_por_host(): void
    {
        $this->definirPapel('estacao');
        $this->assertTrue(NodeRole::estacao());

        $this->definirPapel('servidor');
        $this->assertTrue(NodeRole::servidor());

        // auto + banco local => servidor
        config(['database.connections.mysql.host' => '127.0.0.1']);
        $this->definirPapel('auto');
        $this->assertTrue(NodeRole::servidor());

        // auto + banco remoto (TEST-NET-1, nunca e deste PC) => estacao
        config(['database.connections.mysql.host' => '192.0.2.10']);
        $this->definirPapel('auto');
        $this->assertTrue(NodeRole::estacao());

        // IP/hostname da propria maquina continua servidor
        config(['database.connections.mysql.host' => strtolower((string) gethostname())]);
        $this->definirPapel('auto');
        $this->assertTrue(NodeRole::servidor());

        config(['database.connections.mysql.host' => '127.0.0.1']);
    }

    public function test_estacao_nunca_migra_e_servidor_pode(): void
    {
        $this->definirPapel('estacao');
        $this->assertNotNull(MigrateGuard::recusaPorPapel());

        $this->artisan('migrate', ['--force' => true])->assertExitCode(1);

        $r = (new TolerantMigrateRunner)->run(base_path(), static function (string $s): void {});
        $this->assertFalse($r['ok']);
        $this->assertSame(0, $r['rounds'], 'estacao nao pode nem iniciar o processo de migrate');

        $this->definirPapel('servidor');
        $this->assertNull(MigrateGuard::recusaPorPapel());
    }

    /**
     * Estacao 6.4.1.268 atualizada pelo atualizador ANTIGO: o config em cache e de antes do papel existir
     * (sem a chave unitec.node). Banco remoto => estacao por deteccao do host, e nenhum caminho migra.
     */
    public function test_config_antigo_sem_papel_e_banco_remoto_continua_estacao_e_nao_migra(): void
    {
        $original = config('database.connections.mysql.host');
        try {
            config(['database.connections.mysql.host' => '192.0.2.10', 'unitec.node' => null]);
            NodeRole::esquecer();

            $this->assertTrue(NodeRole::estacao());
            $this->assertNotNull(MigrateGuard::recusaPorPapel());

            $this->artisan('migrate', ['--force' => true])->assertExitCode(1);
            $this->artisan('unitec:migrate-tolerante')->assertExitCode(1);

            $r = (new TolerantMigrateRunner)->run(base_path(), static function (string $s): void {});
            $this->assertFalse($r['ok']);
            $this->assertSame(0, $r['rounds']);
        } finally {
            config(['database.connections.mysql.host' => $original]);
            NodeRole::esquecer();
        }
    }

    public function test_lock_de_migrate_exclui_segundo_processo_no_mesmo_banco(): void
    {
        $this->assertNull(MigrateGuard::adquirirLock());
        $this->assertSame('1', getenv(MigrateGuard::ENV_LOCKED));

        // Outra sessao do banco (como seria outro processo/PC) nao consegue o mesmo lock.
        $cfg = (array) config('database.connections.mysql');
        $outra = new PDO(
            'mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'],
            (string) $cfg['username'],
            (string) $cfg['password'],
        );
        $nome = 'unitec_migrate:'.ScratchMariaDbTestCase::SCRATCH_DATABASE;
        $stmt = $outra->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$nome]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'segundo migrate deveria ser recusado');

        MigrateGuard::liberarLock();
        $this->assertFalse(getenv(MigrateGuard::ENV_LOCKED));

        $stmt->execute([$nome]);
        $this->assertSame(1, (int) $stmt->fetchColumn(), 'lock deve ficar livre apos liberar');
        $outra->exec("DO RELEASE_LOCK('".$nome."')");
    }

    public function test_lock_ja_ocupado_por_outra_sessao_e_recusado_com_mensagem(): void
    {
        $cfg = (array) config('database.connections.mysql');
        $outra = new PDO(
            'mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'],
            (string) $cfg['username'],
            (string) $cfg['password'],
        );
        $nome = 'unitec_migrate:'.ScratchMariaDbTestCase::SCRATCH_DATABASE;
        $outra->query("SELECT GET_LOCK('".$nome."', 0)")->fetchColumn();

        $msg = MigrateGuard::adquirirLock();
        $this->assertNotNull($msg);
        $this->assertStringContainsString('outra migration', $msg);

        $outra->exec("DO RELEASE_LOCK('".$nome."')");
        $this->assertNull(MigrateGuard::adquirirLock());
        MigrateGuard::liberarLock();
        $this->assertSame(1, (int) DB::selectOne('SELECT 1 AS x')->x);
    }
}
