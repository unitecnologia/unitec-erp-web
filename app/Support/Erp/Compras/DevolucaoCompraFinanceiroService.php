<?php

namespace App\Support\Erp\Compras;

use App\Models\Compra;
use App\Models\ContaPagar;
use App\Models\DevolucaoCompra;
use App\Models\Empresa;
use App\Models\ErpOperacaoLog;
use App\Support\Erp\ErpSchema;
use App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reflexo financeiro da devolução de compra sobre as contas a pagar da compra original.
 *
 * - Respeita `gerar_financeiro` da compra (log da finalização).
 * - Abate só contas em aberto, por vencimento crescente, nunca acima do saldo.
 * - O que não puder ser abatido (já pago, à vista, sem título) é só informado como
 *   valor a acertar com o fornecedor: não gera entrada/saída de caixa.
 * - Troca em garantia não movimenta financeiro.
 * - A reversão usa os abatimentos gravados no log da finalização (mesmo padrão de
 *   `caixa_lancamentos` na compra), sem tabela nova. Não toca em pagamentos.
 *
 * Os dois métodos devem rodar dentro da transação da finalização/reabertura, com a
 * devolução e a compra já travadas.
 */
final class DevolucaoCompraFinanceiroService
{
    public const MOTIVO_ABATIMENTO = 'abatimento_contas_a_pagar';

    public const MOTIVO_TROCA_GARANTIA = 'troca_em_garantia';

    public const MOTIVO_COMPRA_SEM_FINANCEIRO = 'compra_sem_financeiro';

    public const MOTIVO_SEM_VALOR = 'devolucao_sem_valor';

    public function __construct(
        private readonly DevolucaoCompraEstoquePolicy $politica = new DevolucaoCompraEstoquePolicy(),
        private readonly NotaFornecedorDevolucaoFiscalService $fiscal = new NotaFornecedorDevolucaoFiscalService(),
    ) {}

    /**
     * @return array{
     *     aplicado: bool,
     *     motivo: string,
     *     mercadoria: float,
     *     impostos: float,
     *     total: float,
     *     abatido: float,
     *     a_acertar: float,
     *     abatimentos: list<array{conta_pagar_id: int, numero: ?string, valor: float}>,
     * }
     *
     * @throws DomainException
     */
    public function abater(DevolucaoCompra $devolucao, Compra $compra, ?int $empresaId): array
    {
        // Base financeira = o que a NF-e de devolução devolve ao fornecedor, tirado da NF-e de entrada
        // (mercadoria − desconto + frete/seguro/outras, mais IPI/ICMS-ST), proporcional à quantidade.
        // Não parte do custo da compra, que pode já ter IPI/ST/desconto incorporados.
        $mercadoria = round((float) $devolucao->total, 2);
        $impostos = 0.0;

        if ($mercadoria > 0 && ! $devolucao->troca_em_garantia) {
            [$mercadoria, $impostos] = $this->baseDaOperacaoOriginal($devolucao, $empresaId);
        }

        $total = round($mercadoria + $impostos, 2);
        $base = [
            'aplicado' => false,
            'motivo' => self::MOTIVO_SEM_VALOR,
            'mercadoria' => $mercadoria,
            'impostos' => $impostos,
            'total' => $total,
            'abatido' => 0.0,
            'a_acertar' => 0.0,
            'abatimentos' => [],
        ];

        if ($devolucao->troca_em_garantia) {
            return ['motivo' => self::MOTIVO_TROCA_GARANTIA] + $base;
        }

        if ($total <= 0) {
            return $base;
        }

        $params = $this->politica->parametrosDaCompra($compra);

        if (! $params['gerar_financeiro']) {
            return ['motivo' => self::MOTIVO_COMPRA_SEM_FINANCEIRO] + $base;
        }

        $resto = $total;
        $abatimentos = [];
        /** @var list<array{0: ContaPagar, 1: float}> $modelos */
        $modelos = [];

        if (ErpSchema::hasTable('contas_pagar') && ErpSchema::hasColumn('contas_pagar', 'compra_id')) {
            $contas = $this->contasDaCompra($compra, $empresaId)
                ->where('saldo', '>', 0)
                ->orderBy('vencimento')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($contas as $conta) {
                if ($resto <= 0.009) {
                    break;
                }

                $saldo = round((float) $conta->saldo, 2);
                $aplicar = round(min($saldo, $resto), 2);

                if ($aplicar <= 0) {
                    continue;
                }

                $abatimentos[] = [
                    'conta_pagar_id' => (int) $conta->id,
                    'numero' => $conta->numero !== null ? (string) $conta->numero : null,
                    'valor' => $aplicar,
                ];
                $modelos[] = [$conta, $aplicar];
                $resto = round($resto - $aplicar, 2);
            }
        }

        // Sem como reverter depois (log indisponível) não se mexe nos títulos.
        if ($abatimentos !== [] && ! ErpSchema::hasTable('erp_operacao_logs')) {
            throw new DomainException(
                'O registro de operações não está disponível; o abatimento em contas a pagar foi bloqueado para poder ser revertido na reabertura.'
            );
        }

        foreach ($modelos as [$conta, $aplicar]) {
            // saldo = valor - desconto + juros + multa - pago; reduzir `valor` em <= saldo nunca fica negativo.
            $conta->valor = round((float) $conta->valor - $aplicar, 2);
            $conta->save();
        }

        $abatido = round($total - $resto, 2);

        return [
            'aplicado' => true,
            'motivo' => self::MOTIVO_ABATIMENTO,
            'mercadoria' => $mercadoria,
            'impostos' => $impostos,
            'total' => $total,
            'abatido' => $abatido,
            'a_acertar' => max(0.0, $resto),
            'abatimentos' => $abatimentos,
        ];
    }

