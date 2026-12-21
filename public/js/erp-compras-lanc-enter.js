/**
 * Enter na grade do lançamento de compras — foco imediato no próximo campo.
 * Também navega Frete → Seguro → Outras nos totais.
 * Um único handler: sem retries, sem foco vindo do servidor.
 */
(function () {
    const VERSION = 'v24-produto-caixa-alta';
    const TOTAIS_ORDER = ['frete', 'seguro', 'outras'];

    if (window.__erpLancGridEnterVersion === VERSION) {
        return;
    }

    if (typeof window.__erpLancGridEnterKeydown === 'function') {
        document.removeEventListener('keydown', window.__erpLancGridEnterKeydown, true);
    }

    if (typeof window.__erpLancGridEnterKeyup === 'function') {
        document.removeEventListener('keyup', window.__erpLancGridEnterKeyup, true);
    }

    window.__erpLancGridEnterVersion = VERSION;
    window.__erpLancGridEnterV5 = true;
    window.__erpLancGridEnterV4 = true;
    window.__erpLancFocusUntil = 0;
    window.__erpLancFocusGen = 0;

    let commitChain = Promise.resolve();
    let enterHeld = false;

    function isEnterKey(event) {
        return event.key === 'Enter' || event.key === 'NumpadEnter';
    }

    function onKeyup(event) {
        if (! isEnterKey(event)) {
            return;
        }

        enterHeld = false;
    }

    function findInput(modal, col, index) {
        return modal.querySelector(
            'input[data-erp-lanc-enter="' + col + '"][data-row-index="' + String(index) + '"]'
        );
    }

    function findTotaisInput(modal, key) {
        return modal.querySelector('input[data-erp-lanc-totais="' + key + '"]');
    }

    function grupoOculto(modal, grupo) {
        return String(modal.getAttribute('data-erp-lanc-hide-' + grupo) || '0') === '1';
    }

    function proximoGrupoAposVenda(modal, existe) {
        if (! grupoOculto(modal, 'atacado') && existe('mg_atacado', 0)) {
            return { col: 'mg_atacado', index: 0 };
        }

        if (! grupoOculto(modal, 'especial') && existe('mg_especial', 0)) {
            return { col: 'mg_especial', index: 0 };
        }

        return null;
    }

    function proximo(modal, col, rowIndex) {
        const existe = (c, i) => !! findInput(modal, c, i);

        if (col === 'produto') {
            return { col: 'qtd', index: rowIndex };
        }

        if (col === 'qtd') {
            return { col: 'mg_venda', index: rowIndex };
        }

        if (col === 'mg_venda') {
            return { col: 'venda', index: rowIndex };
        }

        if (col === 'venda') {
            if (existe('mg_venda', rowIndex + 1)) {
                return { col: 'mg_venda', index: rowIndex + 1 };
            }

            return proximoGrupoAposVenda(modal, existe);
        }

        if (col === 'mg_atacado') {
            return { col: 'atacado', index: rowIndex };
        }

        if (col === 'atacado') {
            if (existe('mg_atacado', rowIndex + 1)) {
                return { col: 'mg_atacado', index: rowIndex + 1 };
            }

            if (! grupoOculto(modal, 'especial') && existe('mg_especial', 0)) {
                return { col: 'mg_especial', index: 0 };
            }

            return null;
        }

        if (col === 'mg_especial') {
            return { col: 'especial', index: rowIndex };
        }

        if (col === 'especial') {
            return existe('mg_especial', rowIndex + 1)
                ? { col: 'mg_especial', index: rowIndex + 1 }
                : null;
        }

        return null;
    }

    function sincronizarDescricaoProduto(modal, el, value) {
        const productId = el.getAttribute('data-product-id');

        if (! productId) {
            return;
        }

        modal.querySelectorAll(
            'input[data-erp-lanc-enter="produto"][data-product-id="' + productId + '"]'
        ).forEach((input) => {
            if (input === el) {
                return;
            }

            input.value = value;
            input.setAttribute('value', value);
            input.title = value;
            input.dataset.erpLancCommitted = normalize(value);

            const text = input.closest('[data-erp-lanc-produto-cell]')?.querySelector('[data-erp-lanc-produto-text]');
            if (text) {
                text.textContent = value;
                text.title = value;
            }

            atualizarIndicadorDescricao(input);
        });
    }

    function atualizarIndicadorDescricao(input) {
        if (! (input instanceof HTMLInputElement)) {
            return;
        }

        const cell = input.closest('[data-erp-lanc-produto-cell]');
        const btn = cell && cell.querySelector('[data-erp-lanc-produto-edit]');
        if (! btn) {
            return;
        }

        const atual = normalizarDescricao(input.value);
        const origem = normalizarDescricao(input.getAttribute('data-produto-origem') || '');
        const alterada = atual !== '' && origem !== '' && atual !== origem;
        const title = alterada
            ? 'Descrição alterada — será gravada ao finalizar'
            : 'Editar descrição';

        btn.classList.toggle('erp-compras-lancamento-modal__produto-edit--alterada', alterada);
        btn.title = title;
        btn.setAttribute('aria-label', title);
    }

    function produtoEditando(el) {
        return el instanceof HTMLInputElement
            && el.getAttribute('data-erp-lanc-enter') === 'produto'
            && el.getAttribute('data-erp-lanc-produto-editing') === '1';
    }

    function iniciarEdicaoProduto(input) {
        if (! (input instanceof HTMLInputElement)) {
            return false;
        }

        const cell = input.closest('[data-erp-lanc-produto-cell]');
        if (! cell) {
            return false;
        }

        cell.classList.add('erp-compras-lancamento-modal__produto--editing');
        input.classList.add('erp-compras-lancamento-modal__produto-input--editing');
        input.setAttribute('data-erp-lanc-produto-editing', '1');
        input.removeAttribute('readonly');
        input.removeAttribute('tabindex');
        rememberValue(input);

        try {
            input.focus({ preventScroll: true });
        } catch (error) {
            input.focus();
        }

        try {
            const len = String(input.value || '').length;
            input.setSelectionRange(len, len);
        } catch (ignored) {
            // ignore
        }

        return true;
    }

    function encerrarEdicaoProduto(input, cancelar) {
        if (! (input instanceof HTMLInputElement)) {
            return;
        }

        if (cancelar) {
            const previous = input.dataset.erpLancCommitted || input.getAttribute('value') || '';
            input.value = previous;
            input.title = previous;
        } else {
            const textValue = normalizarDescricao(input.value) || input.getAttribute('value') || '';
            input.value = textValue;
            input.setAttribute('value', textValue);
            input.title = textValue;
            input.dataset.erpLancCommitted = textValue;
        }

        const cell = input.closest('[data-erp-lanc-produto-cell]');
        const text = cell && cell.querySelector('[data-erp-lanc-produto-text]');
        if (text) {
            text.textContent = input.value;
            text.title = input.value;
        }

        input.setAttribute('readonly', 'readonly');
        input.setAttribute('tabindex', '-1');
        input.removeAttribute('data-erp-lanc-produto-editing');
        input.classList.remove('erp-compras-lancamento-modal__produto-input--editing');
        if (cell) {
            cell.classList.remove('erp-compras-lancamento-modal__produto--editing');
        }

        atualizarIndicadorDescricao(input);
    }

    function livewireFrom(el) {
        const root = el?.closest?.('[wire\\:id]');

        if (! root || ! window.Livewire || typeof window.Livewire.find !== 'function') {
            return null;
        }

        try {
            return window.Livewire.find(root.getAttribute('wire:id'));
        } catch (error) {
            return null;
        }
    }

    function normalize(value) {
        return String(value ?? '').trim();
    }

    function caixaAltaDescricao(value) {
        return String(value ?? '').toLocaleUpperCase('pt-BR');
    }

    function aplicarCaixaAltaDescricao(input) {
        if (! (input instanceof HTMLInputElement)) {
            return;
        }

        const upper = caixaAltaDescricao(input.value);
        if (input.value === upper) {
            return;
        }

        const start = input.selectionStart;
        const end = input.selectionEnd;
        input.value = upper;

        if (document.activeElement === input && start !== null && end !== null) {
            try {
                input.setSelectionRange(start, end);
            } catch (ignored) {
                // ignore
            }
        }
    }

    function normalizarDescricao(value) {
        return caixaAltaDescricao(normalize(value));
    }

    function rememberValue(el) {
        if (! el) {
            return;
        }

        el.dataset.erpLancCommitted = normalize(el.value);
    }

    function valueChanged(el) {
        const current = normalize(el.value);
        const committed = el.dataset.erpLancCommitted;

        if (committed == null || committed === '') {
            return current !== normalize(el.getAttribute('value'));
        }

        return current !== committed;
    }

    function enqueueCommit(task) {
        commitChain = commitChain.then(task).catch(() => {});

        return commitChain;
    }

    function rolarLinhaVisivel(tr) {
        if (! tr) {
            return;
        }

        const wrap = tr.closest('.erp-compras-lancamento-modal__grid-wrap');

        if (! wrap) {
            return;
        }

        const thead = wrap.querySelector('thead');
        const headerH = thead ? thead.getBoundingClientRect().height : 0;
        const wrapRect = wrap.getBoundingClientRect();
        const rowRect = tr.getBoundingClientRect();
        const visibleTop = wrapRect.top + headerH;
        const visibleBottom = wrapRect.bottom;

        if (rowRect.top < visibleTop) {
            wrap.scrollTop -= (visibleTop - rowRect.top);
            return;
        }

        if (rowRect.bottom > visibleBottom) {
            wrap.scrollTop += (rowRect.bottom - visibleBottom);
        }
    }

    function focar(modal, col, index) {
        const input = findInput(modal, col, index);

        if (! input || input.disabled) {
            return false;
        }

        if ((col === 'mg_atacado' || col === 'atacado') && grupoOculto(modal, 'atacado')) {
            return false;
        }

        if ((col === 'mg_especial' || col === 'especial') && grupoOculto(modal, 'especial')) {
            return false;
        }

        if (input.getAttribute('data-erp-lanc-enter') === 'produto') {
            if (! produtoEditando(input)) {
                return iniciarEdicaoProduto(input);
            }
        } else {
            input.removeAttribute('readonly');
        }

        const tr = input.closest('tr');
        const body = tr && tr.closest('tbody');

        try {
            input.focus({ preventScroll: true });
        } catch (error) {
            try {
                input.focus();
            } catch (ignored) {
                return false;
            }
        }

        if (window.ErpComprasLancSelect && typeof window.ErpComprasLancSelect.selectFromEl === 'function') {
            window.ErpComprasLancSelect.selectFromEl(input);
        } else if (body && tr && ! tr.classList.contains('erp-compras-lancamento-modal__row--selected')) {
            const prev = body.querySelector('.erp-compras-lancamento-modal__row--selected');
            if (prev && prev !== tr) {
                prev.classList.remove('erp-compras-lancamento-modal__row--selected');
            }
            tr.classList.add('erp-compras-lancamento-modal__row--selected');
        }

        rolarLinhaVisivel(tr);

        window.setTimeout(() => {
            if (document.activeElement !== input) {
                return;
            }

            try {
                input.select();
            } catch (ignored) {
                // ignore
            }
        }, 0);

        rememberValue(input);

        return true;
    }

    function focarTotais(modal, key) {
        const input = findTotaisInput(modal, key);

        if (! input || input.disabled) {
            return false;
        }

        input.removeAttribute('readonly');

        try {
            input.focus({ preventScroll: true });
            input.select();
        } catch (error) {
            try {
                input.focus();
                input.select();
            } catch (ignored) {
                return false;
            }
        }

        rememberValue(input);

        return true;
    }

    function finalizeMask(el) {
        if (! (window.ErpMasks && el.dataset && el.dataset.mask)) {
            return;
        }

        try {
            el.value = window.ErpMasks.finalizeMaskValue(el);
            window.ErpMasks.apply(el, {
                sync: false,
                allowEmptySync: true,
                thousands: window.ErpMasks.isBrDecimalMask(el.dataset.mask),
            });
        } catch (error) {
            // ignore
        }
    }

    function commitCampo(el, col, rowIndex, value, next) {
        const component = livewireFrom(el);

        if (! component) {
            return Promise.resolve();
        }

        const run = col === 'produto'
            ? component.call('commitLancamentoDescricao', rowIndex, value)
            : (col === 'qtd'
                ? component.call('commitQtdAndGoNext', rowIndex, value)
                : component.call(
                    'commitLancamentoPrecoAndGoNext',
                    rowIndex,
                    col,
                    value,
                    next ? next.col : col,
                    next ? next.index : rowIndex,
                ));

        return Promise.resolve(run).then(() => {
            el.dataset.erpLancCommitted = normalize(value);
        });
    }

    function commitTotais(el, key, value) {
        const component = livewireFrom(el);

        if (! component) {
            return Promise.resolve();
        }

        return Promise.resolve(component.call('lancamentoTotaisEnter', key, value)).then(() => {
            el.dataset.erpLancCommitted = normalize(value);
        });
    }

    function onKeydown(event) {
        attachApi();

        if (event.key === 'Escape') {
            const editing = event.target;
            if (produtoEditando(editing)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                encerrarEdicaoProduto(editing, true);
            }
            return;
        }

        if (! isEnterKey(event)) {
            return;
        }

        const el = event.target;

        if (! (el instanceof HTMLInputElement)) {
            return;
        }

        const modal = el.closest('.erp-compras-lancamento-modal');

        if (! modal || el.disabled) {
            return;
        }

        if (! el.hasAttribute('data-erp-lanc-enter') && ! el.hasAttribute('data-erp-lanc-totais')) {
            return;
        }

        if (event.repeat || enterHeld) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        enterHeld = true;

        if (el.hasAttribute('data-erp-lanc-totais')) {
            el.removeAttribute('readonly');
            event.preventDefault();
            event.stopImmediatePropagation();

            const key = el.getAttribute('data-erp-lanc-totais');
            const idx = TOTAIS_ORDER.indexOf(key);

            if (idx < 0) {
                return;
            }

            window.__erpLancFocusUntil = Date.now() + 800;
            window.__erpLancFocusGen += 1;
            finalizeMask(el);

            const changed = valueChanged(el);
            const value = el.value;
            const nextKey = TOTAIS_ORDER[idx + 1];

            if (nextKey) {
                focarTotais(modal, nextKey);
            }

            if (changed) {
                enqueueCommit(() => commitTotais(el, key, value));
            }

            return;
        }

        if (! el.hasAttribute('data-erp-lanc-enter')) {
            return;
        }

        const col = el.getAttribute('data-erp-lanc-enter');
        const rowIndex = Number(el.getAttribute('data-row-index'));

        if (col === 'produto' && ! produtoEditando(el)) {
            return;
        }

        if (col !== 'produto') {
            el.removeAttribute('readonly');
        }
        event.preventDefault();
        event.stopImmediatePropagation();

        if (! col || Number.isNaN(rowIndex)) {
            return;
        }

        window.__erpLancFocusUntil = Date.now() + 800;
        window.__erpLancFocusGen += 1;
        finalizeMask(el);

        let produtoChanged = null;

        if (col === 'produto') {
            aplicarCaixaAltaDescricao(el);
            const descricao = normalizarDescricao(el.value);

            if (descricao === '') {
                const previous = el.dataset.erpLancCommitted || el.getAttribute('value') || '';
                el.value = previous;
                el.title = previous;
                rememberValue(el);
                return;
            }

            el.value = descricao;
            el.title = descricao;
            produtoChanged = valueChanged(el);
            sincronizarDescricaoProduto(modal, el, descricao);
            encerrarEdicaoProduto(el, false);
        }

        if (col === 'qtd' && window.ErpComprasLancGrid && typeof window.ErpComprasLancGrid.recalcCustoLocal === 'function') {
            window.ErpComprasLancGrid.recalcCustoLocal(modal, rowIndex);
        }

        if (col.indexOf('mg_') === 0 && window.ErpComprasLancEnter && typeof window.ErpComprasLancEnter.syncPrecoFromMargem === 'function') {
            window.ErpComprasLancEnter.syncPrecoFromMargem(col, rowIndex, el.value);
        }

        const changed = produtoChanged === null ? valueChanged(el) : produtoChanged;
        const value = el.value;
        const next = proximo(modal, col, rowIndex);

        if (next) {
            focar(modal, next.col, next.index);
        }

        if (changed) {
            enqueueCommit(() => commitCampo(el, col, rowIndex, value, next));
        } else {
            el.dataset.erpLancCommitted = normalize(value);
        }
    }

    window.__erpLancGridEnterKeydown = onKeydown;
    window.__erpLancGridEnterKeyup = onKeyup;
    document.addEventListener('keydown', onKeydown, true);
    document.addEventListener('keyup', onKeyup, true);

    document.addEventListener('focusin', (event) => {
        const el = event.target;

        if (! (el instanceof HTMLInputElement)) {
            return;
        }

        if (! el.closest('.erp-compras-lancamento-modal')) {
            return;
        }

        if (el.hasAttribute('data-erp-lanc-enter') || el.hasAttribute('data-erp-lanc-totais')) {
            rememberValue(el);
        }
    }, true);

    function attachApi() {
        window.ErpComprasLancEnter = window.ErpComprasLancEnter || {};
        window.ErpComprasLancEnter.isNavigating = function () {
            return Date.now() < (window.__erpLancFocusUntil || 0);
        };
        window.ErpComprasLancEnter.focar = function (col, index) {
            const modal = document.querySelector('.erp-compras-lancamento-modal');

            if (! modal) {
                return false;
            }

            return focar(modal, col, index);
        };
        window.ErpComprasLancEnter.version = VERSION;
        window.ErpComprasLancEnter.pendingFocus = null;
        window.ErpComprasLancEnter.iniciarEdicaoProduto = iniciarEdicaoProduto;
        window.ErpComprasLancEnter.encerrarEdicaoProduto = encerrarEdicaoProduto;
        window.ErpComprasLancEnter.atualizarIndicadorDescricao = atualizarIndicadorDescricao;
        window.ErpComprasLancEnter.aplicarCaixaAltaDescricao = aplicarCaixaAltaDescricao;
    }

    if (typeof window.__erpLancProdutoCaixaAlta === 'function') {
        document.removeEventListener('input', window.__erpLancProdutoCaixaAlta, true);
    }

    window.__erpLancProdutoCaixaAlta = function (event) {
        const el = event.target;
        if (! produtoEditando(el)) {
            return;
        }

        aplicarCaixaAltaDescricao(el);
    };
    document.addEventListener('input', window.__erpLancProdutoCaixaAlta, true);

    if (typeof window.__erpLancProdutoEditClick === 'function') {
        document.removeEventListener('click', window.__erpLancProdutoEditClick, true);
    }

    window.__erpLancProdutoEditClick = function (event) {
        const btn = event.target && event.target.closest
            ? event.target.closest('[data-erp-lanc-produto-edit]')
            : null;

        if (! btn) {
            return;
        }

        const cell = btn.closest('[data-erp-lanc-produto-cell]');
        const input = cell && cell.querySelector('input[data-erp-lanc-enter="produto"]');
        if (! input) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const tr = input.closest('tr');
        if (tr && window.ErpComprasLancSelect && typeof window.ErpComprasLancSelect.selectFromEl === 'function') {
            window.ErpComprasLancSelect.selectFromEl(input);
        }
        iniciarEdicaoProduto(input);
    };
    document.addEventListener('click', window.__erpLancProdutoEditClick, true);

    attachApi();
    document.addEventListener('livewire:init', attachApi);
    document.addEventListener('livewire:navigated', attachApi);
    window.setTimeout(attachApi, 0);
})();
