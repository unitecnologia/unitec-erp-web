<?php

namespace App\Support\Erp\Printing\EscPos;

use App\Models\Terminal;

/**
 * Largura útil da bobina em caracteres (Font A).
 *
 * Prioridade (explícito do terminal sempre vence a heurística do nome):
 * 1. {@see Terminal::$tamanho_fonte} — colunas opcionais (ex.: 42 em 80 mm)
 * 2. {@see Terminal::$largura_bobina} — mm (58/80) ou colunas legadas (24–64)
 * 3. Heurística pelo nome/porta da impressora Windows
 * 4. Padrão 80 mm = 48 colunas
 *
 * Padrões automáticos: 58 mm → 32 cols · 80 mm → 48 cols.
 */
final class EscPosBobinaLargura
{
    public const MM_58 = 58;

    public const MM_80 = 80;

    public const CHARS_58 = 32;

    public const CHARS_80 = 48;

    public const COLS_MIN = 24;

    public const COLS_MAX = 64;

    /**
     * Bloco wide (COD+DESC+valores numa linha) precisa de 48 cols.
     * Abaixo disso: layout compacto em 2 linhas (descrição + valores).
     */
    public const WIDE_MIN = 48;

    public static function chars(?Terminal $terminal = null, ?string $printerName = null): int
    {
        // 1) Colunas explícitas (opcional) — prioridade máxima.
        $cols = self::fromColunas($terminal?->tamanho_fonte);
        if ($cols !== null) {
            return $cols;
        }

        // 2) Largura da bobina no terminal (mm ou colunas legadas).
        $fromBobina = self::fromBobina($terminal?->largura_bobina);
        if ($fromBobina !== null) {
            return $fromBobina;
        }

        // 3) Heurística só se o terminal não configurou nada.
        $fromPrinter = self::fromPrinterName($printerName ?? (string) ($terminal?->impressora_nome ?? ''));
        if ($fromPrinter !== null) {
            return $fromPrinter;
        }

        $fromPorta = self::fromPrinterName((string) ($terminal?->porta ?? ''));
        if ($fromPorta !== null) {
            return $fromPorta;
        }

        return self::CHARS_80;
    }

    /** mm da bobina para CSS/HTML (58 ou 80), independente das colunas. */
    public static function mm(?Terminal $terminal = null, ?string $printerName = null): int
    {
        $bobina = self::normalizeMm($terminal?->largura_bobina);
        if ($bobina !== null) {
            return $bobina;
        }

        $chars = self::chars($terminal, $printerName);

        return $chars <= self::CHARS_58 ? self::MM_58 : self::MM_80;
    }

    /** Layout de itens em 2 linhas (não cabe COD+valores na mesma linha). */
    public static function isNarrow(int $chars): bool
    {
        return $chars < self::WIDE_MIN;
    }

    /** Colunas opcionais (tamanho_fonte): 24–64. */
    public static function fromColunas(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $n = (int) $valor;
        if ($n < self::COLS_MIN || $n > self::COLS_MAX) {
            return null;
        }

        // Não confundir mm clássicos gravados por engano em tamanho_fonte.
        if ($n === self::MM_58 || $n === self::MM_80) {
            return null;
        }

        return $n;
    }

    /**
     * largura_bobina: 58/80 (mm) → padrão de colunas; 24–64 (legado) → colunas.
     *
     * @deprecated Prefer fromBobina(); mantido para testes/chamadas antigas.
     */
    public static function fromValor(mixed $valor): ?int
    {
        return self::fromBobina($valor);
    }

    public static function fromBobina(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $n = (int) $valor;
        if ($n <= 0) {
            return null;
        }

        $mm = self::normalizeMm($n);
        if ($mm === self::MM_58) {
            return self::CHARS_58;
        }
        if ($mm === self::MM_80) {
            return self::CHARS_80;
        }

        // Colunas legadas gravadas em largura_bobina (antes da UI mm + colunas).
        if ($n >= self::COLS_MIN && $n <= self::COLS_MAX
            && $n !== self::MM_58 && $n !== self::MM_80) {
            return $n;
        }

        return null;
    }

    public static function normalizeMm(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $n = (int) $valor;
        if ($n === self::MM_58 || $n === 580) {
            return self::MM_58;
        }
        if ($n === self::MM_80 || $n === 800) {
            return self::MM_80;
        }
        if ($n >= 50 && $n <= 70) {
            return self::MM_58;
        }
        if ($n >= 71 && $n <= 90) {
            return self::MM_80;
        }

        return null;
    }

    public static function fromPrinterName(string $name): ?int
    {
        $name = strtoupper(trim($name));
        if ($name === '') {
            return null;
        }

        if (preg_match('/(?<![0-9])58(?![0-9])/', $name) === 1) {
            return self::CHARS_58;
        }

        if (preg_match('/(?<![0-9])80(?![0-9])/', $name) === 1) {
            return self::CHARS_80;
        }

        return null;
    }
}
