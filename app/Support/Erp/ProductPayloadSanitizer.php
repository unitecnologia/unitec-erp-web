<?php

namespace App\Support\Erp;

use Illuminate\Support\Facades\Schema;

/**
 * Ajusta um payload de produto às colunas reais da tabela, antes de um INSERT fora do formulário
 * (ex.: cadastro automático pelo XML). Texto vazio em coluna numérica/data vira o default do banco
 * (ou NULL quando a coluna aceita), nunca '' — o MySQL em modo estrito rejeita.
 */
final class ProductPayloadSanitizer
{
    /** @var array<string, array{kind: string, nullable: bool, default: mixed, scale: int, max: float}>|null */
    private static ?array $colunas = null;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function paraBanco(array $payload): array
    {
        $colunas = self::colunas();
        $saida = [];

        foreach ($payload as $campo => $valor) {
            if (! isset($colunas[$campo])) {
                continue; // não é coluna de products (ex.: campos auxiliares do formulário)
            }

            $saida[$campo] = self::ajustar($valor, $colunas[$campo]);
        }

        return $saida;
    }

    /**
     * @param  array{kind: string, nullable: bool, default: mixed, scale: int, max: float}  $col
     */
    private static function ajustar(mixed $valor, array $col): mixed
    {
        $vazio = $valor === null || (is_string($valor) && trim($valor) === '');

        switch ($col['kind']) {
            case 'decimal':
            case 'int':
                if ($vazio) {
                    return self::valorQuandoVazio($col);
                }

                if (is_bool($valor)) {
                    $valor = $valor ? 1 : 0;
                }

                $num = BrDecimal::tryParse($valor, $col['scale']);

                if ($num === null) {
                    return self::valorQuandoVazio($col);
                }

                $num = max(-$col['max'], min($col['max'], $num));

                return $col['kind'] === 'int' ? (int) round($num) : $num;

            case 'bool':
                if ($vazio) {
                    return self::valorQuandoVazio($col);
                }

                return filter_var($valor, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

            case 'date':
                return $vazio ? self::valorQuandoVazio($col) : $valor;

            default: // texto
                if ($valor === null && ! $col['nullable']) {
                    return trim((string) ($col['default'] ?? ''), "'");
                }

                return $valor;
        }
    }

    /**
     * @param  array{kind: string, nullable: bool, default: mixed, scale: int, max: float}  $col
     */
    private static function valorQuandoVazio(array $col): mixed
    {
        if ($col['nullable']) {
            return null;
        }

        $default = $col['default'];

        if ($default === null || $default === '') {
            return in_array($col['kind'], ['decimal', 'int', 'bool'], true) ? 0 : null;
        }

        $default = trim((string) $default, "'");

        if ($col['kind'] === 'date' && str_contains($default, '(')) {
            return null; // default por função (ex.: current_timestamp()) — deixa o banco aplicar
        }

        return match ($col['kind']) {
            'decimal' => (float) $default,
            'int', 'bool' => (int) $default,
            default => $default,
        };
    }

    /**
     * @return array<string, array{kind: string, nullable: bool, default: mixed, scale: int, max: float}>
     */
    private static function colunas(): array
    {
        if (self::$colunas !== null) {
            return self::$colunas;
        }

        $mapa = [];

        foreach (Schema::getColumns('products') as $c) {
            $tipo = strtolower((string) ($c['type'] ?? ''));
            $nome = strtolower((string) ($c['type_name'] ?? ''));
            $scale = 0;
            $max = (float) PHP_INT_MAX;

            if (in_array($nome, ['decimal', 'numeric'], true)) {
                $kind = 'decimal';

                if (preg_match('/\((\d+)\s*,\s*(\d+)\)/', $tipo, $m) === 1) {
                    $scale = (int) $m[2];
                    $max = (10 ** ((int) $m[1] - $scale)) - (10 ** -$scale);
                }
            } elseif (in_array($nome, ['float', 'double'], true)) {
                $kind = 'decimal';
                $scale = 6;
            } elseif ($nome === 'tinyint' && str_contains($tipo, '(1)')) {
                $kind = 'bool';
            } elseif (in_array($nome, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'], true)) {
                $kind = 'int';
                $unsigned = str_contains($tipo, 'unsigned');
                $bits = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'integer' => 32, 'bigint' => 63][$nome];
                $max = (float) ($unsigned && $bits < 63 ? (2 ** $bits) - 1 : (2 ** ($bits - 1)) - 1);
            } elseif (in_array($nome, ['date', 'datetime', 'timestamp'], true)) {
                $kind = 'date';
            } else {
                $kind = 'text';
            }

            $mapa[(string) $c['name']] = [
                'kind' => $kind,
                'nullable' => (bool) ($c['nullable'] ?? false),
                'default' => $c['default'] ?? null,
                'scale' => $scale,
                'max' => $max,
            ];
        }

        return self::$colunas = $mapa;
    }
}
