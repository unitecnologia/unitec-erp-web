<?php

namespace App\Support\Erp\Tef;

use App\Models\Terminal;
use App\Support\Erp\Tef\TefProviderId;

/**
 * SuperTEF no PDV.
 * Não consulta UNITEC_SUPERTEF_PDV nem ALLOW_LOCAL.
 * A cobrança exige o cadastro do terminal: ativo, provedor SuperTEF, POS, chave e token.
 */
final class SuperTefPdvGate
{
    public static function featureEnabled(): bool
    {
        return true;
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

    /**
     * Motivo seguro para o operador quando a cobrança nem chega a ser enviada.
     * Null quando o terminal pode cobrar. Não inclui chave, token nem cifra.
     */
    public static function motivoBloqueio(?Terminal $terminal): ?string
    {
        if ($terminal === null) {
            return 'Antes do envio: o PDV não identificou o terminal.';
        }

        if (self::terminalPronto($terminal)) {
            return null;
        }

        $cfg = SuperTefTerminalConfig::read($terminal, withSecret: true);

        if (TefProviderId::normalize((string) $cfg['provedor']) !== TefProviderId::SUPERTEF) {
            return 'Antes do envio: este terminal não está no provedor SuperTEF.';
        }

        if (! $cfg['ativo']) {
            return 'Antes do envio: o SuperTEF está desativado neste terminal.';
        }

        if ($cfg['pos_id'] === null || $cfg['pos_id'] <= 0) {
            return 'Antes do envio: a POS SuperTEF não está informada neste terminal.';
        }

        $extra = is_array($terminal->tef_extra) ? $terminal->tef_extra : [];
        $chaveCifrada = trim((string) ($extra['cliente_chave_cipher'] ?? '')) !== '';

        if (! filled($cfg['cliente_chave'])) {
            return $chaveCifrada
                ? 'Antes do envio: a chave do cliente está gravada, mas não pode ser lida nesta instalação.'
                : 'Antes do envio: a chave do cliente SuperTEF não está informada neste terminal.';
        }

        return SuperTefSofthouseToken::estado() === 'ilegivel'
            ? 'Antes do envio: o token da software house está gravado, mas não pode ser lido nesta instalação.'
            : 'Antes do envio: o token da software house SuperTEF não está informado.';
    }

    /**
     * Texto vindo da API ou da rede, sem chave, token ou payload cifrado.
     */
    public static function mensagemOperador(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));
        $message = (string) preg_replace('/eyJ[A-Za-z0-9_\-]{8,}(?:\.[A-Za-z0-9_\-]+)*/', '[oculto]', $message);
        $message = (string) preg_replace(
            '/(bearer|token|chave|cliente_chave|authorization)\s*[:=]\s*\S+/iu',
            '$1 [oculto]',
            $message
        );

        if (mb_strlen($message) > 240) {
            $message = mb_substr($message, 0, 240).'…';
        }

        return $message !== '' ? $message : 'A API SuperTEF não informou o motivo.';
    }

    public static function pollSeconds(): int
    {
        return max(4, (int) config('unitec.supertef_pdv.poll_seconds', 4));
    }
}
