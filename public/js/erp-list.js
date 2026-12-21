window.__erpListConfigs = window.__erpListConfigs || [];
window.__erpListConfigByClass = window.__erpListConfigByClass || {};

document.addEventListener('DOMContentLoaded', () => window.initErpListPages());
document.addEventListener('livewire:navigated', () => {
    window.__erpListNavVisit = (window.__erpListNavVisit || 0) + 1;
    // Navigate pode disparar antes do script inline empilhar a config — adia um tick.
    queueMicrotask(() => window.initErpListPages());
    setTimeout(() => window.initErpListPages(), 0);
});

/**
 * Chamado pelo list-scripts (e pela fila) para registrar e ligar a lista na hora.
 */
window.registerErpListConfig = function registerErpListConfig(config) {
    if (! config || ! config.pageClass) {
        return;
    }

    window.__erpListConfigByClass[config.pageClass] = config;
    initErpListPage(config);
};

window.initErpListPages = function initErpListPages() {
    const pending = window.__erpListConfigs || [];

    pending.forEach((config) => {
        window.registerErpListConfig(config);
    });

    window.__erpListConfigs = [];

    // Re-liga páginas já conhecidas (ex.: navigate trocou o DOM e o dataset sumiu).
    Object.values(window.__erpListConfigByClass || {}).forEach((config) => {
        initErpListPage(config);
    });
};

function erpListClassTokens(pageClass) {
    return String(pageClass || '').trim().split(/\s+/).filter(Boolean);
}

function erpListPageSelector(pageClass) {
    const tokens = erpListClassTokens(pageClass);

    if (tokens.length === 0) {
        return '';
    }

    return '.' + tokens.join('.');
}

function erpListPageHasClass(page, pageClass) {
    const tokens = erpListClassTokens(pageClass);

    return tokens.length > 0 && tokens.every((token) => page?.classList?.contains(token));
}

function initErpListPage(config) {
    const pageClass = config.pageClass;

    if (! pageClass) {
        return;
    }

    const page = document.querySelector(erpListPageSelector(pageClass));

    if (! page) {
        return;
    }

    bindRowSelection(page, config);
    ensureKeyboardShortcutsBound();
    focusErpListSearchOnOpen(page, config);

    if (typeof initErpDatepickers === 'function') {
        initErpDatepickers(page);
    }
}

function focusErpListSearchOnOpen(page, config) {
    if (config.focusSearchOnOpen !== true || ! config.searchInput) {
        return;
    }

    const visit = window.__erpListNavVisit || 0;
    const key = String(config.pageClass || '') + ':' + visit;

    if (page.dataset.erpListSearchFocused === key) {
        return;
    }

    page.dataset.erpListSearchFocused = key;

    const focusInput = () => {
        if (! page.isConnected || page.dataset.erpListSearchFocused !== key) {
            return;
        }

        const input = page.querySelector(config.searchInput);

        if (! (input instanceof HTMLInputElement) || input.disabled) {
            return;
        }

        const active = document.activeElement;

        if (
            active instanceof HTMLElement
            && active !== input
            && active !== document.body
            && active !== document.documentElement
            && page.contains(active)
        ) {
            return;
        }

        input.removeAttribute('readonly');
        input.focus({ preventScroll: true });
    };

    focusInput();
    setTimeout(focusInput, 60);
    setTimeout(focusInput, 220);
}

