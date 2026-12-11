/**
 * Ajuste % ↔ R$ do fechamento (PDV) — mesmo comportamento da Tela de Vendas.
 * Digitação local (sem remorph por tecla); flush ao concluir.
 */
(function (global) {
    'use strict';

    function parseMoney(raw) {
        if (typeof global.erpFvParseMoneyBr === 'function') {
            return global.erpFvParseMoneyBr(raw);
        }

        const s = String(raw ?? '').trim();
        if (! s) {
            return 0;
        }

        const neg = s.startsWith('-');
        const limpo = s.replace(/[^\d,.\-]/g, '').replace('-', '');
        if (! limpo) {
            return 0;
        }

        let n;
        if (limpo.includes(',')) {
            n = Number.parseFloat(limpo.replace(/\./g, '').replace(',', '.'));
        } else {
            n = Number.parseFloat(limpo);
        }

        if (! Number.isFinite(n)) {
            return 0;
        }

        return Math.round((neg ? -n : n) * 100) / 100;
    }

    function formatMoney(value) {
        if (typeof global.erpFvFormatMoneyBr === 'function') {
            return global.erpFvFormatMoneyBr(value);
        }

        const n = Math.round((Number(value) || 0) * 100) / 100;
        const neg = n < 0;
        const abs = Math.abs(n);
        const [intPart, frac] = abs.toFixed(2).split('.');
        const intFmt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

        return (neg ? '-' : '') + intFmt + ',' + frac;
    }

    function ajusteParse(raw) {
        const cleaned = String(raw ?? '').replace(/[^\d.,]/g, '');

        return parseMoney(cleaned);
    }

    function finRoot() {
        return document.querySelector('.erp-pdv-finalizar');
    }

    function ajusteEl(root, kind) {
        return root?.querySelector?.('[data-erp-fv-ajuste="' + kind + '"]') ?? null;
    }

    function isAjusteInput(el) {
        return el instanceof HTMLInputElement
            && !! el.dataset?.erpFvAjuste
            && !! el.closest?.('.erp-pdv-finalizar .erp-fv-fin__ajuste');
    }

    function selecionarAjuste(el) {
        if (! isAjusteInput(el)) {
            return;
        }

        el.removeAttribute('readonly');
        try {
            el.select();
        } catch (_) {
            // ignore
        }
    }

    function somaPagamentos(root) {
        let soma = 0;
        root.querySelectorAll('[id^="erp-pdv-finalizar-valor-"]').forEach((el) => {
            soma += parseMoney(el.value);
        });

        return Math.round(soma * 100) / 100;
    }

    function updateTotaisUi(root, total) {
        const texto = formatMoney(total);
        root.querySelectorAll('[data-erp-pdv-fin-total], [data-erp-dividir-total-src]').forEach((el) => {
            el.textContent = texto;
        });

        const split = root.querySelector('[data-erp-dividir-conta]');
        if (split) {
            split.setAttribute('data-erp-dividir-total', total.toFixed(2));
        }

        const informado = somaPagamentos(root);
        const restante = Math.max(0, Math.round((total - informado) * 100) / 100);
        const troco = Math.max(0, Math.round((informado - total) * 100) / 100);

        const restEl = root.querySelector('[data-erp-pdv-fin-restante]');
        const trocoEl = root.querySelector('[data-erp-pdv-fin-troco]');
        if (restEl) {
            restEl.textContent = formatMoney(restante);
        }
        if (trocoEl) {
            trocoEl.textContent = formatMoney(troco);
        }
    }

    function rebalancePagamento(root, total) {
        const padraoDinheiro = root.getAttribute('data-erp-pdv-pag-padrao-dinheiro') === '1';
        const first = document.getElementById('erp-pdv-finalizar-valor-0');
        if (! first) {
            return;
        }

        const informado = somaPagamentos(root);
        if (! padraoDinheiro && informado <= 0) {
            return;
        }

        const texto = formatMoney(total);
        if (first.value !== texto) {
            first.value = texto;
            delete first.dataset.erpMaskSynced;
        }

        const row = document.getElementById('erp-pdv-finalizar-row-0');
        row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', total > 0.009);
    }

    global.erpPdvCollectFinAjuste = function () {
        const root = finRoot();
        if (! root || ! root.querySelector('[data-erp-fv-ajuste]')) {
            return null;
        }

        const read = (kind) => {
            const el = ajusteEl(root, kind);

            return el ? String(el.value || '') : '';
        };

        return {
            desconto_pct: read('desconto-pct'),
            desconto_valor: read('desconto-valor'),
            acrescimo_pct: read('acrescimo-pct'),
            acrescimo_valor: read('acrescimo-valor'),
        };
    };

    global.erpPdvRecalcFinAjuste = function (sourceKind, opts) {
        const root = finRoot();
        if (! root) {
            return;
        }

        const baseAttr = root.querySelector('[data-erp-fv-ajuste-base]')?.getAttribute('data-erp-fv-ajuste-base');
        const base = Number.isFinite(Number(baseAttr)) ? Number(baseAttr) : 0;
        const pctDesc = ajusteEl(root, 'desconto-pct');
        const valDesc = ajusteEl(root, 'desconto-valor');
        const pctAcr = ajusteEl(root, 'acrescimo-pct');
        const valAcr = ajusteEl(root, 'acrescimo-valor');

        if (sourceKind === 'desconto-pct' && pctDesc && valDesc) {
            valDesc.value = formatMoney((base * ajusteParse(pctDesc.value)) / 100);
            delete valDesc.dataset.erpMaskSynced;
        } else if (sourceKind === 'desconto-valor' && pctDesc && valDesc) {
            const desc = ajusteParse(valDesc.value);
            pctDesc.value = base > 0 ? formatMoney((desc / base) * 100) : '0,00';
        } else if (sourceKind === 'acrescimo-pct' && pctAcr && valAcr) {
            valAcr.value = formatMoney((base * ajusteParse(pctAcr.value)) / 100);
            delete valAcr.dataset.erpMaskSynced;
        } else if (sourceKind === 'acrescimo-valor' && pctAcr && valAcr) {
            const acr = ajusteParse(valAcr.value);
            pctAcr.value = base > 0 ? formatMoney((acr / base) * 100) : '0,00';
        }

        const descValor = valDesc ? ajusteParse(valDesc.value) : 0;
        const descPct = pctDesc ? ajusteParse(pctDesc.value) : 0;
        const acrValor = valAcr ? ajusteParse(valAcr.value) : 0;
        const acrPct = pctAcr ? ajusteParse(pctAcr.value) : 0;

        const descEfetivo = descValor > 0
            ? Math.min(descValor, Math.max(0, base))
            : (descPct > 0 ? (base * descPct) / 100 : 0);
        const acrEfetivo = acrValor > 0
            ? acrValor
            : (acrPct > 0 ? (base * acrPct) / 100 : 0);

        const total = Math.max(0, Math.round((base + acrEfetivo - descEfetivo) * 100) / 100);

        if (! opts || opts.rebalance !== false) {
            rebalancePagamento(root, total);
        }

        updateTotaisUi(root, total);
    };

    global.erpPdvFlushFinAjuste = function (component) {
        const payload = global.erpPdvCollectFinAjuste();
        if (! payload || ! component || typeof component.call !== 'function') {
            return Promise.resolve();
        }

        return Promise.resolve(component.call('aplicarAjusteFinalizarDoDom', payload));
    };

    /** Atualiza inputs wire:ignore após repasse POS (evita DOM stale no confirm). */
    global.erpPdvSyncFinAcrescimo = function (valorBr, pctBr) {
        const root = finRoot();
        if (! root) {
            return;
        }

        const valAcr = ajusteEl(root, 'acrescimo-valor');
        const pctAcr = ajusteEl(root, 'acrescimo-pct');

        if (valAcr) {
            valAcr.value = String(valorBr ?? '0,00');
            delete valAcr.dataset.erpMaskSynced;
        }

        if (pctAcr) {
            pctAcr.value = String(pctBr ?? '0,00');
        }

        global.erpPdvRecalcFinAjuste?.(null, { rebalance: false });
    };

    if (! global.__erpPdvFinAjusteBound) {
        global.__erpPdvFinAjusteBound = true;

        document.addEventListener('focusin', (event) => selecionarAjuste(event.target), true);
        document.addEventListener('mouseup', (event) => {
            const el = event.target;
            if (! isAjusteInput(el)) {
                return;
            }
            event.preventDefault();
            selecionarAjuste(el);
        }, true);

        document.addEventListener('input', (event) => {
            const el = event.target;
            if (! isAjusteInput(el)) {
                return;
            }
            global.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste);
        });

        document.addEventListener('blur', (event) => {
            const el = event.target;
            if (! isAjusteInput(el)) {
                return;
            }
            global.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste);
        }, false);

        // Remorph de pagamento não pode apagar totais baseados no ajuste ainda só no DOM.
        let pendingMorph = false;
        const scheduleAfterMorph = () => {
            if (pendingMorph) {
                return;
            }
            pendingMorph = true;
            queueMicrotask(() => {
                pendingMorph = false;
                if (document.querySelector('.erp-pdv-finalizar [data-erp-fv-ajuste]')) {
                    global.erpPdvRecalcFinAjuste?.(null, { rebalance: false });
                }
            });
        };
        const bindMorph = () => {
            if (! global.Livewire || typeof global.Livewire.hook !== 'function') {
                return;
            }
            if (global.__erpPdvFinAjusteMorphHook) {
                return;
            }
            global.__erpPdvFinAjusteMorphHook = true;
            global.Livewire.hook('morph.updated', ({ el }) => {
                if (! el?.querySelector?.('[data-erp-pdv-fin-total], [data-erp-pdv-fin-restante]')
                    && ! el?.matches?.('[data-erp-pdv-fin-total], [data-erp-pdv-fin-restante]')) {
                    return;
                }
                scheduleAfterMorph();
            });
        };
        bindMorph();
        document.addEventListener('livewire:init', bindMorph);
    }
})(window);
