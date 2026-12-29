<?php

namespace App\Support\Erp\Reports\Tabular\Definitions;

use App\Models\Product;
use App\Support\Erp\Reports\Tabular\AbstractTabularReport;
use App\Support\Erp\Reports\Tabular\Concerns\FiltersEstoqueDeposito;
use App\Support\Erp\Reports\Tabular\Concerns\ResolvesValidadeSituacao;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ValidadeProdutosReport extends AbstractTabularReport
{
    use FiltersEstoqueDeposito;
    use ResolvesValidadeSituacao;

    public function slug(): string
    {
        return 'validade-produtos';
    }

    public function title(): string
    {
        return 'LISTAGEM — VALIDADE DE PRODUTOS';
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
            'validade' => 'VALIDADE',
            'dias' => 'DIAS',
            'situacao' => 'SITUAÇÃO',
        ];
    }

    public function defaultColumns(): array
    {
        return array_keys($this->columns());
    }

    public function numericColumns(): array
    {
        return ['estoque', 'dias'];
    }

    public function filterFields(): array
    {
        return $this->withColumnsField([
            ...$this->estoqueDepositoFilterFields(),
            ['key' => 'grupo', 'label' => 'Grupo', 'type' => 'text'],
            ['key' => 'q', 'label' => 'Pesquisa', 'type' => 'text'],
            [
                'key' => 'situacao',
                'label' => 'Situação',
                'type' => 'select',
                'options' => static::situacaoOptions(),
            ],
            ['key' => 'dias_alerta', 'label' => 'Dias alerta', 'type' => 'text'],
        ]);
    }

    public function build(Request $request): array
    {
        $columns = $this->resolveColumns($request->query('cols'));
        $grupo = trim((string) $request->query('grupo', ''));
        $q = trim((string) $request->query('q', ''));
        $situacaoFiltro = (string) $request->query('situacao', 'todos');
        $diasAlerta = static::parseDiasAlerta($request->query('dias_alerta'), 30);
        $estoqueFiltro = $this->resolveEstoqueDepositoFiltro($request);

        if (! array_key_exists($situacaoFiltro, static::situacaoOptions())) {
            $situacaoFiltro = 'todos';
        }

        $productsTable = (new Product)->getTable();

        $query = Product::query()
            ->where($productsTable.'.ativo', true)
            ->whereNotNull($productsTable.'.validade')
            ->when($grupo !== '', fn ($query) => $query->where($productsTable.'.grupo', 'like', '%'.$grupo.'%'))
            ->when($q !== '', function ($query) use ($q, $productsTable): void {
                $like = '%'.$q.'%';
                $query->where(function ($inner) use ($like, $productsTable): void {
                    $inner->where($productsTable.'.codigo', 'like', $like)
                        ->orWhere($productsTable.'.descricao', 'like', $like)
                        ->orWhere($productsTable.'.codigo_barras', 'like', $like);
                });
            });

        if ($estoqueFiltro === '') {
            $estoqueExpr = static::sqlTable($productsTable).'.estoque';
        } else {
            $this->applyEstoqueDepositoJoin($query, $productsTable, $estoqueFiltro);
            $estoqueExpr = $this->estoqueDepositoQuantidadeSql($productsTable, $estoqueFiltro);
        }

        $products = $query
            ->select([
                "{$productsTable}.id",
                "{$productsTable}.codigo",
                "{$productsTable}.descricao",
                "{$productsTable}.grupo",
                "{$productsTable}.unidade",
                "{$productsTable}.validade",
                "{$productsTable}.codigo_barras",
                DB::raw('('.$estoqueExpr.') as estoque_atual'),
            ])
            ->orderBy($productsTable.'.validade')
            ->limit(5000)
            ->get();

        $rows = [];

        foreach ($products as $product) {
            $dias = $product->validadeDiasRestantes();
            $situacao = static::situacaoFromDias($dias, $diasAlerta);

            if ($situacaoFiltro !== 'todos' && $situacao !== $situacaoFiltro) {
                continue;
            }

            $rows[] = [
                'codigo' => (string) ($product->codigo ?? ''),
                'descricao' => (string) ($product->descricao ?? ''),
                'grupo' => (string) ($product->grupo ?? ''),
                'unidade' => mb_strtoupper((string) ($product->unidade ?: 'UN'), 'UTF-8'),
                'estoque' => static::formatQuantity((float) ($product->estoque_atual ?? 0)),
                'validade' => static::formatDate($product->validade),
                'dias' => $dias === null ? '' : (string) $dias,
                'situacao' => static::situacaoLabel($situacao),
            ];
        }

        $summary = [
            'PRODUTOS COM VALIDADE INFORMADA',
            'ALERTA: '.$diasAlerta.' DIA(S)',
        ];

        $estoqueResumo = $this->estoqueDepositoSummaryLine($estoqueFiltro);
        if ($estoqueResumo !== null) {
            $summary[] = $estoqueResumo;
        }

        if ($situacaoFiltro !== 'todos') {
            $summary[] = 'SITUAÇÃO: '.mb_strtoupper(static::situacaoOptions()[$situacaoFiltro], 'UTF-8');
        }

        if ($grupo !== '') {
            $summary[] = 'GRUPO: '.mb_strtoupper($grupo, 'UTF-8');
        }

        return $this->result(
            $this->withEstoqueDepositoFilterValue([
                'grupo' => $grupo,
                'q' => $q,
                'situacao' => $situacaoFiltro,
                'dias_alerta' => (string) $diasAlerta,
                'cols' => $columns,
            ], $estoqueFiltro),
            $columns,
            $rows,
            $summary,
            withTotals: false,
        );
    }
}
