<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Vendedor;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Rh\OperadorDoUsuario;
use App\Support\Erp\VendedorAtivoEmpresa;
use Illuminate\Support\Facades\Auth;

/**
 * Operador de caixa: sempre o vinculado ao usuário logado (RH → Operador).
 * Troca manual de operador no PDV foi removida (F3 virou Acesso Rápido).
 * Com "Solicitar vendedor a cada venda", o fechamento permite escolher o vendedor
 * da venda (ao lado do Cliente) — o operador da sessão não muda.
 */
trait ManagesPdvVendedor
{
    public const PDV_VENDEDOR_VENDA_SESSION = 'erp.pdv.vendedor_venda';

    public ?int $vendedorId = null;

    /** @var list<array{id: int, codigo: string, nome: string, busca: string}> */
    public array $vendedorVendaOpcoes = [];

    /** Vendedor da venda no fechamento (não altera o operador de caixa da sessão). */
    public ?int $finalizarVendedorId = null;

    public string $finalizarVendedorLabel = '';

    /** @var list<array{id: int, label: string}> */
    public array $finalizarVendedorOpcoes = [];

    protected function loadVendedorFromSession(): void
    {
        // Sem Operador no usuário logado não opera PDV (sem fallback LOJA).
        if (! $this->garantirOperadorDoUsuarioLogado(notify: false)) {
            $this->vendedorId = null;
            $this->vendedor = '';
            $this->persistVendedorToSession();

            return;
        }

        $sessionId = session('erp.pdv.vendedor_id');
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        if ($sessionId) {
            $vendedor = Vendedor::query()
                ->whereKey((int) $sessionId)
                ->where('ativo', true)
                ->first();

            if ($vendedor && $empresaId > 0
                && ! $vendedor->empresas()->where('empresas.id', $empresaId)->exists()) {
                $vendedor = null;
            }

            if ($vendedor) {
                $this->vendedorId = (int) $vendedor->id;
                $this->vendedor = mb_strtoupper((string) $vendedor->nome, 'UTF-8');
                $this->persistVendedorToSession();

                return;
            }
        }

        $this->aplicarVendedorDoUsuarioLogado();
    }

    /**
     * Garante Operador ativo vinculado ao usuário logado.
     * Sem vínculo: trava e orienta o cadastro.
     */
    protected function garantirOperadorDoUsuarioLogado(bool $notify = true): bool
    {
        $user = Auth::user();

        if (! $user) {
            if ($notify) {
                $this->notificarOperadorObrigatorio();
            }

            return false;
        }

        $vendedor = OperadorDoUsuario::vendedorAtivo(
            $user,
            (int) (ErpContext::currentEmpresaId() ?? 0) ?: null,
        );

        if (! $vendedor || ! $vendedor->ativo) {
            $this->vendedorId = null;
            $this->vendedor = '';
            $this->persistVendedorToSession();

            if ($notify) {
                $this->notificarOperadorObrigatorio();
            }

            return false;
        }

        return true;
    }

    protected function notificarOperadorObrigatorio(bool $voltarDashboard = false): void
    {
        $this->openPdvAcessoNegado(
            'Operador não vinculado ao usuário.',
            [
                'Não é possível abrir o caixa sem vínculo.',
                '1. Em <strong>RH → Funcionários</strong>, marque a aba <strong>Operador</strong> e vincule o usuário.',
                '2. Confira empresas/caixas em <strong>Permissões / Usuários</strong>.',
                '3. Confira PDV liberado e caixa.',
            ],
            $voltarDashboard,
            'Depois tente abrir o PDV novamente.',
        );
    }

    /**
     * Usa o Operador do usuário na empresa logada (RH → user_id + empresa; fallback users.vendedor_id).
     */
    protected function aplicarVendedorDoUsuarioLogado(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        $vendedor = OperadorDoUsuario::vendedorAtivo(
            $user,
            (int) (ErpContext::currentEmpresaId() ?? 0) ?: null,
        );

        if (! $vendedor || ! $vendedor->ativo) {
            return false;
        }

        $this->vendedorId = (int) $vendedor->id;
        $this->vendedor = mb_strtoupper((string) $vendedor->nome, 'UTF-8');
        $this->persistVendedorToSession();

        return true;
    }

    protected function persistVendedorToSession(): void
    {
        session([
            'erp.pdv.vendedor_id' => $this->vendedorId,
            'erp.pdv.vendedor' => $this->vendedor,
        ]);
    }

