<?php

namespace App\Support\Erp\Pdv;

use App\Models\PdvCaixaSessao;
use App\Models\Terminal;
use Illuminate\Support\Collection;

/**
 * Sessões PDV ainda abertas de um terminal. Só consulta.
 */
final class PdvTerminalCaixaAberto
{
    /**
     * @return Collection<int, PdvCaixaSessao>
     */
    public function sessoes(int $terminalId): Collection
    {
        if ($terminalId <= 0) {
            return collect();
        }

        return PdvCaixaSessao::query()
            ->where('terminal_id', $terminalId)
            ->whereNull('fechado_em')
            ->orderBy('id')
            ->get(['id', 'user_id', 'caixa_conta_id', 'aberto_em']);
    }

    public function existe(int $terminalId): bool
    {
        return $this->sessoes($terminalId)->isNotEmpty();
    }

    public function mensagem(Terminal $terminal, string $acao): string
    {
        $sessoes = $this->sessoes((int) $terminal->id);
        $nome = trim((string) ($terminal->nome ?: 'este terminal'));
        $ids = $sessoes->map(fn (PdvCaixaSessao $sessao): string => '#'.$sessao->id)->implode(', ');
        $lista = $ids !== '' ? ' Sessão(ões) '.$ids.'.' : '';

        return 'Há caixa PDV aberto em '.$nome.'.'.$lista
            .' Feche o caixa no PDV (F2) antes de '.$acao.'. Nada foi alterado.';
    }
}
