<?php

namespace App\Support\Erp\NotaFornecedor;

use App\Models\CompraItem;
use App\Models\DevolucaoCompra;
use App\Models\DevolucaoCompraItem;
use App\Models\Empresa;
use App\Models\NotaFornecedorItem;
use DomainException;

/**
 * Regras de quantidade e rateio fiscal para devolução de compra a partir do snapshot da NF de entrada.
 *
 * ICMS/PIS/COFINS respeitam o CRT do emitente da devolução; valores monetários
 * proporcionais vêm do snapshot da nota original (não recalcular como venda nova).
 */
final class NotaFornecedorDevolucaoFiscalService
{
    public function __construct(
        private readonly NotaFornecedorFiscalSnapshotParser $parser = new NotaFornecedorFiscalSnapshotParser(),
    ) {}

    public function resolveNotaItem(?CompraItem $compraItem): ?NotaFornecedorItem
    {
        if ($compraItem === null) {
            return null;
        }

        $compraItem->loadMissing('notaFornecedorItem');

        return $compraItem->notaFornecedorItem;
    }

    /**
     * qtd_original = nota_fornecedor_itens.quantidade (quando houver vínculo).
     * Fallback: quantidade do compra_item.
     */
    public function quantidadeOriginal(CompraItem|NotaFornecedorItem $item): float
    {
        if ($item instanceof NotaFornecedorItem) {
            return round((float) $item->quantidade, 4);
        }

        $notaItem = $this->resolveNotaItem($item);

        if ($notaItem) {
            return round((float) $notaItem->quantidade, 4);
        }

        return round((float) $item->quantidade, 4);
    }

    public function quantidadeJaDevolvida(CompraItem|NotaFornecedorItem $item, ?int $excetoDevolucaoId = null): float
    {
        if ($item instanceof NotaFornecedorItem) {
            return $item->quantidadeJaDevolvida($excetoDevolucaoId);
        }

        $notaItem = $this->resolveNotaItem($item);

        if ($notaItem) {
            return $notaItem->quantidadeJaDevolvida($excetoDevolucaoId);
        }

        $query = DevolucaoCompraItem::query()
            ->where('compra_item_id', $item->id)
            ->whereHas('devolucao', function ($q) use ($excetoDevolucaoId): void {
                $q->where('situacao', DevolucaoCompra::SITUACAO_FINALIZADA);

                if ($excetoDevolucaoId) {
                    $q->where('id', '!=', $excetoDevolucaoId);
                }
            });

        return round((float) $query->sum('qtd'), 4);
    }

