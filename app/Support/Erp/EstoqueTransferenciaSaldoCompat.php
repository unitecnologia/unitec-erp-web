<?php

namespace App\Support\Erp;

use App\Models\EstoqueMovimentacao;
use App\Models\EstoqueReserva;
use App\Models\Product;
use App\Models\ProductEstoqueSaldo;
use Illuminate\Support\Facades\Schema;

/**
 * Compatibilidade Etapa 1: impede transferência com saldo de depósito incorreto.
 *
 * PDV/OS baixam só products.estoque (global). Compras/NF-e/FV/ajuste usam depósitos.
 * products.estoque é espelho multiempresa — NÃO representa estoque de uma empresa.
 *
 * Regras (sem recalcular histórico, sem alterar PDV/OS):
 * - Disponível = saldo explícito em product_estoque_saldos do depósito origem − reservas.
 * - NÃO usa o fallback legado que atribui o global inteiro ao depósito principal.
 * - Bloqueia o produto se sum(saldos de todos os depósitos) > products.estoque
 *   (depósitos superestimam o espelho global — tipicamente após baixas só-globais).
 */
final class EstoqueTransferenciaSaldoCompat
{
    private const EPS = 0.0005;

    public function __construct(
        private readonly ?EstoqueReservaService $reservas = null,
    ) {}

    public function tabelaSaldosDisponivel(): bool
    {
        return Schema::hasTable('product_estoque_saldos');
    }

    /**
     * Saldo físico explícito no depósito (0 se não houver linha).
     * Não inclui “não distribuído” / global legado.
     */
    public function saldoExplicitoDeposito(int $productId, int $estoqueId): float
    {
        if (! $this->tabelaSaldosDisponivel() || $productId <= 0 || $estoqueId <= 0) {
            return 0.0;
        }

        $qty = ProductEstoqueSaldo::query()
            ->where('product_id', $productId)
            ->where('estoque_id', $estoqueId)
            ->value('quantidade');

        return round((float) ($qty ?? 0), 3);
    }

    public function reservadoAtivo(int $productId, int $estoqueId): float
    {
        if ($productId <= 0 || $estoqueId <= 0 || ! Schema::hasTable('estoque_reservas')) {
            return 0.0;
        }

        if ($this->reservas !== null) {
            return round($this->reservas->reservadoAtivo($productId, $estoqueId), 3);
        }

        return round((float) EstoqueReserva::query()
            ->where('product_id', $productId)
            ->where('estoque_id', $estoqueId)
            ->where('status', EstoqueReserva::STATUS_ATIVA)
            ->sum('quantidade'), 3);
    }

    /**
     * Quantidade que pode sair do depósito origem na transferência.
     */
    public function disponivelParaTransferir(int $productId, int $estoqueOrigemId): float
    {
        $saldo = $this->saldoExplicitoDeposito($productId, $estoqueOrigemId);
        $reservado = $this->reservadoAtivo($productId, $estoqueOrigemId);

        return round(max(0.0, $saldo - $reservado), 3);
    }

    /**
     * Soma de todos os saldos de depósito do produto (todas as empresas).
     */
    public function somaSaldosDepositos(int $productId): float
    {
        if (! $this->tabelaSaldosDisponivel() || $productId <= 0) {
            return 0.0;
        }

        return round((float) ProductEstoqueSaldo::query()
            ->where('product_id', $productId)
            ->sum('quantidade'), 3);
    }

    public function estoqueGlobal(int $productId): float
    {
        return round((float) (Product::query()->whereKey($productId)->value('estoque') ?? 0), 3);
    }

    /**
     * true quando depósitos superestimam o espelho global (risco de transferir saldo fantasma).
     */
    public function depositosSuperestimamGlobal(int $productId): bool
    {
        if (! $this->tabelaSaldosDisponivel()) {
            return false;
        }

        return ($this->somaSaldosDepositos($productId) - $this->estoqueGlobal($productId)) > self::EPS;
    }

