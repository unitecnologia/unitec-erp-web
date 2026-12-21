<?php

namespace App\Support\Erp\Pdv;

use App\Models\PdvCaixaSessao;
use App\Models\Terminal;
use App\Models\User;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Collection;

/**
 * Lista sessões PDV abertas da empresa para o administrador.
 * Classifica órfã / abandonada / em operação. Não fecha nada.
 */
final class PdvCaixaSessaoAdminConsulta
{
    public const ORFA = 'orfa';

    public const ABANDONADA = 'abandonada';

    public const OPERACAO = 'operacao';

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listarAbertas(int $empresaId): Collection
    {
        if ($empresaId <= 0) {
            return collect();
        }

        $sessoes = PdvCaixaSessao::query()
            ->with([
                'user:id,name',
                'terminal:id,nome,ativo,pdv_habilitado,empresa_id',
                'caixaConta:id,nome',
            ])
            ->where('empresa_id', $empresaId)
            ->whereNull('fechado_em')
            ->orderBy('id')
            ->get();

        return $sessoes->map(fn (PdvCaixaSessao $sessao): array => $this->linha($sessao))->values();
    }

    public function sessaoDaEmpresa(int $sessaoId, int $empresaId): ?PdvCaixaSessao
    {
        if ($sessaoId <= 0 || $empresaId <= 0) {
            return null;
        }

        return PdvCaixaSessao::query()
            ->with(['user:id,name', 'terminal', 'caixaConta:id,nome'])
            ->where('empresa_id', $empresaId)
            ->whereKey($sessaoId)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function linha(PdvCaixaSessao $sessao): array
    {
        $classe = $this->classificar($sessao);
        $terminal = $sessao->terminal;
        $aberto = $sessao->aberto_em
            ? ErpTimezone::toLocal($sessao->aberto_em)->format('d/m/Y H:i')
            : '—';

        return [
            'id' => (int) $sessao->id,
            'classe' => $classe,
            'classe_label' => $this->rotuloClasse($classe),
            'pode_encerrar' => $sessao->fechado_em === null,
            'terminal' => $this->nomeTerminal($sessao, $terminal),
            'usuario' => trim((string) ($sessao->user?->name ?? '')) ?: 'usuário '.$sessao->user_id,
            'conta' => trim((string) ($sessao->caixaConta?->nome ?? '')) ?: '—',
            'aberto_em' => $aberto,
            'saldo_total' => ErpMoney::formatBr($sessao->saldoTotal()),
            'saldo_dinheiro' => ErpMoney::formatBr($sessao->saldoDinheiro()),
            'saldo_dinheiro_raw' => $sessao->saldoDinheiro(),
            'motivo' => $this->motivo($classe, $terminal),
        ];
    }

    public function classificar(PdvCaixaSessao $sessao): string
    {
        $terminalId = (int) ($sessao->terminal_id ?? 0);
        if ($terminalId <= 0) {
            return self::ORFA;
        }

        $terminal = $sessao->relationLoaded('terminal')
            ? $sessao->terminal
            : Terminal::query()->find($terminalId);

        if (! $terminal) {
            return self::ORFA;
        }

        if (! (bool) ($terminal->ativo ?? true) || ! $terminal->pdvHabilitadoNoTerminal()) {
            return self::ABANDONADA;
        }

        return self::OPERACAO;
    }

    public function adminPodeEncerrar(User $user, PdvCaixaSessao $sessao): bool
    {
        return $user->is_admin && $sessao->fechado_em === null;
    }

    private function rotuloClasse(string $classe): string
    {
        return match ($classe) {
            self::ORFA => 'Órfã',
            self::ABANDONADA => 'Abandonada',
            default => 'Em operação',
        };
    }

    private function nomeTerminal(PdvCaixaSessao $sessao, ?Terminal $terminal): string
    {
        if ($terminal) {
            return trim((string) $terminal->nome) ?: 'terminal '.$terminal->id;
        }

        $terminalId = (int) ($sessao->terminal_id ?? 0);

        return $terminalId > 0 ? 'terminal '.$terminalId.' (excluído)' : 'sem terminal';
    }

    private function motivo(string $classe, ?Terminal $terminal): string
    {
        if ($classe === self::ORFA) {
            return 'O terminal desta sessão não existe mais. O administrador pode encerrar após confirmação e motivo.';
        }

        if ($classe === self::ABANDONADA) {
            $nome = trim((string) ($terminal?->nome ?? 'terminal'));

            return 'O terminal '.$nome.' está inativo ou com PDV desabilitado. O administrador pode encerrar após confirmação e motivo.';
        }

        return 'Sessão em terminal ativo. O administrador pode encerrar após confirmação e motivo; o PDV (F2) desse terminal continua disponível.';
    }
}
