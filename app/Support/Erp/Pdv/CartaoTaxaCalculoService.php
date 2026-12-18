<?php

namespace App\Support\Erp\Pdv;

use App\Models\CartaoBandeira;
use App\Models\CartaoMaquininha;
use App\Models\CartaoTaxa;
use App\Models\FormaPagamento;
use Illuminate\Support\Facades\Schema;

/**
 * Lookup de taxa POS: somente matriz (forma+maquininha+bandeira+parcelas).
 * Taxa zero cadastrada ≠ ausência de cadastro.
 * Sem linha na matriz: não calcula e não usa Taxa Cartão alternativa.
 */
final class CartaoTaxaCalculoService
{
    public const ORIGEM_MATRIZ = 'matriz';

    public const ORIGEM_NAO_CADASTRADA = 'nao_cadastrada';

    /**
     * Repasse integral: V = L / (1 - t/100). Só com t > 0 e t < 100.
     *
     * @return array{
     *     valor_base: float,
     *     valor_cobrado: float,
     *     valor_taxa: float,
     *     valor_liquido: float,
     *     taxa_percentual: float
     * }|null
     */
    public function calcularRepasseIntegral(float $valorBase, float $taxaPercentual): ?array
    {
        $base = round(max(0, $valorBase), 2);
        $pct = round($taxaPercentual, 4);

        if ($base <= 0 || $pct <= 0 || $pct >= 100) {
            return null;
        }

        $fator = 1 - ($pct / 100);
        if ($fator <= 0) {
            return null;
        }

        $cobrado = round($base / $fator, 2);
        $taxa = round($cobrado - $base, 2);

        return [
            'valor_base' => $base,
            'valor_cobrado' => $cobrado,
            'valor_taxa' => $taxa,
            'valor_liquido' => $base,
            'taxa_percentual' => $pct,
        ];
    }

    /**
     * @param  array{forma_pagamento_id?: int|string|null, repasse_taxa_cartao?: string|null}  $pagamento
     */
    public function formaModoRepasse(array $pagamento): string
    {
        if (! Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
            return FormaPagamento::REPASSE_TAXA_NAO;
        }

        if (array_key_exists('repasse_taxa_cartao', $pagamento)) {
            return FormaPagamento::normalizeRepasseTaxaCartao($pagamento['repasse_taxa_cartao'] ?? null);
        }

        $id = (int) ($pagamento['forma_pagamento_id'] ?? 0);
        if ($id <= 0) {
            return FormaPagamento::REPASSE_TAXA_NAO;
        }

        return FormaPagamento::normalizeRepasseTaxaCartao(
            FormaPagamento::query()->whereKey($id)->value('repasse_taxa_cartao')
        );
    }

    /**
     * @return array{
     *     habilitado: true,
     *     cadastrada: bool,
     *     taxa_percentual: float|null,
     *     valor_taxa: float|null,
     *     valor_liquido: float|null,
     *     origem: self::ORIGEM_MATRIZ|self::ORIGEM_NAO_CADASTRADA,
     *     especifica: bool,
     *     qtd_parcelas: int,
     *     forma_pagamento_id: int
     * }|null null = controle desligado / sem forma / sem maquininha+bandeira
     */
    public function calcularParaPos(
        ?int $formaPagamentoId,
        ?string $maquininhaNome,
        ?string $bandeiraNome,
        int $qtdParcelas,
        float $valorBruto,
    ): ?array {
        if ($formaPagamentoId === null || $formaPagamentoId <= 0) {
            return null;
        }

        if (! Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')
            || ! Schema::hasTable('cartao_taxas')) {
            return null;
        }

        $forma = FormaPagamento::query()
            ->whereKey($formaPagamentoId)
            ->first(['id', 'controle_taxas_cartao']);

        if ($forma === null || ! (bool) ($forma->controle_taxas_cartao ?? false)) {
            return null;
        }

        // Sem maquininha/bandeira: não exibe nem calcula.
        $maqId = $this->resolverMaquininhaId($maquininhaNome);
        $bandId = $this->resolverBandeiraId($bandeiraNome);
        if ($maqId === null || $bandId === null) {
            return null;
        }

        $qtd = max(CartaoTaxa::QTD_PARCELAS_MIN, min(CartaoTaxa::QTD_PARCELAS_MAX, $qtdParcelas));
        $bruto = round(max(0, $valorBruto), 2);

        $especifica = CartaoTaxa::query()
            ->where('forma_pagamento_id', $formaPagamentoId)
            ->where('cartao_maquininha_id', $maqId)
            ->where('cartao_bandeira_id', $bandId)
            ->where('qtd_parcelas', $qtd)
            ->value('taxa_percentual');

        if ($especifica === null) {
            return [
                'habilitado' => true,
                'cadastrada' => false,
                'taxa_percentual' => null,
                'valor_taxa' => null,
                'valor_liquido' => null,
                'origem' => self::ORIGEM_NAO_CADASTRADA,
                'especifica' => false,
                'qtd_parcelas' => $qtd,
                'forma_pagamento_id' => $formaPagamentoId,
            ];
        }

        $pct = round((float) $especifica, 4);
        $valorTaxa = round($bruto * ($pct / 100), 2);
        $liquido = round($bruto - $valorTaxa, 2);

        return [
            'habilitado' => true,
            'cadastrada' => true,
            'taxa_percentual' => $pct,
            'valor_taxa' => $valorTaxa,
            'valor_liquido' => $liquido,
            'origem' => self::ORIGEM_MATRIZ,
            'especifica' => true,
            'qtd_parcelas' => $qtd,
            'forma_pagamento_id' => $formaPagamentoId,
        ];
    }

