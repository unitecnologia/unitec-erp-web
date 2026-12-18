/**
 * Tela de Venda — proteção de navegação SPA (sem beforeunload / sem confirm nativo).
 *
 * - Sem "Sair do site?" do Chrome (beforeunload removido de propósito).
 * - Menu SPA com itens: abre o modal laranja UNI (grava pendente ou continua).
 * - Saída autorizada (Sair/F3/F4 ok): allowLeave libera o livewire:navigate do redirect.
 */
(function () {
    'use strict';

    let allowLeave = false;
    let listenersBound = false;

    function telaVendaAtiva() {
        return !! document.querySelector('.erp-fv-tv-root');
    }

    function isDirty() {
        if (allowLeave || ! telaVendaAtiva()) {
            return false;
        }

        const root = document.querySelector('.erp-fv-tv-root');
        if (root && root.getAttribute('data-fv-dirty') === '1') {
            return true;
        }

        return !! document.querySelector('.erp-fv-tv__grid tbody tr[wire\\:key^="fv-item"]');
    }

    function markAllowLeave() {
        allowLeave = true;
        pararPulsoTrava();
    }

    function resetAllowLeave() {
        allowLeave = false;
    }

    function beginAuthorizedLeave() {
        allowLeave = true;
    }

    function keepGuard() {
        allowLeave = false;
    }

    function removeHintIfAny() {
        document.getElementById('erp-fv-tv-leave-hint')?.remove();
    }

    function findTelaVendaWire() {
        if (! window.Livewire) {
            return null;
        }

        const root = document.querySelector('.erp-fv-tv-root');
        const host = root?.closest?.('[wire\\:id]')
            || document.querySelector('.erp-fv-tela-venda-page[wire\\:id], [wire\\:id].erp-fv-tela-venda-page');

        if (! host) {
            return null;
        }

        try {
            return window.Livewire.find(host.getAttribute('wire:id'));
        } catch (e) {
            return null;
        }
    }

    function resolveNavigateHref(detail) {
        const url = detail?.url;

        if (! url) {
            return null;
        }

        if (typeof url === 'string') {
            return url;
        }

        if (typeof url.href === 'string') {
            return url.href;
        }

        const path = String(url.pathname || '');
        const search = String(url.search || '');

        return path ? (path + search) : null;
    }

    function onLivewireNavigate(event) {
        if (! isDirty()) {
            return;
        }

        event.preventDefault();

        const href = resolveNavigateHref(event.detail);
        const component = findTelaVendaWire();

        if (component && typeof component.call === 'function') {
            component.call('abrirSairConfirmNavegacao', href || '');

            return;
        }

        // Fallback: se o componente não estiver disponível, só bloqueia.
    }

    /**
     * Mesmo postMessage do Orçamento (CreateProduct / CreatePerson ?orcamento=1).
     * Só atua com a Tela de Venda ativa — não interfere no Orçamento.
     */
    function onProdutoCadastroMessage(event) {
        if (event.data?.type !== 'erp-orcamento-overlay-close') {
            return;
        }

        if (! telaVendaAtiva()) {
            return;
        }

        const component = findTelaVendaWire();

        if (! component || typeof component.call !== 'function') {
            return;
        }

        const produtoCodigo = event.data.produtoCodigo;

        if (typeof produtoCodigo === 'string' && produtoCodigo.trim() !== '') {
            component.call('applyOverlayProdutoSaved', produtoCodigo);

            return;
        }

        const clienteId = Number.parseInt(String(event.data.clienteId ?? ''), 10);

        if (! Number.isNaN(clienteId) && clienteId > 0) {
            component.call('applyOverlayPersonSaved', clienteId);

            return;
        }

        component.call('closeProductOverlay');
        component.call('closePersonOverlay');
    }

    function bindListeners() {
        if (listenersBound) {
            return;
        }

        listenersBound = true;
        // Sem beforeunload — sem aviso nativo do Chrome ao fechar/recarregar a aba.
        document.addEventListener('livewire:navigate', onLivewireNavigate);
        window.addEventListener('message', onProdutoCadastroMessage);
        // Sem morph.updated: inclusão de item não deve varrer overlay/fit.
    }

    function pedidoEmEdicaoId() {
        const root = document.querySelector('.erp-fv-tv-root');
        if (! root) {
            return 0;
        }

        return parseInt(root.getAttribute('data-fv-pedido') || '0', 10) || 0;
    }

    function pararPulsoTrava() {
        if (window.__erpFvTvTravaTimer) {
            clearInterval(window.__erpFvTvTravaTimer);
            window.__erpFvTvTravaTimer = null;
        }
    }

    function iniciarPulsoTrava() {
        pararPulsoTrava();

        if (! telaVendaAtiva() || pedidoEmEdicaoId() <= 0) {
            return;
        }

        window.__erpFvTvTravaTimer = setInterval(() => {
            if (! telaVendaAtiva() || pedidoEmEdicaoId() <= 0 || allowLeave) {
                pararPulsoTrava();
                return;
            }

            const root = document.querySelector('.erp-fv-tv-root');
            const host = root ? root.closest('[wire\\:id]') : null;
            const id = host ? host.getAttribute('wire:id') : null;
            const component = id && window.Livewire ? Livewire.find(id) : null;

            if (component) {
                component.call('renovarTravaPedidoEmEdicao');
            }
        }, 300000);
    }

    function boot() {
        removeHintIfAny();

        if (! telaVendaAtiva()) {
            pararPulsoTrava();
            return;
        }

        if (! allowLeave) {
            resetAllowLeave();
        }

        bindListeners();
        iniciarPulsoTrava();
    }

    document.addEventListener('fv-tela-venda-allow-leave', markAllowLeave);
    document.addEventListener('fv-tela-venda-keep-guard', keepGuard);

    document.addEventListener('livewire:init', () => {
        Livewire.on('fv-tela-venda-allow-leave', () => markAllowLeave());
        Livewire.on('fv-tela-venda-keep-guard', () => keepGuard());
    });

    document.addEventListener('DOMContentLoaded', () => {
        resetAllowLeave();
        boot();
    });

    document.addEventListener('livewire:navigated', () => {
        if (! telaVendaAtiva()) {
            resetAllowLeave();
        }
        boot();
    });

    window.erpFvTvIsDirty = isDirty;
    window.erpFvTvAllowLeave = markAllowLeave;
    window.erpFvTvBeginAuthorizedLeave = beginAuthorizedLeave;
    window.erpFvTvKeepGuard = keepGuard;
    // Fit: public/js/erp-form-overlay-fit.js → window.erpFormOverlayFit / erpFvBindOverlayFit
})();