    /**
     * Valida o produto para transferência a partir do depósito origem.
     *
     * @throws EstoqueTransferenciaException
     */
    public function assertProdutoTransferivel(int $productId, int $estoqueOrigemId, float $quantidade): float
    {
        if (! $this->tabelaSaldosDisponivel()) {
            throw new EstoqueTransferenciaException(
                'Tabela de saldos por depósito indisponível. Transferência bloqueada.'
            );
        }

        if ($productId <= 0) {
            throw new EstoqueTransferenciaException('Produto inválido.');
        }

        if ($quantidade <= self::EPS) {
            throw new EstoqueTransferenciaException('Informe uma quantidade maior que zero.');
        }

        $product = Product::query()->whereKey($productId)->first(['id', 'codigo', 'descricao', 'estoque', 'ativo']);
        if ($product === null) {
            throw new EstoqueTransferenciaException('Produto não encontrado.');
        }

        $label = trim((string) ($product->descricao ?? $product->codigo ?? 'produto'));

        if ($this->depositosSuperestimamGlobal($productId)) {
            $soma = $this->somaSaldosDepositos($productId);
            $global = $this->estoqueGlobal($productId);
            throw new EstoqueTransferenciaException(
                'Transferência bloqueada para '.$label.': saldo dos depósitos ('
                .number_format($soma, 3, ',', '.')
                .') é maior que o estoque global do produto ('
                .number_format($global, 3, ',', '.')
                .'). Isso indica divergência (ex.: baixas do PDV/OS só no global). '
                .'Corrija a consistência antes de transferir este item. '
                .'Nenhum saldo histórico foi recalculado automaticamente.'
            );
        }

        $disponivel = $this->disponivelParaTransferir($productId, $estoqueOrigemId);
        if ($quantidade - $disponivel > self::EPS) {
            throw new EstoqueTransferenciaException(
                'Estoque insuficiente na origem para '.$label
                .' (disponível no depósito: '.number_format($disponivel, 3, ',', '.')
                .', solicitado: '.number_format($quantidade, 3, ',', '.')
                .'). Só entram saldos explícitos do depósito — estoque global não é usado como saldo da empresa.'
            );
        }

        return $disponivel;
    }

    /**
     * Revalida o estorno no destino: as unidades transferidas ainda precisam estar lá.
     * Permite restaurar saldo negativo pré-existente somente se o histórico comprovar
     * e não houver consumo posterior. Devolve o piso (saldo do destino antes da transferência).
     *
     * @throws EstoqueTransferenciaException
     */
    public function assertEstornoDestinoPermitido(
        int $productId,
        int $estoqueDestinoId,
        float $quantidade,
        int $transferenciaId,
    ): float {
        if (! $this->tabelaSaldosDisponivel()) {
            throw new EstoqueTransferenciaException(
                'Tabela de saldos por depósito indisponível. Cancelamento bloqueado.'
            );
        }

        if ($productId <= 0 || $estoqueDestinoId <= 0 || $transferenciaId <= 0) {
            throw new EstoqueTransferenciaException('Dados inválidos para estornar a transferência.');
        }

        if ($quantidade <= self::EPS) {
            throw new EstoqueTransferenciaException('Informe uma quantidade maior que zero.');
        }

        $product = Product::query()->whereKey($productId)->first(['id', 'codigo', 'descricao', 'estoque', 'ativo']);
        if ($product === null) {
            throw new EstoqueTransferenciaException('Produto não encontrado.');
        }

        $label = trim((string) ($product->descricao ?? $product->codigo ?? 'produto'));

        if ($this->depositosSuperestimamGlobal($productId)) {
            $soma = $this->somaSaldosDepositos($productId);
            $global = $this->estoqueGlobal($productId);
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label.': saldo dos depósitos ('
                .number_format($soma, 3, ',', '.')
                .') é maior que o estoque global do produto ('
                .number_format($global, 3, ',', '.')
                .'). Isso indica divergência (ex.: baixas do PDV/OS só no global). '
                .'Corrija a consistência antes de cancelar esta transferência. '
                .'Nenhum saldo histórico foi recalculado automaticamente.'
            );
        }

        if (! Schema::hasTable('estoque_movimentacoes')) {
            throw new EstoqueTransferenciaException(
                'Histórico de estoque indisponível. Cancelamento bloqueado para '.$label.'.'
            );
        }

        $entrada = EstoqueMovimentacao::query()
            ->where('produto_id', $productId)
            ->where('estoque_id', $estoqueDestinoId)
            ->where('origem_tipo', 'estoque_transferencia')
            ->where('origem_id', $transferenciaId)
            ->where('quantidade', '>', 0)
            ->orderBy('id')
            ->first(['id', 'quantidade']);

