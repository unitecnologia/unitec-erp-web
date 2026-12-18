/**
 * Tela de Venda — pesquisa rápida de produtos (GET + DOM).
 * Não hidrata o Livewire a cada tecla; setas/Enter na lista são locais.
 */
(function () {
    'use strict';

    let lookupTimer = null;
    let lookupAbort = null;
    let lookupSeq = 0;
    let lookupRows = [];
    let lookupRowsTerm = '';
    let selectedIndex = 0;

    function barcodeInput() {
        return document.getElementById('fv-tv-barcode');
    }

    function barcodeWrap() {
        return document.querySelector('.erp-fv-tv__barcode-wrap[data-fv-produto-lookup-url], .erp-fv-tv__barcode-wrap');
    }

    function lookupRoot() {
        return document.getElementById('fv-tv-produto-lookup-root');
    }

    function lookupUrl() {
        const wrap = barcodeWrap();
        const input = barcodeInput();

        return wrap?.getAttribute('data-fv-produto-lookup-url')
            || input?.getAttribute('data-fv-produto-lookup-url')
            || '/admin/erp/forca-vendas/produtos-lookup';
    }

    function lookupContext() {
        const wrap = barcodeWrap();

        return {
            vendedorId: wrap?.getAttribute('data-fv-vendedor-id') || '',
            estoqueId: wrap?.getAttribute('data-fv-estoque-id') || '',
            tabelaPrecoId: wrap?.getAttribute('data-fv-tabela-preco-id') || '',
        };
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function closeProdutoLookup() {
        const root = lookupRoot();
        const input = barcodeInput();

        if (root) {
            root.innerHTML = '';
        }

        lookupRows = [];
        lookupRowsTerm = '';
        selectedIndex = 0;

        if (input) {
            input.setAttribute('aria-expanded', 'false');
        }
    }

    function suggestButtons() {
        return Array.from(document.querySelectorAll('#fv-tv-produto-sugestoes [role="option"]'));
    }

    function listaEhDaPesquisaAtual() {
        const typed = String(barcodeInput()?.value || '').trim();

        return typed !== '' && lookupRowsTerm === typed && suggestButtons().length > 0;
    }

    function markSelected(index) {
        const buttons = suggestButtons();

        if (! buttons.length) {
            return;
        }

        selectedIndex = Math.max(0, Math.min(buttons.length - 1, index));

        buttons.forEach((btn, i) => {
            const on = i === selectedIndex;
            btn.classList.toggle('is-selected', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });

        buttons[selectedIndex]?.scrollIntoView({ block: 'nearest' });
    }

    function renderProdutoLookup(rows, term) {
        const root = lookupRoot();
        const input = barcodeInput();
        const renderedTerm = String(term || '').trim();

        if (! root) {
            return;
        }

        if (! rows.length || renderedTerm === '') {
            root.innerHTML = '';
            lookupRowsTerm = '';
            selectedIndex = 0;
            if (input) {
                input.setAttribute('aria-expanded', 'false');
            }

            return;
        }

        const items = rows.map((row, index) => {
            const selected = index === 0 ? ' is-selected' : '';
            const promo = row.em_promocao
                ? '<span class="erp-promo-p" title="Promoção">P</span>'
                : '';

            return '<li role="presentation">'
                + '<button type="button" id="fv-tv-produto-sug-' + index + '"'
                + ' role="option" data-id="' + escapeHtml(row.id) + '"'
                + ' data-fv-prod-index="' + index + '"'
                + ' data-nome="' + escapeHtml(row.nome) + '"'
                + ' data-preco="' + escapeHtml(row.preco) + '"'
                + ' data-usa-tab="' + (row.usa_tab_preco ? '1' : '0') + '"'
                + ' aria-selected="' + (index === 0 ? 'true' : 'false') + '"'
                + ' class="' + selected.trim() + '">'
                + '<span class="erp-fv-tv__suggest-code">' + escapeHtml(row.codigo) + '</span>'
                + '<span class="erp-fv-tv__suggest-nome">' + escapeHtml(row.nome) + '</span>'
                + '<span class="erp-fv-tv__suggest-estoques">'
                + '<span class="erp-fv-tv__suggest-est erp-fv-tv__suggest-est--atual">Atual ' + escapeHtml(row.atual) + '</span>'
                + '<span class="erp-fv-tv__suggest-est erp-fv-tv__suggest-est--reservado">Res ' + escapeHtml(row.reservado) + '</span>'
                + '<span class="erp-fv-tv__suggest-est erp-fv-tv__suggest-est--disponivel">Disp ' + escapeHtml(row.disponivel) + '</span>'
                + '</span>'
                + '<span class="erp-fv-tv__suggest-preco"><span>R$</span><span>' + escapeHtml(row.preco) + '</span>' + promo + '</span>'
                + '</button></li>';
        }).join('');

        root.innerHTML = '<ul id="fv-tv-produto-sugestoes"'
            + ' class="erp-fv-tv__suggest erp-fv-tv__suggest--produto"'
            + ' role="listbox" aria-label="Produtos encontrados">'
            + items
            + '</ul>';

        lookupRowsTerm = renderedTerm;
        selectedIndex = 0;

        if (input) {
            input.setAttribute('aria-expanded', 'true');
        }
    }

    function scheduleProdutoLookup(value, delayMs) {
        const term = String(value || '').trim();

        window.clearTimeout(lookupTimer);

        if (lookupAbort) {
            lookupAbort.abort();
            lookupAbort = null;
        }

        if (term === '') {
            lookupRows = [];
            closeProdutoLookup();

            return;
        }

        if (term !== lookupRowsTerm) {
            closeProdutoLookup();
        }

        lookupTimer = window.setTimeout(() => {
            fetchProdutoLookup(term);
        }, delayMs === undefined ? 180 : delayMs);
    }

    function fetchProdutoLookup(term) {
        const seq = ++lookupSeq;
        const ctx = lookupContext();
        const params = new URLSearchParams();
        params.set('q', term);

        if (ctx.vendedorId) {
            params.set('vendedor_id', ctx.vendedorId);
        }
        if (ctx.estoqueId) {
            params.set('estoque_id', ctx.estoqueId);
        }
        if (ctx.tabelaPrecoId) {
            params.set('tabela_preco_id', ctx.tabelaPrecoId);
        }

        lookupAbort = new AbortController();

        fetch(lookupUrl() + '?' + params.toString(), {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: lookupAbort.signal,
        }).then((response) => {
            if (! response.ok) {
                throw new Error('fv-lookup ' + response.status);
            }

            return response.json();
        }).then((payload) => {
            if (seq !== lookupSeq) {
                return;
            }

            const input = barcodeInput();
            const typed = String(input?.value || '').trim();

            if (typed !== String(payload.term || '').trim()) {
                return;
            }

            lookupRows = Array.isArray(payload.results) ? payload.results : [];
            renderProdutoLookup(lookupRows, typed);
        }).catch((error) => {
            if (error?.name === 'AbortError') {
                return;
            }
        });
    }

    function livewireComponent() {
        const root = document.querySelector('.erp-fv-tela-venda-page, .erp-fv-tv-root');
        const el = root?.closest('[wire\\:id]') || document.querySelector('[wire\\:id].fi-page, [wire\\:id]');

        if (! el || ! window.Livewire) {
            return null;
        }

        try {
            return window.Livewire.find(el.getAttribute('wire:id'));
        } catch (e) {
            return null;
        }
    }

    function findLivewireNearBarcode() {
        const input = barcodeInput();
        const host = input?.closest('[wire\\:id]');

        if (host && window.Livewire) {
            try {
                return window.Livewire.find(host.getAttribute('wire:id'));
            } catch (e) {
                // fall through
            }
        }

        return livewireComponent();
    }

    function selecionarProdutoId(id, options) {
        const component = findLivewireNearBarcode();
        const opts = options || {};

        if (! component || ! id) {
            return;
        }

        closeProdutoLookup();

        // Foco imediato na Qtde (antes da resposta) — igual OS; Tab. Preço abre modal.
        if (opts.usaTab !== true) {
            window.erpFvTvBeginItemBarLocal?.({
                nome: opts.nome || '',
                preco: opts.preco || '',
            });
        }

        component.call('selecionarProduto', Number(id));
    }

    function confirmarCodigoProduto(typed) {
        const component = findLivewireNearBarcode();

        if (! component) {
            return;
        }

        closeProdutoLookup();
        component.call('confirmarCodigoProduto', String(typed || ''));
    }

    function confirmBarcodeEnter() {
        const input = barcodeInput();
        const typed = String(input?.value || '').trim();
        const buttons = suggestButtons();

        if (listaEhDaPesquisaAtual()) {
            const btn = buttons[selectedIndex] || buttons[0];
            const id = Number(btn?.getAttribute('data-id') || 0);

            if (id > 0) {
                selecionarProdutoId(id, {
                    nome: btn.getAttribute('data-nome') || '',
                    preco: btn.getAttribute('data-preco') || '',
                    usaTab: btn.getAttribute('data-usa-tab') === '1',
                });

                return;
            }
        }

        // Código/EAN: lista da pesquisa atual ainda não chegou, ou não há sugestão.
        confirmarCodigoProduto(typed);
    }

    function syncBarcodeFromWire(value) {
        const input = barcodeInput();

        if (! input) {
            return;
        }

        input.value = value == null ? '' : String(value);
        closeProdutoLookup();
    }

    function onBarcodeInput(event) {
        if (event.target?.id !== 'fv-tv-barcode') {
            return;
        }

        scheduleProdutoLookup(event.target.value);
    }

    function onBarcodeKeydown(event) {
        if (event.target?.id !== 'fv-tv-barcode') {
            return;
        }

        const key = event.key;
        const open = listaEhDaPesquisaAtual();

        if (key === 'ArrowDown' || key === 'ArrowUp') {
            if (! open) {
                return;
            }

            event.preventDefault();
            markSelected(selectedIndex + (key === 'ArrowDown' ? 1 : -1));

            return;
        }

        if (key === 'Escape') {
            if (suggestButtons().length > 0) {
                event.preventDefault();
                closeProdutoLookup();
            }

            return;
        }

        if (key === 'Enter') {
            // Evita seleção + avanço na Qtde no mesmo Enter segurado (keydown repeat).
            if (event.repeat) {
                event.preventDefault();

                return;
            }

            event.preventDefault();
            confirmBarcodeEnter();
        }
    }

    function onLookupClick(event) {
        const btn = event.target?.closest?.('#fv-tv-produto-sugestoes [role="option"]');

        if (! btn || ! listaEhDaPesquisaAtual()) {
            return;
        }

        event.preventDefault();
        const id = Number(btn.getAttribute('data-id') || 0);

        if (id > 0) {
            selecionarProdutoId(id, {
                nome: btn.getAttribute('data-nome') || '',
                preco: btn.getAttribute('data-preco') || '',
                usaTab: btn.getAttribute('data-usa-tab') === '1',
            });
        }
    }

    function onLookupMouseEnter(event) {
        const btn = event.target?.closest?.('#fv-tv-produto-sugestoes [role="option"]');

        if (! btn || ! listaEhDaPesquisaAtual()) {
            return;
        }

        const index = Number(btn.getAttribute('data-fv-prod-index') || 0);
        markSelected(index);
    }

    document.addEventListener('input', onBarcodeInput, true);
    document.addEventListener('keydown', onBarcodeKeydown, true);
    document.addEventListener('click', onLookupClick, true);
    document.addEventListener('mouseover', onLookupMouseEnter, true);

    document.addEventListener('fv-tela-venda-sync-barcode', (event) => {
        syncBarcodeFromWire(event.detail?.value ?? event.detail ?? '');
    });

    document.addEventListener('livewire:init', () => {
        Livewire.on('fv-tela-venda-produto-lookup-results', (payload) => {
            const detail = Array.isArray(payload) ? payload[0] : payload;
            const term = String(detail?.term || '').trim();
            const results = Array.isArray(detail?.results) ? detail.results : [];
            const input = barcodeInput();
            const typed = String(input?.value || '').trim();

            if (typed !== term) {
                return;
            }

            lookupRows = results;
            renderProdutoLookup(lookupRows, term);
        });
    });

    window.erpFvCloseProdutoLookup = closeProdutoLookup;
    window.erpFvScheduleProdutoLookup = scheduleProdutoLookup;
    window.erpFvSyncBarcodeValue = syncBarcodeFromWire;

    /* Cliente do F4: erp-fin-cliente-lookup.js (shell) — sem duplicar handlers. */
    window.erpFvFinClienteRestoreCommitted = function () {
        window.ErpFinClienteLookup?.restore('fv');
    };
    window.erpFvCloseFinClienteLookup = function () {
        window.ErpFinClienteLookup?.close('fv');
    };
})();
