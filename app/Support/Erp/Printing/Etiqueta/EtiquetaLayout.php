<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Layout em milímetros usado pelo mesmo raster da impressão e do editor.
 * Os dois modelos de fábrica continuam 89 × 30 mm e 50 × 30 mm.
 */
final class EtiquetaLayout
{
    public const VERSAO = 1;

    /** @var array<string, string> */
    public const ROTULOS = [
        'descricao' => 'Descrição',
        'rs' => 'R$',
        'preco' => 'Preço',
        'unidade' => 'Unidade',
        'barras' => 'Código de barras',
        'barras_numero' => 'Números do código',
        'preco_medida' => 'Preço por kg/litro',
    ];

    /**
     * @return array{
     *     versao: int,
     *     origem: string,
     *     rotulo: string,
     *     largura_mm: float,
     *     altura_mm: float,
     *     campos: array<string, array<string, mixed>>
     * }
     */
    public static function padrao(string $modelo): array
    {
        if (! EtiquetaModelo::valido($modelo)) {
            $modelo = EtiquetaModelo::GONDOLA;
        }

        $spec = EtiquetaModelo::spec($modelo);

        return [
            'versao' => self::VERSAO,
            'origem' => $spec['key'],
            'rotulo' => $spec['rotulo'],
            'largura_mm' => $spec['largura_mm'],
            'altura_mm' => $spec['altura_mm'],
            'campos' => $spec['key'] === EtiquetaModelo::GONDOLA
                ? self::camposLargo()
                : self::camposEstreito(),
        ];
    }

    /**
     * @param  array<string, mixed>  $layout
     * @return array{
     *     versao: int,
     *     origem: string,
     *     rotulo: string,
     *     largura_mm: float,
     *     altura_mm: float,
     *     campos: array<string, array<string, mixed>>
     * }
     */
    public static function normalizar(array $layout): array
    {
        $origem = (string) ($layout['origem'] ?? EtiquetaModelo::GONDOLA);
        if (! EtiquetaModelo::valido($origem)) {
            $origem = EtiquetaModelo::GONDOLA;
        }

        $base = self::padrao($origem);
        $largura = self::mm($layout['largura_mm'] ?? $base['largura_mm'], 20, 120);
        $altura = self::mm($layout['altura_mm'] ?? $base['altura_mm'], 10, 90);
        $entrada = is_array($layout['campos'] ?? null) ? $layout['campos'] : [];
        $campos = [];

        foreach ($base['campos'] as $chave => $padrao) {
            $campo = is_array($entrada[$chave] ?? null) ? $entrada[$chave] : [];
            $campos[$chave] = self::campo($campo, $padrao, $largura, $altura);
        }

        $rotulo = trim((string) ($layout['rotulo'] ?? ''));

        return [
            'versao' => self::VERSAO,
            'origem' => $origem,
            'rotulo' => $rotulo !== '' ? mb_substr($rotulo, 0, 120, 'UTF-8') : $base['rotulo'],
            'largura_mm' => $largura,
            'altura_mm' => $altura,
            'campos' => $campos,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function camposLargo(): array
    {
        return [
            'descricao' => self::texto(1.2, 0.4, 86.6, 8.6, 26, true, 'center'),
            'rs' => self::texto(1.2, 9.2, 36.0, 3.2, 12, true, 'left'),
            'preco' => self::texto(1.2, 12.0, 36.0, 8.0, 40, true, 'left'),
            'unidade' => self::texto(1.2, 20.0, 36.0, 3.2, 12, true, 'left'),
            'barras' => self::texto(39.0, 9.2, 48.5, 12.6, 8, false, 'center'),
            'barras_numero' => self::texto(39.0, 22.0, 48.5, 3.2, 9, false, 'center'),
            'preco_medida' => self::texto(1.2, 26.2, 86.6, 3.4, 11, true, 'left'),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function camposEstreito(): array
    {
        return [
            'descricao' => self::texto(0.8, 0.3, 48.4, 7.2, 15, true, 'center'),
            'rs' => self::texto(0.8, 7.6, 19.5, 2.8, 8, true, 'left'),
            'preco' => self::texto(0.8, 10.2, 19.5, 6.2, 22, true, 'left'),
            'unidade' => self::texto(0.8, 16.4, 19.5, 2.8, 8, true, 'left'),
            'barras' => self::texto(21.2, 7.6, 27.8, 12.0, 8, false, 'center'),
            'barras_numero' => self::texto(21.2, 19.8, 27.8, 2.8, 7, false, 'center'),
            'preco_medida' => self::texto(0.8, 26.4, 48.4, 3.2, 8, true, 'left'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function texto(float $x, float $y, float $w, float $h, int $fonte, bool $negrito, string $alinhamento): array
    {
        return [
            'visivel' => true,
            'x' => $x,
            'y' => $y,
            'w' => $w,
            'h' => $h,
            'fonte' => $fonte,
            'negrito' => $negrito,
            'alinhamento' => $alinhamento,
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @param  array<string, mixed>  $padrao
     * @return array<string, mixed>
     */
    private static function campo(array $entrada, array $padrao, float $largura, float $altura): array
    {
        $alinhamento = (string) ($entrada['alinhamento'] ?? $padrao['alinhamento']);
        if (! in_array($alinhamento, ['left', 'center', 'right'], true)) {
            $alinhamento = (string) $padrao['alinhamento'];
        }

        return [
            'visivel' => array_key_exists('visivel', $entrada) ? self::booleano($entrada['visivel']) : (bool) $padrao['visivel'],
            'x' => self::mm($entrada['x'] ?? $padrao['x'], 0, $largura),
            'y' => self::mm($entrada['y'] ?? $padrao['y'], 0, $altura),
            'w' => self::mm($entrada['w'] ?? $padrao['w'], 2, $largura),
            'h' => self::mm($entrada['h'] ?? $padrao['h'], 1.5, $altura),
            'fonte' => self::inteiro($entrada['fonte'] ?? $padrao['fonte'], 6, 48),
            'negrito' => array_key_exists('negrito', $entrada) ? self::booleano($entrada['negrito']) : (bool) $padrao['negrito'],
            'alinhamento' => $alinhamento,
        ];
    }

    private static function booleano(mixed $valor): bool
    {
        if (is_bool($valor)) {
            return $valor;
        }

        if (is_int($valor) || is_float($valor)) {
            return (int) $valor === 1;
        }

        $texto = mb_strtolower(trim((string) $valor), 'UTF-8');

        return in_array($texto, ['1', 'true', 'sim', 'on'], true);
    }

    private static function mm(mixed $valor, float $min, float $max): float
    {
        if (is_string($valor)) {
            $valor = str_replace(',', '.', trim($valor));
        }

        if (! is_numeric($valor)) {
            $valor = $min;
        }

        return round(max($min, min($max, (float) $valor)), 1);
    }

    private static function inteiro(mixed $valor, int $min, int $max): int
    {
        if (! is_numeric($valor)) {
            $valor = $min;
        }

        return max($min, min($max, (int) round((float) $valor)));
    }
}
