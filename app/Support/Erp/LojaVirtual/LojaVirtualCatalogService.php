<?php

namespace App\Support\Erp\LojaVirtual;

use App\Models\EstoqueReserva;
use App\Models\Grupo;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\Product;
use App\Models\ProductEmpresaPreco;
use App\Models\ProductEstoqueSaldo;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\ProductEstoqueSaldoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Monta o payload de catálogo para sincronização ERP → site (pull iniciado pelo ERP).
 * Ainda não envia HTTP — só estrutura incremental reutilizável.
 */
final class LojaVirtualCatalogService
{
    /**
     * @return array{
     *     server_time: string,
     *     since: string|null,
     *     meta: array{
     *         loja_uuid: string,
     *         loja_id: int,
     *         empresa_id: int,
     *         price_table_id: int|null,
     *         estoque_id: int|null,
     *         url: string
     *     },
     *     signature: string,
     *     products: list<array<string, mixed>>,
     *     grupos: list<array{id: int|null, nome: string, ativo: bool, updated_at: string|null}>
     * }
     */
    public function buildPayload(LojaVirtual $loja, ?Carbon $since = null): array
    {
        $empresaId = (int) $loja->empresa_id;
        $estoqueId = $loja->estoque_id ? (int) $loja->estoque_id : null;
        $products = $this->productsPayload($loja, $empresaId, $estoqueId, $since);
        $grupos = $this->gruposPayload($products);

        $payload = [
            'server_time' => now()->toIso8601String(),
            'since' => $since?->toIso8601String(),
            'meta' => [
                'loja_uuid' => (string) $loja->uuid,
                'loja_id' => (int) $loja->id,
                'empresa_id' => $empresaId,
                'price_table_id' => $loja->price_table_id ? (int) $loja->price_table_id : null,
                'estoque_id' => $estoqueId,
                'url' => (string) $loja->url,
            ],
            'products' => $products,
            'grupos' => $grupos,
        ];

        $payload['signature'] = $this->signature($payload);

        return $payload;
    }

