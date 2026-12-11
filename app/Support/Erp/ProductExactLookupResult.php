<?php

namespace App\Support\Erp;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Resultado da busca exata por código/barras/referência.
 *
 * @phpstan-type Status 'unique'|'ambiguous'|'not_found'
 */
final class ProductExactLookupResult
{
    /**
     * @param  Collection<int, Product>  $candidates
     */
    private function __construct(
        public readonly string $status,
        public readonly ?Product $product,
        public readonly string $matchedBy,
        public readonly Collection $candidates,
        public readonly string $term,
    ) {}

    public static function unique(Product $product, string $matchedBy, string $term): self
    {
        return new self('unique', $product, $matchedBy, collect([$product]), $term);
    }

    /**
     * @param  Collection<int, Product>  $candidates
     */
    public static function ambiguous(Collection $candidates, string $matchedBy, string $term): self
    {
        return new self('ambiguous', null, $matchedBy, $candidates->values(), $term);
    }

    public static function notFound(string $term): self
    {
        return new self('not_found', null, '', collect(), $term);
    }

    public function isUnique(): bool
    {
        return $this->status === 'unique' && $this->product !== null;
    }

    public function isAmbiguous(): bool
    {
        return $this->status === 'ambiguous';
    }

    public function isNotFound(): bool
    {
        return $this->status === 'not_found';
    }

    /**
     * Produto único ou null (ambíguo / não encontrado — nunca escolhe arbitrário).
     */
    public function productOrNull(): ?Product
    {
        return $this->isUnique() ? $this->product : null;
    }
}
