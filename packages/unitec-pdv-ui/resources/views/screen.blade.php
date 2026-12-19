{{--
    Tela completa do PDV (miolo + modais sob demanda).
    FONTE ÚNICA: ERP e PDV offline incluem este arquivo.
    Contratos de $this-> seguem o PDV do ERP (activeModal, overlays, finalizar…).
    Hot path do bip: não renderizar modais fechados (includeWhen).
--}}
@include('pdvui::partials.main')

@php
    $modal = $this->activeModal ?? null;
@endphp

@includeWhen($modal === 'options', 'pdvui::modals.options')
@includeWhen($modal === 'menu_fiscal', 'pdvui::modals.menu-fiscal')
@includeWhen($modal === 'menu_fiscal_identificacao', 'pdvui::modals.menu-fiscal-identificacao')
@includeWhen($modal === 'menu_fiscal_exportacao_xml', 'pdvui::modals.menu-fiscal-exportacao-xml')
@includeWhen($modal === 'menu_fiscal_registros', 'pdvui::modals.menu-fiscal-registros')
@includeWhen($modal === 'menu_fiscal_dav', 'pdvui::modals.menu-fiscal-dav')
@includeWhen($modal === 'resumo', 'pdvui::modals.resumo-caixa')
@includeWhen($modal === 'sangria', 'pdvui::modals.sangria')
@includeWhen($modal === 'suprimento', 'pdvui::modals.suprimento')
@includeWhen(in_array($modal, ['abrir_caixa', 'fechar_caixa'], true), 'pdvui::modals.caixa')
@includeWhen($modal === 'acesso_negado', 'pdvui::modals.acesso-negado')
@includeWhen($this->fechamentoMoedasModalOpen ?? false, 'pdvui::modals.contar-moedas')
@includeWhen($modal === 'vendas_espera', 'pdvui::modals.vendas-espera')
@includeWhen($modal === 'suspender_venda', 'pdvui::modals.suspender-venda')
{{-- Acesso Rápido (F3): sempre montado — abre/troca aba sem remorph do PDV --}}
<livewire:erp.pdv-acesso-rapido-modal wire:key="erp-pdv-acesso-rapido-modal" />
@includeWhen($modal === 'finalizar', 'pdvui::modals.finalizar')
@include('pdvui::fiscal-progress')

@if ($this->pdvConfirmImprimirPosVenda ?? false)
    <div class="erp-pdv-modal erp-pdv-modal--centered erp-pdv-imprimir-pos-venda" role="dialog" aria-labelledby="erp-pdv-imprimir-pos-venda-title">
        <div class="erp-pdv-modal__backdrop" wire:click="confirmImprimirPosVenda(false)"></div>
        <div class="erp-pdv-modal__window erp-pdv-modal__window--small">
            <header class="erp-pdv-modal__header">
                <h2 id="erp-pdv-imprimir-pos-venda-title">Impressão</h2>
            </header>
            <div class="erp-pdv-modal__body">
                <p class="erp-pdv-modal__confirm-text">
                    Deseja imprimir o documento?
                </p>
            </div>
            <footer class="erp-pdv-modal__footer">
                <button type="button" wire:click="confirmImprimirPosVenda(true)" class="erp-pdv-modal__btn" id="erp-pdv-imprimir-pos-venda-sim">Sim</button>
                <button type="button" wire:click="confirmImprimirPosVenda(false)" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" id="erp-pdv-imprimir-pos-venda-nao">Não</button>
            </footer>
        </div>
    </div>
@endif

@if ($this->pdvConfirmImprimirResumoCaixa ?? false)
    <div class="erp-pdv-modal erp-pdv-modal--centered erp-pdv-imprimir-resumo-caixa" role="dialog" aria-modal="true" aria-labelledby="erp-pdv-imprimir-resumo-caixa-title">
        <div class="erp-pdv-modal__backdrop" wire:click="confirmImprimirResumoCaixa(false)"></div>
        <div class="erp-pdv-modal__window erp-pdv-modal__window--small">
            <header class="erp-pdv-modal__header">
                <h2 id="erp-pdv-imprimir-resumo-caixa-title">Caixa fechado</h2>
            </header>
            <div class="erp-pdv-modal__body">
                <p class="erp-pdv-modal__confirm-text">
                    Deseja imprimir o resumo do fechamento do caixa?
                </p>
            </div>
            <footer class="erp-pdv-modal__footer">
                <button type="button" wire:click="confirmImprimirResumoCaixa(true)" wire:loading.attr="disabled" class="erp-pdv-modal__btn" id="erp-pdv-imprimir-resumo-caixa-sim"><kbd>S</kbd> Sim</button>
                <button type="button" wire:click="confirmImprimirResumoCaixa(false)" wire:loading.attr="disabled" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" id="erp-pdv-imprimir-resumo-caixa-nao"><kbd>N</kbd> Não</button>
            </footer>
        </div>
    </div>
