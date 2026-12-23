<?php

namespace App\Filament\Pages\Concerns;

use App\Livewire\Erp\PdvAcessoRapidoModal;
use App\Models\Product;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\PdvAcessoRapidoOpenGuard;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\Promocao\PromocaoPrecoService;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Ponte PDV ↔ Acesso Rápido isolado (Livewire).
 * Estado da grade fica no modal filho para não remorphar o PDV em F3/abas.
 */
trait ManagesPdvAcessoRapido
{
    /** Código local do navegador capturado antes de abrir o F3, inclusive quando vazio. */
    #[Locked]
    public ?string $pdvAcessoRapidoCodigoCampo = null;

    public function openPdvAcessoRapidoComCodigo(string $codigoCampo = '', int $openToken = 0): void
    {
        if (PdvAcessoRapidoOpenGuard::isRejected($openToken)) {
            $this->skipRender();

            return;
        }

        $this->openPdvModal('acesso_rapido');

        if ($this->caixaAberto && $this->activeModal === 'acesso_rapido') {
            PdvAcessoRapidoOpenGuard::rememberOpen($openToken);
            $this->pdvAcessoRapidoCodigoCampo = $codigoCampo;
        }
    }

    #[On('erp-pdv-acesso-rapido-closed')]
    public function onAcessoRapidoClosed(): void
    {
        PdvAcessoRapidoOpenGuard::rejectUntil();
        $this->pdvAcessoRapidoCodigoCampo = null;
        $this->js('window.__erpPdvArPendingOpen = false');

        if ($this->activeModal === 'acesso_rapido') {
            $this->activeModal = null;
        }

        $this->skipRender();
        $this->dispatch('erp-pdv-focus-search');
    }

    #[On('erp-pdv-acesso-rapido-lancar')]
    public function onAcessoRapidoLancar(int $productId, string $codigoCampo = '', int $openToken = 0): void
    {
        PdvAcessoRapidoOpenGuard::rejectUntil($openToken);

        // Captura da abertura do F3: string vazia é intencional (não herda qtd anterior).
        // Só usa o DOM do clique se a abertura ainda não gravou a captura.
        $fonteQtd = $this->pdvAcessoRapidoCodigoCampo ?? $codigoCampo;
        $this->pdvAcessoRapidoCodigoCampo = null;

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

        $quantidadeDigitada = $this->parsePdvQuantidadePrefix($fonteQtd);
        if (str_contains($fonteQtd, '*') && ($quantidadeDigitada === null || ! is_finite($quantidadeDigitada))) {
            $this->notifyPdvError('Quantidade inválida.');
            $this->skipRender();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        // Limpa só o valor capturado no F3. Não apaga bip/digitação nova no Código.
        $this->dispatch('erp-pdv-acesso-rapido-consumir-codigo', codigoCampo: $fonteQtd);

        // Limpa qtd/preço/tabela residual do lançamento anterior (evita preço errado no F3).
        $this->resetLaunchFlow();

        $codigo = trim((string) ($product->codigo_barras ?: $product->codigo ?: ''));
        $quantidade = $quantidadeDigitada ?? 1.0;

        if ($quantidadeDigitada !== null) {
            $this->pdvLaunchQtd = ErpMoney::formatBr($quantidadeDigitada, 3);
            $pos = strpos(trim($fonteQtd), '*');
            $qtyPart = $pos !== false ? substr(trim($fonteQtd), 0, $pos) : (string) $quantidadeDigitada;
            $this->pdvSearch = $qtyPart.'*'.$codigo;
        } else {
            $this->pdvSearch = $codigo;
        }

        // No lançamento direto do F3, o mesmo Product passa pela resolução do
        // preço e pelas validações oficiais. Carrega overlay e promoção uma vez
        // nesta requisição, usando os mesmos loaders do catálogo do Acesso Rápido.
        // Não altera as regras de preço e não reaproveita dados de outra venda.
        if ($this->pdvCaixaRapido
            && ! $product->is_grade
            && ! $product->preco_variavel
            && ! $product->usa_imei
            && ! ($product->usa_tab_preco ?? false)
            && ! $product->produto_pesado) {
            $empresaId = (int) (session('erp_empresa_id') ?? 0);
            if ($empresaId > 0) {
                $products = $product->newCollection([$product]);
                app(ProductEmpresaPrecoService::class)->hidratarLote($products, $empresaId);
                app(PromocaoPrecoService::class)->hidratarLote($products, $empresaId);
            }
        }

        $preco = $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);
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

    public function fecharAcessoRapido(int $openToken = 0): void
    {
        PdvAcessoRapidoOpenGuard::rejectUntil($openToken);
        $this->pdvAcessoRapidoCodigoCampo = null;
        $this->js('window.__erpPdvArPendingOpen = false');
        $this->dispatch('erp-pdv-acesso-rapido-close')->to(PdvAcessoRapidoModal::class);
        $this->activeModal = null;
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-search');
    }

    protected function openAcessoRapidoModalIsolado(): void
    {
        $this->pdvAcessoRapidoCodigoCampo = null;
        $this->activeModal = 'acesso_rapido';
        $this->dispatch('erp-pdv-acesso-rapido-open')->to(PdvAcessoRapidoModal::class);
        $this->dispatch('erp-pdv-modal-opened', modal: 'acesso_rapido');
        $this->skipRender();
    }
}
