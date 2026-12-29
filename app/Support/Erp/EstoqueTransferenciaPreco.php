<?php

namespace App\Support\Erp;

use App\Models\Product;
use Illuminate\Support\Facades\Schema;

final class EstoqueTransferenciaPreco
{
    public const CUSTO = 'custo';

    public const MEDIO = 'medio';

    public const VENDA = 'venda';

    public const COMPRA = 'compra';

    public const FORNECEDOR = 'fornecedor';

    public const DIGITADO = 'digitado';

    /** @var array<string, string>|null */
    private static ?array $tiposCache = null;

    /**
     * @return array<string, string>
     */
    public static function tipos(): array
    {
        if (self::$tiposCache !== null) {
            return self::$tiposCache;
        }

        $tipos = [
            self::CUSTO => 'Preço de Custo',
            self::MEDIO => 'Custo Médio',
            self::VENDA => 'Preço de Venda',
        ];

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'preco_compra')) {
            $tipos[self::COMPRA] = 'Preço de Compra';
        }

        // No cadastro, o preço do fornecedor fica em ult_compra (última compra).
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'ult_compra')) {
            $tipos[self::FORNECEDOR] = 'Preço de Fornecedor';
        }

        $tipos[self::DIGITADO] = 'Preço Digitado';

        return self::$tiposCache = $tipos;
    }

    public static function normalizar(?string $tipo): string
    {
        $tipo = strtolower(trim((string) $tipo));

        return array_key_exists($tipo, self::tipos()) ? $tipo : self::CUSTO;
    }

    public static function unitario(Product $product, string $tipo, mixed $digitado = null): float
    {
        $tipo = self::normalizar($tipo);

        if ($tipo === self::DIGITADO) {
            $parsed = BrDecimal::tryParse($digitado, 4);
            if ($parsed !== null && $parsed >= 0) {
                return round($parsed, 4);
            }
        }

        $custo = round((float) ($product->preco_custo ?? 0), 4);
        $medio = round((float) ($product->e_medio ?? 0), 4);
        $venda = round((float) ($product->preco_venda ?? 0), 4);
        $compra = round((float) ($product->preco_compra ?? 0), 4);
        $fornecedor = round((float) ($product->ult_compra ?? 0), 4);

        return match ($tipo) {
            self::VENDA => $venda,
            self::MEDIO => $medio > 0 ? $medio : $custo,
            self::COMPRA => $compra > 0 ? $compra : $custo,
            self::FORNECEDOR => $fornecedor > 0 ? $fornecedor : ($compra > 0 ? $compra : $custo),
            default => $custo,
        };
    }

    public static function total(float $qtd, float $unitario): float
    {
        return round($qtd * $unitario, 2);
    }
}
