<?php

namespace App\Support\Erp\Pdv;

use App\Models\CaixaLancamento;
use App\Models\PdvCaixaSessao;
use App\Models\PdvVendaEspera;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Encerramento oficial da sessão PDV: grava fechamento, preserva movimentos
 * e transfere o saldo ao Livro Caixa pelo serviço já usado no F2.
 * Idempotente: sessão já fechada não gera segundo lançamento.
 */
final class PdvCaixaEncerramentoService
{
    /**
     * @return array{fechou: bool, ja_fechada: bool, sessao: PdvCaixaSessao, lancamentos: list<CaixaLancamento>}
     */
    public function encerrar(PdvCaixaSessao $sessao, ?User $usuario = null): array
    {
        return DB::transaction(function () use ($sessao, $usuario): array {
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

            $esperas = $this->esperasPendentes((int) $locked->id);
            if ($esperas > 0) {
                throw new InvalidArgumentException(
                    'Existem '.$esperas.' venda(s) em espera nesta sessão. Recupere ou descarte antes de fechar o caixa.'
                );
            }

            $locked->update([
                'valor_fechamento' => $locked->saldoTotal(),
                'fechado_em' => now(),
            ]);

            $fechada = $locked->fresh() ?? $locked;
            $lancamentos = app(PdvCaixaFechamentoService::class)->lancarNoLivroCaixa($fechada, $usuario);

            return [
                'fechou' => true,
                'ja_fechada' => false,
                'sessao' => $fechada,
                'lancamentos' => $lancamentos,
            ];
        });
    }

    public function esperasPendentes(int $sessaoId): int
    {
        if ($sessaoId <= 0 || ! Schema::hasTable((new PdvVendaEspera)->getTable())) {
            return 0;
        }

        return (int) PdvVendaEspera::query()
            ->where('pdv_caixa_sessao_id', $sessaoId)
            ->pendentes()
            ->count();
    }
}
