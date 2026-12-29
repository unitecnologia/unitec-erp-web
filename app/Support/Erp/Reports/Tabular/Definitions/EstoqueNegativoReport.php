<?php

namespace App\Support\Erp\Reports\Tabular\Definitions;

use App\Models\Product;
use App\Support\Erp\Reports\Tabular\AbstractTabularReport;
use App\Support\Erp\Reports\Tabular\Concerns\FiltersEstoqueDeposito;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EstoqueNegativoReport extends AbstractTabularReport
{
    use FiltersEstoqueDeposito;

    public function slug(): string
    {
        return 'estoque-negativo';
    }

    public function title(): string
    {
        return 'ESTOQUE — NEGATIVO';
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
            'unidade' => 'UND',
            'estoque' => 'ESTOQUE',
        ];
    }

    public function defaultColumns(): array
    {
        return array_keys($this->columns());
    }

    public function numericColumns(): array
    {
        return ['estoque'];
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

        $query = Product::query()
            ->when($grupo !== '', fn ($q) => $q->where($products.'.grupo', 'like', '%'.$grupo.'%'));

        if ($estoqueFiltro === '') {
            $query->where($products.'.estoque', '<', 0);
            $estoqueExpr = static::sqlTable($products).'.estoque';
        } else {
            $this->applyEstoqueDepositoJoin($query, $products, $estoqueFiltro);
            $estoqueExpr = $this->estoqueDepositoQuantidadeSql($products, $estoqueFiltro);
            $query->whereRaw('('.$estoqueExpr.') < 0');
        }

        $rows = $query
            ->select([
                $products.'.codigo',
                $products.'.descricao',
                $products.'.grupo',
                $products.'.unidade',
                DB::raw('('.$estoqueExpr.') as estoque_atual'),
            ])
            ->orderBy('estoque_atual')
            ->limit(5000)
            ->get()
            ->map(fn (Product $product): array => [
                'codigo' => (string) ($product->codigo ?? ''),
                'descricao' => (string) ($product->descricao ?? ''),
                'grupo' => (string) ($product->grupo ?? ''),
                'unidade' => mb_strtoupper((string) ($product->unidade ?: 'UN'), 'UTF-8'),
                'estoque' => static::formatQuantity((float) ($product->estoque_atual ?? 0)),
            ])
            ->all();

        $summary = ['FILTRO: ESTOQUE NEGATIVO'];
        $estoqueResumo = $this->estoqueDepositoSummaryLine($estoqueFiltro);
        if ($estoqueResumo !== null) {
            $summary[] = $estoqueResumo;
        }

        return $this->result(
            $this->withEstoqueDepositoFilterValue(['grupo' => $grupo, 'cols' => $columns], $estoqueFiltro),
            $columns,
            $rows,
            $summary,
        );
    }
}
