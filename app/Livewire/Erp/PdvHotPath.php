<?php

namespace App\Livewire\Erp;

use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\PdvCaixaRapidoBipService;
use App\Support\Erp\Pdv\PdvConfig;
use App\Support\Erp\Pdv\PdvErpPolicy;
use App\Support\Erp\Pdv\PdvMesaSessao;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Hot path do bip: cupom + flash + scanner Livewire leve (fora do Filament Page).
 */
class PdvHotPath extends Component
{
    /** @var list<array<string, mixed>> */
    public array $cupomItens = [];

    public bool $caixaAberto = false;

    public bool $pdvCaixaRapido = true;

    public ?string $pdvFlashQtd = null;

    public ?string $pdvFlashPreco = null;

    public ?string $pdvFlashTotal = null;

    public ?string $pdvPreviewFotoUrl = null;

    public ?string $pdvPreviewProductName = null;

    public ?string $produtoNaoEncontradoCodigo = null;

    public int $produtoNaoEncontradoCount = 0;

    public ?int $selectedCupomIndex = null;

    /** Índice do último item lançado (destaque visual na grade). */
    public ?int $lastLancadoCupomIndex = null;

    public function mount(bool $caixaAberto = false): void
    {
        $this->caixaAberto = $caixaAberto;
        $this->pdvCaixaRapido = PdvConfig::make()->caixaRapido();
        $this->loadCupomFromSession();
    }

    #[On('erp-pdv-hot-sync-caixa')]
    public function syncCaixa(bool $aberto): void
    {
        $this->caixaAberto = $aberto;
    }

    #[On('erp-pdv-hot-reload-cupom')]
    public function reloadCupomFromSession(?int $ultimoIndex = null): void
    {
        $this->loadCupomFromSession();
        $this->pdvFlashQtd = null;
        $this->pdvFlashPreco = null;
        $this->pdvFlashTotal = null;

        $this->ajustarIndicesAoCupom();

        if ($ultimoIndex !== null && isset($this->cupomItens[$ultimoIndex])) {
            $this->lastLancadoCupomIndex = $ultimoIndex;
        }
    }

    protected function ajustarIndicesAoCupom(): void
    {
        if ($this->selectedCupomIndex !== null && ! isset($this->cupomItens[$this->selectedCupomIndex])) {
            $this->selectedCupomIndex = $this->cupomItens === []
                ? null
                : min($this->selectedCupomIndex, count($this->cupomItens) - 1);
        }

        if ($this->lastLancadoCupomIndex !== null && ! isset($this->cupomItens[$this->lastLancadoCupomIndex])) {
            $this->lastLancadoCupomIndex = $this->cupomItens === []
                ? null
                : min($this->lastLancadoCupomIndex, count($this->cupomItens) - 1);
        }
    }

    #[On('erp-pdv-hot-set-selection')]
    public function setCupomSelection(?int $index): void
    {
        $this->selectedCupomIndex = ($index !== null && isset($this->cupomItens[$index]))
            ? $index
            : null;
    }

