<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Código de barras real (EAN-13, EAN-8, UPC-A ou Code 128).
 * Retorna a sequência de módulos 0/1, com zona muda, pronta para desenhar.
 */
final class EtiquetaBarcode
{
    /** Larguras barra/espaço do Code 128 (valores 0–106, o 106 é o stop). */
    private const CODE128_WIDTHS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const EAN_L = [
        '0001101', '0011001', '0010011', '0111101', '0100011',
        '0110001', '0101111', '0111011', '0110111', '0001011',
    ];

    private const EAN_G = [
        '0100111', '0110011', '0011011', '0100001', '0011101',
        '0111001', '0000101', '0010001', '0001001', '0010111',
    ];

    private const EAN_R = [
        '1110010', '1100110', '1101100', '1000010', '1011100',
        '1001110', '1010000', '1000100', '1001000', '1110100',
    ];

    private const EAN_PARITY = [
        'LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG',
        'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL',
    ];

    public static function pattern(int $code): string
    {
        return self::widthsToBits(self::CODE128_WIDTHS[$code]);
    }

    /**
     * Módulos 0/1 com zona muda, ou null quando não há código.
     */
    public static function bits(?string $codigo): ?string
    {
        $codigo = trim((string) $codigo);
        if ($codigo === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $codigo) ?? '';

        if ($digits !== '' && strlen($digits) === strlen($codigo)) {
            if (strlen($digits) === 13 && self::eanValido($digits)) {
                return self::ean13Bits($digits);
            }

            if (strlen($digits) === 12 && self::eanValido('0'.$digits)) {
                return self::ean13Bits('0'.$digits);
            }

            if (strlen($digits) === 8 && self::eanValido($digits)) {
                return self::ean8Bits($digits);
            }

            return self::code128Bits($digits);
        }

        return self::code128Bits($codigo);
    }

    public static function textoLegivel(?string $codigo): string
    {
        $codigo = trim((string) $codigo);

        return $codigo;
    }

    private static function ean13Bits(string $digits): string
    {
        $first = (int) $digits[0];
        $parity = self::EAN_PARITY[$first];
        $bits = '101';

        for ($i = 0; $i < 6; $i++) {
            $digit = (int) $digits[$i + 1];
            $bits .= $parity[$i] === 'G' ? self::EAN_G[$digit] : self::EAN_L[$digit];
        }

        $bits .= '01010';

        for ($i = 7; $i < 13; $i++) {
            $bits .= self::EAN_R[(int) $digits[$i]];
        }

        $bits .= '101';

        return self::quiet($bits);
    }

    private static function ean8Bits(string $digits): string
    {
        $bits = '101';

        for ($i = 0; $i < 4; $i++) {
            $bits .= self::EAN_L[(int) $digits[$i]];
        }

        $bits .= '01010';

        for ($i = 4; $i < 8; $i++) {
            $bits .= self::EAN_R[(int) $digits[$i]];
        }

        $bits .= '101';

        return self::quiet($bits);
    }

    private static function code128Bits(string $text): ?string
    {
        if ($text === '' || strlen($text) > 40) {
            return null;
        }

        $values = [104];
        $sum = 104;
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $ord = ord($text[$i]);
            if ($ord < 32 || $ord > 126) {
                return null;
            }

            $value = $ord - 32;
            $values[] = $value;
            $sum += $value * ($i + 1);
        }

        $values[] = $sum % 103;
        $bits = '';

        foreach ($values as $value) {
            $bits .= self::pattern($value);
        }

        $bits .= self::pattern(106);

        return self::quiet($bits);
    }

    private static function eanValido(string $digits): bool
    {
        $len = strlen($digits);
        if ($len !== 8 && $len !== 13) {
            return false;
        }

        $body = substr($digits, 0, $len - 1);
        $check = self::eanChecksum($body);

        return $check === (int) $digits[$len - 1];
    }

    private static function eanChecksum(string $body): int
    {
        $sum = 0;
        $pos = 0;
        $length = strlen($body);

        for ($i = $length - 1; $i >= 0; $i--) {
            $weight = ($pos % 2 === 0) ? 3 : 1;
            $sum += ((int) $body[$i]) * $weight;
            $pos++;
        }

        return (10 - ($sum % 10)) % 10;
    }

    private static function quiet(string $bits): string
    {
        return str_repeat('0', 10).$bits.str_repeat('0', 10);
    }

    private static function widthsToBits(string $widths): string
    {
        $bits = '';
        $bar = true;

        foreach (str_split($widths) as $width) {
            $bits .= str_repeat($bar ? '1' : '0', (int) $width);
            $bar = ! $bar;
        }

        return $bits;
    }
}
