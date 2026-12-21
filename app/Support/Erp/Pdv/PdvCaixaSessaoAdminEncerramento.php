<?php

namespace App\Support\Erp\Pdv;

use App\Models\PdvCaixaSessao;
use App\Models\PdvVendaEspera;
use App\Models\User;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\Erp\ErpMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Encerramento administrativo de sessão PDV aberta da empresa.
 * Usa o fechamento oficial. Exige confirmação explícita e motivo.
 */
final class PdvCaixaSessaoAdminEncerramento
{
    public function __construct(
        private readonly PdvCaixaSessaoAdminConsulta $consulta = new PdvCaixaSessaoAdminConsulta,
        private readonly PdvCaixaEncerramentoService $encerramento = new PdvCaixaEncerramentoService,
    ) {}

    /**
     * @return array{fechou: bool, ja_fechada: bool, sessao: PdvCaixaSessao, lancamentos: list<\App\Models\CaixaLancamento>, dinheiro_informado: float, saldo_dinheiro: float}
     */
    public function encerrar(
        User $admin,
        int $empresaId,
        int $sessaoId,
        float $dinheiroInformado,
        string $motivo,
        bool $confirmado,
    ): array {
        if (! $admin->is_admin) {
            throw new InvalidArgumentException('Somente administrador pode encerrar sessão PDV pela retaguarda.');
        }

        if (! $confirmado) {
            throw new InvalidArgumentException('Confirme o encerramento desta sessão antes de continuar.');
        }

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 10) {
            throw new InvalidArgumentException('Informe o motivo do encerramento com pelo menos 10 caracteres.');
        }

        if ($dinheiroInformado < 0) {
            throw new InvalidArgumentException('O dinheiro contado não pode ser negativo.');
        }

        $sessao = $this->consulta->sessaoDaEmpresa($sessaoId, $empresaId);
        if (! $sessao) {
            throw new InvalidArgumentException('Sessão PDV não encontrada nesta empresa.');
        }

        if ($sessao->fechado_em !== null) {
            return [
                'fechou' => false,
                'ja_fechada' => true,
                'sessao' => $sessao,
                'lancamentos' => [],
                'dinheiro_informado' => $dinheiroInformado,
                'saldo_dinheiro' => $sessao->saldoDinheiro(),
            ];
        }

        if (! $this->consulta->adminPodeEncerrar($admin, $sessao)) {
            throw new InvalidArgumentException('Esta sessão não pode ser encerrada pela retaguarda.');
        }

        $saldoDinheiro = $sessao->saldoDinheiro();
        $resultado = DB::transaction(function () use ($sessao, $admin): array {
            $locked = PdvCaixaSessao::query()
                ->whereKey($sessao->id)
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw new InvalidArgumentException('Sessão de caixa PDV não encontrada.');
            }

            if ($locked->fechado_em !== null) {
                return [
                    'fechou' => false,
                    'ja_fechada' => true,
                    'sessao' => $locked,
                    'lancamentos' => [],
                ];
            }

            $emUso = $this->esperasEmUso((int) $locked->id);
            if ($emUso > 0) {
                throw new InvalidArgumentException(
                    'Existe venda em andamento nesta sessão. Finalize ou cancele o cupom no PDV antes de encerrar.'
                );
            }

            return $this->encerramento->encerrar($locked, $admin);
        });

        if ($resultado['fechou']) {
            $totalLivro = 0.0;
            foreach ($resultado['lancamentos'] as $lancamento) {
                $totalLivro += (float) $lancamento->entrada - (float) $lancamento->saida;
            }

            app(ErpOperacaoLogService::class)->registrar(
                operacao: 'FECHAR_CAIXA_PDV_ADMIN',
                resumo: 'Sessão PDV #'.$sessao->id.' encerrada pela retaguarda.',
                origem: 'sessoes-pdv-abertas',
                documentoTipo: 'pdv_caixa_sessao',
                documentoId: (int) $sessao->id,
                documentoNumero: (string) $sessao->id,
                detalhes: [
                    'classe' => $this->consulta->classificar($sessao),
                    'terminal_id' => $sessao->terminal_id,
                    'caixa_conta_id' => $sessao->caixa_conta_id,
                    'motivo' => $motivo,
                    'dinheiro_informado' => round($dinheiroInformado, 2),
                    'saldo_dinheiro' => round($saldoDinheiro, 2),
                    'diferenca_dinheiro' => round($dinheiroInformado - $saldoDinheiro, 2),
                    'transferido_livro' => round($totalLivro, 2),
                    'dinheiro_informado_fmt' => ErpMoney::formatBr($dinheiroInformado),
                ],
                empresaId: $empresaId,
                user: $admin,
            );
        }

        return [
            ...$resultado,
            'dinheiro_informado' => $dinheiroInformado,
            'saldo_dinheiro' => $saldoDinheiro,
        ];
    }

    private function esperasEmUso(int $sessaoId): int
    {
        if ($sessaoId <= 0 || ! Schema::hasTable((new PdvVendaEspera)->getTable())) {
            return 0;
        }

        if (! Schema::hasColumn((new PdvVendaEspera)->getTable(), 'status')) {
            return 0;
        }

        return (int) PdvVendaEspera::query()
            ->where('pdv_caixa_sessao_id', $sessaoId)
            ->where('status', PdvVendaEspera::STATUS_EM_USO)
            ->count();
    }
}
