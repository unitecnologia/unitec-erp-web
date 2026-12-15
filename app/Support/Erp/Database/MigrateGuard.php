<?php

namespace App\Support\Erp\Database;

use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Regra unica para qualquer caminho que rode migrations:
 * - estacao nunca migra;
 * - no servidor, uma migration por vez no banco (GET_LOCK no proprio MariaDB/MySQL).
 */
final class MigrateGuard
{
    public const ENV_LOCKED = 'UNITEC_MIGRATE_LOCKED';

    private static bool $segurando = false;

    /** Mensagem de recusa (estacao) ou null se pode migrar. */
    public static function recusaPorPapel(): ?string
    {
        if (NodeRole::servidor()) {
            return null;
        }

        $escape = getenv('UNITEC_FORCE_MIGRATE_ON_STATION');
        if (is_string($escape) && in_array(strtolower($escape), ['1', 'true', 'yes'], true)) {
            return null;
        }

        return 'Esta instalacao e ESTACAO: somente o servidor executa migrations. Atualize o servidor primeiro.';
    }

    /**
     * Garante exclusao entre processos de migrate no mesmo banco.
     * Retorna null se OK (lock obtido, ja herdado do processo pai ou driver sem lock) ou a mensagem de recusa.
     */
    public static function adquirirLock(): ?string
    {
        $herdado = getenv(self::ENV_LOCKED);
        if (is_string($herdado) && $herdado === '1') {
            return null;
        }
        if (self::$segurando) {
            return null;
        }

        try {
            $conn = DB::connection();
            if (! in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
                return null;
            }

            $row = $conn->selectOne('SELECT GET_LOCK(?, 0) AS l', [self::nomeLock()]);
            if ((int) ($row->l ?? 0) !== 1) {
                return 'Ja existe outra migration em andamento neste banco. Aguarde e tente novamente.';
            }

            self::$segurando = true;
            putenv(self::ENV_LOCKED.'=1');

            return null;
        } catch (Throwable $e) {
            return 'Nao foi possivel obter o lock de migration: '.$e->getMessage();
        }
    }

    public static function liberarLock(): void
    {
        if (! self::$segurando) {
            return;
        }

        try {
            DB::connection()->selectOne('SELECT RELEASE_LOCK(?) AS l', [self::nomeLock()]);
        } catch (Throwable) {
            // o lock morre junto com a conexao
        }

        self::$segurando = false;
        putenv(self::ENV_LOCKED);
    }

    private static function nomeLock(): string
    {
        return 'unitec_migrate:'.(string) config('database.connections.'.config('database.default').'.database', 'erp');
    }
}
