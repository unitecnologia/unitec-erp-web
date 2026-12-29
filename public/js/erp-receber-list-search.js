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

    const pageOf = (el) => el?.closest?.('.erp-receber-page') || document.querySelector('.erp-receber-page');

    const inputOf = (root) => (root || document).querySelector?.('[data-erp-receber-search]')
        || document.querySelector('.erp-receber-page [data-erp-receber-search]');

    const hostOf = (input) => input?.closest?.('[data-erp-receber-search-host]');

    const panelHostOf = (input) => hostOf(input)?.querySelector('.erp-receber-search-lookup');

    const livewireOf = (input) => {
        const root = input?.closest?.('[wire\\:id]');
        const id = root?.getAttribute('wire:id');
        if (id && window.Livewire?.find) {
            return window.Livewire.find(id);
        }
        const pages = window.Livewire?.getByName?.('app.filament.resources.conta-receber-resource.pages.list-contas-receber') || [];
        return pages[0] || null;
    };

    const isCliente = (input) => input?.getAttribute('data-cliente-lookup') === '1';

    const confirmedTerm = (input) => fold(input?.getAttribute('data-confirmed-term') || '');

    const termOf = (input) => String(input?.value || '').trim();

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
        host.querySelectorAll('[data-receber-lookup-index]').forEach((row) => {
            const on = Number(row.getAttribute('data-receber-lookup-index')) === state.selected;
            row.classList.toggle('erp-cliente-filter-lookup__row--active', on);
        });
        host.querySelector(`[data-receber-lookup-index="${state.selected}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    };

    const renderPanel = (input, rows) => {
        const host = panelHostOf(input);
        if (!host) {
            return;
        }

        state.rows = Array.isArray(rows) ? rows : [];
        state.selected = 0;
        state.open = true;

        if (state.rows.length === 0) {
            host.innerHTML = '<div class="erp-cliente-filter-lookup erp-cliente-filter-lookup--empty">Nenhum cliente encontrado.</div>';
            return;
        }

        const body = state.rows.map((row, index) => {
            const active = index === 0 ? ' erp-cliente-filter-lookup__row--active' : '';
            return `<tr class="erp-cliente-filter-lookup__row${active}" data-receber-lookup-index="${index}">`
                + `<td>${escapeHtml(row.nome)}</td>`
                + `<td>${escapeHtml(row.fantasia || '—')}</td>`
                + `<td>${escapeHtml(row.cpf_cnpj || '—')}</td>`
                + `<td>${escapeHtml(row.cidade || '—')}</td>`
                + `<td>${escapeHtml(row.endereco || '—')}</td>`
                + '</tr>';
        }).join('');

        host.innerHTML = '<div class="erp-cliente-filter-lookup erp-cliente-filter-lookup--local">'
            + '<table class="erp-cliente-filter-lookup__table"><thead><tr>'
            + '<th>Razão Social</th><th>Fantasia</th><th>CPF/CNPJ</th><th>Cidade</th><th>Endereço</th>'
            + `</tr></thead><tbody>${body}</tbody></table></div>`;
    };

    const fetchLookup = (input) => {
        const term = termOf(input);
        const url = input.getAttribute('data-lookup-url') || '';

        if (!isCliente(input) || term === '' || url === '') {
            closePanel(input);
            return;
        }

        const folded = fold(term);
        if (confirmedTerm(input) !== '' && folded === confirmedTerm(input)) {
            closePanel(input);
            return;
        }

        if (state.lastTerm === folded && state.open && !state.pendingConfirm) {
            return;
        }

        if (state.abort) {
            state.abort.abort();
        }

        const seq = ++state.seq;
        const abort = new AbortController();
        state.abort = abort;
        state.fetching = true;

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
                renderPanel(input, payload?.results || []);
                if (state.pendingConfirm) {
                    state.pendingConfirm = false;
                    if (state.rows.length > 0) {
                        confirmCliente(input, 0);
                    } else {
                        applyTextSearch(input);
                    }
                }
            })
            .catch((error) => {
                if (error?.name === 'AbortError' || seq !== state.seq) {
                    return;
                }
                state.fetching = false;
                state.pendingConfirm = false;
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

    const applyTextSearch = (input) => {
        const component = livewireOf(input);
        if (!component) {
            return;
        }
        closePanel(input);
        component.call('applyReceberLocalSearch', termOf(input));
    };

    const confirmCliente = (input, index) => {
        const row = state.rows[index];
        const component = livewireOf(input);
        if (!row || !component) {
            return;
        }
        const nome = String(row.nome || '').toLocaleUpperCase('pt-BR');
        input.value = nome;
        input.setAttribute('data-confirmed-term', nome);
        state.lastTerm = fold(nome);
        closePanel(input);
        component.call('confirmReceberClienteSearch', Number(row.id));
    };

    const onInput = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-receber-search')) {
            return;
        }
        if (!pageOf(input)) {
            return;
        }

        const term = termOf(input);
        if (term === '') {
            state.lastTerm = null;
            closePanel(input);
            return;
        }

        if (!isCliente(input)) {
            closePanel(input);
            return;
        }

        const folded = fold(term);
        if (confirmedTerm(input) !== '' && folded !== confirmedTerm(input)) {
            input.setAttribute('data-confirmed-term', '');
        }

        scheduleLookup(input);
    };

    const onKeydown = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-receber-search')) {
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

        if (isCliente(input) && state.open && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            if (state.rows.length === 0) {
                return;
            }
            const delta = event.key === 'ArrowDown' ? 1 : -1;
            state.selected = Math.max(0, Math.min(state.rows.length - 1, state.selected + delta));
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

        if (!isCliente(input)) {
            applyTextSearch(input);
            return;
        }

        const term = termOf(input);
        if (term === '') {
            applyTextSearch(input);
            return;
        }

        if (state.open && state.rows.length > 0) {
            confirmCliente(input, state.selected);
            return;
        }

        if (state.fetching || waitingDebounce) {
            state.pendingConfirm = true;
            if (!state.fetching) {
                fetchLookup(input);
            }
            return;
        }

        applyTextSearch(input);
    };

    const onFocus = (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.hasAttribute('data-erp-receber-search')) {
            return;
        }
        if (!isCliente(input) || termOf(input) === '') {
            return;
        }
        const folded = fold(termOf(input));
        if (confirmedTerm(input) !== '' && folded === confirmedTerm(input)) {
            return;
        }
        scheduleLookup(input);
    };

    const onPointer = (event) => {
        const row = event.target?.closest?.('[data-receber-lookup-index]');
        if (!row) {
            return;
        }
        const host = row.closest('.erp-receber-search-lookup');
        const input = host?.parentElement?.querySelector('[data-erp-receber-search]');
        if (!input) {
            return;
        }
        const index = Number(row.getAttribute('data-receber-lookup-index'));
        if (!Number.isInteger(index)) {
            return;
        }

        if (event.type === 'dblclick') {
            event.preventDefault();
            confirmCliente(input, index);
            return;
        }

        state.selected = index;
        highlight(input);
    };

    document.addEventListener('input', onInput, true);
    document.addEventListener('keydown', onKeydown, true);
    document.addEventListener('focusin', onFocus, true);
    document.addEventListener('click', onPointer, true);
    document.addEventListener('dblclick', onPointer, true);
})();