function bindRowSelection(page, config) {
    page.dataset.erpListDblEdit = config.doubleClickEdit === false ? '0' : '1';
    page.dataset.erpListPageClass = config.pageClass || '';

    if (page.dataset.erpListDblBound === '1') {
        return;
    }

    page.dataset.erpListDblBound = '1';

    // Destaque visual no cliente (highlightRecord usa skipRender e não remonta a grade).
    // Não competir com wire:click do olho/botões (capture dispara highlightRecord em paralelo).
    // Monitor: 1 clique = azul claro + detalhe; duplo = toggle checkbox (azul forte).
    if (config.rowSelection !== false) {
        page.addEventListener('click', (event) => {
            if (isErpListInteractiveTarget(event.target)) {
                return;
            }

            const row = event.target.closest('.fi-ta-row');

            if (! isDataRow(page, row)) {
                return;
            }

            selectErpListRow(page, row);
            syncHighlightToLivewire(page, row);
        }, true);
    } else if (config.monitorRowClicks) {
        page.addEventListener('click', (event) => {
            if (isErpListInteractiveTarget(event.target)) {
                return;
            }

            const row = event.target.closest('.fi-ta-row');

            if (! isDataRow(page, row)) {
                return;
            }

            focusMonitorRow(page, row);
            syncHighlightToLivewire(page, row);
        }, true);

        // Checkbox: wire:click usa skipRender — atualiza classes no cliente (antes era Alpine/linha).
        page.addEventListener('click', (event) => {
            const check = event.target;
            if (! (check instanceof HTMLInputElement) || ! check.classList.contains('erp-fv-mon__check')) {
                return;
            }

            const row = check.closest('.fi-ta-row');
            if (! row) {
                return;
            }

            // checked já refletiu o clique nativo antes deste bubble/capture.
            queueMicrotask(() => {
                row.classList.toggle('erp-row-selected', check.checked);
                row.classList.add('erp-row-focus');
                page.querySelectorAll('.fi-ta-row.erp-row-focus').forEach((r) => {
                    if (r !== row) {
                        r.classList.remove('erp-row-focus');
                    }
                });
            });
        }, true);

        page.addEventListener('dblclick', (event) => {
            if (isErpListInteractiveTarget(event.target)) {
                return;
            }

            const row = event.target.closest('.fi-ta-row');

            if (! isDataRow(page, row)) {
                return;
            }

            focusMonitorRow(page, row);

            const check = row.querySelector('input.erp-fv-mon__check');

            if (check instanceof HTMLInputElement) {
                // Reusa o wire:click do checkbox (alternarSelecionado + skipRender).
                check.click();
            }
        });

        return;
    }

    page.addEventListener('dblclick', (event) => {
        if (page.dataset.erpListDblEdit === '0') {
            return;
        }

        if (isErpListInteractiveTarget(event.target)) {
            return;
        }

        const row = event.target.closest('.fi-ta-row');

        if (! isDataRow(page, row)) {
            return;
        }

        const pageConfig = resolvePageConfig(page);

        if (! pageConfig?.edit) {
            return;
        }

        selectErpListRow(page, row);

        const recordKey = getRecordKeyFromRow(row);
        const editUrl = typeof pageConfig.editUrl === 'string' ? pageConfig.editUrl : '';

        // Produtos: abre a edição na hora, sem esperar highlightRecord nem editProduct.
        if (recordKey && editUrl.includes('__RECORD__')) {
            let target = editUrl.split('__RECORD__').join(encodeURIComponent(recordKey));

            if (
                erpListPageHasClass(page, 'erp-produtos-page')
                && ! page.classList.contains('erp-pdv-embed')
                && typeof window.__erpProdutosEditUrlWithReturn === 'function'
            ) {
                target = window.__erpProdutosEditUrlWithReturn(target);
            }

            window.location.assign(target);

            return;
        }

        const component = getLivewireComponent(page);

        if (! component) {
            return;
        }

        if (recordKey) {
            Promise.resolve(component.call('highlightRecord', recordKey))
                .then(() => component.call(pageConfig.edit))
                .catch(() => component.call(pageConfig.edit));

            return;
        }

        component.call(pageConfig.edit);
    });
}

function isErpListInteractiveTarget(target) {
    if (! (target instanceof Element)) {
        return false;
    }

    // Controles reais (olho, actions, inputs). Célula/linha Filament NÃO é interativa:
    // button.fi-ta-col e wire:click de highlightRecord/mountTableAction são a seleção da linha.
    const el = target.closest([
        '.erp-compras__eye-btn',
        '.erp-orcamentos__eye-btn',
        '.erp-vendas__eye-btn',
        '.erp-caixa__eye-btn',
        '.fi-ta-actions',
        'input',
        'select',
        'textarea',
        'a[href]',
        'button',
        '[role="button"]',
        '[wire\\:click]',
    ].join(', '));

    if (! el) {
        return false;
    }

    if (el.classList.contains('fi-ta-col') || el.matches('.fi-ta-col, button.fi-ta-col')) {
        return false;
    }

    const wireClick = el.getAttribute('wire:click') || '';
    if (
        wireClick.includes('mountTableAction')
        || wireClick.includes('highlightRecord')
        || el.classList.contains('fi-ta-record-content')
    ) {
        return false;
    }

    return true;
}

function syncHighlightToLivewire(page, row) {
    const recordKey = getRecordKeyFromRow(row);

    if (! recordKey) {
        return;
    }

    const component = getLivewireComponent(page);

    if (! component) {
        return;
    }

    try {
        const osMeta = collectErpOsRowMeta(page, row);

        if (osMeta) {
            component.call('highlightRecord', recordKey, osMeta);
        } else {
            component.call('highlightRecord', recordKey);
        }
    } catch (_) {
        // Filament recordAction ainda pode completar o highlight.
    }
}

/**
 * Meta da linha de OS (classes da grade) para a barra de ações — evita SQL no render do pai.
 */
