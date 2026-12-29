<?php

namespace App\Support\Erp\Reports\Tabular\Definitions;

use App\Models\Product;
use App\Support\Erp\Reports\Tabular\AbstractTabularReport;
use App\Support\Erp\Reports\Tabular\Concerns\FiltersEstoqueDeposito;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConferenciaEstoqueReport extends AbstractTabularReport
{
    use FiltersEstoqueDeposito;

    public function slug(): string
    {
        return 'conferencia-estoque';
    }

    public function title(): string
    {
        return 'LISTAGEM — CONFERÊNCIA DE ESTOQUE';
    }

    public function permission(): string
    {
        return 'produtos.print';
    }

    public function columns(): array
    {
        return [
            'codigo' => 'CÓDIGO',
            'codigo_barras' => 'CÓD.BARRA',
            'descricao' => 'DESCRIÇÃO',
            'grupo' => 'GRUPO',
            'localizacao' => 'LOCALIZAÇÃO',
            'unidade' => 'UND',
            'estoque' => 'ESTOQUE',
            'conferido' => 'CONFERIDO',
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
            ['key' => 'q', 'label' => 'Pesquisa', 'type' => 'text'],
        ]);
    }

    public function build(Request $request): array
    {
        $columns = $this->resolveColumns($request->query('cols'));
        $grupo = trim((string) $request->query('grupo', ''));
        $q = trim((string) $request->query('q', ''));
        $estoqueFiltro = $this->resolveEstoqueDepositoFiltro($request);
        $products = (new Product)->getTable();

        $query = Product::query()
            ->where($products.'.ativo', true)
            ->when($grupo !== '', fn ($query) => $query->where($products.'.grupo', 'like', '%'.$grupo.'%'))
            ->when($q !== '', function ($query) use ($q, $products): void {
                $like = '%'.$q.'%';
                $query->where(function ($inner) use ($like, $products): void {
                    $inner->where($products.'.codigo', 'like', $like)
                        ->orWhere($products.'.descricao', 'like', $like)
                        ->orWhere($products.'.codigo_barras', 'like', $like);
                });
            });

        if ($estoqueFiltro === '') {
            $estoqueExpr = static::sqlTable($products).'.estoque';
        } else {
            $this->applyEstoqueDepositoJoin($query, $products, $estoqueFiltro);
            $estoqueExpr = $this->estoqueDepositoQuantidadeSql($products, $estoqueFiltro);
        }

        $rows = $query
            ->select([
                $products.'.codigo',
                $products.'.codigo_barras',
                $products.'.descricao',
                $products.'.grupo',
                $products.'.localizacao',
                $products.'.unidade',
                DB::raw('('.$estoqueExpr.') as estoque_atual'),
            ])
            ->orderBy($products.'.descricao')
            ->limit(5000)
            ->get()
            ->map(fn (Product $product): array => [
                'codigo' => (string) ($product->codigo ?? ''),
                'codigo_barras' => (string) ($product->codigo_barras ?? ''),
                'descricao' => (string) ($product->descricao ?? ''),
                'grupo' => (string) ($product->grupo ?? ''),
                'localizacao' => (string) ($product->localizacao ?? ''),
                'unidade' => mb_strtoupper((string) ($product->unidade ?: 'UN'), 'UTF-8'),
                'estoque' => static::formatQuantity((float) ($product->estoque_atual ?? 0)),
                'conferido' => '',
            ])
            ->all();

        $summary = ['LISTAGEM PARA CONFERÊNCIA FÍSICA'];
        $estoqueResumo = $this->estoqueDepositoSummaryLine($estoqueFiltro);
        if ($estoqueResumo !== null) {
            $summary[] = $estoqueResumo;
        }
        if ($grupo !== '') {
            $summary[] = 'GRUPO: '.mb_strtoupper($grupo, 'UTF-8');
        }

        return $this->result(
            $this->withEstoqueDepositoFilterValue(['grupo' => $grupo, 'q' => $q, 'cols' => $columns], $estoqueFiltro),
            $columns,
            $rows,
            $summary,
            withTotals: false,
        );
    }
}
