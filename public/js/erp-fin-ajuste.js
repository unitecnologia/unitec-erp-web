/**
 * Ajuste % ↔ R$ do fechamento (PDV) — mesmo comportamento da Tela de Vendas.
 * Digitação local (sem remorph por tecla); flush ao concluir.
 *
 * Finalizadora: ao mudar desconto/acréscimo, linhas NÃO manuais acompanham o total.
 * Manual = digitação real no valor (input); foco/seleção NÃO conta como manual.
 * Flags manuais vivem em memória (sobrevivem ao morph do Livewire).
 * Rebalance só quando o total líquido muda (ou forceRebalance).
 */
(function (global) {
    'use strict';

    /** @type {Record<number, true>} */
    const payManualFlags = Object.create(null);
    /** Valores digitados (sobrevivem ao morph do Livewire). */
    /** @type {Record<number, string>} */
    const payTypedValues = Object.create(null);
    /** Valor pintado pelo sistema (atalho, desconto automático, rebalance); some ao digitar. */
    /** @type {Record<number, number>} */
    const payAutoValues = Object.create(null);
    /** Ordem da última digitação em cada finalizadora. */
    /** @type {Record<number, number>} */
    const payDigitadoEm = Object.create(null);
    let payDigitacaoSeq = 0;
    /** Atalho de forma sem resposta: o que for digitado após a tecla vence a resposta. */
    /** @type {{ sessao: string|null, marca: number, pendentes: number }|null} */
    let payAtalho = null;
    /** @type {number|null} */
    let lastRebalanceTotal = null;
    /** Abertura do F7 (data-erp-pdv-fin-sessao) dona da memória acima. */
    /** @type {string|null} */
    let paySessao = null;

    function resetPayState() {
        Object.keys(payManualFlags).forEach((k) => {
            delete payManualFlags[k];
        });
        Object.keys(payTypedValues).forEach((k) => {
            delete payTypedValues[k];
        });
        Object.keys(payAutoValues).forEach((k) => {
            delete payAutoValues[k];
        });
        Object.keys(payDigitadoEm).forEach((k) => {
            delete payDigitadoEm[k];
        });
        payAtalho = null;
        lastRebalanceTotal = null;
    }

    /**
     * Nova abertura do F7 nunca herda valores/flags da anterior.
     * Sem o atributo (Tela de Vendas / OS reusam o markup) a memória segue como antes.
     */
    function ensurePaySessao() {
        const sessao = finRoot()?.getAttribute?.('data-erp-pdv-fin-sessao');
        if (! sessao || sessao === paySessao) {
            return;
        }

        resetPayState();
        paySessao = sessao;
    }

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

    /** Valor / % / R$ do F7 (PDV) e da Tela de Vendas — não inclui cliente, CPF nem informações. */
    function isClosingNumericInput(el) {
        if (! (el instanceof HTMLInputElement)) {
            return false;
        }

        if (el.dataset?.erpFvAjuste && el.closest?.('.erp-fv-fin__ajuste')) {
            return true;
        }

        const id = typeof el.id === 'string' ? el.id : '';

        if (id.startsWith('erp-pdv-finalizar-valor-') && el.closest?.('.erp-pdv-finalizar')) {
            return true;
        }

        if (id.startsWith('erp-fv-finalizar-valor-') && el.closest?.('.erp-fv-fin')) {
            return true;
        }

        return el.dataset?.erpPdvMoneyInput === '1'
            && !! el.closest?.('.erp-pdv-finalizar, .erp-fv-fin');
    }

    function sanitizeClosingNumericText(raw) {
        return String(raw ?? '').replace(/[^\d.,\-]/g, '');
    }

    function isClosingNumericClipboardKey(event) {
        if (! event.ctrlKey && ! event.metaKey) {
            return false;
        }

        const letter = (event.key || '').toLowerCase();

        return letter === 'a' || letter === 'c' || letter === 'v' || letter === 'x'
            || event.code === 'KeyA' || event.code === 'KeyC'
            || event.code === 'KeyV' || event.code === 'KeyX';
    }

    function insertClosingNumericText(input, raw) {
        const clean = sanitizeClosingNumericText(raw);

        if (! clean) {
            return;
        }

        const start = input.selectionStart ?? String(input.value || '').length;
        const end = input.selectionEnd ?? String(input.value || '').length;
        const value = String(input.value || '');
        input.value = value.slice(0, start) + clean + value.slice(end);

        const caret = start + clean.length;

        try {
            input.setSelectionRange(caret, caret);
        } catch {
            // ignore
        }

        if (window.ErpMasks?.isBrDecimalMask?.(input.dataset.mask)) {
            delete input.dataset.erpMaskSynced;
            window.ErpMasks.apply(input, { sync: false });
        }

        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function indexFromPagamentoInput(el) {
        const m = String(el?.id || '').match(/^erp-pdv-finalizar-valor-(\d+)$/);
        return m ? Number.parseInt(m[1], 10) : -1;
    }

    function markPayManual(index) {
        if (index < 0) {
            return;
        }

        ensurePaySessao();
        payManualFlags[index] = true;
        delete payAutoValues[index];
        const input = document.getElementById('erp-pdv-finalizar-valor-' + index);
        if (input) {
            input.dataset.erpPdvPayManual = '1';
            delete input.dataset.erpPdvPayAuto;
            payTypedValues[index] = String(input.value || '');
        }
    }

    function markPayAuto(index) {
        if (index < 0) {
            return;
        }

        ensurePaySessao();
        delete payManualFlags[index];
        delete payTypedValues[index];
        const input = document.getElementById('erp-pdv-finalizar-valor-' + index);
        if (input) {
            delete input.dataset.erpPdvPayManual;
            input.dataset.erpPdvPayAuto = '1';
            payAutoValues[index] = parseMoney(input.value);
        } else {
            delete payAutoValues[index];
        }
    }

    /**
     * Ainda é o valor que o sistema pintou (sem digitação)? Crédito do cliente fica de fora:
     * é limitado ao saldo e não pode crescer com o total.
     */
    function isPayAutoIntacto(el, index) {
        ensurePaySessao();
        if (index < 0 || payManualFlags[index] === true
            || ! Object.prototype.hasOwnProperty.call(payAutoValues, index)) {
            return false;
        }

        const row = document.getElementById('erp-pdv-finalizar-row-' + index);
        if (row?.getAttribute?.('data-icone') === 'voucher') {
            return false;
        }

        return Math.abs(parseMoney(el?.value) - payAutoValues[index]) < 0.005;
    }

    /**
     * Operador digitou nesta finalizadora depois da tecla de um atalho ainda sem resposta?
     * Crédito do cliente fica de fora: é limitado ao saldo e vale o valor do servidor.
     */
    function digitadoDuranteAtalho(index) {
        ensurePaySessao();
        if (! payAtalho || index < 0
            || ! Object.prototype.hasOwnProperty.call(payDigitadoEm, index)) {
            return false;
        }

        const row = document.getElementById('erp-pdv-finalizar-row-' + index);
        if (row?.getAttribute?.('data-icone') === 'voucher') {
            return false;
        }

        return payDigitadoEm[index] > payAtalho.marca;
    }

    function isPayManual(el, index) {
        ensurePaySessao();
        const idx = index >= 0 ? index : indexFromPagamentoInput(el);

        return payManualFlags[idx] === true || el?.dataset?.erpPdvPayManual === '1';
    }

    /**
     * Snapshot do campo de finalizadora em foco (valor + caret) para sobreviver ao morph.
     * @returns {{ index: number, value: string, start: number, end: number }|null}
     */
    function snapshotFocusedPagamento() {
        const active = document.activeElement;
        if (! isPagamentoValorInput(active)) {
            return null;
        }

        const index = indexFromPagamentoInput(active);
        if (index < 0) {
            return null;
        }

        ensurePaySessao();
        // Foco num valor automático (ex.: atalho A) não é digitação: segue acompanhando o total.
        const auto = isPayAutoIntacto(active, index);
        if (! auto) {
            // Atualiza snapshot digitado com o valor atual (pode estar à frente do último input event).
            payTypedValues[index] = String(active.value || '');
            payManualFlags[index] = true;
        }

        let start = 0;
        let end = 0;
        try {
            start = active.selectionStart ?? String(active.value || '').length;
            end = active.selectionEnd ?? start;
        } catch (_) {
            start = String(active.value || '').length;
            end = start;
        }

        return {
            index,
            value: auto ? String(active.value || '') : payTypedValues[index],
            start,
            end,
            sessao: paySessao,
            auto,
        };
    }

    /**
     * @param {{ index: number, value: string, start: number, end: number, sessao: string|null, auto?: boolean }|null} snap
     */
    function restoreFocusedPagamento(snap) {
        if (! snap || snap.index < 0) {
            return;
        }

        ensurePaySessao();
        if (snap.sessao !== paySessao) {
            return;
        }

        const input = document.getElementById('erp-pdv-finalizar-valor-' + snap.index);
        if (! input) {
            return;
        }

        // Automático: só devolve foco/caret; o valor é o do servidor/rebalance.
        if (! snap.auto) {
            const kept = Object.prototype.hasOwnProperty.call(payTypedValues, snap.index)
                ? payTypedValues[snap.index]
                : snap.value;

            if (String(input.value || '') !== String(kept || '')) {
                input.value = kept;
                delete input.dataset.erpMaskSynced;
            }

            input.dataset.erpPdvPayManual = '1';
            delete input.dataset.erpPdvPayAuto;
        }

        try {
            if (document.activeElement !== input) {
                input.focus({ preventScroll: true });
            }
        } catch (_) {
            try {
                input.focus();
            } catch (__) {
                // ignore
            }
        }

        const len = String(input.value || '').length;
        const start = Math.max(0, Math.min(snap.start, len));
        const end = Math.max(0, Math.min(snap.end, len));
        try {
            input.setSelectionRange(start, end);
        } catch (_) {
            // ignore
        }
    }

    function restorePayManualFlags(root) {
        ensurePaySessao();
        pagamentoInputs(root).forEach((el) => {
            const index = indexFromPagamentoInput(el);
            if (payManualFlags[index] !== true) {
                return;
            }

            el.dataset.erpPdvPayManual = '1';
            delete el.dataset.erpPdvPayAuto;

            // Recoloca o que o operador digitou (morph do Livewire costuma voltar 0,00).
            if (Object.prototype.hasOwnProperty.call(payTypedValues, index)) {
                const kept = payTypedValues[index];
                if (String(el.value || '') !== kept) {
                    const focused = document.activeElement === el;
                    el.value = kept;
                    delete el.dataset.erpMaskSynced;
                    // Com foco: não aplicar milhar (evita "1234" → "1.234" no meio da digitação).
                    if (! focused) {
                        window.ErpMasks?.apply?.(el, { sync: false, thousands: true });
                    }
                }
            }
        });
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
        // Tela de Vendas reutiliza o markup do F7, mas o flush é outro método.
        // Chamar aplicarAjusteFinalizarDoDom aqui gera 500 (método inexistente).
        if (finRoot()?.closest?.('.erp-fv-fin')) {
            return;
        }

        const sessaoAgendada = finRoot()?.getAttribute?.('data-erp-pdv-fin-sessao') || null;

        const run = () => {
            flushAjusteTimer = null;
            const root = finRoot();
            if (root?.closest?.('.erp-fv-fin')) {
                return;
            }
            if ((root?.getAttribute?.('data-erp-pdv-fin-sessao') || null) !== sessaoAgendada) {
                return;
            }
            const component = finLivewireComponent(root);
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
        flushAjusteTimer = setTimeout(run, 180);
    }

    /**
     * @param {number} index
     * @param {number} valorNum
     * @param {{ force?: boolean }} [opts] force=true: atalho/desconto automático (pode sobrescrever foco)
     */
    function paintPagamentoValor(index, valorNum, opts) {
        const input = document.getElementById('erp-pdv-finalizar-valor-' + index);
        if (! input) {
            return;
        }

        const force = opts?.force === true;
        const focado = document.activeElement === input;
        // Valor automático intacto acompanha o total mesmo com foco (não há digitação em andamento).
        const acompanhar = ! force && isPayAutoIntacto(input, index);
        // Não apagar digitação em andamento (troco / parcial).
        if (! force && ! acompanhar && focado) {
            markPayManual(index);
            return;
        }
        if (! force && ! acompanhar && isPayManual(input, index)) {
            return;
        }

        const texto = formatMoney(valorNum);
        if (input.value !== texto) {
            input.value = texto;
        }

        markPayAuto(index);
        delete input.dataset.erpMaskSynced;
        window.ErpMasks?.apply?.(input, { sync: false, thousands: true });
        syncPagamentoLivewire(input, input.value || texto);
        payAutoValues[index] = parseMoney(input.value);
        if (acompanhar && focado) {
            try {
                input.select();
            } catch (_) {
                // ignore
            }
        }

        const row = document.getElementById('erp-pdv-finalizar-row-' + index);
        row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', valorNum > 0.009);
    }

    /**
     * Atualiza finalizadoras automáticas para o novo total líquido.
     * Linhas manuais (digitadas) nunca são alteradas.
     */
    function rebalancePagamento(root, total) {
        restorePayManualFlags(root);

        const inputs = pagamentoInputs(root);
        if (! inputs.length) {
            return;
        }

        const padraoDinheiro = root.getAttribute('data-erp-pdv-pag-padrao-dinheiro') === '1';
        const rows = Array.from(root.querySelectorAll('.erp-pdv-finalizar__pay-row'));

        const meta = inputs.map((el) => {
            const index = indexFromPagamentoInput(el);
            const valor = parseMoney(el.value);
            const manual = isPayManual(el, index);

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

        // Uma finalizadora não manual:
        // - pintada pelo sistema e intacta (atalho A, desconto automático) → acompanha o novo total
        // - valor ≈ total → ok acompanhar
        // - valor < total → parcial (misto): NÃO expandir (libera as outras formas)
        // - valor > total → troco: não puxar de volta
        // - input focado → não mexer (digitação em andamento)
        if (comValor.length === 1 && ! comValor[0].manual) {
            const only = comValor[0];
            if (isPayAutoIntacto(only.el, only.index)) {
                paintPagamentoValor(only.index, total);
                return;
            }
            if (document.activeElement === only.el) {
                markPayManual(only.index);
                return;
            }
            if (only.valor > total + 0.009) {
                markPayManual(only.index);
                return;
            }
            if (only.valor < total - 0.009) {
                // PIX 60,91 com total 80,91: trava parcial e deixa DINHEIRO receber o restante.
                markPayManual(only.index);
                return;
            }
            paintPagamentoValor(only.index, total);
            return;
        }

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
        // Não reduzir linha que já está acima do restante (troco / digitação).
        if (alvo.valor > restante + 0.009 && isPayManual(alvo.el, alvo.index)) {
            return;
        }
        paintPagamentoValor(alvo.index, restante);
    }

    function computeTotalLiquido(root) {
        const baseAttr = root.querySelector('[data-erp-fv-ajuste-base]')?.getAttribute('data-erp-fv-ajuste-base');
        const base = Number.isFinite(Number(baseAttr)) ? Number(baseAttr) : 0;
        const pctDesc = ajusteEl(root, 'desconto-pct');
        const valDesc = ajusteEl(root, 'desconto-valor');
        const pctAcr = ajusteEl(root, 'acrescimo-pct');
        const valAcr = ajusteEl(root, 'acrescimo-valor');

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

        return Math.max(0, Math.round((base + acrEfetivo - descEfetivo) * 100) / 100);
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

        const pagamentos = pagamentoInputs(root).map((el) => {
            if (window.ErpMasks?.isBrDecimalMask?.(el.dataset.mask) && window.ErpMasks.finalizeMaskValue) {
                const finalized = window.ErpMasks.finalizeMaskValue(el);
                if (document.activeElement !== el && el.value !== finalized) {
                    el.value = finalized;
                }

                return String(finalized || '0,00');
            }

            return String(el.value || '0,00');
        });

        const payload = {
            desconto_pct: read('desconto-pct'),
            desconto_valor: read('desconto-valor'),
            acrescimo_pct: read('acrescimo-pct'),
            acrescimo_valor: read('acrescimo-valor'),
            pagamentos,
        };

        const sessao = root.getAttribute('data-erp-pdv-fin-sessao');
        if (sessao) {
            payload.sessao = sessao;
        }

        return payload;
    };

    /**
     * @param {string|null} sourceKind
     * @param {{ rebalance?: boolean, forceRebalance?: boolean }} [opts]
     */
    global.erpPdvRecalcFinAjuste = function (sourceKind, opts) {
        const root = finRoot();
        if (! root) {
            return;
        }

        restorePayManualFlags(root);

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

        const total = computeTotalLiquido(root);
        const totalChanged = lastRebalanceTotal === null
            || Math.abs(total - lastRebalanceTotal) > 0.009;
        const allowRebalance = ! opts || opts.rebalance !== false;
        const shouldRebalance = allowRebalance && (
            opts?.forceRebalance === true
            || sourceKind != null
            || totalChanged
        );

        if (shouldRebalance) {
            rebalancePagamento(root, total);
            lastRebalanceTotal = total;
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

    /**
     * Repasse POS: pinta o acréscimo (wire:ignore) e, se informado, só a linha do cartão.
     * Não rebalanceia as outras finalizadoras — misto, parcial, troco e digitação manual ficam.
     * markPayAuto nessa linha impede o morph de recolocar o valor de antes da taxa.
     *
     * @param {string} valorBr
     * @param {string} pctBr
     * @param {number|null} [payIndex]
     * @param {string|null} [payValorBr]
     */
    global.erpPdvSyncFinAcrescimo = function (valorBr, pctBr, payIndex, payValorBr) {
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

        const idx = Number(payIndex);
        if (Number.isInteger(idx) && idx >= 0 && payValorBr != null && payValorBr !== '') {
            paintPagamentoValor(idx, parseMoney(payValorBr), { force: true });
        }

        const total = computeTotalLiquido(root);
        lastRebalanceTotal = total;
        updateTotaisUi(root, total);
    };

    /**
     * Desconto automático / limpeza: pinta %/R$ e, se informado, a finalizadora no valor líquido.
     * Evita troco indevido (pagamento antigo > total novo).
     *
     * @param {string} valorBr
     * @param {string} pctBr
     * @param {number|null} [payIndex]
     * @param {string|null} [payValorBr]
     */
    global.erpPdvSyncFinDesconto = function (valorBr, pctBr, payIndex, payValorBr) {
        const root = finRoot();
        if (! root) {
            return;
        }

        const valDesc = ajusteEl(root, 'desconto-valor');
        const pctDesc = ajusteEl(root, 'desconto-pct');

        if (valDesc) {
            valDesc.value = String(valorBr ?? '0,00');
            delete valDesc.dataset.erpMaskSynced;
        }

        if (pctDesc) {
            pctDesc.value = String(pctBr ?? '0,00');
        }

        if (payIndex != null && payIndex >= 0 && payValorBr != null && payValorBr !== '') {
            // Atalho / desconto automático: força o valor líquido (sem gerar troco indevido).
            // Digitado após a tecla do atalho: mantém o valor do operador (troco/parcial).
            if (! digitadoDuranteAtalho(Number(payIndex))) {
                paintPagamentoValor(Number(payIndex), parseMoney(payValorBr), { force: true });
            }
            lastRebalanceTotal = computeTotalLiquido(root);
            updateTotaisUi(root, lastRebalanceTotal);
            return;
        }

        global.erpPdvRecalcFinAjuste?.(null, { forceRebalance: true });
    };

    function paintDescontoAjuste(root, valorBr, pctBr) {
        if (! root) {
            return;
        }

        const valDesc = ajusteEl(root, 'desconto-valor');
        const pctDesc = ajusteEl(root, 'desconto-pct');

        if (valDesc) {
            valDesc.value = String(valorBr ?? '0,00');
            delete valDesc.dataset.erpMaskSynced;
        }

        if (pctDesc) {
            pctDesc.value = String(pctBr ?? '0,00');
        }
    }

    /** Tela de Vendas: pinta %/R$ do desconto sem remorph (mesmos data-erp-fv-ajuste). */
    global.erpFvSyncFinDesconto = function (valorBr, pctBr) {
        paintDescontoAjuste(document.querySelector('.erp-fv-fin'), valorBr, pctBr);
        if (typeof global.erpFvRecalcAjusteLocal === 'function') {
            global.erpFvRecalcAjusteLocal(null);
        }
    };

    /** API para o focus pós-atalho marcar preenchimento automático. */
    global.erpFinIsClosingNumericInput = isClosingNumericInput;
    global.erpFinSanitizeNumericText = sanitizeClosingNumericText;

    /**
     * Índice da única finalizadora com valor, se ela ainda é automática (sem digitação); senão null.
     * Base da troca de forma com uma tecla (P → C → A).
     */
    global.erpPdvPagamentoAutoUnico = function () {
        const root = finRoot();
        if (! root || root.closest?.('.erp-fv-fin')) {
            return null;
        }

        const comValor = pagamentoInputs(root).filter((el) => parseMoney(el.value) > 0.009);
        if (comValor.length !== 1) {
            return null;
        }

        const index = indexFromPagamentoInput(comValor[0]);

        return isPayAutoIntacto(comValor[0], index) ? index : null;
    };

    /**
     * Servidor transferiu o valor para outra forma: zera a origem na tela (segue automática).
     * Só no F7 que pediu a troca; resposta de outra abertura não toca no campo.
     */
    global.erpPdvZerarPagamentoAuto = function (index, sessao) {
        const atual = finRoot()?.getAttribute?.('data-erp-pdv-fin-sessao') || null;
        if (! sessao || atual !== sessao) {
            return;
        }

        const idx = Number(index);
        if (Number.isInteger(idx) && idx >= 0 && ! digitadoDuranteAtalho(idx)) {
            paintPagamentoValor(idx, 0, { force: true });
        }
    };

    /**
     * Tecla de forma de pagamento pressionada. Devolve o F7 dono da marca
     * (passar para erpPdvAtalhoPagamentoConcluido).
     */
    global.erpPdvAtalhoPagamentoIniciado = function () {
        ensurePaySessao();
        if (payAtalho && payAtalho.sessao === paySessao) {
            payAtalho.pendentes++;
        } else {
            payAtalho = { sessao: paySessao, marca: payDigitacaoSeq, pendentes: 1 };
        }

        return paySessao;
    };

    global.erpPdvAtalhoPagamentoConcluido = function (sessao) {
        if (! payAtalho || payAtalho.sessao !== sessao) {
            return;
        }

        payAtalho.pendentes--;
        if (payAtalho.pendentes <= 0) {
            payAtalho = null;
        }
    };

    global.erpPdvDigitadoDuranteAtalho = digitadoDuranteAtalho;

    global.erpPdvMarkPayAuto = markPayAuto;
    global.erpPdvMarkPayManual = markPayManual;
    global.erpPdvIsPayManual = isPayManual;
    global.erpPdvRestorePayManualFlags = restorePayManualFlags;
    global.erpPdvResetPayManualState = function () {
        if (flushAjusteTimer) {
            clearTimeout(flushAjusteTimer);
            flushAjusteTimer = null;
        }
        resetPayState();
        paySessao = null;
    };

    if (! global.__erpPdvFinAjusteBound) {
        global.__erpPdvFinAjusteBound = true;

        document.addEventListener('keydown', (event) => {
            const el = event.target;
            if (! isClosingNumericInput(el)) {
                return;
            }

            if (isClosingNumericClipboardKey(event) || event.altKey) {
                return;
            }

            if (event.ctrlKey || event.metaKey) {
                return;
            }

            const key = event.key || '';

            if (key.length === 1 && /[A-Za-z]/.test(key)) {
                event.preventDefault();
            }
        }, true);

        document.addEventListener('beforeinput', (event) => {
            const el = event.target;
            if (! isClosingNumericInput(el)) {
                return;
            }

            if (event.inputType !== 'insertText' && event.inputType !== 'insertCompositionText') {
                return;
            }

            if (/[A-Za-z]/.test(String(event.data || ''))) {
                event.preventDefault();
            }
        }, true);

        document.addEventListener('paste', (event) => {
            const el = event.target;
            if (! isClosingNumericInput(el)) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            insertClosingNumericText(el, (event.clipboardData || window.clipboardData)?.getData('text') || '');
        }, true);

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
                const index = indexFromPagamentoInput(el);
                ensurePaySessao();
                payDigitadoEm[index] = ++payDigitacaoSeq;
                payTypedValues[index] = String(el.value || '');
                markPayManual(index);
                // Sem sync Livewire a cada tecla: commit no blur (wire:model.blur + máscara).
                // Sync parcial ("3") + refresh finalizava "3,00" e engolia o próximo dígito.
                const row = document.getElementById('erp-pdv-finalizar-row-' + index);
                row?.classList.toggle(
                    'erp-pdv-finalizar__pay-row--filled',
                    parseMoney(el.value) > 0.009,
                );
                // Atualiza restante/troco sem mexer nas linhas.
                global.erpPdvRecalcFinAjuste?.(null, { rebalance: false });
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
            if (isPagamentoValorInput(el)) {
                // Após finalize da máscara (capture): guarda "30,00" para sobreviver a morph.
                const index = indexFromPagamentoInput(el);
                if (index >= 0 && isPayManual(el, index)) {
                    payTypedValues[index] = String(el.value || '');
                }
                return;
            }
            if (! isAjusteInput(el)) {
                return;
            }
            global.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste);
            scheduleFlushFinAjuste(true);
        }, false);

        let pendingMorph = false;
        /** @type {{ index: number, value: string, start: number, end: number }|null} */
        let morphFocusSnap = null;
        const scheduleAfterMorph = () => {
            // Captura caret/foco sincronamente (antes do rAF / remount).
            if (! morphFocusSnap) {
                morphFocusSnap = snapshotFocusedPagamento();
            }
            if (pendingMorph) {
                return;
            }
            pendingMorph = true;
            requestAnimationFrame(() => {
                pendingMorph = false;
                const snap = morphFocusSnap;
                morphFocusSnap = null;
                const root = finRoot();
                if (! root?.querySelector?.('[data-erp-fv-ajuste]')) {
                    return;
                }
                restorePayManualFlags(root);
                // Sem force: só rebalanceia se o total líquido mudou.
                global.erpPdvRecalcFinAjuste?.(null);
                restoreFocusedPagamento(snap);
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
            const finMorphTouched = (el) => !!(el
                && (el.matches?.('.erp-pdv-finalizar, .erp-pdv-finalizar *')
                    || el.querySelector?.('.erp-pdv-finalizar, [data-erp-pdv-fin-total], [data-erp-pdv-fin-restante], [id^="erp-pdv-finalizar-valor-"]')
                    || el.matches?.('[data-erp-pdv-fin-total], [data-erp-pdv-fin-restante], [id^="erp-pdv-finalizar-valor-"]')));

            // Antes do morph: caret/valor ainda são os digitados.
            global.Livewire.hook('morph', ({ el }) => {
                if (! finMorphTouched(el)) {
                    return;
                }
                morphFocusSnap = snapshotFocusedPagamento() || morphFocusSnap;
            });
            global.Livewire.hook('morph.updated', ({ el }) => {
                if (! finMorphTouched(el)) {
                    return;
                }
                scheduleAfterMorph();
            });
        };
        bindMorph();
        document.addEventListener('livewire:init', bindMorph);
    }
})(window);