function collectErpOsRowMeta(page, row) {
    if (! page || ! row || ! erpListPageHasClass(page, 'erp-os-page')) {
        return null;
    }

    const fromAttr = row.getAttribute('data-erp-os-meta');

    if (fromAttr) {
        try {
            const parsed = JSON.parse(fromAttr);

            if (parsed && typeof parsed === 'object') {
                return parsed;
            }
        } catch (_) {
            // fallback pelas classes
        }
    }

    return {
        faturada: row.classList.contains('erp-os-row--faturada'),
        nfse_pendente: row.classList.contains('erp-os-row--nfse-pendente'),
        nfse_cliente_incompleto: row.classList.contains('erp-os-row--nfse-cliente-incompleto'),
        nfe_pendente: row.classList.contains('erp-os-row--nfe-pendente'),
        nfe_cliente_incompleto: row.classList.contains('erp-os-row--nfe-cliente-incompleto'),
        nfce_pendente: row.classList.contains('erp-os-row--nfce-pendente'),
    };
}

function selectErpListRow(page, row) {
    page.querySelectorAll('.fi-ta-row.erp-row-selected').forEach((selected) => {
        selected.classList.remove('erp-row-selected');
    });

    row.classList.add('erp-row-selected');

    document.querySelectorAll('[data-erp-disable-on-row]').forEach((button) => {
        const classes = String(button.dataset.erpDisableOnRow || '')
            .split(/\s+/)
            .filter(Boolean);
        button.disabled = classes.some((cls) => row.classList.contains(cls));
    });

    document.querySelectorAll('[data-erp-enable-on-row]').forEach((button) => {
        const classes = String(button.dataset.erpEnableOnRow || '')
            .split(/\s+/)
            .filter(Boolean);
        button.disabled = classes.length > 0 && ! classes.some((cls) => row.classList.contains(cls));
    });

    document.querySelectorAll('[data-erp-warn-on-row]').forEach((button) => {
        const classes = String(button.dataset.erpWarnOnRow || '')
            .split(/\s+/)
            .filter(Boolean);
        button.classList.toggle(
            'is-warning',
            classes.length > 0 && classes.some((cls) => row.classList.contains(cls)),
        );
    });
}

/** Monitor: azul claro na linha focada; não remove erp-row-selected das marcadas. */
function focusMonitorRow(page, row) {
    page.querySelectorAll('.fi-ta-row.erp-row-focus').forEach((focused) => {
        if (focused !== row) {
            focused.classList.remove('erp-row-focus');
        }
    });

    row.classList.add('erp-row-focus');
}

function getRecordKeyFromRow(row) {
    if (! row) {
        return null;
    }

    const wireKey = row.getAttribute('wire:key') || '';
    const match = wireKey.match(/\.table\.records\.(.+)$/)
        || wireKey.match(/records\.([^.]+)$/)
        || wireKey.match(/record-([^-]+(?:-[^-]+)*)-/);

    if (match?.[1]) {
        return match[1];
    }

    const recordKey = row.getAttribute('data-record-key')
        || row.dataset?.recordKey
        || row.getAttribute('x-sortable-item');

    return recordKey || null;
}

function resolvePageConfig(page) {
    const pageClass = page?.dataset?.erpListPageClass
        || Object.keys(window.__erpListConfigByClass || {}).find((cls) => erpListPageHasClass(page, cls));

    if (! pageClass) {
        return null;
    }

    return window.__erpListConfigByClass[pageClass] || null;
}

const ERP_LIST_KEYS_VERSION = 2;

