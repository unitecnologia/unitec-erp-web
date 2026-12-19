<?php

namespace App\Support\Erp\Pdv;

use App\Models\Product;
use App\Support\Erp\Balanca\BalancaEtiquetaLayout;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ProductExactLookupService;
use App\Support\Erp\ProductTabelaPrecoService;
use Illuminate\Support\Collection;

/**
 * Hot path do bip (Caixa Rápido): lookup + inclusão no cupom sem o Filament Page.
 * Regras alinhadas a ManagesPdvVenda (não duplicar fluxo fiscal/modais).
 */
final class PdvCaixaRapidoBipService
{
    public function __construct(
        private readonly PdvConfig $config,
        private readonly PdvProductPriceService $prices,
        private readonly PdvItemValidator $validator,
    ) {}

    public static function make(): self
    {
        $config = PdvConfig::make();
        $prices = new PdvProductPriceService($config);

        return new self(
            $config,
            $prices,
            new PdvItemValidator($config, $prices),
        );
    }

    public const TIPO_BARRAS = 'barras';

    public const TIPO_REFERENCIA = 'referencia';

    public const TIPO_INTERNO = 'interno';

    public static function normalizarTipoCodigo(?string $tipo): string
    {
        return match (strtolower(trim((string) $tipo))) {
            self::TIPO_REFERENCIA => self::TIPO_REFERENCIA,
            self::TIPO_INTERNO => self::TIPO_INTERNO,
            default => self::TIPO_BARRAS,
        };
    }

    /**
     * Colunas consultadas exclusivamente conforme o tipo de código ativo no PDV.
     *
     * @return list<string>
     */
    public static function camposParaTipoCodigo(?string $tipo): array
    {
        return match (self::normalizarTipoCodigo($tipo)) {
            self::TIPO_REFERENCIA => ['referencia'],
            self::TIPO_INTERNO => ['codigo'],
            default => ['codigo_barras', 'codigo_barras_caixa'],
        };
    }

    /**
     * @param  list<array<string, mixed>>  $cupomItens
     * @return array{
     *   status: 'added'|'not_found'|'delegate'|'caixa_fechado'|'empty',
     *   cupom: list<array<string, mixed>>,
     *   cupom_index?: int,
     *   flash: array{qtd: ?string, preco: ?string, total: ?string},
     *   preview_name: ?string,
     *   preview_foto: ?string,
     *   produto_nome: ?string,
     *   reason: ?string
     * }
     */
    public function handle(
        string $codigo,
        array $cupomItens,
        bool $caixaAberto,
        string $tipoCodigo = self::TIPO_BARRAS,
    ): array
    {
        $empty = [
            'cupom' => $cupomItens,
            'flash' => ['qtd' => null, 'preco' => null, 'total' => null],
            'preview_name' => null,
            'preview_foto' => null,
            'produto_nome' => null,
            'reason' => null,
        ];

        if (! $caixaAberto) {
            return ['status' => 'caixa_fechado'] + $empty;
        }

        // Preserva zeros à esquerda; não normaliza além do trim.
        $codigo = trim($codigo);

        if ($codigo === '') {
            return ['status' => 'empty'] + $empty;
        }

        $tipoNormalizado = self::normalizarTipoCodigo($tipoCodigo);

        // Prefixo "=": referência exata no HotPath (mesma agilidade do bip).
        if (str_starts_with($codigo, '=')) {
            $resolved = $this->resolveReferenciaExclusiva($codigo);

            if ($resolved['status'] === 'not_found') {
                return ['status' => 'not_found'] + $empty;
            }

            if ($resolved['status'] === 'ambiguous') {
                // Lista / escolha no page — não lança arbitrário.
                return ['status' => 'delegate', 'reason' => 'referencia_ambigua'] + $empty;
            }

            return $this->tryAddResolvedProduct($resolved['product'], $cupomItens, $empty);
        }

        // Quantidade explícita (2*CODIGO) → pai (mesmas regras/UI).
        // Em BARRAS/INTERNO, letras indicam busca por descrição → pai.
        // Em REFERÊNCIA, o valor pode ser alfanumérico e vai direto ao lookup exato.
        if (
            str_contains($codigo, '*')
            || ($tipoNormalizado !== self::TIPO_REFERENCIA && preg_match('/[A-Za-zÀ-ÿ]/u', $codigo) === 1)
        ) {
            return ['status' => 'delegate', 'reason' => 'termo_complexo'] + $empty;
        }

        $lookup = app(ProductExactLookupService::class)->lookupMesmoNivel(
            $codigo,
            self::camposParaTipoCodigo($tipoNormalizado),
        );

        if ($lookup->isAmbiguous()) {
            // Não lança arbitrário — devolve ao PDV para o operador escolher.
            return ['status' => 'delegate', 'reason' => 'ambiguous'] + $empty;
        }

        $product = $lookup->productOrNull();

        if (! $product) {
            // Etiqueta de balança (PLU + peso/preço): a página interpreta e lança.
            if (
                $tipoNormalizado === self::TIPO_BARRAS
                && ctype_digit($codigo)
                && $this->config->buscaBalancaBarras()
                && $this->etiquetaBalancaTemProdutoPesado($codigo)
            ) {
                return ['status' => 'delegate', 'reason' => 'balanca_etiqueta'] + $empty;
            }

            return ['status' => 'not_found'] + $empty;
        }

        return $this->tryAddResolvedProduct($product, $cupomItens, $empty);
    }

