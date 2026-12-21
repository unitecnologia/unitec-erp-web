<?php

namespace App\Support\Erp\Compra;

use App\Models\ErpUserPreference;
use App\Support\Erp\ErpContext;
use Illuminate\Support\Facades\Auth;

/**
 * Exibição das colunas da grade do lançamento de compras.
 * Só altera o que o usuário vê; não grava produto, vínculo nem regra da nota.
 */
final class CompraLancamentoGridCodigoPreferences
{
    public const KEY = 'compras.lancamento.grid_codigos';

    public const MODO_INTERNO = 'interno';

    public const MODO_REFERENCIA = 'referencia';

    public const MODO_BARRAS = 'barras';

    public const COL_CODIGO = 'codigo';

    public const COL_REFERENCIA = 'referencia';

    public const HIDE_CODIGO = 'ocultar_codigo';

    public const HIDE_REFERENCIA = 'ocultar_referencia';

    public const HIDE_LOTES = 'ocultar_lotes';

    public const HIDE_ATACADO = 'ocultar_atacado';

    public const HIDE_ESPECIAL = 'ocultar_especial';

    public const COL_LOTES = 'lotes';

    public const COL_ATACADO = 'atacado';

    public const COL_ESPECIAL = 'especial';

    public const MODO_OCULTAR = 'ocultar';

    /**
     * @return list<string>
     */
    public static function modos(): array
    {
        return [
            self::MODO_INTERNO,
            self::MODO_REFERENCIA,
            self::MODO_BARRAS,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::MODO_INTERNO => 'Código interno',
            self::MODO_REFERENCIA => 'Referência',
            self::MODO_BARRAS => 'Código de barras',
        ];
    }

    /**
     * @return array{codigo: string, referencia: string, ocultar_codigo: bool, ocultar_referencia: bool, ocultar_lotes: bool, ocultar_atacado: bool, ocultar_especial: bool}
     */
    public static function defaults(): array
    {
        return [
            self::COL_CODIGO => self::MODO_INTERNO,
            self::COL_REFERENCIA => self::MODO_REFERENCIA,
            self::HIDE_CODIGO => false,
            self::HIDE_REFERENCIA => false,
            self::HIDE_LOTES => false,
            self::HIDE_ATACADO => false,
            self::HIDE_ESPECIAL => false,
        ];
    }

    public static function normalizeHide(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $raw = strtolower(trim((string) $value));

        return in_array($raw, ['1', 'true', 'sim', 'ocultar'], true);
    }

    public static function normalizeModo(mixed $modo, string $fallback): string
    {
        $modo = strtolower(trim((string) $modo));

        return in_array($modo, self::modos(), true) ? $modo : $fallback;
    }

    public static function label(string $modo): string
    {
        $labels = self::labels();
        $modo = self::normalizeModo($modo, self::MODO_INTERNO);

        return $labels[$modo] ?? $labels[self::MODO_INTERNO];
    }

    /**
     * Valor mostrado na célula. Código interno mantém o recorte atual da grade.
     *
     * @param  array<string, mixed>  $row
     */
    public static function cellValue(array $row, string $modo): string
    {
        $modo = self::normalizeModo($modo, self::MODO_INTERNO);

        $raw = match ($modo) {
            self::MODO_REFERENCIA => trim((string) ($row['referencia'] ?? '')),
            self::MODO_BARRAS => trim((string) ($row['codigo_barras'] ?? '')),
            default => trim((string) ($row['codigo'] ?? '')),
        };

        return $raw !== '' ? $raw : '—';
    }

    /**
     * Texto completo do identificador escolhido (tooltip).
     *
     * @param  array<string, mixed>  $row
     */
    public static function titleValue(array $row, string $modo): string
    {
        $modo = self::normalizeModo($modo, self::MODO_INTERNO);

        $raw = match ($modo) {
            self::MODO_REFERENCIA => trim((string) ($row['referencia'] ?? '')),
            self::MODO_BARRAS => trim((string) ($row['codigo_barras'] ?? '')),
            default => trim((string) ($row['codigo_interno'] ?? $row['codigo'] ?? '')),
        };

        return $raw !== '' ? $raw : '—';
    }

    /**
     * @return array{codigo: string, referencia: string, ocultar_codigo: bool, ocultar_referencia: bool, ocultar_lotes: bool, ocultar_atacado: bool, ocultar_especial: bool}
     */
    public static function load(?int $userId = null, ?int $empresaId = null): array
    {
        [$userId, $empresaId] = self::ids($userId, $empresaId);
        $defaults = self::defaults();

        if ($userId <= 0 || $empresaId <= 0) {
            return $defaults;
        }

        $raw = ErpUserPreference::getValue($userId, $empresaId, self::KEY);

        if ($raw === null || $raw === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $defaults;
        }

        return [
            self::COL_CODIGO => self::normalizeModo($decoded[self::COL_CODIGO] ?? $decoded['c1'] ?? null, $defaults[self::COL_CODIGO]),
            self::COL_REFERENCIA => self::normalizeModo($decoded[self::COL_REFERENCIA] ?? $decoded['c2'] ?? null, $defaults[self::COL_REFERENCIA]),
            self::HIDE_CODIGO => self::normalizeHide($decoded[self::HIDE_CODIGO] ?? $decoded['hc'] ?? false),
            self::HIDE_REFERENCIA => self::normalizeHide($decoded[self::HIDE_REFERENCIA] ?? $decoded['hr'] ?? false),
            self::HIDE_LOTES => self::normalizeHide($decoded[self::HIDE_LOTES] ?? false),
            self::HIDE_ATACADO => self::normalizeHide($decoded[self::HIDE_ATACADO] ?? false),
            self::HIDE_ESPECIAL => self::normalizeHide($decoded[self::HIDE_ESPECIAL] ?? false),
        ];
    }

    public static function save(
        string $colunaCodigo,
        string $colunaReferencia,
        bool $ocultarCodigo = false,
        bool $ocultarReferencia = false,
        ?int $userId = null,
        ?int $empresaId = null,
        bool $ocultarLotes = false,
        bool $ocultarAtacado = false,
        bool $ocultarEspecial = false,
    ): void {
        [$userId, $empresaId] = self::ids($userId, $empresaId);

        if ($userId <= 0 || $empresaId <= 0) {
            return;
        }

        $defaults = self::defaults();
        $payload = json_encode([
            self::COL_CODIGO => self::normalizeModo($colunaCodigo, $defaults[self::COL_CODIGO]),
            self::COL_REFERENCIA => self::normalizeModo($colunaReferencia, $defaults[self::COL_REFERENCIA]),
            self::HIDE_CODIGO => $ocultarCodigo,
            self::HIDE_REFERENCIA => $ocultarReferencia,
            self::HIDE_LOTES => $ocultarLotes,
            self::HIDE_ATACADO => $ocultarAtacado,
            self::HIDE_ESPECIAL => $ocultarEspecial,
        ], JSON_UNESCAPED_UNICODE);

        if (! is_string($payload) || $payload === '') {
            return;
        }

        ErpUserPreference::putValue($userId, $empresaId, self::KEY, $payload);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function ids(?int $userId, ?int $empresaId): array
    {
        $userId = $userId ?? (int) (Auth::id() ?? 0);
        $empresaId = $empresaId ?? (int) (ErpContext::currentEmpresaId() ?? Auth::user()?->empresa_id ?? 0);

        return [$userId, $empresaId];
    }
}
