/**
 * Bloqueia autofill, histórico de valores e popups do Chrome/Edge em todo o ERP.
 *
 * O popup preto (1,00 / 10,00…) é histórico nativo do navegador — não é tela do sistema.
 * Estratégia: autocomplete one-time-code + name aleatório + readonly até interação.
 *
 * Opt-out pontual: data-erp-allow-browser-hints="1" no campo ou ancestral.
 *
 * v8: morph/mutations escaneiam só o subtree alterado (sem full-DOM a cada clique).
 * Full scan permanece em load inicial e livewire:navigated.
 */
(function initErpNoBrowserHints() {
    const VERSION = 'v9-produto-lock';

    if (window.__erpNoBrowserHintsVersion === VERSION) {
        return;
    }

    window.__erpNoBrowserHintsVersion = VERSION;

    const IGNORE_INPUT_TYPES = new Set([
        'hidden', 'submit', 'button', 'reset', 'image', 'checkbox', 'radio', 'file', 'range', 'color',
    ]);

    /** @type {Set<Element>} */
    const pendingRoots = new Set();
    let scheduled = false;

    function randomToken() {
        return 'erp-' + Math.random().toString(36).slice(2, 10);
    }

    function allowsBrowserHints(element) {
        return Boolean(element?.closest?.('[data-erp-allow-browser-hints="1"]'));
    }

    function isLockedField(element) {
        return Boolean(element?.closest?.('[data-erp-locked]'));
    }

    function fieldSignature(element) {
        return [
            element.name || '',
            element.id || '',
            element.getAttribute('wire:model') || '',
            element.getAttribute('wire:model.live') || '',
            element.getAttribute('wire:model.blur') || '',
            element.getAttribute('wire:model.live.debounce.200ms') || '',
            element.getAttribute('wire:model.live.debounce.250ms') || '',
            element.getAttribute('wire:model.live.debounce.300ms') || '',
            element.getAttribute('placeholder') || '',
            element.className || '',
            element.closest('label')?.textContent || '',
        ].join(' ');
    }

    function isProductNameSearch(element) {
        if (! (element instanceof HTMLInputElement)) {
            return false;
        }

        if (element.closest('.erp-pessoas-form-page')) {
            return element.id === 'pcad-cidade-nome';
        }

        const signature = fieldSignature(element);

        return /nome|descricao|descri[cç][aã]o|produto|fv-tv-barcode|erp-fv-tv__input--barcode/i.test(signature)
            || element.id === 'fv-tv-barcode'
            || element.classList.contains('erp-fv-tv__input--barcode');
    }

    function hardenForm(element) {
        if (! element?.matches?.('form')) {
            return;
        }

        element.setAttribute('autocomplete', 'off');
        element.setAttribute('data-erp-no-autofill', 'true');
        element.setAttribute('data-lpignore', 'true');
        element.setAttribute('data-1p-ignore', 'true');
        element.setAttribute('data-bwignore', 'true');
    }

    function hardenField(element) {
        if (! element || element.nodeType !== 1 || allowsBrowserHints(element)) {
            return;
        }

        if (isLockedField(element)) {
            if (element.matches('input, textarea')) {
                element.setAttribute('readonly', 'readonly');
                element.setAttribute('tabindex', '-1');
            }

            return;
        }

        if (element.matches('form')) {
            hardenForm(element);

            return;
        }

        if (! element.matches('input, textarea, select')) {
            return;
        }

        if (element instanceof HTMLInputElement && IGNORE_INPUT_TYPES.has(element.type)) {
            return;
        }

        // Datepicker ERP (dd/mm/aaaa): não travar com readonly — senão fica YYYY-MM-DD.
        if (
            element instanceof HTMLInputElement
            && (
                element.hasAttribute('data-erp-date')
                || element.dataset?.mask === 'date-br'
                || element.classList.contains('erp-date-input')
                || element.hasAttribute('data-erp-date-wire')
            )
        ) {
            element.setAttribute('autocomplete', 'off');
            element.setAttribute('data-erp-no-autofill', '1');
            element.setAttribute('data-lpignore', 'true');
            element.setAttribute('data-1p-ignore', 'true');
            element.setAttribute('data-bwignore', 'true');
            element.removeAttribute('readonly');

            return;
        }

        if (element instanceof HTMLSelectElement) {
            element.setAttribute('autocomplete', 'off');
            element.setAttribute('data-erp-no-autofill', '1');

            return;
        }

        if (element instanceof HTMLInputElement && element.type === 'email') {
            element.type = 'text';
            element.setAttribute('inputmode', 'email');
        }

        const isFocused = document.activeElement === element;
        const productSearch = isProductNameSearch(element);

        // one-time-code: Chrome/Edge respeitam melhor que "off" para histórico de valores.
        element.setAttribute('autocomplete', 'one-time-code');
        element.setAttribute('autocorrect', 'off');
        element.setAttribute('autocapitalize', productSearch ? 'characters' : 'off');
        element.setAttribute('spellcheck', 'false');
        element.setAttribute('data-lpignore', 'true');
        element.setAttribute('data-1p-ignore', 'true');
        element.setAttribute('data-form-type', 'other');
        element.setAttribute('data-bwignore', 'true');
        element.setAttribute('data-google-password-manager', 'ignore');
        element.setAttribute('data-erp-no-autofill', '1');

        if (! element.hasAttribute('data-erp-stable-name') && element.dataset.erpNoAutofillName !== '1') {
            element.setAttribute('name', randomToken());
            element.dataset.erpNoAutofillName = '1';
        }

        if (element instanceof HTMLInputElement) {
            const mask = element.dataset?.mask || '';

            if (mask === 'money-br' || mask === 'percent-br' || mask === 'qty-br') {
                element.setAttribute('inputmode', 'decimal');
            } else if (mask === 'integer') {
                element.setAttribute('inputmode', 'numeric');
            } else if (productSearch) {
                element.removeAttribute('inputmode');

                if (element.getAttribute('role') !== 'combobox') {
                    element.setAttribute('role', 'combobox');
                }
            } else if (! element.hasAttribute('inputmode')) {
                element.setAttribute('role', 'presentation');
            }
        }

        const produtoTravado = () => element instanceof HTMLInputElement
            && element.hasAttribute('data-erp-lanc-produto-lock')
            && element.getAttribute('data-erp-lanc-produto-editing') !== '1';

        if (element.dataset.erpNoAutofillBound === '1') {
            if (produtoTravado()) {
                element.setAttribute('readonly', 'readonly');
            } else if (isFocused) {
                element.removeAttribute('readonly');
            }

            return;
        }

        element.dataset.erpNoAutofillBound = '1';

        if (produtoTravado() || (! element.hasAttribute('readonly') && ! isFocused)) {
            element.setAttribute('readonly', 'readonly');
        }

        const unlock = () => {
            if (produtoTravado()) {
                element.setAttribute('readonly', 'readonly');
                return;
            }

            element.removeAttribute('readonly');
        };

        element.addEventListener('keydown', unlock, { passive: true });
        element.addEventListener('pointerdown', unlock, { passive: true });
        element.addEventListener('mousedown', unlock);
        element.addEventListener('touchstart', unlock, { passive: true });
        element.addEventListener('paste', unlock);
        element.addEventListener('focus', unlock);
    }

    function scan(root) {
        if (! root || root.nodeType !== 1) {
            return;
        }

        if (root.matches('form, input, textarea, select')) {
            hardenField(root);
        }

        root.querySelectorAll('form, input, textarea, select').forEach(hardenField);
    }

    function runFullScan() {
        pendingRoots.clear();
        scan(document.documentElement);
    }

    function flushPendingScans() {
        scheduled = false;
        const roots = Array.from(pendingRoots);
        pendingRoots.clear();

        for (const root of roots) {
            if (! root.isConnected) {
                continue;
            }

            scan(root);
        }
    }

    /**
     * Agenda scan apenas do subtree informado (morph / nós novos).
     * Agrupa no mesmo frame; não dispara full-DOM.
     */
    function scheduleScan(root) {
        if (! root || root.nodeType !== 1) {
            return;
        }

        pendingRoots.add(root);

        if (scheduled) {
            return;
        }

        scheduled = true;
        window.requestAnimationFrame(flushPendingScans);
    }

    document.addEventListener('DOMContentLoaded', runFullScan);
    document.addEventListener('livewire:navigated', runFullScan);

    document.addEventListener('livewire:init', () => {
        if (! window.Livewire?.hook) {
            return;
        }

        // Evita hooks duplicados se o script for reavaliado com VERSION nova.
        if (window.__erpNoBrowserHintsLivewireBound === VERSION) {
            return;
        }
        window.__erpNoBrowserHintsLivewireBound = VERSION;

        window.Livewire.hook('morph.updated', ({ el }) => {
            scheduleScan(el);
        });

        window.Livewire.hook('element.updated', ({ el }) => {
            scheduleScan(el);
        });
    });

    if (! window.__erpNoBrowserHintsObserver) {
        window.__erpNoBrowserHintsObserver = true;

        const observer = new MutationObserver((mutations) => {
            for (const mutation of mutations) {
                for (const node of mutation.addedNodes) {
                    if (node.nodeType === 1) {
                        scheduleScan(node);
                    }
                }
            }
        });

        const startObserver = () => {
            if (document.body) {
                observer.observe(document.body, { childList: true, subtree: true });
                runFullScan();
            }
        };

        if (document.body) {
            startObserver();
        } else {
            document.addEventListener('DOMContentLoaded', startObserver);
        }
    }

    runFullScan();
})();
