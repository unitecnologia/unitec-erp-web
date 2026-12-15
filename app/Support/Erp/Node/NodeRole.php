<?php

namespace App\Support\Erp\Node;

/**
 * Papel desta instalacao quando varios PCs compartilham o mesmo banco.
 *
 * - servidor: unico que roda migrations, agenda global e baixa o update oficial.
 * - estacao : so acompanha a versao aplicada com sucesso no servidor.
 *
 * Resolucao: UNITEC_NODE_ROLE (servidor|estacao) ou, em "auto", DB_HOST local = servidor
 * e DB_HOST remoto = estacao. Instalacao com banco local e navegador remoto nao muda nada.
 */
final class NodeRole
{
    public const SERVIDOR = 'servidor';

    public const ESTACAO = 'estacao';

    private static ?string $memo = null;

    public static function role(): string
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $explicito = self::normalizar((string) config('unitec.node.role', 'auto'));
        if ($explicito !== null) {
            return self::$memo = $explicito;
        }

        return self::$memo = self::hostEhLocal(self::dbHost()) ? self::SERVIDOR : self::ESTACAO;
    }

    public static function servidor(): bool
    {
        return self::role() === self::SERVIDOR;
    }

    public static function estacao(): bool
    {
        return self::role() === self::ESTACAO;
    }

    public static function dbHost(): string
    {
        $conn = (string) config('database.default', 'mysql');

        return trim((string) config("database.connections.{$conn}.host", ''));
    }

    public static function normalizar(string $valor): ?string
    {
        $v = strtolower(trim($valor));
        $v = strtr($v, ['ç' => 'c', 'ã' => 'a', 'á' => 'a', 'é' => 'e']);

        return match ($v) {
            'servidor', 'server', 'principal' => self::SERVIDOR,
            'estacao', 'station', 'cliente', 'terminal' => self::ESTACAO,
            default => null,
        };
    }

    public static function hostEhLocal(string $host): bool
    {
        $h = strtolower(trim($host));
        if ($h === '' || $h === 'localhost' || $h === '::1' || $h === '[::1]' || str_starts_with($h, '127.')) {
            return true;
        }

        $nomeLocal = strtolower((string) gethostname());
        if ($nomeLocal !== '' && ($h === $nomeLocal || str_starts_with($h, $nomeLocal.'.'))) {
            return true;
        }

        $ip = filter_var($h, FILTER_VALIDATE_IP) ? $h : @gethostbyname($h);
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (str_starts_with($ip, '127.')) {
            return true;
        }

        $meus = $nomeLocal !== '' ? (@gethostbynamel($nomeLocal) ?: []) : [];

        return in_array($ip, $meus, true);
    }

    /** Somente para testes. */
    public static function esquecer(): void
    {
        self::$memo = null;
    }
}