function ensureKeyboardShortcutsBound() {
    // wire:navigate pode recarregar este arquivo sem limpar o listener antigo.
    if (window.__erpListKeysVersion === ERP_LIST_KEYS_VERSION && window.__erpListKeysBound === true) {
        return;
    }

    if (typeof window.__erpListKeysHandler === 'function') {
        document.removeEventListener('keydown', window.__erpListKeysHandler);
    }

    window.__erpListKeysVersion = ERP_LIST_KEYS_VERSION;
    window.__erpListKeysBound = true;

    window.__erpListKeysHandler = (event) => {
        const activePage = document.querySelector('.erp-list-page');

        if (! activePage) {
            return;
        }

        const config = resolvePageConfig(activePage)
            || Object.values(window.__erpListConfigByClass || {}).find((cfg) => {
                return cfg.pageClass && erpListPageHasClass(activePage, cfg.pageClass);
            });

        if (! config) {
            return;
        }

        // Modal de lançamento / confirmação da NF-e e cadastro de Contador: atalhos da lista não devem rodar.
        if (document.querySelector('.erp-nfe-lancamento-modal, .erp-nfse-lancamento-modal, .erp-nfse-cancelar-modal, .erp-nfe-item-delete-modal, .erp-contador-form-modal, .erp-pagar-form-modal, .erp-pagar-baixa-modal, .erp-pagar-confirm-modal, .erp-receber-form-modal, .erp-aviso-modal, .erp-devcompra-lancamento-modal, .erp-orc-email-modal.is-visible, .erp-orc-print-modal, .erp-contas-caixa-modal, .erp-plano-conta-confirm, .erp-os-confirm-modal, .erp-nfce-regularizacao-modal')) {
            return;
        }

        if (config.blockingSelector && document.querySelector(config.blockingSelector)) {
            // Modal da tela trata as próprias teclas; só evita F5 recarregar / F-keys do navegador.
            if (/^F([1-9]|1[01])$/.test(event.key)) {
                event.preventDefault();
            }

            return;
        }

        if (config.singleFlight && event.repeat && /^F\d{1,2}$|^Delete$/.test(event.key)) {
            event.preventDefault();

            return;
        }

        if (
            event.target instanceof Element
            && event.target.matches('input, textarea, select, [contenteditable="true"]')
        ) {
            const searchFocusKey = config.searchFocusKey ?? 'F6';

            if (event.key !== searchFocusKey) {
                return;
            }
        }

        // Link SPA (wire:navigate): atalho clica o mesmo controle visual — sem /livewire/update.
        const keyedControl = activePage.querySelector(`[data-erp-key="${event.key}"]`);

        if (keyedControl instanceof HTMLButtonElement && keyedControl.disabled) {
            event.preventDefault();

            return;
        }

        if (
            keyedControl instanceof HTMLElement
            && (
                keyedControl.getAttribute('data-erp-spa-nav') === '1'
                || keyedControl.hasAttribute('wire:navigate')
                || (keyedControl instanceof HTMLAnchorElement && keyedControl.getAttribute('href'))
            )
        ) {
            event.preventDefault();
            keyedControl.click();

            return;
        }

        const component = getLivewireComponent(activePage);

        if (! component) {
            return;
        }

        if (event.key === 'Delete' && config.delete) {
            event.preventDefault();
            component.call(config.delete);

            return;
        }

        const searchFocusKey = config.searchFocusKey ?? 'F6';

        if (event.key === searchFocusKey && config.searchInput) {
            event.preventDefault();
            activePage.querySelector(config.searchInput)?.focus();

            return;
        }

        const extra = config.extraKeys?.[event.key];

        const defaultKeys = {
            F2: config.create,
            F3: config.edit,
            F5: config.refresh,
        };

        if (event.key === 'F5') {
            const printButton = activePage.querySelector('[data-erp-print-nota]');

            if (printButton) {
                event.preventDefault();
                printButton.click();

                return;
            }
        }

        const method = extra?.method
            ?? defaultKeys[event.key];

        if (! method) {
            return;
        }

        event.preventDefault();

        // Cadastro principal de produtos: F3 leva o contexto da grade (pesquisa/página).
        if (
            event.key === 'F3'
            && erpListPageHasClass(activePage, 'erp-produtos-page')
            && ! activePage.classList.contains('erp-pdv-embed')
            && typeof config.editUrl === 'string'
            && config.editUrl.includes('__RECORD__')
        ) {
            const selected = activePage.querySelector('.fi-ta-row.erp-row-selected');
            const recordKey = getRecordKeyFromRow(selected);

            if (recordKey) {
                let target = config.editUrl.split('__RECORD__').join(encodeURIComponent(recordKey));

                if (typeof window.__erpProdutosEditUrlWithReturn === 'function') {
                    target = window.__erpProdutosEditUrlWithReturn(target);
                }

                window.location.assign(target);

                return;
            }
        }

        // Abre o shell do envio na hora (antes do roundtrip Livewire).
        if (method === 'openEmailModal' && typeof window.__erpOsShowEmailModalShell === 'function') {
            window.__erpOsShowEmailModalShell();
        }

        if (config.singleFlight) {
            const inFlight = (window.__erpListInFlight ??= new Set());

            if (inFlight.has(method)) {
                return;
            }

            inFlight.add(method);
            const release = () => inFlight.delete(method);

            try {
                Promise.resolve(extra?.params ? component.call(method, ...extra.params) : component.call(method))
                    .then(release, release);
            } catch (error) {
                release();
                throw error;
            }

            return;
        }

        if (extra?.params) {
            component.call(method, ...extra.params);
        } else {
            component.call(method);
        }
    };

    document.addEventListener('keydown', window.__erpListKeysHandler);
}

function isDataRow(page, row) {
    if (! row || ! page.contains(row)) {
        return false;
    }

    return ! row.classList.contains('fi-ta-row-not-reorderable')
        && ! row.classList.contains('fi-ta-group-header-row')
        && ! row.classList.contains('fi-ta-summary-row');
}

function getLivewireComponent(page) {
    const componentEl = page.closest('[wire\\:id]');

    if (! componentEl || ! window.Livewire) {
        return null;
    }

    return window.Livewire.find(componentEl.getAttribute('wire:id')) ?? null;
}

// Se este arquivo carregar DEPOIS do push inline (navigate a partir do dashboard),
// processa a fila imediatamente.
window.initErpListPages();
