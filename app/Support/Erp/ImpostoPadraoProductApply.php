<?php

namespace App\Support\Erp;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Grava um campo de Imposto Padrão em um lote de produtos.
 *
 * Só atualiza linhas com valor diferente (NULL inclusive), para o PDV/apps
 * sincronizarem pelo updated_at apenas o que realmente mudou.
 */
final class ImpostoPadraoProductApply
{
    public const BATCH = 2000;

    /** @var list<string> */
    public const COLUMNS = [
        'cfop_interno',
        'origem',
        'cst_icms',
        'csosn',
        'aliq_icms',
        'cfop_externo',
        'cst_externo',
        'csosn_externo',
        'aliq_icms_externo',
        'cst_entrada',
        'cst_saida',
        'cst_cofins',
        'aliq_pis',
        'aliq_cofins',
        'cst_ipi',
        'aliq_ipi',
        'cod_enq_ipi',
        'fcp_pct',
        'mva_pct',
        'mva_normal',
        'reducao_base_pct',
        'cod_beneficio',
        'tipo_tributacao',
        'icms_diferido',
        'aliq_deson',
        'motivo_desoneracao',
        'iva_cst',
        'cclass_trib',
        'aliq_ibs_uf',
        'aliq_cbs',
        'aliq_ibs_mun',
        'aliq_adrem_ibs',
        'aliq_adrem_cbs',
        'reducao_cbs',
        'reducao_ibs',
    ];

    /**
     * @param  list<int|string>  $ids
     */
    public static function applyToIds(
        string $column,
        mixed $value,
        array $ids,
        bool $syncCclassDescricao = false,
        ?string $cclassDescricao = null,
    ): int {
        if ($ids === [] || ! in_array($column, self::COLUMNS, true)) {
            return 0;
        }

        $payload = [$column => $value];

        if ($syncCclassDescricao) {
            $payload['cclass_trib_descricao'] = $cclassDescricao;
        }

        $query = Product::query()->whereIn('id', $ids);
        self::constrainDifferentValues($query, $column, $value, $syncCclassDescricao, $cclassDescricao);

        return $query->update($payload);
    }

    /**
     * @param  Builder<Product>  $query
     */
    public static function constrainDifferentValues(
        Builder $query,
        string $column,
        mixed $value,
        bool $syncCclassDescricao = false,
        ?string $cclassDescricao = null,
    ): void {
        $query->where(function (Builder $inner) use ($column, $value, $syncCclassDescricao, $cclassDescricao): void {
            $inner->whereRaw('NOT (`'.$column.'` <=> ?)', [$value]);

            if ($syncCclassDescricao) {
                $inner->orWhereRaw('NOT (`cclass_trib_descricao` <=> ?)', [$cclassDescricao]);
            }
        });
    }
}