    /**
     * Mercadoria (líquida de desconto) e IPI + ICMS-ST rateados, item a item, com o mesmo cálculo
     * da NF-e de devolução. Item sem vínculo com a nota de entrada (ou sem o item no XML) fica
     * pelo valor da devolução, sem imposto agregado: nunca abate acima do custo conhecido.
     *
     * @return array{0: float, 1: float} [mercadoria, impostos]
     */
    private function baseDaOperacaoOriginal(DevolucaoCompra $devolucao, ?int $empresaId): array
    {
        $devolucao->loadMissing('itens.compraItem.notaFornecedorItem.notaFornecedor');
        $empresa = $empresaId ? Empresa::query()->find($empresaId) : null;
        $mercadoria = 0.0;
        $impostos = 0.0;

        foreach ($devolucao->itens as $item) {
            $notaItem = $item->compraItem?->notaFornecedorItem;
            $valores = $notaItem !== null
                ? $this->fiscal->valoresOperacaoOriginal($notaItem, round((float) $item->qtd, 3), $empresa)
                : null;

            if ($valores === null) {
                $mercadoria += round((float) $item->total, 2);

                continue;
            }

            $mercadoria += $valores['mercadoria'];
            $impostos += $valores['impostos'];
        }

        return [round($mercadoria, 2), round($impostos, 2)];
    }

    /**
     * Reverte exatamente os abatimentos da última finalização. Bloqueia se algum título
     * não existir mais ou mudou de compra/empresa.
     * Pagamentos já feitos não são tocados: o saldo do título volta a refletir o valor original.
     *
     * @return array{revertido: float, titulos: int}
     *
     * @throws DomainException
     */
    public function reverter(DevolucaoCompra $devolucao): array
    {
        $abatimentos = $this->abatimentosDaUltimaFinalizacao($devolucao);
        $revertido = 0.0;

        foreach ($abatimentos as $a) {
            $valor = round((float) ($a['valor'] ?? 0), 2);
            $contaId = (int) ($a['conta_pagar_id'] ?? 0);

            if ($contaId <= 0 || $valor <= 0) {
                throw new DomainException('Registro de abatimento financeiro inconsistente. A reabertura foi bloqueada.');
            }

            $conta = ContaPagar::query()->whereKey($contaId)->lockForUpdate()->first();

            if (! $conta) {
                throw new DomainException(
                    'Não é possível reabrir: o título a pagar #'.($a['numero'] ?? $contaId)
                    .', que recebeu o abatimento desta devolução, não existe mais. Verifique Contas a Pagar.'
                );
            }

            $mesmaCompra = (int) $conta->compra_id === (int) $devolucao->compra_id;
            $mesmaEmpresa = $conta->empresa_id === null
                || $devolucao->empresa_id === null
                || (int) $conta->empresa_id === (int) $devolucao->empresa_id;

            if (! $mesmaCompra || ! $mesmaEmpresa) {
                throw new DomainException(
                    'Não é possível reabrir: o título a pagar #'.($conta->numero ?: $contaId)
                    .' não pertence mais à compra desta devolução. Verifique Contas a Pagar.'
                );
            }

            $conta->valor = round((float) $conta->valor + $valor, 2);
            $conta->save();
            $revertido = round($revertido + $valor, 2);
        }

        return ['revertido' => $revertido, 'titulos' => count($abatimentos)];
    }

    /**
     * @return Builder<ContaPagar>
     */
    private function contasDaCompra(Compra $compra, ?int $empresaId): Builder
    {
        return ContaPagar::query()
            ->where('compra_id', (int) $compra->id)
            ->when($empresaId, function (Builder $q, int $eid): void {
                $q->where(function (Builder $w) use ($eid): void {
                    $w->where('empresa_id', $eid)->orWhereNull('empresa_id');
                });
            });
    }

    /**
     * @return list<array{conta_pagar_id: int, numero: ?string, valor: float}>
     */
    private function abatimentosDaUltimaFinalizacao(DevolucaoCompra $devolucao): array
    {
        if (! ErpSchema::hasTable('erp_operacao_logs')) {
            return [];
        }

        $log = ErpOperacaoLog::query()
            ->where('documento_tipo', 'devolucao_compra')
            ->where('documento_id', (int) $devolucao->id)
            ->where('operacao', FinalizarDevolucaoCompraService::OPERACAO)
            ->orderByDesc('id')
            ->first();

        $detalhes = is_array($log?->detalhes) ? $log->detalhes : [];
        $abatimentos = $detalhes['financeiro']['abatimentos'] ?? [];

        return is_array($abatimentos) ? array_values($abatimentos) : [];
    }
}
