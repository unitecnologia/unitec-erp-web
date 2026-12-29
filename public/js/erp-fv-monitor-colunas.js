(() => {
    if (window.__erpFvMonColunasBound) {
        return;
    }

    window.__erpFvMonColunasBound = true;

    const LABELS = {
        numero_pedido: 'Nº DAV',
        numero_venda: 'Nº Pedido',
        nf_nfc: 'NF/NFC',
        situacao: 'Status',
        local: 'Local',
        cliente: 'Cliente',
        vendedor: 'Vendedor',
        data_abert: 'Data Abert.',
        data_fech: 'Data Fech.',
        sincronizado: 'Sincronizado',
        desconto: 'Desc.',
        acrescimo: 'Acre.',
        tt_bruto: 'TT Bruto',
        total: 'TT Líquido',
        meio_pgto: 'Meio Pgto',
        plataforma: 'Plataforma',
        envio: 'Env.',
        financeiro: 'Financeiro',
    };
    const EXTRA_LABELS = {
        cli_codigo: 'Código do Cliente',
        cli_fantasia: 'Nome Fantasia',
        cli_cpf_cnpj: 'CPF/CNPJ',
        cli_cidade: 'Cidade',
        cli_bairro: 'Bairro',
        cli_endereco: 'Endereço',
    };
    const COLUNAS = Object.keys(LABELS);
    const EXTRAS = Object.keys(EXTRA_LABELS);
    const TODAS = COLUNAS.concat(EXTRAS);
    const CLIENTE_MODOS = {
        nome: 'Nome',
        fantasia: 'Nome Fantasia',
        codigo: 'Código',
        cpf_cnpj: 'CPF/CNPJ',
        cidade: 'Cidade',
        bairro: 'Bairro',
        endereco: 'Endereço',
    };

    let hidden = [];
    let extras = [];
    let clienteModo = 'nome';
    let activeCol = null;
    let applyQueued = false;

    const pageEl = () => document.querySelector('.erp-fv-monitor-page');

    const hostEl = () => document.querySelector('.erp-fv-monitor-page [data-erp-fv-mon-col-hidden]');

    const menuEl = () => document.getElementById('erp-fv-mon-col-menu');

    const tableEl = () => document.querySelector('.erp-fv-monitor-page .fi-ta-table');

    const livewireFrom = (el) => {
        const root = el && el.closest ? el.closest('[wire\\:id]') : null;
        if (!root || !window.Livewire || typeof window.Livewire.find !== 'function') {
            return null;
        }

        return window.Livewire.find(root.getAttribute('wire:id'));
    };

    const normalize = (list) => {
        const saida = [];
        (Array.isArray(list) ? list : String(list || '').split(/\s+/)).forEach((coluna) => {
            const key = String(coluna || '').trim();
            if (key !== '' && COLUNAS.indexOf(key) >= 0 && saida.indexOf(key) < 0) {
                saida.push(key);
            }
        });
        if (saida.length >= COLUNAS.length) {
            saida.pop();
        }
        return saida;
    };

    const normalizeExtras = (list) => {
        const saida = [];
        (Array.isArray(list) ? list : String(list || '').split(/\s+/)).forEach((coluna) => {
            const key = String(coluna || '').trim();
            if (key !== '' && EXTRAS.indexOf(key) >= 0 && saida.indexOf(key) < 0) {
                saida.push(key);
            }
        });
        return saida;
    };

    const normalizeClienteModo = (modo) => {
        const key = String(modo || '').trim();
        return Object.prototype.hasOwnProperty.call(CLIENTE_MODOS, key) ? key : 'nome';
    };

    const isExtra = (col) => EXTRAS.indexOf(col) >= 0;

    const extraVisivel = (col) => extras.indexOf(col) >= 0;

    const colunaOculta = (col) => (isExtra(col) ? !extraVisivel(col) : hidden.indexOf(col) >= 0);

    const readHost = () => {
        const host = hostEl();
        hidden = normalize(host ? host.getAttribute('data-erp-fv-mon-col-hidden') : '');
        extras = normalizeExtras(host ? host.getAttribute('data-erp-fv-mon-col-extras') : '');
        clienteModo = normalizeClienteModo(host ? host.getAttribute('data-erp-fv-mon-cli-modo') : 'nome');
    };

    const writeHost = () => {
        const host = hostEl();
        if (host) {
            host.setAttribute('data-erp-fv-mon-col-hidden', hidden.join(' '));
            host.setAttribute('data-erp-fv-mon-col-extras', extras.join(' '));
            host.setAttribute('data-erp-fv-mon-cli-modo', clienteModo);
        }
    };

    const visiveis = () => COLUNAS.filter((coluna) => hidden.indexOf(coluna) < 0).concat(extras);

    const applyHidden = () => {
        const page = pageEl();
        const table = tableEl();
        if (!page || !table) {
            return;
        }

        TODAS.forEach((coluna) => {
            const ocultar = colunaOculta(coluna);
            page.querySelectorAll('[data-erp-fv-mon-col="' + coluna + '"]').forEach((el) => {
                const cell = el.closest('th, td') || el;
                cell.classList.toggle('erp-fv-mon-col-hidden', ocultar);
            });
            page.querySelectorAll('.fi-ta-header-cell-' + coluna + ', .fi-ta-cell-' + coluna).forEach((el) => {
                el.classList.toggle('erp-fv-mon-col-hidden', ocultar);
            });
        });

        table.style.minWidth = (hidden.length > 0 || extras.length < EXTRAS.length) ? '0' : '';
        table.style.width = '100%';
        table.style.removeProperty('max-width');
        applyClienteMode();

        if (typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(() => {
                window.dispatchEvent(new Event('resize'));
            });
        }
    };

    const queueApply = () => {
        if (applyQueued) {
            return;
        }
        applyQueued = true;
        window.requestAnimationFrame(() => {
            applyQueued = false;
            applyHidden();
        });
    };

    const persist = () => {
        const page = pageEl();
        const wire = livewireFrom(page);
        if (!wire || typeof wire.call !== 'function') {
            return;
        }
        wire.call('salvarMonitorGridColunas', hidden, clienteModo, extras);
    };

    const persistPadrao = () => {
        const page = pageEl();
        const wire = livewireFrom(page);
        if (!wire || typeof wire.call !== 'function') {
            return;
        }
        wire.call('restaurarMonitorGridColunasPadrao');
    };

    const setHeaderLabel = (th, text) => {
        if (!th) {
            return;
        }
        th.setAttribute('title', text);
        const tooltip = th.querySelector('.fi-ta-header-cell-tooltip');
        if (tooltip) {
            tooltip.textContent = text;
            return;
        }
        const sortBtn = th.querySelector('.fi-ta-header-cell-sort-btn');
        if (sortBtn) {
            const textNode = Array.from(sortBtn.childNodes).find((node) => node.nodeType === 3 && String(node.textContent || '').trim() !== '');
            if (textNode) {
                textNode.textContent = text;
                return;
            }
        }
        const textNode = Array.from(th.childNodes).find((node) => node.nodeType === 3 && String(node.textContent || '').trim() !== '');
        if (textNode) {
            textNode.textContent = text;
        }
    };

    const applyClienteMode = () => {
        const page = pageEl();
        if (!page) {
            return;
        }
        const label = CLIENTE_MODOS[clienteModo] || CLIENTE_MODOS.nome;
        const th = page.querySelector('.fi-ta-table thead th[data-erp-fv-mon-col="cliente"], .fi-ta-table thead .fi-ta-header-cell-cliente');
        setHeaderLabel(th, label);
        page.querySelectorAll('[data-erp-fv-mon-cli]').forEach((el) => {
            const valor = String(el.getAttribute('data-' + clienteModo) || '').trim();
            const texto = valor !== '' ? valor : '—';
            el.textContent = texto;
            el.setAttribute('title', texto);
        });
    };

    const setClienteModo = (modo) => {
        const next = normalizeClienteModo(modo);
        if (next === clienteModo) {
            return;
        }
        clienteModo = next;
        writeHost();
        applyClienteMode();
        const page = pageEl();
        if (page && window.ErpGridSort && typeof window.ErpGridSort.applyAll === 'function') {
            window.ErpGridSort.applyAll(page);
        }
        persist();
    };

    const hideMenu = () => {
        const menu = menuEl();
        if (!menu) {
            return;
        }
        menu.hidden = true;
        activeCol = null;
    };

    const extrasDisponiveis = () => EXTRAS.filter((coluna) => extras.indexOf(coluna) < 0);

    const renderAddPanel = (menu) => {
        const panel = menu.querySelector('[data-erp-fv-mon-col-add-panel]');
        if (!panel) {
            return;
        }
        const disponiveis = extrasDisponiveis();
        panel.hidden = disponiveis.length === 0;
        panel.querySelectorAll('[data-erp-fv-mon-col-add]').forEach((btn) => {
            const coluna = btn.getAttribute('data-erp-fv-mon-col-add') || '';
            btn.hidden = disponiveis.indexOf(coluna) < 0;
        });
    };

    const renderRestore = (menu) => {
        const list = menu.querySelector('[data-erp-fv-mon-col-restore-list]');
        if (!list) {
            return;
        }
        list.innerHTML = hidden.map((coluna) => (
            '<button type="button" role="menuitem" data-erp-fv-mon-col-restore="' + coluna + '">Exibir coluna '
            + (LABELS[coluna] || coluna) + '</button>'
        )).join('');
        if (hidden.length > 1) {
            list.innerHTML += '<button type="button" role="menuitem" data-erp-fv-mon-col-restore-all="1">Exibir todas as colunas</button>';
        }
    };

    const positionMenu = (event, menu) => {
        const pad = 6;
        const width = menu.offsetWidth || 188;
        const height = menu.offsetHeight || 96;
        let left = event.clientX;
        let top = event.clientY;
        if (left + width + pad > window.innerWidth) {
            left = window.innerWidth - width - pad;
        }
        if (top + height + pad > window.innerHeight) {
            top = window.innerHeight - height - pad;
        }
        menu.style.left = Math.max(pad, left) + 'px';
        menu.style.top = Math.max(pad, top) + 'px';
    };

    const showMenu = (event, col) => {
        const menu = menuEl();
        if (!menu || TODAS.indexOf(col) < 0) {
            return;
        }

        activeCol = col;
        const hideBtn = menu.querySelector('[data-erp-fv-mon-col-hide]');
        if (hideBtn) {
            hideBtn.hidden = colunaOculta(col) || visiveis().length <= 1;
        }
        const cliPanel = menu.querySelector('[data-erp-fv-mon-cli-panel]');
        if (cliPanel) {
            cliPanel.hidden = col !== 'cliente';
            cliPanel.querySelectorAll('[data-erp-fv-mon-cli-modo]').forEach((btn) => {
                const on = btn.getAttribute('data-erp-fv-mon-cli-modo') === clienteModo;
                btn.classList.toggle('is-active', on);
                btn.setAttribute('aria-checked', on ? 'true' : 'false');
            });
        }
        renderAddPanel(menu);
        renderRestore(menu);
        menu.hidden = false;
        positionMenu(event, menu);
    };

    const hideColumn = (col) => {
        if (TODAS.indexOf(col) < 0 || colunaOculta(col) || visiveis().length <= 1) {
            return;
        }
        if (isExtra(col)) {
            extras = extras.filter((item) => item !== col);
        } else {
            hidden = normalize(hidden.concat([col]));
        }
        writeHost();
        applyHidden();
        persist();
    };

    const addColumn = (col) => {
        if (!isExtra(col) || extraVisivel(col)) {
            return;
        }
        extras = normalizeExtras(extras.concat([col]));
        writeHost();
        applyHidden();
        persist();
    };

    const restoreColumn = (col) => {
        hidden = hidden.filter((item) => item !== col);
        writeHost();
        applyHidden();
        persist();
    };

    const restoreAll = () => {
        hidden = [];
        writeHost();
        applyHidden();
        persist();
    };

    const restoreWidths = () => {
        const page = pageEl();
        const table = tableEl();
        if (!page || !table) {
            return;
        }
        table.style.removeProperty('width');
        table.style.removeProperty('min-width');
        table.style.removeProperty('max-width');
        page.querySelectorAll('.fi-ta-table thead th, .fi-ta-table tbody td').forEach((cell) => {
            cell.style.removeProperty('width');
            cell.style.removeProperty('min-width');
            cell.style.removeProperty('max-width');
        });
        page.querySelectorAll('.fi-ta-table col').forEach((col) => {
            col.style.removeProperty('width');
            col.style.removeProperty('min-width');
            col.style.removeProperty('max-width');
        });
    };

    const restoreDefault = () => {
        hidden = [];
        extras = [];
        clienteModo = 'nome';
        writeHost();
        restoreWidths();
        applyHidden();
        const page = pageEl();
        if (page && window.ErpGridSort && typeof window.ErpGridSort.applyAll === 'function') {
            window.ErpGridSort.applyAll(page);
        }
        persistPadrao();
    };

    document.addEventListener('contextmenu', (event) => {
        const th = event.target && event.target.closest
            ? event.target.closest('.erp-fv-monitor-page .fi-ta-table thead th')
            : null;
        if (!th) {
            return;
        }
        const col = th.getAttribute('data-erp-fv-mon-col')
            || th.querySelector('[data-erp-fv-mon-col]')?.getAttribute('data-erp-fv-mon-col')
            || '';
        if (TODAS.indexOf(col) < 0) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        showMenu(event, col);
    }, true);

    document.addEventListener('click', (event) => {
        const menu = menuEl();
        if (!menu || menu.hidden) {
            return;
        }

        const hideBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-col-hide]')
            : null;
        const restoreBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-col-restore]')
            : null;
        const restoreAllBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-col-restore-all]')
            : null;
        const modoBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-cli-modo]')
            : null;
        const addBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-col-add]')
            : null;
        const restoreDefaultBtn = event.target && event.target.closest
            ? event.target.closest('#erp-fv-mon-col-menu [data-erp-fv-mon-col-restore-default]')
            : null;

        if (restoreDefaultBtn) {
            event.preventDefault();
            event.stopPropagation();
            hideMenu();
            restoreDefault();
            return;
        }

        if (addBtn && !addBtn.hidden) {
            event.preventDefault();
            event.stopPropagation();
            addColumn(addBtn.getAttribute('data-erp-fv-mon-col-add'));
            renderAddPanel(menu);
            const hideBtnNow = menu.querySelector('[data-erp-fv-mon-col-hide]');
            if (hideBtnNow && activeCol) {
                hideBtnNow.hidden = colunaOculta(activeCol) || visiveis().length <= 1;
            }
            return;
        }

        if (hideBtn || restoreBtn || restoreAllBtn || modoBtn) {
            event.preventDefault();
            event.stopPropagation();
            const col = activeCol;
            hideMenu();
            if (modoBtn) {
                setClienteModo(modoBtn.getAttribute('data-erp-fv-mon-cli-modo'));
                return;
            }
            if (hideBtn && col) {
                hideColumn(col);
                return;
            }
            if (restoreBtn) {
                restoreColumn(restoreBtn.getAttribute('data-erp-fv-mon-col-restore'));
                return;
            }
            restoreAll();
            return;
        }

        if (!menu.contains(event.target)) {
            hideMenu();
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        const menu = menuEl();
        if (!menu || menu.hidden || event.key !== 'Escape') {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        hideMenu();
    }, true);

    document.addEventListener('scroll', hideMenu, true);

    document.addEventListener('livewire:navigated', () => {
        hideMenu();
        readHost();
        queueApply();
    });

    const bindLivewire = () => {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function' || window.__erpFvMonColunasLivewire) {
            return;
        }
        window.__erpFvMonColunasLivewire = true;
        window.Livewire.hook('morphed', () => {
            if (pageEl()) {
                queueApply();
            }
        });
    };

    document.addEventListener('livewire:init', bindLivewire);
    bindLivewire();
    readHost();
    queueApply();
})();