        if ($entrada === null) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o histórico não comprova a entrada desta transferência no destino.'
            );
        }

        $qtdHistorico = round((float) $entrada->quantidade, 3);
        if (abs($qtdHistorico - $quantidade) > self::EPS) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': a quantidade do item ('.number_format($quantidade, 3, ',', '.')
                .') diverge da entrada no histórico ('
                .number_format($qtdHistorico, 3, ',', '.').').'
            );
        }

        $destinoAntes = round((float) EstoqueMovimentacao::query()
            ->where('produto_id', $productId)
            ->where('estoque_id', $estoqueDestinoId)
            ->where('id', '<', (int) $entrada->id)
            ->sum('quantidade'), 3);

        $destinoHistoricoAtual = round((float) EstoqueMovimentacao::query()
            ->where('produto_id', $productId)
            ->where('estoque_id', $estoqueDestinoId)
            ->sum('quantidade'), 3);

        $destinoAtual = $this->saldoExplicitoDeposito($productId, $estoqueDestinoId);
        if (abs($destinoHistoricoAtual - $destinoAtual) > self::EPS) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o saldo atual do destino ('.number_format($destinoAtual, 3, ',', '.')
                .') não confere com o histórico ('
                .number_format($destinoHistoricoAtual, 3, ',', '.').').'
            );
        }

        $destinoEsperadoSemConsumo = round($destinoAntes + $quantidade, 3);
        if ($destinoAtual + self::EPS < $destinoEsperadoSemConsumo) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': houve consumo posterior das unidades transferidas no destino '
                .'(saldo atual: '.number_format($destinoAtual, 3, ',', '.')
                .', necessário para estornar: '.number_format($destinoEsperadoSemConsumo, 3, ',', '.').').'
            );
        }

        $destinoApos = round($destinoAtual - $quantidade, 3);
        if ($destinoApos + self::EPS < $destinoAntes) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o estorno deixaria o destino em '
                .number_format($destinoApos, 3, ',', '.')
                .', abaixo do saldo comprovado antes da transferência ('
                .number_format($destinoAntes, 3, ',', '.').').'
            );
        }

        if ($destinoAntes >= -self::EPS && $destinoApos < -self::EPS) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o estorno criaria saldo negativo no destino ('
                .number_format($destinoApos, 3, ',', '.').').'
            );
        }

        if ($destinoAntes < -self::EPS && $destinoApos + self::EPS < $destinoAntes) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o estorno aumentaria o saldo negativo do destino de '
                .number_format($destinoAntes, 3, ',', '.')
                .' para '.number_format($destinoApos, 3, ',', '.').'.'
            );
        }

        $reservado = $this->reservadoAtivo($productId, $estoqueDestinoId);
        if ($reservado > self::EPS && $destinoApos + self::EPS < $reservado) {
            throw new EstoqueTransferenciaException(
                'Cancelamento bloqueado para '.$label
                .': o destino possui reserva ativa de '
                .number_format($reservado, 3, ',', '.')
                .' e o estorno deixaria saldo insuficiente.'
            );
        }

        return $destinoAntes;
    }

    /**
     * Saldos de vários produtos em poucas consultas (sem N+1 por linha).
     *
     * @param  list<int>  $productIds
     * @return array<int, array{origem: float, destino: float, disponivel_origem: float, bloqueado: bool, soma: float, global: float}>
     */
    public function mapaSaldosTransferencia(array $productIds, int $origemId, int $destinoId): array
    {
        $ids = [];
        foreach ($productIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'origem' => 0.0,
                'destino' => 0.0,
                'disponivel_origem' => 0.0,
                'bloqueado' => false,
                'soma' => 0.0,
                'global' => 0.0,
            ];
        }

        if ($ids === [] || ! $this->tabelaSaldosDisponivel()) {
            return $out;
        }

        $globais = Product::query()
            ->whereIn('id', $ids)
            ->pluck('estoque', 'id');

        $saldos = ProductEstoqueSaldo::query()
            ->whereIn('product_id', $ids)
            ->get(['product_id', 'estoque_id', 'quantidade']);

        foreach ($saldos as $row) {
            $pid = (int) $row->product_id;
            if (! isset($out[$pid])) {
                continue;
            }
            $qty = round((float) $row->quantidade, 3);
            $out[$pid]['soma'] = round($out[$pid]['soma'] + $qty, 3);
            $estoqueId = (int) $row->estoque_id;
            if ($estoqueId === $origemId) {
                $out[$pid]['origem'] = $qty;
            }
            if ($estoqueId === $destinoId) {
                $out[$pid]['destino'] = $qty;
            }
        }

        $reservas = [];
        if ($origemId > 0 && Schema::hasTable('estoque_reservas')) {
            $reservas = EstoqueReserva::query()
                ->whereIn('product_id', $ids)
                ->where('estoque_id', $origemId)
                ->where('status', EstoqueReserva::STATUS_ATIVA)
                ->selectRaw('product_id, SUM(quantidade) as total')
                ->groupBy('product_id')
                ->pluck('total', 'product_id')
                ->all();
        }

        foreach ($ids as $pid) {
            $global = round((float) ($globais[$pid] ?? 0), 3);
            $reservado = round((float) ($reservas[$pid] ?? 0), 3);
            $out[$pid]['global'] = $global;
            $out[$pid]['disponivel_origem'] = round(max(0.0, $out[$pid]['origem'] - $reservado), 3);
            $out[$pid]['bloqueado'] = ($out[$pid]['soma'] - $global) > self::EPS;
        }

        return $out;
    }
}
