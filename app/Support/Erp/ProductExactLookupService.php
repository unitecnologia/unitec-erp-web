<?php

namespace App\Support\Erp;

use App\Models\Product;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Localização exata de produto por digitação/bip.
 *
 * Prioridade (primeiro campo com hit define o resultado):
 * 1. codigo
 * 2. codigo_barras
 * 3. codigo_barras_caixa
 * 4. referencia
 *
 * Preserva zeros à esquerda (igualdade exata de string, sem ltrim).
 * Se houver mais de um produto no mesmo nível de prioridade → ambiguous (não lança).
 */
final class ProductExactLookupService
{
    /** @var list<string> */
    public const PRIORIDADE_CAMPOS = [
        'codigo',
        'codigo_barras',
        'codigo_barras_caixa',
        'referencia',
    ];

    /** @var list<string>|null cache por processo (evita Schema::hasColumn a cada bip) */
    private static ?array $camposDisponiveisCache = null;

    /**
     * @param  Closure(Builder<\App\Models\Product>):void|null  $configureQuery  filtros extras (ativo já aplicado se $somenteAtivos)
     */
    public function lookup(
        string $term,
        bool $somenteAtivos = true,
        ?Closure $configureQuery = null,
    ): ProductExactLookupResult {
        $term = $this->normalizeTerm($term);

        if ($term === '') {
            return ProductExactLookupResult::notFound($term);
        }

        foreach ($this->camposDisponiveis() as $campo) {
            $hits = $this->queryBase($somenteAtivos, $configureQuery)
                ->where($campo, $term)
                ->limit(3)
                ->get();

            if ($hits->count() === 1) {
                return ProductExactLookupResult::unique($hits->first(), $campo, $term);
            }

            if ($hits->count() > 1) {
                $all = $this->queryBase($somenteAtivos, $configureQuery)
                    ->where($campo, $term)
                    ->orderBy('id')
                    ->limit(50)
                    ->get();

                return ProductExactLookupResult::ambiguous($all, $campo, $term);
            }
        }

        return ProductExactLookupResult::notFound($term);
    }

    /**
     * Atalho: só devolve produto quando o match é único na prioridade.
     *
     * @param  Closure(Builder<\App\Models\Product>):void|null  $configureQuery
     */
    public function findUnique(
        string $term,
        bool $somenteAtivos = true,
        ?Closure $configureQuery = null,
    ): ?Product {
        return $this->lookup($term, $somenteAtivos, $configureQuery)->productOrNull();
    }

    /**
     * Mantém zeros à esquerda; só remove espaços nas pontas.
     * Não altera maiúsculas (barras/códigos podem ser sensíveis).
     */
    public function normalizeTerm(string $term): string
    {
        return trim($term);
    }

    /**
     * @return list<string>
     */
    private function camposDisponiveis(): array
    {
        if (self::$camposDisponiveisCache !== null) {
            return self::$camposDisponiveisCache;
        }

        $campos = [];

        foreach (self::PRIORIDADE_CAMPOS as $campo) {
            if (Schema::hasColumn('products', $campo)) {
                $campos[] = $campo;
            }
        }

        return self::$camposDisponiveisCache = $campos;
    }

    /**
     * @param  Closure(Builder<\App\Models\Product>):void|null  $configureQuery
     * @return Builder<\App\Models\Product>
     */
    private function queryBase(bool $somenteAtivos, ?Closure $configureQuery): Builder
    {
        $query = Product::query();

        if ($somenteAtivos) {
            $query->where('ativo', true);
        }

        if ($configureQuery !== null) {
            $configureQuery($query);
        }

        return $query;
    }
}