@endif

@includeWhen($modal === 'excluir_item', 'pdvui::modals.excluir-item')
@includeWhen($this->pdvConfirmCancelarVenda ?? false, 'pdvui::modals.cancelar-venda')
@includeWhen($modal === 'vendedor', 'pdvui::modals.vendedor')
@includeWhen($modal === 'vendedor_venda', 'pdvui::modals.vendedor-venda')
@includeWhen($modal === 'desconto_item', 'pdvui::modals.desconto-item')
@includeWhen($modal === 'grade', 'pdvui::modals.grade')
@includeWhen($modal === 'serial', 'pdvui::modals.serial')
@includeWhen($modal === 'busca_avancada', 'pdvui::modals.busca-avancada')
@includeWhen($modal === 'remover_itens', 'pdvui::modals.remover-itens')
@includeWhen($modal === 'autorizacao', 'pdvui::modals.autorizacao')
@includeWhen($modal === 'busca_preco', 'pdvui::modals.busca-preco')
@includeWhen($modal === 'importar_menu', 'pdvui::modals.importar-menu')
@includeWhen($modal === 'importar_pedido', 'pdvui::modals.importar-pedido')
@includeWhen($modal === 'importar', 'pdvui::modals.importar')
@includeWhen($modal === 'receber', 'pdvui::modals.receber')
@includeWhen($modal === 'reimprimir', 'pdvui::modals.reimprimir')
@includeWhen($modal === 'reimprimir_nfce', 'pdvui::modals.reimprimir-nfce')
@includeWhen($modal === 'consulta_venda', 'pdvui::modals.consulta-venda')
@includeWhen($modal === 'estorno_venda', 'pdvui::modals.estorno-venda')
@includeWhen(filled($this->pdvFiscalOverlayTipo ?? null), 'pdvui::modals.fiscal-mensagem')
@includeWhen($modal === 'tabela_preco', 'pdvui::modals.tabela-preco')
@includeWhen($modal === 'status_vendedor', 'pdvui::modals.status-vendedor')
@includeWhen($modal === 'status_estoque', 'pdvui::modals.status-estoque')
@includeWhen($modal === 'bloqueio' || ($this->pdvBloqueado ?? false), 'pdvui::modals.bloqueio')
{{-- Modal Sair: sempre no DOM (hidden) para abrir sem re-render do PDV. --}}
@include('pdvui::modals.sair')
@includeWhen(($this->produtoNaoEncontradoCodigo ?? null) !== null, 'pdvui::modals.produto-nao-encontrado')

@include('filament.components.erp.boleto-pos-documento')

{{-- Cadastros: ERP usa iframe Filament; offline pode injetar corpo local via slots/flags. --}}
{{-- Produtos no ERP: erp-pdv.js monta o iframe no clique e o destrói ao fechar (sem remorph do PDV). --}}
@if (! empty($this->productOverlayUrl ?? null))
    <div data-erp-pdv-product-overlay-host data-url="{{ $this->productOverlayUrl }}" wire:ignore></div>
@elseif (($this->overlayProductOpen ?? false) && view()->exists('livewire.pdv.cad-produto-body'))
    @include('livewire.pdv.cad-produto-body')
@endif

@if (($this->personOverlayMode ?? 'list') === 'create' && ($this->overlayPersonOpen ?? false))
    {{-- Cadastro rápido (+): overlay compartilhado; postMessage fica no erp-pdv.js (evita double-call). --}}
    @include('filament.components.erp.shared.person-create-overlay', [
        'listenMessage' => false,
    ])
@elseif ($this->overlayPersonOpen ?? false)
    @if (! empty($this->personOverlayUrl ?? null))
        @include('pdvui::overlays.iframe', [
            'title' => 'Cadastro de Clientes',
            'iframeUrl' => $this->personOverlayUrl,
            'type' => 'person',
        ])
    @elseif (view()->exists('livewire.pdv.cad-cliente-body'))
        @include('livewire.pdv.cad-cliente-body')
    @endif
@endif