    /**
     * Abre a escolha de vendedor antes do fechamento (legado).
     * O fluxo atual coloca a seleção no próprio finalizar.
     */
    protected function abrirSelecaoVendedorDaVenda(): void
    {
        $this->esquecerVendedorDaVenda();
        $this->vendedorVendaOpcoes = $this->listarVendedoresAtivosDaEmpresa(
            (int) (ErpContext::currentEmpresaId() ?? 0),
        );
        $this->openPdvModal('vendedor_venda');

        if ($this->vendedorVendaOpcoes === []) {
            $this->notifyPdvError(
                'Nenhum vendedor ativo nesta empresa.',
                'Cadastre em RH um vendedor ativo, que efetua venda e está vinculado à empresa.',
            );
        }
    }

    public function confirmarVendedorDaVenda(int $vendedorId): void
    {
        if (! $this->aplicarVendedorSelecionadoNaVenda($vendedorId)) {
            return;
        }

        $this->vendedorVendaOpcoes = [];
        $this->resetFinalizarForm();
        $this->prepararVendedorNoFinalizar();
        $this->openPdvModal('finalizar');
        $this->dispatch('erp-pdv-focus-finalizar');
    }

    public function cancelarVendedorDaVenda(): void
    {
        $this->esquecerVendedorDaVenda();
        $this->vendedorVendaOpcoes = [];
        $this->activeModal = null;
        $this->dispatch('erp-pdv-focus-search');
    }

    /**
     * Combo do fechamento: troca só o vendedor da venda (operador de caixa permanece).
     */
    public function selecionarVendedorFinalizar(int $vendedorId): void
    {
        if (! EmpresaParametros::solicitarVendedorCadaVenda()) {
            return;
        }

        if (! $this->aplicarVendedorSelecionadoNaVenda($vendedorId)) {
            return;
        }

        $this->skipRender();
    }

    protected function aplicarVendedorSelecionadoNaVenda(int $vendedorId): bool
    {
        $vendedor = $this->buscarVendedorAtivoDaEmpresa($vendedorId);

        if ($vendedor === null) {
            $this->notifyPdvError('Selecione um vendedor ativo da empresa.');

            return false;
        }

        $rotulo = VendedorAtivoEmpresa::rotulo($vendedor);

        $this->finalizarVendedorId = (int) $vendedor->id;
        $this->finalizarVendedorLabel = $rotulo;

        session([
            self::PDV_VENDEDOR_VENDA_SESSION => [
                'id' => (int) $vendedor->id,
                'nome' => $rotulo,
            ],
        ]);

        return true;
    }

    /**
     * Preenche o campo Vendedor do finalizar: padrão = já vinculado; lista só se o parâmetro permitir troca.
     */
    protected function prepararVendedorNoFinalizar(): void
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $solicitar = EmpresaParametros::solicitarVendedorCadaVenda();

        $this->finalizarVendedorOpcoes = [];

        if ($solicitar) {
            $this->finalizarVendedorOpcoes = collect($this->listarVendedoresAtivosDaEmpresa($empresaId))
                ->map(static function (array $row): array {
                    $codigo = trim((string) ($row['codigo'] ?? ''));
                    $nome = trim((string) ($row['nome'] ?? ''));
                    $label = trim(($codigo !== '' ? $codigo.' - ' : '').$nome);

                    return [
                        'id' => (int) ($row['id'] ?? 0),
                        'label' => $label !== '' ? $label : 'VENDEDOR',
                    ];
                })
                ->filter(static fn (array $row): bool => $row['id'] > 0)
                ->values()
                ->all();
        }

        $preferidoId = (int) (session(self::PDV_VENDEDOR_VENDA_SESSION.'.id') ?? 0);
        if ($preferidoId <= 0) {
            $preferidoId = (int) ($this->vendedorId ?? 0);
        }

        if ($solicitar) {
            $vendedor = $this->buscarVendedorAtivoDaEmpresa($preferidoId);

            if ($vendedor !== null) {
                $this->aplicarVendedorSelecionadoNaVenda((int) $vendedor->id);

                return;
            }

            $this->finalizarVendedorId = null;
            $this->finalizarVendedorLabel = '';
            $this->esquecerVendedorDaVenda();

            return;
        }

        // Parâmetro desligado: mantém vendedor escolhido na barra; senão usa o operador.
        $preferidoVenda = $this->buscarVendedorAtivoDaEmpresa($preferidoId);

        if ($preferidoVenda !== null && $preferidoId !== (int) ($this->vendedorId ?? 0)) {
            $this->aplicarVendedorSelecionadoNaVenda((int) $preferidoVenda->id);

            return;
        }

