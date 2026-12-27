<?php

namespace App\Support\Erp\Nfe;

/**
 * Code 128C da chave de acesso da NF-e (44 dígitos), conforme o DANFE.
 * Não altera o gerador compartilhado da NFC-e / compras / nota de fornecedor.
 */
final class NfeChaveBarcode
{
    private const START_C = 105;

    private const STOP = 106;

    private const QUIET_MODULES = 10;

    private const MODULE_PX = 3;

    private const BAR_HEIGHT_PX = 132;

    /**
     * Padrões Code 128 (larguras de barras/espaços). Stop usa 13 módulos.
     *
     * @var list<string>
     */
    private const PATTERNS = [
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

    public function dataUri(?string $chave): ?string
    {
        $digits = $this->onlyDigits($chave);

        if (strlen($digits) !== 44) {
            return null;
        }

        return 'data:image/svg+xml;base64,'.base64_encode($this->svg($digits));
    }

    public function svg(string $digits): string
    {
        $modules = $this->modules($digits);
        $module = self::MODULE_PX;
        $barHeight = self::BAR_HEIGHT_PX;
        $width = strlen($modules) * $module;
        $rects = [];
        $len = strlen($modules);
        $i = 0;

        while ($i < $len) {
            if ($modules[$i] !== '1') {
                $i++;
                continue;
            }
            $start = $i;
            while ($i < $len && $modules[$i] === '1') {
                $i++;
            }
            $rects[] = sprintf(
                '<rect x="%d" y="0" width="%d" height="%d" fill="#000"/>',
                $start * $module,
                ($i - $start) * $module,
                $barHeight,
            );
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$barHeight.'" viewBox="0 0 '.$width.' '.$barHeight.'" shape-rendering="crispEdges">'
            .'<rect x="0" y="0" width="'.$width.'" height="'.$barHeight.'" fill="#fff"/>'
            .implode('', $rects)
            .'</svg>';
    }

    /**
     * Sequência de módulos (1 = barra, 0 = espaço), com quiet zone.
     */
    public function modules(string $digits): string
    {
        $digits = $this->onlyDigits($digits);
        $codes = $this->codeValues($digits);
        $quiet = str_repeat('0', self::QUIET_MODULES);
        $bits = $quiet;

        foreach ($codes as $code) {
            $bits .= $this->patternBits(self::PATTERNS[$code]);
        }

        $bits .= $this->patternBits(self::PATTERNS[self::STOP]);
        $bits .= $quiet;

        return $bits;
    }

    /**
     * @return list<int>
     */
    public function codeValues(string $digits): array
    {
        $digits = $this->onlyDigits($digits);
        $values = [self::START_C];

        for ($i = 0; $i < strlen($digits); $i += 2) {
            $values[] = (int) substr($digits, $i, 2);
        }

        $checksum = $values[0];
        for ($i = 1; $i < count($values); $i++) {
            $checksum += $i * $values[$i];
        }
        $values[] = $checksum % 103;

        return $values;
    }

    /**
     * Decodifica a sequência de módulos gerada (validação de leitura).
     */
    public function decodeModules(string $modules): ?string
    {
        $modules = preg_replace('/[^01]/', '', $modules) ?? '';
        $modules = preg_replace('/^0+/', '', $modules) ?? '';
        $modules = preg_replace('/0+$/', '', $modules) ?? '';

        if ($modules === '') {
            return null;
        }

        $offset = 0;
        $start = $this->readSymbol($modules, $offset, 11);
        if ($start !== self::START_C) {
            return null;
        }

        $values = [$start];
        $len = strlen($modules);

        while ($offset + 13 <= $len) {
            if ($offset + 13 === $len) {
                $stop = $this->readSymbol($modules, $offset, 13);
                if ($stop !== self::STOP) {
                    return null;
                }
                break;
            }

            $symbol = $this->readSymbol($modules, $offset, 11);
            if ($symbol === null || $symbol === self::STOP) {
                return null;
            }
            $values[] = $symbol;
        }

        if (count($values) < 3) {
            return null;
        }

        $checksum = array_pop($values);
        array_shift($values);

        $calc = self::START_C;
        foreach ($values as $i => $value) {
            $calc += ($i + 1) * $value;
        }

        if (($calc % 103) !== $checksum) {
            return null;
        }

        $digits = '';
        foreach ($values as $value) {
            if ($value < 0 || $value > 99) {
                return null;
            }
            $digits .= str_pad((string) $value, 2, '0', STR_PAD_LEFT);
        }

        return $digits;
    }

    public function decodeSvg(string $svg): ?string
    {
        if (! preg_match('/viewBox="0 0 ([0-9.]+) /', $svg, $box)) {
            return null;
        }

        $width = (int) round((float) $box[1]);
        $module = self::MODULE_PX;
        if ($width < $module || ($width % $module) !== 0) {
            return null;
        }

        $bits = str_repeat('0', intdiv($width, $module));
        if (! preg_match_all('/<rect x="(\d+)" y="0" width="(\d+)" height="\d+" fill="#000"\/>/', $svg, $rects, PREG_SET_ORDER)) {
            return null;
        }

        foreach ($rects as $rect) {
            $x = (int) $rect[1];
            $w = (int) $rect[2];
            $from = intdiv($x, $module);
            $count = intdiv($w, $module);
            for ($i = 0; $i < $count; $i++) {
                $pos = $from + $i;
                if ($pos >= 0 && $pos < strlen($bits)) {
                    $bits[$pos] = '1';
                }
            }
        }

        return $this->decodeModules($bits);
    }

    private function readSymbol(string $modules, int &$offset, int $moduleCount): ?int
    {
        $slice = substr($modules, $offset, $moduleCount);
        if (strlen($slice) !== $moduleCount) {
            return null;
        }

        $pattern = $this->bitsToPattern($slice);
        $code = array_search($pattern, self::PATTERNS, true);
        if ($code === false) {
            return null;
        }

        $offset += $moduleCount;

        return (int) $code;
    }

    private function patternBits(string $pattern): string
    {
        $bits = '';
        $bar = true;
        $len = strlen($pattern);

        for ($i = 0; $i < $len; $i++) {
            $bits .= str_repeat($bar ? '1' : '0', (int) $pattern[$i]);
            $bar = ! $bar;
        }

        return $bits;
    }

    private function bitsToPattern(string $bits): string
    {
        $pattern = '';
        $len = strlen($bits);
        $run = 1;

        for ($i = 1; $i <= $len; $i++) {
            if ($i < $len && $bits[$i] === $bits[$i - 1]) {
                $run++;
                continue;
            }
            $pattern .= (string) $run;
            $run = 1;
        }

        return $pattern;
    }

    private function onlyDigits(?string $value): string
    {
        return preg_replace('/\D/', '', (string) $value) ?? '';
    }
}
