<?php

namespace App\Support\Erp\Queries;

use App\Models\Compra;
use App\Models\ContaPagar;
use App\Models\Empresa;
use App\Models\Person;
use App\Models\PlanoConta;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Financeiro\ContaPagarCompetencia;
use App\Support\Erp\Reports\ContaPagarRelatorio;
use App\Support\Erp\Reports\ReportEmpresaScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Consulta do Relatório de Contas a Pagar.
 * Mesmos critérios de situação/valores do módulo financeiro, sem limite de linhas.
 */
class ContaPagarRelatorioQuery
{
    public function __construct(
        public string $situacao = 'todos',
        public string $fornecedorId = '',
        public string $fornecedorQ = '',
        public string $planoConta = 'todos',
        public string $competencia = '',
        public string $inclusaoDe = '',
        public string $inclusaoAte = '',
        public string $emissaoDe = '',
        public string $emissaoAte = '',
        public string $vencimentoDe = '',
        public string $vencimentoAte = '',
        public string $pagamentoDe = '',
        public string $pagamentoAte = '',
        public string $pesquisa = '',
        public string $agrupar = 'nenhum',
        public string $empresa = ReportEmpresaScope::VALUE_ATUAL,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $situacao = (string) $request->query('situacao', 'todos');
        $agrupar = (string) $request->query('agrupar', 'nenhum');
        $plano = trim((string) $request->query('plano_conta', 'todos'));
        $fornecedor = trim((string) $request->query('fornecedor', ''));
        $fornecedorQ = trim((string) $request->query('fornecedor_q', ''));
        $competenciaRaw = trim((string) $request->query('competencia', ''));
        $competencia = ContaPagarCompetencia::toDateString($competenciaRaw, strict: false) ?? '';

        if ($fornecedorQ === '' && $fornecedor !== '' && $fornecedor !== 'todos' && ! ctype_digit($fornecedor)) {
            $fornecedorQ = $fornecedor;
            $fornecedor = '';
        }

        if ($fornecedor === 'todos') {
            $fornecedor = '';
        }

        $situacaoMap = [
            'abertos' => 'a_pagar',
            'vencidos' => 'atrasadas',
            'baixados' => 'pagas',
        ];
        $situacao = $situacaoMap[$situacao] ?? $situacao;

        $vencDe = self::dateParam($request, 'venc_de', 'de');
        $vencAte = self::dateParam($request, 'venc_ate', 'ate');

        return new self(
            situacao: array_key_exists($situacao, ContaPagarRelatorio::situacaoLabels()) ? $situacao : 'todos',
            fornecedorId: ctype_digit($fornecedor) ? $fornecedor : '',
            fornecedorQ: $fornecedorQ,
            planoConta: ($plano === '' || $plano === 'todos' || $plano === 'sem' || ctype_digit($plano)) ? ($plano === '' ? 'todos' : $plano) : 'todos',
            competencia: $competencia,
            inclusaoDe: self::dateParam($request, 'inclusao_de'),
            inclusaoAte: self::dateParam($request, 'inclusao_ate'),
            emissaoDe: self::dateParam($request, 'emissao_de'),
            emissaoAte: self::dateParam($request, 'emissao_ate'),
            vencimentoDe: $vencDe,
            vencimentoAte: $vencAte,
            pagamentoDe: self::dateParam($request, 'pag_de'),
            pagamentoAte: self::dateParam($request, 'pag_ate'),
            pesquisa: trim((string) $request->query('q', '')),
            agrupar: array_key_exists($agrupar, ContaPagarRelatorio::agruparLabels()) ? $agrupar : 'nenhum',
            empresa: ReportEmpresaScope::selectedValue($request),
        );
    }

