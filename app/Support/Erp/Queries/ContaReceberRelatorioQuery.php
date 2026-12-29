<?php

namespace App\Support\Erp\Queries;

use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\ForcaVendasOrder;
use App\Models\OrdemServico;
use App\Models\PdvVenda;
use App\Models\Person;
use App\Models\PlanoConta;
use App\Models\Venda;
use App\Models\Vendedor;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Reports\ContaReceberRelatorio;
use App\Support\Erp\Reports\ReportEmpresaScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Consulta do Relatório de Contas a Receber.
 * Mesmos critérios de situação/forma/valores do módulo financeiro, sem limite de linhas.
 */
class ContaReceberRelatorioQuery
{
    public function __construct(
        public string $situacao = 'todos',
        public string $forma = 'todos',
        public string $clienteId = '',
        public string $clienteQ = '',
        public string $vendedor = 'todos',
        public string $planoConta = 'todos',
        public string $emissaoDe = '',
        public string $emissaoAte = '',
        public string $vencimentoDe = '',
        public string $vencimentoAte = '',
        public string $recebimentoDe = '',
        public string $recebimentoAte = '',
        public string $pesquisa = '',
        public string $agrupar = 'nenhum',
        public string $empresa = ReportEmpresaScope::VALUE_ATUAL,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $situacao = (string) $request->query('situacao', 'todos');
        $forma = (string) $request->query('forma', 'todos');
        $agrupar = (string) $request->query('agrupar', 'nenhum');
        $vendedor = trim((string) $request->query('vendedor', 'todos'));
        $plano = trim((string) $request->query('plano_conta', 'todos'));
        $cliente = trim((string) $request->query('cliente', ''));
        $clienteQ = trim((string) $request->query('cliente_q', ''));

        if ($clienteQ === '' && $cliente !== '' && $cliente !== 'todos' && ! ctype_digit($cliente)) {
            $clienteQ = $cliente;
            $cliente = '';
        }

        if ($cliente === 'todos') {
            $cliente = '';
        }

        $vencDe = self::dateParam($request, 'venc_de', 'de');
        $vencAte = self::dateParam($request, 'venc_ate', 'ate');

        return new self(
            situacao: array_key_exists($situacao, ContaReceberRelatorio::situacaoLabels()) ? $situacao : 'todos',
            forma: ($forma === 'todos' || array_key_exists($forma, ContaReceber::formaLabels())) ? $forma : 'todos',
            clienteId: ctype_digit($cliente) ? $cliente : '',
            clienteQ: $clienteQ,
            vendedor: ($vendedor === '' || $vendedor === 'todos' || ctype_digit($vendedor)) ? ($vendedor === '' ? 'todos' : $vendedor) : 'todos',
            planoConta: ($plano === '' || $plano === 'todos' || $plano === 'sem' || ctype_digit($plano)) ? ($plano === '' ? 'todos' : $plano) : 'todos',
            emissaoDe: self::dateParam($request, 'emissao_de'),
            emissaoAte: self::dateParam($request, 'emissao_ate'),
            vencimentoDe: $vencDe,
            vencimentoAte: $vencAte,
            recebimentoDe: self::dateParam($request, 'receb_de'),
            recebimentoAte: self::dateParam($request, 'receb_ate'),
            pesquisa: trim((string) $request->query('q', '')),
            agrupar: array_key_exists($agrupar, ContaReceberRelatorio::agruparLabels()) ? $agrupar : 'nenhum',
            empresa: ReportEmpresaScope::selectedValue($request),
        );
    }

