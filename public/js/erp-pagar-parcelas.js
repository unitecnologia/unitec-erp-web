/**
 * Prévia de parcelas do lançamento de Contas a Pagar.
 * Cálculo só no navegador: divisão, vencimentos e rótulo 01/06.
 */
(function () {
    const VERSION = 'v4-pagar-parcelas-preview';

    if (window.__erpPagarParcelasVersion === VERSION) {
        return;
    }

    window.__erpPagarParcelasVersion = VERSION;

    let manual = false;
    let timer = null;
    let ocupado = false;
    let ultimoPreview = '';
    let observerModal = null;

    function modal() {
        return document.getElementById('erp-pagar-form-modal');
    }

    function aberto(root) {
        if (! root) {
            return false;
        }

        if (root.getAttribute('aria-hidden') === 'true') {
            return false;
        }

        return (root.style?.display || '') !== 'none';
    }

    function campo(root, seletor) {
        return root ? root.querySelector(seletor) : null;
    }

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function rotulo(n, total) {
        return pad2(n) + '/' + pad2(total);
    }

    function parseDataBr(raw) {
        const texto = String(raw || '').trim();
        let dia;
        let mes;
        let ano;

        if (/^\d{2}\/\d{2}\/\d{4}$/.test(texto)) {
            const p = texto.split('/');
            dia = Number(p[0]);
            mes = Number(p[1]);
            ano = Number(p[2]);
        } else if (/^\d{4}-\d{2}-\d{2}$/.test(texto)) {
            const p = texto.split('-');
            ano = Number(p[0]);
            mes = Number(p[1]);
            dia = Number(p[2]);
        } else {
            return null;
        }

        const dt = new Date(ano, mes - 1, dia);
        if (dt.getFullYear() !== ano || dt.getMonth() !== mes - 1 || dt.getDate() !== dia) {
            return null;
        }

        return { ano: ano, mes: mes, dia: dia };
    }

    function formatDataBr(partes) {
        return pad2(partes.dia) + '/' + pad2(partes.mes) + '/' + partes.ano;
    }

    function addDias(partes, dias) {
        const dt = new Date(partes.ano, partes.mes - 1, partes.dia + dias);

        return { ano: dt.getFullYear(), mes: dt.getMonth() + 1, dia: dt.getDate() };
    }

    function addMeses(partes, meses) {
        const base = new Date(partes.ano, partes.mes - 1 + meses, 1);
        const ultimo = new Date(base.getFullYear(), base.getMonth() + 1, 0).getDate();
        const dia = Math.min(partes.dia, ultimo);

        return { ano: base.getFullYear(), mes: base.getMonth() + 1, dia: dia };
    }

    function parseMoney(raw) {
        const texto = String(raw || '').trim();
        if (texto === '') {
            return null;
        }

        const normalizado = texto.replace(/\./g, '').replace(',', '.');
        if (! /^-?\d+(\.\d+)?$/.test(normalizado)) {
            return null;
        }

        const valor = Number(normalizado);
        if (! Number.isFinite(valor)) {
            return null;
        }

        return Math.round(valor * 100) / 100;
    }

    function formatMoney(valor) {
        return valor.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function inteiro(raw, min, max) {
        const texto = String(raw || '').trim();
        if (! /^\d+$/.test(texto)) {
            return null;
        }

        const n = Number(texto);
        if (n < min || n > max) {
            return null;
        }

        return n;
    }

    function distribuir(total, parcelas) {
        const centavos = Math.round(total * 100);
        const base = Math.floor(centavos / parcelas);
        const resto = centavos % parcelas;
        const valores = [];

        for (let i = 0; i < parcelas; i += 1) {
            const parte = base + (i === parcelas - 1 ? resto : 0);
            valores.push(parte / 100);
        }

        return valores;
    }

    function lerCampos(root) {
        const vencEl = campo(root, '[data-erp-pagar-vencimento]');
        const valorEl = campo(root, '[data-erp-pagar-valor]');
        const parcEl = campo(root, '[data-erp-pagar-parcelas]');
        const intEl = campo(root, '[data-erp-pagar-intervalo]');
        const uniEl = campo(root, '[data-erp-pagar-unidade]');

        return {
            vencimento: vencEl ? vencEl.value : '',
            valor: valorEl ? valorEl.value : '',
            parcelas: parcEl ? parcEl.value : '1',
            intervalo: intEl ? intEl.value : '1',
            unidade: uniEl ? uniEl.value : 'meses',
            parcEl: parcEl,
            intEl: intEl,
            uniEl: uniEl,
        };
    }

    function montar(campos) {
        const parcelas = inteiro(campos.parcelas, 1, 120);
        if (parcelas === null) {
            return { erro: 'Informe a quantidade de parcelas entre 1 e 120.', linhas: [] };
        }

        if (parcelas <= 1) {
            return { erro: '', linhas: [] };
        }

        const intervalo = inteiro(campos.intervalo, 1, 3650);
        if (intervalo === null) {
            return { erro: 'Informe o intervalo em dias ou meses.', linhas: [] };
        }

        const unidade = campos.unidade === 'dias' ? 'dias' : 'meses';
        const valor = parseMoney(campos.valor);
        if (valor === null || valor <= 0) {
            return { erro: 'Informe um valor maior que zero.', linhas: [] };
        }

        const base = parseDataBr(campos.vencimento);
        if (! base) {
            return { erro: 'Informe o vencimento no formato DD/MM/AAAA.', linhas: [] };
        }

        const valores = distribuir(valor, parcelas);
        const linhas = [];

        for (let i = 0; i < parcelas; i += 1) {
            const passo = intervalo * i;
            const venc = i === 0
                ? base
                : (unidade === 'dias' ? addDias(base, passo) : addMeses(base, passo));

            linhas.push({
                rotulo: rotulo(i + 1, parcelas),
                vencimento: formatDataBr(venc),
                valor_br: formatMoney(valores[i]),
            });
        }

        return { erro: '', linhas: linhas };
    }

    function previewEls(root) {
        return {
            box: campo(root, '[data-erp-pagar-preview]'),
            body: campo(root, '[data-erp-pagar-preview-body]'),
            erro: campo(root, '[data-erp-pagar-preview-erro]'),
        };
    }

    function render(root, resultado) {
        const els = previewEls(root);
        if (! els.box || ! els.body) {
            return;
        }

        els.body.innerHTML = '';

        if (resultado.erro) {
            els.box.hidden = false;
            if (els.erro) {
                els.erro.hidden = false;
                els.erro.textContent = resultado.erro;
            }
            return;
        }

        if (els.erro) {
            els.erro.hidden = true;
            els.erro.textContent = '';
        }

        if (resultado.linhas.length === 0) {
            els.box.hidden = true;
            return;
        }

        resultado.linhas.forEach(function (linha) {
            const tr = document.createElement('tr');
            tr.innerHTML = '<td></td><td></td><td></td>';
            tr.children[0].textContent = linha.rotulo;

            const venc = document.createElement('input');
            venc.type = 'text';
            venc.className = 'erp-pagar-form-modal__input';
            venc.value = linha.vencimento;
            venc.setAttribute('data-erp-pagar-preview-venc', '1');
            venc.setAttribute('data-mask', 'date-br');
            venc.setAttribute('data-erp-date', '');
            venc.setAttribute('data-erp-date-wire', 'br');
            venc.setAttribute('placeholder', 'DD/MM/AAAA');
            venc.setAttribute('maxlength', '10');
            venc.setAttribute('inputmode', 'numeric');
            venc.setAttribute('autocomplete', 'off');
            tr.children[1].appendChild(venc);

            const valor = document.createElement('input');
            valor.type = 'text';
            valor.className = 'erp-pagar-form-modal__input erp-pagar-form-modal__input--money';
            valor.value = linha.valor_br;
            valor.setAttribute('data-erp-pagar-preview-valor', '1');
            valor.setAttribute('data-mask', 'money-br');
            valor.setAttribute('inputmode', 'decimal');
            valor.setAttribute('autocomplete', 'off');
            tr.children[2].appendChild(valor);

            els.body.appendChild(tr);
        });

        els.box.hidden = false;

        if (window.ErpDatepicker && typeof window.ErpDatepicker.init === 'function') {
            window.ErpDatepicker.init(els.body);
        }

        if (window.ErpMasks && typeof window.ErpMasks.init === 'function') {
            window.ErpMasks.init(els.body);
        }
    }

    function atualizarIntervalo(campos) {
        const parcelas = inteiro(campos.parcelas, 1, 120);
        const unico = parcelas === null || parcelas <= 1;

        if (campos.intEl) {
            campos.intEl.disabled = unico;
        }
        if (campos.uniEl) {
            campos.uniEl.disabled = unico;
        }
    }

    function normalizarDatas(root) {
        if (! root) {
            return;
        }

        root.querySelectorAll('input[data-erp-date], input[data-mask="date-br"]').forEach(function (input) {
            const atual = String(input.value || '').trim();
            const partes = parseDataBr(atual);
            if (partes) {
                input.value = formatDataBr(partes);
            }
        });

        root.querySelectorAll('input[data-erp-date], input[data-mask="date-br"]').forEach(function (input) {
            const atual = String(input.value || '').trim();
            const partes = parseDataBr(atual);
            if (partes) {
                input.value = formatDataBr(partes);
            }
        });
    }

    function chavePreview(campos, resultado) {
        return JSON.stringify({
            parcelas: campos.parcelas,
            intervalo: campos.intervalo,
            unidade: campos.unidade,
            vencimento: campos.vencimento,
            valor: campos.valor,
            erro: resultado.erro,
            linhas: resultado.linhas,
        });
    }

    function recalcular(forcar) {
        if (ocupado) {
            return;
        }

        const root = modal();
        if (! aberto(root) || ! campo(root, '[data-erp-pagar-parcelas]')) {
            return;
        }

        ocupado = true;

        try {
            normalizarDatas(root);

            const campos = lerCampos(root);
            atualizarIntervalo(campos);

            if (manual && ! forcar) {
                return;
            }

            const resultado = montar(campos);
            const chave = chavePreview(campos, resultado);

            if (! forcar && chave === ultimoPreview) {
                return;
            }

            manual = false;
            ultimoPreview = chave;
            render(root, resultado);
        } finally {
            ocupado = false;
        }
    }

    function agendar() {
        clearTimeout(timer);
        timer = setTimeout(function () {
            recalcular(true);
        }, 40);
    }

    function coletar(root) {
        const campos = lerCampos(root);
        const parcelas = inteiro(campos.parcelas, 1, 120);

        if (parcelas === null) {
            return { erro: 'Informe a quantidade de parcelas entre 1 e 120.', parcelas: [] };
        }

        if (parcelas <= 1) {
            return { erro: '', parcelas: [] };
        }

        const body = campo(root, '[data-erp-pagar-preview-body]');
        const rows = body ? Array.from(body.querySelectorAll('tr')) : [];

        if (rows.length !== parcelas) {
            const gerado = montar(campos);
            if (gerado.erro) {
                return { erro: gerado.erro, parcelas: [] };
            }
            return {
                erro: '',
                parcelas: gerado.linhas.map(function (linha) {
                    return { vencimento: linha.vencimento, valor_br: linha.valor_br };
                }),
            };
        }

        const lista = [];
        let soma = 0;

        for (let i = 0; i < rows.length; i += 1) {
            const venc = rows[i].querySelector('[data-erp-pagar-preview-venc]');
            const valorEl = rows[i].querySelector('[data-erp-pagar-preview-valor]');
            const vencimento = venc ? String(venc.value || '').trim() : '';
            const valor = parseMoney(valorEl ? valorEl.value : '');

            if (! parseDataBr(vencimento)) {
                return { erro: 'Parcela ' + rotulo(i + 1, parcelas) + ' com vencimento inválido.', parcelas: [] };
            }

            if (valor === null || valor <= 0) {
                return { erro: 'Parcela ' + rotulo(i + 1, parcelas) + ' com valor inválido.', parcelas: [] };
            }

            soma += Math.round(valor * 100);
            lista.push({ vencimento: vencimento, valor_br: formatMoney(valor) });
        }

        const total = parseMoney(campos.valor);
        if (total === null || Math.round(total * 100) !== soma) {
            return { erro: 'A soma das parcelas deve ser igual ao valor total.', parcelas: [] };
        }

        return { erro: '', parcelas: lista };
    }

    function mostrarErro(root, mensagem) {
        const els = previewEls(root);
        if (! els.box || ! els.erro) {
            return;
        }

        els.box.hidden = false;
        els.erro.hidden = false;
        els.erro.textContent = mensagem;
    }

    function salvar(wire, abrirNovo, setBusy) {
        if (window.__erpPagarSalvando) {
            return;
        }

        const root = modal();
        const coletado = coletar(root);

        if (coletado.erro) {
            mostrarErro(root, coletado.erro);
            return;
        }

        window.__erpPagarSalvando = true;
        if (typeof setBusy === 'function') {
            setBusy(true);
        }

        Promise.resolve(wire.salvarContaFormComPreview(coletado.parcelas, !! abrirNovo))
            .finally(function () {
                window.__erpPagarSalvando = false;
                if (typeof setBusy === 'function') {
                    setBusy(false);
                }
            });
    }

    function onCampo(event) {
        const root = modal();
        if (! aberto(root) || ! root.contains(event.target)) {
            return;
        }

        const alvo = event.target;
        if (! (alvo instanceof HTMLElement)) {
            return;
        }

        if (alvo.closest('[data-erp-pagar-preview]')) {
            if (alvo.matches('[data-erp-pagar-preview-venc], [data-erp-pagar-preview-valor]')) {
                manual = true;
            }
            return;
        }

        if (
            alvo.matches('[data-erp-pagar-vencimento], [data-erp-pagar-valor], [data-erp-pagar-parcelas], [data-erp-pagar-intervalo], [data-erp-pagar-unidade]')
        ) {
            agendar();
        }
    }

    document.addEventListener('input', onCampo, true);
    document.addEventListener('change', onCampo, true);

    document.addEventListener('livewire:navigated', function () {
        manual = false;
        recalcular(true);
    });

    function aposAtualizacao() {
        observarModal();

        const root = modal();
        if (! aberto(root)) {
            return;
        }

        normalizarDatas(root);
        if (! manual) {
            recalcular(false);
        }
    }

    function ligarLivewire() {
        if (! window.Livewire || typeof window.Livewire.hook !== 'function') {
            return;
        }

        if (window.__erpPagarParcelasLwHooked === VERSION) {
            return;
        }

        window.__erpPagarParcelasLwHooked = VERSION;

        window.Livewire.hook('morph.updated', aposAtualizacao);

        if (typeof window.Livewire.on === 'function') {
            window.Livewire.on('erp-masks-refresh', aposAtualizacao);
            window.Livewire.on('erp-pagar-form-focus', function () {
                manual = false;
                aposAtualizacao();
                setTimeout(aposAtualizacao, 40);
            });
        }
    }

    document.addEventListener('livewire:init', ligarLivewire);
    ligarLivewire();

    function observarModal() {
        const root = modal();
        if (! root) {
            return;
        }

        if (observerModal) {
            observerModal.disconnect();
        }

        observerModal = new MutationObserver(function () {
            if (aberto(root)) {
                recalcular(false);
            } else {
                manual = false;
                ultimoPreview = '';
            }
        });

        observerModal.observe(root, { attributes: true, attributeFilter: ['style', 'aria-hidden'] });
    }

    observarModal();

    window.ErpPagarParcelas = {
        salvar: salvar,
        recalcular: function () {
            recalcular(true);
        },
    };
})();
