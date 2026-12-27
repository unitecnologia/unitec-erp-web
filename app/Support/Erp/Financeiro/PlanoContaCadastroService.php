<?php

namespace App\Support\Erp\Financeiro;

use App\Models\PlanoConta;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PlanoContaCadastroService
{
    /**
     * Grava um plano novo com o mesmo critério do cadastro de Plano de Contas:
     * código interno MAX+1, ativo, sem alterar planos já existentes.
     *
     * @param  array{conta_completa: string, descricao: string, dc: string}  $payload
     */
    public function criar(array $payload): PlanoConta
    {
        $tentativas = 0;
        $ultima = null;

        while ($tentativas < 5) {
            $tentativas++;

            try {
                return DB::transaction(function () use ($payload): PlanoConta {
                    $max = PlanoConta::query()
                        ->orderByDesc('codigo')
                        ->lockForUpdate()
                        ->value('codigo');

                    return PlanoConta::query()->create([
                        'conta_completa' => $payload['conta_completa'],
                        'descricao' => $payload['descricao'],
                        'dc' => $payload['dc'],
                        'codigo' => max(1, ((int) $max) + 1),
                        'ativo' => true,
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                $msg = mb_strtolower($e->getMessage(), 'UTF-8');

                if (str_contains($msg, 'conta_completa')) {
                    throw $e;
                }

                if ($tentativas >= 5 || ! str_contains($msg, 'codigo')) {
                    throw $e;
                }

                $ultima = $e;
            }
        }

        throw $ultima ?? new InvalidArgumentException('Não foi possível gerar o código. Tente gravar novamente.');
    }
}
