<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Escolhe o protocolo da etiqueta pelo nome da impressora Windows.
 * ESC/POS não é usado: ele serve cupom, não gôndola nem laser.
 */
final class EtiquetaProtocolo
{
    public const GDI = 'gdi';

    public const ZPL = 'zpl';

    public const EPL = 'epl';

    public const TSPL = 'tspl';

    public static function detectar(string $impressora): string
    {
        $nome = mb_strtolower(trim($impressora), 'UTF-8');

        if ($nome === '') {
            return self::GDI;
        }

        if (self::contem($nome, [
            'laserjet', 'laser jet', 'deskjet', 'officejet', 'hewlett', 'hp ',
            'canon', 'pixma', 'brother', 'samsung', 'xerox', 'kyocera', 'ricoh',
            'lexmark', 'pantum', 'ecotank', 'workforce', 'epson l',
            'microsoft print', 'pdf', 'onenote', 'fax', 'xps',
        ])) {
            return self::GDI;
        }

        if (self::contem($nome, [
            'zebra', 'zdesigner', 'zpl', 'zd220', 'zd230', 'zd410', 'zd420', 'zd421',
            'zd510', 'zd620', 'zt210', 'zt220', 'zt230', 'zt410', 'zt411', 'zt420',
            'gk420', 'gx420', 'gc420', 'gt800',
        ])) {
            return self::ZPL;
        }

        if (self::contem($nome, [
            'argox', 'os-214', 'os214', 'pplb', 'ppla', 'epl',
            'lp2844', 'lp 2844', 'tlp2844', 'elgin l42', 'l42 pro', 'l42pro',
        ])) {
            return self::EPL;
        }

        if (self::contem($nome, [
            'tsc ', 'tsc-', 'tspl', 'ttp-', 'te200', 'te210', 'te244', 'da210', 'da220',
            'gainscha', 'godex', 'gprinter', 'xprinter', 'xp-420', 'xp-365', 'xp-470',
        ])) {
            return self::TSPL;
        }

        return self::GDI;
    }

    public static function rotulo(string $protocolo): string
    {
        return match ($protocolo) {
            self::ZPL => 'ZPL',
            self::EPL => 'EPL',
            self::TSPL => 'TSPL',
            default => 'Driver gráfico',
        };
    }

    /**
     * @param  list<string>  $trechos
     */
    private static function contem(string $nome, array $trechos): bool
    {
        foreach ($trechos as $trecho) {
            if (str_contains($nome, $trecho)) {
                return true;
            }
        }

        return false;
    }
}
