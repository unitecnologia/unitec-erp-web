@if ($this->importarXmlModalOpen)
    @php
        $temNaoVinculado = collect($this->importarXmlItens)->contains(fn ($row) => ! ($row['vinculado'] ?? false));
        $xmlGruposList = [];
        foreach ($this->importarXmlGruposOptions as $gKey => $gLabel) {
            $xmlGruposList[] = [
                'value' => is_int($gKey) ? (string) $gLabel : (string) $gKey,
                'label' => (string) $gLabel,
            ];
        }
        $xmlUnidadesList = [];
        foreach ($this->importarXmlUnidadesOptions as $uSigla => $uDesc) {
            $siglaStr = (string) $uSigla;
            $xmlUnidadesList[] = ['value' => $siglaStr, 'label' => $siglaStr];
        }
        $xmlCfopsList = array_values($this->importarXmlCfopOptions);
    @endphp
    <div
        style="display: contents"
        x-data="{
            confirmFechar: false,
            fechando: false,
            pesq: { open: false, termo: '', resultados: [], idx: null, itemIndex: null, seq: 0, timer: null },
            get sel() {
                const i = $wire.importarXmlItemIndex;
                if (i === null || i === undefined) {
                    return null;
                }
                return $wire.importarXmlItens[i] ?? null;
            },
            get det() {
                const s = this.sel;
                if (! s) {
                    return null;
                }
                const ou = (v) => {
                    const t = String(v ?? '').trim();
                    return t !== '' ? t : '—';
                };
                const tipo = String(s.tipo_icms ?? '');
                return {
                    codigo: ou(s.codigo),
                    descricao: ou(s.descricao),
                    ncm: ou(s.ncm),
                    cest: ou(s.cest),
                    cfopXml: ou(s.cfop_xml),
                    cfop: ou(s.cfop),
                    cst: ou(s.cst),
                    tipoIcms: tipo === 'st' ? 'ST' : (tipo === 'isento' ? 'Isento' : 'Normal'),
                    temSt: s.tem_st === true,
                    stTitle: 'Base ST ' + (s.base_icms_st ?? '0,00') + ' / Valor ST ' + (s.valor_icms_st ?? '0,00'),
                    qtdEmb: String(s.qtd_emb ?? '—'),
                    qtdTotal: String(s.qtd_total ?? s.qtd_emb ?? '—'),
                    und: s.und ?? '—',
                    prc: s.prc_unitario ?? '0,000',
                    total: s.valor_total ?? '0,00',
                    vinculado: s.vinculado === true,
                    produtoCodigo: s.produto_codigo ?? '—',
                    produtoDescricao: s.produto_descricao ?? s.descricao,
                };
            },
            get temNaoVinculado() {
                return ($wire.importarXmlItens || []).some((row) => ! (row && row.vinculado));
            },
            gridBody() {
                return document.querySelector('[data-xml-grid-body]');
            },
            linhaTr(idx) {
                const body = this.gridBody();
                if (! body) {
                    return null;
                }
                const tr = body.rows[idx];
                if (tr && tr.dataset.xmlRow === String(idx)) {
                    return tr;
                }
                for (const r of body.rows) {
                    if (r.dataset.xmlRow === String(idx)) {
                        return r;
                    }
                }
                return null;
            },
            destacarLinha(idx) {
                const body = this.gridBody();
                if (body) {
                    for (const r of body.rows) {
                        r.classList.toggle('erp-nf-forn-import-xml-modal__row--selected', idx !== null && idx !== undefined && r.dataset.xmlRow === String(idx));
                    }
                }
            },
            marcarLinha(idx) {
                this.destacarLinha(idx);
                $wire.$set('importarXmlItemIndex', idx, false);
            },
            selecionarLinha(ev) {
                if (ev.target.closest('input, button, select, textarea, .erp-nf-xml-combo, .erp-nf-cfop-combo')) {
                    return;
                }
                const tr = ev.target.closest('tr[data-xml-row]');
                if (! tr) {
                    return;
                }
                this.marcarLinha(Number(tr.dataset.xmlRow));
            },
            atualizarTrigger(btn, valor, vazio) {
                if (! btn) {
                    return;
                }
                btn.dataset.value = valor;
                const span = btn.querySelector('.erp-nf-xml-combo__value, .erp-nf-cfop-combo__value');
                if (span) {
                    span.textContent = valor !== '' ? valor : vazio;
                }
            },
            normCfop(valor) {
                let c = String(valor ?? '').replace(/\D/g, '');
                if (c.length > 4) {
                    c = c.slice(-4);
                }
                return c;
            },
            isCfopEntrada(c) {
                return c.length === 4 && ['1', '2', '3'].includes(c[0]);
            },
            textoDescricao(item) {
                const sis = String(item.produto_descricao ?? '').trim();
                const xml = String(item.descricao ?? '').trim();
                const exibir = sis !== '' ? sis : xml;
                return {
                    texto: exibir !== '' ? exibir : '—',
                    title: sis !== '' && xml !== '' && sis !== xml ? 'Sistema: ' + sis + ' | XML: ' + xml : exibir,
                };
            },
            renderLinha(idx) {
                const tr = this.linhaTr(idx);
                const item = $wire.importarXmlItens[idx];
                if (! tr || ! item) {
                    return;
                }
                const vinculado = !! item.vinculado;
                tr.classList.toggle('erp-nf-forn-import-xml-modal__row--unlinked', ! vinculado);
                const codEl = tr.querySelector('[data-xml-codigo]');
                if (codEl) {
                    const sis = String(item.produto_codigo ?? '').trim();
                    const forn = String(item.codigo ?? '').trim();
                    codEl.textContent = sis !== '' ? sis : '—';
                    codEl.title = sis !== ''
                        ? 'Código do sistema'
                        : (forn !== '' && forn !== '—' ? 'Aguardando vínculo — código do fornecedor: ' + forn : 'Sem código do sistema');
                }
                const descEl = tr.querySelector('[data-xml-desc]');
                if (descEl) {
                    const d = this.textoDescricao(item);
                    descEl.textContent = d.texto;
                    descEl.title = d.title;
                    descEl.classList.toggle('erp-nf-forn-import-xml-modal__desc', ! vinculado);
                }
                for (const campo of ['grupo', 'und']) {
                    const btn = tr.querySelector('[data-combo-type=' + campo + ']');
                    this.atualizarTrigger(btn, String(item[campo] ?? '').trim(), (btn && btn.dataset.emptyLabel) || '—');
                }
                this.atualizarTrigger(tr.querySelector('[data-combo-type=cfop]'), this.normCfop(item.cfop), '—');
            },
            aplicarLinhas(indices) {
                for (const idx of (indices || [])) {
                    this.renderLinha(Number(idx));
                }
                this.destacarLinha($wire.importarXmlItemIndex);
            },
            mostrarAviso(titulo, mensagem, tom) {
                $wire.$set('importarXmlAvisoTitulo', titulo, false);
                $wire.$set('importarXmlAvisoMensagem', mensagem, false);
                $wire.$set('importarXmlAvisoTone', ['info', 'warning', 'success', 'error'].includes(tom) ? tom : 'info', false);
                $wire.$set('importarXmlAvisoOpen', true, false);
            },
            fecharAviso() {
                $wire.$set('importarXmlAvisoOpen', false, false);
                $wire.$set('importarXmlAvisoTitulo', '', false);
                $wire.$set('importarXmlAvisoMensagem', '', false);
                $wire.$set('importarXmlAvisoTone', 'info', false);
            },
            editarDescricao(idx, btn) {
                const wrap = btn.closest('.erp-nf-forn-import-xml-modal__desc-wrap');
                const descEl = wrap ? wrap.querySelector('[data-xml-desc]') : null;
                const item = $wire.importarXmlItens[idx];
                if (! descEl || ! item || wrap.querySelector('input')) {
                    return;
                }
                this.marcarLinha(idx);
                const sis = String(item.produto_descricao ?? '').trim();
                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--desc erp-nf-forn-import-xml-modal__desc-input';
                input.setAttribute('autocomplete', 'one-time-code');
                input.spellcheck = false;
                input.dataset.erpNoAutofillBound = '1';
                input.title = 'Editar descrição';
                input.value = sis !== '' ? sis : String(item.descricao ?? '').trim();
                descEl.style.display = 'none';
                btn.style.display = 'none';
                wrap.insertBefore(input, descEl);
                let encerrado = false;
                const encerrar = (salvar) => {
                    if (encerrado) {
                        return;
                    }
                    encerrado = true;
                    const nova = input.value.trim().toLocaleUpperCase('pt-BR');
                    input.remove();
                    descEl.style.display = '';
                    btn.style.display = '';
                    if (! salvar) {
                        return;
                    }
                    if (nova === '' || nova === '—') {
                        this.mostrarAviso('Descrição inválida', 'Informe uma descrição para o produto.', 'warning');
                        return;
                    }
                    const atual = $wire.importarXmlItens[idx];
                    $wire.$set('importarXmlItens.' + idx + '.descricao', nova, false);
                    if (atual && (atual.vinculado || atual.product_id)) {
                        $wire.$set('importarXmlItens.' + idx + '.produto_descricao', nova, false);
                    }
                    this.renderLinha(idx);
                };
                input.addEventListener('click', (e) => e.stopPropagation());
                input.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' || e.key === 'Escape') {
                        e.preventDefault();
                        e.stopPropagation();
                        encerrar(e.key === 'Enter');
                    }
                });
                input.addEventListener('blur', () => encerrar(true));
                const focarNoFim = () => {
                    if (encerrado || ! input.isConnected) {
                        return;
                    }
                    input.removeAttribute('readonly');
                    if (document.activeElement !== input) {
                        input.focus({ preventScroll: true });
                    }
                    const fim = input.value.length;
                    input.setSelectionRange(fim, fim);
                    input.scrollLeft = input.scrollWidth;
                };
                focarNoFim();
                requestAnimationFrame(focarNoFim);
            },
            aplicarGrupoTodos() {
                const i = $wire.importarXmlItemIndex;
                if (i === null || i === undefined || ! $wire.importarXmlItens[i]) {
                    this.mostrarAviso('Selecione um item da grade', 'Escolha o item com o grupo desejado e clique em Grupo para aplicar a todos.', 'warning');
                    return;
                }
                const grupo = String($wire.importarXmlItens[i].grupo ?? '').trim();
                if (grupo === '') {
                    this.mostrarAviso('Informe o grupo no item selecionado', 'Selecione um grupo na coluna Grupo e depois clique em Grupo para replicar.', 'warning');
                    return;
                }
                ($wire.importarXmlItens || []).forEach((row, idx) => {
                    if (row.grupo !== grupo) {
                        $wire.$set('importarXmlItens.' + idx + '.grupo', grupo, false);
                    }
                });
                document.querySelectorAll('[data-xml-grid-body] [data-combo-type=grupo]').forEach((b) => this.atualizarTrigger(b, grupo, b.dataset.emptyLabel || '—'));
                this.mostrarAviso('Grupo aplicado a todos os itens', grupo, 'success');
            },
            aplicarCfopTodos(origem) {
                const itens = $wire.importarXmlItens || [];
                let cfop = '';
                if (origem === 'item') {
                    const i = $wire.importarXmlItemIndex;
                    if (i === null || i === undefined || ! itens[i]) {
                        this.mostrarAviso('Selecione um item da grade', 'Escolha o item com o CFOP desejado e clique em Aplicar CFOP.', 'warning');
                        return;
                    }
                    cfop = this.normCfop(String(itens[i].cfop ?? '').trim());
                    if (! this.isCfopEntrada(cfop)) {
                        this.mostrarAviso('CFOP de entrada inválido no item selecionado', 'Informe um CFOP iniciado em 1, 2 ou 3 antes de aplicar a todos.', 'warning');
                        return;
                    }
                } else {
                    cfop = this.normCfop(String(($wire.importarXmlHeader || {}).cfop ?? '').trim());
                    if (! this.isCfopEntrada(cfop) || itens.length === 0) {
                        this.mostrarAviso('Informe um CFOP de entrada', 'Escolha um CFOP na lista e depois aplique a todos.', 'warning');
                        return;
                    }
                }
                itens.forEach((row, idx) => {
                    if (row.cfop !== cfop) {
                        $wire.$set('importarXmlItens.' + idx + '.cfop', cfop, false);
                    }
                });
                $wire.$set('importarXmlHeader.cfop', cfop, false);
                document.querySelectorAll('[data-xml-grid-body] [data-combo-type=cfop]').forEach((b) => this.atualizarTrigger(b, cfop, '—'));
                this.atualizarTrigger(document.querySelector('[data-xml-cfop-header]'), cfop, '—');
                this.mostrarAviso('CFOP aplicado a todos os itens', cfop, 'success');
            },
            trocarAba(aba) {
                $wire.$set('importarXmlTab', aba === 'totais' ? 'totais' : 'detalhes', false);
            },
            parseBr(valor) {
                let s = String(valor ?? '').trim();
                if (s === '') {
                    return 0;
                }
                const numerico = /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/;
                if (! s.includes(',') && numerico.test(s)) {
                    return Number(s);
                }
                s = s.split('.').join('').split(',').join('.');
                return numerico.test(s) ? Number(s) : 0;
            },
            arred(n, casas) {
                const f = Math.pow(10, casas);
                const sinal = n < 0 ? -1 : 1;
                return sinal * Math.round(Math.abs(n) * f + 1e-9) / f;
            },
            fmt3(n) {
                const partes = Math.abs(n).toFixed(3).split('.');
                const inteiro = partes[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                return (n < 0 ? '-' : '') + inteiro + ',' + partes[1];
            },
            fmt2(n) {
                const partes = Math.abs(n).toFixed(2).split('.');
                const inteiro = partes[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                return (n < 0 ? '-' : '') + inteiro + ',' + partes[1];
            },
            // Mesma regra de ItemXmlValorComercial::resolver (geração da compra).
            totalLinhaXml(item, emb, unid) {
                const vUnCom = Number(item.v_un_com);
                const qCom = Number(item.q_com);
                if (! (vUnCom > 0) || ! (qCom > 0)) {
                    return null;
                }
                const vProd = this.parseBr(item.v_prod ?? item.valor_total);
                const qComExibida = this.arred(qCom, 3);
                const totalOriginal = vProd > 0 ? this.arred(vProd, 2) : this.arred(qCom * vUnCom, 2);
                if (Math.abs(emb - qComExibida) < 0.0005 || Math.abs(this.arred(emb * unid, 3) - qComExibida) < 0.0005) {
                    return totalOriginal;
                }
                return emb > 0 ? this.arred(emb * vUnCom, 2) : 0;
            },
            recalcLinha(el) {
                if (! (el instanceof HTMLInputElement) || ! el.hasAttribute('data-xml-qtd')) {
                    return;
                }
                const tr = el.closest('tr[data-xml-row]');
                if (! tr) {
                    return;
                }
                const i = Number(tr.dataset.xmlRow);
                const item = $wire.importarXmlItens[i];
                if (! item) {
                    return;
                }
                const embEl = tr.querySelector('[data-xml-qtd=emb]');
                const unidEl = tr.querySelector('[data-xml-qtd=unid]');
                const totalEl = tr.querySelector('[data-xml-qtd=total]');
                let emb = this.arred(this.parseBr(embEl ? embEl.value : item.qtd_emb), 3);
                let unid = this.arred(this.parseBr(unidEl ? unidEl.value : item.qtd_unid), 3);
                let preco = this.arred(this.parseBr(item.prc_unitario), 4);
                if (emb < 0) {
                    emb = 0;
                }
                if (unid <= 0) {
                    unid = 1;
                }
                if (preco < 0) {
                    preco = 0;
                }
                const valores = {
                    qtd_emb: this.fmt3(emb),
                    qtd_unid: this.fmt3(unid),
                    qtd_total: this.fmt3(this.arred(emb * unid, 3)),
                    prc_unitario: this.fmt3(preco),
                };
                const totalLinha = this.totalLinhaXml(item, emb, unid);
                if (totalLinha !== null) {
                    valores.valor_total = this.fmt2(totalLinha);
                }
                if (embEl) {
                    embEl.value = valores.qtd_emb;
                }
                if (unidEl) {
                    unidEl.value = valores.qtd_unid;
                }
                if (totalEl) {
                    totalEl.value = valores.qtd_total;
                }
                for (const campo in valores) {
                    if (item[campo] !== valores[campo]) {
                        $wire.$set('importarXmlItens.' + i + '.' + campo, valores[campo], false);
                    }
                }
            },
            abrirPesquisa() {
                const i = $wire.importarXmlItemIndex;
                if (i === null || i === undefined) {
                    this.mostrarAviso('Selecione um item da grade', 'Clique no item antes de pesquisar o produto.', 'warning');
                    return;
                }
                const item = $wire.importarXmlItens[i] || {};
                this.pesq.itemIndex = i;
                this.pesq.termo = String(item.descricao ?? item.codigo ?? '').trim();
                this.pesq.resultados = [];
                this.pesq.idx = null;
                this.pesq.open = true;
                this.buscarPesquisa();
                this.$nextTick(() => {
                    const input = document.querySelector('[data-xml-pesq-input]');
                    if (input) {
                        input.removeAttribute('readonly');
                        input.focus();
                        input.select();
                    }
                });
            },
            agendarPesquisa() {
                clearTimeout(this.pesq.timer);
                this.pesq.timer = setTimeout(() => this.buscarPesquisa(), 250);
            },
            async buscarPesquisa() {
                clearTimeout(this.pesq.timer);
                const termo = String(this.pesq.termo ?? '').trim();
                const seq = ++this.pesq.seq;
                if (termo.length < 2) {
                    this.pesq.resultados = [];
                    this.pesq.idx = null;
                    return;
                }
                const resultados = await $wire.buscarProdutosPesquisaXml(termo);
                if (seq !== this.pesq.seq || ! this.pesq.open) {
                    return;
                }
                this.pesq.resultados = Array.isArray(resultados) ? resultados : [];
                this.pesq.idx = this.pesq.resultados.length ? 0 : null;
            },
            fecharPesquisa() {
                clearTimeout(this.pesq.timer);
                this.pesq.seq++;
                this.pesq.open = false;
                this.pesq.termo = '';
                this.pesq.resultados = [];
                this.pesq.idx = null;
                this.pesq.itemIndex = null;
            },
            async confirmarPesquisa() {
                const produto = this.pesq.idx !== null ? this.pesq.resultados[this.pesq.idx] : null;
                if (! produto) {
                    this.mostrarAviso('Selecione um produto na lista.', '', 'warning');
                    return;
                }
                const ok = await $wire.vincularProdutoPesquisaXml(produto.id, this.pesq.itemIndex);
                if (ok) {
                    this.fecharPesquisa();
                }
            },
            pedirFechar() {
                if (this.fechando) {
                    return;
                }
                if (this.pesq.open) {
                    this.fecharPesquisa();
                    return;
                }
                if (this.confirmFechar) {
                    this.confirmFechar = false;
                    return;
                }
                if ($wire.importarXmlAvisoOpen) {
                    this.fecharAviso();
                    return;
                }
                if ($wire.importarXmlImportProgressOpen || $wire.importarXmlCadastroProgressOpen || $wire.overlayProductOpen) {
                    return;
                }
                if ($wire.importarXmlEmpresaConfirmOpen || $wire.importarXmlPesquisarOpen || $wire.importarXmlFecharConfirmOpen) {
                    $wire.requestCloseImportarXmlModal();
                    return;
                }
                if (($wire.importarXmlItens || []).length > 0 && $wire.importarXmlNotaId) {
                    this.confirmFechar = true;
                    return;
                }
                this.fecharAgora();
            },
            fecharAgora() {
                this.confirmFechar = false;
                this.fechando = true;
                $wire.closeImportarXmlModal().catch(() => { this.fechando = false; });
            },
        }"
        @keydown.escape.window="pedirFechar()"
        @erp-nf-xml-linhas.window="aplicarLinhas($event.detail.indices)"
    >
    <div
        class="erp-lookup-modal erp-nf-forn-import-xml-modal"
        x-show="! fechando"
    >
        <div class="erp-lookup-modal__backdrop" @click="pedirFechar()"></div>

        <div
            class="erp-lookup-modal__window erp-nf-forn-import-xml-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-nf-forn-import-xml-title"
        >
            <div class="erp-lookup-modal__titlebar erp-nf-forn-import-xml-modal__titlebar">
                <span id="erp-nf-forn-import-xml-title">Importar XML</span>
                @if (($this->importarXmlHeader['tem_st'] ?? false) === true)
                    <span class="erp-nf-forn-import-xml-modal__st-badge" title="Nota com ICMS substituição tributária">Com ST</span>
                @endif
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    @click="pedirFechar()"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-lookup-modal__body erp-nf-forn-import-xml-modal__body">
                <section class="erp-nf-forn-import-xml-modal__panel erp-nf-forn-import-xml-modal__panel--topo">
                    <div class="erp-nf-forn-import-xml-modal__toolbar">
                        <div class="erp-nf-forn-import-xml-modal__tool-group">
                            <label class="erp-nf-forn-import-xml-modal__tool-btn erp-nf-forn-import-xml-modal__tool-btn--file" title="Selecionar arquivo XML">
                                <span class="erp-nf-forn-import-xml-modal__tool-icon">📁</span>
                                <span>Buscar XML</span>
                                <input
                                    type="file"
                                    accept=".xml,application/xml,text/xml"
                                    wire:model="importarXmlUpload"
                                    class="erp-nf-forn-import-xml-modal__file-input"
                                    title="Somente arquivos .xml"
                                    @disabled($this->importarXmlImportProgressOpen || $this->importarXmlCadastroProgressOpen)
                                >
                            </label>
                            <button type="button" class="erp-nf-forn-import-xml-modal__tool-btn erp-nf-forn-import-xml-modal__tool-btn--ok" wire:click="finalizarImportarXml" wire:loading.attr="disabled" wire:target="finalizarImportarXml" @disabled($temNaoVinculado || $this->importarXmlImportProgressOpen || $this->importarXmlCadastroProgressOpen) :disabled="temNaoVinculado || $wire.importarXmlImportProgressOpen || $wire.importarXmlCadastroProgressOpen">
                                <span class="erp-nf-forn-import-xml-modal__tool-icon">✓</span>
                                <span>Finalizar</span>
                            </button>
                        </div>

                        <div class="erp-nf-forn-import-xml-modal__fields">
                            <div class="erp-nf-forn-import-xml-modal__fields-row">
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--chave">
                                    <span>Chave NFe</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly" title="{{ $this->importarXmlHeader['chave'] ?? '' }}">{{ $this->importarXmlHeader['chave'] ?? '—' }}</div>
                                </label>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--date">
                                    <span>Data Entrada</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly">{{ $this->importarXmlHeader['data_entrada'] ?? '—' }}</div>
                                </label>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--date">
                                    <span>Data Emissão</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly">{{ $this->importarXmlHeader['data_emissao'] ?? '—' }}</div>
                                </label>
                            </div>

                            <div class="erp-nf-forn-import-xml-modal__fields-row">
                                <div class="erp-nf-forn-import-xml-modal__cfop-wrap">
                                    <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--cfop">
                                        <span>CFOP</span>
                                        @include('filament.components.erp.notas-fornecedores.cfop-combo', [
                                            'value' => $this->importarXmlHeader['cfop'] ?? '',
                                            'itemIndex' => null,
                                        ])
                                    </label>
                                    <button
                                        type="button"
                                        class="erp-nf-forn-import-xml-modal__cfop-apply"
                                        @click="aplicarCfopTodos('header')"
                                        title="Aplicar o CFOP do cabeçalho a todos os itens"
                                    >Aplicar a todos</button>
                                </div>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--grow">
                                    <span class="erp-nf-forn-import-xml-modal__field-label-row">
                                        <span>Fornecedor</span>
                                        @if (($this->importarXmlHeader['fornecedor_status'] ?? '') !== '')
                                            <span
                                                @class([
                                                    'erp-nf-forn-import-xml-modal__fornecedor-badge',
                                                    'erp-nf-forn-import-xml-modal__fornecedor-badge--existente' => ($this->importarXmlHeader['fornecedor_status'] ?? '') === 'existente',
                                                    'erp-nf-forn-import-xml-modal__fornecedor-badge--automatico' => ($this->importarXmlHeader['fornecedor_status'] ?? '') === 'automatico',
                                                    'erp-nf-forn-import-xml-modal__fornecedor-badge--alerta' => ($this->importarXmlHeader['fornecedor_status'] ?? '') === 'sem_documento',
                                                ])
                                                title="{{ $this->importarXmlHeader['fornecedor_status_label'] ?? '' }}"
                                            >{{ $this->importarXmlHeader['fornecedor_status_label'] ?? '' }}</span>
                                        @endif
                                    </span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly" title="{{ $this->importarXmlHeader['fornecedor'] ?? '' }}">{{ $this->importarXmlHeader['fornecedor'] ?? '—' }}</div>
                                </label>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--cnpj">
                                    <span>CNPJ</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly">{{ $this->importarXmlHeader['cnpj'] ?? '—' }}</div>
                                </label>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--uf">
                                    <span>UF</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly">{{ $this->importarXmlHeader['uf'] ?? '—' }}</div>
                                </label>
                                <label class="erp-nf-forn-import-xml-modal__field erp-nf-forn-import-xml-modal__field--nota">
                                    <span>Nota Fiscal</span>
                                    <div class="erp-nf-forn-import-xml-modal__field-value is-readonly">{{ $this->importarXmlHeader['numero'] ?? '—' }}</div>
                                </label>
                            </div>
                        </div>
                    </div>
                </section>

                <p class="erp-nf-forn-import-xml-modal__alert" x-show="temNaoVinculado" @style(['display: none' => ! $temNaoVinculado])>
                    ATENÇÃO — Verifique se os produtos em vermelho estão vinculados corretamente
                </p>

                <section class="erp-nf-forn-import-xml-modal__panel erp-nf-forn-import-xml-modal__panel--itens">
                    <div class="erp-nf-forn-import-xml-modal__main">
                        <div
                            class="erp-nf-forn-import-xml-modal__grid-wrap"
                            x-data
                            @focusout="recalcLinha($event.target)"
                            @keydown.enter="
                                const el = $event.target;
                                if (
                                    (! (el instanceof HTMLInputElement) && ! (el instanceof HTMLSelectElement) && ! (el instanceof HTMLButtonElement))
                                    || el.disabled
                                ) {
                                    return;
                                }
                                if (! el.hasAttribute('data-erp-xml-enter')) {
                                    return;
                                }

                                $event.preventDefault();
                                $event.stopPropagation();

                                const fields = Array.from($el.querySelectorAll(
                                    'input[data-erp-xml-enter]:not([disabled]), select[data-erp-xml-enter]:not([disabled]), button[data-erp-xml-enter]:not([disabled])'
                                )).filter((field) => field.offsetParent !== null);

                                const idx = fields.indexOf(el);
                                const next = idx >= 0 ? (fields[idx + 1] ?? null) : null;

                                el.blur();

                                if (! next) {
                                    return;
                                }

                                const tryFocus = (attempt = 0) => {
                                    next.focus();
                                    if (document.activeElement === next || attempt >= 12) {
                                        if (next instanceof HTMLInputElement && ! next.readOnly) {
                                            next.select();
                                        }
                                        return;
                                    }
                                    setTimeout(() => tryFocus(attempt + 1), 30 + (attempt * 20));
                                };

                                setTimeout(() => tryFocus(0), 0);
                            "
                        >
                            <table class="erp-nf-forn-import-xml-modal__grid">
                                <thead>
                                    <tr>
                                        <th>Código</th>
                                        <th>Descrição</th>
                                        <th>Grupo</th>
                                        <th>Qtd. Emb.</th>
                                        <th>Qtd. Unid.</th>
                                        <th>Qtd. Total</th>
                                        <th>Und</th>
                                        <th>Prc. Unitário</th>
                                        <th>CFOP XML</th>
                                        <th>CFOP Entrada</th>
                                        <th>ST</th>
                                    </tr>
                                </thead>
                                <tbody data-xml-grid-body @click="selecionarLinha($event)">
                                    @forelse ($this->importarXmlItens as $index => $row)
                                        <tr
                                            data-xml-row="{{ $index }}"
                                            @class([
                                                'erp-nf-forn-import-xml-modal__row',
                                                'erp-nf-forn-import-xml-modal__row--selected' => $this->importarXmlItemIndex !== null && $this->importarXmlItemIndex === $index,
                                                'erp-nf-forn-import-xml-modal__row--unlinked' => ! ($row['vinculado'] ?? false),
                                                'erp-nf-forn-import-xml-modal__row--st' => ($row['tem_st'] ?? false) === true,
                                            ])
                                        >
                                            <td>
                                                @php
                                                    $codigoSistema = trim((string) ($row['produto_codigo'] ?? ''));
                                                    $codigoFornecedor = trim((string) ($row['codigo'] ?? ''));
                                                @endphp
                                                <div
                                                    data-xml-codigo
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--codigo erp-nf-forn-import-xml-modal__cell-input--readonly"
                                                    title="{{ $codigoSistema !== ''
                                                        ? 'Código do sistema'
                                                        : ($codigoFornecedor !== '' && $codigoFornecedor !== '—'
                                                            ? 'Aguardando vínculo — código do fornecedor: '.$codigoFornecedor
                                                            : 'Sem código do sistema') }}"
                                                >{{ $codigoSistema !== '' ? $codigoSistema : '—' }}</div>
                                            </td>
                                            <td>
                                                @php
                                                    $descricaoSistema = trim((string) ($row['produto_descricao'] ?? ''));
                                                    $descricaoXml = trim((string) ($row['descricao'] ?? ''));
                                                    $descricaoExibir = $descricaoSistema !== '' ? $descricaoSistema : $descricaoXml;
                                                @endphp
                                                <div class="erp-nf-forn-import-xml-modal__desc-wrap">
                                                        <div
                                                            data-xml-desc
                                                            @class([
                                                                'erp-nf-forn-import-xml-modal__cell-input',
                                                                'erp-nf-forn-import-xml-modal__cell-input--desc',
                                                                'erp-nf-forn-import-xml-modal__cell-input--readonly',
                                                                'erp-nf-forn-import-xml-modal__desc' => ! ($row['vinculado'] ?? false),
                                                            ])
                                                            title="{{ $descricaoSistema !== '' && $descricaoXml !== '' && $descricaoSistema !== $descricaoXml
                                                                ? 'Sistema: '.$descricaoSistema.' | XML: '.$descricaoXml
                                                                : $descricaoExibir }}"
                                                        >{{ $descricaoExibir !== '' ? $descricaoExibir : '—' }}</div>
                                                        <button
                                                            type="button"
                                                            class="erp-nf-forn-import-xml-modal__desc-edit"
                                                            title="Editar descrição"
                                                            @click.stop="editarDescricao({{ $index }}, $el)"
                                                        >
                                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                                                <path d="M2.695 14.763l-1.262 3.154a.5.5 0 00.65.65l3.155-1.262a4 4 0 001.343-.885L17.5 5.5a2.121 2.121 0 00-3-3L3.58 13.42a4 4 0 00-.885 1.343z" />
                                                            </svg>
                                                        </button>
                                                </div>
                                            </td>
                                            <td>
                                                @include('filament.components.erp.notas-fornecedores.import-xml-select-combo', [
                                                    'value' => $row['grupo'] ?? '',
                                                    'itemIndex' => $index,
                                                    'field' => 'grupo',
                                                    'title' => 'Grupo do produto',
                                                    'panelWidth' => 220,
                                                    'center' => false,
                                                ])
                                            </td>
                                            <td>
                                                <input
                                                    type="text"
                                                    wire:model="importarXmlItens.{{ $index }}.qtd_emb"
                                                    wire:click.stop
                                                    data-erp-xml-enter
                                                    data-xml-qtd="emb"
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--num"
                                                    autocomplete="off"
                                                    title="Quantidade do XML (qCom)"
                                                    @focus="$event.target.select()"
                                                    @click="$event.target.select()"
                                                    @mouseup.prevent
                                                >
                                            </td>
                                            <td>
                                                <input
                                                    type="text"
                                                    wire:model="importarXmlItens.{{ $index }}.qtd_unid"
                                                    wire:click.stop
                                                    data-erp-xml-enter
                                                    data-xml-qtd="unid"
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--num"
                                                    autocomplete="off"
                                                    title="Fator: unidades de estoque por embalagem"
                                                    @focus="$event.target.select()"
                                                    @click="$event.target.select()"
                                                    @mouseup.prevent
                                                >
                                            </td>
                                            <td>
                                                <input
                                                    type="text"
                                                    wire:model="importarXmlItens.{{ $index }}.qtd_total"
                                                    wire:click.stop
                                                    data-erp-xml-enter
                                                    data-xml-qtd="total"
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--num"
                                                    autocomplete="off"
                                                    title="Total estoque = Qtd. Emb. × Qtd. Unid."
                                                    readonly
                                                    tabindex="0"
                                                    @focus="$event.target.select()"
                                                    @click="$event.target.select()"
                                                    @mouseup.prevent
                                                >
                                            </td>
                                            <td>
                                                @include('filament.components.erp.notas-fornecedores.import-xml-select-combo', [
                                                    'value' => $row['und'] ?? '',
                                                    'itemIndex' => $index,
                                                    'field' => 'und',
                                                    'title' => 'Unidade do cadastro (pode alterar)',
                                                    'panelWidth' => 104,
                                                    'enterNav' => true,
                                                    'center' => true,
                                                ])
                                            </td>
                                            <td>
                                                <div
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__money"
                                                    title="Preço unitário da nota (somente informação)"
                                                >
                                                    <span class="erp-nf-forn-import-xml-modal__money-rs">R$</span>
                                                    <span class="erp-nf-forn-import-xml-modal__money-val">{{ $row['prc_unitario'] ?? '0,000' }}</span>
                                                </div>
                                            </td>
                                            <td>
                                                <div
                                                    class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center"
                                                    title="CFOP do XML (saída/venda do fornecedor)"
                                                >{{ ($row['cfop_xml'] ?? '') !== '' ? $row['cfop_xml'] : '—' }}</div>
                                            </td>
                                            <td>
                                                @include('filament.components.erp.notas-fornecedores.cfop-combo', [
                                                    'value' => $row['cfop'] ?? '',
                                                    'itemIndex' => $index,
                                                    'compact' => true,
                                                ])
                                            </td>
                                            <td>
                                                @if (($row['tem_st'] ?? false) === true)
                                                    <span class="erp-nf-forn-import-xml-modal__st-chip" title="Substituição tributária — Base ST {{ $row['base_icms_st'] ?? '0,00' }} / Valor ST {{ $row['valor_icms_st'] ?? '0,00' }}">ST</span>
                                                @else
                                                    <span class="erp-nf-forn-import-xml-modal__st-chip erp-nf-forn-import-xml-modal__st-chip--off">—</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="11">Nenhum item no XML.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        <aside class="erp-nf-forn-import-xml-modal__side">
                            <button
                                type="button"
                                wire:click="cadastrarProdutoXmlSelecionado"
                                title="Cadastrar produto selecionado a partir do XML"
                            >Cadastrar</button>
                            <button
                                type="button"
                                wire:click="cadastrarTodosProdutosXml"
                                wire:loading.attr="disabled"
                                wire:target="cadastrarTodosProdutosXml"
                                @disabled($this->importarXmlCadastroProgressOpen)
                                title="Cadastra automaticamente os itens sem vínculo e avisa se já existir"
                            >Cadastrar Todos</button>
                            <button
                                type="button"
                                @click="abrirPesquisa()"
                                title="Pesquisar produto cadastrado para vincular ao item"
                            >Pesquisar</button>
                            <button
                                type="button"
                                wire:click="desvincularProdutoXmlSelecionado"
                                title="Desvincular produto do item selecionado"
                            >Desvincular</button>
                            <button
                                type="button"
                                wire:click="desvincularTodosProdutosXml"
                                title="Desvincular todos os itens"
                            >Desv. Todos</button>
                            <button
                                type="button"
                                @click="aplicarGrupoTodos()"
                                title="Aplicar o grupo do item selecionado a todos os itens"
                            >Grupo</button>
                            <button
                                type="button"
                                @click="aplicarCfopTodos('item')"
                                title="Aplicar o CFOP do item selecionado a todos os itens"
                            >CFOP</button>
                        </aside>
                    </div>
                </section>

                <section class="erp-nf-forn-import-xml-modal__panel erp-nf-forn-import-xml-modal__panel--vinculo">
                    <span class="erp-nf-forn-import-xml-modal__vinculo-label">Produto Vinculado</span>
                    <div class="erp-nf-forn-import-xml-modal__vinculo-box">
                        <span x-show="det && det.vinculado" x-cloak>
                            <strong x-text="det ? det.produtoCodigo : ''"></strong>
                            — <span x-text="det ? det.produtoDescricao : ''"></span>
                        </span>
                        <em x-show="! (det && det.vinculado)">Nenhum produto vinculado — cadastre ou pesquise para vincular ao fornecedor.</em>
                    </div>
                </section>

                <section class="erp-nf-forn-import-xml-modal__panel erp-nf-forn-import-xml-modal__panel--rodape">
                    <div class="erp-nf-forn-import-xml-modal__tabs">
                        <button
                            type="button"
                            @click="trocarAba('detalhes')"
                            class="erp-nf-forn-import-xml-modal__tab"
                            :class="{ 'erp-nf-forn-import-xml-modal__tab--active': $wire.importarXmlTab !== 'totais' }"
                        >Detalhes Itens - Fornecedor</button>
                        <button
                            type="button"
                            @click="trocarAba('totais')"
                            class="erp-nf-forn-import-xml-modal__tab"
                            :class="{ 'erp-nf-forn-import-xml-modal__tab--active': $wire.importarXmlTab === 'totais' }"
                        >Totais</button>
                    </div>

                    <div class="erp-nf-forn-import-xml-modal__tab-body">
                        <div x-show="$wire.importarXmlTab === 'totais'" @style(['display: none' => $this->importarXmlTab !== 'totais'])>
                            @php
                                $totaisCampos = [
                                    ['key' => 'subtotal', 'label' => 'SubTotal'],
                                    ['key' => 'frete', 'label' => 'Frete'],
                                    ['key' => 'despesas', 'label' => 'Despesas'],
                                    ['key' => 'seguro', 'label' => 'Seguro'],
                                    ['key' => 'desconto', 'label' => 'Desconto'],
                                    ['key' => 'total', 'label' => 'Total'],
                                    ['key' => 'base_icms', 'label' => 'Base ICMS'],
                                    ['key' => 'total_icms', 'label' => 'Total ICMS'],
                                    ['key' => 'base_pis', 'label' => 'Base PIS'],
                                    ['key' => 'total_pis', 'label' => 'Total PIS'],
                                    ['key' => 'base_cofins', 'label' => 'Base Cofins'],
                                    ['key' => 'total_cofins', 'label' => 'Total Cofins'],
                                    ['key' => 'base_ipi', 'label' => 'Base IPI'],
                                    ['key' => 'total_ipi', 'label' => 'Total IPI'],
                                    ['key' => 'base_st', 'label' => 'Base ST'],
                                    ['key' => 'total_st', 'label' => 'Total ST'],
                                    ['key' => 'base_ibs_cbs', 'label' => 'Base IBS/CBS'],
                                    ['key' => 'valor_ibs', 'label' => 'Valor IBS'],
                                    ['key' => 'valor_cbs', 'label' => 'Valor CBS'],
                                ];
                            @endphp
                            <div class="erp-nf-forn-import-xml-modal__totais">
                                @foreach ($totaisCampos as $campo)
                                    @php
                                        $totalVal = (string) ($this->importarXmlTotais[$campo['key']] ?? '0,00');
                                        $isStField = in_array($campo['key'], ['base_st', 'total_st'], true);
                                        $stHighlight = $isStField && \App\Support\Erp\BrDecimal::parse($totalVal, 2) > 0;
                                    @endphp
                                    <label @class([
                                        'erp-nf-forn-import-xml-modal__total-field',
                                        'erp-nf-forn-import-xml-modal__total-field--st' => $stHighlight,
                                    ])>
                                        <span>{{ $campo['label'] }}</span>
                                        <input type="text" readonly value="{{ $totalVal }}">
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        <div x-show="$wire.importarXmlTab !== 'totais'" @style(['display: none' => $this->importarXmlTab === 'totais'])>
                            <div class="erp-nf-forn-import-xml-modal__detalhe-wrap" x-show="det" x-cloak>
                                <table class="erp-nf-forn-import-xml-modal__detalhe-grid">
                                    <thead>
                                        <tr>
                                            <th>Cód. XML</th>
                                            <th>Descrição XML</th>
                                            <th>NCM</th>
                                            <th>CEST</th>
                                            <th>CFOP XML</th>
                                            <th>CFOP Entrada</th>
                                            <th>CST</th>
                                            <th>ICMS</th>
                                            <th>ST</th>
                                            <th>Qtd Emb</th>
                                            <th>Qtd Estoque</th>
                                            <th>Und</th>
                                            <th>Prc. Unitário</th>
                                            <th>Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly" x-text="det?.codigo"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--desc" :title="det?.descricao" x-text="det?.descricao"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.ncm"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.cest"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.cfopXml"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.cfop"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.cst"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" title="Classificação ICMS do XML" x-text="det?.tipoIcms"></div>
                                            </td>
                                            <td>
                                                <span class="erp-nf-forn-import-xml-modal__st-chip" x-show="det?.temSt" :title="det?.stTitle">ST</span>
                                                <span class="erp-nf-forn-import-xml-modal__st-chip erp-nf-forn-import-xml-modal__st-chip--off" x-show="! det?.temSt">—</span>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--num" x-text="det?.qtdEmb"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--num" x-text="det?.qtdTotal"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--center" x-text="det?.und"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--num" x-text="det?.prc"></div>
                                            </td>
                                            <td>
                                                <div class="erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--readonly erp-nf-forn-import-xml-modal__cell-input--num" x-text="det?.total"></div>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="erp-nf-forn-import-xml-modal__detalhe-empty" x-show="! det">Selecione um item na grade acima para ver os detalhes.</p>
                        </div>
                    </div>
                </section>
            </div>
        </div>

        <div
            x-data="{
                open: false,
                comboType: '',
                itemIndex: null,
                currentValue: '',
                emptyLabel: '—',
                activeBtn: null,
                panelStyle: {},
                grupos: @js($xmlGruposList),
                unidades: @js($xmlUnidadesList),
                cfops: @js($xmlCfopsList),
                options: [],
                close() {
                    this.open = false;
                    this.activeBtn = null;
                },
                openFor(btn) {
                    if (! btn) {
                        return;
                    }
                    if (this.open && this.activeBtn === btn) {
                        this.close();
                        return;
                    }

                    const type = btn.dataset.comboType || '';
                    const rawIdx = btn.dataset.itemIndex;
                    const idx = rawIdx === '' || rawIdx === undefined ? null : Number(rawIdx);
                    const val = (btn.dataset.value || '').trim();
                    const emptyLbl = btn.dataset.emptyLabel || '—';
                    const minWidth = type === 'cfop' ? 76 : (Number(btn.dataset.panelWidth || 180) || 180);

                    this.comboType = type;
                    this.itemIndex = idx;
                    this.currentValue = val;
                    this.emptyLabel = emptyLbl;
                    this.activeBtn = btn;

                    if (type === 'cfop') {
                        this.options = this.cfops;
                    } else {
                        const base = type === 'und' ? this.unidades : this.grupos;
                        if (val !== '' && ! base.some((o) => o.value === val)) {
                            this.options = [{ value: val, label: val }, ...base];
                        } else {
                            this.options = base;
                        }
                    }

                    this.open = true;

                    this.$nextTick(() => {
                        const panel = type === 'cfop' ? this.$refs.cfopPanel : this.$refs.selectPanel;
                        if (! panel) {
                            return;
                        }

                        const r = btn.getBoundingClientRect();
                        const width = type === 'cfop' ? 76 : Math.max(minWidth, Math.round(r.width));
                        const maxH = type === 'cfop' ? 184 : 280;
                        let left = r.left;
                        let top = r.bottom + 1;
                        const panelHeight = Math.min(maxH, panel.scrollHeight || maxH);

                        if (left + width > window.innerWidth - 8) {
                            left = Math.max(8, window.innerWidth - width - 8);
                        }

                        if (top + panelHeight > window.innerHeight - 8) {
                            top = Math.max(8, r.top - panelHeight - 1);
                        }

                        this.panelStyle = {
                            position: 'fixed',
                            top: top + 'px',
                            left: left + 'px',
                            width: width + 'px',
                            zIndex: 700,
                        };

                        const selected = panel.querySelector('[data-selected]');
                        selected?.scrollIntoView({ block: 'nearest' });
                    });
                },
                pickSelect(valor) {
                    const field = this.comboType;
                    const idx = this.itemIndex;
                    const btn = this.activeBtn;
                    this.close();
                    if (idx === null || (field !== 'grupo' && field !== 'und') || ! $wire.importarXmlItens[idx]) {
                        return;
                    }
                    const v = String(valor).trim();
                    $wire.$set('importarXmlItens.' + idx + '.' + field, v, false);
                    this.atualizarTrigger(btn, v, (btn && btn.dataset.emptyLabel) || '—');
                },
                pickCfop(codigo) {
                    const idx = this.itemIndex;
                    const btn = this.activeBtn;
                    this.close();
                    const c = this.normCfop(codigo);
                    if (! this.isCfopEntrada(c)) {
                        return;
                    }
                    const header = document.querySelector('[data-xml-cfop-header]');
                    if (idx === null) {
                        $wire.$set('importarXmlHeader.cfop', c, false);
                        this.atualizarTrigger(header, c, '—');
                        return;
                    }
                    if (! $wire.importarXmlItens[idx]) {
                        return;
                    }
                    const headerAtual = ($wire.importarXmlHeader || {}).cfop ?? '';
                    $wire.$set('importarXmlItens.' + idx + '.cfop', c, false);
                    this.atualizarTrigger(btn, c, '—');
                    this.marcarLinha(idx);
                    if (idx === 0 || headerAtual === '—') {
                        $wire.$set('importarXmlHeader.cfop', c, false);
                        this.atualizarTrigger(header, c, '—');
                    }
                },
            }"
            @erp-nf-xml-open-combo.window="openFor($event.detail.btn)"
            @keydown.escape.window="if (open) close()"
            @click.window="if (open) close()"
        >
            <div
                x-ref="selectPanel"
                x-show="open && comboType !== 'cfop'"
                x-cloak
                class="erp-nf-xml-combo__panel"
                :style="panelStyle"
                @click.stop
            >
                <button
                    type="button"
                    class="erp-nf-xml-combo__option"
                    :class="{ 'is-selected': currentValue === '' }"
                    :data-selected="currentValue === '' ? '' : null"
                    @click="pickSelect('')"
                    x-text="emptyLabel"
                ></button>
                <template x-for="opt in options" :key="opt.value">
                    <button
                        type="button"
                        class="erp-nf-xml-combo__option"
                        :class="{ 'is-selected': opt.value === currentValue }"
                        :data-selected="opt.value === currentValue ? '' : null"
                        :title="opt.label"
                        @click="pickSelect(opt.value)"
                        x-text="opt.label"
                    ></button>
                </template>
            </div>

            <div
                x-ref="cfopPanel"
                x-show="open && comboType === 'cfop'"
                x-cloak
                class="erp-nf-cfop-combo__panel"
                :style="panelStyle"
                @click.stop
            >
                <div class="erp-nf-cfop-combo__head">CÓDIGO</div>
                <div class="erp-nf-cfop-combo__list" role="listbox" aria-label="CFOP de entrada">
                    <template x-for="codigo in options" :key="codigo">
                        <button
                            type="button"
                            class="erp-nf-cfop-combo__option"
                            :class="{ 'is-selected': codigo === currentValue }"
                            :data-selected="codigo === currentValue ? '' : null"
                            :aria-selected="codigo === currentValue ? 'true' : null"
                            role="option"
                            @click="pickCfop(codigo)"
                            x-text="codigo"
                        ></button>
                    </template>
                    <div x-show="options.length === 0" class="erp-nf-cfop-combo__empty">Sem CFOP de entrada</div>
                </div>
            </div>
        </div>
    </div>

        <div
            class="erp-nf-forn-import-xml-aviso is-visible erp-nf-forn-import-xml-aviso--warning"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="erp-nf-forn-import-xml-fechar-title"
            x-show="(confirmFechar || $wire.importarXmlFecharConfirmOpen) && ! fechando"
            @style(['display: none' => ! $this->importarXmlFecharConfirmOpen])
        >
            <div class="erp-nf-forn-import-xml-aviso__backdrop" @click="confirmFechar = false; $wire.$set('importarXmlFecharConfirmOpen', false, false)"></div>
            <div class="erp-nf-forn-import-xml-aviso__panel">
                <div class="erp-nf-forn-import-xml-aviso__icon" aria-hidden="true">!</div>
                <h2 id="erp-nf-forn-import-xml-fechar-title" class="erp-nf-forn-import-xml-aviso__title">
                    Fechar sem finalizar?
                </h2>
                <div class="erp-nf-forn-import-xml-aviso__text">
                    Há itens carregados nesta tela. Ao fechar, as edições desta sessão serão perdidas
                    (vínculos já gravados no cadastro permanecem).
                </div>
                <div class="erp-nf-forn-import-xml-aviso__actions">
                    <button type="button" class="erp-nf-forn-import-xml-aviso__btn erp-nf-forn-import-xml-aviso__btn--ghost" @click="confirmFechar = false; $wire.$set('importarXmlFecharConfirmOpen', false, false)">
                        Continuar editando
                    </button>
                    <button type="button" class="erp-nf-forn-import-xml-aviso__btn" @click="fecharAgora()">
                        Fechar mesmo assim
                    </button>
                </div>
            </div>
        </div>

    @if ($this->importarXmlEmpresaConfirmOpen)
        <div
            class="erp-nf-forn-import-xml-aviso is-visible erp-nf-forn-import-xml-aviso--warning"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="erp-nf-forn-import-xml-empresa-title"
            wire:keydown.escape.window="cancelarImportXmlOutraEmpresa"
        >
            <div class="erp-nf-forn-import-xml-aviso__backdrop" wire:click="cancelarImportXmlOutraEmpresa"></div>
            <div class="erp-nf-forn-import-xml-aviso__panel">
                <div class="erp-nf-forn-import-xml-aviso__icon" aria-hidden="true">!</div>
                <h2 id="erp-nf-forn-import-xml-empresa-title" class="erp-nf-forn-import-xml-aviso__title">
                    XML de outra empresa
                </h2>
                <div class="erp-nf-forn-import-xml-aviso__text">
                    Este XML foi emitido para:
                    <br><strong>{{ $this->importarXmlEmpresaConfirmNome }}</strong>
                    @if ($this->importarXmlEmpresaConfirmCnpj !== '' && $this->importarXmlEmpresaConfirmCnpj !== '—')
                        <br>CNPJ/CPF: <strong>{{ $this->importarXmlEmpresaConfirmCnpj }}</strong>
                    @endif
                    <br><br>
                    Essa não é a empresa logada.
                    <br><br>
                    Deseja continuar a importação?
                </div>
                <div class="erp-nf-forn-import-xml-aviso__actions">
                    <button
                        type="button"
                        class="erp-nf-forn-import-xml-aviso__btn erp-nf-forn-import-xml-aviso__btn--ghost"
                        wire:click="cancelarImportXmlOutraEmpresa"
                    >
                        Não
                    </button>
                    <button
                        type="button"
                        class="erp-nf-forn-import-xml-aviso__btn"
                        wire:click="confirmarImportXmlOutraEmpresa"
                    >
                        Sim, continuar
                    </button>
                </div>
            </div>
        </div>
    @endif

        <div class="erp-lookup-modal erp-nf-forn-import-xml-pesquisar" x-show="pesq.open" style="display: none" wire:ignore>
            <div class="erp-lookup-modal__backdrop" @click="fecharPesquisa()"></div>
            <div class="erp-lookup-modal__window erp-nf-forn-import-xml-pesquisar__window" role="dialog" aria-modal="true">
                <div class="erp-lookup-modal__titlebar">
                    <span>Pesquisar produto</span>
                    <button type="button" class="erp-lookup-modal__close" @click="fecharPesquisa()" title="Fechar">✕</button>
                </div>
                <div class="erp-lookup-modal__body erp-nf-forn-import-xml-pesquisar__body">
                    <label class="erp-nf-forn-import-xml-pesquisar__search">
                        <span>Buscar por código, descrição, referência ou barras</span>
                        <input
                            type="text"
                            data-xml-pesq-input
                            x-model="pesq.termo"
                            @input="agendarPesquisa()"
                            @keydown.enter.prevent="confirmarPesquisa()"
                            autocomplete="off"
                        >
                    </label>
                    <div class="erp-nf-forn-import-xml-pesquisar__grid-wrap">
                        <table class="erp-nf-forn-import-xml-pesquisar__grid">
                            <thead>
                                <tr>
                                    <th>Código</th>
                                    <th>Descrição</th>
                                    <th>Referência</th>
                                    <th>Grupo</th>
                                    <th>Pr. Venda</th>
                                    <th>Estoque</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="(produto, pIndex) in pesq.resultados" :key="produto.id">
                                    <tr
                                        @click="pesq.idx = pIndex"
                                        @dblclick="pesq.idx = pIndex; confirmarPesquisa()"
                                        :class="{ 'erp-nf-forn-import-xml-pesquisar__row--selected': pesq.idx === pIndex }"
                                    >
                                        <td x-text="produto.codigo"></td>
                                        <td x-text="produto.descricao"></td>
                                        <td x-text="produto.referencia"></td>
                                        <td x-text="produto.grupo !== '' ? produto.grupo : '—'"></td>
                                        <td class="erp-nf-forn-import-xml-modal__num" x-text="produto.preco_venda"></td>
                                        <td class="erp-nf-forn-import-xml-modal__num" x-text="produto.estoque"></td>
                                    </tr>
                                </template>
                                <tr x-show="pesq.resultados.length === 0">
                                    <td colspan="6">Digite ao menos 2 caracteres para pesquisar.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="erp-nf-forn-import-xml-pesquisar__actions">
                        <button type="button" @click="confirmarPesquisa()">Vincular</button>
                        <button type="button" @click="fecharPesquisa()">Cancelar</button>
                    </div>
                </div>
            </div>
        </div>

    @php
        $importProgressOpen = $this->importarXmlImportProgressOpen || $this->importarXmlCadastroProgressOpen;
        if ($this->importarXmlImportProgressOpen) {
            $progressLabel = $this->importarXmlImportProgressLabel;
            $progressDetail = $this->importarXmlImportProgressDetail;
            $progressPercent = $this->importarXmlImportProgressPercent;
            $progressMeta = $this->importarXmlImportProgressPercent.'%';
        } else {
            $progressLabel = $this->importarXmlCadastroProgressLabel;
            $progressDetail = $this->importarXmlCadastroProgressDetail;
            $progressPercent = $this->importarXmlCadastroProgressPercent;
            $progressMeta = $this->importarXmlCadastroProgressCurrent.' / '.$this->importarXmlCadastroProgressTotal
                .' — '.$this->importarXmlCadastroProgressPercent.'%';
        }
    @endphp

    <div
        wire:loading.flex
        wire:target="importarXmlUpload"
        class="erp-nf-forn-import-xml-progress"
        aria-live="polite"
        aria-busy="true"
        role="status"
    >
        <div class="erp-nf-forn-import-xml-progress__backdrop" aria-hidden="true"></div>
        <div class="erp-nf-forn-import-xml-progress__panel">
            <div class="erp-nf-forn-import-xml-progress__spinner" aria-hidden="true"></div>
            <p class="erp-nf-forn-import-xml-progress__status">Enviando arquivo XML…</p>
            <p class="erp-nf-forn-import-xml-progress__detail">Aguarde o upload do arquivo</p>
            <div class="erp-nf-forn-import-xml-progress__track" aria-hidden="true">
                <div class="erp-nf-forn-import-xml-progress__bar erp-nf-forn-import-xml-progress__bar--indeterminate"></div>
            </div>
            <p class="erp-nf-forn-import-xml-progress__hint">Aguarde, não feche esta tela.</p>
        </div>
    </div>

    <div
        wire:loading.flex
        wire:target="cadastrarTodosProdutosXml"
        class="erp-nf-forn-import-xml-progress"
        aria-live="polite"
        aria-busy="true"
        role="status"
    >
        <div class="erp-nf-forn-import-xml-progress__backdrop" aria-hidden="true"></div>
        <div class="erp-nf-forn-import-xml-progress__panel">
            <div class="erp-nf-forn-import-xml-progress__spinner" aria-hidden="true"></div>
            <p class="erp-nf-forn-import-xml-progress__status">Preparando cadastro automático…</p>
            <p class="erp-nf-forn-import-xml-progress__detail">Verificando os itens do XML</p>
            <div class="erp-nf-forn-import-xml-progress__track" aria-hidden="true">
                <div class="erp-nf-forn-import-xml-progress__bar erp-nf-forn-import-xml-progress__bar--indeterminate"></div>
            </div>
            <p class="erp-nf-forn-import-xml-progress__meta">Aguarde</p>
            <p class="erp-nf-forn-import-xml-progress__hint">Aguarde, não feche esta tela.</p>
        </div>
    </div>

    @if ($importProgressOpen)
        <div
            class="erp-nf-forn-import-xml-progress is-visible"
            aria-live="polite"
            aria-busy="true"
            role="status"
        >
            <div class="erp-nf-forn-import-xml-progress__backdrop" aria-hidden="true"></div>
            <div class="erp-nf-forn-import-xml-progress__panel">
                <div class="erp-nf-forn-import-xml-progress__spinner" aria-hidden="true"></div>
                <p class="erp-nf-forn-import-xml-progress__status">
                    {{ $progressLabel }}
                </p>
                <p class="erp-nf-forn-import-xml-progress__detail" title="{{ $progressDetail }}">
                    {{ $progressDetail }}
                </p>
                <div
                    class="erp-nf-forn-import-xml-progress__track"
                    aria-hidden="true"
                    @if ($this->importarXmlCadastroProgressOpen) wire:ignore @endif
                >
                    <div
                        class="erp-nf-forn-import-xml-progress__bar"
                        @if ($this->importarXmlCadastroProgressOpen) data-erp-xml-progress-bar @endif
                        style="width: {{ max(4, min(100, (int) $progressPercent)) }}%{{ $this->importarXmlCadastroProgressOpen ? '; transition: none' : '' }}"
                    ></div>
                </div>
                <p
                    class="erp-nf-forn-import-xml-progress__meta"
                    @if ($this->importarXmlCadastroProgressOpen) data-erp-xml-progress-meta wire:ignore @endif
                >
                    {{ $progressMeta }}
                </p>
                <p class="erp-nf-forn-import-xml-progress__hint">Aguarde, não feche esta tela.</p>
            </div>
        </div>
    @endif

        <div
            class="erp-nf-forn-import-xml-aviso is-visible"
            :class="'erp-nf-forn-import-xml-aviso--' + ($wire.importarXmlAvisoTone || 'info')"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="erp-nf-forn-import-xml-aviso-title"
            x-show="$wire.importarXmlAvisoOpen"
            @style(['display: none' => ! $this->importarXmlAvisoOpen])
        >
            <div class="erp-nf-forn-import-xml-aviso__backdrop" @click="fecharAviso()"></div>
            <div class="erp-nf-forn-import-xml-aviso__panel">
                <div class="erp-nf-forn-import-xml-aviso__icon" aria-hidden="true">i</div>
                <h2 id="erp-nf-forn-import-xml-aviso-title" class="erp-nf-forn-import-xml-aviso__title" x-text="$wire.importarXmlAvisoTitulo"></h2>
                <div class="erp-nf-forn-import-xml-aviso__text" style="white-space: pre-line" x-text="$wire.importarXmlAvisoMensagem"></div>
                <button
                    type="button"
                    class="erp-nf-forn-import-xml-aviso__btn"
                    @click="fecharAviso()"
                >Entendido</button>
            </div>
        </div>
    </div>
@endif