    public function builder(Request $request): Builder
    {
        $query = ContaPagar::query();
        $hoje = ErpTimezone::toLocal()->toDateString();
        $table = (new ContaPagar)->getTable();

        if (Schema::hasColumn($table, 'empresa_id')) {
            ReportEmpresaScope::applyToQueryAllowingNullForSingle($query, $request, 'empresa_id');
        }

        if ($this->fornecedorId !== '') {
            $query->where('fornecedor_id', (int) $this->fornecedorId);
        } elseif ($this->fornecedorQ !== '') {
            $term = $this->fornecedorQ;
            $query->whereHas('fornecedor', function (Builder $fornecedorQuery) use ($term): void {
                $like = '%'.$term.'%';
                $fornecedorQuery->where(function (Builder $inner) use ($like, $term): void {
                    $inner->where('nome_razao', 'like', $like)
                        ->orWhere('apelido_fantasia', 'like', $like)
                        ->orWhere('cpf_cnpj', 'like', $like);

                    if (ctype_digit($term)) {
                        $inner->orWhere('codigo', 'like', $term.'%')
                            ->orWhere('id', (int) $term);
                    }
                });
            });
        }

        $this->applyDateRange($query, 'created_at', $this->inclusaoDe, $this->inclusaoAte);
        $this->applyDateRange($query, 'emissao', $this->emissaoDe, $this->emissaoAte);
        $this->applyDateRange($query, 'vencimento', $this->vencimentoDe, $this->vencimentoAte);
        $this->applyDateRange($query, 'pago_em', $this->pagamentoDe, $this->pagamentoAte);

        match ($this->situacao) {
            'a_pagar' => $query->where('saldo', '>', 0)->whereDate('vencimento', '>=', $hoje),
            'atrasadas' => $query->where('saldo', '>', 0)->whereDate('vencimento', '<', $hoje),
            'pagas' => $query->where('saldo', '<=', 0),
            default => $query,
        };

        if (Schema::hasColumn($table, 'plano_conta_id')) {
            if ($this->planoConta === 'sem') {
                $query->whereNull('plano_conta_id');
            } elseif ($this->planoConta !== 'todos') {
                $query->where('plano_conta_id', (int) $this->planoConta);
            }
        }

        if ($this->competencia !== '' && Schema::hasColumn($table, 'competencia')) {
            $query->whereDate('competencia', $this->competencia);
        }

        if ($this->pesquisa !== '') {
            $term = $this->pesquisa;
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('numero', 'like', $term.'%')
                    ->orWhere('documento', 'like', $term.'%')
                    ->orWhere('produto', 'like', '%'.$term.'%');
            });
        }

        return $this->applyOrder($query);
    }

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     groups: list<array{key: string, label: string, rows: list<array<string, mixed>>, totals: array<string, float|int>}>,
     *     totals: array<string, float|int>
     * }
     */
    public function fetch(Request $request): array
    {
        $table = (new ContaPagar)->getTable();
        $cols = [
            'id',
            'empresa_id',
            'numero',
            'emissao',
            'vencimento',
            'pago_em',
            'produto',
            'documento',
            'fornecedor_id',
            'compra_id',
            'valor',
            'desconto',
            'juros',
            'valor_pago',
            'saldo',
            'created_at',
        ];

        if (Schema::hasColumn($table, 'multa')) {
            $cols[] = 'multa';
        }
        if (Schema::hasColumn($table, 'competencia')) {
            $cols[] = 'competencia';
        }
        if (Schema::hasColumn($table, 'plano_conta_id')) {
            $cols[] = 'plano_conta_id';
        }

        $contas = $this->builder($request)->select($cols)->get();
        $rows = $this->hydrateRows($contas);
        $groups = $this->groupRows($rows);

        return [
            'rows' => $rows,
            'groups' => $groups,
            'totals' => $this->sumRows($rows),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function filterQuery(): array
    {
        return array_filter([
            'empresa' => $this->empresa !== ReportEmpresaScope::VALUE_ATUAL ? $this->empresa : null,
            'situacao' => $this->situacao !== 'todos' ? $this->situacao : null,
            'fornecedor' => $this->fornecedorId !== '' ? $this->fornecedorId : null,
            'fornecedor_q' => $this->fornecedorQ !== '' ? $this->fornecedorQ : null,
            'plano_conta' => $this->planoConta !== 'todos' ? $this->planoConta : null,
            'competencia' => $this->competencia !== '' ? ContaPagarCompetencia::formatMesAno($this->competencia) : null,
            'inclusao_de' => $this->inclusaoDe !== '' ? $this->inclusaoDe : null,
            'inclusao_ate' => $this->inclusaoAte !== '' ? $this->inclusaoAte : null,
            'emissao_de' => $this->emissaoDe !== '' ? $this->emissaoDe : null,
            'emissao_ate' => $this->emissaoAte !== '' ? $this->emissaoAte : null,
            'venc_de' => $this->vencimentoDe !== '' ? $this->vencimentoDe : null,
            'venc_ate' => $this->vencimentoAte !== '' ? $this->vencimentoAte : null,
            'pag_de' => $this->pagamentoDe !== '' ? $this->pagamentoDe : null,
            'pag_ate' => $this->pagamentoAte !== '' ? $this->pagamentoAte : null,
            'q' => $this->pesquisa !== '' ? $this->pesquisa : null,
            'agrupar' => $this->agrupar !== 'nenhum' ? $this->agrupar : null,
        ], fn ($value): bool => filled($value));
    }

    /**
     * @return list<string>
     */
    public function summaryLines(Request $request): array
    {
        $lines = [
            ReportEmpresaScope::summaryLabel($request),
            'SITUAÇÃO: '.mb_strtoupper(ContaPagarRelatorio::situacaoLabels()[$this->situacao] ?? 'Todos', 'UTF-8'),
            'INCLUSÃO: '.$this->periodoLabel($this->inclusaoDe, $this->inclusaoAte),
            'EMISSÃO: '.$this->periodoLabel($this->emissaoDe, $this->emissaoAte),
            'VENCIMENTO: '.$this->periodoLabel($this->vencimentoDe, $this->vencimentoAte),
            'PAGAMENTO: '.$this->periodoLabel($this->pagamentoDe, $this->pagamentoAte),
            'AGRUPAMENTO: '.mb_strtoupper(ContaPagarRelatorio::agruparLabels()[$this->agrupar] ?? 'Sem agrupamento', 'UTF-8'),
        ];

        if ($this->fornecedorId !== '') {
            $nome = Person::query()->whereKey((int) $this->fornecedorId)->value('nome_razao');
            $lines[] = 'FORNECEDOR: '.mb_strtoupper((string) ($nome ?: '#'.$this->fornecedorId), 'UTF-8');
        } elseif ($this->fornecedorQ !== '') {
            $lines[] = 'FORNECEDOR: '.mb_strtoupper($this->fornecedorQ, 'UTF-8');
        }

        if ($this->planoConta === 'sem') {
            $lines[] = 'PLANO DE CONTAS: SEM PLANO';
        } elseif ($this->planoConta !== 'todos') {
            $plano = PlanoConta::query()->find((int) $this->planoConta);
            $label = $plano
                ? trim((string) $plano->codigo).' '.trim((string) $plano->descricao)
                : '#'.$this->planoConta;
            $lines[] = 'PLANO DE CONTAS: '.mb_strtoupper($label, 'UTF-8');
        }

        if ($this->competencia !== '') {
            $lines[] = 'COMPETÊNCIA: '.ContaPagarCompetencia::formatMesAno($this->competencia);
        }

        if ($this->pesquisa !== '') {
            $lines[] = 'PESQUISA: '.mb_strtoupper($this->pesquisa, 'UTF-8');
        }

        return $lines;
    }

    private function applyOrder(Builder $query): Builder
    {
        return match ($this->agrupar) {
            'fornecedor' => $query->orderBy('fornecedor_id')->orderBy('vencimento')->orderBy('id'),
            'vencimento' => $query->orderBy('vencimento')->orderBy('fornecedor_id')->orderBy('id'),
            'emissao' => $query->orderBy('emissao')->orderBy('vencimento')->orderBy('id'),
            'empresa' => $query->orderBy('empresa_id')->orderBy('vencimento')->orderBy('id'),
            'plano' => $query->orderBy('plano_conta_id')->orderBy('vencimento')->orderBy('id'),
            default => $query->orderBy('vencimento')->orderBy('id'),
        };
    }

    private function applyDateRange(Builder $query, string $column, string $de, string $ate): void
    {
        if ($de !== '') {
            $query->whereDate($column, '>=', $de);
        }

        if ($ate !== '') {
            $query->whereDate($column, '<=', $ate);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContaPagar>  $contas
     * @return list<array<string, mixed>>
     */
    private function hydrateRows($contas): array
    {
        $fornecedorIds = $contas->pluck('fornecedor_id')->filter()->unique()->values()->all();
        $empresaIds = $contas->pluck('empresa_id')->filter()->unique()->values()->all();
        $planoIds = $contas->pluck('plano_conta_id')->filter()->unique()->values()->all();
        $compraIds = $contas->pluck('compra_id')->filter()->unique()->values()->all();

        $fornecedores = $fornecedorIds === []
            ? collect()
            : Person::query()->whereIn('id', $fornecedorIds)->get(['id', 'codigo', 'nome_razao'])->keyBy('id');
        $empresas = $empresaIds === []
            ? collect()
            : Empresa::query()->whereIn('id', $empresaIds)->get(['id', 'fantasia', 'nome', 'razao_social'])->keyBy('id');
        $planos = $planoIds === []
            ? collect()
            : PlanoConta::query()->whereIn('id', $planoIds)->get(['id', 'codigo', 'descricao'])->keyBy('id');
        $compras = $compraIds === []
            ? collect()
            : Compra::query()->whereIn('id', $compraIds)->get(['id', 'numero', 'numero_nota'])->keyBy('id');

        $hoje = ErpTimezone::toLocal()->startOfDay();
        $rows = [];
        $seen = [];

        foreach ($contas as $conta) {
            $id = (int) $conta->id;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $fornecedor = $fornecedores->get($conta->fornecedor_id);
            $empresa = $empresas->get($conta->empresa_id);
            $plano = $planos->get($conta->plano_conta_id ?? null);
            $compra = $compras->get($conta->compra_id ?? null);
            $valor = round((float) $conta->valor, 2);
            $desconto = round((float) $conta->desconto, 2);
            $juros = round((float) $conta->juros, 2);
            $multa = round((float) ($conta->multa ?? 0), 2);
            $pago = round((float) $conta->valor_pago, 2);
            $saldo = round((float) $conta->saldo, 2);
            $corrigido = round($valor - $desconto + $juros + $multa, 2);
            $planoId = (int) ($conta->plano_conta_id ?? 0);

            $rows[] = [
                'id' => $id,
                'numero' => ContaPagarRelatorio::formatNumero($conta->numero),
                'inclusao' => ContaPagarRelatorio::formatDate($conta->created_at),
                'emissao' => ContaPagarRelatorio::formatDate($conta->emissao),
                'emissao_iso' => $conta->emissao ? $conta->emissao->format('Y-m-d') : '',
                'vencimento' => ContaPagarRelatorio::formatDate($conta->vencimento),
                'vencimento_iso' => $conta->vencimento ? $conta->vencimento->format('Y-m-d') : '',
                'pagamento' => ContaPagarRelatorio::formatDate($conta->pago_em),
                'empresa' => ReportEmpresaScope::labelEmpresa($empresa),
                'empresa_id' => (int) ($conta->empresa_id ?? 0),
                'fornecedor' => mb_strtoupper((string) ($fornecedor?->nome_razao ?? ''), 'UTF-8'),
                'fornecedor_id' => (int) ($conta->fornecedor_id ?? 0),
                'documento' => (string) ($conta->documento ?? ''),
                'historico' => mb_strtoupper((string) ($conta->produto ?? ''), 'UTF-8'),
                'num_compra' => ContaPagarRelatorio::formatNumero($compra?->numero),
                'nota_fiscal' => (string) ($compra?->numero_nota ?? ''),
                'competencia' => ContaPagarCompetencia::formatMesAno($conta->competencia ?? null),
                'plano_contas' => $plano
                    ? trim((string) $plano->codigo).' '.mb_strtoupper((string) $plano->descricao, 'UTF-8')
                    : '—',
                'plano_conta_id' => $planoId,
                'valor' => $valor,
                'desconto' => $desconto,
                'juros' => $juros,
                'multa' => $multa,
                'valor_pago' => $pago,
                'saldo' => $saldo,
                'valor_corrigido' => $corrigido,
                'situacao' => ContaPagarRelatorio::situacaoFromValores($saldo, $conta->vencimento, $hoje),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{key: string, label: string, rows: list<array<string, mixed>>, totals: array<string, float|int>}>
     */
    private function groupRows(array $rows): array
    {
        if ($this->agrupar === 'nenhum') {
            return [[
                'key' => 'todos',
                'label' => '',
                'rows' => $rows,
                'totals' => $this->sumRows($rows),
            ]];
        }

        $groups = [];
        foreach ($rows as $row) {
            [$key, $label] = match ($this->agrupar) {
                'fornecedor' => [
                    'f'.(int) $row['fornecedor_id'],
                    $row['fornecedor'] !== '' ? $row['fornecedor'] : 'SEM FORNECEDOR',
                ],
                'vencimento' => [
                    (string) ($row['vencimento_iso'] ?: 'sem-data'),
                    $row['vencimento'] !== '' ? $row['vencimento'] : 'SEM VENCIMENTO',
                ],
                'emissao' => [
                    (string) ($row['emissao_iso'] ?: 'sem-data'),
                    $row['emissao'] !== '' ? $row['emissao'] : 'SEM EMISSÃO',
                ],
                'empresa' => [
                    'e'.(int) $row['empresa_id'],
                    mb_strtoupper((string) $row['empresa'], 'UTF-8'),
                ],
                'plano' => [
                    'p'.(int) $row['plano_conta_id'],
                    ((int) $row['plano_conta_id'] > 0 && $row['plano_contas'] !== '—')
                        ? mb_strtoupper((string) $row['plano_contas'], 'UTF-8')
                        : 'SEM PLANO',
                ],
                default => ['todos', ''],
            };

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'rows' => [],
                    'totals' => $this->emptyTotals(),
                ];
            }

            $groups[$key]['rows'][] = $row;
        }

        foreach ($groups as $key => $group) {
            $groups[$key]['totals'] = $this->sumRows($group['rows']);
        }

        return array_values($groups);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    public function sumRows(array $rows): array
    {
        $totals = $this->emptyTotals();
        $totals['qtd'] = count($rows);

        foreach ($rows as $row) {
            $totals['valor'] += (float) $row['valor'];
            $totals['pago'] += (float) $row['valor_pago'];
            $totals['saldo'] += (float) $row['saldo'];
            $totals['juros'] += (float) $row['juros'];
            $totals['multa'] += (float) $row['multa'];
            $totals['valor_corrigido'] += (float) $row['valor_corrigido'];
        }

        foreach (['valor', 'pago', 'saldo', 'juros', 'multa', 'valor_corrigido'] as $key) {
            $totals[$key] = round((float) $totals[$key], 2);
        }

        return $totals;
    }

    /**
     * @return array<string, float|int>
     */
    public function emptyTotals(): array
    {
        return [
            'qtd' => 0,
            'valor' => 0.0,
            'pago' => 0.0,
            'saldo' => 0.0,
            'juros' => 0.0,
            'multa' => 0.0,
            'valor_corrigido' => 0.0,
        ];
    }

    private function periodoLabel(string $de, string $ate): string
    {
        if ($de === '' && $ate === '') {
            return 'TODOS';
        }

        $deLabel = $de !== '' ? ContaPagarRelatorio::formatDate($de) : '…';
        $ateLabel = $ate !== '' ? ContaPagarRelatorio::formatDate($ate) : '…';

        return $deLabel.' A '.$ateLabel;
    }

    private static function dateParam(Request $request, string $key, ?string $fallback = null): string
    {
        $raw = trim((string) $request->query($key, ''));
        if ($raw === '' && $fallback !== null) {
            $raw = trim((string) $request->query($fallback, ''));
        }

        if ($raw === '') {
            return '';
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return $raw;
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $raw, $m) === 1) {
            return $m[3].'-'.$m[2].'-'.$m[1];
        }

        return '';
    }
}
