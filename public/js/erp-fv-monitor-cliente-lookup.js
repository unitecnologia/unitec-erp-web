(() => {
    const DEBOUNCE_MS = 280;

    const state = {
        timer: null,
        abort: null,
        seq: 0,
        rows: [],
        selected: 0,
        lastTerm: null,
        open: false,
        pendingConfirm: false,
        fetching: false,
    };

    const fold = (value) => String(value ?? '')
        .trim()
        .toLocaleUpperCase('pt-BR')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');

    const escapeHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

    const pageOf = (el) => el?.closest?.('.erp-fv-monitor-page') || document.querySelector('.erp-fv-monitor-page');

    const inputOf = () => document.querySelector('.erp-fv-monitor-page [data-erp-fv-mon-cliente-search]');

    const hostOf = (input) => input?.closest?.('[data-erp-fv-mon-cliente-host]');

    const panelHostOf = (input) => hostOf(input)?.querySelector('[data-erp-fv-mon-cliente-panel]');

    const livewireOf = (input) => {
        const root = input?.closest?.('[wire\\:id]');
        const id = root?.getAttribute('wire:id');
        if (id && window.Livewire?.find) {
            return window.Livewire.find(id);
        }
        return null;
    };

    const confirmedTerm = (input) => fold(input?.getAttribute('data-confirmed-term') || '');

    const termOf = (input) => String(input?.value || '').trim();

    const optionCount = () => 1 + state.rows.length;

    const closePanel = (input) => {
        const host = panelHostOf(input);
        if (host) {
            host.innerHTML = '';
        }
        state.rows = [];
        state.selected = 0;
        state.open = false;
        state.pendingConfirm = false;
        state.fetching = false;
        if (state.timer) {
            clearTimeout(state.timer);
            state.timer = null;
        }
        if (state.abort) {
            state.abort.abort();
            state.abort = null;
        }
    };

    const highlight = (input) => {
        const host = panelHostOf(input);
        if (!host) {
            return;
        }
        host.querySelectorAll('[data-fv-mon-lookup-index]').forEach((row) => {
            const on = Number(row.getAttribute('data-fv-mon-lookup-index')) === state.selected;
            row.classList.toggle('erp-cliente-filter-lookup__row--active', on);
            row.classList.toggle('is-active', on);
        });
        host.querySelector(`[data-fv-mon-lookup-index="${state.selected}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    };

    const renderPanel = (input, rows, loading) => {
        const host = panelHostOf(input);
        if (!host) {
            return;
        }

        state.rows = Array.isArray(rows) ? rows : [];
        if (state.selected >= optionCount()) {
            state.selected = 0;
        }
        state.open = true;

        const todosActive = state.selected === 0 ? ' is-active' : '';
        let html = '<div class="erp-cliente-filter-lookup erp-cliente-filter-lookup--local">'
            + `<button type="button" class="erp-cliente-filter-lookup__todos${todosActive}" data-fv-mon-lookup-index="0">&lt;todos os clientes&gt;</button>`;

        if (loading) {
            html += '<div class="erp-cliente-filter-lookup--empty">Carregando...</div></div>';
            host.innerHTML = html;
            return;
        }

        if (termOf(input) !== '' && state.rows.length === 0) {
            html += '<div class="erp-cliente-filter-lookup--empty">Nenhum cliente encontrado.</div></div>';
            host.innerHTML = html;
            return;
        }

        if (state.rows.length > 0) {
            const body = state.rows.map((row, index) => {
                const optionIndex = index + 1;
                const active = optionIndex === state.selected ? ' erp-cliente-filter-lookup__row--active' : '';
                return `<tr class="erp-cliente-filter-lookup__row${active}" data-fv-mon-lookup-index="${optionIndex}">`
                    + `<td>${escapeHtml(row.codigo || '—')}</td>`
                    + `<td>${escapeHtml(row.nome || '—')}</td>`
                    + `<td>${escapeHtml(row.cidade || '—')}</td>`
                    + `<td>${escapeHtml(row.cpf_cnpj || '—')}</td>`
                    + '</tr>';
            }).join('');

            html += '<table class="erp-cliente-filter-lookup__table"><thead><tr>'
                + '<th>Código</th><th>Nome</th><th>Cidade</th><th>CPF/CNPJ</th>'
                + `</tr></thead><tbody>${body}</tbody></table>`;
        }

        html += '</div>';
        host.innerHTML = html;
    };

    const applyFiltro = (input, valor, nome) => {
        const component = livewireOf(input);
        if (!component) {
            return;
        }
        input.value = nome;
        input.setAttribute('data-confirmed-term', nome);
        state.lastTerm = fold(nome);
        closePanel(input);
        if (typeof window.__erpFvMonAplicarFiltroValor === 'function') {
            window.__erpFvMonAplicarFiltroValor(component, valor);
            return;
        }
        component.set('filtroValor', String(valor ?? ''));
    };

    const confirmOption = (input, index) => {
        if (index <= 0) {
            applyFiltro(input, 'todos', '');
            return;
        }
        const row = state.rows[index - 1];
        if (!row) {
            return;
        }
        const nome = String(row.nome || '').toLocaleUpperCase('pt-BR');
        applyFiltro(input, String(row.id), nome);
    };

    const fetchLookup = (input) => {
        const term = termOf(input);
        const url = input.getAttribute('data-lookup-url') || '';

        if (url === '') {
            closePanel(input);
            return;
        }

        if (term === '') {
            state.lastTerm = '';
            renderPanel(input, [], false);
            return;
        }

        const folded = fold(term);
        if (confirmedTerm(input) !== '' && folded === confirmedTerm(input)) {
            renderPanel(input, [], false);
            return;
        }

        if (state.lastTerm === folded && state.open && !state.pendingConfirm && !state.fetching) {
            return;
        }

        if (state.abort) {
            state.abort.abort();
        }

        const seq = ++state.seq;
        const abort = new AbortController();
        state.abort = abort;
        state.fetching = true;
        renderPanel(input, state.rows, true);

        fetch(`${url}?q=${encodeURIComponent(term)}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: abort.signal,
        })
            .then((response) => (response.ok ? response.json() : Promise.reject()))
            .then((payload) => {
                if (seq !== state.seq) {
                    return;
                }
                if (fold(termOf(input)) !== folded) {
                    return;
                }
                state.fetching = false;
                state.lastTerm = folded;
                state.selected = (payload?.results || []).length > 0 ? 1 : 0;
                renderPanel(input, payload?.results || [], false);
                if (state.pendingConfirm) {
                    state.pendingConfirm = false;
                    if (state.rows.length > 0) {
                        confirmOption(input, 1);
                    }
                }
            })
            .catch((error) => {
                if (error?.name === 'AbortError' || seq !== state.seq) {
                    return;
                }
                state.fetching = false;
                state.pendingConfirm = false;
                renderPanel(input, [], false);
            });
    };

    const scheduleLookup = (input) => {
        if (state.timer) {
            clearTimeout(state.timer);
        }
        state.timer = setTimeout(() => {
            state.timer = null;
            fetchLookup(input);
        }, DEBOUNCE_MS);
    };

    const onInput = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-fv-mon-cliente-search')) {
            return;
        }
        if (!pageOf(input)) {
            return;
        }

        const folded = fold(termOf(input));
        if (confirmedTerm(input) !== '' && folded !== confirmedTerm(input)) {
            input.setAttribute('data-confirmed-term', '');
        }

        state.selected = 0;
        if (termOf(input) === '') {
            state.lastTerm = null;
            renderPanel(input, [], false);
            return;
        }

        scheduleLookup(input);
    };

    const onKeydown = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-fv-mon-cliente-search')) {
            return;
        }
        if (!pageOf(input)) {
            return;
        }

        if (event.key === 'Escape') {
            if (state.open) {
                event.preventDefault();
                closePanel(input);
            }
            return;
        }

        if (state.open && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            const total = optionCount();
            if (total === 0) {
                return;
            }
            const delta = event.key === 'ArrowDown' ? 1 : -1;
            state.selected = (state.selected + delta + total) % total;
            highlight(input);
            return;
        }

        if (event.key !== 'Enter') {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const waitingDebounce = Boolean(state.timer);
        if (state.timer) {
            clearTimeout(state.timer);
            state.timer = null;
        }

        if (!state.open) {
            renderPanel(input, state.rows, false);
        }

        if (state.open && (state.rows.length > 0 || termOf(input) === '')) {
            confirmOption(input, state.selected);
            return;
        }

        if (state.fetching || waitingDebounce) {
            state.pendingConfirm = true;
            if (!state.fetching) {
                fetchLookup(input);
            }
        }
    };

    const onFocus = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-fv-mon-cliente-search')) {
            return;
        }
        if (!pageOf(input)) {
            return;
        }
        if (input.readOnly) {
            input.removeAttribute('readonly');
        }
        state.selected = 0;
        if (termOf(input) === '' || fold(termOf(input)) === confirmedTerm(input)) {
            renderPanel(input, [], false);
            return;
        }
        scheduleLookup(input);
    };

    const onPointer = (event) => {
        const row = event.target?.closest?.('[data-fv-mon-lookup-index]');
        if (row) {
            const host = row.closest('[data-erp-fv-mon-cliente-panel]');
            const input = hostOf(host)?.querySelector('[data-erp-fv-mon-cliente-search]')
                || inputOf();
            if (!input) {
                return;
            }
            const index = Number(row.getAttribute('data-fv-mon-lookup-index'));
            if (!Number.isInteger(index)) {
                return;
            }
            event.preventDefault();
            confirmOption(input, index);
            return;
        }

        const input = inputOf();
        if (!input || !state.open) {
            return;
        }
        if (event.target === input || hostOf(input)?.contains(event.target)) {
            return;
        }
        closePanel(input);
    };

    document.addEventListener('input', onInput, true);
    document.addEventListener('keydown', onKeydown, true);
    document.addEventListener('focusin', onFocus, true);
    document.addEventListener('click', onPointer, true);
})();
