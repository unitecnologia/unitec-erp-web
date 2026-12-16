<?php

namespace App\Support\Erp\Pdv;

use App\Models\Product;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\ProductTabelaPrecoService;
use App\Support\Erp\Promocao\PromocaoPrecoService;
use Carbon\Carbon;

final class PdvProductPriceService
{
    public function __construct(
        private readonly PdvConfig $config,
    ) {}

    public function resolvePrecoVenda(
        Product $product,
        float $quantidade = 1,
        ?string $nivel = null,
        ?int $priceTableId = null,
    ): float {
        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivelResolvido = $tabSvc->normalizarNivel($nivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? $tabSvc->nivelDaTabelaId($this->config->priceTableId());

        if ($product->usa_tab_preco ?? false) {
            if ($nivelResolvido && $tabSvc->habilitaNivel($product, $nivelResolvido)) {
                return $tabSvc->resolvePrecoNivel($product, $nivelResolvido, $quantidade);
            }
        }

        // Sem usa_tab_preco: Atacado/Especial da tabela do PDV (mesma ideia da Tela de Vendas).
        if (
            $nivelResolvido
            && $nivelResolvido !== ProductTabelaPrecoService::NIVEL_VAREJO
            && $this->config->habilitarTabelaPreco()
        ) {
            return $this->resolvePrecoBasePorNivel($product, $nivelResolvido, $quantidade);
        }

        return $this->resolvePrecoBase($product, $quantidade);
    }

    /**
     * Preço de venda aplicável (cadastro, empresa, promoção ou tabela) é zero.
     * O operador informa o unitário na venda; o cadastro não é alterado.
     */
    public function precoDeVendaZerado(
        Product $product,
        float $quantidade = 1,
        ?string $nivel = null,
        ?int $priceTableId = null,
    ): bool {
        return $this->resolvePrecoVenda($product, $quantidade, $nivel, $priceTableId) <= 0;
    }

    /**
     * Preço do nível da tabela quando o produto habilita Tab. Preço nesse nível.
     */
    public function resolvePrecoTabela(
        Product $product,
        float $quantidade = 1,
        ?int $priceTableId = null,
        ?string $nivel = null,
    ): ?float {
        if (! ($product->usa_tab_preco ?? false)) {
            return null;
        }

        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivelResolvido = $tabSvc->normalizarNivel($nivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? $tabSvc->nivelDaTabelaId($this->config->priceTableId());

        if (! $nivelResolvido || ! $tabSvc->habilitaNivel($product, $nivelResolvido)) {
            return null;
        }

        return $tabSvc->resolvePrecoNivel($product, $nivelResolvido, $quantidade);
    }

    /**
     * Resolve unitário na troca de tabela do PDV (espelha a regra da Tela de Vendas,
     * sem alterar aquela tela):
     * - preço manual → preserva
     * - nível sem preço cadastrado (> 0) → preserva
     * - com preço válido → aplica o nível da tabela (com ou sem usa_tab_preco)
     *
     * @param  array<string, mixed>  $item
     * @return array{preco: float, alterado: bool, preservado: bool}
     */
    public function resolverUnitarioTrocaTabela(
        array $item,
        ?Product $product,
        ?int $priceTableId,
        ?string $nivel,
        float $quantidade = 1,
    ): array {
        $precoAtual = round((float) ($item['preco_unitario'] ?? $item['preco_base'] ?? $item['preco'] ?? 0), 2);
        $quantidade = max(0.001, $quantidade);

        if (! empty($item['preco_manual'])) {
            return ['preco' => $precoAtual, 'alterado' => false, 'preservado' => true];
        }

        if (! $product) {
            return ['preco' => $precoAtual, 'alterado' => false, 'preservado' => true];
        }

        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivelResolvido = $tabSvc->normalizarNivel($nivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? ProductTabelaPrecoService::NIVEL_VAREJO;

        $definido = $this->precoCadastradoNoNivel($product, $nivelResolvido, $quantidade);

        if ($definido === null) {
            return ['preco' => $precoAtual, 'alterado' => false, 'preservado' => true];
        }

        $novoPreco = $this->precoProdutoNaTabela($product, $priceTableId, $nivelResolvido, $quantidade);

        return [
            'preco' => $novoPreco,
            'alterado' => $precoAtual !== $novoPreco,
            'preservado' => false,
        ];
    }

    /**
     * Preço cadastrado no nível, sem fallback para varejo. null = nível sem preço (> 0).
     */
    public function precoCadastradoNoNivel(Product $product, string $nivel, float $quantidade = 1): ?float
    {
        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivel = $tabSvc->normalizarNivel($nivel) ?? ProductTabelaPrecoService::NIVEL_VAREJO;
        $empresaId = (int) (session('erp_empresa_id') ?? 0);
        $precos = app(ProductEmpresaPrecoService::class)->resolve(
            $product,
            $empresaId > 0 ? $empresaId : null,
        );

        if ($product->usa_tab_preco ?? false) {
            if (! $tabSvc->habilitaNivel($product, $nivel)) {
                return null;
            }

            $bruto = match ($nivel) {
                ProductTabelaPrecoService::NIVEL_ATACADO => (float) ($precos['preco_atacado'] ?? 0),
                ProductTabelaPrecoService::NIVEL_ESPECIAL => (float) ($precos['preco_especial'] ?? $product->preco_especial ?? 0),
                default => $tabSvc->resolvePrecoNivel(
                    $product,
                    ProductTabelaPrecoService::NIVEL_VAREJO,
                    $quantidade,
                    $empresaId > 0 ? $empresaId : null,
                ),
            };

            return $bruto > 0 ? round($bruto, 2) : null;
        }

        $bruto = match ($nivel) {
            ProductTabelaPrecoService::NIVEL_ATACADO => (float) ($precos['preco_atacado'] ?? $product->preco_atacado ?? 0),
            ProductTabelaPrecoService::NIVEL_ESPECIAL => (float) ($precos['preco_especial'] ?? $product->preco_especial ?? 0),
            default => (float) ($precos['preco_venda'] ?? $product->preco_venda ?? 0),
        };

        return $bruto > 0 ? round($bruto, 2) : null;
    }

    public function precoProdutoNaTabela(
        Product $product,
        ?int $priceTableId,
        ?string $nivel = null,
        float $quantidade = 1,
    ): float {
        $tabSvc = app(ProductTabelaPrecoService::class);
        $nivelResolvido = $tabSvc->normalizarNivel($nivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? ProductTabelaPrecoService::NIVEL_VAREJO;

        if ($product->usa_tab_preco ?? false) {
            if ($tabSvc->habilitaNivel($product, $nivelResolvido)) {
                return $tabSvc->resolvePrecoNivel($product, $nivelResolvido, $quantidade);
            }

            $habilitados = $tabSvc->niveisHabilitados($product);

            if ($habilitados !== []) {
                return $tabSvc->resolvePrecoNivel($product, $habilitados[0], $quantidade);
            }
        }

        return $this->resolvePrecoBasePorNivel($product, $nivelResolvido, $quantidade);
    }

    private function resolvePrecoBasePorNivel(Product $product, string $nivel, float $quantidade = 1): float
    {
        $varejo = $this->resolvePrecoBase($product, $quantidade);
        $empresaId = (int) (session('erp_empresa_id') ?? 0);
        $precos = app(ProductEmpresaPrecoService::class)->resolve(
            $product,
            $empresaId > 0 ? $empresaId : null,
        );

        return match ($nivel) {
            ProductTabelaPrecoService::NIVEL_ATACADO => ((float) ($precos['preco_atacado'] ?? 0) > 0)
                ? round((float) $precos['preco_atacado'], 2)
                : $varejo,
            ProductTabelaPrecoService::NIVEL_ESPECIAL => ((float) ($precos['preco_especial'] ?? $product->preco_especial ?? 0) > 0)
                ? round((float) ($precos['preco_especial'] ?? $product->preco_especial), 2)
                : $varejo,
            default => $varejo,
        };
    }

    public function emPromocao(Product $product, ?Carbon $data = null): bool
    {
        $data ??= Carbon::today();
        $empresaId = (int) (session('erp_empresa_id') ?? 0);

        if ($empresaId > 0 && app(PromocaoPrecoService::class)->emPromocaoCampanha($product, $empresaId, $data)) {
            return true;
        }

        if (blank($product->promo_data_inicio) || blank($product->promo_data_fim)) {
            return false;
        }

        if ((float) ($product->promo_preco_venda ?? 0) <= 0) {
            return false;
        }

        return $data->between(
            Carbon::parse($product->promo_data_inicio)->startOfDay(),
            Carbon::parse($product->promo_data_fim)->endOfDay(),
        );
    }

    public function precoMinimoPermitido(Product $product, float $quantidade = 1): ?float
    {
        return null;
    }

    public function validaPrecoInformado(Product $product, float $preco, float $quantidade = 1): ?string
    {
        if ($product->preco_variavel) {
            return null;
        }

        $precoBase = $this->resolvePrecoVenda($product, $quantidade);

        if ($this->emPromocao($product) && ! $this->config->descontoProdPromocao()) {
            if ($preco < $precoBase) {
                return 'Não é permitido descontos para produtos em promoção!';
            }

            return null;
        }

        $minimo = $this->precoMinimoPermitido($product, $quantidade);

        if ($minimo !== null && $preco < $minimo) {
            return 'Desconto maior que o permitido para este produto.';
        }

        return null;
    }

    private function resolvePrecoBase(Product $product, float $quantidade = 1): float
    {
        $quantidade = max(0, $quantidade);
        $hoje = Carbon::today();
        $empresaId = (int) (session('erp_empresa_id') ?? 0);
        $precosEmpresa = app(ProductEmpresaPrecoService::class)->resolve(
            $product,
            $empresaId > 0 ? $empresaId : null
        );

        if ($this->aplicaAtacado($product, $quantidade, $precosEmpresa['preco_atacado'])) {
            return (float) $precosEmpresa['preco_atacado'];
        }

        $campanha = $empresaId > 0
            ? app(PromocaoPrecoService::class)->precoVarejoAtivo($product, $empresaId, $hoje)
            : null;

        if ($campanha !== null) {
            return $campanha;
        }

        if ($this->emPromocaoLegado($product, $hoje)) {
            return (float) $product->promo_preco_venda;
        }

        return (float) $precosEmpresa['preco_venda'];
    }

    private function emPromocaoLegado(Product $product, Carbon $data): bool
    {
        if (blank($product->promo_data_inicio) || blank($product->promo_data_fim)) {
            return false;
        }

        if ((float) ($product->promo_preco_venda ?? 0) <= 0) {
            return false;
        }

        return $data->between(
            Carbon::parse($product->promo_data_inicio)->startOfDay(),
            Carbon::parse($product->promo_data_fim)->endOfDay(),
        );
    }

    private function aplicaAtacado(Product $product, float $quantidade, ?float $precoAtacadoOverride = null): bool
    {
        $qtdAtacado = (float) ($product->qtd_atacado ?? 0);
        $precoAtacado = $precoAtacadoOverride ?? (float) ($product->preco_atacado ?? 0);

        return $qtdAtacado > 0 && $precoAtacado > 0 && $quantidade >= $qtdAtacado;
    }
}