    public function signature(array $payload): string
    {
        $products = $payload['products'] ?? [];
        $count = is_array($products) ? count($products) : 0;
        $maxUpdated = '';
        $fingerprint = [];

        if (is_array($products)) {
            foreach ($products as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $updated = (string) ($row['updated_at'] ?? '');
                if ($updated > $maxUpdated) {
                    $maxUpdated = $updated;
                }

                $fingerprint[] = implode(':', [
                    (string) ($row['id'] ?? ''),
                    ($row['ativo'] ?? false) ? '1' : '0',
                    (string) ($row['preco'] ?? ''),
                    (string) ($row['estoque_disponivel'] ?? ''),
                    $updated,
                ]);
            }
        }

        sort($fingerprint);

        return sha1(
            $count.'|'
            .$maxUpdated.'|'
            .(string) ($payload['meta']['loja_uuid'] ?? '').'|'
            .implode(';', $fingerprint)
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productsPayload(
        LojaVirtual $loja,
        int $empresaId,
        ?int $estoqueId,
        ?Carbon $since,
    ): array {
        $links = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->with(['product' => static function ($q): void {
                $q->select([
                    'id', 'codigo', 'codigo_barras', 'referencia', 'descricao', 'unidade',
                    'marca', 'grupo', 'ativo', 'foto_path', 'usa_tab_preco', 'preco_venda',
                    'preco_atacado', 'preco_especial', 'estoque', 'updated_at',
                ]);
            }])
            ->orderBy('ordem')
            ->orderBy('id')
            ->get();

        if ($links->isEmpty()) {
            return [];
        }

        $productIds = $links
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $saldos = app(ProductEstoqueSaldoService::class);
        $reservas = app(EstoqueReservaService::class);
        $precoResolver = app(LojaVirtualPrecoResolver::class);

        $fisicos = $saldos->fisicoParaProdutos($productIds, $estoqueId);
        $reservados = $reservas->totaisReservadosAtivosParaProdutos($productIds, $estoqueId);
        $precoUpdated = $this->maxPrecoUpdatedByProduct($productIds, $empresaId);
        $saldoUpdated = $this->maxSaldoUpdatedByProduct($productIds, $estoqueId);
        $reservaUpdated = $this->maxReservaUpdatedByProduct($productIds, $estoqueId);

        $productsVisiveis = $links
            ->map(static fn (LojaVirtualProduto $link): mixed => $link->product)
            ->filter(static fn ($p): bool => $p instanceof Product)
            ->values();

        $precosPublicacao = $precoResolver->resolveMany(
            $productsVisiveis,
            $empresaId,
            $loja->price_table_id ? (int) $loja->price_table_id : null,
        );

        $out = [];

        foreach ($links as $link) {
            $productId = (int) $link->product_id;
            /** @var Product|null $product */
            $product = $link->product;

            if (! $product) {
                if ($since === null) {
                    continue;
                }

                $out[] = [
                    'id' => $productId,
                    'ativo' => false,
                    'ordem' => (int) $link->ordem,
                    'updated_at' => optional($link->updated_at)?->toIso8601String(),
                ];

                continue;
            }

            $catalogUpdated = $this->catalogUpdatedAt(
                $link,
                $product,
                $precoUpdated[$productId] ?? null,
                $saldoUpdated[$productId] ?? null,
                $reservaUpdated[$productId] ?? null,
            );

            $publicado = (bool) $link->ativo && (bool) $product->ativo;
            $isTombstone = ! $publicado;

            if (
                $since !== null
                && $catalogUpdated !== null
                && $catalogUpdated->lte($since)
            ) {
                continue;
            }

            if ($isTombstone && $since === null) {
                continue;
            }

            $row = [
                'id' => (int) $product->id,
                'codigo' => (string) ($product->codigo ?? ''),
                'codigo_barras' => (string) ($product->codigo_barras ?? ''),
                'referencia' => (string) ($product->referencia ?? ''),
                'descricao' => (string) ($product->descricao ?? ''),
                'unidade' => (string) ($product->unidade ?? ''),
                'marca' => (string) ($product->marca ?? ''),
                'grupo' => (string) ($product->grupo ?? ''),
                'ativo' => $publicado,
                'ordem' => (int) $link->ordem,
                'updated_at' => $catalogUpdated?->toIso8601String(),
            ];

            if ($publicado) {
                $fisico = (float) ($fisicos[$productId] ?? 0);
                $reservado = (float) ($reservados[$productId] ?? 0);

                $row['preco'] = round((float) ($precosPublicacao[$productId] ?? 0), 2);
                $row['estoque'] = $fisico;
                $row['estoque_reservado'] = $reservado;
                $row['estoque_disponivel'] = $fisico - $reservado;
                $row['foto_url'] = $product->fotoUrl();
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @return list<array{id: int|null, nome: string, ativo: bool, updated_at: string|null}>
     */
    private function gruposPayload(array $products): array
    {
        $nomes = [];

        foreach ($products as $row) {
            if (! ($row['ativo'] ?? false)) {
                continue;
            }

            $nome = trim((string) ($row['grupo'] ?? ''));
            if ($nome !== '') {
                $nomes[$nome] = true;
            }
        }

        if ($nomes === []) {
            return [];
        }

        $byName = [];

        if (Schema::hasTable('grupos')) {
            $byName = Grupo::query()
                ->whereIn('nome', array_keys($nomes))
                ->get(['id', 'nome', 'ativo', 'updated_at'])
                ->keyBy(static fn (Grupo $g): string => (string) $g->nome)
                ->all();
        }

        $out = [];

        foreach (array_keys($nomes) as $nome) {
            /** @var Grupo|null $grupo */
            $grupo = $byName[$nome] ?? null;
            $out[] = [
                'id' => $grupo ? (int) $grupo->id : null,
                'nome' => $nome,
                'ativo' => $grupo ? (bool) $grupo->ativo : true,
                'updated_at' => optional($grupo?->updated_at)?->toIso8601String(),
            ];
        }

        usort($out, static fn (array $a, array $b): int => strcmp($a['nome'], $b['nome']));

        return $out;
    }

    private function catalogUpdatedAt(
        LojaVirtualProduto $link,
        Product $product,
        ?Carbon $precoUpdated,
        ?Carbon $saldoUpdated,
        ?Carbon $reservaUpdated,
    ): ?Carbon {
        $candidates = array_filter([
            $link->updated_at,
            $product->updated_at,
            $precoUpdated,
            $saldoUpdated,
            $reservaUpdated,
        ]);

        if ($candidates === []) {
            return null;
        }

        return collect($candidates)->max();
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Carbon>
     */
    private function maxPrecoUpdatedByProduct(array $productIds, int $empresaId): array
    {
        if ($productIds === [] || $empresaId <= 0 || ! Schema::hasTable('product_empresa_precos')) {
            return [];
        }

        return ProductEmpresaPreco::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'updated_at'])
            ->mapWithKeys(static fn (ProductEmpresaPreco $row): array => [
                (int) $row->product_id => Carbon::parse($row->updated_at),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Carbon>
     */
    private function maxSaldoUpdatedByProduct(array $productIds, ?int $estoqueId): array
    {
        if ($productIds === [] || ! $estoqueId || ! Schema::hasTable('product_estoque_saldos')) {
            return [];
        }

        return ProductEstoqueSaldo::query()
            ->where('estoque_id', $estoqueId)
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'updated_at'])
            ->mapWithKeys(static fn (ProductEstoqueSaldo $row): array => [
                (int) $row->product_id => Carbon::parse($row->updated_at),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Carbon>
     */
    private function maxReservaUpdatedByProduct(array $productIds, ?int $estoqueId): array
    {
        if ($productIds === [] || ! Schema::hasTable('estoque_reservas')) {
            return [];
        }

        $query = EstoqueReserva::query()
            ->whereIn('product_id', $productIds)
            ->selectRaw('product_id, MAX(updated_at) as max_updated_at')
            ->groupBy('product_id');

        if ($estoqueId && Schema::hasColumn('estoque_reservas', 'estoque_id')) {
            $query->where(function ($q) use ($estoqueId): void {
                $q->where('estoque_id', $estoqueId)->orWhereNull('estoque_id');
            });
        }

        $out = [];

        foreach ($query->get() as $row) {
            if (! $row->max_updated_at) {
                continue;
            }

            $out[(int) $row->product_id] = Carbon::parse($row->max_updated_at);
        }

        return $out;
    }
}