    public function builder(Request $request): Builder
    {
        $query = ContaReceber::query();
        $hoje = ErpTimezone::toLocal()->toDateString();

        if (Schema::hasColumn((new ContaReceber)->getTable(), 'empresa_id')) {
            ReportEmpresaScope::applyToQueryAllowingNullForSingle($query, $request, 'empresa_id');
        }

        if ($this->clienteId !== '') {
            $query->where('cliente_id', (int) $this->clienteId);
        } elseif ($this->clienteQ !== '') {
            $term = $this->clienteQ;
            $query->whereHas('cliente', function (Builder $clienteQuery) use ($term): void {
                $like = '%'.$term.'%';
                $clienteQuery->where(function (Builder $inner) use ($like, $term): void {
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

        $this->applyDateRange($query, 'emissao', $this->emissaoDe, $this->emissaoAte);
        $this->applyDateRange($query, 'vencimento', $this->vencimentoDe, $this->vencimentoAte);
        $this->applyDateRange($query, 'recebido_em', $this->recebimentoDe, $this->recebimentoAte);

        match ($this->situacao) {
            'a_receber' => $query->where('saldo', '>', 0)->whereDate('vencimento', '>=', $hoje),
            'atrasadas' => $query->where('saldo', '>', 0)->whereDate('vencimento', '<', $hoje),
            'recebidas' => $query->where('saldo', '<=', 0),
            default => $query,
        };

        if ($this->forma !== 'todos') {
            $query->where('forma', $this->forma);
        }

        if ($this->planoConta === 'sem') {
            $query->whereNull('plano_conta_id');
        } elseif ($this->planoConta !== 'todos') {
            $query->where('plano_conta_id', (int) $this->planoConta);
        }

        if ($this->vendedor !== 'todos') {
            $this->applyVendedorFilter($query, (int) $this->vendedor);
        }

        if ($this->pesquisa !== '') {
            $term = $this->pesquisa;
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('numero', 'like', $term.'%')
                    ->orWhere('documento', 'like', $term.'%')
                    ->orWhere('historico', 'like', '%'.$term.'%');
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
        $contas = $this->builder($request)
            ->select([
                'id',
                'empresa_id',
                'numero',
                'emissao',
                'vencimento',
                'recebido_em',
                'historico',
                'documento',
                'pdv_venda_id',
                'cliente_id',
                'valor',
                'desconto',
                'juros',
                'multa',
                'valor_recebido',
                'saldo',
                'forma',
                'plano_conta_id',
            ])
            ->get();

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
            'forma' => $this->forma !== 'todos' ? $this->forma : null,
            'cliente' => $this->clienteId !== '' ? $this->clienteId : null,
            'cliente_q' => $this->clienteQ !== '' ? $this->clienteQ : null,
            'vendedor' => $this->vendedor !== 'todos' ? $this->vendedor : null,
            'plano_conta' => $this->planoConta !== 'todos' ? $this->planoConta : null,
            'emissao_de' => $this->emissaoDe !== '' ? $this->emissaoDe : null,
            'emissao_ate' => $this->emissaoAte !== '' ? $this->emissaoAte : null,
            'venc_de' => $this->vencimentoDe !== '' ? $this->vencimentoDe : null,
            'venc_ate' => $this->vencimentoAte !== '' ? $this->vencimentoAte : null,
            'receb_de' => $this->recebimentoDe !== '' ? $this->recebimentoDe : null,
            'receb_ate' => $this->recebimentoAte !== '' ? $this->recebimentoAte : null,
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
            'SITUAÇÃO: '.mb_strtoupper(ContaReceberRelatorio::situacaoLabels()[$this->situacao] ?? 'Todos', 'UTF-8'),
            'FORMA: '.mb_strtoupper(
                $this->forma === 'todos'
                    ? 'Todos'
                    : (ContaReceber::formaLabels()[$this->forma] ?? $this->forma),
                'UTF-8'
            ),
            'EMISSÃO: '.$this->periodoLabel($this->emissaoDe, $this->emissaoAte),
            'VENCIMENTO: '.$this->periodoLabel($this->vencimentoDe, $this->vencimentoAte),
            'RECEBIMENTO: '.$this->periodoLabel($this->recebimentoDe, $this->recebimentoAte),
            'AGRUPAMENTO: '.mb_strtoupper(ContaReceberRelatorio::agruparLabels()[$this->agrupar] ?? 'Sem agrupamento', 'UTF-8'),
        ];

        if ($this->clienteId !== '') {
            $nome = Person::query()->whereKey((int) $this->clienteId)->value('nome_razao');
            $lines[] = 'CLIENTE: '.mb_strtoupper((string) ($nome ?: '#'.$this->clienteId), 'UTF-8');
        } elseif ($this->clienteQ !== '') {
            $lines[] = 'CLIENTE: '.mb_strtoupper($this->clienteQ, 'UTF-8');
        }

        if ($this->vendedor !== 'todos') {
            $nome = Vendedor::query()->whereKey((int) $this->vendedor)->value('nome');
            $lines[] = 'VENDEDOR: '.mb_strtoupper((string) ($nome ?: '#'.$this->vendedor), 'UTF-8');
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

        if ($this->pesquisa !== '') {
            $lines[] = 'PESQUISA: '.mb_strtoupper($this->pesquisa, 'UTF-8');
        }

        return $lines;
    }

    private function applyOrder(Builder $query): Builder
    {
        return match ($this->agrupar) {
            'cliente' => $query->orderBy('cliente_id')->orderBy('vencimento')->orderBy('id'),
            'vencimento' => $query->orderBy('vencimento')->orderBy('cliente_id')->orderBy('id'),
            'empresa' => $query->orderBy('empresa_id')->orderBy('vencimento')->orderBy('id'),
            'forma' => $query->orderBy('forma')->orderBy('vencimento')->orderBy('id'),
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

    private function applyVendedorFilter(Builder $query, int $vendedorId): void
    {
        if ($vendedorId <= 0) {
            $query->whereRaw('1 = 0');

            return;
        }

        $pdvIds = PdvVenda::query()
            ->where(function (Builder $inner) use ($vendedorId): void {
                $inner->where('vendedor_id', $vendedorId)
                    ->orWhereIn('venda_id', Venda::query()->where('vendedor_id', $vendedorId)->select('id'));
            })
            ->pluck('id')
            ->all();

        $fvIds = ForcaVendasOrder::query()
            ->where('vendedor_id', $vendedorId)
            ->pluck('id')
            ->all();

        $osNumeros = OrdemServico::query()
            ->where('atendente_id', $vendedorId)
            ->pluck('numero')
            ->all();

        $query->where(function (Builder $inner) use ($pdvIds, $fvIds, $osNumeros): void {
            $matched = false;

            if ($pdvIds !== []) {
                $inner->whereIn('pdv_venda_id', $pdvIds);
                $matched = true;
            }

            foreach ($fvIds as $fvId) {
                $base = 'FV-'.$fvId;
                $method = $matched ? 'orWhere' : 'where';
                $inner->{$method}(function (Builder $doc) use ($base): void {
                    $doc->where('documento', $base)->orWhere('documento', 'like', $base.'/%');
                });
                $matched = true;
            }

            foreach ($osNumeros as $numero) {
                $digits = preg_replace('/\D/', '', (string) $numero) ?? '';
                if ($digits === '') {
                    continue;
                }
                $base = 'OS-'.$digits;
                $method = $matched ? 'orWhere' : 'where';
                $inner->{$method}(function (Builder $doc) use ($base): void {
                    $doc->where('documento', $base)->orWhere('documento', 'like', $base.'-%');
                });
                $matched = true;
            }

            if (! $matched) {
                $inner->whereRaw('1 = 0');
            }
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContaReceber>  $contas
     * @return list<array<string, mixed>>
     */
    private function hydrateRows($contas): array
    {
        $clienteIds = $contas->pluck('cliente_id')->filter()->unique()->values()->all();
        $empresaIds = $contas->pluck('empresa_id')->filter()->unique()->values()->all();
        $planoIds = $contas->pluck('plano_conta_id')->filter()->unique()->values()->all();

        $clientes = $clienteIds === []
            ? collect()
            : Person::query()->whereIn('id', $clienteIds)->get(['id', 'codigo', 'nome_razao'])->keyBy('id');
        $empresas = $empresaIds === []
            ? collect()
            : Empresa::query()->whereIn('id', $empresaIds)->get(['id', 'fantasia', 'nome', 'razao_social'])->keyBy('id');
        $planos = $planoIds === []
            ? collect()
            : PlanoConta::query()->whereIn('id', $planoIds)->get(['id', 'codigo', 'descricao'])->keyBy('id');

        $vendedores = $this->vendedorMap($contas);
        $hoje = ErpTimezone::toLocal()->startOfDay();
        $rows = [];
        $seen = [];

        foreach ($contas as $conta) {
            $id = (int) $conta->id;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $cliente = $clientes->get($conta->cliente_id);
            $empresa = $empresas->get($conta->empresa_id);
            $plano = $planos->get($conta->plano_conta_id);
            $valor = round((float) $conta->valor, 2);
            $desconto = round((float) $conta->desconto, 2);
            $juros = round((float) $conta->juros, 2);
            $multa = round((float) $conta->multa, 2);
            $recebido = round((float) $conta->valor_recebido, 2);
            $saldo = round((float) $conta->saldo, 2);
            $corrigido = round($valor - $desconto + $juros + $multa, 2);

            $rows[] = [
                'id' => $id,
                'numero' => ContaReceberRelatorio::formatNumero($conta->numero),
                'emissao' => ContaReceberRelatorio::formatDate($conta->emissao),
                'vencimento' => ContaReceberRelatorio::formatDate($conta->vencimento),
                'vencimento_iso' => $conta->vencimento ? $conta->vencimento->format('Y-m-d') : '',
                'recebimento' => ContaReceberRelatorio::formatDate($conta->recebido_em),
                'empresa' => ReportEmpresaScope::labelEmpresa($empresa),
                'empresa_id' => (int) ($conta->empresa_id ?? 0),
                'cliente' => mb_strtoupper((string) ($cliente?->nome_razao ?? ''), 'UTF-8'),
                'cliente_id' => (int) ($conta->cliente_id ?? 0),
                'documento' => (string) ($conta->documento ?? ''),
                'historico' => mb_strtoupper((string) ($conta->historico ?? ''), 'UTF-8'),
                'forma' => ContaReceber::formaLabels()[(string) $conta->forma] ?? mb_strtoupper((string) $conta->forma, 'UTF-8'),
                'forma_key' => (string) $conta->forma,
                'vendedor' => $vendedores[$id] ?? '—',
                'plano_contas' => $plano
                    ? trim((string) $plano->codigo).' '.mb_strtoupper((string) $plano->descricao, 'UTF-8')
                    : '—',
                'valor' => $valor,
                'desconto' => $desconto,
                'juros' => $juros,
                'multa' => $multa,
                'valor_recebido' => $recebido,
                'saldo' => $saldo,
                'valor_corrigido' => $corrigido,
                'situacao' => ContaReceberRelatorio::situacaoFromValores($saldo, $conta->vencimento, $hoje),
            ];
        }

        return $rows;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContaReceber>  $contas
     * @return array<int, string>
     */
    private function vendedorMap($contas): array
    {
        $map = [];
        $pdvIds = $contas->pluck('pdv_venda_id')->filter()->unique()->values()->all();
        $pdvs = $pdvIds === []
            ? collect()
            : PdvVenda::query()->whereIn('id', $pdvIds)->get(['id', 'vendedor_id', 'vendedor_nome', 'venda_id'])->keyBy('id');

        $vendaIds = $pdvs->pluck('venda_id')->filter()->unique()->values()->all();
        $vendas = $vendaIds === []
            ? collect()
            : Venda::query()->whereIn('id', $vendaIds)->get(['id', 'vendedor_id', 'vendedor_nome'])->keyBy('id');

        $vendedorIds = $pdvs->pluck('vendedor_id')->merge($vendas->pluck('vendedor_id'))->filter()->unique()->values()->all();

        $fvIds = [];
        $osDigits = [];
        foreach ($contas as $conta) {
            $documento = trim((string) ($conta->documento ?? ''));
            if (preg_match('/^FV-(\d+)/', $documento, $m) === 1) {
                $fvIds[] = (int) $m[1];
            } elseif (preg_match('/^OS-(\d+)/', $documento, $m) === 1) {
                $osDigits[] = $m[1];
            }
        }

        $fvIds = array_values(array_unique($fvIds));
        $osDigits = array_values(array_unique($osDigits));

        $orders = $fvIds === []
            ? collect()
            : ForcaVendasOrder::query()->whereIn('id', $fvIds)->get(['id', 'vendedor_id'])->keyBy('id');
        $vendedorIds = array_values(array_unique(array_merge(
            $vendedorIds,
            $orders->pluck('vendedor_id')->filter()->all(),
        )));

        $ordens = collect();
        if ($osDigits !== []) {
            $ordens = OrdemServico::query()
                ->where(function (Builder $inner) use ($osDigits): void {
                    foreach ($osDigits as $digits) {
                        $inner->orWhere('numero', $digits)
                            ->orWhere('numero', 'OS-'.$digits);
                    }
                })
                ->get(['id', 'numero', 'atendente_id']);
            $vendedorIds = array_values(array_unique(array_merge(
                $vendedorIds,
                $ordens->pluck('atendente_id')->filter()->all(),
            )));
        }

        $nomes = $vendedorIds === []
            ? collect()
            : Vendedor::query()->whereIn('id', $vendedorIds)->pluck('nome', 'id');

        $osPorDigito = [];
        foreach ($ordens as $os) {
            $digits = preg_replace('/\D/', '', (string) $os->numero) ?? '';
            if ($digits !== '') {
                $osPorDigito[$digits] = (int) ($os->atendente_id ?? 0);
            }
        }

        foreach ($contas as $conta) {
            $nome = '';
            $pdv = $conta->pdv_venda_id ? $pdvs->get($conta->pdv_venda_id) : null;
            if ($pdv) {
                $nome = trim((string) ($nomes[$pdv->vendedor_id] ?? $pdv->vendedor_nome ?? ''));
                if ($nome === '' && $pdv->venda_id) {
                    $venda = $vendas->get($pdv->venda_id);
                    $nome = trim((string) ($nomes[$venda?->vendedor_id] ?? $venda?->vendedor_nome ?? ''));
                }
            }

            $documento = trim((string) ($conta->documento ?? ''));
            if ($nome === '' && preg_match('/^FV-(\d+)/', $documento, $m) === 1) {
                $order = $orders->get((int) $m[1]);
                $nome = trim((string) ($nomes[$order?->vendedor_id] ?? ''));
            }
            if ($nome === '' && preg_match('/^OS-(\d+)/', $documento, $m) === 1) {
                $atendenteId = $osPorDigito[$m[1]] ?? 0;
                $nome = trim((string) ($nomes[$atendenteId] ?? ''));
            }

            $map[(int) $conta->id] = $nome !== '' ? mb_strtoupper($nome, 'UTF-8') : '—';
        }

        return $map;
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
                'cliente' => [
                    'c'.(int) $row['cliente_id'],
                    $row['cliente'] !== '' ? $row['cliente'] : 'SEM CLIENTE',
                ],
                'vencimento' => [
                    (string) ($row['vencimento_iso'] ?: 'sem-data'),
                    $row['vencimento'] !== '' ? $row['vencimento'] : 'SEM VENCIMENTO',
                ],
                'empresa' => [
                    'e'.(int) $row['empresa_id'],
                    mb_strtoupper((string) $row['empresa'], 'UTF-8'),
                ],
                'forma' => [
                    (string) $row['forma_key'],
                    mb_strtoupper((string) $row['forma'], 'UTF-8'),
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
            $totals['recebido'] += (float) $row['valor_recebido'];
            $totals['saldo'] += (float) $row['saldo'];
            $totals['juros'] += (float) $row['juros'];
            $totals['multa'] += (float) $row['multa'];
            $totals['valor_corrigido'] += (float) $row['valor_corrigido'];
        }

        foreach (['valor', 'recebido', 'saldo', 'juros', 'multa', 'valor_corrigido'] as $key) {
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
            'recebido' => 0.0,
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

        $deLabel = $de !== '' ? ContaReceberRelatorio::formatDate($de) : '…';
        $ateLabel = $ate !== '' ? ContaReceberRelatorio::formatDate($ate) : '…';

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
