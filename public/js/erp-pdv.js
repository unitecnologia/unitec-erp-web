let erpPdvKeysBound = false;
let erpPdvLivewireBound = false;
let erpPdvIdleTimer = null;
let erpPdvIdleBound = false;
let erpPdvClockTimer = null;
let erpPdvStatusBarSync = null;
/** @type {number|null} */
let erpPdvSearchFocusTrapTimer = null;
/** @type {number|null} */
let erpPdvPersonOverlayHeightTimer = null;
/** @type {MutationObserver|null} */
let erpPdvPersonOverlayObserver = null;
/** @type {boolean|null} */
let erpPdvCapsLockOn = null;
/** @type {boolean|null} */
let erpPdvNumLockOn = null;
/** Evita atalho de pagamento (D/P/â€¦) enquanto digita o cliente no finalizar. */
let erpPdvFinalizarClienteTyping = false;
/** Evita duplo F10/Enter em Concluir enquanto a venda grava. */
let erpPdvFinalizarSubmitting = false;
/** Control fÃ­sico pressionado (Chrome pode entregar KeyD com ctrlKey:false). */
let pdvCtrlLatch = false;
window.__erpPdvCtrlLatch = false;

const ERP_PDV_CODIGO_TIPOS = [
    { key: 'barras', label: 'BARRAS' },
    { key: 'referencia', label: 'REFERÊNCIA' },
    { key: 'interno', label: 'CÓDIGO INTERNO' },
];

/** Tipo de código ativo na sessão atual do PDV (sempre inicia em 'barras' ao abrir o PDV). */
let erpPdvTipoCodigo = 'barras';

function getPdvTipoCodigo() {
    return erpPdvTipoCodigo;
}
window.getPdvTipoCodigo = getPdvTipoCodigo;

function syncPdvTipoCodigoLabel() {
    const labelEl = document.getElementById('erp-pdv-codigo-tipo-label');
    const current = ERP_PDV_CODIGO_TIPOS.find((item) => item.key === erpPdvTipoCodigo) || ERP_PDV_CODIGO_TIPOS[0];

    if (labelEl) {
        labelEl.textContent = current.label;
    }
}

/** Insert e o botão de alternância: mesmos bloqueios (caixa fechado, modal/overlay, leitura de balança, passo Qtde/Preço). */
function pdvPodeAlternarTipoCodigo() {
    const pdv = document.querySelector('.erp-pdv');

    if (! pdv || pdv.dataset.caixaAberto !== '1') {
        return false;
    }

    if (pdvHasBlockingUi(pdv) || pdv.classList.contains('is-reading-scale')) {
        return false;
    }

    return pdv.querySelector('.erp-pdv__totals .erp-pdv__total-box--active') === null;
}

window.cyclePdvTipoCodigo = function cyclePdvTipoCodigo() {
    if (! pdvPodeAlternarTipoCodigo()) {
        return erpPdvTipoCodigo;
    }

    const idx = ERP_PDV_CODIGO_TIPOS.findIndex((item) => item.key === erpPdvTipoCodigo);
    const next = ERP_PDV_CODIGO_TIPOS[(idx + 1) % ERP_PDV_CODIGO_TIPOS.length];
    erpPdvTipoCodigo = next.key;

    syncPdvTipoCodigoLabel();

    // Sem round-trip: o valor segue na próxima requisição do PDV (cada código da fila também leva o seu tipo).
    const component = getErpPdvComponent();
    if (component && typeof component.$set === 'function') {
        try {
            component.$set('pdvTipoCodigo', erpPdvTipoCodigo, false);
        } catch (e) {
            // O tipo também é enviado com cada código.
        }
    }

    focusPdvSearchField();

    return erpPdvTipoCodigo;
};

window.__erpPdvArOpenToken = 0;
window.__erpPdvArPendingOpen = false;

window.nextPdvAcessoRapidoOpenToken = function nextPdvAcessoRapidoOpenToken() {
    window.__erpPdvArOpenToken = (window.__erpPdvArOpenToken || 0) + 1;
    window.__erpPdvArPendingOpen = true;
    window.__erpPdvArPreserveLocalCodigo = false;
    window.__erpPdvArCodigoCapturado = document.getElementById('erp-pdv-search')?.value ?? '';

    return window.__erpPdvArOpenToken;
};

window.currentPdvAcessoRapidoOpenToken = function currentPdvAcessoRapidoOpenToken() {
    return window.__erpPdvArOpenToken || 0;
};

window.codigoCampoPdvAcessoRapidoEvento = function codigoCampoPdvAcessoRapidoEvento(payload) {
    if (payload && typeof payload === 'object') {
        if (payload.codigoCampo != null) {
            return String(payload.codigoCampo);
        }

        const first = payload[0];

        if (first && typeof first === 'object' && first.codigoCampo != null) {
            return String(first.codigoCampo);
        }
    }

    if (window.__erpPdvArCodigoCapturado != null) {
        return String(window.__erpPdvArCodigoCapturado);
    }

    return '';
};

/** @type {Record<string, [string, ...unknown[]]>} */
const ERP_PDV_FN_SHORTCUTS = {
    F1: ['openPdvModal', 'options'],
    F2: ['toggleCaixa'],
    F3: ['openPdvModal', 'acesso_rapido'],
    F4: ['openBuscaAvancadaModal'],
    F5: ['openImportarModal'],
    F6: ['cancelarCupom'],
    F7: ['openFinalizarVenda'],
    F8: ['openPdvModal', 'resumo'],
    F9: ['openPdvModal', 'sangria'],
    F10: ['openPdvModal', 'suprimento'],
    F11: ['openRemoverItensModal'],
};

/** @type {Record<string, [string, ...unknown[]]>} */
const ERP_PDV_CTRL_SHORTCUTS = {
    // Desconto/AcrÃ©scimo (Ctrl+D): handlePdvModifierCapture + btn.click.
    a: ['abrirGaveta'],
    r: ['openReceberModal'],
    l: ['openBuscaPrecoModal'],
    t: ['moduleStubTef'],
    // Reimpressão rápida: mesma tela do Ctrl+O, com o Enter já em NFC-e (Ctrl+I) ou Pedido (Ctrl+P).
    i: ['openConsultaVendaModal', 'nfce'],
    p: ['openConsultaVendaModal', 'pedido'],
    o: ['openConsultaVendaModal'],
    s: ['moduleStubMesa', 'Imprimir Pedido'],
    n: ['moduleStubMesa', 'Abrir Mesa'],
    e: ['moduleStubMesa', 'Imprimir Item'],
    b: ['moduleStubMesa', 'Transferir Mesa'],
    m: ['moduleStubMesa', 'Atualiza Mesas'],
};

document.addEventListener('DOMContentLoaded', initErpPdv);
document.addEventListener('livewire:navigated', initErpPdv);
document.addEventListener('livewire:init', bindErpPdvLivewireEvents);
if (window.Livewire) {
    bindErpPdvLivewireEvents();
}
window.addEventListener('focus', () => {
    const pdv = document.querySelector('.erp-pdv');
    if (pdv?.dataset.caixaAberto === '1' && ! pdvHasBlockingUi(pdv)) {
        focusPdvSearchField();
    }
});
window.addEventListener('erp-pdv-refocus-search', () => {
    window.__erpPdvForceSearchFocusUntil = Date.now() + 4000;
    focusPdvSearchField();
});

