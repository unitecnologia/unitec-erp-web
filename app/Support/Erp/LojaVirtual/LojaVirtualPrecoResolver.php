<?php

namespace App\Support\Erp\LojaVirtual;

use App\Models\Product;
use App\Models\ProductEmpresaPreco;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\ProductTabelaPrecoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Preço de vitrine da loja virtual: overlay por empresa + nível da tabela da loja.
 * Mesma regra do catálogo (LojaVirtualCatalogService) — fonte única para UI e sync.
 */
final class LojaVirtualPrecoResolver
{
    /**
     * @param  Collection<int, Product>|iterable<Product>  $products
     * @return array<int, float> product_id => preço
     */
    public function resolveMany(iterable $products, int $empresaId, ?int $priceTableId = null): array
    {
        $collection = $products instanceof Collection
            ? $products
            : collect($products);

        if ($collection->isEmpty()) {
            return [];
        }

        $this->carregarOverlays($collection, $empresaId);

        $nivel = $this->nivelDaTabela($priceTableId);
        $precoEmpresa = app(ProductEmpresaPrecoService::class);
        $out = [];

        foreach ($collection as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $out[(int) $product->id] = $this->precoDoNivel($precoEmpresa, $product, $nivel, $empresaId);
        }

        return $out;
    }

    public function resolve(Product $product, int $empresaId, ?int $priceTableId = null): float
    {
        return $this->resolveMany([$product], $empresaId, $priceTableId)[(int) $product->id] ?? 0.0;
    }

    public function nivelDaTabela(?int $priceTableId): string
    {
        return app(ProductTabelaPrecoService::class)->nivelDaTabelaId(
            $priceTableId && $priceTableId > 0 ? $priceTableId : null
        ) ?? ProductTabelaPrecoService::NIVEL_VAREJO;
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function carregarOverlays(Collection $products, int $empresaId): void
    {
        if ($empresaId <= 0 || ! Schema::hasTable('product_empresa_precos')) {
            foreach ($products as $product) {
                if ($product instanceof Product && ! $product->relationLoaded('empresaPrecos')) {
                    $product->setRelation('empresaPrecos', collect());
                }
            }

            return;
        }

        $missingIds = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            if ($product->relationLoaded('empresaPrecos')) {
                continue;
            }

            $missingIds[] = (int) $product->id;
        }

        $missingIds = array_values(array_unique(array_filter($missingIds)));

        if ($missingIds === []) {
            return;
        }

        $overlays = ProductEmpresaPreco::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('product_id', $missingIds)
            ->get()
            ->groupBy(static fn (ProductEmpresaPreco $row): int => (int) $row->product_id);

        foreach ($products as $product) {
            if (! $product instanceof Product || $product->relationLoaded('empresaPrecos')) {
                continue;
            }

            $product->setRelation(
                'empresaPrecos',
                $overlays->get((int) $product->id, collect())->values()
            );
        }
    }

    private function precoDoNivel(
        ProductEmpresaPrecoService $precoEmpresa,
        Product $product,
        string $nivel,
        int $empresaId,
    ): float {
        $precos = $precoEmpresa->resolve(
            $product,
            $empresaId > 0 ? $empresaId : null
        );

        return match ($nivel) {
            ProductTabelaPrecoService::NIVEL_ATACADO => round(
                ((float) ($precos['preco_atacado'] ?? 0) > 0
                    ? (float) $precos['preco_atacado']
                    : (float) ($precos['preco_venda'] ?? 0)),
                2
            ),
            ProductTabelaPrecoService::NIVEL_ESPECIAL => round(
                ((float) ($precos['preco_especial'] ?? 0) > 0
                    ? (float) $precos['preco_especial']
                    : (float) ($precos['preco_venda'] ?? 0)),
                2
            ),
            default => round((float) ($precos['preco_venda'] ?? 0), 2),
        };
    }
}
