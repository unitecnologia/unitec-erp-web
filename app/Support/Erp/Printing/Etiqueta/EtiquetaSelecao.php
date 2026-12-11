<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Marca de impressão da grade (independente da linha em foco).
 */
final class EtiquetaSelecao
{
    /**
     * Linha antiga, sem a chave, continua na impressão.
     * O checkbox da tela deixa de seguir só o foco da linha.
     */
    public static function marcado(array $item): bool
    {
        if (! array_key_exists('marcado', $item)) {
            return true;
        }

        return filter_var($item['marcado'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    public static function contar(array $itens): int
    {
        $total = 0;

        foreach ($itens as $item) {
            if (is_array($item) && self::marcado($item)) {
                $total++;
            }
        }

        return $total;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return list<array<string, mixed>>
     */
    public static function filtrar(array $itens): array
    {
        $marcados = [];

        foreach ($itens as $item) {
            if (is_array($item) && self::marcado($item)) {
                $marcados[] = $item;
            }
        }

        return $marcados;
    }
}