    /**
     * Mesmos candidatos de PLU que ManagesPdvVenda::findExactProductForPdv, mas só verifica existência.
     */
    private function etiquetaBalancaTemProdutoPesado(string $codigo): bool
    {
        $prefixoBarra = $this->config->prefixoCodBarraBalanca();
        $digitos = $this->config->digitosBalanca();
        $modelo = $this->config->modeloBalanca();

        $prefixLen = max(4, min(12, BalancaEtiquetaLayout::productKeyLength($prefixoBarra, $digitos)));
        $prefix = substr($codigo, 0, min($prefixLen, strlen($codigo)));
        $codePart = BalancaEtiquetaLayout::productCodeFromBarcode($codigo, $prefixoBarra, $digitos, $modelo);
        $codeShort = ltrim($codePart, '0');
        if ($codeShort === '') {
            $codeShort = '0';
        }

        $candidates = array_values(array_unique(array_filter([
            $prefix,
            $codePart,
            $codeShort,
            $prefixoBarra.$codePart,
            $prefixoBarra.$codeShort,
        ], fn (string $value): bool => $value !== '')));

        return Product::query()
            ->where('ativo', true)
            ->where('produto_pesado', true)
            ->whereIn('codigo', $candidates)
            ->exists();
    }

    /**
     * @return array{status: 'product'|'ambiguous'|'not_found', product: ?Product}
     */
    private function resolveReferenciaExclusiva(string $codigo): array
    {
        $referencia = trim(substr($codigo, 1));

        if ($referencia === '') {
            return ['status' => 'not_found', 'product' => null];
        }

        /** @var Collection<int, Product> $hits */
        $hits = Product::query()
            ->where('ativo', true)
            ->where('referencia', $referencia)
            ->orderBy('id')
            ->limit(3)
            ->get();

        if ($hits->count() === 1) {
            return ['status' => 'product', 'product' => $hits->first()];
        }

        if ($hits->count() > 1) {
            return ['status' => 'ambiguous', 'product' => null];
        }

        return ['status' => 'not_found', 'product' => null];
    }