function bindErpPdvLivewireEvents() {
    if (erpPdvLivewireBound || ! window.Livewire) {
        return;
    }

    erpPdvLivewireBound = true;

    window.Livewire.on('erp-pdv-modal-opened', (payload) => {
        ensurePdvFullscreenFromUserGesture();

        if (payload?.modal === 'sair') {
            showPdvSairOverlay();

            return;
        }

        if (payload?.modal === 'finalizar') {
            window.erpPdvResetPayManualState?.();
        }

        window.setTimeout(() => {
            if (payload?.modal === 'excluir_item') {
                document.getElementById('erp-pdv-excluir-sim')?.focus();
            } else if (payload?.modal === 'remover_itens') {
                document.getElementById('erp-pdv-remover-itens-search')?.focus()
                    || document.getElementById('erp-pdv-remover-itens-sim')?.focus();
            } else if (payload?.modal === 'finalizar') {
                focusPdvFinalizarPagamento(0);
            } else if (payload?.modal === 'vendedor_venda') {
                bindPdvVendedorVendaModal();
                document.getElementById('erp-pdv-vendedor-venda-search')?.focus();
            } else if (payload?.modal === 'abrir_caixa' || payload?.modal === 'fechar_caixa') {
                focusPdvModalField();
            } else {
                focusPdvModalField();
            }
        }, 50);
    });

    window.Livewire.on('erp-pdv-sair-closed', () => {
        hidePdvSairOverlay();
    });

    // F7 concluído/fechado: a próxima venda não herda valores nem flags manuais.
    window.Livewire.on('erp-pdv-finalizar-fechado', () => {
        window.erpPdvResetPayManualState?.();
    });

    // Confirmação ignorada pelo servidor: destrava F10 só se era do F7 em tela; F7 de outra venda fica intacto.
    window.Livewire.on('erp-pdv-finalizar-sessao-rejeitada', (payload) => {
        const atual = pdvFinalizarSessaoAtual();
        if (atual !== null && atual !== payload?.sessao) {
            return;
        }
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
    });

    window.Livewire.on('erp-pdv-caixa-opened', () => {
        focusPdvSearchField();
    });

    window.Livewire.on('erp-pdv-item-added', () => {
        window.__erpPdvForceSearchFocusUntil = Date.now() + 3000;
        focusPdvSearchField();
        scrollPdvUltimoLancadoIntoView();
        scheduleFitPdvBarrasColumn();

        // Flash Ã© sÃ³ visual: limpa no browser sem round-trip Livewire (nÃ£o bloqueia a fila).
        window.setTimeout(() => {
            clearPdvFlashLancamentoLocal();
            window.__erpPdvForceSearchFocusUntil = Date.now() + 2500;
            focusPdvSearchField();
        }, 600);
    });

    window.Livewire.on('erp-pdv-beep', () => {
        playPdvBeep();
    });

    window.Livewire.on('erp-pdv-erro-beep', () => {
        playPdvErrorBeep();
    });

    window.Livewire.on('erp-pdv-produto-confirmado', (payload) => {
        showPdvProdutoConfirmado(payload?.nome ?? '');
    });

    window.Livewire.on('erp-pdv-focus-launch', (payload) => {
        focusPdvLaunchField(payload?.field ?? 'qtd');
    });

    window.Livewire.on('erp-pdv-focus-search', () => {
        window.__erpPdvForceSearchFocusUntil = Date.now() + 2200;
        focusPdvSearchField();
    });

    window.Livewire.on('erp-pdv-acesso-rapido-consumir-codigo', (payload) => {
        window.__erpPdvArPendingOpen = false;
        window.dispatchEvent(new CustomEvent('erp-pdv-acesso-rapido-consumir-codigo', {
            detail: { codigoCampo: window.codigoCampoPdvAcessoRapidoEvento?.(payload) ?? '' },
        }));
    });

    window.Livewire.on('erp-pdv-read-scale', (payload) => {
        const settings = resolvePdvScaleSettingsFromEvent(payload);
        void window.readPdvScaleWeightAndConfirm?.(settings);
    });

    window.Livewire.on('erp-pdv-caixa-closed', () => {
        clearPdvScanQueue('caixa-closed');
    });

    window.Livewire.on('erp-pdv-focus-finalizar', () => {
        clearPdvScanQueue('finalizar-opened');
        erpPdvFinalizarSubmitting = false;
        erpPdvFinalizarClienteTyping = false;
        focusPdvFinalizarPagamento(0);
    });

    window.Livewire.on('erp-pdv-contar-moedas-opened', () => {
        window.setTimeout(() => {
            const primeiro = document.getElementById('erp-pdv-moedas-primeiro');

            if (! primeiro) {
                return;
            }

            primeiro.focus();
            primeiro.select?.();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-pagamento', (payload) => {
        erpPdvFinalizarClienteTyping = false;
        focusPdvFinalizarPagamento(payload?.index ?? 0, payload?.valor ?? null);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-cliente', () => {
        window.erpPdvFinClienteHoldRestore = false;
        focusPdvFinalizarCliente();
    });

    window.Livewire.on('erp-pdv-focus-finalizar-tabela-prazo', () => {
        window.setTimeout(() => focusPdvFinalizarParcelas(), 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-parcelas', () => {
        window.setTimeout(() => focusPdvFinalizarParcelas(), 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-cartao-canhoto', () => {
        window.setTimeout(() => focusPdvFinalizarCartaoCanhoto(), 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-tabelas-predefinidas', () => {
        window.setTimeout(() => {
            document.querySelector('#erp-pdv-parcelas-tabelas .erp-pdv__grid-row--selected')
                ?.scrollIntoView({ block: 'nearest' });
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-carne-impressao', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-carne-print-a4-capa')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-ok', () => {
        window.setTimeout(() => {
            document.querySelector('.erp-pdv-finalizar__operacao-btn')?.focus()
                || document.querySelector('.erp-pdv-finalizar__footer-actions button')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-aviso', () => {
        erpPdvFinalizarSubmitting = false;
        // Atraso: o Enter que disparou o aviso ainda pode soltar (keyup) e
        // ativar o botÃ£o OK se ele receber foco cedo demais.
        window.setTimeout(() => {
            const ok = document.getElementById('erp-pdv-finalizar-aviso-ok');
            const aviso = document.querySelector('.erp-pdv-finalizar-aviso');

            if (! ok || ! aviso) {
                return;
            }

            const blockKeyup = (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    event.stopPropagation();
                }
            };

            ok.addEventListener('keyup', blockKeyup, true);
            window.setTimeout(() => ok.removeEventListener('keyup', blockKeyup, true), 500);
            ok.focus();
        }, 350);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-informacoes', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-finalizar-informacoes')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-cpf', () => {
        window.setTimeout(() => {
            const el = document.getElementById('erp-pdv-finalizar-cpf');
            if (! el) {
                return;
            }
            el.focus();
            el.select?.();
        }, 50);
    });

    window.Livewire.on('erp-pdv-finalizar-sair-opened', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-finalizar-sair-nao')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-cancelar-venda-opened', () => {
        clearPdvScanQueue('cancelar-venda-opened');
        window.setTimeout(() => {
            document.getElementById('erp-pdv-cancelar-venda-sim')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-finalizar-operacao', () => {
        window.setTimeout(() => {
            document.querySelector('.erp-pdv-finalizar__operacao-btn')?.focus();
        }, 50);
    });

    window.Livewire.hook('commit', ({ component, commit, respond, fail }) => {
        // respond roda no sucesso e na falha, antes de processar a resposta:
        // o servidor já gravou a sessão e um erro no morph não deixa o contador preso.
        if (pdvEhComponentePagina(component)) {
            pdvPaginaCommitsPendentes++;
            respond(() => {
                pdvPaginaCommitsPendentes = Math.max(0, pdvPaginaCommitsPendentes - 1);

                if (pdvPaginaCommitsPendentes === 0) {
                    pdvPaginaOciosaResolvers.splice(0).forEach((resolve) => resolve());
                }
            });
        }

        if (pdvBipFalhaObservador && (commit?.calls || []).some((c) => c.method === 'handlePdvSearchEnter')) {
            const avisar = pdvBipFalhaObservador;
            fail(() => avisar());
        }
    });

    window.Livewire.hook('commit', ({ succeed }) => {
        succeed(() => {
            resumePdvScanQueueIfNeeded();

            if (window.__erpPdvForceSearchFocusUntil && Date.now() < window.__erpPdvForceSearchFocusUntil) {
                window.setTimeout(() => tryFocusPdvSearchField(), 0);
                window.setTimeout(() => tryFocusPdvSearchField(), 30);
                window.setTimeout(() => tryFocusPdvSearchField(), 100);
            }

            pdvRestaurarConsultaTaxaLocal();
        });
    });

    window.Livewire.hook('morph.updated', ({ el }) => {
        if (window.__erpPdvForceSearchFocusUntil && Date.now() < window.__erpPdvForceSearchFocusUntil) {
            window.requestAnimationFrame(() => {
                tryFocusPdvSearchField();
                window.setTimeout(() => tryFocusPdvSearchField(), 0);
                window.setTimeout(() => tryFocusPdvSearchField(), 40);
            });
        }

        if (el?.querySelector?.('.erp-pdv__grid--consulta')) {
            scrollPdvSearchSelectionIntoView();
        } else if (el?.querySelector?.('.erp-pdv__grid--cupom') || el?.classList?.contains('erp-pdv__grid-row--selected')) {
            scrollPdvCupomSelectionIntoView();
            scheduleFitPdvBarrasColumn();
        } else if (el?.querySelector?.('col.erp-pdv__col-barras') || el?.matches?.('.erp-pdv__grid--cupom, .erp-pdv')) {
            scheduleFitPdvBarrasColumn();
        }

        if (el?.querySelector?.('.erp-pdv-finalizar__cliente-list')) {
            erpPdvFinalizarClienteTyping = true;
            scrollPdvFinalizarClienteIntoView();
            // Remontagem Livewire pode tirar o foco do input no meio da digitaÃ§Ã£o.
            window.requestAnimationFrame(() => {
                const input = document.getElementById('erp-pdv-finalizar-cliente');
                const active = document.activeElement;

                if (! input || active === input) {
                    return;
                }

                if (! active || active === document.body || active.id?.startsWith('erp-pdv-finalizar-valor-')) {
                    input.focus();
                }
            });
        }

        restorePdvBuscaAvancadaFocus();

        if (el?.querySelector?.('#erp-pdv-abertura-valor') || el?.id === 'erp-pdv-abertura-valor') {
            focusPdvModalField();
        }

        if (el?.querySelector?.('.erp-pdv-finalizar__grid-input') || el?.classList?.contains('erp-pdv-finalizar__grid-input')) {
            window.ErpMasks?.refresh(el?.closest?.('.erp-pdv-finalizar') ?? document.querySelector('.erp-pdv-finalizar') ?? document);
            scrollPdvFinalizarSelectionIntoView();
        }

        if (el?.querySelector?.('.erp-pdv__total-input') || el?.classList?.contains('erp-pdv__total-input')) {
            window.ErpMasks?.refresh(el?.closest?.('.erp-pdv') ?? document.querySelector('.erp-pdv') ?? document);
        }

        if (
            el?.querySelector?.('#erp-pdv-status-num')
            || el?.querySelector?.('#erp-pdv-status-caps')
            || el?.querySelector?.('.erp-pdv__status')
            || el?.classList?.contains('erp-pdv__status')
        ) {
            bindPdvStatusBar();
        }
    });

    window.Livewire.on('erp-pdv-focus-desconto', () => {
        window.setTimeout(() => {
            const input = document.getElementById('erp-pdv-desconto-preco');

            if (input) {
                window.ErpMasks?.refresh(input.closest('.erp-pdv-modal') ?? document);
                input.focus();
                input.select();
            }
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-grade', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-grade-confirm')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-serial', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-serial-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-busca-avancada', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-busca-avancada-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-remover-itens', () => {
        window.setTimeout(() => {
            const confirmSim = document.getElementById('erp-pdv-remover-itens-sim');

            if (confirmSim) {
                confirmSim.focus();

                return;
            }

            const input = document.getElementById('erp-pdv-remover-itens-search');

            if (input) {
                input.focus();
                input.select?.();
            }
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-remover-itens-confirm', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-remover-itens-sim')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-autorizacao', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-auth-password')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-abertura-senha', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-abertura-senha')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-busca-preco', () => {
        window.setTimeout(() => {
            const el = document.getElementById('erp-pdv-busca-preco-search');
            if (! el) {
                return;
            }
            el.focus();
            // Próximo bip/digitação substitui o termo (leitor e consulta contínua).
            if (typeof el.select === 'function') {
                el.select();
            }
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-importar', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-importar-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-importar-menu', () => {
        window.setTimeout(() => {
            const selected = document.querySelector('.erp-pdv-importar-menu__btn--selected')
                ?? document.getElementById('erp-pdv-importar-menu-row-0');

            selected?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-importar-pedido', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-importar-pedido-numero')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-receber', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-receber-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-consulta-venda', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-consulta-venda-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-vendas-espera', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-vendas-espera-search')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-suspender-venda', () => {
        window.setTimeout(() => {
            const el = document.getElementById('erp-pdv-suspender-venda-identificador');
            if (! el) {
                return;
            }
            el.focus();
            el.select?.();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-vendas-espera-motivo', () => {
        window.setTimeout(() => {
            const el = document.getElementById('erp-pdv-vendas-espera-motivo');
            if (! el) {
                return;
            }
            el.focus();
            el.select?.();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-estorno-venda', () => {
        window.setTimeout(() => {
            const motivo = document.getElementById('erp-pdv-estorno-motivo');
            motivo?.focus();
            motivo?.select();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-fiscal-overlay', () => {
        hidePdvFiscalTransmitProgress();
        window.setTimeout(() => {
            (
                document.getElementById('erp-pdv-fiscal-overlay-imprimir')
                ?? document.getElementById('erp-pdv-fiscal-overlay-entendido')
                ?? document.getElementById('erp-pdv-fiscal-overlay-sair')
            )?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-hide-fiscal-progress', () => {
        hidePdvFiscalTransmitProgress();
    });

    window.Livewire.on('erp-pdv-pix-qr-opened', () => {
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
        window.setTimeout(() => {
            document.querySelector('.erp-pdv-pix-qr .erp-pdv-modal__btn--primary')
                ?.focus()
                || document.querySelector('.erp-pdv-pix-qr .erp-pdv-modal__btn')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-supertef-opened', () => {
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
        window.setTimeout(() => {
            document.querySelector('#erp-pdv-supertef-title')
                ?.closest('.erp-pdv-pix-qr')
                ?.querySelector('.erp-pdv-modal__btn')
                ?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-supertef-paid', () => {
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
    });

    /**
     * Contagem regressiva do QR Pix no PDV (Alpine).
     * @param {number} endsAtTs unix seconds
     * @param {number} durationSec
     */
    window.erpPdvPixCountdown = function erpPdvPixCountdown(endsAtTs, durationSec) {
        const duration = Math.max(1, Number(durationSec) || 300);
        const endsAt = Number(endsAtTs) || (Math.floor(Date.now() / 1000) + duration);

        return {
            endsAt,
            duration,
            left: duration,
            pct: 100,
            label: '05:00',
            timer: null,
            expiredNotified: false,

            start() {
                this.tick();
                this.timer = window.setInterval(() => this.tick(), 250);
            },

            destroy() {
                if (this.timer) {
                    window.clearInterval(this.timer);
                    this.timer = null;
                }
            },

            tick() {
                const now = Math.floor(Date.now() / 1000);
                this.left = Math.max(0, this.endsAt - now);
                this.pct = Math.max(0, Math.min(100, Math.round((this.left / this.duration) * 100)));
                const m = Math.floor(this.left / 60);
                const s = this.left % 60;
                this.label = `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;

                if (this.left <= 0 && ! this.expiredNotified) {
                    this.expiredNotified = true;
                    this.destroy();
                    try {
                        this.$wire?.expirarPixQrcodePdv?.();
                    } catch (e) {
                        // ignore
                    }
                }
            },
        };
    };

    // "Erro ao carregar a pÃ¡gina" / timeout: Livewire morre sem hide â€” fecha o overlay na hora.
    window.Livewire.hook('request', ({ fail }) => {
        fail(() => {
            const overlay = getPdvFiscalTransmitProgressOverlay();

            if (! overlay?.classList.contains('is-visible') && ! pdvFiscalProgressActive) {
                return;
            }

            forceHidePdvFiscalTransmitProgressStuck(
                'A finalizaÃ§Ã£o falhou (comunicaÃ§Ã£o ou erro no servidor). Se a venda nÃ£o aparecer em Vendas, tente de novo. Se aparecer sem NFC-e, transmita ou use contingÃªncia na tela NFC-e.'
            );
        });
    });

    window.Livewire.on('erp-pdv-imprimir-pos-venda-opened', () => {
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
        window.setTimeout(() => {
            document.getElementById('erp-pdv-imprimir-pos-venda-nao')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-imprimir-movimento-caixa-opened', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-imprimir-movimento-caixa-nao')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-imprimir-resumo-caixa-opened', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-imprimir-resumo-caixa-nao')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-finalizar-imprimir-opened', () => {
        erpPdvFinalizarSubmitting = false;
        hidePdvFiscalTransmitProgress();
        window.setTimeout(() => {
            document.getElementById('erp-pdv-finalizar-imprimir-nao')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-bloqueio', () => {
        window.setTimeout(() => {
            document.getElementById('erp-pdv-unlock-password')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-tabela-preco', () => {
        window.setTimeout(() => {
            syncTabelaPrecoSelectionFromDom();
            const selected = document.querySelector('#erp-pdv-tabela-preco-panel .erp-pdv__grid-row--selected')
                ?? document.querySelector('#erp-pdv-tabela-preco-panel [id^="erp-pdv-tabela-preco-row-"]');
            (selected ?? document.getElementById('erp-pdv-tabela-preco-confirm'))?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-focus-status-vendedor', () => {
        window.setTimeout(() => focusPdvStatusSelectPanel('vendedor'), 50);
    });

    window.Livewire.on('erp-pdv-focus-status-estoque', () => {
        window.setTimeout(() => focusPdvStatusSelectPanel('estoque'), 50);
    });

    window.Livewire.on('erp-pdv-idle-reset', () => {
        resetPdvIdleTimer();
    });

    window.Livewire.on('erp-pdv-gaveta', (event) => {
        window.dispatchEvent(new CustomEvent('erp-pdv-gaveta-pulse'));

        const params = Array.isArray(event) ? (event[0] || {}) : (event || {});
        let printer = String(params.printer || '').trim();
        const match = printer.match(/^RAW:(.+)$/i);
        if (match) {
            printer = match[1].trim();
        }

        if (printer === '' || !window.ErpDeviceService?.openDrawer) {
            return;
        }

        window.ErpDeviceService.openDrawer(printer).catch((err) => {
            if (!params.manual || typeof FilamentNotification === 'undefined') {
                return;
            }
            new FilamentNotification()
                .title('NÃ£o foi possÃ­vel abrir a gaveta')
                .body(err?.message || 'Device Service indisponÃ­vel.')
                .warning()
                .send();
        });
    });

    window.Livewire.on('erp-pdv-overlay-closed', () => {
        window.erpPdvFinClienteHoldRestore = false;

        // F7 ainda aberto: o Livewire devolve o foco ao cliente ou ao pagamento.
        if (document.getElementById('erp-pdv-finalizar-title')) {
            return;
        }

        focusPdvSearchField();
    });

    window.Livewire.on('erp-pdv-finalizar-cadastro-cliente-opened', () => {
        window.erpPdvFinClienteHoldRestore = true;
        window.setTimeout(() => {
            document.getElementById('erp-pdv-finalizar-cadastro-sim')?.focus();
        }, 50);
    });

    window.Livewire.on('erp-pdv-nfe-request-close', () => {
        requestPdvNfeOverlayClose();
    });
}

function requestPdvNfeOverlayClose() {
    const iframe = document.querySelector('[data-erp-pdv-overlay-type="nfe"] iframe[data-erp-pdv-overlay-iframe], [data-erp-pdv-overlay-type="nfe"] iframe.erp-pdv-overlay__iframe');

    try {
        iframe?.contentWindow?.postMessage({ type: 'erp-pdv-nfe-request-close' }, '*');
    } catch (_) {
        // ignore
    }
}

function getPdvProductOverlayHost() {
    return document.querySelector('[data-erp-pdv-product-overlay-host]');
}

/**
 * Sem request próprio: o valor segue no próximo commit do PDV e é aplicado antes
 * das chamadas (atalhos/bip). Evita abrir/fechar/reabrir fora de ordem e skipRender
 * em commit mesclado com outra ação.
 */
function syncPdvProductOverlayState(open) {
    try {
        getErpPdvComponent()?.set('overlayProductOpen', open, false);
    } catch (_) {
        // ignore
    }
}

/**
 * Cad. Produto: o iframe começa a carregar no clique (sem esperar o PDV voltar
 * do servidor) e só existe enquanto o overlay está aberto.
 */
function openPdvProductOverlay() {
    const host = getPdvProductOverlayHost();
    const url = host?.dataset.url || '';

    if (! host || url === '' || host.querySelector('.erp-pdv-overlay')) {
        return;
    }

    const overlay = document.createElement('div');
    overlay.className = 'erp-pdv-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Produtos');
    overlay.dataset.erpPdvOverlayType = 'product';
    overlay.innerHTML = '<div class="erp-pdv-overlay__backdrop" data-erp-pdv-product-close></div>'
        + '<div class="erp-pdv-overlay__panel">'
        + '<div class="erp-pdv-overlay__header"><span>Produtos</span>'
        + '<button type="button" class="erp-pdv-overlay__close" title="Fechar (ESC)" data-erp-pdv-product-close>\u2715</button>'
        + '</div>'
        + '<div class="erp-pdv-overlay__loading" hidden>Carregando produtos\u2026</div>'
        + '</div>';

    const loading = overlay.querySelector('.erp-pdv-overlay__loading');
    const loadingTimer = window.setTimeout(() => {
        loading.hidden = false;
    }, 150);

    const iframe = document.createElement('iframe');
    iframe.className = 'erp-pdv-overlay__iframe';
    iframe.title = 'Produtos';
    iframe.setAttribute('data-erp-pdv-overlay-iframe', '');
    iframe.addEventListener('load', () => {
        window.clearTimeout(loadingTimer);
        loading.remove();
    }, { once: true });
    iframe.src = url;

    overlay.querySelector('.erp-pdv-overlay__panel').appendChild(iframe);
    overlay.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-erp-pdv-product-close]')) {
            closePdvProductOverlay();
        }
    });

    host.appendChild(overlay);
    syncPdvProductOverlayState(true);
}

function closePdvProductOverlay() {
    const overlay = getPdvProductOverlayHost()?.querySelector('.erp-pdv-overlay');

    if (! overlay) {
        return false;
    }

    overlay.remove();
    syncPdvProductOverlayState(false);
    focusPdvSearchField();

    return true;
}

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-erp-pdv-open-product]') : null;

    if (! button || button.disabled) {
        return;
    }

    event.preventDefault();
    openPdvProductOverlay();
});

window.addEventListener('message', (event) => {
    const component = getErpPdvComponent();

    if (! component) {
        return;
    }

    // Cadastro rápido (+ Cadastrar Cliente) usa o mesmo postMessage do Orçamento/OS.
    if (event.data?.type === 'erp-orcamento-overlay-close') {
        const clienteId = Number.parseInt(String(event.data.clienteId ?? ''), 10);

        if (! Number.isNaN(clienteId) && clienteId > 0) {
            component.call('applyOverlayPersonSaved', clienteId);

            return;
        }

        component.call('closePersonOverlay');

        return;
    }

    if (event.data?.type !== 'erp-pdv-overlay-close') {
        return;
    }

    if (closePdvProductOverlay()) {
        return;
    }

    component.call('closeProductOverlay');
    component.call('closePersonOverlay');
    component.call('closeNfeOverlay');
});

/**
 * Para timers/observers do PDV ao sair da tela (SPA). Listeners de atalho
 * permanecem, mas jÃ¡ fazem early-return sem .erp-pdv â€” custo desprezÃ­vel.
 */
function teardownErpPdvRuntime() {
    if (erpPdvSearchFocusTrapTimer !== null) {
        window.clearInterval(erpPdvSearchFocusTrapTimer);
        erpPdvSearchFocusTrapTimer = null;
    }

    window.__erpPdvSearchFocusTrapBound = false;

    if (erpPdvPersonOverlayHeightTimer !== null) {
        window.clearInterval(erpPdvPersonOverlayHeightTimer);
        erpPdvPersonOverlayHeightTimer = null;
    }

    if (erpPdvPersonOverlayObserver) {
        try {
            erpPdvPersonOverlayObserver.disconnect();
        } catch (_) {
            // ignore
        }

        erpPdvPersonOverlayObserver = null;
    }

    window.__erpPdvPersonOverlayHeightBound = false;

    if (erpPdvClockTimer !== null) {
        window.clearInterval(erpPdvClockTimer);
        erpPdvClockTimer = null;
    }

    if (erpPdvIdleTimer !== null) {
        window.clearTimeout(erpPdvIdleTimer);
        erpPdvIdleTimer = null;
    }

    exitPdvFullscreen();
}

function initErpPdv() {
    const page = document.querySelector('.erp-pdv-page');

    if (! page) {
        // Saiu do PDV (navegou para outra tela): libera timers e a barra do Windows.
        teardownErpPdvRuntime();

        return;
    }

    erpPdvTipoCodigo = 'barras';
    syncPdvTipoCodigoLabel();

    bindErpPdvKeys();
    bindPdvIdleMonitor();
    bindPdvStatusBar();
    bindPdvFiscalTransmitTriggers();
    bindPdvClickGuard();
    bindPdvLaunchStepBack();
    bindPdvLaunchQtdEnter();
    bindPdvSearchFocusTrap();
    bindPdvPersonOverlayHeight();

    armPdvKioskFullscreen();

    // Overlay NFC-e Ã s vezes fica preso com is-visible (wire:ignore) e engole o PDV.
    document.querySelectorAll('[data-erp-pdv-fiscal-progress].is-visible').forEach((overlay) => {
        if (! pdvFiscalProgressActive) {
            overlay.classList.remove('is-visible');
        }
    });

    // Remove cursor customizado antigo, se ainda estiver no DOM.
    page.querySelectorAll('.erp-pdv__search-caret').forEach((el) => el.remove());

    if (page.querySelector('.erp-pdv')?.dataset.caixaAberto === '1') {
        focusPdvSearchField();
    }

    scheduleFitPdvBarrasColumn();
    resetPdvIdleTimer();
}

window.initErpPdv = initErpPdv;
window.teardownErpPdvRuntime = teardownErpPdvRuntime;
window.bindErpPdvLivewireEvents = bindErpPdvLivewireEvents;

/**
 * Clientes no PDV: listagem usa painel alto; create/edit acompanha a altura do formulÃ¡rio.
 * Detecta o estado pela URL do iframe (same-origin) â€” sem postMessage.
 */
function bindPdvPersonOverlayHeight() {
    const sync = () => {
        window.requestAnimationFrame(() => syncPdvPersonOverlays());
    };

    if (erpPdvPersonOverlayHeightTimer === null) {
        erpPdvPersonOverlayHeightTimer = window.setInterval(sync, 320);
    }

    if (! window.__erpPdvPersonOverlayLoadBound) {
        window.__erpPdvPersonOverlayLoadBound = true;
        document.addEventListener('load', (event) => {
            if (event.target?.matches?.('iframe.erp-pdv-overlay__iframe, iframe[data-erp-pdv-overlay-iframe]')) {
                sync();
            }
        }, true);
    }

    if (! erpPdvPersonOverlayObserver && document.body) {
        erpPdvPersonOverlayObserver = new MutationObserver((mutations) => {
            const relevant = mutations.some((mutation) => {
                if (mutation.type !== 'childList') {
                    return false;
                }

                const nodes = [...mutation.addedNodes, ...mutation.removedNodes];

                return nodes.some((node) => {
                    if (! (node instanceof Element)) {
                        return false;
                    }

                    return node.matches?.('.erp-pdv-overlay')
                        || node.querySelector?.('.erp-pdv-overlay');
                });
            });

            if (relevant) {
                sync();
            }
        });

        erpPdvPersonOverlayObserver.observe(document.body, { childList: true, subtree: true });
    }

    window.__erpPdvPersonOverlayHeightBound = true;
    sync();
}

function findPdvPersonOverlays() {
    return document.querySelectorAll(
        '.erp-pdv-overlay[data-erp-pdv-overlay-type="person"], .erp-pdv-overlay[aria-label="Cadastro de Clientes"]'
    );
}

function resolvePdvPersonOverlayMode(pathname) {
    if (! pathname) {
        return null;
    }

    if (pathname.includes('/people/create') || /\/people\/[^/]+\/edit\/?$/.test(pathname)) {
        return 'form';
    }

    if (pathname.includes('/people')) {
        return 'list';
    }

    return null;
}

function measurePdvPersonFormContentHeight(doc) {
    const pcad = doc.querySelector('.erp-pcad');
    const actions = doc.querySelector('.erp-pcad-actions');

    if (! pcad || ! actions) {
        return null;
    }

    const top = Math.min(pcad.getBoundingClientRect().top, actions.getBoundingClientRect().top);
    const bottom = Math.max(pcad.getBoundingClientRect().bottom, actions.getBoundingClientRect().bottom);
    const height = Math.ceil(bottom - top);

    return height >= 120 ? height : null;
}

function applyPdvPersonOverlayLayout(overlay) {
    const iframe = overlay.querySelector('[data-erp-pdv-overlay-iframe], iframe.erp-pdv-overlay__iframe');
    const panel = overlay.querySelector('.erp-pdv-overlay__panel');
    const header = overlay.querySelector('.erp-pdv-overlay__header');

    if (! iframe || ! panel) {
        return;
    }

    let pathname = '';

    try {
        pathname = iframe.contentWindow?.location?.pathname || '';
    } catch (error) {
        return;
    }

    if (! pathname) {
        return;
    }

    const mode = resolvePdvPersonOverlayMode(pathname);

    if (! mode) {
        return;
    }

    overlay.classList.toggle('erp-pdv-overlay--person-list', mode === 'list');
    overlay.classList.toggle('erp-pdv-overlay--person-form', mode === 'form');

    if (mode === 'list') {
        panel.style.removeProperty('height');
        iframe.style.removeProperty('height');
        iframe.style.removeProperty('flex');
        iframe.style.removeProperty('flex-grow');
        iframe.style.removeProperty('flex-shrink');
        iframe.style.removeProperty('flex-basis');

        return;
    }

    let doc = null;

    try {
        doc = iframe.contentDocument;
    } catch (error) {
        return;
    }

    if (! doc?.body) {
        return;
    }

    const contentH = measurePdvPersonFormContentHeight(doc);

    if (! contentH) {
        return;
    }

    const headerH = header ? Math.ceil(header.getBoundingClientRect().height) : 37;
    const gap = 10;
    const maxPanel = Math.max(240, window.innerHeight - 16);
    const panelH = Math.min(headerH + contentH + gap, maxPanel);
    const iframeH = Math.max(160, panelH - headerH);

    panel.style.height = `${panelH}px`;
    iframe.style.flex = '0 0 auto';
    iframe.style.height = `${iframeH}px`;
}

function syncPdvPersonOverlays() {
    findPdvPersonOverlays().forEach((overlay) => applyPdvPersonOverlayLayout(overlay));
}

/**
 * Tela cheia "quiosque" ao abrir o PDV (esconde a barra do Windows).
 *
 * O navegador sÃ³ permite fullscreen com gesto do usuÃ¡rio. Em PWA standalone
 * o clique no atalho PDV jÃ¡ Ã© o gesto â€” tentamos na hora e, se falhar,
 * armamos de novo no prÃ³ximo clique/tecla dentro do PDV.
 */
function isErpPwaStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches
        || window.matchMedia('(display-mode: fullscreen)').matches
        || window.matchMedia('(display-mode: window-controls-overlay)').matches
        || window.navigator.standalone === true;
}

function armPdvKioskFullscreen() {
    if (document.fullscreenElement) {
        lockPdvEscapeKey();

        return;
    }

    // Em PWA, tenta entrar jÃ¡ (pode falhar se nÃ£o houver gesto nesta carga).
    if (isErpPwaStandalone()) {
        enterPdvFullscreen();
        if (document.fullscreenElement) {
            return;
        }
    }

    if (window.__erpPdvKioskArmed) {
        return;
    }

    const enterOnce = () => {
        window.__erpPdvKioskArmed = false;
        document.removeEventListener('pointerdown', enterOnce, true);
        document.removeEventListener('keydown', enterOnce, true);
        enterPdvFullscreen();
    };

    window.__erpPdvKioskArmed = true;
    window.__erpPdvKioskEnterOnce = enterOnce;
    document.addEventListener('pointerdown', enterOnce, true);
    document.addEventListener('keydown', enterOnce, true);
}

function enterPdvFullscreen() {
    if (document.fullscreenElement) {
        lockPdvEscapeKey();

        return Promise.resolve();
    }

    const target = document.documentElement;
    const request = typeof target.requestFullscreen === 'function'
        ? target.requestFullscreen({ navigationUI: 'hide' }).catch(() => {
            // Alguns Chromium/PWA rejeitam navigationUI â€” tenta sem opÃ§Ãµes.
            return target.requestFullscreen();
        })
        : (typeof target.webkitRequestFullscreen === 'function'
            ? Promise.resolve(target.webkitRequestFullscreen())
            : null);

    if (! request || typeof request.then !== 'function') {
        lockPdvEscapeKey();

        return Promise.resolve();
    }

    return request.then(lockPdvEscapeKey).catch(() => {
        // Bloqueado pelo navegador: mantÃ©m janela normal do PWA.
    });
}

function lockPdvEscapeKey() {
    try {
        if (navigator.keyboard && typeof navigator.keyboard.lock === 'function') {
            navigator.keyboard.lock(['Escape']).catch(() => {});
        }
    } catch (error) {
        // Keyboard Lock indisponÃ­vel: Esc sai da tela cheia (fallback do navegador).
    }
}

function exitPdvFullscreen() {
    window.__erpPdvKioskArmed = false;

    if (typeof window.__erpPdvKioskEnterOnce === 'function') {
        document.removeEventListener('pointerdown', window.__erpPdvKioskEnterOnce, true);
        document.removeEventListener('keydown', window.__erpPdvKioskEnterOnce, true);
        window.__erpPdvKioskEnterOnce = null;
    }

    try {
        if (navigator.keyboard && typeof navigator.keyboard.unlock === 'function') {
            navigator.keyboard.unlock();
        }
    } catch (error) {
        // Ignora: nada a desbloquear.
    }

    if (document.fullscreenElement && document.exitFullscreen) {
        document.exitFullscreen().catch(() => {});
    }
}

function pdvSairOverlayEl() {
    return document.getElementById('erp-pdv-sair-overlay');
}

function isPdvSairOverlayOpen() {
    const el = pdvSairOverlayEl();

    return !!(el && el.classList.contains('is-open'));
}

function showPdvSairOverlay() {
    const el = pdvSairOverlayEl();

    if (! el) {
        return;
    }

    el.hidden = false;
    el.classList.add('is-open');
    window.requestAnimationFrame(() => {
        document.getElementById('erp-pdv-sair-sim')?.focus();
    });
}

function hidePdvSairOverlay() {
    const el = pdvSairOverlayEl();

    if (el) {
        el.classList.remove('is-open');
        el.hidden = true;
    }
}

window.showPdvSairOverlay = showPdvSairOverlay;
window.hidePdvSairOverlay = hidePdvSairOverlay;
window.isPdvSairOverlayOpen = isPdvSairOverlayOpen;

/** Garante fullscreen no gesto do operador (F2 / clique em Abrir caixa). */
function ensurePdvFullscreenFromUserGesture() {
    if (! document.querySelector('.erp-pdv-page')) {
        return;
    }

    void enterPdvFullscreen();
}

let pdvFiscalProgressTimer = null;
let pdvFiscalProgressWatchdogTimer = null;
let pdvFiscalProgressStepIndex = 0;
let pdvFiscalProgressActive = false;

const PDV_FISCAL_PROGRESS_WATCHDOG_MS = 90000;

const PDV_FISCAL_ELLIPSIS = '\u2026';

/*
 * O servidor não faz stream de etapas (o stream Livewire corrompia a resposta final). Validação, gravação
 * da venda, XML e assinatura levam frações de segundo (medido em nfce-tempos.log); o resto é a SEFAZ.
 * Por isso as etapas locais avançam por tempo e a etapa SEFAZ fica ativa com o tempo decorrido até a
 * resposta chegar. Autorização ou erro continuam decididos só pela resposta do servidor.
 */
const PDV_FISCAL_PROGRESS_TIMELINE_MS = [0, 700, 1300, 1800];

const PDV_FISCAL_PROGRESS_SHOW_SECONDS_FROM = 3;

let pdvFiscalProgressStartedAt = 0;
let pdvFiscalProgressSeconds = -1;

function bindPdvFiscalTransmitTriggers() {
    if (window.__erpPdvFiscalTransmitTriggersBound) {
        return;
    }

    window.__erpPdvFiscalTransmitTriggersBound = true;

    document.addEventListener('click', (event) => {
        const button = event.target.closest('.erp-pdv-finalizar__operacao-btn--fiscal');

        if (! button || button.disabled) {
            return;
        }

        window.setTimeout(() => {
            const footer = document.querySelector('.erp-pdv-finalizar__footer-actions');

            // Pix / SuperTEF pendente: nÃ£o inicia overlay fiscal (cobria o modal).
            if (footer?.dataset?.pixQr === '1' || footer?.dataset?.supertef === '1') {
                return;
            }

            if (document.querySelector('.erp-pdv-pix-qr, #erp-pdv-pix-qr-title, #erp-pdv-supertef-title, #erp-pdv-canhoto-title, .erp-pdv-finalizar-aviso')) {
                return;
            }

            startPdvFiscalTransmitProgress();
        }, 120);
    }, true);
}

/**
 * No PDV, clique do mouse sÃ³ vale em botÃµes, grid, inputs e modais.
 * Clique em Ã¡rea â€œmortaâ€ (tÃ­tulo, foto, totais, statusâ€¦) devolve o foco ao cÃ³digo.
 */
function bindPdvClickGuard() {
    if (window.__erpPdvClickGuardBound) {
        return;
    }

    window.__erpPdvClickGuardBound = true;

    const allowedSelector = [
        'button',
        'a[href]',
        'input',
        'select',
        'textarea',
        'label',
        'summary',
        '[role="button"]',
        '[role="dialog"]',
        '[role="listbox"]',
        '[role="option"]',
        '[contenteditable="true"]',
        '.erp-pdv__grid-row',
        '.erp-pdv__tool-btn',
        '.erp-pdv__search-field',
        '.erp-pdv__search-input',
        '.erp-pdv__total-input',
        '.erp-pdv__total-box--active',
        '.erp-pdv__status-action',
        '.erp-pdv-modal',
        '.erp-pdv-overlay',
        '.erp-pdv-naoencontrado',
        '.erp-pdv-fiscal-overlay',
        '[data-erp-pdv-fiscal-progress]',
        '[data-erp-pdv-clickable]',
    ].join(',');

    document.addEventListener('mousedown', (event) => {
        if (event.button !== 0) {
            return;
        }

        const target = event.target;

        if (! (target instanceof Element)) {
            return;
        }

        const pdv = target.closest('.erp-pdv--click-guard');

        if (! pdv) {
            return;
        }

        // Cadastro embutido / overlay fora do fluxo principal.
        if (document.querySelector('.erp-pdv-overlay')) {
            return;
        }

        // Qualquer clique dentro de modal/overlay fiscal Ã© vÃ¡lido.
        if (target.closest('.erp-pdv-modal, .erp-pdv-overlay, .erp-pdv-naoencontrado, [data-erp-pdv-fiscal-progress]')) {
            return;
        }

        if (target.closest(allowedSelector)) {
            return;
        }

        // Permite arrastar a barra de rolagem do grid.
        if (target.closest('.erp-pdv__grid-wrap') && isPdvScrollbarClick(event, target.closest('.erp-pdv__grid-wrap'))) {
            return;
        }

        event.preventDefault();

        if (pdv.dataset.caixaAberto === '1') {
            focusPdvSearchField();
        }
    }, true);
}

/**
 * Fluxo normal (sem Caixa RÃ¡pido): clique volta o passo do lanÃ§amento.
 * Qtde volta do PreÃ§o; CÃ³digo volta de Qtde/PreÃ§o.
 * Feito no JS porque o campo do passo inativo Ã© readonly e wire:mousedown nÃ£o
 * chega ao servidor â€” mesmo padrÃ£o do Enter nas grades.
 */
function bindPdvLaunchStepBack() {
    if (window.__erpPdvLaunchStepBackBound) {
        return;
    }

    window.__erpPdvLaunchStepBackBound = true;

    document.addEventListener('mousedown', (event) => {
        if (event.button !== 0) {
            return;
        }

        const target = event.target;

        if (! (target instanceof Element)) {
            return;
        }

        const qtdInput = document.getElementById('erp-pdv-launch-qtd');
        const qtdBox = qtdInput?.closest('.erp-pdv__total-box');
        const precoBox = document.getElementById('erp-pdv-launch-preco')?.closest('.erp-pdv__total-box');

        if (! qtdBox || ! precoBox) {
            return;
        }

        const passoQtd = qtdBox.classList.contains('erp-pdv__total-box--active');
        const passoPreco = precoBox.classList.contains('erp-pdv__total-box--active');

        // Sem lanÃ§amento em andamento: nada a voltar.
        if (! passoQtd && ! passoPreco) {
            return;
        }

        const component = getErpPdvComponent();

        if (! component) {
            return;
        }

        if (target.closest('#erp-pdv-search, .erp-pdv__search-field')) {
            component.call('voltarPdvLaunchPara', 'search');

            return;
        }

        if (passoPreco && qtdBox.contains(target)) {
            event.preventDefault();

            // Libera e foca na hora: o clique jÃ¡ deixa o caret na quantidade.
            qtdInput.removeAttribute('readonly');

            try {
                qtdInput.focus({ preventScroll: true });
            } catch (_) {
                qtdInput.focus();
            }

            qtdInput.select?.();
            component.call('voltarPdvLaunchPara', 'qtd');
        }
    }, true);
}

/** Mesmo parse do ErpMoney::parseBr ("1.234,5" ou "1.5"). */
function parsePdvLaunchNumero(raw) {
    const valor = String(raw ?? '').trim();

    if (valor === '') {
        return 0;
    }

    const numero = ! valor.includes(',') && /^[+-]?(\d+\.?\d*|\.\d+)$/.test(valor)
        ? Number(valor)
        : Number(valor.replace(/\./g, '').replace(',', '.'));

    return Number.isFinite(numero) ? numero : 0;
}

/** Subtotal Qtde × Preço sem round-trip (a Qtde não usa wire:model.live). */
function atualizarPdvLaunchSubtotal() {
    const alvo = document.getElementById('erp-pdv-launch-subtotal');

    if (! alvo) {
        return;
    }

    const qtd = Math.max(0, parsePdvLaunchNumero(document.getElementById('erp-pdv-launch-qtd')?.value));
    const preco = parsePdvLaunchNumero(document.getElementById('erp-pdv-launch-preco')?.value);
    const total = Math.round((qtd * preco + Number.EPSILON) * 100) / 100;

    alvo.textContent = total.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

/**
 * Enter na Qtde: passa destaque e foco ao Preço na hora, quando o servidor marcou
 * data-erp-pdv-launch-foco-local="1" (preço não depende da quantidade).
 * O wire:keydown.enter continua gravando a quantidade; por isso só preventDefault.
 */
function bindPdvLaunchQtdEnter() {
    if (window.__erpPdvLaunchQtdEnterBound) {
        return;
    }

    window.__erpPdvLaunchQtdEnterBound = true;

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing) {
            return;
        }

        const qtdInput = event.target;

        if (! (qtdInput instanceof HTMLInputElement) || qtdInput.id !== 'erp-pdv-launch-qtd') {
            return;
        }

        qtdInput.dataset.erpPdvLaunchLocal = '0';

        const qtdBox = qtdInput.closest('.erp-pdv__total-box');
        const precoInput = document.getElementById('erp-pdv-launch-preco');
        const precoBox = precoInput?.closest('.erp-pdv__total-box');

        if (
            ! qtdBox
            || ! precoInput
            || ! precoBox
            || qtdInput.dataset.erpPdvLaunchFocoLocal !== '1'
            || ! qtdBox.classList.contains('erp-pdv__total-box--active')
            || parsePdvLaunchNumero(qtdInput.value) <= 0
        ) {
            return;
        }

        event.preventDefault();
        qtdInput.dataset.erpPdvLaunchLocal = '1';
        qtdBox.classList.remove('erp-pdv__total-box--active');
        precoBox.classList.add('erp-pdv__total-box--active');
        qtdInput.setAttribute('readonly', 'readonly');
        atualizarPdvLaunchSubtotal();
        window.__erpPdvForceSearchFocusUntil = 0;
        precoInput.removeAttribute('readonly');

        try {
            precoInput.focus({ preventScroll: true });
        } catch (_) {
            precoInput.focus();
        }

        precoInput.select?.();
    }, true);

    document.addEventListener('input', (event) => {
        if (event.target instanceof HTMLInputElement && event.target.id === 'erp-pdv-launch-qtd') {
            atualizarPdvLaunchSubtotal();
        }
    });
}

function isPdvScrollbarClick(event, scrollEl) {
    if (! scrollEl) {
        return false;
    }

    const rect = scrollEl.getBoundingClientRect();
    const hasVScroll = scrollEl.scrollHeight > scrollEl.clientHeight + 1;
    const hasHScroll = scrollEl.scrollWidth > scrollEl.clientWidth + 1;
    const sb = 18;

    if (hasVScroll && event.clientX >= rect.right - sb) {
        return true;
    }

    if (hasHScroll && event.clientY >= rect.bottom - sb) {
        return true;
    }

    return false;
}

function getPdvFiscalTransmitProgressOverlay() {
    return document.querySelector('[data-erp-pdv-fiscal-progress]');
}

function resetPdvFiscalTransmitProgressUi(overlay) {
    if (! overlay) {
        return;
    }

    pdvFiscalProgressStepIndex = 0;

    const panel = overlay.querySelector('[data-erp-pdv-fiscal-progress-panel]') ?? overlay;
    const steps = Array.from(panel.querySelectorAll('[data-erp-pdv-fiscal-step]'));
    const statusEl = panel.querySelector('[data-erp-pdv-fiscal-step-status]');
    const barEl = panel.querySelector('[data-erp-pdv-fiscal-step-bar]');

    steps.forEach((step, index) => {
        step.classList.toggle('is-active', index === 0);
        step.classList.toggle('is-done', false);
    });

    if (statusEl && steps[0]) {
        statusEl.textContent = `${steps[0].textContent.trim()}${PDV_FISCAL_ELLIPSIS}`;
    }

    if (barEl) {
        barEl.style.width = '12%';
    }
}

/**
 * Marca a etapa 0..4 no overlay (avanço estimado no cliente ou payload do stream, se voltar a existir).
 */
function setPdvFiscalTransmitProgressStep(stepIndex, label) {
    const overlay = getPdvFiscalTransmitProgressOverlay();

    if (! overlay) {
        return;
    }

    if (! pdvFiscalProgressActive) {
        pdvFiscalProgressActive = true;
        overlay.classList.add('is-visible');
        overlay.setAttribute('aria-busy', 'true');
    }

    const panel = overlay.querySelector('[data-erp-pdv-fiscal-progress-panel]') ?? overlay;
    const steps = Array.from(panel.querySelectorAll('[data-erp-pdv-fiscal-step]'));
    const statusEl = panel.querySelector('[data-erp-pdv-fiscal-step-status]');
    const barEl = panel.querySelector('[data-erp-pdv-fiscal-step-bar]');
    const target = Math.max(0, Math.min(steps.length - 1, Number(stepIndex) || 0));

    pdvFiscalProgressStepIndex = target;

    steps.forEach((step, index) => {
        step.classList.toggle('is-done', index < target);
        step.classList.toggle('is-active', index === target);
    });

    const text = (label && String(label).trim()) || (steps[target] ? steps[target].textContent.trim() : '');

    if (statusEl && text) {
        statusEl.textContent = text.endsWith(PDV_FISCAL_ELLIPSIS) || text.endsWith('...') ? text : `${text}${PDV_FISCAL_ELLIPSIS}`;
    }

    if (barEl && steps.length > 0) {
        barEl.style.width = `${Math.min(100, Math.round(((target + 1) / steps.length) * 100))}%`;
    }
}

window.__erpPdvSetFiscalStep = setPdvFiscalTransmitProgressStep;

function applyPdvFiscalProgressStreamPayload(raw) {
    const text = String(raw || '').trim();

    if (! text) {
        return;
    }

    try {
        const data = JSON.parse(text);
        setPdvFiscalTransmitProgressStep(data.step, data.label);
    } catch (_e) {
        // ignore
    }
}

function bindPdvFiscalProgressStreamObserver() {
    const streamEl = document.querySelector('[data-erp-pdv-fiscal-progress-stream]');

    if (! streamEl || window.__erpPdvFiscalStreamObserverBound) {
        return;
    }

    window.__erpPdvFiscalStreamObserverBound = true;

    const observer = new MutationObserver(() => {
        applyPdvFiscalProgressStreamPayload(streamEl.textContent);
    });

    observer.observe(streamEl, {
        childList: true,
        characterData: true,
        subtree: true,
    });
}

function clearPdvFiscalTransmitWatchdog() {
    if (pdvFiscalProgressWatchdogTimer) {
        window.clearTimeout(pdvFiscalProgressWatchdogTimer);
        pdvFiscalProgressWatchdogTimer = null;
    }
}

function stopPdvFiscalTransmitProgress() {
    pdvFiscalProgressActive = false;
    clearPdvFiscalTransmitWatchdog();

    if (pdvFiscalProgressTimer) {
        window.clearInterval(pdvFiscalProgressTimer);
        pdvFiscalProgressTimer = null;
    }
}

function notifyPdvFiscalProgressStuck(message, title = 'NFC-e â€” atenÃ§Ã£o') {
    try {
        if (typeof FilamentNotification !== 'undefined') {
            new FilamentNotification()
                .title(title)
                .body(message)
                .warning()
                .persistent()
                .send();

            return;
        }
    } catch (_e) {
        // fallback abaixo
    }

    window.alert(message);
}

function forceHidePdvFiscalTransmitProgressStuck(reason) {
    if (! pdvFiscalProgressActive) {
        const overlay = getPdvFiscalTransmitProgressOverlay();

        if (! overlay?.classList.contains('is-visible')) {
            return;
        }
    }

    hidePdvFiscalTransmitProgress();
    notifyPdvFiscalProgressStuck(
        reason
        || 'A finalizaÃ§Ã£o da NFC-e nÃ£o respondeu a tempo. Confira em Vendas/NFC-e: se a venda nÃ£o aparecer, tente de novo; se aparecer sem NFC-e, transmita ou use contingÃªncia.'
    );
}

function startPdvFiscalTransmitProgress() {
    if (document.querySelector('.erp-pdv-pix-qr, #erp-pdv-pix-qr-title, #erp-pdv-supertef-title')) {
        return;
    }

    const overlay = getPdvFiscalTransmitProgressOverlay();

    if (! overlay) {
        return;
    }

    stopPdvFiscalTransmitProgress();
    bindPdvFiscalProgressStreamObserver();
    pdvFiscalProgressActive = true;
    overlay.classList.add('is-visible');
    overlay.setAttribute('aria-busy', 'true');
    resetPdvFiscalTransmitProgressUi(overlay);
    setPdvFiscalTransmitProgressStep(0);

    pdvFiscalProgressStartedAt = Date.now();
    pdvFiscalProgressSeconds = -1;
    pdvFiscalProgressTimer = window.setInterval(tickPdvFiscalTransmitProgress, 500);

    // Livewire/SEFAZ podem morrer sem dispatch de hide: não deixar o operador preso.
    // A venda pode já estar gravada e a NFC-e ainda em transmissão no servidor: não orientar a refazer.
    pdvFiscalProgressWatchdogTimer = window.setTimeout(() => {
        pdvFiscalProgressWatchdogTimer = null;
        forceHidePdvFiscalTransmitProgressStuck(
            'A transmiss\u00e3o da NFC-e est\u00e1 demorando mais que o normal e pode ainda estar em andamento. '
            + 'N\u00e3o refa\u00e7a a venda: aguarde e confira em Vendas/NFC-e. Se a venda aparecer sem NFC-e autorizada, '
            + 'consulte (F4) ou transmita (F5) por l\u00e1.'
        );
    }, PDV_FISCAL_PROGRESS_WATCHDOG_MS);
}

function tickPdvFiscalTransmitProgress() {
    if (! pdvFiscalProgressActive) {
        return;
    }

    const elapsed = Date.now() - pdvFiscalProgressStartedAt;
    const last = PDV_FISCAL_PROGRESS_TIMELINE_MS.length - 1;
    let step = 0;

    PDV_FISCAL_PROGRESS_TIMELINE_MS.forEach((at, index) => {
        if (elapsed >= at) {
            step = index;
        }
    });

    if (step !== pdvFiscalProgressStepIndex) {
        setPdvFiscalTransmitProgressStep(step);
    }

    const seconds = Math.floor(elapsed / 1000);

    if (step !== last || seconds < PDV_FISCAL_PROGRESS_SHOW_SECONDS_FROM || seconds === pdvFiscalProgressSeconds) {
        return;
    }

    pdvFiscalProgressSeconds = seconds;

    const overlay = getPdvFiscalTransmitProgressOverlay();
    const panel = overlay?.querySelector('[data-erp-pdv-fiscal-progress-panel]') ?? overlay;
    const statusEl = panel?.querySelector('[data-erp-pdv-fiscal-step-status]');
    const stepEl = panel?.querySelectorAll('[data-erp-pdv-fiscal-step]')[last];

    if (statusEl && stepEl) {
        statusEl.textContent = `${stepEl.textContent.trim()}${PDV_FISCAL_ELLIPSIS} ${seconds} s`;
    }
}

function hidePdvFiscalTransmitProgress() {
    stopPdvFiscalTransmitProgress();

    document.querySelectorAll('.erp-pdv-fiscal-progress').forEach((overlay) => {
        overlay.classList.remove('is-visible');
        overlay.setAttribute('aria-busy', 'false');
    });

    resetPdvFiscalTransmitProgressUi(getPdvFiscalTransmitProgressOverlay());
}

function focusPdvSearchField() {
    const delays = [0, 20, 60, 120, 250, 450, 800, 1200, 1800, 2400];

    delays.forEach((delay) => {
        window.setTimeout(() => {
            tryFocusPdvSearchField();
        }, delay);
    });
}

function getPdvRootEl() {
    return document.querySelector('.erp-pdv');
}

function normalizePdvBalancaSettings(raw) {
    if (! raw || typeof raw !== 'object' || Array.isArray(raw)) {
        return null;
    }

    return {
        marca: String(raw.marca || ''),
        port: String(raw.port || ''),
        baudRate: Number(raw.baudRate) || 9600,
        dataBits: Number(raw.dataBits) || 8,
        parity: String(raw.parity || 'None'),
        stopBits: String(raw.stopBits || '1'),
        handshake: String(raw.handshake || 'None'),
    };
}

function resolvePdvScaleSettingsFromEvent(payload) {
    if (! payload) {
        return null;
    }

    if (payload.settings && typeof payload.settings === 'object') {
        return normalizePdvBalancaSettings(payload.settings);
    }

    if (Array.isArray(payload)) {
        const first = payload[0];

        if (first?.settings && typeof first.settings === 'object') {
            return normalizePdvBalancaSettings(first.settings);
        }

        if (first?.port) {
            return normalizePdvBalancaSettings(first);
        }
    }

    if (payload.port) {
        return normalizePdvBalancaSettings(payload);
    }

    return null;
}

function getPdvBalancaSettings() {
    const raw = getPdvRootEl()?.dataset?.balancaSettings;

    if (! raw) {
        return null;
    }

    try {
        return normalizePdvBalancaSettings(JSON.parse(raw));
    } catch (error) {
        return null;
    }
}

function setPdvScaleReadingStatus(message) {
    const legend = document.querySelector('.erp-pdv__search-legend');
    const root = getPdvRootEl();

    if (root) {
        root.classList.toggle('is-reading-scale', !! message);
    }

    if (! legend) {
        return;
    }

    if (message) {
        if (legend.dataset.erpScaleLegend == null) {
            legend.dataset.erpScaleLegend = legend.textContent || 'CÃ³digo:';
        }

        legend.textContent = message;
        legend.classList.add('erp-pdv__search-legend--scale');

        return;
    }

    if (legend.dataset.erpScaleLegend != null) {
        legend.textContent = legend.dataset.erpScaleLegend;
        delete legend.dataset.erpScaleLegend;
    }

    legend.classList.remove('erp-pdv__search-legend--scale');
}

function waitPdvMs(ms) {
    return new Promise((resolve) => window.setTimeout(resolve, ms));
}

async function findPdvLivewireComponentWithRetry(attempts = 6, delayMs = 50) {
    for (let i = 0; i < attempts; i += 1) {
        const component = findPdvLivewireComponent();

        if (component) {
            return component;
        }

        await waitPdvMs(delayMs);
    }

    return null;
}

function withPdvTimeout(promise, ms, message) {
    let timer = null;

    const timeout = new Promise((_, reject) => {
        timer = window.setTimeout(() => {
            reject(new Error(message || 'Tempo esgotado ao ler a balanÃ§a.'));
        }, ms);
    });

    return Promise.race([promise, timeout]).finally(() => {
        if (timer != null) {
            window.clearTimeout(timer);
        }
    });
}

async function callPdvScaleFallback(component, message) {
    const text = message || 'Informe a quantidade em kg manualmente.';
    const livewire = (component && typeof component.call === 'function')
        ? component
        : getErpPdvComponent();

    if (livewire && typeof livewire.call === 'function') {
        try {
            await Promise.resolve(livewire.call('beginScaleWeightFallback', text));

            return;
        } catch (error) {
            console.warn('[PDV balanÃ§a] fallback Livewire falhou:', error);
        }
    }

    window.alert('NÃ£o foi possÃ­vel ler a balanÃ§a.\n' + text);
}

async function readPdvScaleWeightAndConfirm(settingsFromServer) {
    if (window.__erpPdvScaleReading) {
        return;
    }

    window.__erpPdvScaleReading = true;
    setPdvScaleReadingStatus('Lendo balanÃ§aâ€¦');

    let component = null;

    try {
        component = await findPdvLivewireComponentWithRetry();

        if (! component || typeof component.call !== 'function') {
            component = getErpPdvComponent();
        }

        if (! component || typeof component.call !== 'function') {
            console.warn('[PDV balanÃ§a] componente Livewire nÃ£o encontrado.');
            setPdvScaleReadingStatus(null);
            window.alert('NÃ£o foi possÃ­vel ler a balanÃ§a.\nRecarregue o PDV (Ctrl+F5) e tente de novo.');

            return;
        }

        const fromServer = normalizePdvBalancaSettings(settingsFromServer);
        const settings = (fromServer?.port ? fromServer : null) || getPdvBalancaSettings();

        if (! settings?.port) {
            await callPdvScaleFallback(
                component,
                'Configure a porta COM da balanÃ§a no terminal e recarregue o PDV (Ctrl+F5).',
            );

            return;
        }

        if (! window.ErpDeviceService?.readScale) {
            await callPdvScaleFallback(component, 'Device Service nÃ£o estÃ¡ disponÃ­vel neste navegador.');

            return;
        }

        const ensured = await withPdvTimeout(
            window.ErpDeviceService.ensureLocal(),
            5000,
            'Tempo esgotado ao conectar o Device Service.',
        );

        if (! ensured?.ok) {
            throw new Error('Device Service local nÃ£o estÃ¡ em execuÃ§Ã£o.');
        }

        if (ensured.started) {
            setPdvScaleReadingStatus('Iniciando balanÃ§aâ€¦');
            await waitPdvMs(1200);
        }

        setPdvScaleReadingStatus(`Lendo ${settings.port}â€¦`);
        const result = await withPdvTimeout(
            window.ErpDeviceService.readScale(settings),
            8000,
            'Tempo esgotado ao ler a balanÃ§a. Confira a COM e o simulador.',
        );
        const weight = Number(result?.weightKg);

        if (! Number.isFinite(weight) || weight <= 0) {
            throw new Error(result?.message || 'Peso invÃ¡lido retornado pela balanÃ§a.');
        }

        setPdvScaleReadingStatus(null);
        const livewire = (component && typeof component.call === 'function')
            ? component
            : getErpPdvComponent();

        if (! livewire || typeof livewire.call !== 'function') {
            throw new Error('Componente Livewire do PDV nÃ£o disponÃ­vel. Recarregue (Ctrl+F5).');
        }

        await Promise.resolve(livewire.call('applyScaleWeightAndConfirm', weight));
    } catch (error) {
        setPdvScaleReadingStatus(null);
        await callPdvScaleFallback(
            component,
            error?.message || 'NÃ£o foi possÃ­vel comunicar com a balanÃ§a.',
        );
    } finally {
        window.__erpPdvScaleReading = false;
        setPdvScaleReadingStatus(null);
    }
}

window.readPdvScaleWeightAndConfirm = readPdvScaleWeightAndConfirm;

/** Fila de leituras do scanner: captura instantÃ¢nea, processamento sequencial. */
const pdvScanQueue = [];
let pdvScanProcessing = false;

/*
 * Livewire só serializa requisições do mesmo componente: página e PdvHotPath vão em paralelo.
 * Um bip junto de um F6/delegação da página faria as duas gravarem a sessão do cupom ao mesmo tempo.
 */
let pdvPaginaCommitsPendentes = 0;
const pdvPaginaOciosaResolvers = [];

function pdvEhComponentePagina(component) {
    const el = component?.el;

    return el instanceof Element
        && ! el.hasAttribute('data-erp-pdv-hot-path')
        && el.querySelector('[data-erp-pdv-hot-path]') !== null;
}

/** Sem prazo: enviar o bip junto de uma requisição da página pode perder o item ou ressuscitar um cancelado. */
function aguardarPaginaPdvOciosa() {
    if (pdvPaginaCommitsPendentes === 0) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        pdvPaginaOciosaResolvers.push(resolve);
    });
}

/** Livewire nunca resolve a promessa de call() quando a requisição falha; sem isso a fila do leitor trava. */
let pdvBipFalhaObservador = null;

function chamarBipObservado(component, code, tipo) {
    return new Promise((resolve) => {
        pdvBipFalhaObservador = () => resolve('falha');
        component.call('handlePdvSearchEnter', code, tipo).then(() => resolve('ok'), () => resolve('falha'));
    }).finally(() => {
        pdvBipFalhaObservador = null;
    });
}

window.__erpPdvScanQueueProcessing = function () {
    return pdvScanProcessing;
};

window.__erpPdvScanQueueBusy = function () {
    return pdvScanProcessing || pdvScanQueue.length > 0;
};

window.clearPdvScanQueue = function clearPdvScanQueue(reason = '') {
    pdvScanQueue.length = 0;

    if (reason) {
        console.debug('[PDV scan queue] cleared', reason);
    }
};

function normalizePdvScanCode(raw) {
    return String(raw ?? '').trim().toUpperCase();
}

function isValidEan13(code) {
    if (! /^\d{13}$/.test(code)) {
        return false;
    }

    let sum = 0;

    for (let i = 0; i < 12; i++) {
        sum += Number(code[i]) * (i % 2 === 0 ? 1 : 3);
    }

    const check = (10 - (sum % 10)) % 10;

    return check === Number(code[12]);
}

/**
 * Fallback: sÃ³ divide 26 dÃ­gitos quando os dois blocos sÃ£o EAN-13 vÃ¡lidos.
 *
 * @returns {string[]|null}
 */
function trySplitConcatenatedEan13(code) {
    if (code.length !== 26 || ! /^\d{26}$/.test(code)) {
        return null;
    }

    const first = code.slice(0, 13);
    const second = code.slice(13, 26);

    if (! isValidEan13(first) || ! isValidEan13(second)) {
        console.warn('SCANNER_CONCATENATED_INPUT', {
            code,
            length: 26,
            action: 'passthrough',
            reason: 'split_rejected_check_digit',
        });

        return null;
    }

    console.warn('SCANNER_CONCATENATED_INPUT', {
        code,
        length: 26,
        action: 'split_gtin13x2',
        parts: [first, second],
    });

    return [first, second];
}

/**
 * Enter/CR Ã© o delimitador principal; nÃ£o descarta cÃ³digos longos genericamente.
 *
 * @returns {string[]}
 */
function expandPdvScanCode(code) {
    if (! /^\d+$/.test(code)) {
        return [code];
    }

    const split = trySplitConcatenatedEan13(code);

    if (split) {
        return split;
    }

    if (code.length > 14) {
        console.warn('SCANNER_CONCATENATED_INPUT', {
            code,
            length: code.length,
            action: 'passthrough',
        });
    }

    return [code];
}

function hasPdvProdutoNaoEncontradoOpen(pdv = document.querySelector('.erp-pdv')) {
    if (! pdv) {
        return false;
    }

    return pdvQueryVisible(pdv, '[data-erp-pdv-produto-nao-encontrado]') !== null;
}

window.enqueuePdvScan = function enqueuePdvScan(raw, options = {}) {
    const normalized = normalizePdvScanCode(raw);

    if (! normalized) {
        if (options.allowEmpty) {
            // Com aviso "Produto não encontrado" ativo ou consulta em andamento,
            // Enter com código vazio não pode abrir o fechamento.
            if (hasPdvProdutoNaoEncontradoOpen()) {
                tryFocusPdvSearchField();

                return;
            }

            if (pdvScanProcessing || pdvScanQueue.length > 0) {
                return;
            }

            pdvScanQueue.push({ code: '', tipo: getPdvTipoCodigo() });
            void processPdvScanQueue();
        }

        return;
    }

    // Tipo fixado na leitura: trocar com Insert depois não muda códigos já enfileirados.
    const tipo = getPdvTipoCodigo();

    for (const code of expandPdvScanCode(normalized)) {
        if (code) {
            pdvScanQueue.push({ code, tipo });
        }
    }

    void processPdvScanQueue();
};

async function processPdvScanQueue() {
    if (pdvScanProcessing) {
        return;
    }

    pdvScanProcessing = true;

    try {
        while (pdvScanQueue.length > 0) {
            const pdv = document.querySelector('.erp-pdv');

            if (pdvHasBlockingUi(pdv)) {
                break;
            }

            const { code, tipo } = pdvScanQueue.shift();

            if (code === '' && hasPdvProdutoNaoEncontradoOpen(pdv)) {
                continue;
            }

            const component = findPdvScanComponent();

            if (! component) {
                continue;
            }

            try {
                if (component === findPdvHotPathComponent()) {
                    await aguardarPaginaPdvOciosa();
                }

                await flushPdvSearchSelectionSync(component);

                if (await chamarBipObservado(component, code, tipo) === 'falha') {
                    // Sem reenvio automático: o servidor pode ter lançado o item antes de falhar.
                    // A grade volta a mostrar o cupom do servidor para o operador conferir.
                    playPdvErrorBeep();
                    findPdvHotPathComponent()?.call('reloadCupomFromSession');
                }

                syncPdvHotPathChrome();
            } catch (error) {
                console.error('[PDV scan queue]', code, error);
            }

            tryFocusPdvSearchField();
        }
    } finally {
        pdvScanProcessing = false;
        tryFocusPdvSearchField();

        if (pdvScanQueue.length > 0 && ! pdvHasBlockingUi(document.querySelector('.erp-pdv'))) {
            void processPdvScanQueue();
        }
    }
}

function resumePdvScanQueueIfNeeded() {
    if (pdvScanProcessing || pdvScanQueue.length === 0) {
        return;
    }

    const pdv = document.querySelector('.erp-pdv');

    if (pdvHasBlockingUi(pdv)) {
        return;
    }

    void processPdvScanQueue();
}


function findPdvHotPathComponent() {
    const el = document.querySelector('[data-erp-pdv-hot-path]');
    if (! el) {
        return null;
    }

    const wireId = el.getAttribute('wire:id') || el.closest('[wire\\:id]')?.getAttribute('wire:id');
    if (wireId && window.Livewire?.find) {
        try {
            return window.Livewire.find(wireId);
        } catch (e) {
            // fall through
        }
    }

    return null;
}

/** PreferÃªncia: child leve do bip; fallback: pÃ¡gina PDV. */
function findPdvScanComponent() {
    return findPdvHotPathComponent() || findPdvLivewireComponent();
}

function syncPdvHotPathChrome() {
    const meta = document.querySelector('.erp-pdv__hot-path-meta');
    if (! meta) {
        return;
    }

    const total = meta.getAttribute('data-cupom-total');
    const grand = document.querySelector('.erp-pdv__total-box--grand .erp-pdv__total-value');
    if (grand && total) {
        grand.textContent = 'R$ ' + total;
    }

    const qtd = meta.getAttribute('data-flash-qtd');
    const preco = meta.getAttribute('data-flash-preco');
    const flashTotal = meta.getAttribute('data-flash-total');
    if (qtd) {
        const boxes = document.querySelectorAll('.erp-pdv__totals .erp-pdv__total-box:not(.erp-pdv__total-box--grand)');
        // Layout lateral: Ãºltimos 3 boxes antes do grand sÃ£o qtd/preÃ§o/subtotal (quando nÃ£o em launch).
        const flashTargets = Array.from(document.querySelectorAll('.erp-pdv__totals .erp-pdv__total-box'))
            .filter((el) => ! el.classList.contains('erp-pdv__total-box--grand'));
        if (flashTargets.length >= 3) {
            const [b0, b1, b2] = flashTargets.slice(-3);
            [b0, b1, b2].forEach((b) => b.classList.add('erp-pdv__total-box--flash'));
            const v0 = b0.querySelector('.erp-pdv__total-value');
            const v1 = b1.querySelector('.erp-pdv__total-value');
            const v2 = b2.querySelector('.erp-pdv__total-value');
            if (v0) v0.textContent = qtd;
            if (v1) v1.textContent = preco || '0,00';
            if (v2) v2.textContent = flashTotal || '0,00';
        }
    }

    const foto = meta.getAttribute('data-preview-foto') || '';
    const photoWrap = document.querySelector('[data-erp-pdv-product-photo]');
    // Só remove quando o hot path trocou para produto sem foto (não encontrado/delegado não mudam o meta).
    const trocouParaSemFoto = foto === '' && pdvHotPathFotoAplicada !== null && pdvHotPathFotoAplicada !== '';
    pdvHotPathFotoAplicada = foto;
    if (photoWrap && foto) {
        let img = photoWrap.querySelector('img');
        if (! img) {
            img = document.createElement('img');
            img.className = 'erp-pdv__product-photo-img';
            img.alt = 'Foto do produto';
            photoWrap.appendChild(img);
        }
        img.src = foto;
    } else if (photoWrap && trocouParaSemFoto) {
        photoWrap.querySelector('img')?.remove();
    }
}

let pdvHotPathFotoAplicada = null;

function clearPdvFlashLancamentoLocal() {
    const component = findPdvHotPathComponent() || findPdvLivewireComponent();

    // Atualiza snapshot Livewire sem request (nÃ£o compete com a fila do bip).
    if (component && typeof component.set === 'function') {
        try {
            component.set('pdvFlashQtd', null, false);
            component.set('pdvFlashPreco', null, false);
            component.set('pdvFlashTotal', null, false);
        } catch (e) {
            // ignore
        }
    }

    const flashBoxes = document.querySelectorAll('.erp-pdv__total-box--flash');

    if (flashBoxes.length === 0) {
        return;
    }

    flashBoxes.forEach((box, index) => {
        box.classList.remove('erp-pdv__total-box--flash');
        const value = box.querySelector('.erp-pdv__total-value');

        if (value) {
            value.textContent = index === 0 ? '0' : '0,00';
        }
    });
}

function findPdvLivewireComponent() {
    // Mesma resoluÃ§Ã£o do restante do PDV (Livewire.find / wire:id).
    // Livewire.all() pode devolver instÃ¢ncias internas sem .call().
    return getErpPdvComponent();
}

function pdvUiElementVisible(el) {
    if (! (el instanceof Element)) {
        return false;
    }

    if (el.hidden && ! el.classList.contains('is-open')) {
        return false;
    }

    const style = window.getComputedStyle(el);

    return style.display !== 'none'
        && style.visibility !== 'hidden'
        && style.opacity !== '0';
}

function pdvQueryVisible(root, selector) {
    if (! root) {
        return null;
    }

    const nodes = root.querySelectorAll(selector);

    for (const el of nodes) {
        if (pdvUiElementVisible(el)) {
            return el;
        }
    }

    return null;
}

function pdvHasBlockingUi(pdv) {
    if (! pdv) {
        return true;
    }

    // Aviso "produto não encontrado" NÃO bloqueia (permite seguir bipando).
    // Overlay Sair fechado permanece no DOM (hidden / display:none) e não conta.
    return pdvQueryVisible(
        pdv,
        '.erp-pdv-modal, .erp-pdv-overlay, .erp-pdv-confirm-overlay, .erp-pdv-fiscal-overlay, [data-erp-pdv-fiscal-progress].is-visible',
    ) !== null;
}

function tryFocusPdvSearchField() {
    const pdv = document.querySelector('.erp-pdv');

    if (! pdv || pdv.dataset.caixaAberto !== '1') {
        return false;
    }

    // NÃ£o rouba foco enquanto houver modal/overlay PDV visÃ­vel.
    if (pdvHasBlockingUi(pdv)) {
        return false;
    }

    // Em fluxo normal (sem Caixa RÃ¡pido): respeita o passo Qtde/PreÃ§o.
    const launchQtd = document.getElementById('erp-pdv-launch-qtd');
    const launchPreco = document.getElementById('erp-pdv-launch-preco');

    if (launchQtd && ! launchQtd.disabled && ! launchQtd.readOnly) {
        return false;
    }

    if (launchPreco && ! launchPreco.disabled && ! launchPreco.readOnly) {
        return false;
    }

    const input = document.getElementById('erp-pdv-search');

    if (! input || input.disabled) {
        return false;
    }

    try {
        input.focus({ preventScroll: true });
    } catch (_) {
        input.focus();
    }

    try {
        const len = input.value.length;
        input.setSelectionRange(len, len);
    } catch (_) {
        // ignore
    }

    // Garante caret visÃ­vel em alguns browsers apÃ³s morph do Livewire.
    if (document.activeElement !== input) {
        try {
            input.focus({ preventScroll: true });
        } catch (_) {
            // ignore
        }
    }

    return document.activeElement === input;
}

function restorePdvBuscaAvancadaFocus() {
    const input = document.getElementById('erp-pdv-busca-avancada-search');

    if (! input) {
        return;
    }

    window.requestAnimationFrame(() => {
        const active = document.activeElement;

        if (active === input) {
            return;
        }

        if (active && (active.tagName === 'BUTTON' || active.tagName === 'SELECT' || active.tagName === 'TEXTAREA')) {
            return;
        }

        if (! active || active === document.body || active === document.documentElement || active.id === 'erp-pdv-search') {
            try {
                input.focus({ preventScroll: true });
            } catch (_) {
                input.focus();
            }
        }
    });
}

/**
 * Trap estilo PDV: se o foco â€œsumiuâ€ (body / Ã¡rea morta), devolve ao CÃ³digo.
 * NÃ£o interfere em inputs/botÃµes/modais em uso.
 */
function bindPdvSearchFocusTrap() {
    if (erpPdvSearchFocusTrapTimer !== null) {
        return;
    }

    window.__erpPdvSearchFocusTrapBound = true;

    erpPdvSearchFocusTrapTimer = window.setInterval(() => {
        const pdv = document.querySelector('.erp-pdv');

        if (! pdv || pdv.dataset.caixaAberto !== '1' || pdvHasBlockingUi(pdv)) {
            return;
        }

        const input = document.getElementById('erp-pdv-search');

        if (! input || input.disabled) {
            return;
        }

        const active = document.activeElement;

        if (active === input) {
            return;
        }

        if (active && pdv.contains(active)) {
            const tag = (active.tagName || '').toUpperCase();

            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || tag === 'BUTTON') {
                return;
            }

            if (active.isContentEditable) {
                return;
            }
        }

        // ForÃ§a apÃ³s lanÃ§amento, ou quando o foco caiu fora do PDV / no body.
        const forceUntil = window.__erpPdvForceSearchFocusUntil || 0;
        const lostFocus = ! active
            || active === document.body
            || active === document.documentElement
            || ! pdv.contains(active);

        if (lostFocus || Date.now() < forceUntil) {
            tryFocusPdvSearchField();
        }
    }, 160);
}

function bindPdvStatusBar() {
    const statusBar = document.querySelector('.erp-pdv__status');

    if (! statusBar) {
        return;
    }

    if (statusBar.dataset.bound !== '1') {
        statusBar.dataset.bound = '1';

        const clockEl = document.getElementById('erp-pdv-status-clock');

        if (clockEl) {
            tickPdvStatusClock(clockEl);
        }
    }

    if (! erpPdvClockTimer) {
        erpPdvClockTimer = window.setInterval(() => {
            const liveClock = document.getElementById('erp-pdv-status-clock');

            if (liveClock) {
                tickPdvStatusClock(liveClock);
            }
        }, 1000);
    }

    if (! erpPdvStatusBarSync) {
        erpPdvStatusBarSync = (event) => {
            syncPdvLockKeyIndicators(event);
        };

        document.addEventListener('keydown', erpPdvStatusBarSync);
        document.addEventListener('keyup', erpPdvStatusBarSync);
    }

    applyPdvLockKeyIndicatorsFromMemory();
}

function tickPdvStatusClock(clockEl) {
    const now = new Date();
    const day = String(now.getDate()).padStart(2, '0');
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const year = now.getFullYear();
    const hours = String(now.getHours()).padStart(2, '0');
    const minutes = String(now.getMinutes()).padStart(2, '0');
    const seconds = String(now.getSeconds()).padStart(2, '0');

    clockEl.textContent = `Data/Hora: ${day}/${month}/${year} ${hours}:${minutes}:${seconds}`;
}

function syncPdvLockKeyIndicators(event) {
    const capsEl = document.getElementById('erp-pdv-status-caps');
    const numEl = document.getElementById('erp-pdv-status-num');

    if (capsEl) {
        syncPdvCapsLockIndicator(event, capsEl);
    }

    if (numEl) {
        syncPdvNumLockIndicator(event, numEl);
    }
}

function isPdvLockToggleKey(event, name) {
    const key = event?.key ?? '';
    const code = event?.code ?? '';

    return key === name || code === name;
}

function syncPdvCapsLockIndicator(event, capsEl) {
    const isCapsKey = isPdvLockToggleKey(event, 'CapsLock');
    const modState = readPdvModifierState(event, 'CapsLock');

    if (isCapsKey) {
        if (event.type === 'keydown') {
            const next = erpPdvCapsLockOn === null ? ! modState : ! erpPdvCapsLockOn;
            setPdvLockKeyState(capsEl, next);

            return;
        }

        if (event.type === 'keyup') {
            setPdvLockKeyState(capsEl, modState);

            return;
        }
    }

    if (modState) {
        setPdvLockKeyState(capsEl, true);

        return;
    }

    if (erpPdvCapsLockOn === null) {
        setPdvLockKeyState(capsEl, false);
    }
}

function syncPdvNumLockIndicator(event, numEl) {
    const isNumKey = isPdvLockToggleKey(event, 'NumLock');
    const modState = readPdvModifierState(event, 'NumLock');

    if (isNumKey) {
        if (event.type === 'keydown') {
            const next = erpPdvNumLockOn === null ? ! modState : ! erpPdvNumLockOn;
            setPdvLockKeyState(numEl, next);

            return;
        }

        if (event.type === 'keyup') {
            setPdvLockKeyState(numEl, modState);

            return;
        }
    }

    if (modState) {
        setPdvLockKeyState(numEl, true);

        return;
    }

    if (
        ! modState
        && event?.location === KeyboardEvent.DOM_KEY_LOCATION_NUMPAD
        && /^\d$/.test(event.key ?? '')
    ) {
        setPdvLockKeyState(numEl, true);

        return;
    }

    if (erpPdvNumLockOn === null) {
        setPdvLockKeyState(numEl, false);
    }
}

function applyPdvLockKeyIndicatorsFromMemory() {
    const capsEl = document.getElementById('erp-pdv-status-caps');
    const numEl = document.getElementById('erp-pdv-status-num');

    if (capsEl && erpPdvCapsLockOn !== null) {
        setPdvLockKeyState(capsEl, erpPdvCapsLockOn);
    }

    if (numEl && erpPdvNumLockOn !== null) {
        setPdvLockKeyState(numEl, erpPdvNumLockOn);
    }
}

function readPdvModifierState(event, key) {
    try {
        return Boolean(event?.getModifierState?.(key));
    } catch {
        return false;
    }
}

function setPdvLockKeyState(el, on) {
    el.classList.toggle('erp-pdv__status-key--on', on);
    el.classList.toggle('erp-pdv__status-key--off', ! on);
    el.setAttribute('aria-pressed', on ? 'true' : 'false');

    if (el.id === 'erp-pdv-status-caps') {
        erpPdvCapsLockOn = on;
    } else if (el.id === 'erp-pdv-status-num') {
        erpPdvNumLockOn = on;
    }
}

function bindPdvIdleMonitor() {
    if (erpPdvIdleBound) {
        return;
    }

    erpPdvIdleBound = true;

    const events = ['keydown', 'mousedown', 'mousemove', 'touchstart', 'scroll'];

    events.forEach((eventName) => {
        document.addEventListener(eventName, resetPdvIdleTimer, { passive: true });
    });
}

function resetPdvIdleTimer() {
    const pdvRoot = document.querySelector('.erp-pdv');

    if (! pdvRoot) {
        return;
    }

    const minutes = parseInt(pdvRoot.dataset.bloqueioMin ?? '', 10);

    if (! minutes || minutes <= 0 || pdvRoot.dataset.caixaAberto !== '1') {
        return;
    }

    if (pdvRoot.querySelector('.erp-pdv-modal--bloqueio')) {
        return;
    }

    clearTimeout(erpPdvIdleTimer);

    erpPdvIdleTimer = window.setTimeout(() => {
        const component = getErpPdvComponent();

        if (component) {
            component.call('lockPdv');
        }
    }, minutes * 60 * 1000);
}

function getErpPdvComponent(page = document.querySelector('.erp-pdv-page')) {
    if (! page || ! window.Livewire) {
        return null;
    }

    // Filament pode pÃ´r wire:id no .erp-pdv-page, no ancestral ou num filho.
    const wireId = page.getAttribute('wire:id')
        ?? page.querySelector('[wire\\:id]')?.getAttribute('wire:id')
        ?? page.closest('[wire\\:id]')?.getAttribute('wire:id');

    if (wireId) {
        const component = window.Livewire.find(wireId);

        if (component) {
            return component;
        }
    }

    if (window.Alpine) {
        try {
            const root = window.Alpine.findClosest(page, (node) => node.__livewire);

            if (root?.__livewire?.$wire) {
                return root.__livewire.$wire;
            }
        } catch {
            // ignore â€” fallback exhausted
        }
    }

    const pdvRoot = page.querySelector('.erp-pdv') ?? document.querySelector('.erp-pdv');

    if (pdvRoot && window.Livewire.getByName) {
        const byName = window.Livewire.getByName('app.filament.pages.pdv-page');

        if (byName?.length) {
            return byName[0];
        }
    }

    return null;
}

/** Índice local da Consulta de taxas. Seta não vai ao servidor. */
let erpPdvConsultaTaxaIndex = null;

function pdvConsultaTaxaRows() {
    return Array.from(document.querySelectorAll('#erp-pdv-cartao-consulta-taxas tbody tr[data-erp-pdv-consulta-taxa-index]'));
}

function pdvIndiceConsultaTaxaAtual() {
    if (erpPdvConsultaTaxaIndex != null) {
        return erpPdvConsultaTaxaIndex;
    }

    const marcada = document.querySelector('#erp-pdv-cartao-consulta-taxas tbody tr.erp-pdv__grid-row--selected');
    const indice = Number(marcada?.getAttribute('data-erp-pdv-consulta-taxa-index'));

    return Number.isInteger(indice) ? indice : 0;
}

function pdvMarcarConsultaTaxa(index, remember) {
    const rows = pdvConsultaTaxaRows();

    if (rows.length === 0) {
        return;
    }

    const alvo = Math.max(0, Math.min(rows.length - 1, index));

    rows.forEach((row) => {
        const i = Number(row.getAttribute('data-erp-pdv-consulta-taxa-index'));
        row.classList.toggle('erp-pdv__grid-row--selected', i === alvo);
    });

    if (remember) {
        erpPdvConsultaTaxaIndex = alvo;
    }

    rows.find((row) => Number(row.getAttribute('data-erp-pdv-consulta-taxa-index')) === alvo)
        ?.scrollIntoView({ block: 'nearest' });
}

function pdvMoverConsultaTaxaLocal(delta) {
    pdvMarcarConsultaTaxa(pdvIndiceConsultaTaxaAtual() + delta, true);
}

function pdvRestaurarConsultaTaxaLocal() {
    if (! document.getElementById('erp-pdv-cartao-consulta-taxas')) {
        erpPdvConsultaTaxaIndex = null;

        return;
    }

    if (erpPdvConsultaTaxaIndex == null) {
        return;
    }

    pdvMarcarConsultaTaxa(erpPdvConsultaTaxaIndex, false);
}

function pdvComponentFromEl(el) {
    const host = el?.closest?.('[wire\\:id]');

    if (! host || ! window.Livewire) {
        return null;
    }

    return window.Livewire.find(host.getAttribute('wire:id'));
}

function pdvAplicarConsultaTaxaLocal(component) {
    const index = pdvIndiceConsultaTaxaAtual();
    erpPdvConsultaTaxaIndex = null;

    if (component && typeof component.call === 'function') {
        component.call('aplicarConsultaTaxaCartaoCanhoto', index);
    }
}

function handlePdvConsultaTaxaClick(event) {
    const row = event.target?.closest?.('#erp-pdv-cartao-consulta-taxas tbody tr[data-erp-pdv-consulta-taxa-index]');

    if (row) {
        pdvMarcarConsultaTaxa(Number(row.getAttribute('data-erp-pdv-consulta-taxa-index')), true);

        return;
    }

    const usar = event.target?.closest?.('#erp-pdv-consulta-taxa-usar');

    if (! usar) {
        return;
    }

    event.preventDefault();
    pdvAplicarConsultaTaxaLocal(pdvComponentFromEl(usar));
}

function handlePdvConsultaTaxaDblClick(event) {
    const row = event.target?.closest?.('#erp-pdv-cartao-consulta-taxas tbody tr[data-erp-pdv-consulta-taxa-index]');

    if (! row) {
        return;
    }

    event.preventDefault();
    pdvMarcarConsultaTaxa(Number(row.getAttribute('data-erp-pdv-consulta-taxa-index')), true);
    pdvAplicarConsultaTaxaLocal(pdvComponentFromEl(row));
}

function bindErpPdvKeys() {
    // Rebind do capture: SPA Filament pode ficar com listener velho.
    window.removeEventListener('keydown', handlePdvModifierCapture, true);
    document.removeEventListener('keydown', handlePdvModifierCapture, true);
    window.removeEventListener('keyup', handlePdvCtrlLatchKeyup, true);
    document.removeEventListener('keyup', handlePdvCtrlLatchKeyup, true);
    window.removeEventListener('beforeinput', handlePdvDescontoBeforeInput, true);
    document.removeEventListener('beforeinput', handlePdvDescontoBeforeInput, true);
    window.addEventListener('keydown', handlePdvModifierCapture, true);
    document.addEventListener('keydown', handlePdvModifierCapture, true);
    window.addEventListener('keyup', handlePdvCtrlLatchKeyup, true);
    document.addEventListener('keyup', handlePdvCtrlLatchKeyup, true);
    window.addEventListener('beforeinput', handlePdvDescontoBeforeInput, true);
    document.addEventListener('beforeinput', handlePdvDescontoBeforeInput, true);

    if (erpPdvKeysBound) {
        return;
    }

    erpPdvKeysBound = true;

    document.addEventListener('click', handlePdvConsultaTaxaClick);
    document.addEventListener('dblclick', handlePdvConsultaTaxaDblClick);

    window.addEventListener('blur', resetPdvCtrlLatch);

    document.addEventListener('keydown', handlePdvKeydown, true);
    document.addEventListener('focusin', (event) => {
        if (event.target?.id === 'erp-pdv-finalizar-cliente') {
            erpPdvFinalizarClienteTyping = true;

            return;
        }

        if (isPdvManualMoneyInput(event.target)) {
            window.requestAnimationFrame(() => {
                event.target.select?.();
            });
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || ! isPdvManualMoneyInput(event.target)) {
            return;
        }

        commitPdvMoneyInput(event.target);
    }, true);

    // Clique na letra da finalizadora: mesma rotina do atalho pelo teclado (troca automática + sessão).
    document.addEventListener('click', (event) => {
        const cell = event.target?.closest?.('.erp-pdv-finalizar [data-erp-pdv-fin-atalho]');
        if (! cell) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const component = getErpPdvComponent();
        if (component) {
            dispatchPdvFinalizarAtalho(component, cell.dataset.erpPdvFinAtalho || '');
        }
    });

    // Clique nos botões F3–F6: flush do desconto/acréscimo digitado no DOM antes do wire:click.
    document.addEventListener('click', (event) => {
        const btn = event.target?.closest?.('.erp-pdv-finalizar__operacao-btn[data-operacao]');
        if (! btn || ! document.querySelector('.erp-pdv-finalizar [data-erp-fv-ajuste]')) {
            return;
        }

        if (btn.dataset.erpPdvAjusteFlushed === '1') {
            delete btn.dataset.erpPdvAjusteFlushed;

            return;
        }

        if (erpPdvFinalizarSubmitting) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        const component = getErpPdvComponent();
        if (! component) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        erpPdvFinalizarSubmitting = true;
        commitPdvFinalizarValor(document.activeElement);
        commitPdvFinalizarInformacoes(document.activeElement);

        const sessao = pdvFinalizarSessaoAtual();

        if (btn.classList.contains('erp-pdv-finalizar__operacao-btn--fiscal')) {
            window.setTimeout(() => {
                if (! pdvFinalizarConfirmacaoAindaAtiva(sessao)) {
                    return;
                }
                const footer = document.querySelector('.erp-pdv-finalizar__footer-actions');
                if (footer?.dataset?.pixQr === '1' || footer?.dataset?.supertef === '1') {
                    return;
                }
                if (document.querySelector('.erp-pdv-pix-qr, #erp-pdv-pix-qr-title, #erp-pdv-supertef-title, .erp-pdv-finalizar-aviso')) {
                    return;
                }
                startPdvFiscalTransmitProgress();
            }, 120);
        }

        Promise.resolve(flushPdvFinAjusteBeforeConfirm(component))
            .then(() => component.call('confirmFinalizarComOperacao', btn.dataset.operacao, sessao))
            .catch(() => {
                erpPdvFinalizarSubmitting = false;
            });
    }, true);
    document.addEventListener('focusout', (event) => {
        if (event.target?.id !== 'erp-pdv-finalizar-cliente') {
            return;
        }

        window.setTimeout(() => {
            if (document.activeElement?.id === 'erp-pdv-finalizar-cliente') {
                return;
            }

            // Mantém bloqueio dos atalhos enquanto a sugestão flutuante estiver aberta.
            if (document.querySelector('#erp-pdv-finalizar-cliente-sugestoes')
                || document.activeElement?.closest?.('#erp-pdv-finalizar-cliente-lookup-root')) {
                return;
            }

            erpPdvFinalizarClienteTyping = false;
        }, 0);
    });
}

/**
 * Letra do atalho Ctrl (ex.: KeyD â†’ "d"). Preferir code (layout/IME); fallback key.
 *
 * @param {KeyboardEvent} event
 * @returns {string}
 */
function resolvePdvCtrlLetter(event) {
    const code = String(event.code || '');

    if (/^Key[A-Z]$/.test(code)) {
        return code.slice(3).toLowerCase();
    }

    const key = String(event.key || '');

    if (key.length === 1) {
        return key.toLowerCase();
    }

    return '';
}

/**
 * Ctrl/Meta + A/C/V/X = clipboard no input (nÃ£o bloquear).
 *
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
function isPdvClipboardShortcut(event) {
    if (event.altKey || (! isPdvCtrlPressed(event) && ! event.metaKey)) {
        return false;
    }

    const letter = resolvePdvCtrlLetter(event);

    return ['a', 'c', 'v', 'x'].includes(letter);
}

/**
 * Campos onde letra com modificador nÃ£o pode virar digitaÃ§Ã£o/pesquisa.
 *
 * @param {EventTarget|null} target
 * @returns {boolean}
 */
function isPdvSearchTypingTarget(target) {
    if (! (target instanceof Element)) {
        return false;
    }

    const id = target.id || '';

    if (id === 'erp-pdv-search'
        || id === 'erp-pdv-busca-avancada-search'
        || id === 'erp-pdv-busca-preco-search'
        || id === 'erp-pdv-remover-itens-search'
        || id === 'erp-pdv-serial-search') {
        return true;
    }

    return target.closest('.erp-pdv__search-field') !== null;
}

/**
 * Resolve o $wire do PDV (ERP ou offline).
 *
 * @param {Element|null} page
 * @returns {object|null}
 */
function resolvePdvWireComponent(page) {
    let component = getErpPdvComponent(page);

    if (! component && window.Livewire?.getByName) {
        const byName = window.Livewire.getByName('app.filament.pages.pdv-page')
            || window.Livewire.getByName('pdv');

        if (byName?.length) {
            component = byName[0];
        }
    }

    if (! component) {
        const pdvRoot = document.querySelector('.erp-pdv');

        if (pdvRoot && window.Alpine) {
            try {
                const root = window.Alpine.findClosest(pdvRoot, (node) => node.__livewire);

                if (root?.__livewire?.$wire) {
                    component = root.__livewire.$wire;
                }
            } catch {
                // ignore
            }
        }
    }

    // Filament: wire:id costuma ficar no ancestral da page class, nÃ£o no .erp-pdv-page.
    if (! component && page && window.Livewire?.find) {
        const wireEl = page.closest('[wire\\:id]') || document.querySelector('.fi-page[wire\\:id], [wire\\:id].erp-pdv-page');
        const wireId = wireEl?.getAttribute('wire:id');

        if (wireId) {
            component = window.Livewire.find(wireId) || null;
        }
    }

    if (! component && window.Livewire?.all) {
        try {
            const all = window.Livewire.all();

            for (const candidate of all) {
                const name = String(candidate?.name || candidate?.__instance?.name || '');

                if (name.includes('pdv-page') || name === 'pdv') {
                    component = candidate;
                    break;
                }
            }
        } catch {
            // ignore
        }
    }

    if (! component && window.Livewire?.first) {
        try {
            component = window.Livewire.first();
        } catch {
            // ignore
        }
    }

    return component || null;
}

/**
 * Modal desconto jÃ¡ aberto?
 *
 * @returns {boolean}
 */
function isPdvDescontoModalOpen() {
    return !! document.getElementById('erp-pdv-desconto-title')
        || !! document.querySelector('.erp-pdv-desconto');
}

/**
 * Abre Desconto/AcrÃ©scimo â€” mesmo caminho do menu OpÃ§Ãµes (wire:click no botÃ£o invisÃ­vel).
 */
function openPdvDescontoFromShortcut() {
    if (isPdvDescontoModalOpen()) {
        return;
    }

    const btn = document.getElementById('erp-pdv-desconto-shortcut-btn');

    if (btn) {
        btn.click();

        return;
    }

    try {
        const list = window.Livewire?.getByName?.('app.filament.pages.pdv-page') || [];

        if (list[0] && typeof list[0].call === 'function') {
            list[0].call('openDescontoItemModal');
        }
    } catch (_) {
        // ignore
    }
}

/**
 * Remove D deixado no CÃ³digo por atalho Ctrl+D.
 *
 * @param {KeyboardEvent} event
 */
function stripPdvSearchDescontoLetter(event) {
    const el = document.getElementById('erp-pdv-search');

    if (! el) {
        return;
    }

    const letter = event.code === 'KeyD' ? 'D' : '';

    if (! letter) {
        return;
    }

    const v = el.value || '';
    const lower = letter.toLowerCase();

    if (v === letter || v === lower) {
        el.value = '';
    } else if (v.endsWith(letter) || v.endsWith(lower)) {
        el.value = v.slice(0, -1);
    } else {
        return;
    }

    el.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * Latch do Control fÃ­sico (ControlLeft/ControlRight).
 *
 * @param {KeyboardEvent} event
 */
function syncPdvCtrlLatch(event) {
    if (event.code === 'ControlLeft' || event.code === 'ControlRight') {
        pdvCtrlLatch = event.type === 'keydown';
        window.__erpPdvCtrlLatch = pdvCtrlLatch;
    }
}

function resetPdvCtrlLatch() {
    pdvCtrlLatch = false;
    window.__erpPdvCtrlLatch = false;
}

/**
 * @param {KeyboardEvent} event
 */
function handlePdvCtrlLatchKeyup(event) {
    if (! document.querySelector('.erp-pdv')) {
        return;
    }

    syncPdvCtrlLatch(event);
}

/**
 * Ctrl pressionado (inclui latch, getModifierState â€” CAPS/IME).
 *
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
function isPdvCtrlPressed(event) {
    return !!(event.ctrlKey
        || pdvCtrlLatch
        || (typeof event.getModifierState === 'function' && event.getModifierState('Control')));
}

/**
 * Executa atalho Ctrl+letra no capture (com foco no CÃ³digo).
 *
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
function isPdvFinalizarModalOpen() {
    const title = document.getElementById('erp-pdv-finalizar-title');

    if (title && pdvUiElementVisible(title.closest('.erp-pdv-modal') || title)) {
        return true;
    }

    const panel = document.querySelector('.erp-pdv-finalizar');

    return !!(panel && pdvUiElementVisible(panel.closest('.erp-pdv-modal') || panel));
}

function isPdvFinalizarNestedOverlayOpen() {
    return !! document.querySelector(
        '.erp-pdv-finalizar-aviso, .erp-pdv-pix-qr, #erp-pdv-pix-qr-title, #erp-pdv-supertef-title,'
        + ' .erp-pdv-canhoto-overlay, .erp-pdv-parcelas-overlay, #erp-pdv-finalizar-sair-title',
    );
}

function focusPdvFinalizarDescontoPct() {
    const el = document.querySelector('.erp-pdv-finalizar [data-erp-fv-ajuste="desconto-pct"]');

    if (! (el instanceof HTMLInputElement) || el.disabled) {
        return false;
    }

    el.removeAttribute('readonly');

    try {
        el.focus({ preventScroll: true });
    } catch {
        el.focus();
    }

    try {
        el.select();
    } catch {
        // ignore
    }

    return true;
}

function focusPdvFinalizarPagamentoSelecionado() {
    const root = document.querySelector('.erp-pdv-finalizar');
    const row = root?.querySelector('.erp-pdv-finalizar__pay-row.erp-pdv__grid-row--selected');
    const input = row?.querySelector('input[id^="erp-pdv-finalizar-valor-"]');

    if (! (input instanceof HTMLInputElement)) {
        return false;
    }

    input.removeAttribute('readonly');

    try {
        input.focus({ preventScroll: true });
    } catch {
        input.focus();
    }

    try {
        input.select();
    } catch {
        // ignore
    }

    return true;
}

function isPdvFinalizarAjusteInput(el) {
    return el instanceof HTMLInputElement
        && !! el.dataset?.erpFvAjuste
        && !! el.closest?.('.erp-pdv-finalizar');
}

function isPdvFinalizarNumericInput(el) {
    if (typeof window.erpFinIsClosingNumericInput === 'function') {
        return window.erpFinIsClosingNumericInput(el) && !! el?.closest?.('.erp-pdv-finalizar');
    }

    return isPdvFinalizarAjusteInput(el)
        || (el instanceof HTMLInputElement
            && typeof el.id === 'string'
            && el.id.startsWith('erp-pdv-finalizar-valor-')
            && !! el.closest?.('.erp-pdv-finalizar'));
}

function commitPdvFinalizarNumericCampo(input) {
    const el = input instanceof HTMLInputElement ? input : document.activeElement;

    if (! isPdvFinalizarNumericInput(el)) {
        return;
    }

    if (isPdvFinalizarAjusteInput(el)) {
        if (window.ErpMasks?.isBrDecimalMask?.(el.dataset.mask)) {
            commitPdvMoneyInput(el);
        } else if (typeof window.erpFinSanitizeNumericText === 'function') {
            const clean = window.erpFinSanitizeNumericText(el.value);
            if (el.value !== clean) {
                el.value = clean;
            }
        }

        window.erpPdvRecalcFinAjuste?.(el.dataset.erpFvAjuste, { forceRebalance: true });

        return;
    }

    commitPdvFinalizarValor(el);
}

/**
 * Letras do F7 em fila: cada troca só roda depois da anterior concluída (resposta ou falha),
 * lendo a tela já atualizada. Nunca avança por tempo.
 */
let erpPdvAtalhoFila = Promise.resolve();
let erpPdvAtalhoFilaSessao = null;

const PDV_ATALHO_LIMITE_MS = 8000;

/** Trocas cuja resposta ainda não chegou. */
const erpPdvAtalhosPendentes = new Map();

/** F7 cuja troca falhou: tela e servidor podem divergir até sincronizar. */
let erpPdvSincronizacaoPendente = null;
let erpPdvSincronizacaoAgendada = null;

/** O Livewire não encerra a promessa de call() quando a requisição falha; a falha vem pelo hook commit. */
let erpPdvFilaObservador = null;
let erpPdvFilaHookInstalado = false;

const PDV_FILA_METODOS = ['selectPagamentoByAtalho', 'aplicarAjusteFinalizarDoDom'];

function pdvAtalhosPendentesNaSessao(sessao) {
    return erpPdvAtalhosPendentes.get(sessao) || 0;
}

function pdvPromiseComLimite(promise, ms) {
    return Promise.race([
        Promise.resolve(promise).catch(() => null),
        new Promise((resolve) => window.setTimeout(resolve, ms)),
    ]);
}

function pdvInstalarHookFalhaFila() {
    if (erpPdvFilaHookInstalado || typeof window.Livewire?.hook !== 'function') {
        return;
    }

    erpPdvFilaHookInstalado = true;
    window.Livewire.hook('commit', ({ commit, fail }) => {
        const observador = erpPdvFilaObservador;

        if (! observador || ! (commit?.calls || []).some((c) => PDV_FILA_METODOS.includes(c.method))) {
            return;
        }

        fail(() => observador.falhou());
    });
}

/** Resolve 'ok' quando a operação responde ou 'falha' quando a requisição falha. */
function pdvExecutarObservado(operacao) {
    pdvInstalarHookFalhaFila();

    const observador = { falhou: () => {} };
    erpPdvFilaObservador = observador;

    return new Promise((resolve) => {
        observador.falhou = () => resolve('falha');
        Promise.resolve()
            .then(operacao)
            .then(() => resolve('ok'), () => resolve('falha'));
    }).then((resultado) => {
        if (erpPdvFilaObservador === observador) {
            erpPdvFilaObservador = null;
        }

        return resultado;
    });
}

/** Fila do F7 atual; F7 reaberto começa vazio (operação presa de outro F7 não bloqueia). */
function pdvFilaFinalizarDaSessao(sessao) {
    if (erpPdvAtalhoFilaSessao !== sessao) {
        erpPdvAtalhoFilaSessao = sessao;
        erpPdvAtalhoFila = Promise.resolve();
        erpPdvAtalhosPendentes.clear();
        erpPdvSincronizacaoAgendada = null;
    }
}

function pdvEnfileirarFinalizar(sessao, tarefa) {
    pdvFilaFinalizarDaSessao(sessao);

    const fila = erpPdvAtalhoFila.then(tarefa).catch(() => null);

    if (erpPdvAtalhoFilaSessao === sessao) {
        erpPdvAtalhoFila = fila;
    }

    return fila;
}

/** Reenvia os valores da tela ao servidor; só libera o F10 se responder. */
function pdvAgendarSincronizacaoFinalizar(component, sessao) {
    if (erpPdvSincronizacaoAgendada === sessao) {
        return;
    }

    erpPdvSincronizacaoAgendada = sessao;

    pdvEnfileirarFinalizar(sessao, () => {
        if (pdvFinalizarSessaoAtual() !== sessao || erpPdvSincronizacaoPendente !== sessao) {
            erpPdvSincronizacaoAgendada = null;

            return null;
        }

        return pdvExecutarObservado(() => {
            const payload = typeof window.erpPdvCollectFinAjuste === 'function'
                ? window.erpPdvCollectFinAjuste()
                : null;

            if (! payload) {
                return Promise.reject(new Error('erp-pdv-sem-valores'));
            }

            return component.call('aplicarAjusteFinalizarDoDom', payload);
        }).then((resultado) => {
            if (erpPdvSincronizacaoAgendada === sessao) {
                erpPdvSincronizacaoAgendada = null;
            }

            if (resultado === 'ok' && erpPdvSincronizacaoPendente === sessao) {
                erpPdvSincronizacaoPendente = null;
            }
        });
    });
}

function dispatchPdvFinalizarAtalho(component, tecla) {
    const sessaoTecla = pdvFinalizarSessaoAtual();

    pdvFilaFinalizarDaSessao(sessaoTecla);
    erpPdvAtalhosPendentes.set(sessaoTecla, pdvAtalhosPendentesNaSessao(sessaoTecla) + 1);

    let concluido = false;
    const concluir = () => {
        if (concluido) {
            return;
        }

        concluido = true;
        const n = pdvAtalhosPendentesNaSessao(sessaoTecla) - 1;

        if (n > 0) {
            erpPdvAtalhosPendentes.set(sessaoTecla, n);
        } else {
            erpPdvAtalhosPendentes.delete(sessaoTecla);
        }
    };

    // Digitação a partir desta tecla vence a resposta do atalho (valor e seleção do campo).
    const marcaAtalho = typeof window.erpPdvAtalhoPagamentoIniciado === 'function'
        ? window.erpPdvAtalhoPagamentoIniciado()
        : undefined;

    const fila = pdvEnfileirarFinalizar(sessaoTecla, () => Promise
        .resolve(executarPdvFinalizarAtalho(component, tecla, sessaoTecla, concluir))
        .catch(() => null)
        .finally(concluir));

    if (marcaAtalho !== undefined) {
        // O foco pós-atalho roda dois quadros após a resposta; a marca só sai depois dele.
        fila.then(() => window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
            window.erpPdvAtalhoPagamentoConcluido?.(marcaAtalho);
        })));
    }

    return fila;
}

function executarPdvFinalizarAtalho(component, tecla, sessaoTecla, concluir) {
    const sessao = pdvFinalizarSessaoAtual();

    // F7 fechado/reaberto enquanto a letra esperava na fila: descarta.
    if (sessao !== sessaoTecla) {
        concluir();

        return null;
    }

    // Antes do commit: confirmar o campo em foco o marca como digitado.
    const transferirDe = typeof window.erpPdvPagamentoAutoUnico === 'function'
        ? window.erpPdvPagamentoAutoUnico()
        : null;

    commitPdvFinalizarNumericCampo(document.activeElement);

    const run = () => component.call('selectPagamentoByAtalho', tecla, transferirDe, sessao);

    return pdvExecutarObservado(() => {
        const flush = typeof window.erpPdvFlushFinAjuste === 'function'
            ? window.erpPdvFlushFinAjuste(component)
            : null;

        return flush && typeof flush.then === 'function' ? flush.then(run) : run();
    }).then((resultado) => {
        concluir();

        if (resultado === 'falha') {
            erpPdvSincronizacaoPendente = sessao;
            pdvAgendarSincronizacaoFinalizar(component, sessao);

            return null;
        }

        // Envio da tela + troca responderam: servidor e tela voltaram a coincidir.
        if (erpPdvSincronizacaoPendente === sessao) {
            erpPdvSincronizacaoPendente = null;
        }

        // Libera a próxima só após o redesenho (valores/flags já na tela).
        return new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
    });
}

function applyPdvFinalizarAjusteAndReturnToPay(component) {
    const active = document.activeElement;
    const kind = isPdvFinalizarAjusteInput(active) ? active.dataset.erpFvAjuste : 'desconto-pct';

    if (isPdvFinalizarAjusteInput(active) && window.ErpMasks?.isBrDecimalMask?.(active.dataset.mask)) {
        commitPdvMoneyInput(active);
    }

    window.erpPdvRecalcFinAjuste?.(kind, { forceRebalance: true });

    const after = () => {
        focusPdvFinalizarPagamentoSelecionado();
    };

    const flush = typeof window.erpPdvFlushFinAjuste === 'function'
        ? window.erpPdvFlushFinAjuste(component)
        : null;

    if (flush && typeof flush.then === 'function') {
        flush.then(after);

        return;
    }

    after();
}

function tryDispatchPdvCtrlShortcut(event) {
    const pdvRoot = document.querySelector('.erp-pdv');

    if (! pdvRoot) {
        return false;
    }

    if (event.__erpPdvCtrlHandled) {
        return true;
    }

    if (! isPdvCtrlPressed(event) || event.altKey || event.metaKey) {
        return false;
    }

    const letter = resolvePdvCtrlLetter(event);
    const modalLocked = pdvHasBlockingUi(pdvRoot);

    if (event.repeat && (letter || event.code === 'KeyD')) {
        event.preventDefault();
        event.stopImmediatePropagation();
        event.__erpPdvCtrlHandled = true;

        return true;
    }

    // Ctrl+D: sempre bloquear favorito do Chrome. No F7 foca o %; senão abre o modal da tela.
    if (event.code === 'KeyD' || letter === 'd') {
        event.preventDefault();
        event.stopImmediatePropagation();
        event.__erpPdvCtrlHandled = true;

        if (isPdvFinalizarModalOpen()) {
            if (! isPdvFinalizarNestedOverlayOpen() && pdvRoot.dataset.caixaAberto === '1') {
                focusPdvFinalizarDescontoPct();
            }

            return true;
        }

        if (modalLocked) {
            return true;
        }

        if (pdvRoot.dataset.caixaAberto !== '1') {
            return true;
        }

        stripPdvSearchDescontoLetter(event);
        openPdvDescontoFromShortcut();
        window.requestAnimationFrame(() => stripPdvSearchDescontoLetter(event));

        return true;
    }

    if (modalLocked && dispatchPdvConsultaVendaCtrl(event, letter)) {
        return true;
    }

    if (modalLocked) {
        if (letter && ERP_PDV_CTRL_SHORTCUTS[letter]) {
            event.preventDefault();
            event.stopImmediatePropagation();
            event.__erpPdvCtrlHandled = true;

            return true;
        }

        return false;
    }

    if (pdvRoot.dataset.caixaAberto !== '1') {
        return false;
    }

    const callArgs = ERP_PDV_CTRL_SHORTCUTS[letter];

    if (! callArgs) {
        return false;
    }

    if (letter === 't' && pdvRoot.dataset.usaTef !== '1') {
        return false;
    }

    if (['s', 'n', 'e', 'b', 'm'].includes(letter) && pdvRoot.dataset.exibeMesas !== '1') {
        return false;
    }

    const component = getErpPdvComponent();

    if (! component) {
        return false;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    component.call(...callArgs);
    event.__erpPdvCtrlHandled = true;

    return true;
}

/** Dentro do Ctrl+O: Ctrl+P Pedido, Ctrl+I NFC-e, Ctrl+E NF-e da venda marcada. */
const ERP_PDV_CONSULTA_VENDA_CTRL = {
    p: 'imprimirPedidoConsultaVenda',
    i: 'imprimirNfceConsultaVenda',
    e: 'imprimirNfeConsultaVenda',
};

function dispatchPdvConsultaVendaCtrl(event, letter) {
    const method = ERP_PDV_CONSULTA_VENDA_CTRL[letter];

    if (! method || ! document.getElementById('erp-pdv-consulta-venda-search')) {
        return false;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    event.__erpPdvCtrlHandled = true;
    getErpPdvComponent()?.call(method);

    return true;
}

/**
 * Capture cedo: Ctrl+letra executa aÃ§Ã£o aqui (nÃ£o sÃ³ preventDefault no CÃ³digo).
 *
 * @param {KeyboardEvent} event
 */
function handlePdvModifierCapture(event) {
    if (! document.querySelector('.erp-pdv')) {
        return;
    }

    syncPdvCtrlLatch(event);

    if (tryDispatchPdvCtrlShortcut(event)) {
        return;
    }

    const ctrl = isPdvCtrlPressed(event);

    if (! ctrl && ! event.altKey && ! event.metaKey) {
        return;
    }

    // Ctrl+letra sem mapa ou Alt/Meta: nÃ£o digitar no CÃ³digo (clipboard liberado).
    if (event.key.length === 1
        && isPdvSearchTypingTarget(event.target)
        && ! isPdvClipboardShortcut(event)
        && (ctrl || event.altKey || event.metaKey)) {
        event.preventDefault();
    }
}

/**
 * Bloqueia insertText d quando Control pressionado (fallback pÃ³s-keydown).
 *
 * @param {InputEvent} event
 */
function handlePdvDescontoBeforeInput(event) {
    if (! document.querySelector('.erp-pdv')) {
        return;
    }

    if (event.inputType !== 'insertText' && event.inputType !== 'insertCompositionText') {
        return;
    }

    const data = String(event.data || '').toLowerCase();

    if (data !== 'd') {
        return;
    }

    const ctrl = isPdvCtrlPressed(event);

    if (! ctrl) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
}

function isPdvFunctionKey(event) {
    return /^F([1-9]|1[0-2])$/.test(event.key || '');
}

function pdvShouldIgnoreShortcutRepeat(event) {
    if (! event.repeat) {
        return false;
    }

    if (isPdvFunctionKey(event) || event.key === 'Escape' || event.key === 'Enter') {
        return true;
    }

    return isPdvCtrlPressed(event) || event.altKey || event.metaKey;
}

function blockPdvMainFunctionKeys(event) {
    if (! isPdvFunctionKey(event)) {
        return false;
    }

    event.preventDefault();

    return true;
}

function pdvMainScreenShortcutsLocked() {
    const pdvRoot = document.querySelector('.erp-pdv');

    if (! pdvRoot) {
        return true;
    }

    return pdvHasBlockingUi(pdvRoot);
}

function dispatchPdvShortcut(event, component) {
    const pdvRoot = document.querySelector('.erp-pdv');
    const caixaAberto = pdvRoot?.dataset.caixaAberto === '1';

    if (event.__erpPdvCtrlHandled) {
        return true;
    }

    // Modal/overlay aberto: atalhos da tela principal (F5 importar, F6 cancelar…) não disparam.
    if (pdvMainScreenShortcutsLocked()) {
        blockPdvMainFunctionKeys(event);

        return false;
    }

    const ctrlDown = isPdvCtrlPressed(event) && ! event.altKey && ! event.metaKey;
    const ctrlLetter = ctrlDown ? resolvePdvCtrlLetter(event) : '';

    if (event.key === 'Escape') {
        event.preventDefault();
        component.call('handlePdvEscape');

        return true;
    }

    // Caixa fechado: sÃ³ F1 (OpÃ§Ãµes) e F2 (Abrir Caixa) ficam ativos.
    if (! caixaAberto) {
        if (event.key === 'F1' || event.key === 'F2') {
            const callArgs = ERP_PDV_FN_SHORTCUTS[event.key];

            if (callArgs) {
                event.preventDefault();
                component.call(...callArgs);

                return true;
            }
        }

        if (ERP_PDV_FN_SHORTCUTS[event.key]
            || (ctrlLetter && ERP_PDV_CTRL_SHORTCUTS[ctrlLetter])) {
            event.preventDefault();
            event.stopPropagation();
        }

        return false;
    }

    if (ctrlLetter) {
        // Ctrl+letra: tratado no capture (tryDispatchPdvCtrlShortcut).
        return false;
    }

    if (event.ctrlKey || event.altKey || event.metaKey) {
        return false;
    }

    if (event.key === 'F12') {
        event.preventDefault();
        focusPdvSearchField();

        return true;
    }

    if (event.key === 'Insert') {
        event.preventDefault();
        window.cyclePdvTipoCodigo?.();

        return true;
    }

    if (event.key === 'F4' && pdvRoot?.dataset.exibeF4 !== '1') {
        return false;
    }

    const callArgs = ERP_PDV_FN_SHORTCUTS[event.key];

    if (! callArgs) {
        return false;
    }

    event.preventDefault();

    // F3: o Código numérico (ex.: 4*) fica local no navegador. Capture antes de abrir o modal.
    if (event.key === 'F3') {
        const token = window.nextPdvAcessoRapidoOpenToken?.() ?? 0;
        component.call(
            'openPdvAcessoRapidoComCodigo',
            document.getElementById('erp-pdv-search')?.value ?? '',
            token,
        );
    } else {
        component.call(...callArgs);
    }

    return true;
}

function handlePdvKeydown(event) {
    const page = document.querySelector('.erp-pdv-page')
        ?? document.querySelector('.erp-pdv');

    if (! page) {
        return;
    }

    const component = getErpPdvComponent(page);

    if (! component) {
        return;
    }

    const pdvRoot = page.querySelector('.erp-pdv') ?? document.querySelector('.erp-pdv');

    if (! pdvRoot) {
        return;
    }

    // Qualquer tecla no PDV (ex.: F2 Abrir caixa) Ã© gesto vÃ¡lido para esconder a taskbar.
    ensurePdvFullscreenFromUserGesture();

    if (event.key === 'Escape'
        && (window.__erpPdvArPendingOpen || document.querySelector('[data-erp-pdv-acesso-rapido] .erp-pdv-modal'))) {
        event.preventDefault();
        window.__erpPdvArPendingOpen = false;
        component.call('fecharAcessoRapido', window.currentPdvAcessoRapidoOpenToken?.() ?? 0);

        return;
    }

    if (pdvShouldIgnoreShortcutRepeat(event)) {
        blockPdvMainFunctionKeys(event);

        return;
    }

    if (pdvHasBlockingUi(pdvRoot)) {
        const overlayOpen = pdvQueryVisible(pdvRoot, '.erp-pdv-overlay') !== null;

        if (overlayOpen) {
            if (event.key === 'Escape') {
                event.preventDefault();

                if (closePdvProductOverlay()) {
                    return;
                }

                if (document.querySelector('[data-erp-pdv-overlay-type="nfe"]')) {
                    requestPdvNfeOverlayClose();

                    return;
                }

                component.call('handlePdvEscape');
            } else {
                blockPdvMainFunctionKeys(event);
            }

            return;
        }

        const isFormModal = pdvQueryVisible(
            pdvRoot,
            '.erp-pdv-modal__window--form, .erp-pdv-modal__window--small',
        ) !== null;

        handlePdvModalKeydown(event, component, isFormModal);

        return;
    }

    const searchFocused = document.activeElement?.id === 'erp-pdv-search';
    const launchQtdFocused = document.activeElement?.id === 'erp-pdv-launch-qtd';
    const launchPrecoFocused = document.activeElement?.id === 'erp-pdv-launch-preco';

    if (launchQtdFocused || launchPrecoFocused) {
        // Esc volta o passo (preÃ§o â†’ qtd â†’ cÃ³digo); demais teclas nÃ£o viram atalho.
        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('handlePdvEscape');
        }

        return;
    }

    if (event.key === 'Delete' && ! pdvRoot.querySelector('.erp-pdv__grid--consulta')) {
        if (pdvRoot.dataset.caixaAberto !== '1') {
            event.preventDefault();

            return;
        }

        event.preventDefault();
        component.call('deletarItemCupom');

        return;
    }

    if (searchFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        event.preventDefault();
        const delta = event.key === 'ArrowDown' ? 1 : -1;

        if (pdvRoot.querySelector('.erp-pdv__grid--consulta')) {
            movePdvSearchSelectionLocal(delta, component);
        } else {
            component.call('moveCupomSelection', delta);
            scrollPdvCupomSelectionIntoView();
        }

        return;
    }

    dispatchPdvShortcut(event, component);
}

/**
 * Coleta os atalhos das formas de pagamento renderizadas no modal de finalizar.
 * Os meios de pagamento (e seus atalhos) seguem o cadastro do ERP, por isso a
 * lista Ã© dinÃ¢mica e lida diretamente do DOM.
 *
 * @returns {Set<string>}
 */
function collectFinalizarAtalhos() {
    const atalhos = new Set();

    document.querySelectorAll('.erp-pdv-finalizar__kbd').forEach((el) => {
        const valor = (el.textContent || '').trim().toUpperCase();

        // Letras Aâ€“Z ou teclas F1â€“F12 conforme cadastro da forma de pagamento.
        if (/^[A-Z]$/.test(valor) || /^F([1-9]|1[0-2])$/.test(valor)) {
            atalhos.add(valor);
        }
    });

    return atalhos;
}

/**
 * Normaliza e sincroniza campos monetarios/decimais BR do PDV antes de Enter/F10/blur.
 *
 * @param {HTMLInputElement|null} input
 */
function commitPdvMoneyInput(input) {
    if (! input || ! window.ErpMasks) {
        return;
    }

    if (window.ErpMasks.isBrDecimalMask(input.dataset.mask)) {
        input.value = window.ErpMasks.finalizeMaskValue(input);
    }

    window.ErpMasks.apply(input, { sync: false });
    delete input.dataset.erpMaskSynced;
    window.ErpMasks.syncLivewire(input, input.value, false);
}

function isPdvManualMoneyInput(input) {
    return input instanceof HTMLInputElement
        && input.dataset.erpPdvMoneyInput === '1'
        && input.closest('.erp-pdv');
}

/**
 * Garante valor formatado/sincronizado antes de Enter/F10.
 *
 * @param {HTMLElement|null} input
 */
function commitPdvFinalizarValor(input) {
    if (! input || ! input.id || ! input.id.startsWith('erp-pdv-finalizar-valor-')) {
        return;
    }

    commitPdvMoneyInput(input);

    // Snapshot finalizado ("30" → "30,00") para morph e para coincidir com o Livewire.
    const idxMatch = input.id.match(/^erp-pdv-finalizar-valor-(\d+)$/);
    const idx = idxMatch ? Number.parseInt(idxMatch[1], 10) : -1;
    if (idx >= 0 && typeof window.erpPdvMarkPayManual === 'function') {
        window.erpPdvMarkPayManual(idx);
    }
}

function commitPdvFinalizarInformacoes(input) {
    const el = (input && input.id === 'erp-pdv-finalizar-informacoes')
        ? input
        : document.getElementById('erp-pdv-finalizar-informacoes');

    if (! el) {
        return;
    }

    if (window.ErpMasks && typeof window.ErpMasks.syncLivewire === 'function') {
        delete el.dataset.erpMaskSynced;
        window.ErpMasks.syncLivewire(el, el.value ?? '', false);

        return;
    }

    const component = window.ErpMasks?.getLivewireComponent?.(el)
        ?? (el.closest('[wire\\:id]') && window.Livewire
            ? window.Livewire.find(el.closest('[wire\\:id]').getAttribute('wire:id'))
            : null);

    if (component && typeof component.set === 'function') {
        component.set('finalizarForm.informacoes_adicionais', el.value ?? '', false);
    }
}

function commitPdvMaskValue(input) {
    if (! input) {
        return;
    }

    commitPdvMoneyInput(input);
}

function findFinalizarOperacaoButton(atalho) {
    return document.querySelector(`.erp-pdv-finalizar__operacao-btn[data-atalho="${atalho}"]`);
}

function pdvFinalizarSessaoAtual() {
    return document.querySelector('.erp-pdv-finalizar')?.getAttribute('data-erp-pdv-fin-sessao') || null;
}

/** Temporizador agendado num F10 só age se a confirmação daquele mesmo F7 ainda está em andamento. */
function pdvFinalizarConfirmacaoAindaAtiva(sessao) {
    return erpPdvFinalizarSubmitting && pdvFinalizarSessaoAtual() === sessao;
}

function interromperPdvFinalizacao(mensagem, motivo) {
    erpPdvFinalizarSubmitting = false;
    hidePdvFiscalTransmitProgress();

    try {
        if (typeof FilamentNotification !== 'undefined') {
            new FilamentNotification()
                .title('Finalização interrompida')
                .body(mensagem)
                .warning()
                .send();
        }
    } catch (e) {
        // aviso é opcional
    }

    return Promise.reject(new Error(motivo));
}

function flushPdvFinAjusteBeforeConfirm(component) {
    const sessao = pdvFinalizarSessaoAtual();

    pdvFilaFinalizarDaSessao(sessao);

    // Letra recém-pressionada ainda em andamento: F10 envia a tela depois dela, não antes.
    return pdvPromiseComLimite(erpPdvAtalhoFila, PDV_ATALHO_LIMITE_MS).then(() => {
        // Limite atingido com troca de forma sem resposta: a tela pode estar desatualizada.
        // Não finaliza; libera novo F10 assim que a resposta chegar.
        if (pdvAtalhosPendentesNaSessao(sessao) > 0) {
            return interromperPdvFinalizacao(
                'A troca da forma de pagamento ainda não foi confirmada. Confira os valores e pressione F10 novamente.',
                'erp-pdv-atalho-pendente',
            );
        }

        // Troca falhou: só finaliza depois que os valores da tela forem aceitos pelo servidor.
        if (erpPdvSincronizacaoPendente === sessao) {
            pdvAgendarSincronizacaoFinalizar(component, sessao);

            return interromperPdvFinalizacao(
                'Falha de comunicação na troca da forma de pagamento. Os valores estão sendo sincronizados; confira e pressione F10 novamente.',
                'erp-pdv-sincronizacao-pendente',
            );
        }

        if (typeof window.erpPdvFlushFinAjuste === 'function') {
            return window.erpPdvFlushFinAjuste(component);
        }

        return undefined;
    });
}

function commitAndConfirmFinalizarVenda(component) {
    if (erpPdvFinalizarSubmitting) {
        return;
    }

    erpPdvFinalizarSubmitting = true;
    commitPdvFinalizarValor(document.activeElement);
    commitPdvFinalizarInformacoes(document.activeElement);

    const footer = document.querySelector('.erp-pdv-finalizar__footer-actions');
    const unica = footer?.dataset?.operacaoUnica;
    const sessao = pdvFinalizarSessaoAtual();

    Promise.resolve(flushPdvFinAjusteBeforeConfirm(component))
        .then(() => (unica
            ? component.call('confirmFinalizarComOperacao', unica, sessao)
            : component.call('confirmFinalizarVenda', sessao)))
        .catch(() => {
            erpPdvFinalizarSubmitting = false;
        });
}

function triggerFinalizarOperacao(component, atalho) {
    if (erpPdvFinalizarSubmitting) {
        return false;
    }

    const btn = findFinalizarOperacaoButton(atalho);

    if (! btn?.dataset?.operacao) {
        return false;
    }

    erpPdvFinalizarSubmitting = true;
    commitPdvFinalizarValor(document.activeElement);
    commitPdvFinalizarInformacoes(document.activeElement);

    const sessao = pdvFinalizarSessaoAtual();

    if (btn.classList.contains('erp-pdv-finalizar__operacao-btn--fiscal')) {
        window.setTimeout(() => {
            if (! pdvFinalizarConfirmacaoAindaAtiva(sessao)) {
                return;
            }

            const footer = document.querySelector('.erp-pdv-finalizar__footer-actions');

            if (footer?.dataset?.pixQr === '1' || footer?.dataset?.supertef === '1') {
                return;
            }

            if (document.querySelector('.erp-pdv-pix-qr, #erp-pdv-pix-qr-title, #erp-pdv-supertef-title, .erp-pdv-finalizar-aviso')) {
                return;
            }

            startPdvFiscalTransmitProgress();
        }, 120);
    }

    Promise.resolve(flushPdvFinAjusteBeforeConfirm(component))
        .then(() => component.call('confirmFinalizarComOperacao', btn.dataset.operacao, sessao))
        .catch(() => {
            erpPdvFinalizarSubmitting = false;
        });

    return true;
}

function focusPdvFinalizarParcelas() {
    const qtd = document.getElementById('erp-pdv-parcelas-qtd');

    if (qtd) {
        qtd.focus();
        qtd.select?.();

        return;
    }

    document.querySelector('#erp-pdv-finalizar-tabela-prazo .erp-pdv__grid-row--selected')
        ?.scrollIntoView({ block: 'nearest' });
}

function focusPdvFinalizarCartaoCanhoto() {
    const nsu = document.getElementById('erp-pdv-canhoto-nsu');

    if (nsu) {
        nsu.focus();
        nsu.select?.();

        return;
    }

    document.querySelector('#erp-pdv-finalizar-cartao-canhoto .erp-pdv__grid-row--selected')
        ?.scrollIntoView({ block: 'nearest' });
}

function isFinalizarClienteTyping(event) {
    if (erpPdvFinalizarClienteTyping) {
        return true;
    }

    const target = event?.target;

    if (target?.id === 'erp-pdv-finalizar-cliente') {
        return true;
    }

    if (target?.closest?.('#erp-pdv-finalizar-cliente-lookup-root, #erp-pdv-finalizar-cliente-sugestoes')) {
        return true;
    }

    if (document.activeElement?.id === 'erp-pdv-finalizar-cliente') {
        return true;
    }

    if (document.querySelector('#erp-pdv-finalizar-cliente-sugestoes') !== null) {
        return true;
    }

    return false;
}

function handlePdvFinalizarModalKeydown(event, component) {
    const aviso = document.querySelector('.erp-pdv-finalizar-aviso');

    if (aviso) {
        // Ignora o mesmo Enter que acabou de abrir o aviso (evita fechar na hora).
        const openedAt = Number(aviso.getAttribute('data-opened-at') || 0);

        if (! openedAt) {
            aviso.setAttribute('data-opened-at', String(Date.now()));
        }

        const ageMs = Date.now() - Number(aviso.getAttribute('data-opened-at') || Date.now());

        if (event.key === 'Enter' || event.key === 'Escape') {
            if (event.key === 'Enter' && ageMs < 400) {
                event.preventDefault();

                return;
            }

            event.preventDefault();
            component.call('fecharFinalizarAlerta');
        } else {
            blockPdvMainFunctionKeys(event);
        }

        return;
    }

    const valorFocused = document.activeElement?.id?.startsWith('erp-pdv-finalizar-valor-');
    const cpfFocused = document.activeElement?.id === 'erp-pdv-finalizar-cpf';
    const informacoesFocused = document.activeElement?.id === 'erp-pdv-finalizar-informacoes';
    const dividirFocused = !! document.activeElement?.closest?.('[data-erp-dividir-conta]');
    const ajusteFocused = isPdvFinalizarAjusteInput(document.activeElement);
    const clienteTyping = isFinalizarClienteTyping(event);
    const operacaoFocused = document.activeElement?.classList?.contains('erp-pdv-finalizar__operacao-btn');
    const pixQrModal = document.getElementById('erp-pdv-pix-qr-title') !== null;
    const superTefModal = document.getElementById('erp-pdv-supertef-title') !== null;
    const canhotoModal = document.getElementById('erp-pdv-canhoto-title') !== null;
    const parcelasModal = document.querySelector('.erp-pdv-parcelas-overlay') !== null;

    if (pixQrModal || superTefModal) {
        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('handlePdvEscape');
        } else {
            blockPdvMainFunctionKeys(event);
        }

        return;
    }

    if (canhotoModal) {
        const consultaTaxasLista = document.getElementById('erp-pdv-cartao-consulta-taxas') !== null;

        if (consultaTaxasLista) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                pdvMoverConsultaTaxaLocal(event.key === 'ArrowDown' ? 1 : -1);

                return;
            }

            if (event.key === 'Enter') {
                event.preventDefault();
                pdvAplicarConsultaTaxaLocal(component);

                return;
            }

            if (event.key === 'F4' || event.key === 'Escape') {
                event.preventDefault();
                component.call('cancelFinalizarCartaoCanhoto');

                return;
            }

            blockPdvMainFunctionKeys(event);

            return;
        }

        if (event.key === 'F2') {
            event.preventDefault();
            component.call('gerarParcelasCartaoCanhoto');

            return;
        }

        if (event.key === 'F4' || event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelFinalizarCartaoCanhoto');

            return;
        }

        if (event.key === 'F7') {
            event.preventDefault();
            component.call('concluirCartaoCanhoto');

            return;
        }

        if (event.key === 'Enter') {
            const typing = ['erp-pdv-canhoto-nsu', 'erp-pdv-canhoto-autorizacao', 'erp-pdv-canhoto-maquininha', 'erp-pdv-canhoto-bandeira', 'erp-pdv-canhoto-qtd', 'erp-pdv-canhoto-intervalo']
                .includes(document.activeElement?.id);

            if (typing) {
                event.preventDefault();
                const order = ['erp-pdv-canhoto-nsu', 'erp-pdv-canhoto-autorizacao', 'erp-pdv-canhoto-maquininha', 'erp-pdv-canhoto-bandeira', 'erp-pdv-canhoto-qtd', 'erp-pdv-canhoto-intervalo'];
                const idx = order.indexOf(document.activeElement.id);

                if (idx >= 0 && idx < order.length - 1) {
                    document.getElementById(order[idx + 1])?.focus();

                    return;
                }

                if (document.activeElement?.id === 'erp-pdv-canhoto-intervalo' || document.activeElement?.id === 'erp-pdv-canhoto-qtd') {
                    component.call('gerarParcelasCartaoCanhoto');

                    return;
                }
            }

            event.preventDefault();
            component.call('concluirCartaoCanhoto');

            return;
        }

        blockPdvMainFunctionKeys(event);

        return;
    }

    if (parcelasModal) {
        const carnePrint = document.querySelector('.erp-pdv-carne-print') !== null;
        const tabelasLista = document.querySelector('.erp-pdv-parcelas__tabelas') !== null;

        if (carnePrint) {
            if (event.key === 'Escape') {
                event.preventDefault();
                component.call('fecharCarneImpressao');

                return;
            }

            if (event.key === '1' || event.key.toLowerCase() === 'c') {
                event.preventDefault();
                component.call('escolherCarneImpressaoA4ComCapa');

                return;
            }

            if (event.key === '2' || event.key.toLowerCase() === 'a') {
                event.preventDefault();
                component.call('escolherCarneImpressaoA4');

                return;
            }

            if (event.key === '3' || event.key.toLowerCase() === 'b') {
                event.preventDefault();
                component.call('escolherCarneImpressaoBobina80');

                return;
            }

            blockPdvMainFunctionKeys(event);

            return;
        }

        if (tabelasLista) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                component.call('moveFinalizarTabelaPredefinidaSelection', event.key === 'ArrowDown' ? 1 : -1);
                window.setTimeout(() => {
                    document.querySelector('#erp-pdv-parcelas-tabelas .erp-pdv__grid-row--selected')
                        ?.scrollIntoView({ block: 'nearest' });
                }, 30);

                return;
            }

            if (event.key === 'Enter') {
                event.preventDefault();
                component.call('aplicarTabelaPrazoPredefinida');

                return;
            }

            if (event.key === 'Escape' || event.key === 'F4') {
                event.preventDefault();
                component.call('fecharTabelasPrazoPredefinidas');

                return;
            }

            blockPdvMainFunctionKeys(event);

            return;
        }

        if (event.key === 'F2') {
            event.preventDefault();
            component.call('gerarParcelasCrediario');

            return;
        }

        if (event.key === 'F8') {
            event.preventDefault();
            component.call('abrirTabelasPrazoPredefinidas');

            return;
        }

        if (event.key === 'F6') {
            if (! document.getElementById('erp-pdv-carne-btn')) {
                blockPdvMainFunctionKeys(event);

                return;
            }

            event.preventDefault();
            component.call('abrirCarneImpressao');

            return;
        }

        if (event.key === 'F3') {
            event.preventDefault();
            component.call('excluirParcelaCrediario');

            return;
        }

        if (event.key === 'F4' || event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelFinalizarTabelaPrazoConsulta');

            return;
        }

        if (event.key === 'F7' || event.key === 'Enter') {
            const typing = document.activeElement?.id === 'erp-pdv-parcelas-qtd'
                || document.activeElement?.id === 'erp-pdv-parcelas-intervalo';

            if (event.key === 'Enter' && typing) {
                event.preventDefault();
                component.call('gerarParcelasCrediario');

                return;
            }

            event.preventDefault();
            component.call('concluirParcelasCrediario');

            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            component.call('moveFinalizarParcelaSelection', event.key === 'ArrowDown' ? 1 : -1);
            window.setTimeout(() => {
                document.querySelector('#erp-pdv-finalizar-tabela-prazo .erp-pdv__grid-row--selected')
                    ?.scrollIntoView({ block: 'nearest' });
            }, 30);

            return;
        }

        blockPdvMainFunctionKeys(event);

        return;
    }

    if (isPdvCtrlPressed(event) && ! event.altKey && ! event.metaKey
        && (event.code === 'KeyD' || resolvePdvCtrlLetter(event) === 'd')) {
        event.preventDefault();
        if (! event.__erpPdvCtrlHandled) {
            focusPdvFinalizarDescontoPct();
        }

        return;
    }

    if (event.key === 'Enter' && ajusteFocused) {
        event.preventDefault();
        applyPdvFinalizarAjusteAndReturnToPay(component);

        return;
    }

    if (event.key === 'Enter' && operacaoFocused) {
        event.preventDefault();
        commitAndConfirmFinalizarVenda(component);

        return;
    }

    if (event.key === 'Enter' && (cpfFocused || informacoesFocused)) {
        event.preventDefault();

        return;
    }

    // Campo / sugestão flutuante de cliente: digitar livremente (ex.: "AD").
    // Não capturar atalhos de pagamento (D=Dinheiro, P=Pix…) até sair do campo.
    if (clienteTyping) {
        if (event.key === 'Escape') {
            event.preventDefault();
            // Lista aberta: erp-fin-cliente-lookup.js já fecha/restaura (stopImmediate).
            // Sem lista: restaura o committed e mantém o modal aberto.
            window.ErpFinClienteLookup?.restore('pdv');

            return;
        }

        if (event.key === 'F2') {
            event.preventDefault();
            erpPdvFinalizarClienteTyping = true;
            window.ErpFinClienteLookup?.focusAndSearch('pdv');

            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            // Navegação local na sugestão (erp-fin-cliente-lookup.js) — sem Livewire.
            return;
        }

        // Letras/números/espaço etc. ficam no input — não viram atalho de pagamento.
        return;
    }

    if (valorFocused && event.key === 'Enter') {
        event.preventDefault();
        const input = document.activeElement;
        commitPdvFinalizarValor(input);
        component.call('handlePdvFinalizarValorEnter', input instanceof HTMLInputElement ? input.value : null);

        return;
    }

    // Fiscais F3â€“F6 (atalhos dos botÃµes do terminal) â€” preservados; meios nÃ£o usam essas teclas.
    if (['F3', 'F4', 'F5', 'F6'].includes(event.key)) {
        if (triggerFinalizarOperacao(component, event.key)) {
            event.preventDefault();

            return;
        }
    }

    // Concluir: somente o atalho configurado (F7/F9/F10) â€” o <kbd> do botÃ£o.
    // F7 em canhoto/parcelas jÃ¡ retorna acima. F7 NÃƒO conclui se a config for F9/F10.
    const atalhoConcluir = (document.querySelector('.erp-pdv-finalizar__footer-actions')?.dataset?.erpAtalhoConcluir
        || 'F10').toUpperCase();
    if (event.key === atalhoConcluir) {
        event.preventDefault();
        commitAndConfirmFinalizarVenda(component);

        return;
    }

    // F8 = prÃ³xima forma no PDV (Tela de Venda: sÃ³ setas).
    if (event.key === 'F8') {
        event.preventDefault();
        component.call('movePagamentoSelection', 1);

        return;
    }

    if (event.key === 'F6') {
        event.preventDefault();
        document.getElementById('erp-pdv-finalizar-cpf')?.focus();

        return;
    }

    if (event.key === 'F2') {
        event.preventDefault();
        erpPdvFinalizarClienteTyping = true;
        window.ErpFinClienteLookup?.focusAndSearch('pdv');

        return;
    }

    // Meios de pagamento (letra ou F do cadastro) — após Concluir/fiscais/F8.
    // Valor, % e R$ de desconto/acréscimo: letra dispara atalho e não entra no campo.
    if (! event.ctrlKey && ! event.altKey && ! event.metaKey
        && ! cpfFocused && ! informacoesFocused) {
        const tecla = (event.key || '').toUpperCase();
        const atalhos = collectFinalizarAtalhos();
        const isLetra = /^[A-Z]$/.test(tecla);
        const numericFocused = isPdvFinalizarNumericInput(document.activeElement);

        if (numericFocused && isLetra) {
            event.preventDefault();
            if (atalhos.has(tecla) && ! event.repeat) {
                dispatchPdvFinalizarAtalho(component, tecla);
            }

            return;
        }

        if (atalhos.has(tecla)) {
            event.preventDefault();
            if (! event.repeat) {
                dispatchPdvFinalizarAtalho(component, tecla);
            }

            return;
        }
    }

    if (! event.ctrlKey && ! event.altKey && ! event.metaKey
        && ! valorFocused && ! cpfFocused && ! informacoesFocused && ! dividirFocused && ! ajusteFocused) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            component.call('movePagamentoSelection', event.key === 'ArrowDown' ? 1 : -1);

            return;
        }
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        component.call('handlePdvEscape');

        return;
    }

    // Não vazar F4/F5/F6/F7 da tela principal enquanto o F7 estiver aberto.
    blockPdvMainFunctionKeys(event);
}

function handlePdvModalKeydown(event, component, isFormModal) {
    if (document.getElementById('erp-pdv-unlock-password')) {
        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmUnlockPdv');
        } else {
            blockPdvMainFunctionKeys(event);
        }

        return;
    }

    if (document.getElementById('erp-pdv-moedas-title')) {
        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('fecharContarMoedas');

            return;
        }

        if (event.key === 'Enter' || event.key === 'F2') {
            event.preventDefault();
            component.call('confirmarContarMoedas');

            return;
        }

        // NÃ£o vazar F10/outros atalhos para o PDV enquanto conta moedas.
        blockPdvMainFunctionKeys(event);

        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();

        if (isPdvSairOverlayOpen()) {
            hidePdvSairOverlay();
        }

        component.call('handlePdvEscape');

        return;
    }

    const fiscalOverlayImprimir = document.getElementById('erp-pdv-fiscal-overlay-imprimir');
    const fiscalOverlayEntendido = document.getElementById('erp-pdv-fiscal-overlay-entendido');
    const fiscalOverlaySair = document.getElementById('erp-pdv-fiscal-overlay-sair');

    if (fiscalOverlayImprimir || fiscalOverlayEntendido || fiscalOverlaySair) {
        if (event.key === 'Enter') {
            event.preventDefault();

            if (fiscalOverlayImprimir) {
                component.call('imprimirProtocoloCancelamentoNfce');
            } else {
                component.call('sairPdvFiscalOverlay');
            }
        }

        if (event.key.toLowerCase() === 's' && fiscalOverlaySair && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('sairPdvFiscalOverlay');
        }

        return;
    }

    if (isPdvSairOverlayOpen()) {
        if (event.key === 'Enter') {
            event.preventDefault();
            hidePdvSairOverlay();
            component.call('confirmSairPdv');
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('closePdvModal');
        }

        return;
    }

    const excluirModal = document.getElementById('erp-pdv-excluir-title');

    if (excluirModal) {
        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmExcluirItemCupom');
        }

        return;
    }

    const finalizarImprimirConfirm = document.getElementById('erp-pdv-finalizar-imprimir-title');

    if (finalizarImprimirConfirm) {
        const sim = document.getElementById('erp-pdv-finalizar-imprimir-sim');
        const nao = document.getElementById('erp-pdv-finalizar-imprimir-nao');

        if (event.key === 'Tab' || event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const focusSim = document.activeElement !== sim;

            (focusSim ? sim : nao)?.focus();
            sim?.classList.toggle('erp-pdv-modal__btn--primary', focusSim);
            nao?.classList.toggle('erp-pdv-modal__btn--primary', ! focusSim);

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmFinalizarImprimir', document.activeElement === sim);

            return;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmFinalizarImprimir', true);

            return;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmFinalizarImprimir', false);

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelFinalizarImprimir');

            return;
        }

        return;
    }

    const imprimirPosVenda = document.getElementById('erp-pdv-imprimir-pos-venda-title');

    if (imprimirPosVenda) {
        const sim = document.getElementById('erp-pdv-imprimir-pos-venda-sim');
        const nao = document.getElementById('erp-pdv-imprimir-pos-venda-nao');

        if (event.key === 'Tab' || event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const focusSim = document.activeElement !== sim;

            (focusSim ? sim : nao)?.focus();
            sim?.classList.toggle('erp-pdv-modal__btn--primary', focusSim);
            nao?.classList.toggle('erp-pdv-modal__btn--primary', ! focusSim);

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImprimirPosVenda', document.activeElement === sim);

            return;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirPosVenda', true);

            return;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirPosVenda', false);

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('confirmImprimirPosVenda', false);

            return;
        }

        return;
    }

    const imprimirMovimentoCaixa = document.getElementById('erp-pdv-imprimir-movimento-caixa-title');

    if (imprimirMovimentoCaixa) {
        const sim = document.getElementById('erp-pdv-imprimir-movimento-caixa-sim');
        const nao = document.getElementById('erp-pdv-imprimir-movimento-caixa-nao');

        if (event.key === 'Tab' || event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const focusSim = document.activeElement !== sim;

            (focusSim ? sim : nao)?.focus();
            sim?.classList.toggle('erp-pdv-modal__btn--primary', focusSim);
            nao?.classList.toggle('erp-pdv-modal__btn--primary', ! focusSim);

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImprimirMovimentoCaixa', document.activeElement === sim);

            return;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirMovimentoCaixa', true);

            return;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirMovimentoCaixa', false);

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('confirmImprimirMovimentoCaixa', false);

            return;
        }

        return;
    }

    const imprimirResumoCaixa = document.getElementById('erp-pdv-imprimir-resumo-caixa-title');

    if (imprimirResumoCaixa) {
        const sim = document.getElementById('erp-pdv-imprimir-resumo-caixa-sim');
        const nao = document.getElementById('erp-pdv-imprimir-resumo-caixa-nao');

        if (event.key === 'Tab' || event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const focusSim = document.activeElement !== sim;

            (focusSim ? sim : nao)?.focus();
            sim?.classList.toggle('erp-pdv-modal__btn--primary', focusSim);
            nao?.classList.toggle('erp-pdv-modal__btn--primary', ! focusSim);

            return;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImprimirResumoCaixa', document.activeElement === sim);

            return;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirResumoCaixa', true);

            return;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmImprimirResumoCaixa', false);

            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('confirmImprimirResumoCaixa', false);

            return;
        }

        return;
    }

    const cancelarVendaConfirm = document.getElementById('erp-pdv-cancelar-venda-title');

    if (cancelarVendaConfirm) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const active = document.activeElement;

            if (active?.id === 'erp-pdv-cancelar-venda-nao') {
                component.call('cancelCancelarCupom');
            } else {
                component.call('confirmCancelarCupom');
            }

            return true;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const sim = document.getElementById('erp-pdv-cancelar-venda-sim');
            const nao = document.getElementById('erp-pdv-cancelar-venda-nao');

            if (document.activeElement === nao) {
                sim?.focus();
            } else {
                nao?.focus();
            }

            return true;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmCancelarCupom');

            return true;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('cancelCancelarCupom');

            return true;
        }

        return true;
    }
    const finalizarCadastroConfirm = document.getElementById('erp-pdv-finalizar-cadastro-title');

    if (finalizarCadastroConfirm) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const active = document.activeElement;

            if (active?.id === 'erp-pdv-finalizar-cadastro-nao') {
                component.call('cancelarCadastrarClienteFinalizar');
            } else {
                component.call('confirmarCadastrarClienteFinalizar');
            }

            return true;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelarCadastrarClienteFinalizar');

            return true;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const sim = document.getElementById('erp-pdv-finalizar-cadastro-sim');
            const nao = document.getElementById('erp-pdv-finalizar-cadastro-nao');

            if (document.activeElement === nao) {
                sim?.focus();
            } else {
                nao?.focus();
            }

            return true;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmarCadastrarClienteFinalizar');

            return true;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('cancelarCadastrarClienteFinalizar');

            return true;
        }

        return true;
    }
    const finalizarSairConfirm = document.getElementById('erp-pdv-finalizar-sair-title');

    if (finalizarSairConfirm) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const active = document.activeElement;

            if (active?.id === 'erp-pdv-finalizar-sair-nao') {
                component.call('cancelCloseFinalizar');
            } else {
                component.call('confirmCloseFinalizar');
            }

            return true;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();
            const sim = document.getElementById('erp-pdv-finalizar-sair-sim');
            const nao = document.getElementById('erp-pdv-finalizar-sair-nao');

            if (document.activeElement === nao) {
                sim?.focus();
            } else {
                nao?.focus();
            }

            return true;
        }

        if (event.key.toLowerCase() === 's' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('confirmCloseFinalizar');

            return true;
        }

        if (event.key.toLowerCase() === 'n' && ! event.ctrlKey && ! event.altKey && ! event.metaKey) {
            event.preventDefault();
            component.call('cancelCloseFinalizar');

            return true;
        }

        return true;
    }

    const finalizarModal = document.getElementById('erp-pdv-finalizar-title');

    if (finalizarModal) {
        handlePdvFinalizarModalKeydown(event, component);

        return;
    }

    if (handlePdvListModalKeydown(event, component)) {
        blockPdvMainFunctionKeys(event);

        return;
    }

    // Caixa NÃƒO usa --form/--small; tratar F2/F10 pelo tÃ­tulo, fora de isFormModal.
    const caixaTitle = document.getElementById('erp-pdv-caixa-title');

    if (caixaTitle) {
        const isAbrir = (caixaTitle.textContent || '').includes('Abrir');

        if (event.key === 'F10' && ! isAbrir) {
            event.preventDefault();
            component.call('confirmFecharCaixa');

            return;
        }

        if (event.key === 'F2') {
            event.preventDefault();

            if (isAbrir) {
                component.call('confirmAbrirCaixa');
            } else {
                component.call('imprimirResumoCaixaFechamento');
            }

            return;
        }
    }

    if (event.key === 'F2' && document.getElementById('erp-pdv-resumo-title')) {
        event.preventDefault();
        component.call('imprimirResumoCaixaAtual');

        return;
    }

    if (isFormModal) {
        if (event.key === 'F10') {
            const sangriaModal = document.getElementById('erp-pdv-sangria-title');
            const suprimentoModal = document.getElementById('erp-pdv-suprimento-title');

            if (sangriaModal || suprimentoModal) {
                event.preventDefault();
                component.call(sangriaModal ? 'gravarSangria' : 'gravarSuprimento');

                return;
            }
        }
    }

    // F2 continua Abrir Caixa. Com o Menu Fiscal aberto, teclas de funÃ§Ã£o nÃ£o vazam.
    if (document.getElementById('erp-pdv-menu-fiscal-panel')
        || document.getElementById('erp-pdv-menu-fiscal-identificacao-title')
        || document.getElementById('erp-pdv-menu-fiscal-xml-title')
        || document.getElementById('erp-pdv-menu-fiscal-registros-title')
        || document.getElementById('erp-pdv-menu-fiscal-dav-title')) {
        if (/^F\d{1,2}$/.test(event.key)) {
            event.preventDefault();
        }

        return;
    }

    blockPdvMainFunctionKeys(event);
}

function pdvVendedorVendaRows() {
    return Array.from(document.querySelectorAll('#erp-pdv-vendedor-venda-list [data-vendedor-id]'))
        .filter((row) => ! row.hidden && ! row.closest('li')?.hidden);
}

function selectPdvVendedorVendaRow(row) {
    const rows = Array.from(document.querySelectorAll('#erp-pdv-vendedor-venda-list [data-vendedor-id]'));

    rows.forEach((item) => {
        const selected = item === row;
        item.classList.toggle('erp-pdv-vendedor-row--selected', selected);
        item.setAttribute('aria-selected', selected ? 'true' : 'false');
    });

    row?.scrollIntoView({ block: 'nearest' });
}

function movePdvVendedorVendaSelection(delta) {
    const rows = pdvVendedorVendaRows();

    if (! rows.length) {
        return;
    }

    const current = rows.findIndex((row) => row.classList.contains('erp-pdv-vendedor-row--selected'));
    const base = current >= 0 ? current : 0;
    const next = Math.max(0, Math.min(rows.length - 1, base + delta));
    selectPdvVendedorVendaRow(rows[next]);
}

function filterPdvVendedorVendaRows() {
    const input = document.getElementById('erp-pdv-vendedor-venda-search');
    const term = (input?.value || '').trim().toLocaleUpperCase('pt-BR');
    const rows = Array.from(document.querySelectorAll('#erp-pdv-vendedor-venda-list [data-vendedor-id]'));
    let first = null;

    rows.forEach((row) => {
        const blob = String(row.dataset.busca || '').toLocaleUpperCase('pt-BR');
        const show = term === '' || blob.includes(term);
        row.hidden = ! show;
        const item = row.closest('li');

        if (item) {
            item.hidden = ! show;
        }

        if (show && first === null) {
            first = row;
        }
    });

    if (first) {
        selectPdvVendedorVendaRow(first);
    }
}

function confirmPdvVendedorVenda(component) {
    const row = pdvVendedorVendaRows().find((item) => item.classList.contains('erp-pdv-vendedor-row--selected'))
        || pdvVendedorVendaRows()[0];

    if (! row || ! component) {
        return;
    }

    const id = Number.parseInt(row.dataset.vendedorId || '', 10);

    if (! Number.isFinite(id) || id <= 0) {
        return;
    }

    component.call('confirmarVendedorDaVenda', id);
}

function bindPdvVendedorVendaModal() {
    const root = document.getElementById('erp-pdv-vendedor-venda');

    if (! root || root.dataset.bound === '1') {
        filterPdvVendedorVendaRows();

        return;
    }

    root.dataset.bound = '1';

    const search = document.getElementById('erp-pdv-vendedor-venda-search');
    const list = document.getElementById('erp-pdv-vendedor-venda-list');
    const confirm = document.getElementById('erp-pdv-vendedor-venda-confirm');

    search?.addEventListener('input', filterPdvVendedorVendaRows);
    confirm?.addEventListener('click', () => {
        const page = document.querySelector('.erp-pdv-page') ?? document.querySelector('.erp-pdv');
        const component = page ? getErpPdvComponent(page) : null;
        confirmPdvVendedorVenda(component);
    });
    list?.addEventListener('click', (event) => {
        const row = event.target.closest('[data-vendedor-id]');

        if (row) {
            selectPdvVendedorVendaRow(row);
        }
    });
    list?.addEventListener('dblclick', (event) => {
        const row = event.target.closest('[data-vendedor-id]');

        if (! row) {
            return;
        }

        selectPdvVendedorVendaRow(row);
        const page = document.querySelector('.erp-pdv-page') ?? document.querySelector('.erp-pdv');
        const component = page ? getErpPdvComponent(page) : null;
        confirmPdvVendedorVenda(component);
    });

    filterPdvVendedorVendaRows();
}

function handlePdvVendedorVendaKeydown(event, component) {
    if (! document.getElementById('erp-pdv-vendedor-venda')) {
        return false;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        movePdvVendedorVendaSelection(event.key === 'ArrowDown' ? 1 : -1);

        return true;
    }

    if (event.key === 'Enter') {
        event.preventDefault();
        confirmPdvVendedorVenda(component);

        return true;
    }

    if (/^F\d{1,2}$/.test(event.key)) {
        event.preventDefault();
    }

    return true;
}

function handlePdvListModalKeydown(event, component) {
    if (handlePdvVendedorVendaKeydown(event, component)) {
        return true;
    }

    const importarMenu = document.getElementById('erp-pdv-importar-menu-panel');

    if (importarMenu) {
        const fnMap = {
            F2: 'pedido',
            F3: 'orcamento',
            F4: 'ordem_servico',
        };

        if (fnMap[event.key]) {
            event.preventDefault();
            component.call('selectImportarTipo', fnMap[event.key]);

            return true;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            component.call('moveImportarMenuSelection', event.key === 'ArrowDown' ? 1 : -1);
            window.setTimeout(() => {
                document.querySelector('.erp-pdv-importar-menu__btn--selected')?.focus();
            }, 60);

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImportarMenuSelection');

            return true;
        }

        return true;
    }

    const importarPedidoPanel = document.getElementById('erp-pdv-importar-pedido-panel');

    if (importarPedidoPanel) {
        const pedidoNumeroFocused = document.activeElement?.id === 'erp-pdv-importar-pedido-numero';
        const pedidoDeFocused = document.activeElement?.id === 'erp-pdv-importar-pedido-de';
        const pedidoAteFocused = document.activeElement?.id === 'erp-pdv-importar-pedido-ate';

        if (event.key === 'F9') {
            event.preventDefault();
            component.call('refreshImportarPedidoResults');

            return true;
        }

        if (event.key === 'F2') {
            event.preventDefault();
            component.call('confirmImportarPedido');

            return true;
        }

        if ((pedidoNumeroFocused || pedidoDeFocused || pedidoAteFocused)
            && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('moveImportarPedidoSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-importar-pedido-row-');

            return true;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            component.call('moveImportarPedidoSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-importar-pedido-row-');

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImportarPedido');

            return true;
        }

        return true;
    }

    const gradeModal = document.getElementById('erp-pdv-grade-confirm');

    if (gradeModal) {
        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmPdvGrade');

            return true;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            component.call('movePdvGradeSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-grade-row-');

            return true;
        }

        return false;
    }


    const serialSearch = document.getElementById('erp-pdv-serial-search');

    if (serialSearch) {
        const serialFocused = document.activeElement?.id === 'erp-pdv-serial-search';

        if (serialFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('movePdvSerialSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-serial-row-');

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmPdvSerial');

            return true;
        }

        return false;
    }

    const buscaSearch = document.getElementById('erp-pdv-busca-avancada-search');

    if (buscaSearch) {
        const buscaFocused = document.activeElement?.id === 'erp-pdv-busca-avancada-search';
        const printable = event.key.length === 1 && ! event.ctrlKey && ! event.altKey && ! event.metaKey;

        if (! buscaFocused && printable) {
            event.preventDefault();
            try {
                buscaSearch.focus({ preventScroll: true });
            } catch (_) {
                buscaSearch.focus();
            }

            const start = buscaSearch.selectionStart ?? buscaSearch.value.length;
            const end = buscaSearch.selectionEnd ?? buscaSearch.value.length;
            const inserted = buscaSearch.hasAttribute('data-erp-uppercase')
                ? event.key.toUpperCase()
                : event.key;
            buscaSearch.value = buscaSearch.value.slice(0, start) + inserted + buscaSearch.value.slice(end);
            const caret = start + inserted.length;
            try {
                buscaSearch.setSelectionRange(caret, caret);
            } catch (_) {}
            buscaSearch.dispatchEvent(new Event('input', { bubbles: true }));

            return true;
        }

        if (buscaFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('moveBuscaAvancadaSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-busca-avancada-row-');

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmBuscaAvancada');

            return true;
        }

        return false;
    }

    const removerSearch = document.getElementById('erp-pdv-remover-itens-search');
    const removerSim = document.getElementById('erp-pdv-remover-itens-sim');
    const removerNao = document.getElementById('erp-pdv-remover-itens-nao');

    if (removerSim || removerNao) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const active = document.activeElement;

            if (active === removerNao) {
                component.call('cancelRemoverItensConfirm');
            } else {
                component.call('confirmRemoverItens');
            }

            return true;
        }

        if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            event.preventDefault();

            if (document.activeElement === removerNao) {
                removerSim?.focus();
            } else {
                removerNao?.focus();
            }

            return true;
        }

        return true;
    }

    if (removerSearch) {
        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('handleRemoverItensSearchEnter', removerSearch.value || '');

            return true;
        }

        return false;
    }

    const descontoValor = document.getElementById('erp-pdv-desconto-preco');

    if (descontoValor) {
        if (event.key === 'Enter') {
            event.preventDefault();
            commitPdvMaskValue(descontoValor);
            component.call('confirmDescontoItem');

            return true;
        }

        return false;
    }

    const authPassword = document.getElementById('erp-pdv-auth-password');

    if (authPassword) {
        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmPdvAutorizacao');

            return true;
        }

        return false;
    }

    const buscaPrecoSearch = document.getElementById('erp-pdv-busca-preco-search');

    if (buscaPrecoSearch) {
        const buscaPrecoFocused = document.activeElement?.id === 'erp-pdv-busca-preco-search';

        // Enter no campo: consulta (leitor + manual). Não fecha e não adiciona à venda.
        // Valor do input evita corrida com o debounce do wire:model.
        if (buscaPrecoFocused && event.key === 'Enter') {
            event.preventDefault();
            component.call('submitBuscaPreco', buscaPrecoSearch.value || '');

            return true;
        }

        return false;
    }

    const importarSearch = document.getElementById('erp-pdv-importar-search');

    if (importarSearch) {
        const importarFocused = document.activeElement?.id === 'erp-pdv-importar-search';

        if (importarFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('moveImportarSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-importar-row-');

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmImportarOrcamento');

            return true;
        }

        return false;
    }

    const receberSearch = document.getElementById('erp-pdv-receber-search');
    const receberValor = document.getElementById('erp-pdv-receber-valor');

    if (receberSearch || receberValor) {
        const receberFocused = document.activeElement?.id === 'erp-pdv-receber-search';

        if (receberFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('moveReceberSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-receber-row-');

            return true;
        }

        if (event.key === 'Enter') {
            event.preventDefault();
            component.call('confirmReceberConta');

            return true;
        }

        return false;
    }

    const consultaVendaSearch = document.getElementById('erp-pdv-consulta-venda-search');

    if (consultaVendaSearch) {
        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelConsultaVenda');

            return true;
        }

        const consultaFocused = document.activeElement?.id === 'erp-pdv-consulta-venda-search';

        if (consultaFocused && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            component.call('moveConsultaVendaSelection', event.key === 'ArrowDown' ? 1 : -1);
            scrollPdvModalRowIntoView('erp-pdv-consulta-venda-row-');

            return true;
        }

        // Espaço e Delete no campo de pesquisa digitam/apagam normalmente.
        if (event.key === 'Enter' && document.activeElement?.tagName !== 'BUTTON') {
            event.preventDefault();
            component.call('imprimirConsultaVenda');

            return true;
        }

        if (event.key === 'F6' || (event.key === 'Delete' && ! consultaFocused)) {
            event.preventDefault();
            component.call('requestEstornarConsultaVenda');

            return true;
        }

        return false;
    }

    const suspenderVendaIdentificador = document.getElementById('erp-pdv-suspender-venda-identificador');

    if (suspenderVendaIdentificador) {
        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelSuspenderVenda');

            return true;
        }

        // Enter: wire:keydown.enter no input.
        return false;
    }

    const vendasEsperaRoot = document.querySelector('.erp-pdv-vendas-espera');

    if (vendasEsperaRoot) {
        const activeId = document.activeElement?.id || '';
        const inMotivo = activeId === 'erp-pdv-vendas-espera-motivo';

        if (event.key === 'Escape') {
            event.preventDefault();
            component.call('cancelVendaEmEspera');

            return true;
        }

        // â†‘/â†“ locais (sem Livewire). No motivo, setas movem o cursor do texto.
        if (! inMotivo && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
            event.preventDefault();
            moveVendasEsperaSelectionLocal(event.key === 'ArrowDown' ? 1 : -1);

            return true;
        }

        if (event.key === 'Enter' && ! inMotivo) {
            event.preventDefault();
            window.erpPdvRecuperarVendaEsperaSelecionada();

            return true;
        }

        if (event.key === 'Delete' && ! inMotivo) {
            event.preventDefault();
            const index = getVendasEsperaSelectedIndex();
            if (index !== null) {
                // SÃ³ sincroniza Ã­ndice (foco no motivo); sem re-render da grade.
                component.call('selectVendaEsperaRow', index);
            }

            return true;
        }

        return false;
    }

    const statusSelectKind = getPdvStatusSelectKindFromDom();

    if (statusSelectKind) {
        if (event.key === 'Enter') {
            event.preventDefault();
            confirmPdvStatusSelectFromUi(statusSelectKind);

            return true;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            movePdvStatusSelectLocal(statusSelectKind, event.key === 'ArrowDown' ? 1 : -1);

            return true;
        }

        return true;
    }

    const tabelaPrecoPanel = document.getElementById('erp-pdv-tabela-preco-panel')
        ?? document.getElementById('erp-pdv-tabela-preco-confirm');

    if (tabelaPrecoPanel) {
        if (event.key === 'Enter') {
            event.preventDefault();
            const index = getTabelaPrecoSelectedIndex();
            if (index !== null) {
                component.call('confirmTabelaPrecoAt', index);
            } else {
                component.call('confirmTabelaPreco');
            }

            return true;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            // Navegação 100% local — sem round-trip Livewire (evita delay das setas).
            moveTabelaPrecoSelectionLocal(event.key === 'ArrowDown' ? 1 : -1);

            return true;
        }

        return true;
    }

    return false;
}

function getPdvStatusSelectKindFromDom() {
    if (document.getElementById('erp-pdv-status-vendedor-panel')
        || document.getElementById('erp-pdv-status-vendedor-confirm')) {
        return 'vendedor';
    }

    if (document.getElementById('erp-pdv-status-estoque-panel')
        || document.getElementById('erp-pdv-status-estoque-confirm')) {
        return 'estoque';
    }

    return null;
}

function getPdvStatusSelectConfig(kind) {
    if (kind === 'vendedor') {
        return {
            panelId: 'erp-pdv-status-vendedor-panel',
            rowPrefix: 'erp-pdv-status-vendedor-row-',
            confirmAt: 'confirmStatusVendedorAt',
            confirm: 'confirmStatusVendedor',
        };
    }

    if (kind === 'estoque') {
        return {
            panelId: 'erp-pdv-status-estoque-panel',
            rowPrefix: 'erp-pdv-status-estoque-row-',
            confirmAt: 'confirmStatusEstoqueAt',
            confirm: 'confirmStatusEstoque',
        };
    }

    return null;
}

function getPdvStatusSelectRows(kind) {
    const cfg = getPdvStatusSelectConfig(kind);
    const panel = cfg ? document.getElementById(cfg.panelId) : null;

    if (! panel) {
        return [];
    }

    return Array.from(panel.querySelectorAll('[id^="' + cfg.rowPrefix + '"]'));
}

function getPdvStatusSelectIndex(kind) {
    const cfg = getPdvStatusSelectConfig(kind);
    const panel = cfg ? document.getElementById(cfg.panelId) : null;

    if (! panel) {
        return null;
    }

    if (panel.dataset.selectedIndex !== undefined && panel.dataset.selectedIndex !== '') {
        const parsed = Number.parseInt(panel.dataset.selectedIndex, 10);

        if (Number.isFinite(parsed)) {
            return parsed;
        }
    }

    const rows = getPdvStatusSelectRows(kind);
    const current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));

    return current >= 0 ? current : (rows.length ? 0 : null);
}

function movePdvStatusSelectLocal(kind, delta) {
    const cfg = getPdvStatusSelectConfig(kind);
    const panel = cfg ? document.getElementById(cfg.panelId) : null;
    const rows = getPdvStatusSelectRows(kind);

    if (! panel || ! rows.length) {
        return;
    }

    let current = getPdvStatusSelectIndex(kind);

    if (current === null) {
        current = 0;
    }

    const next = Math.max(0, Math.min(rows.length - 1, current + delta));
    panel.dataset.selectedIndex = String(next);

    rows.forEach((row, index) => {
        const selected = index === next;
        row.classList.toggle('erp-pdv__grid-row--selected', selected);
        row.setAttribute('aria-selected', selected ? 'true' : 'false');
        row.tabIndex = selected ? 0 : -1;
    });

    rows[next].focus({ preventScroll: true });
    rows[next].scrollIntoView({ block: 'nearest' });
}

function focusPdvStatusSelectPanel(kind) {
    const cfg = getPdvStatusSelectConfig(kind);
    const panel = cfg ? document.getElementById(cfg.panelId) : null;
    const rows = getPdvStatusSelectRows(kind);

    if (! panel || ! rows.length) {
        document.getElementById(cfg?.panelId?.replace('-panel', '-confirm'))?.focus();

        return;
    }

    let current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));

    if (current < 0) {
        current = 0;
    }

    panel.dataset.selectedIndex = String(current);
    (rows[current] ?? document.getElementById(cfg.panelId.replace('-panel', '-confirm')))?.focus();
}

window.confirmPdvStatusSelectFromUi = function confirmPdvStatusSelectFromUi(kind) {
    const cfg = getPdvStatusSelectConfig(kind);
    const page = document.querySelector('.erp-pdv-page') ?? document.querySelector('.erp-pdv');
    const component = page ? getErpPdvComponent(page) : null;

    if (! cfg || ! component) {
        return;
    }

    const index = getPdvStatusSelectIndex(kind);

    if (index !== null) {
        component.call(cfg.confirmAt, index);
    } else {
        component.call(cfg.confirm);
    }
};

function getTabelaPrecoRows() {
    const panel = document.getElementById('erp-pdv-tabela-preco-panel');
    if (! panel) {
        return [];
    }

    return Array.from(panel.querySelectorAll('[id^="erp-pdv-tabela-preco-row-"]'));
}

function getTabelaPrecoSelectedIndex() {
    const panel = document.getElementById('erp-pdv-tabela-preco-panel');
    if (! panel) {
        return null;
    }

    if (panel.dataset.selectedIndex !== undefined && panel.dataset.selectedIndex !== '') {
        const parsed = Number.parseInt(panel.dataset.selectedIndex, 10);
        if (Number.isFinite(parsed)) {
            return parsed;
        }
    }

    const rows = getTabelaPrecoRows();
    const current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));

    return current >= 0 ? current : (rows.length ? 0 : null);
}

function syncTabelaPrecoSelectionFromDom() {
    const panel = document.getElementById('erp-pdv-tabela-preco-panel');
    const rows = getTabelaPrecoRows();
    if (! panel || ! rows.length) {
        return;
    }

    let current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
    if (current < 0) {
        current = 0;
    }

    panel.dataset.selectedIndex = String(current);
}

function moveTabelaPrecoSelectionLocal(delta) {
    const panel = document.getElementById('erp-pdv-tabela-preco-panel');
    const rows = getTabelaPrecoRows();
    if (! panel || ! rows.length) {
        return;
    }

    let current = getTabelaPrecoSelectedIndex();
    if (current === null) {
        current = 0;
    }

    const next = Math.max(0, Math.min(rows.length - 1, current + delta));
    panel.dataset.selectedIndex = String(next);

    rows.forEach((row, index) => {
        const selected = index === next;
        row.classList.toggle('erp-pdv__grid-row--selected', selected);
        row.setAttribute('aria-selected', selected ? 'true' : 'false');
        row.tabIndex = selected ? 0 : -1;
    });

    rows[next].focus({ preventScroll: true });
    rows[next].scrollIntoView({ block: 'nearest' });
}

window.confirmPdvTabelaPrecoFromUi = function confirmPdvTabelaPrecoFromUi() {
    const page = document.querySelector('.erp-pdv-page') ?? document.querySelector('.erp-pdv');
    const component = page ? getErpPdvComponent(page) : null;
    if (! component) {
        return;
    }

    const index = getTabelaPrecoSelectedIndex();
    if (index !== null) {
        component.call('confirmTabelaPrecoAt', index);
    } else {
        component.call('confirmTabelaPreco');
    }
};

function scrollPdvModalRowIntoView(prefix) {
    window.requestAnimationFrame(() => {
        const rows = document.querySelectorAll(`.erp-pdv-modal [id^="${prefix}"]`);

        for (const row of rows) {
            if (row.classList.contains('erp-pdv__grid-row--marked')
                || row.classList.contains('erp-pdv__grid-row--selected')
                || row.classList.contains('erp-pdv-vendedor-row--selected')) {
                row.scrollIntoView({ block: 'nearest' });

                return;
            }
        }
    });
}

function getVendasEsperaRoot() {
    return document.querySelector('.erp-pdv-vendas-espera');
}

function getVendasEsperaRows() {
    const root = getVendasEsperaRoot();
    if (! root) {
        return [];
    }

    return Array.from(root.querySelectorAll('[id^="erp-pdv-vendas-espera-row-"]'));
}

function getVendasEsperaSelectedIndex() {
    const root = getVendasEsperaRoot();
    const rows = getVendasEsperaRows();
    if (! root || ! rows.length) {
        return null;
    }

    if (root.dataset.selectedIndex !== undefined && root.dataset.selectedIndex !== '') {
        const parsed = Number.parseInt(root.dataset.selectedIndex, 10);
        if (Number.isFinite(parsed) && parsed >= 0 && parsed < rows.length) {
            return parsed;
        }
    }

    const marked = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--marked'));

    return marked >= 0 ? marked : 0;
}

function moveVendasEsperaSelectionLocal(delta) {
    const root = getVendasEsperaRoot();
    const rows = getVendasEsperaRows();
    if (! root || ! rows.length) {
        return;
    }

    const current = getVendasEsperaSelectedIndex() ?? 0;
    const next = Math.max(0, Math.min(rows.length - 1, current + delta));

    root.dataset.selectedIndex = String(next);
    rows.forEach((row, index) => {
        row.classList.toggle('erp-pdv__grid-row--marked', index === next);
    });
    rows[next].scrollIntoView({ block: 'nearest' });
}

function selectVendasEsperaRowLocal(index) {
    const root = getVendasEsperaRoot();
    const rows = getVendasEsperaRows();
    if (! root || ! rows.length || index < 0 || index >= rows.length) {
        return;
    }

    root.dataset.selectedIndex = String(index);
    rows.forEach((row, i) => {
        row.classList.toggle('erp-pdv__grid-row--marked', i === index);
    });
    rows[index].scrollIntoView({ block: 'nearest' });
}

function getErpPdvLivewireComponent() {
    const page = document.querySelector('.erp-pdv-page') ?? document.querySelector('.erp-pdv');

    return page ? getErpPdvComponent(page) : null;
}

window.erpPdvSelectVendaEsperaRow = function erpPdvSelectVendaEsperaRow(index) {
    const idx = Number.parseInt(String(index), 10);
    if (! Number.isFinite(idx)) {
        return;
    }

    selectVendasEsperaRowLocal(idx);

    const component = getErpPdvLivewireComponent();
    // Livewire.find â†’ component.$wire; Alpine fallback pode jÃ¡ devolver $wire.
    const wire = component?.$wire ?? component;
    // Sincroniza Ã­ndice sem re-render (Enter/Descartar usam o Ã­ndice local de qualquer forma).
    if (wire && typeof wire.set === 'function') {
        wire.set('selectedVendaEsperaIndex', idx, false);
    }
};

window.erpPdvRecuperarVendaEsperaSelecionada = function erpPdvRecuperarVendaEsperaSelecionada() {
    const component = getErpPdvLivewireComponent();
    const index = getVendasEsperaSelectedIndex();
    if (! component || index === null) {
        return;
    }

    component.call('recuperarVendaEmEsperaAt', index);
};

window.erpPdvDescartarVendaEsperaSelecionada = function erpPdvDescartarVendaEsperaSelecionada() {
    const component = getErpPdvLivewireComponent();
    const index = getVendasEsperaSelectedIndex();
    if (! component || index === null) {
        return;
    }

    component.call('confirmarExcluirVendaEmEsperaAt', index);
};

let erpPdvConfirmTimer = null;
/** @type {number|null} */
let erpPdvSearchSelectionPendingIndex = null;
/** @type {ReturnType<typeof setTimeout>|null} */
let erpPdvSearchSelectionSyncTimer = null;
/** @type {Promise<void>|null} */
let erpPdvSearchSelectionSyncPromise = null;

function showPdvProdutoConfirmado(nome) {
    const el = document.getElementById('erp-pdv-product-name');

    if (! el || ! nome) {
        return;
    }

    el.textContent = nome;
    el.classList.add('erp-pdv__product-line--flash');

    if (erpPdvConfirmTimer) {
        window.clearTimeout(erpPdvConfirmTimer);
    }

    erpPdvConfirmTimer = window.setTimeout(() => {
        el.classList.remove('erp-pdv__product-line--flash');
        el.textContent = '';
        erpPdvConfirmTimer = null;
    }, 700);
}

let erpPdvAudioCtx = null;

function playPdvBeep() {
    const pdvRoot = document.querySelector('.erp-pdv');

    if (pdvRoot?.dataset.somAtivo !== '1') {
        return;
    }

    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;

        if (! AudioCtx) {
            return;
        }

        if (! erpPdvAudioCtx) {
            erpPdvAudioCtx = new AudioCtx();
        }

        if (erpPdvAudioCtx.state === 'suspended') {
            erpPdvAudioCtx.resume();
        }

        const ctx = erpPdvAudioCtx;
        const oscillator = ctx.createOscillator();
        const gain = ctx.createGain();

        oscillator.type = 'square';
        oscillator.frequency.setValueAtTime(880, ctx.currentTime);

        gain.gain.setValueAtTime(0.0001, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.25, ctx.currentTime + 0.01);
        gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.16);

        oscillator.connect(gain);
        gain.connect(ctx.destination);

        oscillator.start(ctx.currentTime);
        oscillator.stop(ctx.currentTime + 0.18);
    } catch (error) {
        // Ãudio indisponÃ­vel/bloqueado pelo navegador â€” ignora silenciosamente.
    }
}

function playPdvErrorBeep() {
    const pdvRoot = document.querySelector('.erp-pdv');

    if (pdvRoot?.dataset.somAtivo !== '1') {
        return;
    }

    try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;

        if (! AudioCtx) {
            return;
        }

        if (! erpPdvAudioCtx) {
            erpPdvAudioCtx = new AudioCtx();
        }

        if (erpPdvAudioCtx.state === 'suspended') {
            erpPdvAudioCtx.resume();
        }

        const ctx = erpPdvAudioCtx;
        const gain = ctx.createGain();
        gain.gain.setValueAtTime(0.0001, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.32, ctx.currentTime + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.55);
        gain.connect(ctx.destination);

        // Tom grave/buzzer com duas descidas â€” distinto do bip de sucesso.
        const oscillator = ctx.createOscillator();
        oscillator.type = 'sawtooth';
        oscillator.frequency.setValueAtTime(320, ctx.currentTime);
        oscillator.frequency.setValueAtTime(220, ctx.currentTime + 0.18);
        oscillator.frequency.setValueAtTime(160, ctx.currentTime + 0.36);
        oscillator.connect(gain);

        oscillator.start(ctx.currentTime);
        oscillator.stop(ctx.currentTime + 0.55);
    } catch (error) {
        // Ãudio indisponÃ­vel/bloqueado pelo navegador â€” ignora silenciosamente.
    }
}

function focusPdvLaunchField(field) {
    // Evita o trap do CÃ³digo roubar o foco no passo Qtde/PreÃ§o.
    window.__erpPdvForceSearchFocusUntil = 0;

    const id = field === 'preco' ? 'erp-pdv-launch-preco' : 'erp-pdv-launch-qtd';

    const doFocus = (input) => {
        // Blade @readonly + erp-no-browser-hints colocam readonly.
        input.removeAttribute('readonly');

        // Enter local na Qtde já focou o Preço: select() apagaria o que o operador digitou.
        if (field === 'preco' && document.activeElement === input) {
            return;
        }

        try {
            input.focus({ preventScroll: true });
        } catch (_) {
            input.focus();
        }

        input.select?.();

        if (window.ErpMasks?.refresh) {
            window.ErpMasks.refresh(input.closest('.erp-pdv') ?? document);
        }
    };

    // Tenta focar imediatamente via rAF (campo jÃ¡ pode estar no DOM apÃ³s render).
    const tryRaf = (maxFrames = 20) => {
        const input = document.getElementById(id);

        if (input && ! input.disabled) {
            doFocus(input);

            return;
        }

        if (maxFrames > 0) {
            window.requestAnimationFrame(() => tryRaf(maxFrames - 1));
        }
    };

    // Primeiro rAF: pega logo apÃ³s o prÃ³ximo paint do Livewire.
    window.requestAnimationFrame(() => tryRaf(20));
}

function scrollPdvSearchSelectionIntoView() {
    window.requestAnimationFrame(() => {
        document.querySelector('.erp-pdv__grid--consulta .erp-pdv__grid-row--selected')?.scrollIntoView({
            block: 'nearest',
        });
    });
}

/**
 * Highlight + descricao + foto no cliente (setas sem round-trip Livewire).
 * @param {HTMLElement} row
 */
function applyPdvSearchSelectionVisual(row) {
    if (! row) {
        return;
    }

    document.querySelectorAll('.erp-pdv__grid--consulta .erp-pdv__grid-row--selected').forEach((el) => {
        el.classList.remove('erp-pdv__grid-row--selected');
    });
    row.classList.add('erp-pdv__grid-row--selected');

    const nameEl = document.getElementById('erp-pdv-product-name');
    const descricao = String(row.dataset.descricao ?? '').trim();

    if (nameEl && descricao) {
        nameEl.textContent = descricao;
        nameEl.classList.remove('erp-pdv__product-line--flash');
    }

    const photoBox = document.querySelector('[data-erp-pdv-product-photo]');
    const fotoUrl = String(row.dataset.fotoUrl ?? '').trim();

    if (photoBox) {
        let img = photoBox.querySelector('img.erp-pdv__product-photo-img');

        if (fotoUrl) {
            if (! img) {
                img = document.createElement('img');
                img.className = 'erp-pdv__product-photo-img';
                img.alt = 'Foto do produto';
                photoBox.appendChild(img);
            }

            if (img.getAttribute('src') !== fotoUrl) {
                img.setAttribute('src', fotoUrl);
            }
        } else if (img) {
            img.remove();
        }
    }

    row.scrollIntoView({ block: 'nearest' });
}

/**
 * @param {number} delta
 * @param {{ call: Function }|null} component
 */
function movePdvSearchSelectionLocal(delta, component) {
    const rows = Array.from(document.querySelectorAll('.erp-pdv__grid--consulta tbody tr.erp-pdv__grid-row'));

    if (rows.length === 0) {
        return;
    }

    const selected = document.querySelector('.erp-pdv__grid--consulta .erp-pdv__grid-row--selected');
    let current = selected ? rows.indexOf(selected) : -1;

    if (current < 0) {
        current = 0;
    }

    const next = Math.max(0, Math.min(rows.length - 1, current + delta));
    const row = rows[next];

    if (! row) {
        return;
    }

    applyPdvSearchSelectionVisual(row);

    const index = Number(row.dataset.index);
    const syncIndex = Number.isFinite(index) ? index : next;

    erpPdvSearchSelectionPendingIndex = syncIndex;
    schedulePdvSearchSelectionSync(component, syncIndex);
}

/**
 * @param {{ call: Function }|null} component
 * @param {number} index
 */
function schedulePdvSearchSelectionSync(component, index) {
    if (erpPdvSearchSelectionSyncTimer) {
        window.clearTimeout(erpPdvSearchSelectionSyncTimer);
        erpPdvSearchSelectionSyncTimer = null;
    }

    erpPdvSearchSelectionSyncTimer = window.setTimeout(() => {
        erpPdvSearchSelectionSyncTimer = null;
        void syncPdvSearchSelectionIndex(component, index);
    }, 120);
}

/**
 * @param {{ call: Function }|null} component
 * @param {number} index
 * @returns {Promise<void>}
 */
async function syncPdvSearchSelectionIndex(component, index) {
    if (! component || typeof component.call !== 'function') {
        return;
    }

    if (erpPdvSearchSelectionPendingIndex !== index) {
        return;
    }

    const sync = Promise.resolve(component.call('setSearchSelectionIndex', index))
        .catch((error) => {
            console.error('[PDV search selection sync]', index, error);
        })
        .finally(() => {
            if (erpPdvSearchSelectionPendingIndex === index) {
                erpPdvSearchSelectionPendingIndex = null;
            }

            if (erpPdvSearchSelectionSyncPromise === sync) {
                erpPdvSearchSelectionSyncPromise = null;
            }
        });

    erpPdvSearchSelectionSyncPromise = sync;
    await sync;
}

/**
 * Garante que o Livewire tem o indice antes de Enter / lancamento.
 * @param {{ call: Function }|null} component
 * @returns {Promise<void>}
 */
async function flushPdvSearchSelectionSync(component) {
    if (erpPdvSearchSelectionSyncTimer) {
        window.clearTimeout(erpPdvSearchSelectionSyncTimer);
        erpPdvSearchSelectionSyncTimer = null;
    }

    const pending = erpPdvSearchSelectionPendingIndex;

    if (pending !== null && pending !== undefined) {
        await syncPdvSearchSelectionIndex(component, pending);
    } else if (erpPdvSearchSelectionSyncPromise) {
        await erpPdvSearchSelectionSyncPromise;
    }
}

function scrollPdvCupomSelectionIntoView() {
    window.requestAnimationFrame(() => {
        document.querySelector('.erp-pdv__grid--cupom .erp-pdv__grid-row--selected')?.scrollIntoView({
            block: 'nearest',
        });
    });
}

/** @type {number|null} */
let erpPdvBarrasFitRaf = null;
/** @type {HTMLCanvasElement|null} */
let erpPdvBarrasMeasureCanvas = null;

/**
 * Largura da coluna Cód. Barras conforme o maior código na grade (fonte do terminal).
 * DESCRIÇÃO (width:auto) absorve o restante; demais colunas ficam fixas.
 */
function scheduleFitPdvBarrasColumn() {
    if (erpPdvBarrasFitRaf !== null) {
        return;
    }

    erpPdvBarrasFitRaf = window.requestAnimationFrame(() => {
        erpPdvBarrasFitRaf = null;
        fitPdvBarrasColumn();
    });
}

function fitPdvBarrasColumn() {
    const table = document.querySelector('.erp-pdv__grid--cupom');

    if (! table?.querySelector('col.erp-pdv__col-barras')) {
        return;
    }

    const rootFs = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
    const minPx = rootFs * 8.5;
    const cells = table.querySelectorAll('td.erp-pdv__grid-col-barras');
    const th = table.querySelector('thead th:nth-child(4)');
    const sample = cells[0] || th || table.querySelector('tbody td') || table;
    const cellStyle = getComputedStyle(sample);

    if (! erpPdvBarrasMeasureCanvas) {
        erpPdvBarrasMeasureCanvas = document.createElement('canvas');
    }

    const ctx = erpPdvBarrasMeasureCanvas.getContext('2d');

    if (! ctx) {
        return;
    }

    ctx.font = cellStyle.font || [
        cellStyle.fontStyle,
        cellStyle.fontVariant,
        cellStyle.fontWeight,
        cellStyle.fontSize,
        cellStyle.fontFamily,
    ].filter(Boolean).join(' ');

    let maxText = 0;

    cells.forEach((td) => {
        const text = (td.textContent || '').trim();

        if (text === '' || text === '—') {
            return;
        }

        maxText = Math.max(maxText, ctx.measureText(text).width);
    });

    if (th) {
        const thStyle = getComputedStyle(th);
        ctx.font = thStyle.font || [
            thStyle.fontStyle,
            thStyle.fontVariant,
            thStyle.fontWeight,
            thStyle.fontSize,
            thStyle.fontFamily,
        ].filter(Boolean).join(' ');
        const headerLabel = (th.textContent || 'Cód. Barras').trim().toLocaleUpperCase('pt-BR');
        maxText = Math.max(maxText, ctx.measureText(headerLabel).width);
    }

    const padX = (parseFloat(cellStyle.paddingLeft) || 0)
        + (parseFloat(cellStyle.paddingRight) || 0)
        + 2;
    const widthPx = Math.ceil(Math.max(maxText + padX, minPx));

    table.style.setProperty('--erp-pdv-col-barras', `${widthPx}px`);
}

function scrollPdvUltimoLancadoIntoView() {
    window.requestAnimationFrame(() => {
        const row = document.querySelector('.erp-pdv__grid--cupom .erp-pdv__grid-row--ultimo')
            || document.querySelector('.erp-pdv__grid--cupom .erp-pdv__grid-row--selected');
        row?.scrollIntoView({ block: 'nearest' });
    });
}

function scrollPdvFinalizarSelectionIntoView() {
    window.requestAnimationFrame(() => {
        document.querySelector('.erp-pdv-finalizar__grid .erp-pdv__grid-row--selected')?.scrollIntoView({
            block: 'nearest',
        });
    });
}

function scrollPdvFinalizarClienteIntoView() {
    window.requestAnimationFrame(() => {
        document.querySelector('.erp-pdv-finalizar__cliente-grid .erp-pdv__grid-row--selected')?.scrollIntoView({
            block: 'nearest',
        });
    });
}

function focusPdvFinalizarCliente() {
    window.setTimeout(() => {
        const input = document.getElementById('erp-pdv-finalizar-cliente');

        input?.focus();
        input?.select?.();
        erpPdvFinalizarClienteTyping = true;
    }, 50);
}

function focusPdvFinalizarPagamento(index, valor = null) {
    const sessao = pdvFinalizarSessaoAtual();
    const applyFocus = () => {
        // Agendado num F7 que já não está em tela: não pinta nem sincroniza valor no F7 atual.
        if (sessao !== null && pdvFinalizarSessaoAtual() !== sessao) {
            return;
        }

        const input = document.getElementById(`erp-pdv-finalizar-valor-${index}`);

        if (! input) {
            return;
        }

        // Digitado após a tecla do atalho: não repinta nem seleciona (troco/parcial do operador).
        // Janela da forma (TEF, canhoto, parcelas, PIX) segue com o valor do servidor.
        if (window.erpPdvDigitadoDuranteAtalho?.(index) && ! isPdvFinalizarNestedOverlayOpen()) {
            window.erpPdvMarkPayManual?.(index);

            return;
        }

        if (valor !== null && valor !== undefined && valor !== '') {
            input.value = valor;
            delete input.dataset.erpMaskSynced;
            // Preenchimento automático (atalho): não é digitação manual.
            if (typeof window.erpPdvMarkPayAuto === 'function') {
                window.erpPdvMarkPayAuto(index);
            } else {
                delete input.dataset.erpPdvPayManual;
                input.dataset.erpPdvPayAuto = '1';
            }
            window.ErpMasks?.apply(input, { sync: false });
            if (window.ErpMasks?.syncLivewire) {
                delete input.dataset.erpMaskSynced;
                window.ErpMasks.syncLivewire(input, input.value, false);
            }
        }

        input.focus();
        input.select?.();
    };

    window.requestAnimationFrame(() => {
        window.requestAnimationFrame(applyFocus);
    });
}

function focusPdvModalField() {
    const abertura = document.getElementById('erp-pdv-abertura-valor');
    const senha = document.getElementById('erp-pdv-abertura-senha');

    if (abertura) {
        const modal = abertura.closest('.erp-pdv-caixa-modal')
            ?? abertura.closest('.erp-pdv-modal')
            ?? document;

        // Garante mÃ¡scara de dinheiro no modal recÃ©m-aberto (Livewire morph).
        delete abertura.dataset.erpMaskBound;
        window.ErpMasks?.refresh(modal);

        abertura.value = '0,00';
        abertura.setAttribute('autocomplete', 'off');
        abertura.setAttribute('title', '');
        abertura.removeAttribute('list');

        window.ErpMasks?.apply(abertura, { sync: false });

        const selectAll = () => {
            try {
                abertura.focus({ preventScroll: true });
            } catch (_) {
                abertura.focus();
            }
            // SeleÃ§Ã£o total (azul) para digitar por cima.
            abertura.select();
            if (typeof abertura.setSelectionRange === 'function') {
                abertura.setSelectionRange(0, abertura.value.length);
            }
        };

        if (abertura.dataset.erpAberturaSelectBound !== '1') {
            abertura.dataset.erpAberturaSelectBound = '1';
            abertura.addEventListener('focus', () => {
                window.requestAnimationFrame(selectAll);
            });
            // Evita o Chrome â€œdesselecionarâ€ no clique.
            abertura.addEventListener('mouseup', (event) => {
                if (abertura.selectionStart === abertura.selectionEnd) {
                    event.preventDefault();
                    selectAll();
                }
            });
        }

        // Com troca de usuÃ¡rio: foco na senha; senÃ£o no valor de abertura.
        if (senha) {
            window.requestAnimationFrame(() => {
                try {
                    senha.focus({ preventScroll: true });
                } catch (_) {
                    senha.focus();
                }
            });
            window.setTimeout(() => senha.focus(), 40);
            return;
        }

        window.requestAnimationFrame(() => {
            selectAll();
            window.setTimeout(selectAll, 40);
            window.setTimeout(selectAll, 120);
        });

        return;
    }

    if (document.getElementById('erp-pdv-finalizar-title')) {
        focusPdvFinalizarPagamento(0);

        return;
    }

    const sangria = document.querySelector('.erp-pdv-form__input');
    const caixaDialog = document.querySelector('.erp-pdv-caixa-dialog');

    if (sangria) {
        sangria.focus();
        sangria.select?.();

        return;
    }

    if (caixaDialog) {
        caixaDialog.querySelector('button')?.focus();
    }
}

if (window.Livewire) {
    bindErpPdvLivewireEvents();
}

window.ErpPdvPrint = {
    openCupom(payload) {
        if (window.ErpPrint?.openCupom) {
            window.ErpPrint.openCupom(payload);
            return;
        }

        const url = payload?.url;
        const copias = payload?.copias ?? 1;

        if (! url) {
            return;
        }

        this.printUrl(url);

        if (copias > 1) {
            window.setTimeout(() => {
                this.printUrl(String(url).replace(/([?&])auto=1\b/, '$1auto=0').replace(/([?&])auto=0\b/, '$1auto=1'));
            }, 800);
        }
    },

    /**
     * Imprime relatÃ³rio em iframe oculto (sem abrir aba no navegador).
     * @param {string} url
     */
    printUrl(url) {
        if (! url) {
            return;
        }

        let printUrl = String(url);

        try {
            const parsed = new URL(printUrl, window.location.origin);
            parsed.searchParams.set('auto', '1');
            printUrl = parsed.toString();
        } catch (_) {
            printUrl = printUrl.includes('auto=')
                ? printUrl.replace(/([?&])auto=\d/, '$1auto=1')
                : `${printUrl}${printUrl.includes('?') ? '&' : '?'}auto=1`;
        }

        document.getElementById('erp-pdv-print-frame')?.remove();

        const iframe = document.createElement('iframe');
        iframe.id = 'erp-pdv-print-frame';
        iframe.src = printUrl;
        iframe.title = 'ImpressÃ£o PDV';
        iframe.setAttribute('aria-hidden', 'true');
        iframe.style.cssText = [
            'position:fixed',
            'width:0',
            'height:0',
            'border:0',
            'opacity:0',
            'pointer-events:none',
            'left:-9999px',
            'top:-9999px',
        ].join(';');

        let cleanedUp = false;

        const cleanup = () => {
            if (cleanedUp) {
                return;
            }

            cleanedUp = true;
            window.removeEventListener('message', onMessage);
            iframe.remove();
        };

        const onMessage = (event) => {
            if (event.source !== iframe.contentWindow) {
                return;
            }

            if (event.data?.type === 'erp-pdv-carne-print-done') {
                cleanup();
            }
        };

        window.addEventListener('message', onMessage);

        iframe.addEventListener('load', () => {
            // O relatÃ³rio com ?auto=1 dispara window.print() sozinho.
            // SÃ³ limpamos o iframe apÃ³s afterprint (postMessage) ou timeout.
            window.setTimeout(cleanup, 120000);
        }, { once: true });

        document.body.appendChild(iframe);
    },
};

initErpPdv();

/**
 * Descanso de tela:
 * - Header: letreiro (marquee) se configurado
 * - Painel da foto: carrossel de promoÃ§Ãµes (7s) se houver itens mostrar_pdv
 * Regra: apÃ³s 30s SEM atividade e SEM venda em andamento (cupom vazio).
 */
(function initPdvScreensaver() {
    const IDLE_MS = 30000;
    const PROMO_ROTATE_MS = 7000;
    let idleTimer = null;
    let promoTimer = null;
    let idle = false;
    let promoIndex = 0;

    const getHeader = () => document.querySelector('.erp-pdv__header');
    const getSidePanel = () => document.querySelector('.erp-pdv__side-panel');
    const getPdv = () => document.querySelector('.erp-pdv');
    const getPromoRoot = () => document.querySelector('[data-erp-pdv-promo]');

    function vendaEmAndamento() {
        const header = getHeader();
        const side = getSidePanel();

        return header?.dataset.vendaAndamento === '1' || side?.dataset.vendaAndamento === '1';
    }

    function hasMarquee(header) {
        return header?.dataset.marquee === '1' && header.querySelectorAll('.erp-pdv__marquee-text').length > 0;
    }

    function hasPromo() {
        const side = getSidePanel();
        const root = getPromoRoot();

        return side?.dataset.promo === '1' && !! root && root.querySelectorAll('.erp-pdv__promo-slide').length > 0;
    }

    function caixaAberto() {
        const pdv = getPdv();

        return ! pdv || pdv.dataset.caixaAberto === '1';
    }

    function canIdle() {
        return caixaAberto() && ! vendaEmAndamento();
    }

    function stopPromoRotate() {
        if (promoTimer) {
            window.clearInterval(promoTimer);
            promoTimer = null;
        }
    }

    function showPromoSlide(index) {
        const root = getPromoRoot();
        const slides = root?.querySelectorAll('.erp-pdv__promo-slide');

        if (! slides?.length) {
            return;
        }

        promoIndex = ((index % slides.length) + slides.length) % slides.length;
        slides.forEach((slide, i) => {
            slide.classList.toggle('is-active', i === promoIndex);
        });
    }

    function startPromoRotate() {
        stopPromoRotate();
        const root = getPromoRoot();
        const slides = root?.querySelectorAll('.erp-pdv__promo-slide');

        if (! slides?.length) {
            return;
        }

        if (slides.length <= 1) {
            showPromoSlide(0);

            return;
        }

        showPromoSlide(promoIndex);
        promoTimer = window.setInterval(() => {
            showPromoSlide(promoIndex + 1);
        }, PROMO_ROTATE_MS);
    }

    function syncMarqueeFontSize() {
        const header = getHeader();

        if (! header || ! hasMarquee(header)) {
            return;
        }

        const title = header.querySelector('.erp-pdv__title:not(.erp-pdv__marquee-text)');
        const marquees = header.querySelectorAll('.erp-pdv__marquee-text');

        if (! title || marquees.length === 0) {
            return;
        }

        const wasHidden = getComputedStyle(title).display === 'none';
        let size = '';
        let lineHeight = '';
        let fontWeight = '';

        if (wasHidden) {
            const prev = {
                display: title.style.display,
                visibility: title.style.visibility,
                position: title.style.position,
                left: title.style.left,
            };
            title.style.display = 'block';
            title.style.visibility = 'hidden';
            title.style.position = 'absolute';
            title.style.left = '-9999px';
            const cs = getComputedStyle(title);
            size = cs.fontSize;
            lineHeight = cs.lineHeight;
            fontWeight = cs.fontWeight;
            title.style.display = prev.display;
            title.style.visibility = prev.visibility;
            title.style.position = prev.position;
            title.style.left = prev.left;
        } else {
            const cs = getComputedStyle(title);
            size = cs.fontSize;
            lineHeight = cs.lineHeight;
            fontWeight = cs.fontWeight;
        }

        if (! size) {
            return;
        }

        header.style.setProperty('--erp-pdv-banner-font-size', size);
        marquees.forEach((el) => {
            el.style.fontSize = size;
            el.style.lineHeight = lineHeight || '1.15';
            el.style.fontWeight = fontWeight || '800';
        });
    }

    function apply() {
        const header = getHeader();
        const side = getSidePanel();
        const idleOk = idle && canIdle();

        if (header) {
            if (idleOk && hasMarquee(header)) {
                syncMarqueeFontSize();
                header.classList.add('is-screensaver');
            } else {
                header.classList.remove('is-screensaver', 'is-promo', 'is-marquee');
            }
        }

        if (side) {
            if (idleOk && hasPromo()) {
                side.classList.add('is-promo-idle');
                startPromoRotate();
            } else {
                side.classList.remove('is-promo-idle');
                stopPromoRotate();
            }
        } else {
            stopPromoRotate();
        }
    }

    function goIdle() {
        idle = true;
        apply();
    }

    function resetIdle() {
        idle = false;
        apply();

        if (idleTimer) {
            window.clearTimeout(idleTimer);
        }

        idleTimer = window.setTimeout(goIdle, IDLE_MS);
    }

    ['mousemove', 'mousedown', 'keydown', 'wheel', 'touchstart', 'click'].forEach((evt) => {
        document.addEventListener(evt, resetIdle, { passive: true });
    });

    document.addEventListener('livewire:init', () => {
        resetIdle();

        try {
            if (window.Livewire && typeof window.Livewire.hook === 'function') {
                window.Livewire.hook('morph.updated', apply);
            }
        } catch (e) {
            // Hook indisponÃ­vel: o timer de inatividade ainda funciona.
        }
    });

    document.addEventListener('DOMContentLoaded', resetIdle);
    resetIdle();
})();

// Stepper "Dividir a conta" vive em public/js/erp-dividir-conta.js (shell).
// MantÃ©m alias se o PDV carregar sem o shell ter definido (dev/testes isolados).
if (typeof window.erpDividirContaStepper !== 'function') {
    console.warn('[erp-pdv] erpDividirContaStepper ausente â€” carregue js/erp-dividir-conta.js');
}