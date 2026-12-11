<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Estoque;
use App\Support\Erp\ErpContext;
use App\Support\Erp\VendedorAtivoEmpresa;
use App\Support\Erp\VendedorEstoque;
use Filament\Notifications\Notification;

/**
 * Seleção na barra inferior do PDV: Vendedor (da venda), Estoque e Tabela.
 * Operador de caixa ($vendedorId) não é alterado pela troca de vendedor.
 */
trait ManagesPdvStatusBarSelects
{
    public const PDV_ESTOQUE_SESSION = 'erp.pdv.estoque_id';

    public ?int $pdvEstoqueId = null;

    public string $pdvEstoqueLabel = '';

    /** @var list<array{id: int, codigo: string, nome: string, label: string}> */
    public array $statusVendedorResults = [];

    public ?int $selectedStatusVendedorIndex = null;

    /** @var list<array{id: int, codigo: string, nome: string, label: string}> */
    public array $statusEstoqueResults = [];

    public ?int $selectedStatusEstoqueIndex = null;

    protected function loadPdvEstoqueFromSession(): void
    {
        $sessionId = (int) (session(self::PDV_ESTOQUE_SESSION) ?? 0);

        if ($sessionId > 0 && $this->aplicarPdvEstoqueSelecionado($sessionId, persist: false)) {
            return;
        }

        $this->aplicarEstoquePadraoDoOperador();
    }

    protected function aplicarEstoquePadraoDoOperador(): void
    {
        $resolvido = VendedorEstoque::fromVendedorId((int) ($this->vendedorId ?? 0) ?: null);
        $id = (int) ($resolvido['id'] ?? 0);

        if ($id > 0 && $this->aplicarPdvEstoqueSelecionado($id, persist: true)) {
            return;
        }

        $this->pdvEstoqueId = null;
        $this->pdvEstoqueLabel = '';
        session()->forget(self::PDV_ESTOQUE_SESSION);
    }

