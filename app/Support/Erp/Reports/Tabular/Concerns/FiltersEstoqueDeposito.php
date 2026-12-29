<?php

namespace App\Support\Erp\Reports\Tabular\Concerns;

use App\Models\Estoque;
use App\Models\ProductEstoqueSaldo;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpSchema;
use App\Support\Erp\ProductEstoqueSaldoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Filtro Estoque/Depósito dos relatórios de produto.
 * Só aparece com mais de um estoque ativo da empresa logada.
 */
trait FiltersEstoqueDeposito
{
    private const ESTOQUE_DEPOSITO_ALIAS = 'erp_rpt_est';

    /** @var array{empresa_id: int, estoques: list<array{id: int, label: string}>, ids: list<int>, principal_id: int|null}|null */
    private ?array $estoqueDepositoMemo = null;

    /**
     * @return list<array{key: string, label: string, type: string, options?: array<string, string>, value?: string}>
     */
    protected function estoqueDepositoFilterFields(): array
    {
        if (! $this->deveExibirFiltroEstoqueDeposito()) {
            return [];
        }

        $options = ['todos' => 'Todos'];
        foreach ($this->estoquesAtivosEmpresa() as $estoque) {
            $options[(string) $estoque['id']] = $estoque['label'];
        }

        return [[
            'key' => 'estoque',
            'label' => 'Estoque/Depósito',
            'type' => 'select',
            'options' => $options,
            'value' => 'todos',
        ]];
    }

    protected function deveExibirFiltroEstoqueDeposito(): bool
    {
        return count($this->estoquesAtivosEmpresa()) > 1;
    }

    /**
     * '' = filtro oculto (estoque único: manter consulta atual).
     * 'todos' ou id do depósito da empresa logada.
     */
    protected function resolveEstoqueDepositoFiltro(Request $request): string
    {
        if (! $this->deveExibirFiltroEstoqueDeposito()) {
            return '';
        }

        $raw = trim((string) $request->query('estoque', 'todos'));
        if ($raw === '' || $raw === 'todos') {
            return 'todos';
        }

        $id = (int) $raw;
        foreach ($this->estoquesAtivosEmpresa() as $estoque) {
            if ($estoque['id'] === $id) {
                return (string) $id;
            }
        }

        return 'todos';
    }

