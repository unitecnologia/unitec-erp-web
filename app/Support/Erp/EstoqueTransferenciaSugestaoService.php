<?php

namespace App\Support\Erp;

use App\Models\EstoqueMovimentacao;
use App\Models\EstoqueTransferencia;
use App\Models\EstoqueTransferenciaItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Sugestões da tela de transferência: última confirmada e reposição de saídas.
 */
final class EstoqueTransferenciaSugestaoService
{
    private const EPS = 0.0005;

    /** @var list<string> */
    private const ORIGENS_ESTORNO_VENDA = [
        'venda',
        'pdv_venda',
        'pdv_venda_item',
        'nfe',
        'nfce',
        'ordem_servico',
    ];

    public function __construct(
        private readonly ProductEstoqueSaldoService $saldos = new ProductEstoqueSaldoService(),
    ) {}

    /**
     * @return array{numero: string, itens: array<int, float>}|null
     */
    public function ultimaConfirmada(int $empresaId, int $origemId, int $destinoId): ?array
    {
        if ($empresaId <= 0 || $origemId <= 0 || $destinoId <= 0 || $origemId === $destinoId) {
            return null;
        }

        if (! Schema::hasTable('estoque_transferencias')) {
            return null;
        }

        $transf = EstoqueTransferencia::query()
            ->where('empresa_origem_id', $empresaId)
            ->where('estoque_origem_id', $origemId)
            ->where('estoque_destino_id', $destinoId)
            ->where('situacao', EstoqueTransferencia::SITUACAO_CONFIRMADA)
            ->orderByDesc('confirmado_em')
            ->orderByDesc('id')
            ->first(['id', 'numero']);

        if ($transf === null) {
            return null;
        }

        $itens = [];
        $rows = EstoqueTransferenciaItem::query()
            ->where('estoque_transferencia_id', (int) $transf->id)
            ->orderBy('item')
            ->get(['product_id', 'qtd']);

        foreach ($rows as $row) {
            $pid = (int) $row->product_id;
            $qtd = round((float) $row->qtd, 3);
            if ($pid <= 0 || $qtd <= self::EPS) {
                continue;
            }
            $itens[$pid] = round(($itens[$pid] ?? 0) + $qtd, 3);
        }

        if ($itens === []) {
            return null;
        }

        return [
            'numero' => (string) $transf->numero,
            'itens' => $itens,
        ];
    }

    /**
     * Quantidade líquida a repor no destino: vendas − devoluções − estornos − reposições posteriores.
     *
     * @return array<int, float> product_id => qtd
     */
    public function reposicaoSaidas(int $empresaId, int $destinoId, string $de, string $ate): array
    {
        if ($empresaId <= 0 || $destinoId <= 0 || ! Schema::hasTable('estoque_movimentacoes')) {
            return [];
        }

        $inicio = Carbon::parse($de, 'America/Sao_Paulo')->startOfDay();
        $fimPeriodo = Carbon::parse($ate, 'America/Sao_Paulo')->startOfDay()->addDay();
        if ($fimPeriodo->lte($inicio)) {
            return [];
        }

        $principalId = (int) ($this->saldos->estoqueIdParaEmpresa($empresaId) ?? 0);
        $incluirNulo = $principalId > 0 && $principalId === $destinoId;

        $query = EstoqueMovimentacao::query()
            ->where('empresa_id', $empresaId)
            ->where('data_movimentacao', '>=', $inicio->toDateTimeString())
            ->where(function ($q) use ($destinoId, $incluirNulo): void {
                $q->where('estoque_id', $destinoId);
                if ($incluirNulo) {
                    $q->orWhereNull('estoque_id');
                }
            })
            ->where(function ($q) use ($fimPeriodo): void {
                $q->where(function ($periodo) use ($fimPeriodo): void {
                    $periodo->where('data_movimentacao', '<', $fimPeriodo->toDateTimeString())
                        ->whereIn('tipo', [
                            EstoqueMovimentacao::TIPO_VENDA,
                            EstoqueMovimentacao::TIPO_DEVOLUCAO_VENDA,
                            EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
                        ]);
                })->orWhere(function ($trf): void {
                    $trf->where('tipo', EstoqueMovimentacao::TIPO_TRANSFERENCIA)
                        ->where('quantidade', '>', 0);
                });
            })
            ->orderBy('data_movimentacao')
            ->orderBy('id');

        $need = [];

        foreach ($query->get(['produto_id', 'tipo', 'quantidade', 'origem_tipo', 'data_movimentacao']) as $mov) {
            $pid = (int) $mov->produto_id;
            if ($pid <= 0) {
                continue;
            }

            $tipo = (string) $mov->tipo;
            $qty = (float) $mov->quantidade;
            $quando = Carbon::parse((string) $mov->data_movimentacao, 'America/Sao_Paulo');
            $noPeriodo = $quando->gte($inicio) && $quando->lt($fimPeriodo);

            if ($tipo === EstoqueMovimentacao::TIPO_VENDA && $noPeriodo) {
                $need[$pid] = round(($need[$pid] ?? 0) + abs($qty), 3);
                continue;
            }

            if ($tipo === EstoqueMovimentacao::TIPO_DEVOLUCAO_VENDA && $noPeriodo) {
                $need[$pid] = round(($need[$pid] ?? 0) - abs($qty), 3);
                continue;
            }

            if ($tipo === EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO && $noPeriodo && $this->estornoDeVenda($mov->origem_tipo)) {
                $need[$pid] = round(($need[$pid] ?? 0) - abs($qty), 3);
                continue;
            }

            if ($tipo === EstoqueMovimentacao::TIPO_TRANSFERENCIA && $qty > self::EPS) {
                $atual = (float) ($need[$pid] ?? 0);
                if ($atual > self::EPS) {
                    $need[$pid] = round($atual - $qty, 3);
                }
            }
        }

        $out = [];
        foreach ($need as $pid => $qtd) {
            $qtd = round((float) $qtd, 3);
            if ($qtd > self::EPS) {
                $out[(int) $pid] = $qtd;
            }
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function resolverPeriodo(string $modo, string $de, string $ate): array
    {
        $hoje = now('America/Sao_Paulo')->toDateString();

        return match ($modo) {
            'ontem' => [
                now('America/Sao_Paulo')->subDay()->toDateString(),
                now('America/Sao_Paulo')->subDay()->toDateString(),
            ],
            'personalizado' => [
                $de !== '' ? $de : $hoje,
                $ate !== '' ? $ate : ($de !== '' ? $de : $hoje),
            ],
            default => [$hoje, $hoje],
        };
    }

    private function estornoDeVenda(mixed $origemTipo): bool
    {
        $origem = strtolower(trim((string) ($origemTipo ?? '')));

        return in_array($origem, self::ORIGENS_ESTORNO_VENDA, true);
    }
}