    public function openStatusVendedorModal(): void
    {
        if (! $this->caixaAberto) {
            $this->notifyPdvError('Caixa fechado.');

            return;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $this->statusVendedorResults = collect($this->listarVendedoresAtivosDaEmpresa($empresaId))
            ->map(static function (array $row): array {
                $codigo = trim((string) ($row['codigo'] ?? ''));
                $nome = trim((string) ($row['nome'] ?? ''));
                $label = trim(($codigo !== '' ? $codigo.' - ' : '').$nome);

                return [
                    'id' => (int) ($row['id'] ?? 0),
                    'codigo' => $codigo,
                    'nome' => $nome,
                    'label' => $label !== '' ? $label : 'VENDEDOR',
                ];
            })
            ->filter(static fn (array $row): bool => $row['id'] > 0)
            ->values()
            ->all();

        $atualId = (int) ($this->finalizarVendedorId
            ?? session('erp.pdv.vendedor_venda.id')
            ?? $this->vendedorId
            ?? 0);

        $this->selectedStatusVendedorIndex = 0;

        foreach ($this->statusVendedorResults as $index => $row) {
            if ((int) $row['id'] === $atualId) {
                $this->selectedStatusVendedorIndex = $index;
                break;
            }
        }

        if ($this->statusVendedorResults === []) {
            $this->notifyPdvError(
                'Nenhum vendedor ativo nesta empresa.',
                'Cadastre em RH um vendedor ativo, que efetua venda e está vinculado à empresa.',
            );

            return;
        }

        $this->openPdvModal('status_vendedor');
        $this->dispatch('erp-pdv-focus-status-vendedor');
    }

    public function selectStatusVendedorRow(int $index): void
    {
        if (! isset($this->statusVendedorResults[$index])) {
            return;
        }

        $this->selectedStatusVendedorIndex = $index;
        $this->skipRender();
    }

    public function confirmStatusVendedorAt(int $index): void
    {
        $this->selectStatusVendedorRow($index);
        $this->confirmStatusVendedor();
    }

    public function confirmStatusVendedor(): void
    {
        $index = $this->selectedStatusVendedorIndex;

        if ($index === null || ! isset($this->statusVendedorResults[$index])) {
            $this->notifyPdvError('Selecione um vendedor.');

            return;
        }

        $id = (int) ($this->statusVendedorResults[$index]['id'] ?? 0);

        if (! $this->aplicarVendedorSelecionadoNaVenda($id)) {
            return;
        }

        $this->statusVendedorResults = [];
        $this->selectedStatusVendedorIndex = null;
        $this->closePdvModal();

        Notification::make()
            ->title('Vendedor da venda alterado.')
            ->body($this->finalizarVendedorLabel)
            ->success()
            ->send();

        $this->dispatch('erp-pdv-focus-search');
    }

    public function cancelStatusVendedor(): void
    {
        $this->statusVendedorResults = [];
        $this->selectedStatusVendedorIndex = null;
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    /**
     * Estoque só pode mudar com cupom vazio (primeiro item trava até limpar/concluir/cancelar).
     */
    protected function pdvPodeAlterarEstoque(): bool
    {
        if (! $this->caixaAberto) {
            return false;
        }

        if (method_exists($this, 'cupomTemItens')) {
            return ! $this->cupomTemItens();
        }

        return ($this->cupomItens ?? []) === [];
    }

    public function openStatusEstoqueModal(): void
    {
        if (! $this->caixaAberto) {
            $this->notifyPdvError('Caixa fechado.');

            return;
        }

        if (! $this->pdvPodeAlterarEstoque()) {
            $this->notifyPdvError(
                'Estoque bloqueado.',
                'Com itens no cupom o estoque não pode ser alterado. Exclua todos os itens, conclua ou cancele a venda.',
            );

            return;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $this->statusEstoqueResults = $this->listarEstoquesAtivosDaEmpresa($empresaId);

        $atualId = (int) ($this->pdvEstoqueId ?? 0);
        $this->selectedStatusEstoqueIndex = 0;

        foreach ($this->statusEstoqueResults as $index => $row) {
            if ((int) $row['id'] === $atualId) {
                $this->selectedStatusEstoqueIndex = $index;
                break;
            }
        }

        if ($this->statusEstoqueResults === []) {
            $this->notifyPdvError(
                'Nenhum estoque ativo nesta empresa.',
                'Cadastre um estoque ativo em Cadastros → Estoques.',
            );

            return;
        }

        $this->openPdvModal('status_estoque');
        $this->dispatch('erp-pdv-focus-status-estoque');
    }

    public function selectStatusEstoqueRow(int $index): void
    {
        if (! $this->pdvPodeAlterarEstoque()) {
            return;
        }

        if (! isset($this->statusEstoqueResults[$index])) {
            return;
        }

        $this->selectedStatusEstoqueIndex = $index;
        $this->skipRender();
    }

    public function confirmStatusEstoqueAt(int $index): void
    {
        if (! $this->pdvPodeAlterarEstoque()) {
            $this->notifyPdvError(
                'Estoque bloqueado.',
                'Com itens no cupom o estoque não pode ser alterado. Exclua todos os itens, conclua ou cancele a venda.',
            );
            $this->cancelStatusEstoque();

            return;
        }

        $this->selectStatusEstoqueRow($index);
        $this->confirmStatusEstoque();
    }

    public function confirmStatusEstoque(): void
    {
        if (! $this->pdvPodeAlterarEstoque()) {
            $this->notifyPdvError(
                'Estoque bloqueado.',
                'Com itens no cupom o estoque não pode ser alterado. Exclua todos os itens, conclua ou cancele a venda.',
            );
            $this->cancelStatusEstoque();

            return;
        }

        $index = $this->selectedStatusEstoqueIndex;

        if ($index === null || ! isset($this->statusEstoqueResults[$index])) {
            $this->notifyPdvError('Selecione um estoque.');

            return;
        }

        $id = (int) ($this->statusEstoqueResults[$index]['id'] ?? 0);

        if (! $this->aplicarPdvEstoqueSelecionado($id, persist: true)) {
            $this->notifyPdvError('Estoque inválido ou inativo.');

            return;
        }

        $this->statusEstoqueResults = [];
        $this->selectedStatusEstoqueIndex = null;
        $this->closePdvModal();

        Notification::make()
            ->title('Estoque alterado.')
            ->body($this->pdvEstoqueLabel)
            ->success()
            ->send();

        $this->dispatch('erp-pdv-focus-search');
    }

    public function cancelStatusEstoque(): void
    {
        $this->statusEstoqueResults = [];
        $this->selectedStatusEstoqueIndex = null;
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    protected function aplicarPdvEstoqueSelecionado(int $estoqueId, bool $persist): bool
    {
        if ($estoqueId <= 0) {
            return false;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        $estoque = Estoque::query()
            ->whereKey($estoqueId)
            ->where('ativo', true)
            ->when($empresaId > 0, fn ($q) => $q->where('empresa_id', $empresaId))
            ->first();

        if (! $estoque) {
            return false;
        }

        $this->pdvEstoqueId = (int) $estoque->id;
        $this->pdvEstoqueLabel = mb_strtoupper($estoque->label(), 'UTF-8');

        if ($persist) {
            session([self::PDV_ESTOQUE_SESSION => (int) $estoque->id]);
        }

        return true;
    }

    /**
     * @return list<array{id: int, codigo: string, nome: string, label: string}>
     */
    protected function listarEstoquesAtivosDaEmpresa(int $empresaId): array
    {
        if ($empresaId <= 0) {
            return [];
        }

        return Estoque::query()
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nome'])
            ->map(static function (Estoque $estoque): array {
                $codigo = trim((string) ($estoque->codigo ?? ''));
                $nome = trim((string) ($estoque->nome ?? ''));

                return [
                    'id' => (int) $estoque->id,
                    'codigo' => $codigo,
                    'nome' => $nome,
                    'label' => mb_strtoupper($estoque->label(), 'UTF-8'),
                ];
            })
            ->all();
    }

    protected function statusBarVendedorLabel(): string
    {
        $id = (int) ($this->finalizarVendedorId
            ?? session('erp.pdv.vendedor_venda.id')
            ?? 0);

        if ($id > 0) {
            $vendedor = VendedorAtivoEmpresa::buscar(
                (int) (ErpContext::currentEmpresaId() ?? 0),
                $id,
            );

            if ($vendedor) {
                return VendedorAtivoEmpresa::rotulo($vendedor);
            }

            if (trim((string) ($this->finalizarVendedorLabel ?? '')) !== '') {
                return mb_strtoupper((string) $this->finalizarVendedorLabel, 'UTF-8');
            }
        }

        return '';
    }
}