    /**
     * @param  array{forma_pagamento_id?: int|string|null, controle_taxas_cartao?: bool|int|string|null}  $pagamento
     */
    public function formaTemControleAtivo(array $pagamento): bool
    {
        if (! Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
            return false;
        }

        if (array_key_exists('controle_taxas_cartao', $pagamento)) {
            return filter_var($pagamento['controle_taxas_cartao'], FILTER_VALIDATE_BOOLEAN);
        }

        $id = (int) ($pagamento['forma_pagamento_id'] ?? 0);
        if ($id <= 0) {
            return false;
        }

        return (bool) FormaPagamento::query()->whereKey($id)->value('controle_taxas_cartao');
    }

    /**
     * Há ao menos uma taxa cadastrada (inclui 0%) para a combinação.
     */
    public function comboPossuiTaxasCadastradas(
        ?int $formaPagamentoId,
        ?string $maquininhaNome,
        ?string $bandeiraNome,
        ?int $maxParcelas = null,
    ): bool {
        return $this->listarTaxasCadastradasParaPos(
            $formaPagamentoId,
            $maquininhaNome,
            $bandeiraNome,
            0.0,
            $maxParcelas,
        ) !== [];
    }

    /**
     * Lista somente parcelas com taxa cadastrada (0% incluso). Sem cadastro = omitida.
     *
     * @return list<array{
     *     qtd: int,
     *     label: string,
     *     taxa_percentual: float,
     *     taxa_label: string,
     *     valor_taxa: float,
     *     valor_liquido: float,
     *     valor_cobrado: float
     * }>
     */
    public function listarTaxasCadastradasParaPos(
        ?int $formaPagamentoId,
        ?string $maquininhaNome,
        ?string $bandeiraNome,
        float $valorBruto,
        ?int $maxParcelas = null,
    ): array {
        if ($formaPagamentoId === null || $formaPagamentoId <= 0) {
            return [];
        }

        if (! Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')
            || ! Schema::hasTable('cartao_taxas')) {
            return [];
        }

        $forma = FormaPagamento::query()
            ->whereKey($formaPagamentoId)
            ->first(['id', 'controle_taxas_cartao', 'max_parcelas', 'tipo']);

        if ($forma === null || ! (bool) ($forma->controle_taxas_cartao ?? false)) {
            return [];
        }

        $maqId = $this->resolverMaquininhaId($maquininhaNome);
        $bandId = $this->resolverBandeiraId($bandeiraNome);
        if ($maqId === null || $bandId === null) {
            return [];
        }

        $tetoForma = max(1, (int) ($forma->max_parcelas ?: CartaoTaxa::QTD_PARCELAS_MAX));
        $teto = $maxParcelas !== null && $maxParcelas > 0
            ? max(1, min(CartaoTaxa::QTD_PARCELAS_MAX, $maxParcelas))
            : max(1, min(CartaoTaxa::QTD_PARCELAS_MAX, $tetoForma));

        $bruto = round(max(0, $valorBruto), 2);

        $rows = CartaoTaxa::query()
            ->where('forma_pagamento_id', $formaPagamentoId)
            ->where('cartao_maquininha_id', $maqId)
            ->where('cartao_bandeira_id', $bandId)
            ->whereBetween('qtd_parcelas', [CartaoTaxa::QTD_PARCELAS_MIN, $teto])
            ->orderBy('qtd_parcelas')
            ->get(['qtd_parcelas', 'taxa_percentual']);

        $tipo = (string) ($forma->tipo ?? '');
        $baseRows = [];
        foreach ($rows as $row) {
            $qtd = (int) $row->qtd_parcelas;
            $pct = round((float) $row->taxa_percentual, 4);
            $label = ($tipo === 'cartao_debito' && $qtd === 1)
                ? 'Débito'
                : ($qtd === 1 ? '1x (à vista)' : $qtd.'x');

            $baseRows[] = [
                'qtd' => $qtd,
                'label' => $label,
                'taxa_percentual' => $pct,
                'taxa_label' => $this->formatarPercentualBr($pct),
            ];
        }

        return $this->recalcularConsultaTaxasSobreOriginal($baseRows, $bruto, false);
    }

