(function () {
    const VERSION = 'v9-transf-print-dialog';
    if (window.__erpEstoqueTransfVersion === VERSION) {
        return;
    }
    window.__erpEstoqueTransfVersion = VERSION;

    let searchTimer = 0;
    let confirmLock = false;

    function modalEl() {
        return document.querySelector('.erp-estoque-transf-modal');
    }

    function wireOf(modal) {
        const root = modal && modal.closest('[wire\\:id]');
        if (! root || ! window.Livewire) {
            return null;
        }
        return window.Livewire.find(root.getAttribute('wire:id'));
    }

    function parseQty(value) {
        const raw = String(value ?? '').trim();
        if (raw === '') {
            return 0;
        }
        if (raw.indexOf(',') >= 0) {
            return Number(raw.replace(/\./g, '').replace(',', '.')) || 0;
        }
        return Number(raw) || 0;
    }

    function fmtQty(value) {
        return Number(value || 0).toLocaleString('pt-BR', {
            minimumFractionDigits: 3,
            maximumFractionDigits: 3,
        });
    }

    function fmtMoney(value) {
        return Number(value || 0).toLocaleString('pt-BR', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
    }

    function readonly(modal) {
        return modal && modal.getAttribute('data-erp-transf-readonly') === '1';
    }

    function digitado(modal) {
        return modal && modal.getAttribute('data-erp-transf-digitado') === '1';
    }

    function gridBody(modal) {
        return modal ? modal.querySelector('[data-erp-transf-grid]') : null;
    }

    function unitarioDaLinha(tr) {
        const input = tr.querySelector('[data-erp-transf-preco]');
        if (input) {
            return parseQty(input.value);
        }
        const span = tr.querySelector('[data-erp-transf-unitario]');
        if (span) {
            return parseQty(span.textContent);
        }
        return Number(tr.getAttribute('data-valor-unitario') || 0);
    }

    function recalcRow(tr) {
        if (! tr) {
            return;
        }
        const origem = Number(tr.getAttribute('data-saldo-origem') || 0);
        const destino = Number(tr.getAttribute('data-saldo-destino') || 0);
        const input = tr.querySelector('[data-erp-transf-qtd]');
        const qtd = input ? parseQty(input.value) : parseQty(tr.querySelector('td:nth-child(6)')?.textContent);
        const unitario = unitarioDaLinha(tr);
        const total = Math.round(qtd * unitario * 100) / 100;
        tr.setAttribute('data-valor-unitario', String(unitario));
        const fo = tr.querySelector('[data-erp-transf-final-origem]');
        const fd = tr.querySelector('[data-erp-transf-final-destino]');
        const tot = tr.querySelector('[data-erp-transf-total]');
        if (fo) {
            fo.textContent = fmtQty(origem - qtd);
        }
        if (fd) {
            fd.textContent = fmtQty(destino + qtd);
        }
        if (tot) {
            tot.textContent = fmtMoney(total);
        }
    }

    function recalcTotais(modal) {
        const body = gridBody(modal);
        if (! body) {
            return;
        }
        const rows = body.querySelectorAll('[data-erp-transf-row]');
        let qtd = 0;
        let valor = 0;
        rows.forEach((tr) => {
            const input = tr.querySelector('[data-erp-transf-qtd]');
            const q = input ? parseQty(input.value) : parseQty(tr.children[5]?.textContent);
            qtd += q;
            valor += Math.round(q * unitarioDaLinha(tr) * 100) / 100;
        });
        const p = modal.querySelector('[data-erp-transf-total-produtos]');
        const qEl = modal.querySelector('[data-erp-transf-total-qtd]');
        const vEl = modal.querySelector('[data-erp-transf-total-valor]');
        if (p) {
            p.textContent = String(rows.length);
        }
        if (qEl) {
            qEl.textContent = fmtQty(qtd);
        }
        if (vEl) {
            vEl.textContent = fmtMoney(valor);
        }
    }

    function reindex(modal) {
        const body = gridBody(modal);
        if (! body) {
            return;
        }
        body.querySelectorAll('[data-erp-transf-row]').forEach((tr, idx) => {
            tr.setAttribute('data-erp-transf-row', String(idx));
            const input = tr.querySelector('[data-erp-transf-qtd]');
            if (input) {
                input.setAttribute('data-row-index', String(idx));
            }
            const preco = tr.querySelector('[data-erp-transf-preco]');
            if (preco) {
                preco.setAttribute('data-row-index', String(idx));
            }
            const btn = tr.querySelector('[data-erp-transf-remove]');
            if (btn) {
                btn.setAttribute('data-erp-transf-remove', String(idx));
            }
        });
    }

    function emptyRow(modal) {
        const body = gridBody(modal);
        if (! body || body.querySelector('[data-erp-transf-row]')) {
            return;
        }
        const cols = readonly(modal) ? 10 : 11;
        body.innerHTML = '<tr data-erp-transf-empty><td colspan="' + cols + '">Nenhum item</td></tr>';
    }

    function rowHtml(item, somenteLeitura, precoDigitado) {
        const qtdCell = somenteLeitura
            ? item.qtd
            : '<input type="text" class="erp-estoque-transf-modal__qtd" data-erp-transf-qtd data-row-index="' + item.index + '" value="' + item.qtd + '" inputmode="decimal" autocomplete="off">';
        const unitCell = (! somenteLeitura && precoDigitado)
            ? '<input type="text" class="erp-estoque-transf-modal__qtd" data-erp-transf-preco data-row-index="' + item.index + '" value="' + escapeHtml(item.valor_unitario || '0,00') + '" inputmode="decimal" autocomplete="off">'
            : '<span data-erp-transf-unitario>' + escapeHtml(item.valor_unitario || '0,00') + '</span>';
        const acao = somenteLeitura
            ? ''
            : '<td class="erp-estoque-transf-modal__acao"><button type="button" data-erp-transf-remove="' + item.index + '" title="Remover" aria-label="Remover">✕</button></td>';

        return '<tr data-erp-transf-row="' + item.index + '" data-saldo-origem="' + item.saldo_origem_n + '" data-saldo-destino="' + item.saldo_destino_n + '" data-valor-unitario="' + (item.valor_unitario_n || 0) + '">'
            + '<td>' + escapeHtml(item.codigo) + '</td>'
            + '<td class="erp-estoque-transf-modal__prod" title="' + escapeHtml(item.descricao) + '">' + escapeHtml(item.descricao) + '</td>'
            + '<td class="erp-estoque-transf-modal__un">' + escapeHtml(item.unidade) + '</td>'
            + '<td class="erp-estoque-transf-modal__num" data-erp-transf-saldo-origem>' + escapeHtml(item.saldo_origem) + '</td>'
            + '<td class="erp-estoque-transf-modal__num" data-erp-transf-saldo-destino>' + escapeHtml(item.saldo_destino) + '</td>'
            + '<td class="erp-estoque-transf-modal__num">' + qtdCell + '</td>'
            + '<td class="erp-estoque-transf-modal__num">' + unitCell + '</td>'
            + '<td class="erp-estoque-transf-modal__num" data-erp-transf-total>' + escapeHtml(item.valor_total || '0,00') + '</td>'
            + '<td class="erp-estoque-transf-modal__num" data-erp-transf-final-origem">' + escapeHtml(item.final_origem) + '</td>'
            + '<td class="erp-estoque-transf-modal__num" data-erp-transf-final-destino">' + escapeHtml(item.final_destino) + '</td>'
            + acao
            + '</tr>';
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function upsertRow(payload) {
        const modal = modalEl();
        const body = gridBody(modal);
        if (! modal || ! body || ! payload || ! payload.item) {
            return;
        }
        const item = payload.item;
        const empty = body.querySelector('[data-erp-transf-empty]');
        if (empty) {
            empty.remove();
        }
        const existing = body.querySelector('[data-erp-transf-row="' + item.index + '"]');
        const html = rowHtml(item, readonly(modal), digitado(modal));
        if (existing) {
            existing.outerHTML = html;
        } else {
            body.insertAdjacentHTML('beforeend', html);
        }
        recalcTotais(modal);
    }

    function renderSuggest(detail) {
        const modal = modalEl();
        const box = modal && modal.querySelector('[data-erp-transf-suggest]');
        if (! box) {
            return;
        }
        const itens = (detail && detail.itens) || [];
        const selected = Number((detail && detail.selected) || 0);
        if (! itens.length) {
            box.hidden = true;
            box.innerHTML = '';
            return;
        }
        box.hidden = false;
        box.innerHTML = itens.map((item, idx) => {
            return '<button type="button" data-erp-transf-sug="' + item.id + '" class="' + (idx === selected ? 'is-selected' : '') + '">'
                + '<strong>' + escapeHtml(item.codigo) + '</strong>'
                + '<span>' + escapeHtml(item.descricao) + '</span>'
                + '<span>disp. ' + escapeHtml(item.disponivel) + '</span>'
                + '</button>';
        }).join('');
    }

    function focusCampo(input) {
        if (! input) {
            return;
        }
        input.removeAttribute('readonly');
        input.focus();
        input.select();
    }

    function focusBusca() {
        focusCampo(document.getElementById('erp-transf-busca'));
    }

    function inclusaoQtd(modal) {
        return modal ? modal.querySelector('[data-erp-transf-inc-qtd]') : null;
    }

    function inclusaoPreco(modal) {
        return modal ? modal.querySelector('[data-erp-transf-inc-preco]') : null;
    }

    function limparInclusao(modal) {
        const qtd = inclusaoQtd(modal);
        const preco = inclusaoPreco(modal);
        if (qtd) {
            qtd.value = '1';
        }
        if (preco) {
            preco.value = '0,00';
            if (! digitado(modal)) {
                preco.setAttribute('readonly', 'readonly');
                preco.setAttribute('data-erp-locked', '1');
                preco.setAttribute('tabindex', '-1');
                preco.closest('.erp-estoque-transf-modal__field--inc')?.classList.add('erp-estoque-transf-modal__field--locked');
            }
        }
    }

    function aplicarInclusao(detail) {
        const modal = modalEl();
        if (! modal || ! detail) {
            return;
        }
        const qtd = inclusaoQtd(modal);
        const preco = inclusaoPreco(modal);
        if (qtd) {
            qtd.value = detail.qtd || '1';
        }
        if (preco) {
            preco.value = detail.valor || '0,00';
            if (detail.digitado) {
                preco.removeAttribute('readonly');
                preco.removeAttribute('data-erp-locked');
                preco.removeAttribute('tabindex');
                preco.closest('.erp-estoque-transf-modal__field--inc')?.classList.remove('erp-estoque-transf-modal__field--locked');
            } else {
                preco.setAttribute('readonly', 'readonly');
                preco.setAttribute('data-erp-locked', '1');
                preco.setAttribute('tabindex', '-1');
                preco.closest('.erp-estoque-transf-modal__field--inc')?.classList.add('erp-estoque-transf-modal__field--locked');
            }
        }
        focusCampo(qtd);
    }

    function adicionarItem(modal) {
        if (! modal || readonly(modal)) {
            return;
        }
        const wire = wireOf(modal);
        if (! wire) {
            return;
        }
        const qtd = inclusaoQtd(modal);
        const preco = inclusaoPreco(modal);
        wire.adicionarItemTransferencia(
            qtd ? qtd.value : '1',
            preco ? preco.value : '0,00'
        );
    }

    function coletarQtds(modal) {
        const qtds = {};
        modal.querySelectorAll('[data-erp-transf-qtd]').forEach((input) => {
            qtds[input.getAttribute('data-row-index')] = input.value;
        });
        return qtds;
    }

    function coletarPrecos(modal) {
        const precos = {};
        modal.querySelectorAll('[data-erp-transf-preco]').forEach((input) => {
            precos[input.getAttribute('data-row-index')] = input.value;
        });
        return precos;
    }

    function setStatus(modal, texto, tipo) {
        const el = modal && modal.querySelector('[data-erp-transf-status]');
        if (! el) {
            return;
        }
        const msg = String(texto || '').trim();
        el.hidden = msg === '';
        el.textContent = msg;
        el.classList.toggle('is-erro', tipo === 'erro');
        el.classList.toggle('is-ok', tipo === 'ok');
    }

    function setConfirmando(modal, ativo) {
        const btn = modal && modal.querySelector('[data-erp-transf-confirm]');
        if (! btn) {
            return;
        }
        btn.disabled = !! ativo;
        btn.setAttribute('aria-busy', ativo ? 'true' : 'false');
        const idle = btn.querySelector('[data-erp-transf-confirm-idle]');
        const busy = btn.querySelector('[data-erp-transf-confirm-busy]');
        if (idle) {
            idle.hidden = !! ativo;
        }
        if (busy) {
            busy.hidden = ! ativo;
        }
    }

    function confirmar(modal) {
        if (! modal || readonly(modal)) {
            return;
        }
        if (confirmLock) {
            setStatus(modal, 'Confirmação em andamento…', 'ok');
            return;
        }
        const wire = wireOf(modal);
        if (! wire) {
            setStatus(modal, 'Não foi possível confirmar. Recarregue a tela e tente de novo.', 'erro');
            return;
        }
        confirmLock = true;
        setConfirmando(modal, true);
        setStatus(modal, 'Confirmando transferência…', 'ok');
        Promise.resolve(wire.confirmarTransferencia(coletarQtds(modal), coletarPrecos(modal)))
            .catch((erro) => {
                const atual = modalEl() || modal;
                const msg = (erro && (erro.message || erro.body)) ? String(erro.message || erro.body) : 'Erro ao confirmar a transferência.';
                setStatus(atual, msg, 'erro');
            })
            .finally(() => {
                confirmLock = false;
                const atual = modalEl();
                if (atual) {
                    setConfirmando(atual, false);
                }
            });
    }

    function imprimir(modal) {
        if (! modal) {
            return;
        }
        const wire = wireOf(modal);
        if (! wire) {
            setStatus(modal, 'Não foi possível abrir o relatório. Recarregue a tela e tente de novo.', 'erro');
            return;
        }
        setStatus(modal, 'Preparando impressão…', 'ok');
        Promise.resolve(wire.imprimirTransferencia(coletarQtds(modal), coletarPrecos(modal)))
            .catch((erro) => {
                const atual = modalEl() || modal;
                const msg = (erro && (erro.message || erro.body)) ? String(erro.message || erro.body) : 'Erro ao preparar a impressão.';
                setStatus(atual, msg, 'erro');
            });
    }

    function imprimirUrl(url) {
        if (! url) {
            return;
        }

        document.getElementById('erp-estoque-transf-print-frame')?.remove();

        const iframe = document.createElement('iframe');
        iframe.id = 'erp-estoque-transf-print-frame';
        iframe.src = url;
        iframe.title = 'Impressão da transferência';
        iframe.setAttribute('aria-hidden', 'true');
        iframe.style.cssText = [
            'position: fixed',
            'width: 0',
            'height: 0',
            'border: 0',
            'opacity: 0',
            'pointer-events: none',
            'left: -9999px',
            'top: -9999px',
        ].join(';');

        let concluido = false;
        const concluir = () => {
            if (concluido) {
                return;
            }
            concluido = true;
            window.setTimeout(() => iframe.remove(), 1000);
        };

        iframe.addEventListener('load', () => {
            const frameWindow = iframe.contentWindow;
            if (! frameWindow) {
                const modal = modalEl();
                if (modal) {
                    setStatus(modal, 'Não foi possível abrir o diálogo de impressão.', 'erro');
                }
                concluir();
                return;
            }

            frameWindow.addEventListener('afterprint', concluir, { once: true });
            window.setTimeout(() => {
                try {
                    frameWindow.focus();
                    frameWindow.print();
                    window.setTimeout(concluir, 120000);
                } catch (error) {
                    const modal = modalEl();
                    if (modal) {
                        setStatus(modal, 'Não foi possível abrir o diálogo de impressão.', 'erro');
                    }
                    concluir();
                }
            }, 250);
        }, { once: true });

        iframe.addEventListener('error', () => {
            const modal = modalEl();
            if (modal) {
                setStatus(modal, 'Não foi possível carregar o relatório para impressão.', 'erro');
            }
            concluir();
        }, { once: true });

        document.body.appendChild(iframe);
    }

    document.addEventListener('mousedown', function (event) {
        const locked = event.target && event.target.closest && event.target.closest('.erp-estoque-transf-modal [data-erp-locked], .erp-estoque-transf-modal .erp-estoque-transf-modal__field--locked');
        if (! locked) {
            return;
        }
        event.preventDefault();
        if (document.activeElement && document.activeElement !== document.body) {
            document.activeElement.blur();
        }
    }, true);

    document.addEventListener('focusin', function (event) {
        const locked = event.target && event.target.closest && event.target.closest('[data-erp-locked]');
        if (locked && locked.closest('.erp-estoque-transf-modal')) {
            locked.blur();
            setTimeout(function () {
                if (document.activeElement === locked) {
                    locked.blur();
                }
            }, 0);
        }
    }, true);

    document.addEventListener('keydown', function (event) {
        const modal = modalEl();
        if (! modal) {
            return;
        }

        if (event.key === 'F5') {
            event.preventDefault();
            event.stopPropagation();
            confirmar(modal);
            return;
        }

        const busca = event.target && event.target.closest && event.target.closest('[data-erp-transf-busca]');
        if (busca && (event.key === 'Enter' || event.key === 'NumpadEnter')) {
            event.preventDefault();
            busca.removeAttribute('readonly');
            const wire = wireOf(modal);
            if (wire) {
                wire.incluirPorBuscaTransferencia(busca.value);
            }
            return;
        }

        const incQtd = event.target && event.target.closest && event.target.closest('[data-erp-transf-inc-qtd]');
        if (incQtd && (event.key === 'Enter' || event.key === 'NumpadEnter')) {
            event.preventDefault();
            incQtd.removeAttribute('readonly');
            if (digitado(modal)) {
                focusCampo(inclusaoPreco(modal));
                return;
            }
            adicionarItem(modal);
            return;
        }

        const incPreco = event.target && event.target.closest && event.target.closest('[data-erp-transf-inc-preco]');
        if (incPreco && (event.key === 'Enter' || event.key === 'NumpadEnter')) {
            event.preventDefault();
            if (digitado(modal)) {
                incPreco.removeAttribute('readonly');
            }
            adicionarItem(modal);
            return;
        }

        if (busca && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            const wire = wireOf(modal);
            if (wire) {
                wire.moverSugestaoTransferencia(event.key === 'ArrowDown' ? 1 : -1);
            }
            return;
        }

        const qtd = event.target && event.target.closest && event.target.closest('[data-erp-transf-qtd]');
        if (qtd && (event.key === 'Enter' || event.key === 'NumpadEnter')) {
            event.preventDefault();
            qtd.removeAttribute('readonly');
            recalcRow(qtd.closest('tr'));
            recalcTotais(modal);
            const wire = wireOf(modal);
            if (wire) {
                wire.atualizarQtdItemTransferencia(Number(qtd.getAttribute('data-row-index')), qtd.value);
            }
            const idx = Number(qtd.getAttribute('data-row-index'));
            const nextPreco = digitado(modal)
                ? modal.querySelector('[data-erp-transf-preco][data-row-index="' + idx + '"]')
                : null;
            if (nextPreco) {
                nextPreco.removeAttribute('readonly');
                nextPreco.focus();
                nextPreco.select();
                return;
            }
            const next = modal.querySelector('[data-erp-transf-qtd][data-row-index="' + (idx + 1) + '"]');
            if (next) {
                next.removeAttribute('readonly');
                next.focus();
                next.select();
            } else {
                focusBusca();
            }
            return;
        }

        const preco = event.target && event.target.closest && event.target.closest('[data-erp-transf-preco]');
        if (preco && (event.key === 'Enter' || event.key === 'NumpadEnter')) {
            event.preventDefault();
            preco.removeAttribute('readonly');
            recalcRow(preco.closest('tr'));
            recalcTotais(modal);
            const wire = wireOf(modal);
            if (wire) {
                wire.atualizarPrecoItemTransferencia(Number(preco.getAttribute('data-row-index')), preco.value);
            }
            const idx = Number(preco.getAttribute('data-row-index'));
            const next = modal.querySelector('[data-erp-transf-qtd][data-row-index="' + (idx + 1) + '"]');
            if (next) {
                next.removeAttribute('readonly');
                next.focus();
                next.select();
            } else {
                focusBusca();
            }
        }
    }, true);

    document.addEventListener('input', function (event) {
        const busca = event.target && event.target.closest && event.target.closest('[data-erp-transf-busca]');
        if (busca) {
            const pos = busca.selectionStart;
            busca.value = String(busca.value || '').toLocaleUpperCase('pt-BR');
            try { busca.setSelectionRange(pos, pos); } catch (e) {}
            const modal = modalEl();
            const wire = wireOf(modal);
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                if (wire) {
                    wire.pesquisarSugestoesTransferencia(busca.value);
                }
            }, 200);
            return;
        }

        const qtd = event.target && event.target.closest && event.target.closest('[data-erp-transf-qtd]');
        const preco = event.target && event.target.closest && event.target.closest('[data-erp-transf-preco]');
        const campo = qtd || preco;
        if (! campo) {
            return;
        }
        const modal = modalEl();
        recalcRow(campo.closest('tr'));
        recalcTotais(modal);
    });

    document.addEventListener('focusin', function (event) {
        const campo = event.target && event.target.closest && event.target.closest('[data-erp-transf-qtd], [data-erp-transf-preco], [data-erp-transf-busca], [data-erp-transf-inc-qtd], [data-erp-transf-inc-preco]');
        if (! campo) {
            return;
        }
        if (campo.hasAttribute('data-erp-transf-inc-preco') && ! digitado(modalEl())) {
            campo.setAttribute('readonly', 'readonly');
            return;
        }
        campo.removeAttribute('readonly');
    });

    document.addEventListener('blur', function (event) {
        const qtd = event.target && event.target.closest && event.target.closest('[data-erp-transf-qtd]');
        if (qtd) {
            const modal = modalEl();
            recalcRow(qtd.closest('tr'));
            recalcTotais(modal);
            const wire = wireOf(modal);
            if (wire) {
                wire.atualizarQtdItemTransferencia(Number(qtd.getAttribute('data-row-index')), qtd.value);
            }
            return;
        }
        const preco = event.target && event.target.closest && event.target.closest('[data-erp-transf-preco]');
        if (! preco) {
            return;
        }
        const modal = modalEl();
        recalcRow(preco.closest('tr'));
        recalcTotais(modal);
        const wire = wireOf(modal);
        if (wire) {
            wire.atualizarPrecoItemTransferencia(Number(preco.getAttribute('data-row-index')), preco.value);
        }
    }, true);

    document.addEventListener('click', function (event) {
        const modal = modalEl();
        if (! modal || ! (event.target instanceof Element)) {
            return;
        }

        const sug = event.target.closest('[data-erp-transf-sug]');
        if (sug) {
            const wire = wireOf(modal);
            if (wire) {
                wire.selecionarProdutoSugestao(Number(sug.getAttribute('data-erp-transf-sug')));
            }
            return;
        }

        const remove = event.target.closest('[data-erp-transf-remove]');
        if (remove) {
            const tr = remove.closest('tr');
            const idx = Number(remove.getAttribute('data-erp-transf-remove'));
            if (tr) {
                tr.remove();
            }
            reindex(modal);
            emptyRow(modal);
            recalcTotais(modal);
            const wire = wireOf(modal);
            if (wire) {
                wire.removerItemTransferencia(idx);
            }
            return;
        }

        if (event.target.closest('[data-erp-transf-print]')) {
            event.preventDefault();
            imprimir(modal);
            return;
        }

        if (event.target.closest('[data-erp-transf-confirm]')) {
            event.preventDefault();
            confirmar(modal);
        }
    }, true);

    function bindLivewire() {
        if (! window.Livewire || window.__erpEstoqueTransfLw === VERSION) {
            return;
        }
        window.__erpEstoqueTransfLw = VERSION;
        window.Livewire.on('erp-transf-item-upsert', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            upsertRow(data);
        });
        window.Livewire.on('erp-transf-sugestoes', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            renderSuggest(data || {});
        });
        window.Livewire.on('erp-transf-focus-busca', () => {
            setTimeout(focusBusca, 0);
        });
        window.Livewire.on('erp-transf-limpar-busca', () => {
            const input = document.getElementById('erp-transf-busca');
            if (input) {
                input.value = '';
            }
        });
        window.Livewire.on('erp-transf-inclusao', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            aplicarInclusao(data || {});
        });
        window.Livewire.on('erp-transf-inclusao-limpar', () => {
            limparInclusao(modalEl());
        });
        window.Livewire.on('erp-transf-imprimir', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            imprimirUrl((data && data.url) || '');
        });
        window.Livewire.on('erp-transf-feedback', (payload) => {
            const data = Array.isArray(payload) ? payload[0] : payload;
            const modal = modalEl();
            if (! modal) {
                return;
            }
            setStatus(modal, (data && data.texto) || '', (data && data.tipo) || '');
            if (data && data.tipo === 'erro') {
                setConfirmando(modal, false);
                confirmLock = false;
            }
        });
    }

    document.addEventListener('livewire:init', bindLivewire);
    document.addEventListener('livewire:navigated', bindLivewire);
    if (window.Livewire) {
        bindLivewire();
    }
})();
