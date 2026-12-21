/**
 * Flags do lançamento de compras (Nota de Fornecedor):
 * Ajusta Preço de Venda, Gerar Financeiro, Gera Estoque.
 * Marca/desmarca no navegador, sem request Livewire e sem redesenhar a grade.
 * Os valores entram no próximo commit (fechar, finalizar, editar item).
 */
(function () {
    const COMPONENT = 'app.filament.resources.compra-resource.pages.list-compras';
    const PARAM_TO_PROP = {
        ajusta_preco: 'lancamentoParamAjustaPreco',
        gerar_financeiro: 'lancamentoParamGerarFinanceiro',
        gera_estoque: 'lancamentoParamGeraEstoque',
    };

    if (window.__erpLancParamsBound) {
        return;
    }

    window.__erpLancParamsBound = true;

    const state = {
        compraId: null,
        ajusta_preco: true,
        gerar_financeiro: true,
        gera_estoque: true,
    };

    function paramsBox() {
        return document.querySelector('.erp-compras-lancamento-modal [data-erp-lanc-params]');
    }

    function readDom(box) {
        Object.keys(PARAM_TO_PROP).forEach((key) => {
            const input = box.querySelector('input[data-erp-lanc-param="' + key + '"]');
            state[key] = !!(input && input.checked);
        });
    }

    function applyDom(box) {
        Object.keys(PARAM_TO_PROP).forEach((key) => {
            const input = box.querySelector('input[data-erp-lanc-param="' + key + '"]');
            if (input && input.checked !== !!state[key]) {
                input.checked = !!state[key];
            }
        });
    }

    function livewireFrom(el) {
        const root = el && el.closest ? el.closest('[wire\\:id]') : null;
        if (!root || !window.Livewire || typeof window.Livewire.find !== 'function') {
            return null;
        }

        return window.Livewire.find(root.getAttribute('wire:id'));
    }

    function syncFromModal() {
        const box = paramsBox();

        if (!box) {
            state.compraId = null;
            return;
        }

        const compraId = String(box.getAttribute('data-compra-id') || '');

        if (state.compraId !== compraId) {
            readDom(box);
            state.compraId = compraId;
            return;
        }

        applyDom(box);
    }

    function pushDeferred(box) {
        const wire = livewireFrom(box);
        if (!wire || typeof wire.set !== 'function') {
            return;
        }

        Object.keys(PARAM_TO_PROP).forEach((key) => {
            wire.set(PARAM_TO_PROP[key], !!state[key], false);
        });
    }

    function injectUpdates(commit) {
        if (!commit || !paramsBox()) {
            return;
        }

        syncFromModal();

        if (!commit.updates || typeof commit.updates !== 'object') {
            commit.updates = {};
        }

        Object.keys(PARAM_TO_PROP).forEach((key) => {
            commit.updates[PARAM_TO_PROP[key]] = !!state[key];
        });
    }

    document.addEventListener('change', function (event) {
        const input = event.target;
        if (!input || input.tagName !== 'INPUT' || !input.hasAttribute('data-erp-lanc-param')) {
            return;
        }

        const box = input.closest('[data-erp-lanc-params]');
        if (!box) {
            return;
        }

        const key = input.getAttribute('data-erp-lanc-param');
        if (!PARAM_TO_PROP[key]) {
            return;
        }

        state.compraId = String(box.getAttribute('data-compra-id') || '');
        state[key] = !!input.checked;
        pushDeferred(box);
    }, true);

    function bindLivewire() {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function' || window.__erpLancParamsLivewire) {
            return;
        }

        window.__erpLancParamsLivewire = true;

        window.Livewire.hook('commit', function ({ component, commit }) {
            if (!component || component.name !== COMPONENT) {
                return;
            }

            injectUpdates(commit);
        });

        window.Livewire.hook('morph.updated', function () {
            syncFromModal();
        });

        window.Livewire.hook('morphed', function () {
            syncFromModal();
        });
    }

    document.addEventListener('livewire:init', bindLivewire);
    bindLivewire();

    window.ErpComprasLancParams = {
        syncFromModal: syncFromModal,
        snapshot: function () {
            syncFromModal();
            return {
                compraId: state.compraId,
                ajusta_preco: !!state.ajusta_preco,
                gerar_financeiro: !!state.gerar_financeiro,
                gera_estoque: !!state.gera_estoque,
            };
        },
    };
})();
