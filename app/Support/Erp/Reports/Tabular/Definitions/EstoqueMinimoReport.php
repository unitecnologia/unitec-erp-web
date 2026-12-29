<?php

namespace App\Support\Erp\Reports\Tabular\Definitions;

use App\Models\Product;
use App\Support\Erp\Reports\Tabular\AbstractTabularReport;
use App\Support\Erp\Reports\Tabular\Concerns\FiltersEstoqueDeposito;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EstoqueMinimoReport extends AbstractTabularReport
{
    use FiltersEstoqueDeposito;

    public function slug(): string
    {
        return 'estoque-minimo';
    }

    public function title(): string
    {
        return 'ESTOQUE — MÍNIMO';
    }

    public function permission(): string
    {
        return 'produtos.print';
    }

    public function columns(): array
    {
        return [
            'codigo' => 'CÓDIGO',
            'descricao' => 'DESCRIÇÃO',
            'grupo' => 'GRUPO',
            'estoque' => 'ESTOQUE',
            'estoque_minimo' => 'MÍNIMO',
            'falta' => 'FALTA',
        ];
    }

    public function defaultColumns(): array
    {
        return array_keys($this->columns());
    }

    public function numericColumns(): array
    {
        return ['estoque', 'estoque_minimo', 'falta'];
    }

    public function filterFields(): array
    {
        return $this->withColumnsField([
            ...$this->estoqueDepositoFilterFields(),
            ['key' => 'grupo', 'label' => 'Grupo', 'type' => 'text'],
        ]);
    }

    public function build(Request $request): array
    {
        $columns = $this->resolveColumns($request->query('cols'));
        $grupo = trim((string) $request->query('grupo', ''));
        $estoqueFiltro = $this->resolveEstoqueDepositoFiltro($request);
        $products = (new Product)->getTable();
        $productsSql = static::sqlTable($products);

        $query = Product::query()
            ->where($products.'.ativo', true)
            ->when($grupo !== '', fn ($q) => $q->where($products.'.grupo', 'like', '%'.$grupo.'%'));

        if ($estoqueFiltro === '') {
            $query->whereColumn($products.'.estoque', '<', $products.'.estoque_minimo');
            $estoqueExpr = $productsSql.'.estoque';
        } else {
            $this->applyEstoqueDepositoJoin($query, $products, $estoqueFiltro);
            $estoqueExpr = $this->estoqueDepositoQuantidadeSql($products, $estoqueFiltro);
            $query->whereRaw('('.$estoqueExpr.') < '.$productsSql.'.estoque_minimo');
        }

        $rows = $query
            ->select([
                $products.'.codigo',
                $products.'.descricao',
                $products.'.grupo',
                $products.'.estoque_minimo',
                DB::raw('('.$estoqueExpr.') as estoque_atual'),
            ])
            ->orderBy($products.'.descricao')
            ->limit(5000)
            ->get()
            ->map(function (Product $product): array {
                $estoque = (float) ($product->estoque_atual ?? 0);
                $minimo = (float) $product->estoque_minimo;
                $falta = max(0, $minimo - $estoque);

                return [
                    'codigo' => (string) ($product->codigo ?? ''),
                    'descricao' => (string) ($product->descricao ?? ''),
                    'grupo' => (string) ($product->grupo ?? ''),
                    'estoque' => static::formatQuantity($estoque),
                    'estoque_minimo' => static::formatQuantity($minimo),
                    'falta' => static::formatQuantity($falta),
                ];
            })
            ->all();

        $summary = ['FILTRO: ABAIXO DO MÍNIMO'];
        $estoqueResumo = $this->estoqueDepositoSummaryLine($estoqueFiltro);
        if ($estoqueResumo !== null) {
            $summary[] = $estoqueResumo;
        }
        if ($grupo !== '') {
            $summary[] = 'GRUPO: '.mb_strtoupper($grupo, 'UTF-8');
        }

        return $this->result(
            $this->withEstoqueDepositoFilterValue(['grupo' => $grupo, 'cols' => $columns], $estoqueFiltro),
            $columns,
            $rows,
            $summary,
        );
    }
}
