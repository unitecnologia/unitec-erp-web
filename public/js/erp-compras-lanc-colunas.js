/**
 * Colunas Código / Referência da grade de lançamento (Nota de Fornecedor).
 * Botão direito no cabeçalho troca só a exibição; a preferência vai ao servidor
 * sem remontar a grade.
 */
(function () {
    if (window.__erpLancColunasBound) {
        return;
    }

    window.__erpLancColunasBound = true;

    const COMPONENT = 'app.filament.resources.compra-resource.pages.list-compras';
    const LABELS = {
        interno: 'Código interno',
        referencia: 'Referência',
        barras: 'Código de barras',
    };
    const MODES = ['interno', 'referencia', 'barras'];
    const MIN_WIDTH = {
        interno: 1.45,
        referencia: 1.85,
        barras: 3.2,
    };

    let activeCol = null;
    let measureCanvas = null;
    let fitQueued = false;

    function modalEl() {
        return document.querySelector('.erp-compras-lancamento-modal');
    }

    function menuEl() {
        return document.getElementById('erp-compras-lanc-col-menu');
    }

    function livewireFrom(el) {
        const root = el && el.closest ? el.closest('[wire\\:id]') : null;
        if (! root || ! window.Livewire || typeof window.Livewire.find !== 'function') {
            return null;
        }

        return window.Livewire.find(root.getAttribute('wire:id'));
    }

    function currentMode(modal, col) {
        const key = col === 'referencia' ? 'data-erp-lanc-col-ref' : 'data-erp-lanc-col-codigo';
        const mode = String(modal.getAttribute(key) || '');

        return MODES.indexOf(mode) >= 0 ? mode : (col === 'referencia' ? 'referencia' : 'interno');
    }

    function hideAttr(col) {
        if (col === 'referencia') {
            return 'data-erp-lanc-hide-ref';
        }

        if (col === 'lotes') {
            return 'data-erp-lanc-hide-lotes';
        }

        if (col === 'atacado') {
            return 'data-erp-lanc-hide-atacado';
        }

        if (col === 'especial') {
            return 'data-erp-lanc-hide-especial';
        }

        return 'data-erp-lanc-hide-codigo';
    }

    function hideProp(col) {
        if (col === 'referencia') {
            return 'lancamentoGridColReferenciaOculta';
        }

        if (col === 'lotes') {
            return 'lancamentoGridColLotesOculta';
        }

        if (col === 'atacado') {
            return 'lancamentoGridColAtacadoOculta';
        }

        if (col === 'especial') {
            return 'lancamentoGridColEspecialOculta';
        }

        return 'lancamentoGridColCodigoOculta';
    }

    function isGrupo(col) {
        return col === 'lotes' || col === 'atacado' || col === 'especial';
    }

    function applyHiddenFocus(modal) {
        if (! modal) {
            return;
        }

        const grupos = [
            { hidden: isHidden(modal, 'atacado'), selector: 'input[data-erp-lanc-enter="mg_atacado"], input[data-erp-lanc-enter="atacado"]' },
            { hidden: isHidden(modal, 'especial'), selector: 'input[data-erp-lanc-enter="mg_especial"], input[data-erp-lanc-enter="especial"]' },
            { hidden: isHidden(modal, 'lotes'), selector: '.erp-compras-lancamento-modal__lotes-btn' },
        ];

        grupos.forEach((grupo) => {
            modal.querySelectorAll(grupo.selector).forEach((el) => {
                if (grupo.hidden) {
                    el.setAttribute('tabindex', '-1');
                } else {
                    el.removeAttribute('tabindex');
                }
            });
        });
    }

    function isHidden(modal, col) {
        return String(modal.getAttribute(hideAttr(col)) || '0') === '1';
    }

    function setHidden(modal, col, hidden) {
        modal.setAttribute(hideAttr(col), hidden ? '1' : '0');
    }

    function displayValue(tr, mode) {
        let raw = '';

        if (mode === 'referencia') {
            raw = String(tr.getAttribute('data-erp-lanc-ref') || '').trim();
        } else if (mode === 'barras') {
            raw = String(tr.getAttribute('data-erp-lanc-barras') || '').trim();
        } else {
            raw = String(tr.getAttribute('data-erp-lanc-codigo') || '').trim();
        }

        return raw !== '' ? raw : '—';
    }

    function titleValue(tr, mode) {
        let raw = '';

        if (mode === 'referencia') {
            raw = String(tr.getAttribute('data-erp-lanc-ref') || '').trim();
        } else if (mode === 'barras') {
            raw = String(tr.getAttribute('data-erp-lanc-barras') || '').trim();
        } else {
            raw = String(tr.getAttribute('data-erp-lanc-codigo-full') || tr.getAttribute('data-erp-lanc-codigo') || '').trim();
        }

        return raw !== '' ? raw : '—';
    }

    function applyColumn(modal, col, mode) {
        if (! modal || MODES.indexOf(mode) < 0) {
            return;
        }

        const th = modal.querySelector('th[data-erp-lanc-col="' + col + '"]');
        const label = LABELS[mode] || LABELS.interno;

        if (th) {
            th.textContent = label;
            th.setAttribute('title', label);
        }

        if (col === 'referencia') {
            modal.setAttribute('data-erp-lanc-col-ref', mode);
        } else {
            modal.setAttribute('data-erp-lanc-col-codigo', mode);
        }

        modal.querySelectorAll('tbody tr[data-erp-lanc-row]').forEach((tr) => {
            const cell = tr.querySelector('[data-erp-lanc-col="' + col + '"]');
            if (! cell) {
                return;
            }

            const value = displayValue(tr, mode);
            const title = titleValue(tr, mode);
            cell.textContent = value;
            cell.setAttribute('title', title);
        });

        fitColumns(modal);
    }

    function cmToPx(cm) {
        return cm * (96 / 2.54);
    }

    function textWidth(text, font) {
        if (! measureCanvas) {
            measureCanvas = document.createElement('canvas');
        }

        const ctx = measureCanvas.getContext('2d');
        if (! ctx) {
            return String(text || '').length * 8;
        }

        ctx.font = font || '700 13px sans-serif';

        return ctx.measureText(String(text || '')).width;
    }

    function padX(el, extra) {
        if (! el) {
            return extra || 0;
        }

        const style = window.getComputedStyle(el);

        return (parseFloat(style.paddingLeft) || 0)
            + (parseFloat(style.paddingRight) || 0)
            + (parseFloat(style.borderLeftWidth) || 0)
            + (parseFloat(style.borderRightWidth) || 0)
            + (extra || 0);
    }

    function columnValue(tr, mode) {
        if (mode === 'referencia') {
            return String(tr.getAttribute('data-erp-lanc-ref') || '').trim();
        }

        if (mode === 'barras') {
            return String(tr.getAttribute('data-erp-lanc-barras') || '').trim();
        }

        return String(tr.getAttribute('data-erp-lanc-codigo') || '').trim();
    }

    function fitColumn(modal, grid, col) {
        const cssVar = col === 'referencia' ? '--erp-lanc-w-ref' : '--erp-lanc-w-codigo';

        if (isHidden(modal, col)) {
            grid.style.setProperty(cssVar, '0px');
            return;
        }

        const mode = currentMode(modal, col);
        const th = grid.querySelector('th[data-erp-lanc-col="' + col + '"]');
        const sampleCell = grid.querySelector('tbody [data-erp-lanc-col="' + col + '"]');
        const sampleTd = sampleCell ? sampleCell.closest('td') : grid.querySelector(col === 'referencia' ? 'td:nth-child(3)' : 'td:nth-child(2)');
        const headerFont = th ? window.getComputedStyle(th).font : '700 13px sans-serif';
        const cellFont = sampleCell ? window.getComputedStyle(sampleCell).font : headerFont;
        const headerNeed = textWidth(LABELS[mode] || '', headerFont) + padX(th, 6);
        let contentNeed = 0;

        grid.querySelectorAll('tbody tr[data-erp-lanc-row]').forEach((tr) => {
            const raw = columnValue(tr, mode);
            const shown = raw !== '' ? raw : '—';
            contentNeed = Math.max(contentNeed, textWidth(shown, cellFont));
        });

        contentNeed += padX(sampleCell, 0) + padX(sampleTd, 4);

        let widthPx;

        if (mode === 'barras') {
            widthPx = Math.ceil(Math.max(headerNeed, contentNeed, cmToPx(MIN_WIDTH.barras)));
        } else if (mode === 'referencia') {
            widthPx = Math.ceil(Math.max(headerNeed, cmToPx(MIN_WIDTH.referencia)));
        } else {
            widthPx = Math.ceil(Math.max(headerNeed, contentNeed, cmToPx(MIN_WIDTH.interno)));
        }

        grid.style.setProperty(cssVar, widthPx + 'px');
    }

    function fitColumns(modal) {
        modal = modal || modalEl();
        if (! modal) {
            return;
        }

        const grid = modal.querySelector('.erp-compras-lancamento-modal__grid');
        if (! grid) {
            return;
        }

        fitColumn(modal, grid, 'codigo');
        fitColumn(modal, grid, 'referencia');
        applyHiddenFocus(modal);
    }

    function queueFit() {
        if (fitQueued) {
            return;
        }

        fitQueued = true;
        window.requestAnimationFrame(() => {
            fitQueued = false;
            fitColumns(modalEl());
        });
    }

    function hideMenu() {
        const menu = menuEl();
        if (! menu) {
            return;
        }

        menu.hidden = true;
        activeCol = null;
    }

    function showMenu(event, col, modal) {
        const menu = menuEl();
        if (! menu) {
            return;
        }

        const colunaPanel = menu.querySelector('[data-erp-lanc-menu-panel="coluna"]');
        const simplesPanel = menu.querySelector('[data-erp-lanc-menu-panel="simples"]');
        const produtoPanel = menu.querySelector('[data-erp-lanc-menu-panel="produto"]');
        const isProduto = col === 'produto';
        const isSimples = isGrupo(col);
        const isCodigo = col === 'codigo' || col === 'referencia';

        if (! isProduto && ! isSimples && ! isCodigo) {
            return;
        }

        activeCol = col;
        menu.hidden = false;

        if (colunaPanel) {
            colunaPanel.hidden = ! isCodigo;
        }

        if (simplesPanel) {
            simplesPanel.hidden = ! isSimples;
            const hideBtn = simplesPanel.querySelector('[data-erp-lanc-col-hide]');
            if (hideBtn) {
                hideBtn.textContent = col === 'lotes'
                    ? 'Ocultar Lotes'
                    : (col === 'atacado' ? 'Ocultar Atacado' : 'Ocultar Especial');
            }
        }

        if (produtoPanel) {
            produtoPanel.hidden = ! isProduto;
        }

        if (isProduto) {
            menu.querySelectorAll('[data-erp-lanc-col-restore]').forEach((btn) => {
                const restoreCol = btn.getAttribute('data-erp-lanc-col-restore');
                btn.hidden = ! isHidden(modal, restoreCol);
            });

            menu.querySelectorAll('[data-erp-lanc-col-toggle]').forEach((btn) => {
                const toggleCol = btn.getAttribute('data-erp-lanc-col-toggle');
                const hidden = isHidden(modal, toggleCol);
                const label = toggleCol === 'lotes' ? 'Lotes' : (toggleCol === 'atacado' ? 'Atacado' : 'Especial');
                btn.textContent = (hidden ? 'Exibir ' : 'Ocultar ') + label;
            });
        } else if (isCodigo) {
            const mode = currentMode(modal, col);
            menu.querySelectorAll('[data-erp-lanc-col-mode]').forEach((btn) => {
                const btnMode = btn.getAttribute('data-erp-lanc-col-mode');
                btn.classList.toggle('is-active', btnMode === mode);
                btn.setAttribute('aria-checked', btnMode === mode ? 'true' : 'false');
            });
        }

        const pad = 6;
        const width = menu.offsetWidth || 168;
        const height = menu.offsetHeight || 96;
        let left = event.clientX;
        let top = event.clientY;

        if (left + width + pad > window.innerWidth) {
            left = window.innerWidth - width - pad;
        }

        if (top + height + pad > window.innerHeight) {
            top = window.innerHeight - height - pad;
        }

        menu.style.left = Math.max(pad, left) + 'px';
        menu.style.top = Math.max(pad, top) + 'px';
    }

    function persist(modal, col, mode) {
        const wire = livewireFrom(modal);
        if (! wire || typeof wire.call !== 'function') {
            return;
        }

        const prop = col === 'referencia' ? 'lancamentoGridColReferencia' : 'lancamentoGridColCodigo';

        if (typeof wire.set === 'function') {
            wire.set(prop, mode, false);
            wire.set(col === 'referencia' ? 'lancamentoGridColReferenciaOculta' : 'lancamentoGridColCodigoOculta', false, false);
        }

        wire.call('salvarLancamentoGridColunaCodigo', col, mode);
    }

    function persistHide(modal, col) {
        const wire = livewireFrom(modal);
        if (! wire || typeof wire.call !== 'function') {
            return;
        }

        if (typeof wire.set === 'function') {
            wire.set(hideProp(col), true, false);
        }

        wire.call('ocultarLancamentoGridColuna', col);
    }

    function persistRestore(modal, col) {
        const wire = livewireFrom(modal);
        if (! wire || typeof wire.call !== 'function') {
            return;
        }

        if (typeof wire.set === 'function') {
            wire.set(hideProp(col), false, false);
        }

        wire.call('restaurarLancamentoGridColuna', col);
    }

    function hideColumn(modal, col) {
        setHidden(modal, col, true);
        fitColumns(modal);
        persistHide(modal, col);
    }

    function restoreColumn(modal, col) {
        setHidden(modal, col, false);
        if (col === 'codigo' || col === 'referencia') {
            applyColumn(modal, col, currentMode(modal, col));
        } else {
            fitColumns(modal);
        }
        persistRestore(modal, col);
    }

    function toggleColumn(modal, col) {
        if (isHidden(modal, col)) {
            restoreColumn(modal, col);
            return;
        }

        hideColumn(modal, col);
    }

    document.addEventListener('contextmenu', function (event) {
        const th = event.target && event.target.closest
            ? event.target.closest('.erp-compras-lancamento-modal th[data-erp-lanc-col]')
            : null;

        if (! th) {
            return;
        }

        const modal = th.closest('.erp-compras-lancamento-modal');
        const col = th.getAttribute('data-erp-lanc-col');

        if (! modal || (col !== 'codigo' && col !== 'referencia' && col !== 'produto' && ! isGrupo(col))) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        showMenu(event, col, modal);
    }, true);

    document.addEventListener('click', function (event) {
        const menu = menuEl();
        if (! menu || menu.hidden) {
            return;
        }

        const modeBtn = event.target && event.target.closest
            ? event.target.closest('#erp-compras-lanc-col-menu [data-erp-lanc-col-mode]')
            : null;
        const hideBtn = event.target && event.target.closest
            ? event.target.closest('#erp-compras-lanc-col-menu [data-erp-lanc-col-hide]')
            : null;
        const restoreBtn = event.target && event.target.closest
            ? event.target.closest('#erp-compras-lanc-col-menu [data-erp-lanc-col-restore]')
            : null;
        const toggleBtn = event.target && event.target.closest
            ? event.target.closest('#erp-compras-lanc-col-menu [data-erp-lanc-col-toggle]')
            : null;

        if (modeBtn || hideBtn || restoreBtn || toggleBtn) {
            event.preventDefault();
            event.stopPropagation();

            const modal = modalEl();
            const col = activeCol;

            hideMenu();

            if (! modal) {
                return;
            }

            if (toggleBtn) {
                const toggleCol = toggleBtn.getAttribute('data-erp-lanc-col-toggle');
                if (isGrupo(toggleCol)) {
                    toggleColumn(modal, toggleCol);
                }
                return;
            }

            if (restoreBtn) {
                const restoreCol = restoreBtn.getAttribute('data-erp-lanc-col-restore');
                if (restoreCol === 'codigo' || restoreCol === 'referencia' || isGrupo(restoreCol)) {
                    restoreColumn(modal, restoreCol);
                }
                return;
            }

            if (hideBtn) {
                if (col === 'codigo' || col === 'referencia' || isGrupo(col)) {
                    hideColumn(modal, col);
                }
                return;
            }

            if (col !== 'codigo' && col !== 'referencia') {
                return;
            }

            const mode = modeBtn.getAttribute('data-erp-lanc-col-mode');
            if (MODES.indexOf(mode) < 0) {
                return;
            }

            if (currentMode(modal, col) === mode && ! isHidden(modal, col)) {
                return;
            }

            applyColumn(modal, col, mode);
            persist(modal, col, mode);
        }

        if (! menu.contains(event.target)) {
            hideMenu();
        }
    }, true);

    document.addEventListener('keydown', function (event) {
        const menu = menuEl();
        if (! menu || menu.hidden) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            hideMenu();
        }
    }, true);

    document.addEventListener('scroll', hideMenu, true);
    window.addEventListener('resize', hideMenu);

    document.addEventListener('livewire:navigated', function () {
        hideMenu();
        queueFit();
    });

    function bindLivewire() {
        if (! window.Livewire || typeof window.Livewire.hook !== 'function' || window.__erpLancColunasLivewire) {
            return;
        }

        window.__erpLancColunasLivewire = true;
        window.Livewire.hook('morphed', function () {
            if (modalEl()) {
                queueFit();
            }
        });
    }

    document.addEventListener('livewire:init', bindLivewire);
    bindLivewire();
    queueFit();

    window.ErpComprasLancColunas = {
        applyColumn: applyColumn,
        fitColumns: fitColumns,
        hideMenu: hideMenu,
        component: COMPONENT,
    };
})();
