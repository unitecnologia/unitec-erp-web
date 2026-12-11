<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Desenha uma etiqueta em PNG no tamanho físico do modelo (203 dpi).
 * A mesma imagem alimenta a pré-visualização e a impressão.
 */
final class EtiquetaRaster
{
    /**
     * @param  array{
     *     codigo?: string,
     *     codigo_barras?: string,
     *     descricao?: string,
     *     preco?: float|string,
     *     unidade?: string,
     *     validade?: string
     * }  $item
     */
    /**
     * @param  array<string, mixed>  $layout
     */
    public function png(array $item, array $layout): string
    {
        if (! extension_loaded('gd')) {
            throw new \RuntimeException('A extensão GD é necessária para gerar a etiqueta.');
        }

        $layout = EtiquetaLayout::normalizar($layout);
        $w = max(1, EtiquetaModelo::px((float) $layout['largura_mm']));
        $h = max(1, EtiquetaModelo::px((float) $layout['altura_mm']));
        $im = imagecreatetruecolor($w, $h);

        if ($im === false) {
            throw new \RuntimeException('Não foi possível gerar a etiqueta.');
        }

        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, $white);
        imagealphablending($im, true);

        $this->desenhar($im, $item, $layout, $black);

        ob_start();
        imagepng($im, null, 6);
        imagedestroy($im);
        $png = ob_get_clean();

        if (! is_string($png) || $png === '') {
            throw new \RuntimeException('Não foi possível gerar a imagem da etiqueta.');
        }