    /**
     * @param  list<array<string, mixed>>  $cupomItens
     * @param  array<string, mixed>  $empty
     * @return array<string, mixed>
     */
    private function tryAddResolvedProduct(Product $product, array $cupomItens, array $empty): array
    {
        // Grade / preço variável / IMEI / Tab. Preço: modal no PDV page (não bip direto).
        if (
            $product->is_grade
            || $product->preco_variavel
            || $product->usa_imei
            || ($product->usa_tab_preco ?? false)
        ) {
            return ['status' => 'delegate', 'reason' => 'modal'] + $empty;
        }

        if ($product->produto_pesado && $this->config->lerPesoBalanca()) {
            return ['status' => 'delegate', 'reason' => 'balanca'] + $empty;
        }

        $quantidade = 1.0;
        $preco = $this->prices->resolvePrecoVenda($product, $quantidade);

        if ($product->is_composicao) {
            $msg = (new PdvStockService())->validaEstoqueComposicao($product, $quantidade);
            if ($msg) {
                return ['status' => 'delegate', 'reason' => 'composicao'] + $empty;
            }
        }

        if ($msg = $this->validator->validaQuantidade($quantidade)) {
            return ['status' => 'delegate', 'reason' => 'qtd'] + $empty;
        }

        if ($msg = $this->validator->validaPreco($product, $preco, $quantidade)) {
            return ['status' => 'delegate', 'reason' => 'preco'] + $empty;
        }

        $estoqueId = (int) (session('erp.pdv.estoque_id') ?? 0);
        if ($msg = $this->validator->validaEstoque(
            $product,
            $quantidade,
            null,
            $estoqueId > 0 ? $estoqueId : null,
        )) {
            return ['status' => 'delegate', 'reason' => 'estoque'] + $empty;
        }

        if (! $product->ativo) {
            return ['status' => 'delegate', 'reason' => 'inativo'] + $empty;
        }

        [$cupomItens, $cupomIndex] = $this->addOrMerge($cupomItens, $product, $quantidade, $preco);
        $cupomItens = $this->recheckAtacado($cupomItens, (int) $product->id);

        $qtdFlash = fmod($quantidade, 1.0) === 0.0
            ? (string) (int) $quantidade
            : ErpMoney::formatBr($quantidade, 3);

        $foto = $product->fotoUrl();

        return [
            'status' => 'added',
            'cupom' => $cupomItens,
            'cupom_index' => $cupomIndex,
            'flash' => [
                'qtd' => $qtdFlash,
                'preco' => ErpMoney::formatBr($preco),
                'total' => ErpMoney::formatBr(round($quantidade * $preco, 2)),
            ],
            'preview_name' => mb_strtoupper((string) $product->descricao, 'UTF-8'),
            'preview_foto' => $foto,
            'produto_nome' => mb_strtoupper((string) $product->descricao, 'UTF-8'),
            'reason' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cupomItens
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function addOrMerge(array $cupomItens, Product $product, float $quantidade, float $preco): array
    {
        foreach ($cupomItens as $index => $item) {
            if ((int) ($item['product_id'] ?? 0) === (int) $product->id
                && (int) ($item['product_grade_id'] ?? 0) === 0
                && empty($item['product_serial_id'])
                && round((float) ($item['preco'] ?? 0), 2) === round($preco, 2)) {
                $novaQuantidade = round((float) ($item['quantidade'] ?? 0) + $quantidade, 3);
                $cupomItens[$index]['quantidade'] = $novaQuantidade;
                $cupomItens[$index]['total'] = round($novaQuantidade * $preco, 2);

                return [$cupomItens, (int) $index];
            }
        }

        $priceTableId = $this->config->priceTableId();
        $tabelaNivel = $priceTableId
            ? app(ProductTabelaPrecoService::class)->nivelDaTabelaId($priceTableId)
            : null;

        $cupomItens[] = [
            'product_id' => $product->id,
            'product_grade_id' => null,
            'product_serial_id' => null,
            'codigo' => $product->codigo,
            'codigo_barras' => $product->codigo_barras ?? '',
            'descricao' => mb_strtoupper($product->descricao, 'UTF-8'),
            'unidade' => $product->unidade ?: 'UN',
            'quantidade' => $quantidade,
            'preco' => $preco,
            'preco_base' => $preco,
            'price_table_id' => $priceTableId,
            'tabela_nivel' => $tabelaNivel,
            'desconto' => 0.0,
            'acrescimo' => 0.0,
            'total' => round($quantidade * $preco, 2),
        ];

        if (! session()->has('erp.pdv.cupom_iniciado_em')) {
            session(['erp.pdv.cupom_iniciado_em' => now()->toIso8601String()]);
        }

        return [$cupomItens, (int) array_key_last($cupomItens)];
    }

    /**
     * @param  list<array<string, mixed>>  $cupomItens
     * @return list<array<string, mixed>>
     */
    private function recheckAtacado(array $cupomItens, int $productId): array
    {
        $product = Product::query()->find($productId);

        if (! $product || (float) ($product->qtd_atacado ?? 0) <= 0) {
            return $cupomItens;
        }

        $totalQty = round(collect($cupomItens)
            ->where('product_id', $productId)
            ->sum(fn (array $item): float => (float) ($item['quantidade'] ?? 0)), 3);

        if ($totalQty < (float) $product->qtd_atacado) {
            return $cupomItens;
        }

        $preco = $this->prices->resolvePrecoVenda($product, $totalQty);

        foreach ($cupomItens as $index => $item) {
            if ((int) ($item['product_id'] ?? 0) !== $productId) {
                continue;
            }

            $qtd = (float) ($item['quantidade'] ?? 0);
            $cupomItens[$index]['preco'] = $preco;
            $cupomItens[$index]['total'] = round($qtd * $preco, 2);
        }

        return $cupomItens;
    }
}
