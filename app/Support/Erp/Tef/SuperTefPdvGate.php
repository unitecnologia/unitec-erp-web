<?php

namespace App\Support\Erp\Tef;

use App\Models\Terminal;
use App\Support\Erp\Tef\TefProviderId;

/**
 * SuperTEF no PDV.
 * Padrão: ligado em qualquer ambiente.
 * UNITEC_SUPERTEF_PDV=false bloqueia globalmente, inclusive no DEV.
 * A cobrança ainda exige terminal ativo, provedor SuperTEF, POS, chave e token.
 */
final class SuperTefPdvGate
{
    public static function featureEnabled(): bool
    {
        $flag = config('unitec.supertef_pdv.enabled');

        // Ausente (config antiga ou chave removida) segue o padrão: ligado.
        if ($flag === null || $flag === '__absent__') {
            return true;
        }

        return filter_var($flag, FILTER_VALIDATE_BOOL);
    }

    public static function terminalPronto(?Terminal $terminal): bool
    {
        if ($terminal === null || ! self::featureEnabled()) {
            return false;
        }

        $cfg = SuperTefTerminalConfig::read($terminal, withSecret: true);

        // Multiprovedor: SuperTEF só quando o terminal está explicitamente nele.
        if (TefProviderId::normalize((string) $cfg['provedor']) !== TefProviderId::SUPERTEF) {
            return false;
        }

        return $cfg['ativo']
            && $cfg['pos_id'] !== null
            && $cfg['pos_id'] > 0
            && filled($cfg['cliente_chave'])
            && SuperTefSofthouseToken::get() !== '';
    }

    public static function pollSeconds(): int
    {
        return max(4, (int) config('unitec.supertef_pdv.poll_seconds', 4));
    }
}
