<?php

namespace App\Support\Erp\Compras;

use App\Models\Compra;
use App\Models\DevolucaoCompra;
use App\Models\Estoque;
use App\Models\ErpOperacaoLog;
use App\Models\EstoqueMovimentacao;
use App\Models\Product;
use App\Support\Erp\Compra\FinalizarCompraLancamentoService;
use App\Support\Erp\ErpSchema;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Decide, com base no histórico já existente (estoque_movimentacoes + log da finalização
 * da compra), se e em qual depósito a devolução de compra movimenta estoque.
 *
 * Não grava nada e não cria estruturas: só lê o que as rotinas de Compra e de Devolução
 * já registram. Na dúvida (histórico insuficiente ou depósito ambíguo) bloqueia com
 * mensagem em vez de movimentar estoque no depósito errado.
 */
final class DevolucaoCompraEstoquePolicy
{
    public const MOTIVO_ENTRADA_COMPRA = 'entrada_da_compra';

    public const MOTIVO_COMPRA_SEM_ENTRADA = 'compra_sem_entrada_de_estoque';

    public const MOTIVO_SEM_ITENS_ESTOQUE = 'sem_itens_de_estoque';

    public const MOTIVO_SEM_HISTORICO_DEPOSITO_UNICO = 'sem_historico_deposito_unico';

    public const MOTIVO_ESTORNO_EXATO = 'estorno_das_movimentacoes_da_devolucao';

    public const MOTIVO_NAO_MOVIMENTOU = 'devolucao_nao_movimentou_estoque';

    /**
     * Plano de baixa da finalização.
     *
     * @return array{
     *     movimenta: bool,
     *     motivo: string,
     *     depositos: array<int, int|null>,
     * } depositos: devolucao_compra_itens.id => estoque_id (null = sem depósito, como na entrada)
     *
     * @throws DomainException
     */
    public function planejarBaixa(DevolucaoCompra $devolucao, Compra $compra, ?int $empresaId): array
    {
        $itens = $this->itensDeEstoque($devolucao);

        if ($itens === []) {
            return ['movimenta' => false, 'motivo' => self::MOTIVO_SEM_ITENS_ESTOQUE, 'depositos' => []];
        }

        // Uma devolução aberta nunca deve ter saldo líquido de movimentos: se tiver, algo
        // movimentou fora do fluxo e uma nova baixa duplicaria.
        if ($this->estornosPendentes($devolucao) !== []) {
            throw new DomainException(
                'Esta devolução já possui baixa de estoque registrada no histórico. Reabra ou verifique o extrato de estoque antes de finalizar novamente.'
            );
        }

        $entrada = $this->entradaLiquidaDaCompra($compra);

        if ($entrada !== []) {
            $depositos = [];

            foreach ($itens as $item) {
                $porDeposito = $entrada[(int) $item->product_id] ?? [];
                $desc = $item->produto_descricao ?: ('item #'.$item->item);

                if ($porDeposito === []) {
                    throw new DomainException(
                        "O produto \"{$desc}\" não possui entrada de estoque registrada na compra de origem. "
                        .'A baixa automática foi bloqueada para não movimentar o estoque sem comprovação.'
                    );
                }

                if (count($porDeposito) > 1) {
                    throw new DomainException(
                        "A entrada do produto \"{$desc}\" na compra de origem ocorreu em mais de um depósito. "
                        .'A baixa automática foi bloqueada para não escolher o depósito errado.'
                    );
                }

                $estoqueKey = (int) array_key_first($porDeposito);
                $depositos[(int) $item->id] = $estoqueKey > 0 ? $estoqueKey : null;
            }

            return [
                'movimenta' => true,
                'motivo' => self::MOTIVO_ENTRADA_COMPRA,
                'depositos' => $depositos,
            ];
        }

        // Sem entrada no histórico: a compra pode ter sido finalizada sem gerar estoque,
        // ou ser anterior ao extrato de movimentações / migrada.
        $params = $this->parametrosDaCompra($compra);

        if ($params['gera_estoque'] === false) {
            return ['movimenta' => false, 'motivo' => self::MOTIVO_COMPRA_SEM_ENTRADA, 'depositos' => []];
        }

        // Alternativa sem histórico: só com prova de que a compra é anterior ao extrato de
        // estoque (ou migrada), depósito único e saldo atual suficiente. Qualquer dúvida bloqueia.
        $this->assertCompraAnteriorAoHistorico($compra, $params);
        $estoqueId = $this->depositoUnicoDaEmpresa($empresaId);
        $this->assertSaldoSuficiente($itens);

        return [
            'movimenta' => true,
            'motivo' => self::MOTIVO_SEM_HISTORICO_DEPOSITO_UNICO,
            'depositos' => array_fill_keys(array_map(fn ($i): int => (int) $i->id, $itens), $estoqueId),
        ];
    }

