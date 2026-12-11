<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Converte o mesmo PNG da pré-visualização em comando da térmica.
 * ZPL, EPL e TSPL recebem o bitmap (1 ponto da imagem = 1 dot), sem ESC/POS.
 */
final class EtiquetaComando
{
    public static function monocromatico(string $png): string
    {
        $im = imagecreatefromstring($png);
        if ($im === false) {
            throw new \RuntimeException('Imagem da etiqueta inválida.');
        }

        $w = imagesx($im);
        $h = imagesy($im);
        $out = imagecreatetruecolor($w, $h);
        if ($out === false) {
            imagedestroy($im);
            throw new \RuntimeException('Não foi possível preparar a etiqueta.');
        }

        $white = imagecolorallocate($out, 255, 255, 255);
        $black = imagecolorallocate($out, 0, 0, 0);
        imagefilledrectangle($out, 0, 0, $w - 1, $h - 1, $white);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (self::pixelPreto($im, $x, $y)) {
                    imagesetpixel($out, $x, $y, $black);
                }
            }
        }

        imagedestroy($im);
        ob_start();
        imagepng($out, null, 6);
        imagedestroy($out);
        $bin = ob_get_clean();

        if (! is_string($bin) || $bin === '') {
            throw new \RuntimeException('Não foi possível preparar a etiqueta.');
        }

        return $bin;
    }

    /**
     * @param  list<string>  $pngs
     */
    public static function raw(array $pngs, string $protocolo, float $larguraMm, float $alturaMm): string
    {
        $blocos = [];

        foreach ($pngs as $png) {
            $mono = self::bits($png);
            $blocos[] = match ($protocolo) {
                EtiquetaProtocolo::ZPL => self::zpl($mono, $larguraMm, $alturaMm),
                EtiquetaProtocolo::EPL => self::epl($mono),
                EtiquetaProtocolo::TSPL => self::tspl($mono, $larguraMm, $alturaMm),
                default => throw new \InvalidArgumentException('Protocolo gráfico não gera comando RAW.'),
            };
        }

        return implode('', $blocos);
    }

    /**
     * @return array{w: int, h: int, rowBytes: int, data: string}
     */
    private static function bits(string $png): array
    {
        $im = imagecreatefromstring($png);
        if ($im === false) {
            throw new \RuntimeException('Imagem da etiqueta inválida.');
        }

        $w = imagesx($im);
        $h = imagesy($im);
        $rowBytes = (int) ceil($w / 8);
        $data = '';

        for ($y = 0; $y < $h; $y++) {
            $byte = 0;
            $bit = 0;

            for ($x = 0; $x < $w; $x++) {
                $byte = ($byte << 1) | (self::pixelPreto($im, $x, $y) ? 1 : 0);
                $bit++;
                if ($bit === 8) {
                    $data .= chr($byte);
                    $byte = 0;
                    $bit = 0;
                }
            }

            if ($bit > 0) {
                $data .= chr($byte << (8 - $bit));
            }
        }

        imagedestroy($im);

        return [
            'w' => $w,
            'h' => $h,
            'rowBytes' => $rowBytes,
            'data' => $data,
        ];
    }

    /**
     * @param  \GdImage  $im
     */
    private static function pixelPreto($im, int $x, int $y): bool
    {
        $rgb = imagecolorat($im, $x, $y);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;

        return (($r + $g + $b) / 3) < 180;
    }

    /**
     * @param  array{w: int, h: int, rowBytes: int, data: string}  $mono
     */
    private static function zpl(array $mono, float $larguraMm, float $alturaMm): string
    {
        $bytes = strlen($mono['data']);
        $hex = strtoupper(bin2hex($mono['data']));
        $pw = EtiquetaModelo::px($larguraMm);
        $ll = EtiquetaModelo::px($alturaMm);

        return '^XA'
            .'^PW'.$pw
            .'^LL'.$ll
            .'^LH0,0'
            .'^FO0,0^GFA,'.$bytes.','.$bytes.','.$mono['rowBytes'].','.$hex
            .'^XZ'."\n";
    }

    /**
     * @param  array{w: int, h: int, rowBytes: int, data: string}  $mono
     */
    private static function epl(array $mono): string
    {
        $gap = EtiquetaModelo::px(3.0);

        return 'N'."\r\n"
            .'q'.$mono['w']."\r\n"
            .'Q'.$mono['h'].','.$gap."\r\n"
            .'GW0,0,'.$mono['rowBytes'].','.$mono['h'].','.$mono['data']."\r\n"
            .'P1'."\r\n";
    }

    /**
     * @param  array{w: int, h: int, rowBytes: int, data: string}  $mono
     */
    private static function tspl(array $mono, float $larguraMm, float $alturaMm): string
    {
        $w = rtrim(rtrim(number_format($larguraMm, 2, '.', ''), '0'), '.');
        $h = rtrim(rtrim(number_format($alturaMm, 2, '.', ''), '0'), '.');

        return 'SIZE '.$w.' mm, '.$h.' mm'."\r\n"
            .'GAP 3 mm, 0 mm'."\r\n"
            .'DIRECTION 1'."\r\n"
            .'CLS'."\r\n"
            .'BITMAP 0,0,'.$mono['rowBytes'].','.$mono['h'].',0,'.$mono['data']."\r\n"
            .'PRINT 1,1'."\r\n";
    }
}
