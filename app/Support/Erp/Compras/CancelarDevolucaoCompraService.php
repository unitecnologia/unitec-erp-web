<?php

namespace App\Support\Erp\Compras;

use App\Models\DevolucaoCompra;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use App\Support\Erp\Nfe\NfeDevolucaoRascunhoDescarteService;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Cancela devolução de compra ABERTA (finalizada exige Reabrir antes).
 * Lock + releitura da situação: não cancela o que acabou de ser finalizado em outra aba.
 * A operação fica registrada no log de operações do ERP (quem, quando, o que foi cancelado),
 * na mesma transação do cancelamento.
 */
final class CancelarDevolucaoCompraService
{
    public const OPERACAO = 'CANCELAR_DEVOLUCAO_COMPRA';

    public function __construct(
        private readonly ErpOperacaoLogService $operacaoLog = new ErpOperacaoLogService(),
        private readonly NfeDevolucaoCompraService $nfeDevolucao = new NfeDevolucaoCompraService(),
        private readonly NfeDevolucaoRascunhoDescarteService $descarteRascunhos = new NfeDevolucaoRascunhoDescarteService(),
    ) {}

    /**
     * @throws DomainException
     */
    public function cancelar(int $devolucaoId): DevolucaoCompra
    {
        $empresaId = ErpContext::currentEmpresaId();

        return DB::transaction(function () use ($devolucaoId, $empresaId): DevolucaoCompra {
            $devolucao = DevolucaoCompra::query()
                ->whereKey($devolucaoId)
                ->when($empresaId, fn ($q, int $eid) => $q->where('empresa_id', $eid))
                ->lockForUpdate()
                ->first();

            if (! $devolucao) {
                throw new DomainException('Devolução de compra não encontrada.');
            }

            if ($devolucao->situacao === DevolucaoCompra::SITUACAO_CANCELADA) {
                throw new DomainException('Devolução já está cancelada.');
            }

            if ($devolucao->situacao === DevolucaoCompra::SITUACAO_FINALIZADA) {
                throw new DomainException(
                    'Não é possível cancelar uma devolução finalizada. Use Reabrir (F8) para estornar o estoque e voltar à situação Aberta.'
                );
            }

            // Mesma regra do F8: NF-e autorizada/contingência/transmissão pendente bloqueia;
            // rascunho nunca transmitido é descartado localmente (sem SEFAZ) e desvinculado.
            $bloqueio = $this->descarteRascunhos->motivoBloqueioReabertura($devolucao, 'cancelar');

            if ($bloqueio !== null) {
                throw new DomainException($bloqueio);
            }

            $rascunhos = $this->nfeDevolucao->rascunhos($devolucao);
            $descartadas = $rascunhos === [] ? [] : $this->descarteRascunhos->descartar($devolucao, 'cancelar');

            $devolucao->update(['situacao' => DevolucaoCompra::SITUACAO_CANCELADA]);

            $this->operacaoLog->registrar(
                operacao: self::OPERACAO,
                resumo: 'Devolução compra #'.$devolucao->numero.' cancelada.',
                origem: 'devolucao_compra',
                documentoTipo: 'devolucao_compra',
                documentoId: (int) $devolucao->id,
                documentoNumero: (string) $devolucao->numero,
                detalhes: [
                    'compra_id' => $devolucao->compra_id,
                    'compra_numero' => $devolucao->compra_numero,
                    'fornecedor_id' => $devolucao->fornecedor_id,
                    'total' => round((float) $devolucao->total, 2),
                    'nfe_descartadas' => $descartadas,
                ],
                empresaId: $devolucao->empresa_id ? (int) $devolucao->empresa_id : $empresaId,
            );

            return $devolucao;
        });
    }
}