    /**
     * Taxa R$, líquido e total a cobrar de cada parcela, sempre sobre o valor original.
     * Com repasse, usa calcularRepasseIntegral. Sem repasse, a taxa é só informativa.
     * Não parte de um total que já inclui taxa.
     *
     * @param  list<array{
     *     qtd?: int,
     *     label?: string,
     *     taxa_percentual?: float|int|string,
     *     taxa_label?: string
     * }>  $rows
     * @return list<array{
     *     qtd: int,
     *     label: string,
     *     taxa_percentual: float,
     *     taxa_label: string,
     *     valor_taxa: float,
     *     valor_liquido: float,
     *     valor_cobrado: float
     * }>
     */
    public function recalcularConsultaTaxasSobreOriginal(array $rows, float $valorOriginal, bool $repassar): array
    {
        $base = round(max(0, $valorOriginal), 2);
        $out = [];

        foreach ($rows as $row) {
            $pct = round((float) ($row['taxa_percentual'] ?? 0), 4);
            $qtd = (int) ($row['qtd'] ?? 0);
            $valores = $this->valoresConsultaTaxa($base, $pct, $repassar);

            $out[] = [
                'qtd' => $qtd,
                'label' => (string) ($row['label'] ?? ($qtd === 1 ? '1x (à vista)' : $qtd.'x')),
                'taxa_percentual' => $pct,
                'taxa_label' => (string) ($row['taxa_label'] ?? $this->formatarPercentualBr($pct)),
                'valor_taxa' => $valores['valor_taxa'],
                'valor_liquido' => $valores['valor_liquido'],
                'valor_cobrado' => $valores['valor_cobrado'],
            ];
        }

        return $out;
    }

    /**
     * @return array{valor_taxa: float, valor_liquido: float, valor_cobrado: float}
     */
    private function valoresConsultaTaxa(float $base, float $pct, bool $repassar): array
    {
        if ($repassar) {
            $repasse = $this->calcularRepasseIntegral($base, $pct);
            if ($repasse !== null) {
                return [
                    'valor_taxa' => $repasse['valor_taxa'],
                    'valor_liquido' => $repasse['valor_liquido'],
                    'valor_cobrado' => $repasse['valor_cobrado'],
                ];
            }
        }

        $taxa = round($base * ($pct / 100), 2);

        return [
            'valor_taxa' => $taxa,
            'valor_liquido' => round($base - $taxa, 2),
            'valor_cobrado' => $base,
        ];
    }

    public function formatarPercentualBr(float $pct): string
    {
        $texto = number_format(round($pct, 4), 4, ',', '');
        [$i, $d] = array_pad(explode(',', $texto, 2), 2, '00');
        $d = rtrim($d, '0');
        if (strlen($d) < 2) {
            $d = str_pad($d, 2, '0');
        }

        return $i.','.$d.'%';
    }

    private function resolverMaquininhaId(?string $nome): ?int
    {
        $nome = mb_strtoupper(trim((string) $nome), 'UTF-8');
        if ($nome === '') {
            return null;
        }

        $id = CartaoMaquininha::query()
            ->whereRaw('UPPER(TRIM(nome)) = ?', [$nome])
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function resolverBandeiraId(?string $nome): ?int
    {
        $nome = mb_strtoupper(trim((string) $nome), 'UTF-8');
        if ($nome === '') {
            return null;
        }

        $id = CartaoBandeira::query()
            ->whereRaw('UPPER(TRIM(nome)) = ?', [$nome])
            ->value('id');

        return $id !== null ? (int) $id : null;
    }
}
