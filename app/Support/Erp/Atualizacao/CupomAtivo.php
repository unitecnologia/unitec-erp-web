<?php

namespace App\Support\Erp\Atualizacao;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Marcador compartilhado de "cupom em andamento" no PDV web.
 *
 * O cupom vive na sessao PHP de cada PC e so vira venda ao finalizar. Sem rastro no banco, o servidor nao
 * saberia que a estacao tem uma venda sendo montada. Este marcador (1 linha por sessao de navegador) e
 * mantido a partir da propria sessao, sem tocar nas telas do PDV:
 *
 *  - cupom ganha item        -> grava o marcador;
 *  - cupom finalizado/limpo  -> remove o marcador;
 *  - logout                  -> remove o marcador da sessao;
 *  - cupom ainda aberto      -> renova o marcador a cada REFRESH_SEGUNDOS enquanto houver requisicao.
 *
 * Escrita no banco so nas transicoes e na renovacao; requisicao comum apenas le a sessao (custo ~0).
 * Ociosidade do operador nao encerra o cupom. O marcador so deixa de valer quando a propria sessao ja nao
 * pode existir (validadeMinutos): nesse ponto o cupom em memoria foi descartado pelo PHP.
 */
final class CupomAtivo
{
    public const TABELA = 'erp_cupons_ativos';

    private const SESSAO_CUPOM = 'erp.pdv.cupom';

    private const SESSAO_MARCA = 'erp.pdv.cupom_marcado_em';

    private const REFRESH_SEGUNDOS = 600;

    /** Vida maxima de um marcador sem renovacao: tempo de sessao + folga da renovacao. */
    public static function validadeMinutos(): int
    {
        return max(1, (int) config('session.lifetime', 120)) + 15;
    }

    /** Chamado depois de cada requisicao web autenticada (middleware do ambiente). */
    public static function sincronizar(): void
    {
        try {
            if (! app()->bound('session.store')) {
                return;
            }
            $sessao = session();
            if (! $sessao->isStarted()) {
                return;
            }

            $itens = $sessao->get(self::SESSAO_CUPOM);
            $temCupom = is_array($itens) && $itens !== [];
            $marcadoEm = (int) $sessao->get(self::SESSAO_MARCA, 0);

            if (! $temCupom) {
                if ($marcadoEm > 0) {
                    self::remover((string) $sessao->getId());
                    $sessao->forget(self::SESSAO_MARCA);
                }

                return;
            }

            if ($marcadoEm > 0 && (time() - $marcadoEm) < self::REFRESH_SEGUNDOS) {
                return;
            }

            $userId = auth()->id();
            if ($userId === null || ! self::tabelaExiste()) {
                return;
            }

            DB::table(self::TABELA)->upsert([[
                'sessao' => (string) $sessao->getId(),
                'user_id' => (int) $userId,
                'node_id' => self::node(),
                'atualizado_em' => now(),
            ]], ['sessao'], ['user_id', 'node_id', 'atualizado_em']);

            $sessao->put(self::SESSAO_MARCA, time());
        } catch (Throwable) {
            // nunca derruba a requisicao do operador
        }
    }

    /** Logout: o cupom da sessao deixa de existir. */
    public static function encerrarSessaoAtual(): void
    {
        try {
            if (app()->bound('session.store') && session()->isStarted()) {
                self::remover((string) session()->getId());
            }
        } catch (Throwable) {
        }
    }

    public static function remover(string $sessaoId): void
    {
        try {
            if ($sessaoId !== '' && self::tabelaExiste()) {
                DB::table(self::TABELA)->where('sessao', $sessaoId)->delete();
            }
        } catch (Throwable) {
        }
    }

    private static ?bool $tabela = null;

    private static function tabelaExiste(): bool
    {
        if (self::$tabela === true) {
            return true;
        }

        return self::$tabela = Schema::hasTable(self::TABELA);
    }

    private static function node(): ?string
    {
        $nome = gethostname();

        return is_string($nome) && $nome !== '' ? mb_substr($nome, 0, 64) : null;
    }
}
