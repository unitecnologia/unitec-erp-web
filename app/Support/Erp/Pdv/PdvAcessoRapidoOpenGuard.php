<?php

namespace App\Support\Erp\Pdv;

/**
 * Gerações do F3 na sessão PHP — visíveis entre o PDV (pai) e o modal (filho),
 * inclusive quando as requisições Livewire correm em paralelo.
 */
final class PdvAcessoRapidoOpenGuard
{
    public const REJECT_KEY = 'erp_pdv_ar_reject_until';

    public const LAST_OPEN_KEY = 'erp_pdv_ar_last_open_token';

    public static function rememberOpen(int $token): void
    {
        if ($token > 0) {
            session([self::LAST_OPEN_KEY => $token]);
        }
    }

    public static function rejectUntil(int $token = 0): void
    {
        if ($token <= 0) {
            $token = (int) session(self::LAST_OPEN_KEY, 0);
        }

        if ($token <= 0) {
            return;
        }

        session([self::REJECT_KEY => max((int) session(self::REJECT_KEY, 0), $token)]);
    }

    public static function isRejected(int $token): bool
    {
        return $token > 0 && $token <= (int) session(self::REJECT_KEY, 0);
    }
}
