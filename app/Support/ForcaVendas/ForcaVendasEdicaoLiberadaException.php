<?php

namespace App\Support\ForcaVendas;

/**
 * A edição enviada pelo aparelho não vale mais: o bloqueio EM EDIÇÃO NO FV foi
 * liberado (ex.: pelo administrador no Monitor FV) ou pertence a outro aparelho.
 * O app descarta a edição local em vez de reenviá-la.
 */
final class ForcaVendasEdicaoLiberadaException extends \RuntimeException
{
    public const CODIGO = 'fv_edicao_liberada';
}
