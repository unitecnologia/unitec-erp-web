/**
 * Seleção de linha, painel de margem e rádios Item/Todos do lançamento.
 * Tudo local no navegador: sem request Livewire e sem redesenhar a grade.
 * Índice e escopo entram no próximo commit (Enter, aplicar margem, rascunho, finalizar).
 */
(function () {
    const COMPONENT = 'app.filament.resources.compra-resource.pages.list-compras';
    const SELECTED = 'erp-compras-lancamento-modal__row--selected';

    if (window.__erpLancSelectBound) {
        return;
    }

    window.__erpLancSelectBound = true;

    const state = {
        compraId: null,
        index: 0,
        escopo: 'item',
    };

    function modalEl() {
        return document.querySelector('.erp-compras-lancamento-modal');
    }

    function parseBr(value) {
        const raw = String(value ?? '').trim();
        if (!raw) {
            return 0;
        }
        if (raw.includes(',')) {
            return Number.parseFloat(raw.replace(/\./g, '').replace(',', '.')) || 0;
        }
        return Number.parseFloat(raw) || 0;
    }

    function formatBr(num, decimals) {
        const n = Number.isFinite(num) ? num : 0;
        const fixed = n.toFixed(decimals == null ? 2 : decimals);
        const parts = fixed.split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        return parts.join(',');
    }

    function margemPctLabel(preco, base) {
        const valor = parseBr(preco);
        const custo = parseBr(base);
        if (custo <= 0 || valor <= 0) {
            return '0,00';
        }
        return formatBr(Math.round((((valor * 100) / custo) - 100) * 100) / 100, 2);
    }

    function cellValue(tr, col) {
        const input = tr.querySelector('input[data-erp-lanc-enter="' + col + '"]');
        if (input) {
            return input.value;
        }
        if (col === 'venda' || col === 'atacado' || col === 'especial') {
            const cells = tr.querySelectorAll('.erp-compras-lancamento-modal__money-val');
            const map = { venda: 1, atacado: 2, especial: 3 };
            const el = cells[map[col]];
            return el ? el.textContent : '0,00';
        }
        return '0,00';
    }

    function rowCusto(tr) {
        const custoEl = tr.querySelector('[data-erp-lanc-custo]');
        if (!custoEl) {
            return '0,00';
        }
        return custoEl.getAttribute('data-erp-lanc-custo')
            || custoEl.querySelector('.erp-compras-lancamento-modal__money-val')?.textContent
            || '0,00';
    }

    function setText(modal, key, value) {
        modal.querySelectorAll('[data-erp-lanc-m="' + key + '"]').forEach((el) => {
            el.textContent = value;
        });
    }

    function updateMarginPanel(tr) {
        const modal = modalEl();
        if (!modal || !tr) {
            return;
        }

        const custo = rowCusto(tr);
        const venda = cellValue(tr, 'venda');
        const atacado = cellValue(tr, 'atacado');
        const especial = cellValue(tr, 'especial');

        setText(modal, 'compra', formatBr(parseBr(custo), 2));
        setText(modal, 'varejo', formatBr(parseBr(venda), 2));
        setText(modal, 'atacado', formatBr(parseBr(atacado), 2));
        setText(modal, 'especial', formatBr(parseBr(especial), 2));
        setText(modal, 'mg-varejo', margemPctLabel(venda, custo) + '%');
        setText(modal, 'mg-atacado', margemPctLabel(atacado, venda) + '%');
        setText(modal, 'mg-especial', margemPctLabel(especial, venda) + '%');
    }

    function markRow(tr) {
        if (!tr) {
            return;
        }
        if (tr.classList.contains(SELECTED)) {
            return;
        }
        const body = tr.closest('tbody');
        if (!body) {
            return;
        }
        const prev = body.querySelector('.' + SELECTED);
        if (prev && prev !== tr) {
            prev.classList.remove(SELECTED);
        }
        tr.classList.add(SELECTED);
    }

    function rowByIndex(index) {
        const modal = modalEl();
        if (!modal) {
            return null;
        }
        return modal.querySelector('tr[data-erp-lanc-row="' + String(index) + '"]')
            || modal.querySelectorAll('tbody tr')[index]
            || null;
    }

    function selectRow(tr) {
        const modal = modalEl();
        if (!modal || !tr) {
            return;
        }

        const index = Number(tr.getAttribute('data-erp-lanc-row'));
        state.index = Number.isFinite(index) ? index : 0;
        state.compraId = String(
            modal.querySelector('[data-erp-lanc-params]')?.getAttribute('data-compra-id')
            || state.compraId
            || ''
        );

        markRow(tr);
        updateMarginPanel(tr);
    }

    function selectFromEl(el) {
        const tr = el && el.closest ? el.closest('tr') : null;
        if (tr) {
            selectRow(tr);
        }
    }

    function applyEscopoDom(modal) {
        modal.querySelectorAll('input[data-erp-lanc-escopo]').forEach((input) => {
            input.checked = input.value === state.escopo;
        });
    }

    function readEscopoDom(modal) {
        const checked = modal.querySelector('input[data-erp-lanc-escopo]:checked');
        state.escopo = checked && checked.value === 'todos' ? 'todos' : 'item';
    }

    function syncFromModal() {
        const modal = modalEl();
        if (!modal) {
            state.compraId = null;
            return;
        }

        const compraId = String(
            modal.querySelector('[data-erp-lanc-params]')?.getAttribute('data-compra-id')
            || ''
        );

        if (state.compraId !== compraId) {
            const selected = modal.querySelector('tbody tr.' + SELECTED)
                || modal.querySelector('tbody tr[data-erp-lanc-row]');
            const index = selected ? Number(selected.getAttribute('data-erp-lanc-row')) : 0;
            state.compraId = compraId;
            state.index = Number.isFinite(index) ? index : 0;
            readEscopoDom(modal);
            if (selected) {
                updateMarginPanel(selected);
            }
            return;
        }

        const tr = rowByIndex(state.index);
        if (tr) {
            markRow(tr);
            updateMarginPanel(tr);
        }
        applyEscopoDom(modal);
    }

    function injectUpdates(commit) {
        if (!commit || !modalEl()) {
            return;
        }

        syncFromModal();

        if (!commit.updates || typeof commit.updates !== 'object') {
            commit.updates = {};
        }

        commit.updates.lancamentoModalItemIndex = state.index;
        commit.updates.lancamentoMargemEscopo = state.escopo;

        const modal = modalEl();
        if (!modal) {
            return;
        }

        const varejo = modal.querySelector('input[data-erp-lanc-margem-pct="varejo"]');
        const atacado = modal.querySelector('input[data-erp-lanc-margem-pct="atacado"]');
        const especial = modal.querySelector('input[data-erp-lanc-margem-pct="especial"]');
        if (varejo) {
            commit.updates.lancamentoMargemPercentVarejo = varejo.value;
        }
        if (atacado) {
            commit.updates.lancamentoMargemPercentAtacado = atacado.value;
        }
        if (especial) {
            commit.updates.lancamentoMargemPercentEspecial = especial.value;
        }
    }

    function onFieldFocus(event) {
        const el = event.target;
        if (!el || !el.closest) {
            return;
        }
        const modal = el.closest('.erp-compras-lancamento-modal');
        if (!modal) {
            return;
        }
        if (el.matches && el.matches('input[data-erp-lanc-enter]')) {
            selectFromEl(el);
        }
    }

    document.addEventListener('focusin', onFieldFocus, true);
    document.addEventListener('focus', onFieldFocus, true);

    document.addEventListener('click', function (event) {
        const el = event.target;
        if (!el || !el.closest) {
            return;
        }
        const modal = el.closest('.erp-compras-lancamento-modal');
        if (!modal) {
            return;
        }
        const tr = el.closest('tbody tr[data-erp-lanc-row]');
        if (tr) {
            selectRow(tr);
        }
    }, true);

    document.addEventListener('change', function (event) {
        const input = event.target;
        if (!input || input.tagName !== 'INPUT' || !input.hasAttribute('data-erp-lanc-escopo')) {
            return;
        }
        const modal = input.closest('.erp-compras-lancamento-modal');
        if (!modal) {
            return;
        }
        state.escopo = input.value === 'todos' ? 'todos' : 'item';
        applyEscopoDom(modal);
    }, true);

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== 'NumpadEnter') {
            return;
        }
        const el = event.target;
        if (!el || !el.matches || !el.matches('input[data-erp-lanc-enter]')) {
            return;
        }
        const col = el.getAttribute('data-erp-lanc-enter');
        const rowIndex = Number(el.getAttribute('data-row-index'));
        if (col && col.indexOf('mg_') === 0 && window.ErpComprasLancEnter && typeof window.ErpComprasLancEnter.syncPrecoFromMargem === 'function') {
            window.ErpComprasLancEnter.syncPrecoFromMargem(col, rowIndex, el.value);
        }

        window.setTimeout(function () {
            const modal = modalEl();
            if (!modal) {
                return;
            }
            const active = document.activeElement;
            if (active && active.matches && active.matches('input[data-erp-lanc-enter]')) {
                selectFromEl(active);
                return;
            }
            const tr = rowByIndex(state.index);
            if (tr) {
                markRow(tr);
                updateMarginPanel(tr);
            }
        }, 0);
    }, true);

    function bindLivewire() {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function' || window.__erpLancSelectLivewire) {
            return;
        }

        window.__erpLancSelectLivewire = true;

        window.Livewire.hook('commit', function ({ component, commit }) {
            if (!component || component.name !== COMPONENT) {
                return;
            }
            injectUpdates(commit);
        });

        window.Livewire.hook('morphed', function () {
            syncFromModal();
        });
    }

    document.addEventListener('livewire:init', bindLivewire);
    bindLivewire();

    function selectValue(el) {
        if (!el || typeof el.select !== 'function') {
            return;
        }
        el.removeAttribute('readonly');
        const run = function () {
            try {
                el.select();
            } catch (error) {
                // ignore
            }
        };
        window.setTimeout(run, 0);
    }

    window.ErpComprasLancSelect = {
        selectRow: selectRow,
        selectFromEl: selectFromEl,
        selectValue: selectValue,
        syncFromModal: syncFromModal,
        snapshot: function () {
            syncFromModal();
            return {
                compraId: state.compraId,
                index: state.index,
                escopo: state.escopo,
            };
        },
    };
})();
