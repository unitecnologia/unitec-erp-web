/**
 * Ajuste % ↔ R$ do fechamento (PDV) — mesmo comportamento da Tela de Vendas.
 * Digitação local (sem remorph por tecla); flush ao concluir.
 *
 * Finalizadora: ao mudar desconto/acréscimo, linhas NÃO manuais acompanham o total.
 * Manual = digitação real no valor (input); foco/seleção NÃO conta como manual.
 * Paint sempre sincroniza Livewire (senão remorph restaura o valor antigo).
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

    function isPagamentoValorInput(el) {
        return el instanceof HTMLInputElement
            && typeof el.id === 'string'
            && el.id.startsWith('erp-pdv-finalizar-valor-')
            && !! el.closest?.('.erp-pdv-finalizar');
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

    function pagamentoInputs(root) {
        const scope = root || finRoot() || document;

        return Array.from(scope.querySelectorAll('[id^="erp-pdv-finalizar-valor-"]'))
            .filter((el) => el instanceof HTMLInputElement);
    }

    function somaPagamentos(root) {
        let soma = 0;
        pagamentoInputs(root).forEach((el) => {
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

    function finLivewireComponent(fromEl) {
        try {
            const root = (fromEl && fromEl.closest?.('[wire\\:id]'))
                || document.querySelector('.erp-pdv-finalizar')?.closest?.('[wire\\:id]')
                || document.querySelector('[wire\\:id]');
            const id = root?.getAttribute?.('wire:id');

            return id && window.Livewire ? window.Livewire.find(id) : null;
        } catch (_) {
            return null;
        }
    }

    function syncPagamentoLivewire(input, texto) {
        if (! input) {
            return;
        }

        // Atualiza o snapshot do Livewire (senão ErpMasks.refresh / morph devolve o total antigo).
        if (window.ErpMasks && typeof window.ErpMasks.syncLivewire === 'function') {
            delete input.dataset.erpMaskSynced;
            window.ErpMasks.syncLivewire(input, texto, false);
            return;
        }

        try {
            const component = finLivewireComponent(input);
            const field = Array.from(input.attributes || [])
                .find((a) => a.name.startsWith('wire:model'))?.value;
            if (component && field && typeof component.set === 'function') {
                component.set(field, texto, false);
            }
        } catch (_) {
            // ignore
        }
    }

    let flushAjusteTimer = null;
    let flushAjusteInFlight = null;

    function scheduleFlushFinAjuste(immediate) {
        const run = () => {
            flushAjusteTimer = null;
            const component = finLivewireComponent(finRoot());
            if (! component || typeof component.call !== 'function') {
                return;
            }

            const payload = global.erpPdvCollectFinAjuste?.();
            if (! payload) {
                return;
            }

            flushAjusteInFlight = Promise.resolve(component.call('aplicarAjusteFinalizarDoDom', payload))
                .catch(() => null)
                .finally(() => {
                    flushAjusteInFlight = null;
                });
        };

        if (immediate) {
            if (flushAjusteTimer) {
                clearTimeout(flushAjusteTimer);
                flushAjusteTimer = null;
            }
            run();
            return;
        }

        if (flushAjusteTimer) {
            clearTimeout(flushAjusteTimer);
        }
        // Debounce: alinha servidor sem remorph a cada tecla; evita ErpMasks restaurar total antigo.
        flushAjusteTimer = setTimeout(run, 180);
    }

    function paintPagamentoValor(index, valorNum) {
        const input = document.getElementById('erp-pdv-finalizar-valor-' + index);
        if (! input) {
            return;
        }

        const texto = formatMoney(valorNum);
        if (input.value !== texto) {
            input.value = texto;
        }

        // Ajuste automático: não é edição manual (foco/select também não).
        delete input.dataset.erpPdvPayManual;
        input.dataset.erpPdvPayAuto = '1';
        delete input.dataset.erpMaskSynced;
        window.ErpMasks?.apply?.(input, { sync: false, thousands: true });
        syncPagamentoLivewire(input, input.value || texto);

        const row = document.getElementById('erp-pdv-finalizar-row-' + index);
        row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', valorNum > 0.009);
    }

    function indexFromPagamentoInput(el) {
        const m = String(el?.id || '').match(/^erp-pdv-finalizar-valor-(\d+)$/);
        return m ? Number.parseInt(m[1], 10) : -1;
    }

    /**
     * Atualiza finalizadoras automáticas para o novo total.
     * - 1 linha com valor e não-manual → vai para o total.
     * - Várias linhas → a não-manual com valor (ou selecionada) recebe o restante.
     * - Linhas com data-erp-pdv-pay-manual=1 não são alteradas.
     */
    function rebalancePagamento(root, total) {
        const inputs = pagamentoInputs(root);
        if (! inputs.length) {
            return;
        }

        const padraoDinheiro = root.getAttribute('data-erp-pdv-pag-padrao-dinheiro') === '1';
        const rows = Array.from(root.querySelectorAll('.erp-pdv-finalizar__pay-row'));

        const meta = inputs.map((el) => {
            const index = indexFromPagamentoInput(el);
            const valor = parseMoney(el.value);
            const manual = el.dataset.erpPdvPayManual === '1';

            return { el, index, valor, manual };
        }).filter((m) => m.index >= 0);

        const comValor = meta.filter((m) => m.valor > 0.009);
        const autoComValor = comValor.filter((m) => ! m.manual);

        if (comValor.length === 0) {
            if (padraoDinheiro && meta[0] && ! meta[0].manual) {
                paintPagamentoValor(meta[0].index, total);
            }
            return;
        }

        // Uma única finalizadora preenchida e automática → acompanha o total.
        if (comValor.length === 1 && ! comValor[0].manual) {
            paintPagamentoValor(comValor[0].index, total);
            return;
        }

        // Várias: escolhe a linha automática a ajustar (selecionada, senão a auto com valor).
        let alvo = null;
        const selectedIdx = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
        if (selectedIdx >= 0) {
            alvo = autoComValor.find((m) => m.index === selectedIdx)
                || meta.find((m) => m.index === selectedIdx && ! m.manual) || null;
        }
        if (! alvo && autoComValor.length === 1) {
            alvo = autoComValor[0];
        }
        if (! alvo && autoComValor.length > 1) {
            // Preferir a que “fecha” o total atual (cobria o restante).
            alvo = autoComValor[autoComValor.length - 1];
        }
        if (! alvo) {
            return;
        }

        let outros = 0;
        comValor.forEach((m) => {
            if (m.index !== alvo.index) {
                outros += m.valor;
            }
        });
        outros = Math.round(outros * 100) / 100;
        const restante = Math.max(0, Math.round((total - outros) * 100) / 100);
        paintPagamentoValor(alvo.index, restante);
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

        const pagamentos = pagamentoInputs(root).map((el) => String(el.value || '0,00'));

        return {
            desconto_pct: read('desconto-pct'),
            desconto_valor: read('desconto-valor'),
            acrescimo_pct: read('acrescimo-pct'),
            acrescimo_valor: read('acrescimo-valor'),
            pagamentos,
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

        // Sempre rebalanceia finalizadoras automáticas (também após morph).
        if (! opts || opts.rebalance !== false) {
            rebalancePagamento(root, total);
        }

        updateTotaisUi(root, total);
    };

    global.erpPdvFlushFinAjuste = function (component) {
        if (flushAjusteTimer) {
            clearTimeout(flushAjusteTimer);
            flushAjusteTimer = null;
        }

        const target = component || finLivewireComponent(finRoot());
        const payload = global.erpPdvCollectFinAjuste();
        if (! payload || ! target || typeof target.call !== 'function') {
            return flushAjusteInFlight || Promise.resolve();
        }

        flushAjusteInFlight = Promise.resolve(target.call('aplicarAjusteFinalizarDoDom', payload))
            .catch(() => null)
            .finally(() => {
                flushAjusteInFlight = null;
            });

        return flushAjusteInFlight;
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

        global.erpPdvRecalcFinAjuste?.(null);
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
            if (isPagamentoValorInput(el)) {
                // Somente digitação real marca como manual (foco/select não).
                el.dataset.erpPdvPayManual = '1';
                delete el.dataset.erpPdvPayAuto;
                return;
            }
            if (! isAjusteInput(el)) {
                return;
            }
            global.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste);
            scheduleFlushFinAjuste(false);
        });

        document.addEventListener('blur', (event) => {
            const el = event.target;
            if (! isAjusteInput(el)) {
                return;
            }
            global.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste);
            scheduleFlushFinAjuste(true);
        }, false);

        // Após remorph Livewire + ErpMasks.refresh: realinhar finalizadora (rAF depois do refresh).
        let pendingMorph = false;
        const scheduleAfterMorph = () => {
            if (pendingMorph) {
                return;
            }
            pendingMorph = true;
            requestAnimationFrame(() => {
                pendingMorph = false;
                if (document.querySelector('.erp-pdv-finalizar [data-erp-fv-ajuste]')) {
                    global.erpPdvRecalcFinAjuste?.(null);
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
                if (! el) {
                    return;
                }
                const touchedFin = el.matches?.('.erp-pdv-finalizar, .erp-pdv-finalizar *')
                    || el.querySelector?.('.erp-pdv-finalizar, [data-erp-pdv-fin-total], [data-erp-pdv-fin-restante], [id^="erp-pdv-finalizar-valor-"]')
                    || el.matches?.('[data-erp-pdv-fin-total], [data-erp-pdv-fin-restante], [id^="erp-pdv-finalizar-valor-"]');
                if (! touchedFin) {
                    return;
                }
                scheduleAfterMorph();
            });
        };
        bindMorph();
        document.addEventListener('livewire:init', bindMorph);
    }
})(window);
