/**
 * Atualiza só as células recalculadas da grade de lançamento.
 * Sem remontar o tbody depois de quantidade, rateio ou margem.
 */
(function () {
    if (window.__erpLancGridPatchBound) {
        return;
    }

    window.__erpLancGridPatchBound = true;

    const COMPONENT = 'app.filament.resources.compra-resource.pages.list-compras';
    let lastPatchSeq = 0;
    let inflight = 0;
    let margemApplying = false;
    let margemWaitTimer = 0;

    function modalEl() {
        return document.querySelector('.erp-compras-lancamento-modal');
    }

    function parseBr(value, decimals) {
        const raw = String(value ?? '').trim();

        if (raw === '') {
            return 0;
        }

        const n = parseFloat(raw.replace(/\./g, '').replace(',', '.'));

        if (! Number.isFinite(n)) {
            return 0;
        }

        const factor = Math.pow(10, decimals);

        return Math.round(n * factor) / factor;
    }

    function formatBr(value, decimals) {
        return Number(value).toLocaleString('pt-BR', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        });
    }

    function restoreNegativePercent(input, source) {
        if (! input) {
            return;
        }

        const raw = String(source ?? input.getAttribute('value') ?? '');

        if (raw.charAt(0) === '-' && String(input.value || '').charAt(0) !== '-') {
            input.value = '-' + String(input.value || '').replace(/^-/, '');
        }
    }

    function restoreModalNegatives(modal) {
        if (! modal) {
            return;
        }

        modal.querySelectorAll('input[data-erp-lanc-enter^="mg_"]').forEach((input) => {
            restoreNegativePercent(input);
        });
    }

    function setInput(tr, col, value, skipMask) {
        const input = tr.querySelector('input[data-erp-lanc-enter="' + col + '"]');
        if (! input || value == null) {
            return;
        }

        if (document.activeElement === input && input.dataset.erpLancDirty === '1') {
            const current = String(input.value || '').trim();
            const next = String(value ?? '').trim();
            if (! (col === 'produto' && current === '' && next !== '')) {
                return;
            }
        }

        if (input.value !== String(value)) {
            input.value = String(value);
        }

        input.setAttribute('value', String(value));

        if (! skipMask && window.ErpMasks && input.dataset && input.dataset.mask) {
            try {
                window.ErpMasks.apply(input, {
                    sync: false,
                    allowEmptySync: true,
                    thousands: typeof window.ErpMasks.isBrDecimalMask === 'function'
                        && window.ErpMasks.isBrDecimalMask(input.dataset.mask),
                });
            } catch (error) {
                // ignore
            }
        }

        if (String(col).indexOf('mg_') === 0) {
            restoreNegativePercent(input, value);
        }
    }

    function setCusto(tr, value) {
        const cell = tr.querySelector('[data-erp-lanc-custo]');
        if (! cell || value == null) {
            return;
        }
        cell.setAttribute('data-erp-lanc-custo', String(value));
        const text = cell.querySelector('.erp-compras-lancamento-modal__money-val');
        if (text) {
            text.textContent = String(value);
        }
    }

    function applyRow(modal, row, skipMask) {
        const tr = modal.querySelector('tr[data-erp-lanc-row="' + String(row.i) + '"]');
        if (! tr) {
            return;
        }
        if (row.produto != null) {
            setInput(tr, 'produto', row.produto, skipMask);
            const produtoInput = tr.querySelector('input[data-erp-lanc-enter="produto"]');
            if (produtoInput) {
                produtoInput.title = String(row.produto);
            }
            const produtoText = tr.querySelector('[data-erp-lanc-produto-text]');
            if (produtoText) {
                produtoText.textContent = String(row.produto);
                produtoText.title = String(row.produto);
            }
            if (produtoInput && window.ErpComprasLancEnter && typeof window.ErpComprasLancEnter.atualizarIndicadorDescricao === 'function') {
                window.ErpComprasLancEnter.atualizarIndicadorDescricao(produtoInput);
            }
        }
        setInput(tr, 'qtd', row.qtd, skipMask);
        if (row.qtd != null) {
            tr.setAttribute('data-erp-lanc-qtd', String(row.qtd));
        }
        setCusto(tr, row.vl_custo);
        setInput(tr, 'mg_venda', row.margem_varejo, skipMask);
        setInput(tr, 'venda', row.preco_venda, skipMask);
        setInput(tr, 'mg_atacado', row.margem_atacado, skipMask);
        setInput(tr, 'atacado', row.preco_atacado, skipMask);
        setInput(tr, 'mg_especial', row.margem_especial, skipMask);
        setInput(tr, 'especial', row.preco_especial, skipMask);
    }

    function applyTotais(modal, totais) {
        if (! totais || typeof totais !== 'object') {
            return;
        }
        Object.keys(totais).forEach((key) => {
            const value = totais[key];
            if (value == null || typeof value === 'object') {
                return;
            }
            modal.querySelectorAll(
                'input[data-erp-lanc-totais="' + key + '"], input[data-erp-lanc-total="' + key + '"]'
            ).forEach((input) => {
                if (document.activeElement === input && input.dataset.erpLancDirty === '1') {
                    return;
                }
                input.value = String(value);
            });
        });
    }

    function applyPatch(payload) {
        let data = Array.isArray(payload) ? payload[0] : payload;
        if (data && Array.isArray(data.rows) === false && data.detail) {
            data = Array.isArray(data.detail) ? data.detail[0] : data.detail;
        }
        const modal = modalEl();
        if (! modal || ! data) {
            return;
        }

        const seq = Number(data.seq || 0);
        if (seq > 0 && seq < lastPatchSeq) {
            return;
        }
        if (seq > lastPatchSeq) {
            lastPatchSeq = seq;
        }

        const active = document.activeElement;
        const navigating = window.ErpComprasLancEnter
            && typeof window.ErpComprasLancEnter.isNavigating === 'function'
            && window.ErpComprasLancEnter.isNavigating();
        const skipMask = data.margem === true;

        (data.rows || []).forEach((row) => applyRow(modal, row, skipMask));
        applyTotais(modal, data.totais);

        if (window.ErpComprasLancSelect && typeof window.ErpComprasLancSelect.syncFromModal === 'function') {
            window.ErpComprasLancSelect.syncFromModal();
        }

        if (navigating && active && active instanceof HTMLInputElement && modal.contains(active) && document.activeElement === active) {
            try {
                active.select();
            } catch (error) {
                // ignore
            }
        }
    }

    function bindLivewire() {
        if (! window.Livewire || typeof window.Livewire.on !== 'function' || window.__erpLancGridPatchLivewire) {
            return;
        }
        window.__erpLancGridPatchLivewire = true;
        window.Livewire.on('erp-lanc-grid-patch', (payload) => {
            applyPatch(payload);
        });
        window.Livewire.on('erp-lanc-margem-done', () => {
            setMargemWait(false);
        });
        window.Livewire.on('erp-compras-finalizar-confirm', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            setFinalizarConfirm(!!(data && (data.open === true || data.open === 1 || data.open === '1')));
        });

        if (typeof window.Livewire.hook === 'function') {
            window.Livewire.hook('commit', ({ component, succeed, fail }) => {
                if (! component || component.name !== COMPONENT) {
                    return;
                }
                inflight += 1;
                const done = () => {
                    inflight = Math.max(0, inflight - 1);
                    window.setTimeout(() => restoreModalNegatives(modalEl()), 0);
                };
                succeed(done);
                fail(done);
            });
            window.Livewire.hook('morph.updated', () => {
                window.setTimeout(() => restoreModalNegatives(modalEl()), 0);
            });
        }
    }

    function afterInflight(fn) {
        if (inflight <= 0) {
            fn();
            return;
        }
        const started = Date.now();
        const timer = window.setInterval(() => {
            if (inflight <= 0 || Date.now() - started > 8000) {
                window.clearInterval(timer);
                fn();
            }
        }, 40);
    }

    function flushActiveField() {
        const modal = modalEl();
        const el = document.activeElement;
        if (! modal || ! el || ! modal.contains(el) || typeof el.blur !== 'function') {
            return;
        }
        if (el.matches('input[data-erp-lanc-enter], input[data-erp-lanc-totais]')) {
            el.blur();
        }
    }

    function confirmFinalizarEl() {
        return document.querySelector('[data-erp-compras-finalizar-confirm]');
    }

    function setFinalizarConfirm(open) {
        const el = confirmFinalizarEl();
        if (el) {
            el.hidden = ! open;
        }
    }

    function setFinalizandoWait(on) {
        const modal = modalEl();
        if (! modal) {
            return;
        }

        const wait = modal.querySelector('[data-erp-lanc-finalizar-wait]');
        if (wait) {
            wait.hidden = ! on;
        }

        const btn = modal.querySelector('.erp-compras-lancamento-modal__tool-btn--ok');
        if (btn && ! btn.hasAttribute('data-erp-lanc-finalizar-locked')) {
            if (on) {
                btn.disabled = true;
            } else if (! modal.querySelector('input[data-erp-lanc-margem-pct]')?.disabled) {
                btn.disabled = false;
            }
        }
    }

    function listComprasComponent() {
        const modal = modalEl();
        const host = modal ? modal.closest('[wire\\:id]') : null;
        if (! host || ! window.Livewire || typeof window.Livewire.find !== 'function') {
            return null;
        }

        return window.Livewire.find(host.getAttribute('wire:id'));
    }

    function margemButtonsLockedByStatus(modal) {
        const pct = modal.querySelector('input[data-erp-lanc-margem-pct]');

        return !!(pct && pct.disabled);
    }

    function setMargemWait(on) {
        const modal = modalEl();
        margemApplying = !! on;
        if (margemWaitTimer) {
            window.clearTimeout(margemWaitTimer);
            margemWaitTimer = 0;
        }
        if (! modal) {
            return;
        }

        const wait = modal.querySelector('[data-erp-lanc-margem-wait]');
        if (wait) {
            wait.hidden = ! on;
        }

        const locked = margemButtonsLockedByStatus(modal);
        modal.querySelectorAll('.erp-compras-lancamento-modal__margem-btn').forEach((btn) => {
            btn.disabled = !! on || locked;
        });

        if (on) {
            margemWaitTimer = window.setTimeout(() => {
                setMargemWait(false);
            }, 45000);
        }
    }

    function aplicarMargemClick(event) {
        const btn = event.target.closest('[data-erp-lanc-aplicar-margem]');
        if (! btn || ! btn.closest('.erp-compras-lancamento-modal')) {
            return;
        }

        if (margemApplying || btn.disabled) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        const nivel = String(btn.getAttribute('data-erp-lanc-aplicar-margem') || '');
        if (nivel !== 'varejo' && nivel !== 'atacado' && nivel !== 'especial') {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        setMargemWait(true);

        const modal = btn.closest('.erp-compras-lancamento-modal');
        const pctInput = modal ? modal.querySelector('input[data-erp-lanc-margem-pct="' + nivel + '"]') : null;
        const pct = pctInput ? String(pctInput.value || '') : '';
        const component = listComprasComponent();

        if (! component || typeof component.call !== 'function') {
            setMargemWait(false);
            return;
        }

        Promise.resolve(component.call('aplicarLancamentoMargem', nivel, pct))
            .catch(() => {})
            .finally(() => {
                setMargemWait(false);
            });
    }

    function isGatedButton(btn) {
        if (! btn) {
            return false;
        }
        const click = String(btn.getAttribute('wire:click') || '');
        if (/finalizarCompraLancamento|closeCompraLancamento/.test(click) && btn.closest('.erp-compras-lancamento-modal')) {
            return true;
        }
        if (btn.classList.contains('erp-compras-confirm-modal__btn--yes')) {
            return true;
        }
        if (btn.classList.contains('erp-compras-parcelas-modal__action--ok')) {
            return true;
        }

        return false;
    }

    function gateAction(event) {
        const btn = event.target.closest('button');
        if (! isGatedButton(btn)) {
            return;
        }
        if (btn.dataset.erpLancGate === 'go') {
            delete btn.dataset.erpLancGate;
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        flushActiveField();
        afterInflight(() => {
            btn.dataset.erpLancGate = 'go';
            btn.click();
        });
    }

    document.addEventListener('click', aplicarMargemClick, true);
    document.addEventListener('click', gateAction, true);
    document.addEventListener('input', (event) => {
        const el = event.target;
        if (el && el.matches && el.matches('.erp-compras-lancamento-modal input[data-erp-lanc-enter], .erp-compras-lancamento-modal input[data-erp-lanc-totais]')) {
            el.dataset.erpLancDirty = '1';
        }
    }, true);
    document.addEventListener('focusin', (event) => {
        const el = event.target;
        if (el && el.matches && el.matches('.erp-compras-lancamento-modal input[data-erp-lanc-enter], .erp-compras-lancamento-modal input[data-erp-lanc-totais]')) {
            el.dataset.erpLancDirty = '0';
        }
    }, true);
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') {
            return;
        }
        const confirm = document.querySelector('.erp-compras-confirm-modal__btn--yes');
        if (! confirm || confirm.dataset.erpLancGate === 'go') {
            return;
        }
        if (! document.querySelector('.erp-compras-confirm-modal')) {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        flushActiveField();
        afterInflight(() => {
            confirm.dataset.erpLancGate = 'go';
            confirm.click();
        });
    }, true);

    document.addEventListener('livewire:init', () => {
        bindLivewire();
        restoreModalNegatives(modalEl());
    });
    bindLivewire();
    restoreModalNegatives(modalEl());

    window.addEventListener('erp-compras-finalizar-confirm', (event) => {
        const detail = event.detail || {};
        const data = Array.isArray(detail) ? detail[0] : detail;
        setFinalizarConfirm(!!(data && (data.open === true || data.open === 1 || data.open === '1')));
    });

    window.ErpComprasLancGrid = {
        applyPatch: applyPatch,
        setFinalizarConfirm: setFinalizarConfirm,
        setFinalizandoWait: setFinalizandoWait,
        recalcCustoLocal(modal, index) {
            const tr = modal?.querySelector('tr[data-erp-lanc-row="' + String(index) + '"]');
            if (! tr) {
                return;
            }
            const qtdInput = tr.querySelector('input[data-erp-lanc-enter="qtd"]');
            const oldQtd = parseBr(tr.getAttribute('data-erp-lanc-qtd') || qtdInput?.getAttribute('value'), 3);
            const newQtd = parseBr(qtdInput?.value, 3);
            const oldCusto = parseBr(tr.querySelector('[data-erp-lanc-custo]')?.getAttribute('data-erp-lanc-custo'), 2);
            if (! (oldQtd > 0) || ! (newQtd > 0) || ! (oldCusto > 0)) {
                return;
            }
            setCusto(tr, formatBr((oldCusto * oldQtd) / newQtd, 2));
            tr.setAttribute('data-erp-lanc-qtd', formatBr(newQtd, 3));
        },
    };
})();
