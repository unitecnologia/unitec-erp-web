<?php

namespace App\Support\Erp\Pdv;

use App\Models\Grupo;
use App\Models\PdvAcessoRapido;
use App\Models\Product;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\ProductPhotoThumb;
use App\Support\Erp\Promocao\PromocaoPrecoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Carga leve do Acesso Rápido: select mínimo, preço/promo em lote, thumbs cacheadas.
 */
final class PdvAcessoRapidoCatalogService
{
    /** @var list<string> */
    public const PRODUCT_COLUMNS = [
        'id',
        'codigo',
        'codigo_barras',
        'descricao',
        'ativo',
        'foto_path',
        'preco_venda',
        'preco_atacado',
        'preco_especial',
        'qtd_atacado',
        'promo_preco_venda',
        'promo_data_inicio',
        'promo_data_fim',
        'usa_tab_preco',
        'grupo',
        'estoque',
        'unidade',
        'localizacao',
        'preco_variavel',
        'produto_pesado',
    ];

    public function __construct(
        private readonly PdvProductPriceService $prices,
        private readonly PromocaoPrecoService $promocoes,
        private readonly ProductEmpresaPrecoService $empresaPrecos,
    ) {}

    public static function make(): self
    {
        return app(self::class);
    }

    public function hasAbasColumn(): bool
    {
        static $has = null;

        if ($has === null) {
            $has = Schema::hasColumn('pdv_acesso_rapido', 'abas');
        }

        return (bool) $has;
    }

    /**
     * @param  list<array{pos: int, product_id: int}>  $itens
     * @return array<int, array{product_id: int, codigo: string, descricao: string, preco: string, foto_url: ?string}|null>
     */
    public function buildTilesFromItens(array $itens, int $slots): array
    {
        $byPos = [];

        foreach ($itens as $row) {
            $byPos[(int) $row['pos']] = (int) $row['product_id'];
        }

        $productIds = array_values(array_unique(array_filter($byPos)));
        $products = $this->loadProductsForTiles($productIds);

        $tiles = [];

        for ($i = 0; $i < $slots; $i++) {
            $productId = $byPos[$i] ?? null;
            $product = $productId ? $products->get($productId) : null;

            if (! $product || ! $product->ativo) {
                $tiles[$i] = null;

                continue;
            }

            $tiles[$i] = $this->mapProductToTile($product);
        }

        return $tiles;
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, Product>
     */
    public function loadProductsForTiles(array $productIds): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(self::PRODUCT_COLUMNS)
            ->keyBy('id');

        $this->hidratarPrecosLote($products);

        return $products;
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    public function hidratarPrecosLote(Collection $products): void
    {
        if ($products->isEmpty()) {
            return;
        }

        $empresaId = (int) (session('erp_empresa_id') ?? 0);
        $empresaId = $empresaId > 0 ? $empresaId : null;

        $this->empresaPrecos->hidratarLote($products, $empresaId);
        $this->promocoes->hidratarLote($products, $empresaId);

        $needTab = $products->contains(fn (Product $p): bool => (bool) ($p->usa_tab_preco ?? false));

        if ($needTab) {
            $products->load(['priceTableItems:id,product_id,price_table_id']);
        } else {
            foreach ($products as $product) {
                if (! $product->relationLoaded('priceTableItems')) {
                    $product->setRelation('priceTableItems', collect());
                }
            }
        }
    }

    /**
     * @return array{product_id: int, codigo: string, descricao: string, preco: string, foto_url: ?string}
     */
    public function mapProductToTile(Product $product): array
    {
        $preco = $this->prices->resolvePrecoVenda($product, 1.0);
        $fotoUrl = filled($product->foto_path)
            ? ProductPhotoThumb::urlForPath((string) $product->foto_path)
            : null;

        return [
            'product_id' => (int) $product->id,
            'codigo' => (string) ($product->codigo ?? ''),
            'descricao' => mb_strtoupper(trim((string) $product->descricao), 'UTF-8'),
            'preco' => ErpMoney::formatBr($preco),
            'foto_url' => $fotoUrl,
        ];
    }

    /**
     * @return list<array{nome: string, label: string}>
     */
    public function gruposDisponiveis(array $abas): array
    {
        $usados = [];

        foreach ($abas as $aba) {
            if (($aba['type'] ?? '') !== 'grupo') {
                continue;
            }

            $nome = mb_strtoupper(trim((string) ($aba['grupo'] ?? '')), 'UTF-8');

            if ($nome !== '') {
                $usados[$nome] = true;
            }
        }

        return Grupo::query()
            ->where('ativo', true)
            ->orderBy('nome')
            ->get(['nome'])
            ->map(function (Grupo $grupo) use ($usados): ?array {
                $nome = Grupo::displayNome((string) $grupo->nome);

                if ($nome === '' || isset($usados[$nome])) {
                    return null;
                }

                return [
                    'nome' => $nome,
                    'label' => $nome,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Busca para edição de atalhos (ranking PDV + preço em lote).
     *
     * @return list<array{product_id: int, codigo: string, descricao: string, preco: string, foto_url: ?string}>
     */
    public function buscarProdutosEdicao(string $term, ?string $grupoFiltro, int $limit = 12): array
    {
        $term = mb_strtoupper(trim($term), 'UTF-8');

        if ($term === '') {
            return [];
        }

        $candidates = PdvProductSearchRanking::fetchCandidates($term);
        $ranked = PdvProductSearchRanking::rankProducts(
            $candidates,
            $term,
            ['codigo', 'codigo_barras', 'codigo_barras_caixa', 'referencia', 'descricao'],
            (int) (session('erp_empresa_id') ?? 0) ?: null,
            max($limit * 4, 40),
        );

        if ($grupoFiltro !== null && $grupoFiltro !== '') {
            $ranked = $ranked->filter(function (Product $product) use ($grupoFiltro): bool {
                return mb_strtoupper(trim((string) ($product->grupo ?? '')), 'UTF-8') === $grupoFiltro;
            })->values();
        }

        $products = $ranked->take($limit)->values();

        // Reconsulta só colunas necessárias + lote de preço/promo.
        $ids = $products->modelKeys();
        $byId = $this->loadProductsForTiles($ids);

        $out = [];

        foreach ($ids as $id) {
            $product = $byId->get($id);

            if (! $product || ! $product->ativo) {
                continue;
            }

            $out[] = $this->mapProductToTile($product);
        }

        return $out;
    }

    public function configForTerminal(?int $terminalId): ?PdvAcessoRapido
    {
        if (! $terminalId) {
            return null;
        }

        return PdvAcessoRapido::query()->where('terminal_id', $terminalId)->first();
    }
}
