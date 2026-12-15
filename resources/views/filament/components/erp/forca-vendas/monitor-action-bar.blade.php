@php
    $actionWire = $actionWirePrefix ?? '';
    // Barra segue só checkboxes; destaque azul não mostra ações do pedido.
    $temMarcados = count($this->selecionados) > 0;
    $telaVendaBtn = $this->telaVendaEstado;
    $nfeBtn = $temMarcados ? $this->nfeEmitirEstado : null;
    $nfeAbrirBtn = $temMarcados ? $this->nfeAbrirEstado : null;
    $nfceBtn = $temMarcados ? $this->nfceEmitirEstado : null;
    $faturarBtn = $temMarcados ? $this->faturarEstado : null;
    $reabrirBtn = $temMarcados ? $this->reabrirEstado : null;
    // Só administrador e só com um pedido EM EDIÇÃO NO FV marcado (senão null: botão oculto).
    $liberarFvBtn = $temMarcados ? $this->liberarEdicaoFvEstado : null;
    $enviarBtn = $temMarcados ? $this->enviarEstado : null;
    $imprimirBtn = $temMarcados ? $this->imprimirEstado : null;
    $cancelarBtn = $temMarcados ? $this->cancelarEstado : null;
@endphp
<div class="erp-nfe-actions erp-fv-mon-actions">
    @if ($temMarcados)
        <button
            type="button"
            wire:click="{{ $actionWire }}openEmailModal"
            class="erp-nfe-actions__btn"
            data-erp-key="F9"
            @disabled(! ($enviarBtn['enabled'] ?? false))
            title="{{ $enviarBtn['title'] ?? 'Enviar DAV e documentos por e-mail ou WhatsApp' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 6h16v12H4z"/>
                    <path d="m4 7 8 6 8-6"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Enviar</span>
        </button>
        <button
            type="button"
            wire:click="{{ $actionWire }}imprimirSelecionados"
            class="erp-nfe-actions__btn"
            @disabled(! ($imprimirBtn['enabled'] ?? false))
            title="{{ $imprimirBtn['title'] ?? 'Imprimir DAV dos pedidos marcados' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M6 9V3h12v6"/>
                    <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>
                    <rect x="6" y="14" width="12" height="7" rx="1"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Imprimir</span>
        </button>
        <button type="button" class="erp-nfe-actions__btn" disabled title="Em breve">
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">
                    <path d="M4 5v14M8 5v14M11 5v14M14 5v14M17 5v14M20 5v14"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Gerar Boleto</span>
        </button>
    @endif
    <button
        type="button"
        wire:click="{{ $actionWire }}telaVenda"
        class="erp-nfe-actions__btn"
        @disabled(! ($telaVendaBtn['enabled'] ?? false))
        title="{{ $telaVendaBtn['title'] ?? '' }}"
    >
        <span class="erp-nfe-actions__icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="9" cy="20" r="1.4"/>
                <circle cx="18" cy="20" r="1.4"/>
                <path d="M2 3h2l2.4 12.2a2 2 0 0 0 2 1.6h8.7a2 2 0 0 0 2-1.6L23 7H6"/>
            </svg>
        </span>
        <span class="erp-nfe-actions__label">Tela de Venda</span>
    </button>
    @if ($temMarcados)
        <button
            type="button"
            wire:click="{{ $actionWire }}emitirNfeDoBotao"
            @class([
                'erp-nfe-actions__btn',
                'erp-fv-mon-actions__btn--lote' => ($nfeBtn['mode'] ?? '') === 'lote' && ! ($nfeBtn['warning'] ?? false),
                'is-warning' => (bool) ($nfeBtn['warning'] ?? false),
            ])
            @disabled(! ($nfeBtn['enabled'] ?? false) || $this->nfeLoteProgressOpen)
            title="{{ $nfeBtn['title'] ?? '' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>
                    <path d="M14 3v5h5"/>
                    <path d="M9 13h6M9 17h4"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">{{ $nfeBtn['label'] ?? 'Emitir NF-e' }}</span>
        </button>
        <button
            type="button"
            wire:click="{{ $actionWire }}abrirNfeAbertaDoBotao"
            class="erp-nfe-actions__btn"
            @disabled(! ($nfeAbrirBtn['enabled'] ?? false))
            title="{{ $nfeAbrirBtn['title'] ?? 'Reabrir NF-e aberta existente' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>
                    <path d="M14 3v5h5"/>
                    <path d="M12 11v6M9 14h6"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">{{ $nfeAbrirBtn['label'] ?? 'Abrir NF-e' }}</span>
        </button>
        <button
            type="button"
            wire:click="{{ $actionWire }}emitirNfceDoBotao"
            class="erp-nfe-actions__btn"
            @disabled(! ($nfceBtn['enabled'] ?? false) || ($this->nfceImprimirConfirmOpen ?? false) || ($this->nfceTransmitindo ?? false))
            title="{{ $nfceBtn['title'] ?? 'Emitir NFC-e do pedido faturado' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 3v18l2-1 2 1 2-1 2 1 2-1 2 1V3l-2 1-2-1-2 1-2-1-2 1z"/>
                    <path d="M9 8h6M9 12h6"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">{{ $nfceBtn['label'] ?? 'Emitir NFC-e' }}</span>
        </button>

        <button
            type="button"
            wire:click="{{ $actionWire }}pedirCancelarSelecionados"
            class="erp-nfe-actions__btn"
            @disabled(! ($cancelarBtn['enabled'] ?? false))
            title="{{ $cancelarBtn['title'] ?? 'Cancelar pedidos selecionados' }}"
        >
            <span class="erp-nfe-actions__icon erp-nfe-actions__icon--cancel">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M6 6l12 12M18 6 6 18"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Cancelar</span>
        </button>
        <button
            type="button"
            wire:click="{{ $actionWire }}reabrirPedido"
            class="erp-nfe-actions__btn"
            @disabled(! ($reabrirBtn['enabled'] ?? false))
            title="{{ $reabrirBtn['title'] ?? '' }}"
        >
            <span class="erp-nfe-actions__icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M3 12a9 9 0 1 0 2.6-6.4L3 8"/>
                    <path d="M3 3v5h5"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Reabrir</span>
        </button>
        @if ($liberarFvBtn)
            <button
                type="button"
                wire:click="{{ $actionWire }}liberarEdicaoFv"
                wire:confirm="Liberar a edição deste pedido no Força de Vendas? O aparelho perde o bloqueio e a edição ainda não enviada será descartada. A liberação fica registrada no histórico."
                class="erp-nfe-actions__btn is-warning"
                title="{{ $liberarFvBtn['title'] }}"
            >
                <span class="erp-nfe-actions__icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="5" y="11" width="14" height="9" rx="2"/>
                        <path d="M8 11V8a4 4 0 0 1 7.5-2"/>
                    </svg>
                </span>
                <span class="erp-nfe-actions__label">Liberar edição FV</span>
            </button>
        @endif
        <button
            type="button"
            wire:click="{{ $actionWire }}faturarSelecionados"
            class="erp-nfe-actions__btn"
            @disabled(! ($faturarBtn['enabled'] ?? false))
            title="{{ $faturarBtn['title'] ?? '' }}"
        >
            <span class="erp-nfe-actions__icon erp-nfe-actions__icon--new">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 13l4 4L19 7"/>
                </svg>
            </span>
            <span class="erp-nfe-actions__label">Faturar</span>
        </button>
    @endif

    <button type="button" wire:click="{{ $actionWire }}closeScreen" class="erp-nfe-actions__btn erp-nfe-actions__btn--close">
        <span class="erp-nfe-actions__icon erp-nfe-actions__icon--close">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                <path d="M16 17l5-5-5-5"/>
                <path d="M21 12H9"/>
            </svg>
        </span>
        <span class="erp-nfe-actions__label">Sair</span>
    </button>
</div>