    protected function estoqueDepositoSummaryLine(string $filtro): ?string
    {
        if ($filtro === '') {
            return null;
        }

        if ($filtro === 'todos') {
            return 'ESTOQUE/DEPÓSITO: TODOS';
        }

        $id = (int) $filtro;
        foreach ($this->estoquesAtivosEmpresa() as $estoque) {
            if ($estoque['id'] === $id) {
                return 'ESTOQUE/DEPÓSITO: '.mb_strtoupper($estoque['label'], 'UTF-8');
            }
        }

        return 'ESTOQUE/DEPÓSITO: TODOS';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function withEstoqueDepositoFilterValue(array $filters, string $filtro): array
    {
        if ($filtro !== '') {
            $filters['estoque'] = $filtro;
        }

        return $filters;
    }

    protected function applyEstoqueDepositoJoin(Builder $query, string $productsTable, string $filtro): void
    {
        if ($filtro === '' || ! $this->saldosDisponiveis()) {
            return;
        }

        $ids = $this->estoqueDepositoMemo()['ids'];
        if ($ids === []) {
            return;
        }

        $selectedId = $filtro === 'todos' ? 0 : (int) $filtro;
        $in = implode(',', $ids);
        $saldosTable = (new ProductEstoqueSaldo)->getTable();

        $query->leftJoinSub(
            DB::table($saldosTable)
                ->selectRaw(
                    'product_id, '
                    .'SUM(CASE WHEN estoque_id = ? THEN quantidade ELSE NULL END) as saldo_loja, '
                    .'SUM(CASE WHEN estoque_id IN ('.$in.') THEN quantidade ELSE 0 END) as soma_empresa, '
                    .'COALESCE(SUM(quantidade), 0) as soma_depositos',
                    [$selectedId]
                )
                ->groupBy('product_id'),
            self::ESTOQUE_DEPOSITO_ALIAS,
            function ($join) use ($productsTable): void {
                $join->on(self::ESTOQUE_DEPOSITO_ALIAS.'.product_id', '=', $productsTable.'.id');
            }
        );
    }

    protected function estoqueDepositoQuantidadeSql(string $productsTable, string $filtro): string
    {
        $productsSql = $this->sqlPrefixedTable($productsTable);

        if ($filtro === '' || ! $this->saldosDisponiveis()) {
            return $productsSql.'.estoque';
        }

        $aliasSql = $this->sqlPrefixedTable(self::ESTOQUE_DEPOSITO_ALIAS);
        $somaDepositos = 'COALESCE('.$aliasSql.'.soma_depositos, 0)';
        $naoDistribuido = '(CASE WHEN '.$productsSql.'.estoque > '.$somaDepositos
            .' THEN '.$productsSql.'.estoque - '.$somaDepositos.' ELSE 0 END)';

        if ($filtro === 'todos') {
            return '(CASE
  WHEN '.$somaDepositos.' > 0 THEN COALESCE('.$aliasSql.'.soma_empresa, 0) + '.$naoDistribuido.'
  ELSE '.$productsSql.'.estoque
END)';
        }

        $estoqueId = (int) $filtro;
        $principalId = (int) ($this->estoqueDepositoMemo()['principal_id'] ?? 0);
        $saldoLoja = $aliasSql.'.saldo_loja';
        $acrescimoPrincipal = $estoqueId > 0 && $estoqueId === $principalId
            ? ' + '.$naoDistribuido
            : '';
        $fallbackSemSaldo = $estoqueId > 0 && $estoqueId === $principalId
            ? $productsSql.'.estoque'
            : '0';

        return '(CASE
  WHEN '.$saldoLoja.' IS NOT NULL THEN '.$saldoLoja.$acrescimoPrincipal.'
  WHEN '.$somaDepositos.' > 0 THEN 0
  ELSE '.$fallbackSemSaldo.'
END)';
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    protected function estoquesAtivosEmpresa(): array
    {
        return $this->estoqueDepositoMemo()['estoques'];
    }

    /**
     * @return array{empresa_id: int, estoques: list<array{id: int, label: string}>, ids: list<int>, principal_id: int|null}
     */
    private function estoqueDepositoMemo(): array
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        if ($this->estoqueDepositoMemo !== null && $this->estoqueDepositoMemo['empresa_id'] === $empresaId) {
            return $this->estoqueDepositoMemo;
        }

        $estoques = [];
        $ids = [];

        if ($empresaId > 0 && ErpSchema::hasTable('estoques')) {
            Estoque::query()
                ->where('empresa_id', $empresaId)
                ->where('ativo', true)
                ->orderByRaw('CAST(codigo AS UNSIGNED)')
                ->orderBy('codigo')
                ->get(['id', 'codigo', 'nome'])
                ->each(function (Estoque $estoque) use (&$estoques, &$ids): void {
                    $id = (int) $estoque->id;
                    $ids[] = $id;
                    $estoques[] = [
                        'id' => $id,
                        'label' => $estoque->label(),
                    ];
                });
        }

        $principalId = $ids[0] ?? null;
        if ($empresaId > 0) {
            $fromService = app(ProductEstoqueSaldoService::class)->estoqueIdParaEmpresa($empresaId);
            if ($fromService !== null) {
                $principalId = $fromService;
            }
        }

        return $this->estoqueDepositoMemo = [
            'empresa_id' => $empresaId,
            'estoques' => $estoques,
            'ids' => $ids,
            'principal_id' => $principalId,
        ];
    }

    private function saldosDisponiveis(): bool
    {
        return ErpSchema::hasTable((new ProductEstoqueSaldo)->getTable());
    }

    private function sqlPrefixedTable(string $table): string
    {
        return DB::getTablePrefix().$table;
    }
}
