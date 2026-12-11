<?php

namespace App\Filament\Pages\Concerns;

use App\Livewire\Erp\PdvAcessoRapidoModal;
use App\Models\Product;
use App\Support\Erp\ErpMoney;
use Filament\Notifications\Notification;
use Livewire\Attributes\On;

/**
 * Ponte PDV ↔ Acesso Rápido isolado (Livewire).
 * Estado da grade fica no modal filho para não remorphar o PDV em F3/abas.
 */
trait ManagesPdvAcessoRapido
{
    #[On('erp-pdv-acesso-rapido-closed')]
    public function onAcessoRapidoClosed(): void
    {
        if ($this->activeModal === 'acesso_rapido') {
            $this->activeModal = null;
        }

        $this->skipRender();
        $this->dispatch('erp-pdv-focus-search');
    }

    #[On('erp-pdv-acesso-rapido-lancar')]
    public function onAcessoRapidoLancar(int $productId): void
    {
        if ($this->activeModal === 'acesso_rapido') {
            $this->activeModal = null;
        }

        if ($this->mesaBloqueiaAlteracao()) {
            $this->skipRender();

            return;
        }

        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->warning()
                ->send();
            $this->skipRender();

            return;
        }

        $product = Product::query()->find($productId);

        if (! $product || ! $product->ativo) {
            Notification::make()
                ->title('Produto indisponível.')
                ->warning()
                ->send();
            $this->skipRender();

            return;
        }

        // Limpa qtd/preço/tabela residual do lançamento anterior (evita preço errado no F3).
        $this->resetLaunchFlow();

        $codigo = trim((string) ($product->codigo_barras ?: $product->codigo ?: ''));
        $preco = $this->pdvPriceService()->resolvePrecoVenda($product, 1.0);

        $this->pdvSearch = $codigo;
        $this->pdvSearchResults = [[
            'product_id' => (int) $product->id,
            'codigo' => $codigo !== '' ? $codigo : (string) ($product->codigo ?? ''),
            'descricao' => mb_strtoupper((string) $product->descricao, 'UTF-8'),
            'preco' => $preco,
            'estoque' => (float) $product->estoque,
            'unidade' => $product->unidade ?: 'UN',
            'localizacao' => filled($product->localizacao)
                ? mb_strtoupper((string) $product->localizacao, 'UTF-8')
                : '',
            'preco_variavel' => (bool) $product->preco_variavel,
            'produto_pesado' => (bool) $product->produto_pesado,
            'foto_url' => $product->fotoUrl(),
        ]];
        $this->selectedSearchIndex = 0;
        $this->pdvPendingLaunchProductId = (int) $product->id;
        $this->pdvLaunchPreco = ErpMoney::formatBr($preco);
        $this->proceedAfterProductSelected($product);
    }

    public function fecharAcessoRapido(): void
    {
        $this->dispatch('erp-pdv-acesso-rapido-close')->to(PdvAcessoRapidoModal::class);
        $this->activeModal = null;
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-search');
    }

    protected function openAcessoRapidoModalIsolado(): void
    {
        $this->activeModal = 'acesso_rapido';
        $this->dispatch('erp-pdv-acesso-rapido-open')->to(PdvAcessoRapidoModal::class);
        $this->dispatch('erp-pdv-modal-opened', modal: 'acesso_rapido');
        $this->skipRender();
    }
}
