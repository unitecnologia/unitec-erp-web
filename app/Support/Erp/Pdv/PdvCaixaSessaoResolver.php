<?php

namespace App\Support\Erp\Pdv;

use App\Models\CaixaConta;
use App\Models\PdvCaixaSessao;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sessão aberta do PDV por empresa + terminal + conta Caixa PDV.
 * Só lê e classifica. Não fecha, não grava e não escolhe entre duplicatas.
 */
final class PdvCaixaSessaoResolver
{
    public const NENHUMA = 'nenhuma';

    public const UNICA = 'unica';

    public const DUPLICADA = 'duplicada';

    public const LEGADA = 'legada';

    /** @var array<int, bool> */
    private array $contaOk = [];

    /**
     * @return array{estado: string, sessao: ?PdvCaixaSessao, sessoes: Collection<int, PdvCaixaSessao>}
     */
    public function classificar(int $empresaId, int $terminalId, int $caixaContaId, bool $travar = false): array
    {
        if ($empresaId <= 0 || $terminalId <= 0) {
            return $this->vazio();
        }

        if ($travar) {
            Terminal::query()
                ->where('empresa_id', $empresaId)
                ->whereKey($terminalId)
                ->lockForUpdate()
                ->first();
        }

        $query = PdvCaixaSessao::query()
            ->where('empresa_id', $empresaId)
            ->where('terminal_id', $terminalId)
            ->whereNull('fechado_em')
            ->orderBy('id');

        if ($travar) {
            $query->lockForUpdate();
        }

        $abertas = $query->get();
        $daConta = $abertas
            ->filter(fn (PdvCaixaSessao $sessao): bool => (int) $sessao->caixa_conta_id === $caixaContaId
                && $caixaContaId > 0
                && $this->contaOperacional($caixaContaId))
            ->values();

        if ($daConta->count() > 1) {
            return [
                'estado' => self::DUPLICADA,
                'sessao' => null,
                'sessoes' => $daConta,
            ];
        }

        if ($daConta->count() === 1) {
            return [
                'estado' => self::UNICA,
                'sessao' => $daConta->first(),
                'sessoes' => $daConta,
            ];
        }

        $legadas = $abertas
            ->filter(fn (PdvCaixaSessao $sessao): bool => ! $this->contaOperacional((int) ($sessao->caixa_conta_id ?? 0)))
            ->values();

        if ($legadas->isNotEmpty()) {
            return [
                'estado' => self::LEGADA,
                'sessao' => null,
                'sessoes' => $legadas,
            ];
        }

        return $this->vazio();
    }

    public function contaOperacional(int $caixaContaId): bool
    {
        if ($caixaContaId <= 0) {
            return false;
        }

        if (array_key_exists($caixaContaId, $this->contaOk)) {
            return $this->contaOk[$caixaContaId];
        }

        $conta = CaixaConta::query()
            ->whereKey($caixaContaId)
            ->where('ativo', true)
            ->first(['id', 'tipo', 'nome']);

        if (! $conta) {
            return $this->contaOk[$caixaContaId] = false;
        }

        $tipo = (string) ($conta->tipo ?? '');
        $nome = mb_strtoupper(trim((string) $conta->nome), 'UTF-8');

        return $this->contaOk[$caixaContaId] = in_array($tipo, [CaixaConta::TIPO_PDV, 'CAIXA', 'X'], true)
            && $nome !== CaixaConta::NOME_CAIXA_GERAL;
    }

    public function operadorPode(User $user, int $empresaId, int $terminalId, int $caixaContaId): bool
    {
        if ($empresaId <= 0 || $terminalId <= 0 || $caixaContaId <= 0 || ! $this->contaOperacional($caixaContaId)) {
            return false;
        }

        $terminal = Terminal::query()
            ->where('empresa_id', $empresaId)
            ->find($terminalId);

        if (! $terminal || ! $user->podeOperarPdvNoTerminal($terminal)) {
            return false;
        }

        if ($user->is_admin) {
            return true;
        }

        return DB::table('caixa_conta_user')
            ->where('user_id', $user->id)
            ->where('empresa_id', $empresaId)
            ->where('caixa_conta_id', $caixaContaId)
            ->exists();
    }

    /**
     * @param  array{estado: string, sessao: ?PdvCaixaSessao, sessoes: Collection<int, PdvCaixaSessao>}  $busca
     */
    public function mensagem(array $busca): string
    {
        $lista = $this->descrever($busca['sessoes']);

        if ($busca['estado'] === self::DUPLICADA) {
            return 'Há mais de uma sessão aberta para este caixa neste terminal. Nenhuma foi escolhida nem alterada: '.$lista;
        }

        if ($busca['estado'] === self::LEGADA) {
            return 'Há sessão aberta neste terminal sem Caixa PDV válido. Nenhuma foi escolhida nem alterada: '.$lista;
        }

        return '';
    }

    /**
     * @param  Collection<int, PdvCaixaSessao>  $sessoes
     */
    public function descrever(Collection $sessoes): string
    {
        if ($sessoes->isEmpty()) {
            return '';
        }

        $nomes = User::query()
            ->whereIn('id', $sessoes->pluck('user_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        return $sessoes->map(function (PdvCaixaSessao $sessao) use ($nomes): string {
            $nome = trim((string) ($nomes[$sessao->user_id] ?? ''));
            $quem = $nome !== '' ? $nome : 'usuário '.$sessao->user_id;
            $quando = $sessao->aberto_em ? $sessao->aberto_em->format('d/m/Y H:i') : '—';

            return '#'.$sessao->id.' · '.e($quem).' · '.$quando;
        })->implode('; ');
    }

    /**
     * @return array{estado: string, sessao: null, sessoes: Collection<int, PdvCaixaSessao>}
     */
    private function vazio(): array
    {
        return [
            'estado' => self::NENHUMA,
            'sessao' => null,
            'sessoes' => collect(),
        ];
    }
}