        return $png;
    }

    /**
     * @param  \GdImage  $im
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $layout
     */
    private function desenhar($im, array $item, array $layout, int $black): void
    {
        $campos = is_array($layout['campos'] ?? null) ? $layout['campos'] : [];
        $barras = is_array($campos['barras'] ?? null) ? $campos['barras'] : null;
        if ($barras !== null && ! empty($barras['visivel'])) {
            $this->desenharCampoBarras($im, $item, $barras, $black);
        }

        foreach (['descricao', 'rs', 'preco', 'unidade', 'barras_numero', 'preco_medida'] as $chave) {
            $campo = is_array($campos[$chave] ?? null) ? $campos[$chave] : null;
            if ($campo === null || empty($campo['visivel'])) {
                continue;
            }

            $texto = $this->textoDoCampo($chave, $item);
            if ($texto === null || $texto === '') {
                continue;
            }

            $this->desenharCampoTexto($im, $texto, $campo, $black, $chave === 'descricao');
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function textoDoCampo(string $chave, array $item): ?string
    {
        return match ($chave) {
            'descricao' => $this->descricao($item),
            'rs' => 'R$',
            'preco' => $this->preco($item['preco'] ?? 0),
            'unidade' => $this->unidade($item),
            'barras_numero' => $this->numeroBarras($item),
            'preco_medida' => $this->precoPorMedida($item),
            default => null,
        };
    }

    /**
     * @param  \GdImage  $im
     * @param  array<string, mixed>  $campo
     */
    private function desenharCampoTexto($im, string $text, array $campo, int $color, bool $duasLinhas): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        $x = EtiquetaModelo::px((float) $campo['x']);
        $y = EtiquetaModelo::px((float) $campo['y']);
        $maxW = max(4, EtiquetaModelo::px((float) $campo['w']));
        $maxH = max(4, EtiquetaModelo::px((float) $campo['h']));
        $align = (string) ($campo['alinhamento'] ?? 'left');
        $font = $this->fontPath((bool) ($campo['negrito'] ?? false));
        if ($font === null) {
            imagestring($im, 3, $x, $y, $text, $color);

            return;
        }

        $max = max(6, (int) ($campo['fonte'] ?? 12));
        $min = 6;
        $uma = null;

        for ($size = $max; $size >= $min; $size--) {
            if ($this->textWidth($text, $font, $size) <= $maxW && ($size + 2) <= $maxH) {
                $uma = $size;
                break;
            }
        }

        $duas = null;
        $linhasDuas = [];
        if ($duasLinhas) {
            for ($size = $max; $size >= $min; $size--) {
                $linhas = $this->quebrar($text, $font, $size, $maxW);
                $altura = (count($linhas) * ($size + 1)) + 1;
                if (count($linhas) === 2 && $altura <= $maxH) {
                    $duas = $size;
                    $linhasDuas = $linhas;
                    break;
                }
            }
        }

        if ($uma !== null && ($duas === null || $uma >= $duas)) {
            $this->drawLinha($im, $text, $font, $uma, $x, $y, $maxW, $color, $align);

            return;
        }

        if ($duas !== null) {
            $cursor = $y;
            foreach ($linhasDuas as $linha) {
                $this->drawLinha($im, $linha, $font, $duas, $x, $cursor, $maxW, $color, $align);
                $cursor += $duas + 1;
            }

            return;
        }

        $this->drawLinha($im, $this->ellipsis($text, $font, $min, $maxW), $font, $min, $x, $y, $maxW, $color, $align);
    }

    /**
     * @param  \GdImage  $im
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $campo
     */
    private function desenharCampoBarras($im, array $item, array $campo, int $color): void
    {
        $codigo = (string) ($item['codigo_barras'] ?? '');
        if (EtiquetaBarcode::bits($codigo) === null) {
            return;
        }

        $this->desenharBarras(
            $im,
            $codigo,
            EtiquetaModelo::px((float) $campo['x']),
            EtiquetaModelo::px((float) $campo['y']),
            max(4, EtiquetaModelo::px((float) $campo['w'])),
            max(8, EtiquetaModelo::px((float) $campo['h'])),
            $color,
            (string) ($campo['alinhamento'] ?? 'center'),
        );
    }

    /**
     * R$ por litro ou quilo, só quando a descrição traz uma medida válida
     * e a unidade de venda ainda não é essa medida.
     *
     * @param  array<string, mixed>  $item
     */
    private function precoPorMedida(array $item): ?string
    {
        $unidade = $this->unidade($item);
        if (in_array($unidade, ['KG', 'G', 'GR', 'L', 'LT', 'ML'], true)) {
            return null;
        }

        $descricao = $this->descricao($item);
        if (! preg_match_all('/(\d+(?:[.,]\d+)?)\s*(ML|LT|LITROS|LITRO|KG|KILOS|KILO|GRAMAS|GR|G|L)\b/iu', $descricao, $achados, PREG_SET_ORDER)) {
            return null;
        }

        $ultimo = $achados[array_key_last($achados)];
        $quantidade = (float) str_replace(',', '.', (string) $ultimo[1]);
        $medida = mb_strtoupper((string) $ultimo[2], 'UTF-8');
        if ($quantidade <= 0) {
            return null;
        }

        $base = match ($medida) {
            'ML' => $quantidade / 1000,
            'G', 'GR', 'GRAMAS' => $quantidade / 1000,
            'KG', 'KILO', 'KILOS' => $quantidade,
            default => $quantidade,
        };
        if ($base < 0.05 || $base > 50) {
            return null;
        }

        $preco = $this->precoNumero($item['preco'] ?? 0);
        if ($preco <= 0) {
            return null;
        }

        $sufixo = in_array($medida, ['G', 'GR', 'GRAMAS', 'KG', 'KILO', 'KILOS'], true) ? 'KG' : 'L';

        return 'R$ '.$this->preco($preco / $base).'/'.$sufixo;
    }

    /**
     * @param  \GdImage  $im
     */
    private function desenharBarras($im, string $codigo, int $x, int $y, int $maxW, int $height, int $black, string $align = 'center'): string
    {
        $bits = EtiquetaBarcode::bits($codigo);
        if ($bits === null) {
            return '';
        }

        $modules = strlen($bits);
        $modulePx = max(1, (int) floor($maxW / $modules));
        $drawn = $modulePx * $modules;
        if ($align === 'right') {
            $x += max(0, $maxW - $drawn);
        } elseif ($align !== 'left') {
            $x += (int) floor(($maxW - $drawn) / 2);
        }

        for ($i = 0; $i < $modules; $i++) {
            if ($bits[$i] !== '1') {
                continue;
            }

            imagefilledrectangle(
                $im,
                $x + ($i * $modulePx),
                $y,
                $x + (($i + 1) * $modulePx) - 1,
                $y + $height - 1,
                $black,
            );
        }

        return EtiquetaBarcode::textoLegivel($codigo);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function descricao(array $item): string
    {
        return mb_strtoupper(trim((string) ($item['descricao'] ?? '')), 'UTF-8');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function unidade(array $item): string
    {
        $unidade = mb_strtoupper(trim((string) ($item['unidade'] ?? '')), 'UTF-8');

        return $unidade !== '' ? $unidade : 'UN';
    }

    /**
     * @return list<string>
     */
    private function quebrar(string $text, string $font, int $size, int $maxWidth): array
    {
        $palavras = preg_split('/\s+/u', trim($text)) ?: [];
        $palavras = array_values(array_filter($palavras, static fn (string $palavra): bool => $palavra !== ''));
        if ($palavras === []) {
            return [];
        }

        $primeira = '';
        $indice = 0;
        $total = count($palavras);

        while ($indice < $total) {
            $tentativa = $primeira === '' ? $palavras[$indice] : $primeira.' '.$palavras[$indice];
            if ($this->textWidth($tentativa, $font, $size) > $maxWidth) {
                break;
            }

            $primeira = $tentativa;
            $indice++;
        }

        if ($primeira === '') {
            return [];
        }

        if ($indice >= $total) {
            return [$primeira];
        }

        $resto = implode(' ', array_slice($palavras, $indice));
        if ($this->textWidth($resto, $font, $size) <= $maxWidth) {
            return [$primeira, $resto];
        }

        return [];
    }

    /**
     * @param  \GdImage  $im
     */
    private function drawLinha($im, string $text, string $font, int $size, int $x, int $y, int $maxWidth, int $color, string $align): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }

        $width = $this->textWidth($text, $font, $size);
        $drawX = $x;
        if ($align === 'center') {
            $drawX = $x + (int) floor(($maxWidth - $width) / 2);
        } elseif ($align === 'right') {
            $drawX = $x + $maxWidth - $width;
        }

        imagettftext($im, $size, 0, max(0, $drawX), $y + $size, $color, $font, $text);
    }

    private function precoNumero(float|string $preco): float
    {
        if (is_float($preco) || is_int($preco)) {
            return (float) $preco;
        }

        $texto = trim($preco);
        if (str_contains($texto, ',')) {
            $texto = str_replace('.', '', $texto);
            $texto = str_replace(',', '.', $texto);
        }

        return (float) (preg_replace('/[^\d.-]/', '', $texto) ?? '0');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function numeroBarras(array $item): string
    {
        $codigo = (string) ($item['codigo_barras'] ?? '');
        $legivel = EtiquetaBarcode::textoLegivel($codigo);
        if ($legivel !== '' && EtiquetaBarcode::bits($codigo) !== null) {
            return $legivel;
        }

        return $this->semBarras($item);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function semBarras(array $item): string
    {
        $codigo = trim((string) ($item['codigo'] ?? ''));

        return $codigo !== '' ? $codigo : '(sem cód. barras)';
    }

    private function preco(float|string $preco): string
    {
        if (is_string($preco)) {
            $texto = trim($preco);
            if ($texto !== '' && str_contains($texto, ',')) {
                return $texto;
            }

            $normalizado = str_replace(',', '.', preg_replace('/[^\d,.-]/', '', $texto) ?? '0');
            $preco = (float) $normalizado;
        }

        return number_format((float) $preco, 2, ',', '.');
    }

    private function textWidth(string $text, string $font, int $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);
        if ($box === false) {
            return 0;
        }

        return (int) abs($box[2] - $box[0]);
    }

    private function ellipsis(string $text, string $font, int $size, int $maxWidth): string
    {
        $suffix = '...';
        $len = mb_strlen($text, 'UTF-8');

        while ($len > 1 && $this->textWidth(mb_substr($text, 0, $len, 'UTF-8').$suffix, $font, $size) > $maxWidth) {
            $len--;
        }

        return rtrim(mb_substr($text, 0, $len, 'UTF-8')).$suffix;
    }

    private function fontPath(bool $bold): ?string
    {
        $candidatos = $bold
            ? [
                'C:\\Windows\\Fonts\\arialbd.ttf',
                'C:\\Windows\\Fonts\\Arialbd.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            ]
            : [
                'C:\\Windows\\Fonts\\arial.ttf',
                'C:\\Windows\\Fonts\\Arial.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
            ];

        foreach ($candidatos as $caminho) {
            if (is_file($caminho)) {
                return $caminho;
            }
        }

        return null;
    }
}