    /**
     * Plano de estorno da reabertura: exatamente o que as movimentações da devolução
     * deixaram líquido (considera finalizar/reabrir repetidos).
     *
     * @return array{
     *     movimenta: bool,
     *     motivo: string,
     *     estornos: list<array{product_id: int, estoque_id: int|null, quantidade: float}>,
     * }
     *
     * @throws DomainException
     */
    public function planejarEstorno(DevolucaoCompra $devolucao): array
    {
        $itens = $this->itensDeEstoque($devolucao);

        if ($itens === []) {
            return ['movimenta' => false, 'motivo' => self::MOTIVO_SEM_ITENS_ESTOQUE, 'estornos' => []];
        }

        if (! ErpSchema::hasTable('estoque_movimentacoes')) {
            throw new DomainException(
                'O histórico de movimentação de estoque não está disponível. A reabertura automática foi bloqueada para não estornar estoque sem comprovação.'
            );
        }

        $estornos = $this->estornosPendentes($devolucao);

        if ($estornos !== []) {
            return ['movimenta' => true, 'motivo' => self::MOTIVO_ESTORNO_EXATO, 'estornos' => $estornos];
        }

        if ($this->ehMigradaDoLegado($devolucao)) {
            throw new DomainException(
                'Esta devolução foi migrada do sistema legado e não possui movimentação de estoque no histórico. '
                .'A reabertura foi bloqueada para não gerar entrada indevida no estoque.'
            );
        }

        // Finalizada pelo web e sem movimento líquido: comprovadamente não movimentou estoque
        // (ex.: compra sem entrada de estoque). Reabre sem tocar no saldo.
        return ['movimenta' => false, 'motivo' => self::MOTIVO_NAO_MOVIMENTOU, 'estornos' => []];
    }

    public function ehMigradaDoLegado(DevolucaoCompra $devolucao): bool
    {
        return filled($devolucao->codigo_legado);
    }

    /**
     * Itens que realmente movimentam estoque (produto cadastrado e não serviço).
     *
     * @return list<\App\Models\DevolucaoCompraItem>
     */
    private function itensDeEstoque(DevolucaoCompra $devolucao): array
    {
        $devolucao->loadMissing('itens.product');
        $out = [];

        foreach ($devolucao->itens as $item) {
            if (! $item->product_id) {
                continue;
            }

            $product = $item->product ?? Product::query()->find($item->product_id);

            if (! $product || $product->is_servico) {
                continue;
            }

            $out[] = $item;
        }

        return $out;
    }

    /**
     * Entrada líquida da compra por produto e depósito (entrada_compra + estornos da própria compra).
     * Só retorna quantidades positivas. Chave do depósito 0 = movimento sem depósito.
     *
     * @return array<int, array<int, float>> product_id => [estoque_key => quantidade]
     */
    private function entradaLiquidaDaCompra(Compra $compra): array
    {
        if (! ErpSchema::hasTable('estoque_movimentacoes')) {
            return [];
        }

        $rows = DB::table('estoque_movimentacoes')
            ->where('origem_tipo', 'compra')
            ->where('origem_id', (int) $compra->id)
            ->whereIn('tipo', [
                EstoqueMovimentacao::TIPO_ENTRADA_COMPRA,
                EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
            ])
            ->get(['produto_id', 'estoque_id', 'quantidade']);

        $liquido = [];

        foreach ($rows as $row) {
            $pid = (int) $row->produto_id;
            $key = (int) ($row->estoque_id ?? 0);
            $liquido[$pid][$key] = round(($liquido[$pid][$key] ?? 0) + (float) $row->quantidade, 3);
        }

        $out = [];

        foreach ($liquido as $pid => $porDeposito) {
            foreach ($porDeposito as $key => $qtd) {
                if ($qtd > 0.0005) {
                    $out[$pid][$key] = $qtd;
                }
            }
        }

        return $out;
    }