    /**
     * Mesma regra de {@see quantidadeJaDevolvida()} para vários itens de compra em 2 consultas
     * (em vez de 2 por item). Itens ligados à mesma linha da nota dividem o mesmo saldo.
     *
     * @param  iterable<CompraItem>  $compraItens
     * @return array<int, float> compra_item_id => quantidade já devolvida (devoluções finalizadas)
     */
    public function quantidadesJaDevolvidas(iterable $compraItens, ?int $excetoDevolucaoId = null): array
    {
        $itens = collect($compraItens)->filter(fn ($i): bool => $i instanceof CompraItem)->values();

        if ($itens->isEmpty()) {
            return [];
        }

        $notaIds = $itens->pluck('nota_fornecedor_item_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        // compra_item_id de cada linha da nota (podem ser de compras diferentes).
        $grupos = [];

        if ($notaIds !== []) {
            foreach (CompraItem::query()->whereIn('nota_fornecedor_item_id', $notaIds)->get(['id', 'nota_fornecedor_item_id']) as $ci) {
                $grupos[(int) $ci->nota_fornecedor_item_id][] = (int) $ci->id;
            }
        }

        $ids = $itens->pluck('id')->map(fn ($id): int => (int) $id)->all();

        foreach ($grupos as $membros) {
            array_push($ids, ...$membros);
        }

        $somas = [];
        $linhas = DevolucaoCompraItem::query()
            ->selectRaw('compra_item_id, SUM(qtd) as total_qtd')
            ->whereIn('compra_item_id', array_values(array_unique($ids)))
            ->whereHas('devolucao', function ($q) use ($excetoDevolucaoId): void {
                $q->where('situacao', DevolucaoCompra::SITUACAO_FINALIZADA);

                if ($excetoDevolucaoId) {
                    $q->where('id', '!=', $excetoDevolucaoId);
                }
            })
            ->groupBy('compra_item_id')
            ->get();

        foreach ($linhas as $linha) {
            $somas[(int) $linha->compra_item_id] = (float) $linha->total_qtd;
        }

        $saida = [];

        foreach ($itens as $item) {
            $notaId = (int) ($item->nota_fornecedor_item_id ?? 0);
            $membros = $notaId > 0 ? ($grupos[$notaId] ?? [(int) $item->id]) : [(int) $item->id];
            $saida[(int) $item->id] = round(array_sum(array_map(fn (int $id): float => $somas[$id] ?? 0.0, $membros)), 4);
        }

        return $saida;
    }

    /**
     * @param  float|null  $jaDevolvido  já calculado em lote por {@see quantidadesJaDevolvidas()} (evita consulta)
     */
    public function quantidadeDisponivel(CompraItem|NotaFornecedorItem $item, ?int $excetoDevolucaoId = null, ?float $jaDevolvido = null): float
    {
        $original = $this->quantidadeOriginal($item);
        $ja = $jaDevolvido ?? $this->quantidadeJaDevolvida($item, $excetoDevolucaoId);

        return round(max(0, $original - $ja), 4);
    }

    /**
     * Quantidade que realmente pode ser devolvida: a devolução, o estoque e a NF-e trabalham
     * com 3 casas decimais, enquanto a nota de origem pode ter 4. Trunca (nunca arredonda
     * para cima) para que "tudo o que está disponível" sempre seja aceito pelo servidor.
     * Resíduo menor que 0,001 não é devolvível.
     */
    public function quantidadeDevolvivel(CompraItem|NotaFornecedorItem $item, ?int $excetoDevolucaoId = null, ?float $jaDevolvido = null): float
    {
        return self::truncar3($this->quantidadeDisponivel($item, $excetoDevolucaoId, $jaDevolvido));
    }

    public static function truncar3(float $valor): float
    {
        return floor(round($valor * 1000, 3) + 1e-9) / 1000;
    }

    /**
     * @throws DomainException
     */
    public function assertQuantidadePermitida(
        CompraItem|NotaFornecedorItem $item,
        float $qtdSolicitada,
        ?int $excetoDevolucaoId = null,
        ?float $jaDevolvido = null,
    ): void {
        $qtdSolicitada = round($qtdSolicitada, 3);

        if ($qtdSolicitada <= 0) {
            return;
        }

        $original = $this->quantidadeOriginal($item);
        $ja = $jaDevolvido ?? $this->quantidadeJaDevolvida($item, $excetoDevolucaoId);
        $disponivel = self::truncar3(max(0, $original - $ja));

        if ($qtdSolicitada > $disponivel + 0.00001) {
            throw new DomainException(
                sprintf(
                    'Quantidade devolvida (%.3f) excede o disponível (%.3f). Original da nota: %.4f; já devolvido: %.4f.',
                    $qtdSolicitada,
                    $disponivel,
                    $original,
                    $ja,
                )
            );
        }
    }

    /**
     * IPI e ICMS ST rateados da operação original para a quantidade devolvida
     * (os mesmos valores que a NF-e de devolução leva nas linhas). Zero sem snapshot.
     */
    public function impostosAgregadosDaDevolucao(?NotaFornecedorItem $notaItem, float $qtdDevolvida, ?Empresa $empresa = null): float
    {
        $overrides = $this->montarOverridesNfe($notaItem, $qtdDevolvida, $empresa);

        return round((float) ($overrides['valor_ipi'] ?? 0) + (float) ($overrides['valor_icms_st'] ?? 0), 2);
    }

    /** @var array<int, array<int, array<string, float>>> valores comerciais do XML, por nota e item */
    private array $comerciaisPorNota = [];

    /**
     * Valores da operação original, proporcionais à quantidade devolvida: é o que a NF-e de
     * devolução leva e o que o fornecedor credita (mercadoria − desconto + frete + seguro + outras
     * + IPI + ICMS-ST). Parte da NF-e de entrada (XML + snapshot) e não do custo da compra, que pode
     * já ter IPI/ST/desconto incorporados — assim nada é somado duas vezes.
     *
     * Retorna null sem snapshot ou sem o item no XML da nota.
     *
     * @param  array<string, mixed>|null  $overrides  resultado de {@see montarOverridesNfe()} (evita refazer)
     * @return array{
     *     valor_unitario: float, bruto: float, desconto: float, frete: float, seguro: float, outros: float,
     *     mercadoria: float, ipi: float, st: float, impostos: float, total: float
     * }|null
     */
    public function valoresOperacaoOriginal(
        ?NotaFornecedorItem $notaItem,
        float $qtdDevolvida,
        ?Empresa $empresa = null,
        ?array $overrides = null,
    ): ?array {
        $comercial = $this->valoresComerciaisDoItem($notaItem);

        if ($notaItem === null || $comercial === null || $qtdDevolvida <= 0) {
            return null;
        }

        $overrides ??= $this->montarOverridesNfe($notaItem, $qtdDevolvida, $empresa);

        if ($overrides === []) {
            return null;
        }

        $qtdOriginal = $this->quantidadeOriginal($notaItem);
        $qtdOriginal = $qtdOriginal > 0 ? $qtdOriginal : (float) $comercial['q_com'];
        $fator = $qtdOriginal > 0 ? min(1.0, round($qtdDevolvida, 4) / $qtdOriginal) : 1.0;

        $bruto = round(round($qtdDevolvida, 4) * $comercial['v_un_com'], 2);
        $desconto = round($comercial['v_desc'] * $fator, 2);
        $frete = round($comercial['v_frete'] * $fator, 2);
        $seguro = round($comercial['v_seg'] * $fator, 2);
        $outros = round($comercial['v_outro'] * $fator, 2);
        $ipi = round((float) ($overrides['valor_ipi'] ?? 0), 2);
        $st = round((float) ($overrides['valor_icms_st'] ?? 0), 2);
        $mercadoria = round($bruto - $desconto + $frete + $seguro + $outros, 2);

        return [
            'valor_unitario' => $comercial['v_un_com'],
            'bruto' => $bruto,
            'desconto' => $desconto,
            'frete' => $frete,
            'seguro' => $seguro,
            'outros' => $outros,
            'mercadoria' => $mercadoria,
            'ipi' => $ipi,
            'st' => $st,
            'impostos' => round($ipi + $st, 2),
            'total' => round($mercadoria + $ipi + $st, 2),
        ];
    }

    /**
     * @return array<string, float>|null
     */
    private function valoresComerciaisDoItem(?NotaFornecedorItem $notaItem): ?array
    {
        if ($notaItem === null || (int) $notaItem->nota_fornecedor_id <= 0 || (int) $notaItem->n_item <= 0) {
            return null;
        }

        $notaId = (int) $notaItem->nota_fornecedor_id;

        if (! isset($this->comerciaisPorNota[$notaId])) {
            $xml = (string) ($notaItem->notaFornecedor?->xml ?? '');
            $valores = $this->parser->extrairValoresComerciais($xml);

            if ($valores === []) {
                return null;
            }

            $this->comerciaisPorNota[$notaId] = $valores;
        }

        return $this->comerciaisPorNota[$notaId][(int) $notaItem->n_item] ?? null;
    }

    public function emitenteEhSimples(?Empresa $empresa): bool
    {
        if ($empresa === null) {
            return true;
        }

        $regime = strtolower((string) ($empresa->regime_tributario ?? 'simples'));

        return in_array($regime, ['simples', 'mei', 'simei'], true);
    }

    /**
     * Converte snapshot rateado em campos de linha da NF-e (overrides do NfeCalculoService).
     *
     * @return array<string, mixed>
     */
    public function montarOverridesNfe(
        ?NotaFornecedorItem $notaItem,
        float $qtdDevolvida,
        ?Empresa $empresa = null,
    ): array {
        if ($notaItem === null || ! is_array($notaItem->fiscal_snapshot)) {
            return [];
        }

        $original = $this->quantidadeOriginal($notaItem);
        $snapshot = $this->parser->ratearSnapshot(
            $notaItem->fiscal_snapshot,
            $original,
            $qtdDevolvida,
        );

        $icms = is_array($snapshot['icms'] ?? null) ? $snapshot['icms'] : [];
        $ipi = is_array($snapshot['ipi'] ?? null) ? $snapshot['ipi'] : [];
        $pis = is_array($snapshot['pis'] ?? null) ? $snapshot['pis'] : [];
        $cofins = is_array($snapshot['cofins'] ?? null) ? $snapshot['cofins'] : [];
        $ibscbs = is_array($snapshot['ibscbs'] ?? null) ? $snapshot['ibscbs'] : [];

        $origemMercadoria = (int) ($snapshot['origem'] ?? $notaItem->fiscal_snapshot['origem'] ?? 0);
        $simples = $this->emitenteEhSimples($empresa);

        $overrides = [
            'devolucao_compra_fiscal' => true,
            'origem' => $origemMercadoria,
            'ncm' => $notaItem->ncm,
            'info_adicionais' => (string) ($snapshot['inf_ad_prod'] ?? $notaItem->fiscal_snapshot['inf_ad_prod'] ?? ''),
            // ICMS proporcional da operação original (estrutura depende do CRT do emitente).
            'base_icms' => round((float) ($icms['v_bc'] ?? 0), 2),
            'aliq_icms' => round((float) ($icms['p_icms'] ?? 0), 4),
            'valor_icms' => round((float) ($icms['v_icms'] ?? 0), 2),
            'p_red_bc_icms' => round((float) ($icms['p_red_bc'] ?? 0), 4),
            'mod_bc_icms' => filled($icms['mod_bc'] ?? null) ? (string) $icms['mod_bc'] : null,
            'base_icms_st' => round((float) ($icms['v_bc_st'] ?? 0), 2),
            'valor_icms_st' => round((float) ($icms['v_icms_st'] ?? 0), 2),
            // IPI: nunca inventar BC a partir do ICMS — só o que veio da entrada.
            'base_ipi' => round((float) ($ipi['v_bc'] ?? 0), 2),
            'aliq_ipi' => round((float) ($ipi['p_ipi'] ?? 0), 4),
            'valor_ipi' => round((float) ($ipi['v_ipi'] ?? 0), 2),
            'cst_ipi' => filled($ipi['cst'] ?? null) ? (string) $ipi['cst'] : null,
            'cst_ibs_cbs' => filled($ibscbs['cst'] ?? null) ? (string) $ibscbs['cst'] : null,
            'class_trib' => filled($ibscbs['c_class_trib'] ?? null) ? (string) $ibscbs['c_class_trib'] : null,
            'bc_ibs' => round((float) ($ibscbs['v_bc'] ?? 0), 2),
            'alq_ibs_uf' => round((float) ($ibscbs['p_ibs_uf'] ?? 0), 4),
            'v_ibs_uf' => round((float) ($ibscbs['v_ibs_uf'] ?? 0), 2),
            'alq_ibs_mun' => round((float) ($ibscbs['p_ibs_mun'] ?? 0), 4),
            'v_ibs_mun' => round((float) ($ibscbs['v_ibs_mun'] ?? 0), 2),
            'alq_cbs' => round((float) ($ibscbs['p_cbs'] ?? 0), 4),
            'v_cbs' => round((float) ($ibscbs['v_cbs'] ?? 0), 2),
            'p_red_ibs' => round((float) ($ibscbs['p_red_ibs'] ?? 0), 4),
            'p_red_cbs' => round((float) ($ibscbs['p_red_cbs'] ?? 0), 4),
            'cest' => filled($snapshot['cest'] ?? null)
                ? (string) $snapshot['cest']
                : ($notaItem->fiscal_snapshot['cest'] ?? null),
        ];

        if ($simples) {
            // CRT 1/4: CSOSN 900 com detalhe ICMS da entrada; sem CST do fornecedor.
            $overrides['csosn'] = '900';
            $overrides['cst'] = null;
            // PIS/COFINS do Simples: CST 99 zerados (não copiar CST 01 nem base do ICMS).
            $overrides['cst_pis'] = '99';
            $overrides['base_pis_icms'] = 0.0;
            $overrides['aliq_pis_icms'] = 0.0;
            $overrides['valor_pis_icms'] = 0.0;
            $overrides['cst_cofins'] = '99';
            $overrides['base_cofins_icms'] = 0.0;
            $overrides['aliq_cofins_icms'] = 0.0;
            $overrides['valor_cofins_icms'] = 0.0;
        } else {
            // Regime normal: mantém CST ICMS da entrada; PIS/COFINS CST 49 (saída/devolução),
            // com bases/valores rateados do snapshot (não CST 01 do fornecedor).
            $cstIcms = (string) ($icms['cst'] ?? '');
            $csosn = (string) ($icms['csosn'] ?? '');
            $overrides['cst'] = $cstIcms !== '' ? $cstIcms : null;
            $overrides['csosn'] = $csosn !== '' ? $csosn : null;
            $overrides['cst_pis'] = '49';
            $overrides['base_pis_icms'] = round((float) ($pis['v_bc'] ?? 0), 2);
            $overrides['aliq_pis_icms'] = round((float) ($pis['p_pis'] ?? 0), 4);
            $overrides['valor_pis_icms'] = round((float) ($pis['v_pis'] ?? 0), 2);
            $overrides['cst_cofins'] = '49';
            $overrides['base_cofins_icms'] = round((float) ($cofins['v_bc'] ?? 0), 2);
            $overrides['aliq_cofins_icms'] = round((float) ($cofins['p_cofins'] ?? 0), 4);
            $overrides['valor_cofins_icms'] = round((float) ($cofins['v_cofins'] ?? 0), 2);
        }

        return array_filter(
            $overrides,
            static function (mixed $v, string|int $key): bool {
                if (in_array((string) $key, ['origem', 'devolucao_compra_fiscal'], true)) {
                    return true;
                }

                return $v !== null && $v !== '';
            },
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