    public function handlePdvSearchEnter(?string $codigo = null, string $tipoCodigo = PdvCaixaRapidoBipService::TIPO_BARRAS): void
    {
        $code = is_string($codigo) ? $codigo : '';
        $tipo = PdvCaixaRapidoBipService::normalizarTipoCodigo($tipoCodigo);

        // Fora do Caixa Rápido, mesa aguardando fechamento ou PDV desabilitado no terminal:
        // delega ao PDV page (mesmas regras/modais/bloqueios).
        if (
            ! $this->pdvCaixaRapido
            || (trim($code) !== '' && PdvMesaSessao::aguardando())
            || ! PdvErpPolicy::terminalPermitePdv()
        ) {
            $this->delegateToParent($code, $tipo);

            return;
        }

        // A sessão é o cupom do servidor: F6, delegações e outra aba alteram só ela.
        // Usar a cópia do snapshot aqui ressuscitaria itens já removidos.
        $this->loadCupomFromSession();
        $this->ajustarIndicesAoCupom();

        $result = PdvCaixaRapidoBipService::make()->handle(
            $code,
            $this->cupomItens,
            $this->caixaAberto,
            $tipo,
        );

        if ($result['status'] === 'caixa_fechado') {
            $this->dispatch('erp-pdv-hot-delegate', codigo: $code, tipoCodigo: $tipo);

            return;
        }

        if ($result['status'] === 'empty') {
            if ($this->produtoNaoEncontradoCodigo !== null) {
                $this->dispatch('erp-pdv-focus-search');

                return;
            }

            $this->dispatch('erp-pdv-hot-empty-enter');

            return;
        }

        if ($result['status'] === 'delegate') {
            $this->delegateToParent($code, $tipo);

            return;
        }

        if ($result['status'] === 'not_found') {
            $termo = mb_strtoupper(trim($code), 'UTF-8');
            $this->produtoNaoEncontradoCodigo = $termo !== '' ? $termo : '—';
            $this->produtoNaoEncontradoCount++;
            $this->dispatch('erp-pdv-erro-beep');
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        // added
        $this->cupomItens = $result['cupom'];
        $this->lastLancadoCupomIndex = isset($result['cupom_index']) ? (int) $result['cupom_index'] : null;
        $this->pdvFlashQtd = $result['flash']['qtd'];
        $this->pdvFlashPreco = $result['flash']['preco'];
        $this->pdvFlashTotal = $result['flash']['total'];
        $this->pdvPreviewProductName = $result['preview_name'];
        $this->pdvPreviewFotoUrl = $result['preview_foto'];

        session(['erp.pdv.cupom' => $this->cupomItens]);

        $mesaStatus = PdvMesaSessao::sincronizarCupom(array_values($this->cupomItens));
        if ($mesaStatus === PdvMesaSessao::PERDIDA) {
            $this->dispatch('erp-pdv-mesa-reserva-perdida');
        } elseif ($mesaStatus === PdvMesaSessao::MUDOU) {
            $this->dispatch('erp-pdv-mesas-poll');
        }

        $this->dispatch('erp-pdv-item-added');
        $this->dispatch('erp-pdv-beep');
        if (filled($result['produto_nome'])) {
            $this->dispatch('erp-pdv-produto-confirmado', nome: $result['produto_nome']);
        }
        $this->dispatch('erp-pdv-focus-search');

        $this->js(<<<'JS'
            window.__erpPdvForceSearchFocusUntil = Date.now() + 4500;
            window.dispatchEvent(new CustomEvent('erp-pdv-refocus-search'));
        JS);
    }

    public function fecharProdutoNaoEncontrado(): void
    {
        $this->produtoNaoEncontradoCodigo = null;
        $this->produtoNaoEncontradoCount = 0;
        $this->dispatch('erp-pdv-focus-search');
    }

    public function selectCupomItem(int $index): void
    {
        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->selectedCupomIndex = $index;
        // Seleção/desconto ficam no page; só avisa o pai.
        $this->dispatch('erp-pdv-hot-select-cupom', index: $index);
    }

    public function requestExcluirCupomItem(int $index): void
    {
        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->selectedCupomIndex = $index;
        $this->dispatch('erp-pdv-hot-excluir-cupom', index: $index);
    }

    public function abrirDescontoItem(int $index): void
    {
        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->dispatch('erp-pdv-hot-desconto-item', index: $index);
    }

    public function getCupomTotalProperty(): string
    {
        $total = collect($this->cupomItens)->sum(fn (array $item): float => (float) ($item['total'] ?? 0));

        return ErpMoney::formatBr((float) $total);
    }

    public function formatCupomQuantidade(float $quantidade): string
    {
        return fmod($quantidade, 1.0) === 0.0
            ? (string) (int) $quantidade
            : number_format($quantidade, 3, ',', '');
    }

    public function render(): View
    {
        $mesa = PdvMesaSessao::atual();

        return view('livewire.erp.pdv-hot-path', [
            'mesaAberta' => $mesa !== null && ! $mesa['aguardando'],
        ]);
    }

    protected function loadCupomFromSession(): void
    {
        $stored = session('erp.pdv.cupom', []);
        $this->cupomItens = is_array($stored) ? $stored : [];
    }

    protected function delegateToParent(string $codigo, string $tipoCodigo = PdvCaixaRapidoBipService::TIPO_BARRAS): void
    {
        $this->dispatch('erp-pdv-hot-delegate', codigo: $codigo, tipoCodigo: $tipoCodigo);
    }
}