    /**
     * Saldo líquido negativo deixado pela devolução (baixas - estornos), por produto e depósito.
     *
     * @return list<array{product_id: int, estoque_id: int|null, quantidade: float}>
     */
    private function estornosPendentes(DevolucaoCompra $devolucao): array
    {
        if (! ErpSchema::hasTable('estoque_movimentacoes')) {
            return [];
        }

        $rows = DB::table('estoque_movimentacoes')
            ->where('origem_tipo', 'devolucao_compra')
            ->where('origem_id', (int) $devolucao->id)
            ->whereIn('tipo', [
                EstoqueMovimentacao::TIPO_DEVOLUCAO_COMPRA,
                EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
            ])
            ->get(['produto_id', 'estoque_id', 'quantidade']);

        $liquido = [];

        foreach ($rows as $row) {
            $pid = (int) $row->produto_id;
            $key = (int) ($row->estoque_id ?? 0);
            $liquido[$pid][$key] = round(($liquido[$pid][$key] ?? 0) + (float) $row->quantidade, 3);
        }

        $out = [];

        foreach ($liquido as $pid => $porDeposito) {
            foreach ($porDeposito as $key => $qtd) {
                if ($qtd < -0.0005) {
                    $out[] = [
                        'product_id' => (int) $pid,
                        'estoque_id' => $key > 0 ? (int) $key : null,
                        'quantidade' => round(abs($qtd), 3),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Parâmetros gravados pela última finalização da compra (log existente).
     * gerar_financeiro segue o padrão da reabertura da compra (sem log = true);
     * gera_estoque fica null quando não há registro (desconhecido).
     *
     * @return array{existe_log: bool, gera_estoque: ?bool, gerar_financeiro: bool, log_em: ?\Illuminate\Support\Carbon, caixa_lancamentos: list<int>}
     */
    public function parametrosDaCompra(Compra $compra): array
    {
        $vazio = [
            'existe_log' => false,
            'gera_estoque' => null,
            'gerar_financeiro' => true,
            'log_em' => null,
            'caixa_lancamentos' => [],
        ];

        if (! ErpSchema::hasTable('erp_operacao_logs')) {
            return $vazio;
        }

        $log = ErpOperacaoLog::query()
            ->where('documento_tipo', 'compra')
            ->where('documento_id', (int) $compra->id)
            ->where('operacao', FinalizarCompraLancamentoService::OPERACAO)
            ->orderByDesc('id')
            ->first();

        if (! $log) {
            return $vazio;
        }

        $detalhes = is_array($log->detalhes) ? $log->detalhes : [];

        return [
            'existe_log' => true,
            'gera_estoque' => array_key_exists('gera_estoque', $detalhes) ? (bool) $detalhes['gera_estoque'] : null,
            'gerar_financeiro' => (bool) ($detalhes['gerar_financeiro'] ?? true),
            'log_em' => $log->ocorrido_em,
            'caixa_lancamentos' => is_array($detalhes['caixa_lancamentos'] ?? null)
                ? array_values(array_filter(array_map('intval', $detalhes['caixa_lancamentos'])))
                : [],
        ];
    }

    /**
     * Sem entrada no histórico, só é seguro presumir que o estoque entrou se a compra foi
     * migrada do legado ou finalizada antes de existir o extrato de movimentações.
     *
     * @param  array{existe_log: bool, log_em: ?\Illuminate\Support\Carbon}  $params
     *
     * @throws DomainException
     */
    private function assertCompraAnteriorAoHistorico(Compra $compra, array $params): void
    {
        if (filled($compra->codigo_legado)) {
            return;
        }

        $logEm = $params['log_em'];

        if ($params['existe_log'] && $logEm !== null) {
            $inicio = ErpSchema::hasTable('estoque_movimentacoes')
                ? DB::table('estoque_movimentacoes')->orderBy('id')->value('data_movimentacao')
                : null;

            if ($inicio === null || $logEm->lt(\Illuminate\Support\Carbon::parse($inicio))) {
                return;
            }
        }

        throw new DomainException(
            'Não há registro da entrada de estoque desta compra no histórico. '
            .'A baixa automática foi bloqueada para não movimentar o estoque sem comprovação.'
        );
    }

    /**
     * @param  list<\App\Models\DevolucaoCompraItem>  $itens
     *
     * @throws DomainException
     */
    private function assertSaldoSuficiente(array $itens): void
    {
        $porProduto = [];
        foreach ($itens as $item) {
            $pid = (int) $item->product_id;
            $porProduto[$pid] = round(($porProduto[$pid] ?? 0) + (float) $item->qtd, 3);
        }

        $saldos = Product::query()->whereIn('id', array_keys($porProduto))->pluck('estoque', 'id');

        foreach ($porProduto as $pid => $qtd) {
            if ((float) ($saldos[$pid] ?? 0) < $qtd - 0.0005) {
                $desc = collect($itens)->first(fn ($i): bool => (int) $i->product_id === $pid)?->produto_descricao ?: ('produto #'.$pid);

                throw new DomainException(
                    "O estoque atual de \"{$desc}\" é menor que a quantidade devolvida e não há histórico de entrada desta compra. "
                    .'A baixa automática foi bloqueada para não gerar estoque negativo.'
                );
            }
        }
    }

    /**
     * Sem histórico do depósito: só é seguro quando a empresa tem um único depósito ativo
     * (ou nenhum, como nas instalações sem depósitos).
     *
     * @throws DomainException
     */
    private function depositoUnicoDaEmpresa(?int $empresaId): ?int
    {
        if (! $empresaId || ! ErpSchema::hasTable('estoques')) {
            return null;
        }

        $ids = Estoque::query()
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderBy('id')
            ->limit(2)
            ->pluck('id');

        if ($ids->count() > 1) {
            throw new DomainException(
                'Não há histórico do depósito de entrada desta compra e a empresa possui mais de um depósito ativo. '
                .'A baixa automática foi bloqueada para não movimentar o depósito errado.'
            );
        }

        return $ids->isEmpty() ? null : (int) $ids->first();
    }
}