        $operadorId = (int) ($this->vendedorId ?? 0);
        $operador = $this->buscarVendedorAtivoDaEmpresa($operadorId);
        $this->finalizarVendedorId = $operadorId > 0 ? $operadorId : null;
        $this->finalizarVendedorLabel = $operador !== null
            ? VendedorAtivoEmpresa::rotulo($operador)
            : ($this->vendedor !== '' ? mb_strtoupper($this->vendedor, 'UTF-8') : '—');
    }

    public function getPdvSolicitarVendedorCadaVendaProperty(): bool
    {
        return EmpresaParametros::solicitarVendedorCadaVenda();
    }

    protected function esquecerVendedorDaVenda(): void
    {
        session()->forget(self::PDV_VENDEDOR_VENDA_SESSION);
        $this->finalizarVendedorId = null;
        $this->finalizarVendedorLabel = '';
    }

    /**
     * Após concluir/cancelar cupom: com "solicitar a cada venda" limpa a escolha;
     * sem o parâmetro, mantém o vendedor da venda (session + props) para a próxima.
     * Nunca altera o operador de caixa ($vendedorId).
     */
    protected function sincronizarVendedorDaVendaAposLimparCupom(): void
    {
        if (EmpresaParametros::solicitarVendedorCadaVenda()) {
            $this->esquecerVendedorDaVenda();

            return;
        }

        $id = (int) ($this->finalizarVendedorId
            ?? session(self::PDV_VENDEDOR_VENDA_SESSION.'.id')
            ?? 0);

        if ($id > 0 && $this->aplicarVendedorSelecionadoNaVenda($id)) {
            return;
        }

        // Sem escolha válida: cai no operador só como rótulo da próxima venda.
        $operadorId = (int) ($this->vendedorId ?? 0);
        if ($operadorId > 0 && $this->aplicarVendedorSelecionadoNaVenda($operadorId)) {
            return;
        }

        $this->esquecerVendedorDaVenda();
    }

    /**
     * @return array{id: ?int, nome: ?string}
     */
    protected function snapshotVendedorDaVendaParaEspera(): array
    {
        $id = (int) ($this->finalizarVendedorId
            ?? session(self::PDV_VENDEDOR_VENDA_SESSION.'.id')
            ?? 0);

        if ($id <= 0) {
            return ['id' => null, 'nome' => null];
        }

        $vendedor = $this->buscarVendedorAtivoDaEmpresa($id);

        return [
            'id' => $id,
            'nome' => $vendedor !== null
                ? VendedorAtivoEmpresa::rotulo($vendedor)
                : (string) ($this->finalizarVendedorLabel ?: session(self::PDV_VENDEDOR_VENDA_SESSION.'.nome') ?: ''),
        ];
    }

    protected function restaurarVendedorDaVendaDaEspera(mixed $payload): void
    {
        if (! is_array($payload)) {
            return;
        }

        $id = (int) ($payload['id'] ?? 0);

        if ($id <= 0) {
            return;
        }

        if ($this->aplicarVendedorSelecionadoNaVenda($id)) {
            return;
        }

        // Snapshot antigo / vendedor inativo: restaura rótulo sem forçar operador.
        $this->finalizarVendedorId = $id;
        $this->finalizarVendedorLabel = mb_strtoupper(trim((string) ($payload['nome'] ?? '')), 'UTF-8');
        session([
            self::PDV_VENDEDOR_VENDA_SESSION => [
                'id' => $id,
                'nome' => $this->finalizarVendedorLabel,
            ],
        ]);
    }

    /**
     * Vendedor gravado em pdv_vendas.
     * Prefere o escolhido na barra/fechamento; senão o operador de caixa.
     *
     * @return array{id: ?int, nome: ?string}
     */
    protected function vendedorParaGravarNaVenda(): array
    {
        $id = (int) ($this->finalizarVendedorId ?? session(self::PDV_VENDEDOR_VENDA_SESSION.'.id') ?? 0);
        $vendedor = $id > 0 ? $this->buscarVendedorAtivoDaEmpresa($id) : null;

        if ($vendedor !== null) {
            return [
                'id' => (int) $vendedor->id,
                'nome' => VendedorAtivoEmpresa::rotulo($vendedor),
            ];
        }

        return [
            'id' => $this->vendedorId,
            'nome' => $this->vendedor,
        ];
    }

    protected function vendedorDaVendaConfirmado(): bool
    {
        if (! EmpresaParametros::solicitarVendedorCadaVenda()) {
            return true;
        }

        $id = (int) ($this->finalizarVendedorId ?? session(self::PDV_VENDEDOR_VENDA_SESSION.'.id') ?? 0);

        return $this->buscarVendedorAtivoDaEmpresa($id) !== null;
    }

    protected function buscarVendedorAtivoDaEmpresa(int $vendedorId): ?Vendedor
    {
        if ($vendedorId <= 0) {
            return null;
        }

        return VendedorAtivoEmpresa::buscar(
            (int) (ErpContext::currentEmpresaId() ?? 0),
            $vendedorId,
        );
    }

    /**
     * @return list<array{id: int, codigo: string, nome: string, busca: string}>
     */
    protected function listarVendedoresAtivosDaEmpresa(int $empresaId): array
    {
        return VendedorAtivoEmpresa::listar($empresaId);
    }
}
