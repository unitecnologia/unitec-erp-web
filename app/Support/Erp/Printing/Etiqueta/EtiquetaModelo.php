<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Modelos de etiqueta de gôndola já cadastrados na tela de impressão.
 * Medidas em milímetros, raster em 203 dpi (1 ponto = 1 dot de térmica).
 */
final class EtiquetaModelo
{
    public const GONDOLA = 'gondola';

    public const GONDOLA_50 = 'gondola_50x30';

    public const DPI = 203;

    public static function valido(string $modelo): bool
    {
        return in_array($modelo, [self::GONDOLA, self::GONDOLA_50], true);
    }

    /**
     * @return array{key: string, rotulo: string, largura_mm: float, altura_mm: float}
     */
    public static function spec(string $modelo): array
    {
        if ($modelo === self::GONDOLA_50) {
            return [
                'key' => self::GONDOLA_50,
                'rotulo' => 'Etiqueta de Gôndola (50 × 30 mm)',
                'largura_mm' => 50.0,
                'altura_mm' => 30.0,
            ];
        }

        return [
            'key' => self::GONDOLA,
            'rotulo' => 'Etiqueta de Gôndola (89 × 30 mm)',
            'largura_mm' => 89.0,
            'altura_mm' => 30.0,
        ];
    }

    public static function px(float $mm): int
    {
        return (int) round($mm / 25.4 * self::DPI);
    }
}
