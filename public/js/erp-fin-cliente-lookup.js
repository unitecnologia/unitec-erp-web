/**
 * Pesquisa flutuante de cliente no fechamento (GET + DOM).
 * Usado pela Tela de Vendas e pelo PDV — setas locais, Enter/Esc, sem remorph.
 */
(function () {
    'use strict';

    const instances = Object.create(null);

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function findLivewireNear(el) {
        const host = el?.closest?.('[wire\\:id]');

        if (host && window.Livewire) {
            try {
                return window.Livewire.find(host.getAttribute('wire:id'));
            } catch (e) {
                // fall through
            }
        }

        if (window.Livewire?.all) {
            try {
                const all = window.Livewire.all();

                return all && all.length ? all[0] : null;
            } catch (e) {
                return null;
            }
        }

        return null;
    }

    function createInstance(cfg) {
        let timer = null;
        let abort = null;
        let seq = 0;
        let selectedIndex = 0;

        function input() {
            return document.getElementById(cfg.inputId);
        }

        function root() {
            return document.getElementById(cfg.rootId);
        }

        function lookupUrl() {
            const el = input();
            const wrap = el?.closest?.('[' + cfg.urlAttr + ']');

            return wrap?.getAttribute(cfg.urlAttr)
                || el?.getAttribute(cfg.urlAttr)
                || cfg.fallbackUrl;
        }

        function close() {
            const rootEl = root();
            const inputEl = input();

            if (rootEl) {
                rootEl.innerHTML = '';
            }

            selectedIndex = 0;

            if (inputEl) {
                inputEl.setAttribute('aria-expanded', 'false');
            }
        }

        function buttons() {
            return Array.from(document.querySelectorAll('#' + cfg.sugestoesId + ' [role="option"]'));
        }

        function isOpen() {
            return buttons().length > 0;
        }

        function mark(index) {
            const list = buttons();

            if (! list.length) {
                return;
            }

            selectedIndex = Math.max(0, Math.min(list.length - 1, index));

            list.forEach((btn, i) => {
                const on = i === selectedIndex;
                btn.classList.toggle('is-selected', on);
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
            });

            list[selectedIndex]?.scrollIntoView({ block: 'nearest' });
        }

        function render(rows) {
            const rootEl = root();
            const inputEl = input();

            if (! rootEl) {
                return;
            }

            if (! rows.length) {
                rootEl.innerHTML = '';
                if (inputEl) {
                    inputEl.setAttribute('aria-expanded', 'false');
                }

                return;
            }

            const items = rows.map((row, index) => {
                const selected = index === 0 ? ' is-selected' : '';
                const docTipo = String(row.doc_tipo || '');
                const docClass = docTipo === 'cnpj'
                    ? ' is-cnpj'
                    : (docTipo === 'cpf' ? ' is-cpf' : (row.cpf_cnpj ? '' : ' is-empty'));
                const vencClass = row.tem_vencidas ? ' is-vencido' : '';

                return '<li role="presentation">'
                    + '<button type="button" id="' + cfg.optionIdPrefix + index + '"'
                    + ' role="option" data-id="' + escapeHtml(row.id) + '"'
                    + ' ' + cfg.optionIndexAttr + '="' + index + '"'
                    + ' aria-selected="' + (index === 0 ? 'true' : 'false') + '"'
                    + ' class="' + selected.trim() + '">'
                    + '<span class="erp-fv-fin__suggest-code">' + escapeHtml(row.codigo) + '</span>'
                    + '<span class="erp-fv-fin__suggest-nome">' + escapeHtml(row.nome) + '</span>'
                    + '<span class="erp-fv-fin__suggest-credito">'
                    + '<span class="erp-fv-fin__suggest-cred erp-fv-fin__suggest-cred--lim">Lim '
                    + escapeHtml(row.limite || '0,00') + '</span>'
                    + '<span class="erp-fv-fin__suggest-cred erp-fv-fin__suggest-cred--util">Util '
                    + escapeHtml(row.utilizado || '0,00') + '</span>'
                    + '<span class="erp-fv-fin__suggest-cred erp-fv-fin__suggest-cred--venc'
                    + vencClass + '">Venc ' + escapeHtml(row.vencidas || '0,00') + '</span>'
                    + '</span>'
                    + '<span class="erp-fv-fin__suggest-doc' + docClass + '">'
                    + escapeHtml(row.cpf_cnpj || '') + '</span>'
                    + '</button></li>';
            }).join('');

            rootEl.innerHTML = '<ul id="' + cfg.sugestoesId + '"'
                + ' class="erp-fv-fin__suggest erp-fv-fin__suggest--cliente"'
                + ' role="listbox" aria-label="Clientes encontrados">'
                + items
                + '</ul>';

            selectedIndex = 0;

            if (inputEl) {
                inputEl.setAttribute('aria-expanded', 'true');
            }
        }

        function schedule(value, delayMs, force) {
            const term = String(value || '').trim();
            const inputEl = input();
            const committed = String(inputEl?.getAttribute(cfg.committedAttr) || '').trim();

            window.clearTimeout(timer);

            if (abort) {
                abort.abort();
                abort = null;
            }

            if (term === '') {
                close();

                return;
            }

            if (! force && term.toUpperCase() === committed.toUpperCase()) {
                close();

                return;
            }

            timer = window.setTimeout(() => {
                fetchLookup(term);
            }, delayMs === undefined ? 180 : delayMs);
        }

        function fetchLookup(term) {
            const mySeq = ++seq;
            const params = new URLSearchParams();
            params.set('q', term);

            abort = new AbortController();

            fetch(lookupUrl() + '?' + params.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: abort.signal,
            }).then((response) => {
                if (! response.ok) {
                    throw new Error('fin-cli-lookup ' + response.status);
                }

                return response.json();
            }).then((payload) => {
                if (mySeq !== seq) {
                    return;
                }

                const typed = String(input()?.value || '').trim();

                if (typed !== String(payload.term || '').trim()) {
                    return;
                }

                render(Array.isArray(payload.results) ? payload.results : []);
            }).catch((error) => {
                if (error?.name === 'AbortError') {
                    return;
                }
            });
        }

        function selecionar(id) {
            const component = findLivewireNear(input());

            if (! component || ! id) {
                return;
            }

            close();
            component.call(cfg.selectMethod, Number(id));
        }

        function sync(value) {
            const inputEl = input();
            const text = value == null ? '' : String(value);

            if (inputEl) {
                inputEl.value = text;
                inputEl.setAttribute(cfg.committedAttr, text);
            }

            close();
        }

        function looksLikeDocumento(term) {
            const raw = String(term || '').trim();

            if (raw === '' || /[A-Za-zÀ-ÿ]/.test(raw)) {
                return false;
            }

            const digits = raw.replace(/\D/g, '');

            return digits.length === 11 || digits.length === 14;
        }

        function holdRestoreAtivo() {
            if (cfg.key === 'pdv') {
                return !! (
                    window.erpPdvFinClienteHoldRestore
                    || document.getElementById('erp-pdv-finalizar-cadastro-title')
                );
            }

            if (cfg.key === 'fv') {
                return !! (
                    window.erpFvFinClienteHoldRestore
                    || document.getElementById('erp-fv-fin-cadastro-title')
                );
            }

            return false;
        }

        function pesquisarDocumento(term) {
            const component = findLivewireNear(input());

            if (! component) {
                restore();

                return;
            }

            if (cfg.key === 'pdv') {
                window.erpPdvFinClienteHoldRestore = true;
            } else if (cfg.key === 'fv') {
                window.erpFvFinClienteHoldRestore = true;
            }

            close();
            component.call('pesquisarClienteFinalizarPorDocumento', String(term || '').trim());
        }

        function restore() {
            const inputEl = input();

            if (! inputEl) {
                return;
            }

            if (holdRestoreAtivo()) {
                close();

                return;
            }

            const committed = String(inputEl.getAttribute(cfg.committedAttr) || '');
            const typed = String(inputEl.value || '');

            if (typed.trim() !== committed.trim()) {
                inputEl.value = committed;
            }

            close();
        }

        function onInput(event) {
            if (event.target?.id !== cfg.inputId) {
                return;
            }

            schedule(event.target.value);
        }

        function onKeydown(event) {
            if (event.target?.id !== cfg.inputId) {
                return;
            }

            const key = event.key;
            const open = isOpen();

            if (key === 'ArrowDown' || key === 'ArrowUp') {
                if (! open) {
                    return;
                }

                event.preventDefault();
                mark(selectedIndex + (key === 'ArrowDown' ? 1 : -1));

                return;
            }

            if (key === 'Escape') {
                if (open) {
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    close();
                }

                restore();

                return;
            }

            if (key === 'Enter') {
                if (event.repeat) {
                    event.preventDefault();

                    return;
                }

                event.preventDefault();

                if (open) {
                    const btn = buttons()[selectedIndex] || buttons()[0];
                    const id = Number(btn?.getAttribute('data-id') || 0);

                    if (id > 0) {
                        selecionar(id);

                        return;
                    }
                }

                if ((cfg.key === 'pdv' || cfg.key === 'fv') && looksLikeDocumento(input()?.value)) {
                    event.stopImmediatePropagation();
                    pesquisarDocumento(input()?.value);

                    return;
                }

                restore();
            }
        }

        function onClick(event) {
            const btn = event.target?.closest?.('#' + cfg.sugestoesId + ' [role="option"]');

            if (! btn) {
                return;
            }

            event.preventDefault();
            const id = Number(btn.getAttribute('data-id') || 0);

            if (id > 0) {
                selecionar(id);
            }
        }

        function onMouseEnter(event) {
            const btn = event.target?.closest?.('#' + cfg.sugestoesId + ' [role="option"]');

            if (! btn) {
                return;
            }

            mark(Number(btn.getAttribute(cfg.optionIndexAttr) || 0));
        }

        document.addEventListener('input', onInput, true);
        document.addEventListener('keydown', onKeydown, true);
        document.addEventListener('click', onClick, true);
        document.addEventListener('mouseover', onMouseEnter, true);

        if (cfg.syncedEvent) {
            document.addEventListener('livewire:init', () => {
                Livewire.on(cfg.syncedEvent, (payload) => {
                    const detail = Array.isArray(payload) ? payload[0] : payload;
                    const value = detail && typeof detail === 'object' && 'value' in detail
                        ? detail.value
                        : detail;
                    sync(value);
                });
            });
        }

        return {
            close,
            schedule,
            restore,
            sync,
            isOpen,
            focusAndSearch() {
                const el = input();

                if (! el) {
                    return;
                }

                el.focus();
                el.select?.();
                schedule(el.value, 0, true);
            },
        };
    }

    function bind(cfg) {
        if (instances[cfg.key]) {
            return instances[cfg.key];
        }

        instances[cfg.key] = createInstance(cfg);

        return instances[cfg.key];
    }

    bind({
        key: 'fv',
        inputId: 'erp-fv-fin-cliente',
        rootId: 'erp-fv-fin-cliente-lookup-root',
        sugestoesId: 'erp-fv-fin-cliente-sugestoes',
        urlAttr: 'data-fv-cliente-lookup-url',
        committedAttr: 'data-fv-cliente-committed',
        optionIdPrefix: 'erp-fv-fin-cliente-sug-',
        optionIndexAttr: 'data-fv-cli-index',
        selectMethod: 'selecionarCliente',
        syncedEvent: 'erp-fv-fin-cliente-synced',
        fallbackUrl: '/admin/erp/forca-vendas/clientes-lookup',
    });

    bind({
        key: 'pdv',
        inputId: 'erp-pdv-finalizar-cliente',
        rootId: 'erp-pdv-finalizar-cliente-lookup-root',
        sugestoesId: 'erp-pdv-finalizar-cliente-sugestoes',
        urlAttr: 'data-fv-cliente-lookup-url',
        committedAttr: 'data-fv-cliente-committed',
        optionIdPrefix: 'erp-pdv-finalizar-cliente-sug-',
        optionIndexAttr: 'data-fv-cli-index',
        selectMethod: 'selecionarClienteFinalizarPorId',
        syncedEvent: 'erp-pdv-fin-cliente-synced',
        fallbackUrl: '/admin/erp/forca-vendas/clientes-lookup',
    });

    window.ErpFinClienteLookup = {
        bind,
        close(key) {
            instances[key]?.close();
        },
        restore(key) {
            instances[key]?.restore();
        },
        schedule(key, value, delayMs, force) {
            instances[key]?.schedule(value, delayMs, force);
        },
        sync(key, value) {
            instances[key]?.sync(value);
        },
        isOpen(key) {
            return !! instances[key]?.isOpen();
        },
        focusAndSearch(key) {
            instances[key]?.focusAndSearch();
        },
    };

    window.erpFvFinClienteRestoreCommitted = function () {
        instances.fv?.restore();
    };

    window.erpFvCloseFinClienteLookup = function () {
        instances.fv?.close();
    };

    document.addEventListener('livewire:init', () => {
        Livewire.on('erp-fv-fin-cadastro-cliente-opened', () => {
            window.erpFvFinClienteHoldRestore = true;
            window.setTimeout(() => {
                document.getElementById('erp-fv-fin-cadastro-sim')?.focus();
            }, 50);
        });

        Livewire.on('erp-fv-fin-focus-cliente', () => {
            window.erpFvFinClienteHoldRestore = false;
            window.setTimeout(() => {
                const el = document.getElementById('erp-fv-fin-cliente');

                if (! el) {
                    return;
                }

                el.focus();
                el.select?.();
            }, 40);
        });
    });
})();
