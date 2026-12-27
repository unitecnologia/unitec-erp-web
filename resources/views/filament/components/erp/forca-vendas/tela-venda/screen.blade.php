@php
    $etapa = $this->etapa;
    $finOpen = $etapa === 'finalizacao';
@endphp

<div
    class="erp-fv-tv-root"
    data-fv-dirty="{{ count($this->itens) > 0 ? '1' : '0' }}"
    data-fv-pedido="{{ (int) ($this->pedidoId ?? 0) }}"
    data-fv-focus-boot="{{ $this->fvVendaGeracao }}:{{ $this->operacaoUuid }}"
    x-data
    x-init="$nextTick(() => {
        if (@js($finOpen) || @js($this->descontoModalOpen) || @js($this->excluirItemModalOpen) || @js($this->fvImportarOrcamentoOpen) || @js($this->boletoContaPickOpen) || @js($this->margemModalOpen) || @js($this->observacaoPedidoModalOpen) || @js($this->observacaoClienteModalOpen) || @js($this->tabPrecoItemModalOpen) || @js($this->fvImprimirPosVendaOpen)) return;
        const boot = $el.getAttribute('data-fv-focus-boot') || '';
        // Mesma venda (remorph/modal): não roubar o foco. Nova venda/SPA: boot muda e foca de novo.
        if (boot && window.__erpFvTvFocusBoot === boot) return;
        if (@js(count($this->itens) > 0)) {
            window.__erpFvTvFocusBoot = boot;
            return;
        }
        let n = 0;
        const printOpen = () => {
            const m = document.querySelector('[data-erp-fv-imprimir-pos-venda]');
            return !!(m && m.getAttribute('aria-hidden') === 'false');
        };
        const go = () => {
            if (printOpen()) {
                window.__erpFvTvFocusBoot = boot;
                window.erpFvImprimirPosVendaFocusDefault?.();
                return;
            }
            const el = document.getElementById('fv-tv-barcode') || $refs.barcode;
            if (!el) return;
            if (document.activeElement === el) {
                window.__erpFvTvFocusBoot = boot;
                return;
            }
            el.removeAttribute('readonly');
            el.focus();
            el.select?.();
            // Poucos frames: Livewire hydrate tira foco de input wire:ignore.
            if (++n < 6) requestAnimationFrame(go);
            else window.__erpFvTvFocusBoot = boot;
        };
        go();
    })"
    x-on:keydown.window.capture="
        const finOpen = $wire.etapa === 'finalizacao';
        const descontoOpen = !!$wire.descontoModalOpen;
        // Preferir o DOM: após fechar o modal, o $wire pode atrasar e engolir o Enter na Qtde.
        const tabPrecoOpen = !!document.getElementById('erp-fv-tab-preco-panel');
        const excluirOpen = !!$wire.excluirItemModalOpen;
        const importarOpen = !!$wire.fvImportarOrcamentoOpen;
        const listarVendasOpen = !!$wire.fvListarVendasOpen;
        const listarCopiarConfirmOpen = !!$wire.fvListarCopiarConfirmOpen;
        const listarImprimirOverlayOpen = !!$wire.fvListarImprimirOverlayOpen;
        const margemOpen = !!$wire.margemModalOpen;
        const canhotoOpen = !!$wire.finalizarCartaoCanhotoAberta;
        const boletoPickOpen = !!$wire.boletoContaPickOpen;
        const boletoSucessoOpen = !!(typeof $wire.boletoSucessoDetalhe === 'string' && $wire.boletoSucessoDetalhe);
        const obsPedidoOpen = !!$wire.observacaoPedidoModalOpen;
        const obsClienteOpen = !!$wire.observacaoClienteModalOpen;
        const sairConfirmOpen = !!$wire.fvSairConfirmOpen;
        const imprimirPosVendaOpen = !!$wire.fvImprimirPosVendaOpen;
        const produtoCadastroOpen = !!$wire.overlayProductOpen;
        const pessoaCadastroOpen = !!$wire.overlayPersonOpen;
        const tecla = ($event.key || '');

        // F5: sempre bloqueado nesta tela (sem recarregar, sair ou mensagem).
        if (tecla === 'F5') {
            $event.preventDefault();
            return;
        }

        if (produtoCadastroOpen || pessoaCadastroOpen) {
            // Overlay do cadastro (iframe): isola atalhos da TV; Esc fecha.
            if ($event.key === 'Escape') {
                $event.preventDefault();
                $event.stopPropagation();
                if (produtoCadastroOpen) {
                    $wire.closeProductOverlay();
                } else {
                    $wire.closePersonOverlay();
                }
            } else if (/^F\d{1,2}$/.test(tecla)) {
                $event.preventDefault();
            }
            return;
        }

        if (imprimirPosVendaOpen) {
            // Modal de impressão: isola teclado da TV (atalhos F* / Enter de venda não disparam).
            $event.preventDefault();
            $event.stopPropagation();
            if ($wire.fvImprimirPosVendaProcessando) { return; }

            if ($event.key === 'Escape') {
                window.erpFvImprimirPosVendaActivateNao?.();
                return;
            }
            if ($event.key === 'Enter') {
                window.erpFvImprimirPosVendaActivateFocused?.();
                return;
            }
            if ($event.key === 'Tab' || $event.key === 'ArrowLeft' || $event.key === 'ArrowRight') {
                window.erpFvImprimirPosVendaCycle?.(
                    $event.key === 'Tab' ? ($event.shiftKey ? -1 : 1) : ($event.key === 'ArrowLeft' ? -1 : 1)
                );
                return;
            }
            return;
        }

        if (sairConfirmOpen) {
            if ($event.key === 'Enter') {
                $event.preventDefault();
                if ($wire.gravando) { return; }
                window.erpFvTvBeginAuthorizedLeave?.();
                if (window.__erpFvTvEditing) {
                    const v = window.erpFvTvBarValues?.() || {};
                    $wire.confirmSairSalvarPendente(v.qtd ?? null, v.preco ?? null);
                } else {
                    $wire.confirmSairSalvarPendente();
                }
                return;
            }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.dismissSairConfirm(); return; }
            return;
        }

        if (obsPedidoOpen || obsClienteOpen) {
            if ($event.key === 'Escape') {
                $event.preventDefault();
                if (obsPedidoOpen) {
                    const el = document.getElementById('erp-fv-obs-pedido');
                    $wire.fecharObservacaoPedido(el ? el.value : null);
                } else {
                    $wire.fecharObservacaoCliente();
                }
            }
            return;
        }

        // Ctrl+D: sempre bloquear favorito do Chrome (mesmo com foco em input).
        if ($event.ctrlKey && (tecla === 'd' || tecla === 'D')) {
            $event.preventDefault();
            $event.stopPropagation();
            if (!finOpen && !descontoOpen && !excluirOpen && !importarOpen && !listarVendasOpen && !margemOpen && !boletoPickOpen && !boletoSucessoOpen) {
                $wire.abrirModalDescontoItem();
            }
            return;
        }

        if (boletoPickOpen) {
            if ($event.key === 'Enter') { $event.preventDefault(); $wire.confirmarGerarBoletoComConta(); return; }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.closeBoletoContaPickModal(); return; }
            return;
        }
        if (boletoSucessoOpen) {
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.acknowledgeBoletoSucessoOverlay(); }
            return;
        }

        if (margemOpen) {
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.fecharMargemVenda(); }
            return;
        }
        if (tabPrecoOpen) {
            if ($event.key === 'ArrowDown' || $event.key === 'ArrowUp') {
                $event.preventDefault();
                window.erpFvMoveTabPrecoSelection?.($event.key === 'ArrowDown' ? 1 : -1);
                return;
            }
            if ($event.key === 'Enter') {
                $event.preventDefault();
                window.erpFvConfirmTabPreco?.($wire);
                return;
            }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.cancelTabPrecoItem(); return; }
            return;
        }
        if (excluirOpen) {
            if ($event.key === 'Enter') { $event.preventDefault(); $wire.confirmarExcluirItem(); return; }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.cancelarExcluirItem(); return; }
            return;
        }
        if (importarOpen) {
            if ($event.key === 'ArrowDown') { $event.preventDefault(); $wire.moveFvImportarOrcamentoSelection(1); return; }
            if ($event.key === 'ArrowUp') { $event.preventDefault(); $wire.moveFvImportarOrcamentoSelection(-1); return; }
            if ($event.key === 'Enter') { $event.preventDefault(); $wire.confirmarImportarOrcamento(); return; }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.fecharImportarOrcamento(); return; }
            return;
        }

        if (listarImprimirOverlayOpen) {
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.fecharFvListarImprimirOverlay(); return; }
            return;
        }

        if (listarCopiarConfirmOpen) {
            if ($event.key === 'Enter') { $event.preventDefault(); $wire.confirmarCopiarProdutosFvListarVenda(); return; }
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.cancelarCopiarProdutosFvListarVenda(); return; }
            return;
        }

        if (listarVendasOpen) {
            if ($event.key === 'Escape') { $event.preventDefault(); $wire.fecharListarVendas(); return; }
            return;
        }

        const target = $event.target;
        const inField = target.closest?.('input, textarea, select, button.erp-fv-tv__combo-btn');
        const inClienteFin = target?.id === 'erp-fv-fin-cliente';
        const inCpfNotaFin = target?.id === 'erp-fv-finalizar-cpf';
        const inInfosFin = target?.id === 'erp-fv-finalizar-informacoes';
        const inAjusteFin = !!target.closest?.('.erp-fv-fin__ajuste');
        const inDividirFin = !!target.closest?.('[data-erp-dividir-conta]');
        const inNotaFooterFin = inCpfNotaFin || inInfosFin;

        // Finalização: atalhos do meio (letra/F) preenchem o restante; setas só navegam.
        if (finOpen) {
            // F5 nunca recarrega/descarta nesta tela.
            if ($event.key === 'F5') {
                $event.preventDefault();
                return;
            }

            const parcelasOpen = !!$wire.fvTabelaPrazoConsulta;
            const tabelasPrazoOpen = !!$wire.fvTabelasPrazoListaAberta;
            const transporteOpen = !!$wire.fvTransporteModalOpen;
            const cadastroConfirmOpen = !!document.getElementById('erp-fv-fin-cadastro-title');

            if (cadastroConfirmOpen) {
                if ($event.key === 'Enter') {
                    $event.preventDefault();
                    $event.stopPropagation();
                    if (document.activeElement?.id === 'erp-fv-fin-cadastro-nao') {
                        $wire.cancelarCadastrarClienteFinalizar();
                    } else {
                        $wire.confirmarCadastrarClienteFinalizar();
                    }
                    return;
                }
                if ($event.key === 'Escape') {
                    $event.preventDefault();
                    $event.stopPropagation();
                    $wire.cancelarCadastrarClienteFinalizar();
                    return;
                }
                if ($event.key === 'ArrowLeft' || $event.key === 'ArrowRight') {
                    $event.preventDefault();
                    const sim = document.getElementById('erp-fv-fin-cadastro-sim');
                    const nao = document.getElementById('erp-fv-fin-cadastro-nao');
                    (document.activeElement === nao ? sim : nao)?.focus();
                    return;
                }
                if (String($event.key || '').toLowerCase() === 's' && !$event.ctrlKey && !$event.altKey && !$event.metaKey) {
                    $event.preventDefault();
                    $wire.confirmarCadastrarClienteFinalizar();
                    return;
                }
                if (String($event.key || '').toLowerCase() === 'n' && !$event.ctrlKey && !$event.altKey && !$event.metaKey) {
                    $event.preventDefault();
                    $wire.cancelarCadastrarClienteFinalizar();
                    return;
                }
                $event.preventDefault();
                return;
            }

            if (transporteOpen) {
                if ($event.key === 'Escape') { $event.preventDefault(); $wire.fecharFvTransporteModal(); return; }
                if ($event.key === 'Enter' && !$event.target?.closest?.('textarea, select')) {
                    // Enter nos campos de busca já tem wire:keydown; não forçar confirmar.
                }
                return;
            }

            if (canhotoOpen) {
                if ($event.key === 'Escape') { $event.preventDefault(); $wire.cancelFinalizarCartaoCanhoto(); return; }
                // À vista: sem etapa de parcelas — F2 não gera.
                if ($event.key === 'F2') {
                    $event.preventDefault();
                    if (! $wire.fvCanhotoOcultarParcelas) {
                        $wire.gerarParcelasCartaoCanhoto();
                    }
                    return;
                }
                if ($event.key === 'F7') { $event.preventDefault(); $wire.concluirCartaoCanhoto(); return; }
                return;
            }

            if (parcelasOpen) {
                if (tabelasPrazoOpen) {
                    if ($event.key === 'ArrowDown' || $event.key === 'ArrowUp') {
                        $event.preventDefault();
                        $wire.moveFvTabelaPredefinidaSelection($event.key === 'ArrowDown' ? 1 : -1);
                        return;
                    }
                    if ($event.key === 'Enter') { $event.preventDefault(); $wire.aplicarFvTabelaPrazoPredefinida(); return; }
                    if ($event.key === 'Escape' || $event.key === 'F4') { $event.preventDefault(); $wire.fecharFvTabelasPrazoPredefinidas(); return; }
                    return;
                }
                if ($event.key === 'F2') { $event.preventDefault(); $wire.gerarFvParcelasCrediario(); return; }
                if ($event.key === 'F8') { $event.preventDefault(); $wire.abrirFvTabelasPrazoPredefinidas(); return; }
                if ($event.key === 'F3') { $event.preventDefault(); $wire.excluirFvParcelaCrediario(); return; }
                if ($event.key === 'F4' || $event.key === 'Escape') { $event.preventDefault(); $wire.cancelarFvTabelaPrazoConsulta(); return; }
                if ($event.key === 'F7') { $event.preventDefault(); $wire.concluirFvParcelasCrediario(); return; }
                if ($event.key === 'Enter') {
                    const typing = document.activeElement?.id === 'erp-fv-parcelas-qtd'
                        || document.activeElement?.id === 'erp-fv-parcelas-intervalo';
                    $event.preventDefault();
                    if (typing) { $wire.gerarFvParcelasCrediario(); } else { $wire.concluirFvParcelasCrediario(); }
                    return;
                }
                if ($event.key === 'ArrowDown' || $event.key === 'ArrowUp') {
                    $event.preventDefault();
                    $wire.moveFvParcelaSelection($event.key === 'ArrowDown' ? 1 : -1);
                    return;
                }
                return;
            }

            if (window.__erpFvFinClosing) {
                if ($event.key === 'Escape') {
                    $event.preventDefault();
                }
                return;
            }

            if ($event.key === 'Escape') {
                $event.preventDefault();
                if (document.querySelector('#erp-fv-fin-cliente-sugestoes, .erp-fv-fin__suggest')) {
                    window.erpFvCloseFinClienteLookup?.();
                    window.erpFvFinClienteRestoreCommitted?.();
                    $wire.fecharSugestoesCliente();
                    return;
                }
                window.erpFvFecharFinalizacaoInstantaneo?.($wire);
                return;
            }
            // Sempre preferir o valor do servidor (evita cache stale após mudar F9/F10 na empresa).
            const atalhoConcluir = (@js($this->atalhoConcluirVenda()) || 'F10');
            window.__erpFvAtalhoConcluir = atalhoConcluir;
            if ($event.key === atalhoConcluir) {
                $event.preventDefault();
                if ($wire.gravando || window.__erpFvConcluirLock) { return; }
                window.erpFvConcluirComFlush?.($wire);
                return;
            }
            // F9 = Transportadora (atalho original), salvo quando F9 é o Concluir.
            if ($event.key === 'F9' && atalhoConcluir !== 'F9') {
                $event.preventDefault();
                $wire.abrirFvTransporteModal();
                return;
            }
            // Navegação entre meios: somente setas ↑↓ (F8 não navega nesta tela).
            // Letras/F dos meios: Alpine window.capture do modal (0 rede no fluxo comum).

            // F5 e Fx sem operação na finalização: bloquear (não recarregar / não descartar).
            if (/^F\d{1,2}$/.test(tecla)) {
                $event.preventDefault();
                return;
            }

            if (inClienteFin || inNotaFooterFin || inAjusteFin || inDividirFin) {
                return;
            }
            if ($event.key === 'ArrowDown' || $event.key === 'ArrowUp') {
                $event.preventDefault();
                // Só DOM — sem Livewire por tecla (evita corrida de respostas atrasadas).
                window.erpFvMovePagamentoSelection?.($event.key === 'ArrowDown' ? 1 : -1);
                return;
            }
            return;
        }

        if (inField) {
            if ($event.key === 'Escape') {
                $event.preventDefault();
                // Esc na barra: cancela edição (item volta à grade) se houver.
                if (window.__erpFvTvEditing) {
                    $wire.cancelarEdicaoItem();
                }
                return;
            }
            // Atalhos Fx também com foco em input (F2/F3/F4/F8…).
            if ($event.key === 'F2' || $event.key === 'F3' || $event.key === 'F4' || $event.key === 'F8') {
                $event.preventDefault();
            } else if (/^F\d{1,2}$/.test(tecla)) {
                // F5 e demais Fx sem operação nesta etapa: só bloqueia (sem mensagem).
                $event.preventDefault();
                return;
            } else {
                return;
            }
        }
        // Preferir DOM: $wire.descontoModalOpen pode atrasar após abrir/fechar.
        const descontoModal = document.querySelector('.erp-desconto-item-modal');
        if (descontoOpen || descontoModal) {
            if ($event.key === 'Escape') {
                $event.preventDefault();
                $event.stopPropagation();
                $wire.fecharModalDescontoItem();
                return;
            }
            if ($event.key === 'Enter') {
                $event.preventDefault();
                $event.stopPropagation();
                // Único caminho: Alpine do modal (evita Enter duplicado).
                window.erpDescontoItemModalAplicar?.();
            }
            return;
        }
        if ($event.key === 'F2') { $event.preventDefault(); $wire.abrirImportarOrcamento(); return; }
        if ($event.key === 'F3') {
            $event.preventDefault();
            if (window.__erpFvTvIncluding || window.__erpFvTvTabelaUpdating || $wire.tabelaProgressOpen || $wire.gravando) { return; }
            window.erpFvTvBeginAuthorizedLeave?.();
            if (window.__erpFvTvEditing) {
                const v = window.erpFvTvBarValues?.() || {};
                $wire.gravarPedidoPendente(false, v.qtd ?? null, v.preco ?? null);
            } else {
                $wire.gravarPedidoPendente();
            }
            return;
        }
        if ($event.key === 'F4') {
            $event.preventDefault();
            if (window.__erpFvTvIncluding || window.__erpFvTvTabelaUpdating || $wire.tabelaProgressOpen || $wire.gravando) { return; }
            if (window.__erpFvTvEditing) {
                const v = window.erpFvTvBarValues?.() || {};
                $wire.irParaFinalizacao(v.qtd ?? null, v.preco ?? null);
            } else {
                $wire.irParaFinalizacao();
            }
            return;
        }
        if ($event.key === 'F8') {
            $event.preventDefault();
            $wire.openProdutosCadastro();
            return;
        }
        // F5 e outras teclas de função sem operação prevista: bloquear silenciosamente.
        if (/^F\d{1,2}$/.test(tecla)) {
            $event.preventDefault();
            return;
        }
        if ($event.key === 'Escape') {
            $event.preventDefault();
            // Finalização: Escape cancela a finalização e volta à venda (não sai da tela).
            if (finOpen) {
                $wire.voltarParaVenda();
                return;
            }
            // Escape NÃO inicia saída. Só fecha sugestões abertas.
            if (document.getElementById('fv-tv-produto-sugestoes')) {
                window.erpFvCloseProdutoLookup?.();
                return;
            }
            if ($wire.clienteSugestoesOpen) {
                $wire.fecharSugestoesCliente();
            }
            return;
        }
    "
    x-on:fv-tela-venda-focus-cliente.window="
        $nextTick(() => {
            if ($wire.fvImprimirPosVendaOpen) {
                window.erpFvImprimirPosVendaFocusDefault?.();
                return;
            }
            const el = document.getElementById('fv-tv-cliente-busca');
            el?.focus();
            el?.select?.();
        })
    "
    x-on:fv-tela-venda-focus-barcode.window="
        $nextTick(() => {
            requestAnimationFrame(() => {
                // Modal de impressão aberto de verdade (sempre está no DOM com x-show).
                if ($wire.fvImprimirPosVendaOpen) {
                    window.erpFvImprimirPosVendaFocusDefault?.();
                    return;
                }
                const el = document.getElementById('fv-tv-barcode') || $refs.barcode;
                if (!el) return;
                el.value = $wire.codigoBarras ?? '';
                window.erpFvCloseProdutoLookup?.();
                el.removeAttribute('readonly');
                el.focus();
                el.select?.();
                const root = document.querySelector('.erp-fv-tv-root');
                const boot = root?.getAttribute('data-fv-focus-boot') || '';
                if (boot) window.__erpFvTvFocusBoot = boot;
            });
        })
    "
    x-on:fv-tela-venda-focus-qtd.window="
        $nextTick(() => {
            if ($wire.fvImprimirPosVendaOpen) {
                window.erpFvImprimirPosVendaFocusDefault?.();
                return;
            }
            const barcode = document.getElementById('fv-tv-barcode');
            if (barcode) {
                barcode.value = $wire.codigoBarras ?? barcode.value;
                window.erpFvCloseProdutoLookup?.();
            }
            // Enter rápido: se já avançou p/ Preço (ou inclusão pendente), não roubar o foco.
            if (window.erpFvTvShouldAcceptFocusQtd && !window.erpFvTvShouldAcceptFocusQtd()) {
                return;
            }
            const el = document.getElementById('fv-tv-qtd');
            el?.focus();
            el?.select?.();
        })
    "
    x-on:fv-tela-venda-focus-preco.window="
        $nextTick(() => {
            if ($wire.fvImprimirPosVendaOpen) {
                window.erpFvImprimirPosVendaFocusDefault?.();
                return;
            }
            const el = document.getElementById('fv-tv-preco');
            el?.focus();
            el?.select?.();
        })
    "
    x-on:fv-tela-venda-sync-barcode.window="
        $nextTick(() => {
            window.erpFvSyncBarcodeValue?.($event.detail?.value ?? $wire.codigoBarras ?? '');
        })
    "
    x-on:erp-fv-focus-sair-confirm.window="
        $nextTick(() => {
            document.getElementById('erp-fv-sair-confirm-sim')?.focus();
        })
    "
    x-on:erp-fv-focus-listar-vendas-busca.window="
        $nextTick(() => {
            const el = document.getElementById('erp-fv-listar-vendas-busca');
            el?.focus();
            el?.select?.();
        })
    "
    x-on:erp-fv-focus-listar-copiar-confirm.window="
        $nextTick(() => document.getElementById('erp-fv-listar-copiar-confirm')?.focus())
    "
    x-on:erp-fv-focus-imprimir-pos-venda.window="
        $nextTick(() => {
            requestAnimationFrame(() => {
                window.erpFvImprimirPosVendaFocusDefault?.();
            });
        })
    "
    x-on:erp-fv-scroll-cliente-sugestao.window="
        $nextTick(() => {
            const i = $event.detail.index ?? 0;
            document.getElementById('fv-tv-cliente-sug-' + i)?.scrollIntoView({ block: 'nearest' });
            document.getElementById('erp-fv-fin-cliente-sug-' + i)?.scrollIntoView({ block: 'nearest' });
        })
    "
    x-on:erp-fv-scroll-produto-sugestao.window="
        $nextTick(() => {
            const i = $event.detail.index ?? 0;
            document.getElementById('fv-tv-produto-sug-' + i)?.scrollIntoView({ block: 'nearest' });
        })
    "
    x-on:erp-fv-focus-vendedor.window="$nextTick(() => {
        const btn = document.getElementById('fv-tv-vendedor-btn');
        if (!btn) return;
        btn.focus();
        btn.click();
    })"
    x-on:erp-fv-focus-desconto-item.window="$nextTick(() => { const el = document.getElementById('erp-fv-desconto-pct'); el?.removeAttribute('readonly'); el?.focus(); el?.select?.(); })"
    x-on:erp-fv-focus-obs-pedido.window="$nextTick(() => { const el = document.getElementById('erp-fv-obs-pedido'); el?.focus(); })"
    x-on:erp-fv-focus-excluir-item-sim.window="$nextTick(() => document.getElementById('erp-fv-excluir-sim')?.focus())"
    x-on:erp-fv-focus-importar-orcamento.window="$nextTick(() => { const el = document.getElementById('erp-fv-importar-orc-numero'); el?.focus(); el?.select?.(); })"
    x-on:erp-fv-scroll-importar-orcamento.window="
        $nextTick(() => {
            const i = $event.detail.index ?? 0;
            document.getElementById('erp-fv-importar-orc-row-' + i)?.scrollIntoView({ block: 'nearest' });
        })
    "
    x-on:erp-fv-highlight-importar-orcamento.window="
        $nextTick(() => {
            const i = Number($event.detail.index ?? 0);
            const rows = document.querySelectorAll('.erp-fv-tv-importar__grid tbody tr.erp-pdv__grid-row');
            rows.forEach((row) => {
                const on = row.id === ('erp-fv-importar-orc-row-' + i);
                row.classList.toggle('erp-pdv__grid-row--selected', on);
                row.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            document.getElementById('erp-fv-importar-orc-row-' + i)?.scrollIntoView({ block: 'nearest' });
        })
    "
>
    <div
        class="erp-nfe erp-fv-tv"
        x-bind:class="{
            'is-dimmed': $wire.etapa === 'finalizacao'
                || !!$wire.fvImprimirPosVendaOpen
                || !!$wire.descontoModalOpen
                || !!$wire.excluirItemModalOpen
                || !!$wire.fvImportarOrcamentoOpen
                || !!$wire.margemModalOpen
                || !!$wire.boletoContaPickOpen
                || !!$wire.observacaoPedidoModalOpen
                || !!$wire.observacaoClienteModalOpen
                || !!$wire.tabPrecoItemModalOpen
                || !!$wire.fvSairConfirmOpen
                || !!$wire.overlayProductOpen
                || !!$wire.overlayPersonOpen
                || !!(typeof $wire.boletoSucessoDetalhe === 'string' && $wire.boletoSucessoDetalhe)
        }"
    >
        @include('filament.components.erp.forca-vendas.tela-venda.venda')
    </div>

    @unless ($this->boletoContaPickOpen || filled($this->boletoSucessoDetalhe) || $this->overlayProductOpen || $this->overlayPersonOpen)
        @include('filament.components.erp.forca-vendas.tela-venda.action-bar')
    @endunless

    @if ($finOpen)
        @include('filament.components.erp.forca-vendas.tela-venda.finalizacao')
    @endif

    @include('filament.components.erp.forca-vendas.tela-venda.desconto-item')
    @include('filament.components.erp.forca-vendas.tela-venda.excluir-item')
    @include('filament.components.erp.forca-vendas.tela-venda.tab-preco-item')
    @include('filament.components.erp.forca-vendas.tela-venda.importar-orcamento')
    @include('filament.components.erp.forca-vendas.tela-venda.listar-vendas')
    @include('filament.components.erp.forca-vendas.tela-venda.listar-vendas-imprimir-overlay')
    @include('filament.components.erp.forca-vendas.tela-venda.margem-venda')
    @include('filament.components.erp.forca-vendas.tela-venda.observacoes')
    @include('filament.components.erp.forca-vendas.tela-venda.sair-confirm-modal')
    @include('filament.components.erp.forca-vendas.tela-venda.imprimir-pos-venda-modal')
    @include('filament.components.erp.boleto-pos-documento')

    @if ($this->overlayProductOpen)
        <div
            class="erp-fv-tv-produto-overlay"
            wire:key="fv-tv-overlay-produto"
            x-init="$nextTick(() => window.erpFormOverlayFit?.($el))"
        >
            @include('filament.components.erp.form-overlay', [
                'title' => 'Cadastro de Produtos',
                'iframeUrl' => $this->productOverlayUrl,
                'closeAction' => 'closeProductOverlay',
            ])
        </div>
    @endif

    @if ($this->overlayPersonOpen)
        <div
            class="erp-fv-tv-produto-overlay erp-person-create-overlay"
            wire:key="fv-tv-overlay-pessoa"
            x-init="$nextTick(() => window.erpFormOverlayFit?.($el))"
        >
            @include('filament.components.erp.form-overlay', [
                'title' => 'Cadastro de Clientes',
                'iframeUrl' => $this->personOverlayUrl,
                'closeAction' => 'closePersonOverlay',
            ])
        </div>
    @endif

    <div
        wire:ignore
        x-data="{
            open: false,
            pct: 0,
            label: '',
            detail: '',
            async run(id, nome) {
                if (window.__erpFvTvTabelaUpdating) {
                    return;
                }
                window.__erpFvTvTabelaUpdating = true;
                this.open = true;
                this.pct = 15;
                this.label = 'Atualizando preços…';
                this.detail = (nome ? String(nome) : 'Tabela') + ' — processando itens';

                const pulse = window.setInterval(() => {
                    if (this.pct < 90) {
                        this.pct = Math.min(90, this.pct + 8);
                    }
                }, 180);

                try {
                    const res = await $wire.aplicarTabelaPrecoNaGrid(id);
                    window.clearInterval(pulse);
                    this.pct = 100;

                    if (! res?.ok) {
                        this.detail = 'Não foi possível aplicar a tabela';
                        await new Promise((r) => setTimeout(r, 500));
                        return;
                    }

                    const alterados = Number(res.alterados || 0);
                    const total = Number(res.total || 0);
                    const tab = res.label || nome || 'tabela';
                    this.label = 'Atualizando preços — ' + tab;
                    this.detail = total <= 0
                        ? 'Nenhum item na grid'
                        : (alterados > 0
                            ? (alterados + ' preço(s) atualizado(s)')
                            : 'Preços conferidos — sem alteração de valor');
                    await new Promise((r) => setTimeout(r, 280));
                } catch (e) {
                    window.clearInterval(pulse);
                    console.error(e);
                    this.pct = 100;
                    this.detail = 'Falha ao atualizar preços';
                    try { await $wire.finalizarAtualizacaoTabelaPreco(0); } catch (_) {}
                    await new Promise((r) => setTimeout(r, 600));
                } finally {
                    window.clearInterval(pulse);
                    window.__erpFvTvTabelaUpdating = false;
                    this.open = false;
                    this.pct = 0;
                }
            }
        }"
        x-on:fv-tv-atualizar-tabela.window="run($event.detail.id, $event.detail.nome)"
    >
        <div
            class="erp-fv-tv__tabela-progress"
            x-show="open"
            x-cloak
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-fv-tv-tabela-progress-title"
        >
            <div class="erp-fv-tv__tabela-progress-backdrop" aria-hidden="true"></div>
            <div class="erp-fv-tv__tabela-progress-panel">
                <div class="erp-fv-tv__tabela-progress-spinner" aria-hidden="true"></div>
                <p id="erp-fv-tv-tabela-progress-title" class="erp-fv-tv__tabela-progress-title" x-text="label"></p>
                <p class="erp-fv-tv__tabela-progress-detail" x-text="detail"></p>
                <div
                    class="erp-fv-tv__tabela-progress-track"
                    role="progressbar"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="pct"
                    aria-valuetext="Atualizando preços"
                >
                    <div
                        class="erp-fv-tv__tabela-progress-bar"
                        :style="'width:' + Math.max(4, Math.min(100, pct)) + '%'"
                    ></div>
                </div>
                <p class="erp-fv-tv__tabela-progress-hint">Aguarde, não feche esta tela.</p>
            </div>
        </div>
    </div>
</div>

@include('filament.components.erp.form-scripts')
@include('filament.components.erp.grid-sort-script')
<script>
    (function () {
        // Tab. Preço: setas locais (sem round-trip), igual ao PDV.
        window.erpFvMoveTabPrecoSelection = function (delta, forceIndex) {
            const panel = document.getElementById('erp-fv-tab-preco-panel');
            if (! panel) return;

            const rows = Array.from(panel.querySelectorAll('[id^="erp-fv-tab-preco-row-"]'));
            if (! rows.length) return;

            let current = Number.parseInt(panel.dataset.selectedIndex || '-1', 10);
            if (! Number.isFinite(current) || current < 0) {
                current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
            }
            if (current < 0) current = 0;

            const next = forceIndex !== undefined && forceIndex !== null
                ? Math.max(0, Math.min(rows.length - 1, Number(forceIndex)))
                : Math.max(0, Math.min(rows.length - 1, current + Number(delta || 0)));

            panel.dataset.selectedIndex = String(next);
            rows.forEach((row, index) => {
                const on = index === next;
                row.classList.toggle('erp-pdv__grid-row--selected', on);
                row.setAttribute('aria-selected', on ? 'true' : 'false');
                row.tabIndex = on ? 0 : -1;
            });
            rows[next].focus({ preventScroll: true });
            rows[next].scrollIntoView({ block: 'nearest' });
        };

        window.erpFvConfirmTabPreco = function (wire) {
            const panel = document.getElementById('erp-fv-tab-preco-panel');
            const index = panel
                ? Number.parseInt(panel.dataset.selectedIndex || '0', 10)
                : 0;

            if (wire && typeof wire.confirmTabPrecoItemAt === 'function') {
                wire.confirmTabPrecoItemAt(Number.isFinite(index) ? index : 0);
                return;
            }

            wire?.confirmTabPrecoItem?.();
        };

        // Forma de Pagamento: setas locais (sem remorph) + restante só no atalho do meio.
        window.erpFvParseMoneyBr = function (raw) {
            const s = String(raw ?? '').trim();
            if (! s) return 0;
            const neg = s.startsWith('-');
            const limpo = s.replace(/[^\d,.\-]/g, '').replace('-', '');
            if (! limpo) return 0;
            let n;
            if (limpo.includes(',')) {
                n = Number.parseFloat(limpo.replace(/\./g, '').replace(',', '.'));
            } else {
                n = Number.parseFloat(limpo);
            }
            if (! Number.isFinite(n)) return 0;
            return Math.round((neg ? -n : n) * 100) / 100;
        };

        window.erpFvFormatMoneyBr = function (value) {
            const n = Math.round((Number(value) || 0) * 100) / 100;
            const neg = n < 0;
            const abs = Math.abs(n);
            const [intPart, frac] = abs.toFixed(2).split('.');
            const intFmt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            return (neg ? '-' : '') + intFmt + ',' + frac;
        };

        window.erpFvRowIsTroca = function (row) {
            return row?.getAttribute?.('data-fv-troca') === '1';
        };

        /** Soma valores TROCA (desconto identificado — não conta como informado). */
        window.erpFvSomaTrocaPagamento = function (root) {
            let soma = 0;
            window.erpFvPayRows(root).forEach((row, i) => {
                if (! window.erpFvRowIsTroca(row)) return;
                soma += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
            });
            return Math.round(soma * 100) / 100;
        };

        /** Base do F4 (itens) + acréscimo − desconto, sem TROCA. */
        window.erpFvTotalBaseSemTroca = function (root) {
            const baseAttr = root.querySelector('[data-erp-fv-ajuste-base]')?.getAttribute('data-erp-fv-ajuste-base');
            const base = Number.isFinite(Number(baseAttr)) ? Number(baseAttr) : 0;
            const pctDesc = window.erpFvAjusteEl(root, 'desconto-pct');
            const valDesc = window.erpFvAjusteEl(root, 'desconto-valor');
            const pctAcr = window.erpFvAjusteEl(root, 'acrescimo-pct');
            const valAcr = window.erpFvAjusteEl(root, 'acrescimo-valor');
            if (! pctAcr || ! valAcr) {
                return Math.max(0, window.erpFvParseMoneyBr(root.querySelector('[data-erp-fv-total-pagar]')?.textContent)
                    + window.erpFvSomaTrocaPagamento(root));
            }
            const descValor = valDesc ? window.erpFvAjusteParse(valDesc.value) : 0;
            const descPct = pctDesc ? window.erpFvAjusteParse(pctDesc.value) : 0;
            const acrValor = window.erpFvAjusteParse(valAcr.value);
            const acrPct = window.erpFvAjusteParse(pctAcr.value);
            const descEfetivo = descValor > 0
                ? Math.min(descValor, Math.max(0, base))
                : (descPct > 0 ? (base * descPct) / 100 : 0);
            const acrEfetivo = acrValor > 0
                ? acrValor
                : (acrPct > 0 ? (base * acrPct) / 100 : 0);
            return Math.max(0, Math.round((base + acrEfetivo - descEfetivo) * 100) / 100);
        };

        window.erpFvUpdateFinTotaisUi = function (root) {
            if (! root) return;
            const baseSemTroca = window.erpFvTotalBaseSemTroca(root);
            const troca = Math.min(window.erpFvSomaTrocaPagamento(root), baseSemTroca);
            const total = Math.max(0, Math.round((baseSemTroca - troca) * 100) / 100);
            const format = window.erpFvFormatMoneyBr;
            root.querySelectorAll('[data-erp-fv-total-pagar]').forEach((el) => {
                el.textContent = format(total);
            });
            const split = root.querySelector('[data-erp-dividir-conta]');
            if (split) {
                split.setAttribute('data-erp-dividir-total', total.toFixed(2));
            }

            let informado = 0;
            window.erpFvPayRows(root).forEach((row, i) => {
                if (window.erpFvRowIsTroca(row)) return;
                informado += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
            });
            informado = Math.round(informado * 100) / 100;
            const restante = Math.max(0, Math.round((total - informado) * 100) / 100);
            const troco = Math.max(0, Math.round((informado - total) * 100) / 100);
            const restEl = root.querySelector('[data-erp-fv-restante]');
            const trocoEl = root.querySelector('[data-erp-fv-troco]');
            if (restEl) restEl.textContent = format(restante);
            if (trocoEl) trocoEl.textContent = format(troco);
        };

        /**
         * Após repasse no canhoto (skipRender): aplica acréscimo/total/cartão/restante no DOM
         * (campos wire:ignore + inputs de pagamento) sem remorph da TV.
         */
        window.erpFvSyncFinAposRepasseCartao = function (detail) {
            const root = document.querySelector('.erp-fv-fin');
            if (! root || ! detail) return;

            const pctEl = window.erpFvAjusteEl(root, 'acrescimo-pct');
            const valEl = window.erpFvAjusteEl(root, 'acrescimo-valor');
            if (pctEl && detail.acrescimoPct != null) {
                pctEl.value = String(detail.acrescimoPct);
            }
            if (valEl && detail.acrescimoValor != null) {
                valEl.value = String(detail.acrescimoValor);
            }

            if (detail.cartaoIndex != null && detail.cartaoValor != null) {
                const i = Number(detail.cartaoIndex);
                const input = document.getElementById('erp-fv-finalizar-valor-' + i);
                if (input) {
                    input.value = String(detail.cartaoValor);
                    delete input.dataset.erpMaskSynced;
                }
                const row = root.querySelector('[data-erp-fv-pay-index="' + i + '"]');
                const filled = window.erpFvParseMoneyBr(detail.cartaoValor) > 0.009;
                row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', filled);
            }

            if (detail.totalPagar != null) {
                root.querySelectorAll('[data-erp-fv-total-pagar]').forEach((el) => {
                    el.textContent = String(detail.totalPagar);
                });
            }
            if (detail.totalPagarRaw != null) {
                const split = root.querySelector('[data-erp-dividir-conta]');
                if (split) {
                    split.setAttribute('data-erp-dividir-total', String(detail.totalPagarRaw));
                }
            }
            const restEl = root.querySelector('[data-erp-fv-restante]');
            if (restEl && detail.restante != null) {
                restEl.textContent = String(detail.restante);
            }
            const trocoEl = root.querySelector('[data-erp-fv-troco]');
            if (trocoEl && detail.troco != null) {
                trocoEl.textContent = String(detail.troco);
            }

            const canhotoTotal = document.getElementById('erp-fv-canhoto-total');
            if (canhotoTotal && detail.canhotoTotal != null) {
                canhotoTotal.value = String(detail.canhotoTotal);
            }
        };

        /**
         * Desconto/acréscimo do F4: % ↔ R$, total, restante e troco no DOM.
         * Sem Livewire por tecla. O par e o total só vão ao servidor no flush (F10 / Esc / carnê).
         */
        window.erpFvAjusteParse = function (raw) {
            const cleaned = String(raw ?? '').replace(/[^\d.,]/g, '');
            return window.erpFvParseMoneyBr(cleaned);
        };

        window.erpFvAjusteEl = function (root, kind) {
            return root?.querySelector?.('[data-erp-fv-ajuste="' + kind + '"]') ?? null;
        };

        window.erpFvCollectAjustePayload = function () {
            const root = document.querySelector('.erp-fv-fin');
            const read = (kind) => {
                const el = window.erpFvAjusteEl(root, kind);
                return el ? String(el.value || '') : '';
            };
            if (! root || ! window.erpFvAjusteEl(root, 'acrescimo-pct')) {
                return null;
            }
            return {
                desconto_pct: read('desconto-pct'),
                desconto_valor: read('desconto-valor'),
                acrescimo_pct: read('acrescimo-pct'),
                acrescimo_valor: read('acrescimo-valor'),
            };
        };

        window.erpFvRecalcAjusteLocal = function (sourceKind, opts) {
            const root = document.querySelector('.erp-fv-fin');
            if (! root) return;
            const baseAttr = root.querySelector('[data-erp-fv-ajuste-base]')?.getAttribute('data-erp-fv-ajuste-base');
            const base = Number.isFinite(Number(baseAttr)) ? Number(baseAttr) : 0;
            const pctDesc = window.erpFvAjusteEl(root, 'desconto-pct');
            const valDesc = window.erpFvAjusteEl(root, 'desconto-valor');
            const pctAcr = window.erpFvAjusteEl(root, 'acrescimo-pct');
            const valAcr = window.erpFvAjusteEl(root, 'acrescimo-valor');
            if (! pctAcr || ! valAcr) return;

            const format = window.erpFvFormatMoneyBr;
            if (sourceKind === 'desconto-pct' && pctDesc && valDesc) {
                valDesc.value = format((base * window.erpFvAjusteParse(pctDesc.value)) / 100);
            } else if (sourceKind === 'desconto-valor' && pctDesc && valDesc) {
                const desc = window.erpFvAjusteParse(valDesc.value);
                pctDesc.value = base > 0 ? format((desc / base) * 100) : '0,00';
            } else if (sourceKind === 'acrescimo-pct') {
                valAcr.value = format((base * window.erpFvAjusteParse(pctAcr.value)) / 100);
            } else if (sourceKind === 'acrescimo-valor') {
                const acr = window.erpFvAjusteParse(valAcr.value);
                pctAcr.value = base > 0 ? format((acr / base) * 100) : '0,00';
            }

            const descValor = valDesc ? window.erpFvAjusteParse(valDesc.value) : 0;
            const descPct = pctDesc ? window.erpFvAjusteParse(pctDesc.value) : 0;
            const acrValor = window.erpFvAjusteParse(valAcr.value);
            const acrPct = window.erpFvAjusteParse(pctAcr.value);
            const descEfetivo = descValor > 0
                ? Math.min(descValor, Math.max(0, base))
                : (descPct > 0 ? (base * descPct) / 100 : 0);
            const acrEfetivo = acrValor > 0
                ? acrValor
                : (acrPct > 0 ? (base * acrPct) / 100 : 0);
            const baseSemTroca = Math.max(0, Math.round((base + acrEfetivo - descEfetivo) * 100) / 100);
            const troca = Math.min(window.erpFvSomaTrocaPagamento(root), baseSemTroca);
            const total = Math.max(0, Math.round((baseSemTroca - troca) * 100) / 100);

            root.querySelectorAll('[data-erp-fv-total-pagar]').forEach((el) => {
                el.textContent = format(total);
            });
            const split = root.querySelector('[data-erp-dividir-conta]');
            if (split) {
                split.setAttribute('data-erp-dividir-total', total.toFixed(2));
            }

            if (! opts || opts.rebalance !== false) {
                window.erpFvRebalancePagamentoAposAjuste?.(root, total);
            }
            window.erpFvUpdateFinTotaisUi(root);
        };

        /** Igual a sincronizarPagamentoAposAjustePedido: só mexe na forma se já houver valor informado. */
        window.erpFvRebalancePagamentoAposAjuste = function (root, total) {
            const rows = window.erpFvPayRows(root);
            if (! rows.length) return;
            let informado = 0;
            rows.forEach((row, i) => {
                if (window.erpFvRowIsTroca(row)) return;
                informado += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
            });
            if (informado <= 0 && window.erpFvSomaTrocaPagamento(root) <= 0) return;

            let index = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
            if (index < 0) {
                index = Number.isInteger(window.__erpFvPayNav?.index) ? window.__erpFvPayNav.index : 0;
            }
            const row = rows[index];
            if (! row) return;

            const paint = (i, valorNum) => {
                const input = document.getElementById('erp-fv-finalizar-valor-' + i);
                const tr = rows[i];
                if (! input) return;
                const texto = window.erpFvFormatMoneyBr(valorNum);
                if (input.value !== texto) {
                    input.value = texto;
                    delete input.dataset.erpMaskSynced;
                }
                tr?.classList.toggle('erp-pdv-finalizar__pay-row--filled', valorNum > 0.009);
            };

            const alvoTroca = window.erpFvRowIsTroca(row);
            const base = alvoTroca ? window.erpFvTotalBaseSemTroca(root) : total;
            let outros = 0;
            rows.forEach((r, i) => {
                if (i === index) return;
                if (! alvoTroca && window.erpFvRowIsTroca(r)) return;
                if (alvoTroca && window.erpFvRowIsTroca(r)) return;
                outros += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
            });
            const restanteLinha = Math.max(0, Math.round((base - outros) * 100) / 100);

            if (row.getAttribute('data-fv-a-prazo') === '1') {
                const totalPositivo = Math.max(0, total);
                const valorFinal = restanteLinha > 0 ? Math.min(restanteLinha, totalPositivo) : totalPositivo;
                rows.forEach((r, i) => {
                    if (window.erpFvRowIsTroca(r)) return;
                    paint(i, i === index ? valorFinal : 0);
                });
                return;
            }

            paint(index, restanteLinha);
        };

        /**
         * Fonte única da seleção durante navegação por setas.
         * Setas NÃO chamam Livewire — respostas atrasadas não podem mover o destaque.
         */
        window.__erpFvPayNav = window.__erpFvPayNav || { index: 0, focusEpoch: 0, navigating: false, concluirFocused: false };
        window.__erpFvFinClosing = false;
        window.__erpFvConcluirLock = false;

        window.erpFvPayRows = function (root) {
            const scope = root || document.querySelector('.erp-fv-fin');
            if (! scope) return [];
            return Array.from(scope.querySelectorAll('.erp-pdv-finalizar__grid tbody tr.erp-pdv-finalizar__pay-row'));
        };

        window.erpFvIsLivewireComponent = function (obj) {
            return !!(
                obj
                && typeof obj.call === 'function'
                && typeof obj.get === 'function'
                && (typeof obj.id === 'string' || typeof obj.id === 'number')
            );
        };

        window.erpFvResolveFinComponent = function (wire) {
            if (window.erpFvIsLivewireComponent(wire)) return wire;
            if (wire && window.erpFvIsLivewireComponent(wire.__instance)) return wire.__instance;
            try {
                const host = document.querySelector('.erp-fv-tv-root')?.closest('[wire\\:id]')
                    || document.querySelector('.fi-page [wire\\:id]');
                const id = host?.getAttribute('wire:id');
                if (id && window.Livewire) {
                    const c = window.Livewire.find(id);
                    if (window.erpFvIsLivewireComponent(c)) return c;
                }
            } catch (e) { /* ignore */ }
            return null;
        };

        window.erpFvCall = function (wire, method, ...args) {
            const comp = window.erpFvResolveFinComponent(wire);
            if (comp) return comp.call(method, ...args);
            const alpine = window.erpFvIsLivewireComponent(wire) ? null : wire;
            if (alpine && typeof alpine[method] === 'function') return alpine[method](...args);
            throw new Error('fv-fin-wire-indisponivel:' + method);
        };

        window.erpFvCollectValoresPayload = function () {
            const payload = {};
            document.querySelectorAll('[id^="erp-fv-finalizar-valor-"]').forEach((el) => {
                const m = String(el.id).match(/^erp-fv-finalizar-valor-(\d+)$/);
                if (m) payload[m[1]] = el.value;
            });
            return payload;
        };

        window.erpFvRestanteAtual = function (root) {
            const scope = root || document.querySelector('.erp-fv-fin');
            if (! scope) return 0;
            const total = window.erpFvParseMoneyBr(scope.querySelector('[data-erp-fv-total-pagar]')?.textContent);
            let informado = 0;
            scope.querySelectorAll('[id^="erp-fv-finalizar-valor-"]').forEach((el) => {
                informado += window.erpFvParseMoneyBr(el.value);
            });
            return Math.max(0, Math.round((total - informado) * 100) / 100);
        };

        window.erpFvFocusConcluirBtn = function () {
            window.__erpFvPayNav = window.__erpFvPayNav || { index: 0, focusEpoch: 0, navigating: false, concluirFocused: false };
            window.__erpFvPayNav.focusEpoch = (window.__erpFvPayNav.focusEpoch || 0) + 1;
            window.__erpFvPayNav.concluirFocused = true;
            const btn = document.getElementById('erp-fv-finalizar-op-concluir')
                || document.querySelector('.erp-fv-fin .erp-pdv-finalizar__operacao-btn:not([disabled])');
            btn?.focus({ preventScroll: true });
        };

        window.erpFvSetConcluirBusy = function (busy) {
            const btn = document.getElementById('erp-fv-finalizar-op-concluir');
            if (! btn) return;
            const idle = btn.querySelector('[data-erp-fv-concluir-idle]');
            const loading = btn.querySelector('[data-erp-fv-concluir-busy]');
            if (busy) {
                btn.disabled = true;
                btn.setAttribute('disabled', 'disabled');
                btn.setAttribute('aria-busy', 'true');
                if (idle) idle.hidden = true;
                if (loading) loading.hidden = false;
                return;
            }
            const root = document.querySelector('.erp-fv-fin');
            if (! root || root.getAttribute('data-erp-fv-fin-closing') === '1') return;
            btn.disabled = false;
            btn.removeAttribute('disabled');
            btn.removeAttribute('aria-busy');
            if (idle) idle.hidden = false;
            if (loading) loading.hidden = true;
        };

        window.erpFvApplyPagamentoSelection = function (index, opts) {
            const options = opts || {};
            const focus = options.focus !== false;
            const fromServer = !!options.fromServer;
            const valor = options.valor;
            const root = document.querySelector('.erp-fv-fin');
            if (! root) return;

            const rows = window.erpFvPayRows(root);
            if (! rows.length) return;

            const next = Math.max(0, Math.min(rows.length - 1, Number(index) || 0));

            // Navegação local invalida focos Livewire ainda pendentes ($nextTick).
            if (! fromServer) {
                window.__erpFvPayNav.focusEpoch = (window.__erpFvPayNav.focusEpoch || 0) + 1;
                // Marca navegação: blur do campo anterior não deve virar sync (rede de segurança).
                window.__erpFvPayNav.navigating = true;
            }
            window.__erpFvPayNav.index = next;

            rows.forEach((row, i) => {
                row.classList.toggle('erp-pdv__grid-row--selected', i === next);
            });

            const input = document.getElementById('erp-fv-finalizar-valor-' + next);
            if (valor != null && valor !== '' && input) {
                input.value = valor;
                delete input.dataset.erpMaskSynced;
                window.ErpMasks?.apply?.(input, { sync: false });
                rows[next]?.classList.toggle(
                    'erp-pdv-finalizar__pay-row--filled',
                    window.erpFvParseMoneyBr(input.value) > 0.009
                );
            }

            if (focus) {
                window.__erpFvPayNav.concluirFocused = false;
                input?.focus({ preventScroll: true });
                input?.select?.();
            }
            rows[next]?.scrollIntoView({ block: 'nearest' });
            window.erpFvUpdateFinTotaisUi(root);

            if (! fromServer) {
                // Libera após o blur síncrono do campo anterior (mesmo tick / microtask).
                queueMicrotask(() => {
                    window.__erpFvPayNav.navigating = false;
                });
            }
        };

        /** Atalho A/P/D… — 0 Livewire no fluxo comum. Cartão/carnê: sync background. */
        window.erpFvSelectPagamentoByAtalhoLocal = function (atalho, wire) {
            const root = document.querySelector('.erp-fv-fin');
            if (! root) return false;
            const key = String(atalho || '').trim().toUpperCase();
            const rows = window.erpFvPayRows(root);
            let index = -1;
            for (let i = 0; i < rows.length; i++) {
                const kbd = (rows[i].querySelector('.erp-pdv-finalizar__kbd')?.textContent || '').trim().toUpperCase();
                if (kbd === key) { index = i; break; }
            }
            if (index < 0) return false;

            const input = document.getElementById('erp-fv-finalizar-valor-' + index);
            const atual = window.erpFvParseMoneyBr(input?.value);
            const aPrazo = rows[index].getAttribute('data-fv-a-prazo') === '1';
            const precisaParcelas = rows[index].getAttribute('data-fv-precisa-parcelas') === '1';
            const cartao = rows[index].getAttribute('data-fv-cartao') === '1';
            let valorAplicar = null;

            if (atual <= 0.009) {
                const isTroca = window.erpFvRowIsTroca(rows[index]);
                const baseSemTroca = window.erpFvTotalBaseSemTroca(root);
                const total = Math.max(0, Math.round((baseSemTroca - window.erpFvSomaTrocaPagamento(root)) * 100) / 100);
                if (aPrazo) {
                    rows.forEach((row, i) => {
                        if (i === index) return;
                        if (window.erpFvRowIsTroca(row)) return;
                        const other = document.getElementById('erp-fv-finalizar-valor-' + i);
                        if (! other) return;
                        other.value = '0,00';
                        delete other.dataset.erpMaskSynced;
                        window.ErpMasks?.apply?.(other, { sync: false });
                        row.classList.remove('erp-pdv-finalizar__pay-row--filled');
                    });
                    valorAplicar = window.erpFvFormatMoneyBr(total);
                } else if (isTroca) {
                    let outros = 0;
                    rows.forEach((row, i) => {
                        if (i === index) return;
                        if (window.erpFvRowIsTroca(row)) return;
                        outros += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
                    });
                    valorAplicar = window.erpFvFormatMoneyBr(Math.max(0, Math.round((baseSemTroca - outros) * 100) / 100));
                } else {
                    let outros = 0;
                    rows.forEach((row, i) => {
                        if (i === index) return;
                        if (window.erpFvRowIsTroca(row)) return;
                        outros += window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + i)?.value);
                    });
                    valorAplicar = window.erpFvFormatMoneyBr(Math.max(0, Math.round((total - outros) * 100) / 100));
                }
            }

            window.erpFvApplyPagamentoSelection(index, { focus: true, fromServer: false, valor: valorAplicar });

            const valorFinal = window.erpFvParseMoneyBr(document.getElementById('erp-fv-finalizar-valor-' + index)?.value);
            if (wire && valorFinal > 0.009 && (precisaParcelas || cartao)) {
                const payload = window.erpFvCollectValoresPayload();
                try {
                    Promise.resolve(window.erpFvCall(
                        wire,
                        'aplicarPagamentoLocalEEspeciais',
                        payload,
                        index,
                        window.erpFvCollectAjustePayload?.() || {}
                    )).catch(() => null);
                } catch (e) { /* ignore */ }
            }
            return true;
        };

        /** 1º Enter — local. Cartão/carnê/TEF: 1 request. */
        window.erpFvConfirmarValorEnterLocal = function (index, wire) {
            const root = document.querySelector('.erp-fv-fin');
            if (! root) return;
            const rows = window.erpFvPayRows(root);
            const idx = Math.max(0, Math.min(rows.length - 1, Number(index) || 0));
            const row = rows[idx];
            const input = document.getElementById('erp-fv-finalizar-valor-' + idx);
            if (! input) return;

            const raw = String(input.value || '');
            const valorNum = window.erpFvParseMoneyBr(raw);
            row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', valorNum > 0.009);
            window.erpFvUpdateFinTotaisUi(root);
            window.__erpFvPayNav.index = idx;

            const especial = valorNum > 0.009 && (
                row?.getAttribute('data-fv-precisa-parcelas') === '1'
                || row?.getAttribute('data-fv-cartao') === '1'
                || row?.getAttribute('data-fv-tef') === '1'
            );
            if (especial && wire) {
                const payload = window.erpFvCollectValoresPayload();
                try {
                    Promise.resolve(window.erpFvCall(
                        wire,
                        'confirmarValorPagamentoLinhaComFlush',
                        payload,
                        idx,
                        raw,
                        window.erpFvCollectAjustePayload?.() || {}
                    )).catch(() => null);
                } catch (e) { /* ignore */ }
                return;
            }

            const restante = window.erpFvRestanteAtual(root);
            if (restante <= 0.009) {
                window.erpFvFocusConcluirBtn?.();
                return;
            }
            if (idx < rows.length - 1) {
                window.erpFvApplyPagamentoSelection(idx + 1, { focus: true, fromServer: false });
                return;
            }
            window.erpFvApplyPagamentoSelection(idx, { focus: true, fromServer: false });
        };

        /** Concluir: 1 round-trip + feedback imediato. Nunca use wire.$wire (proxy "$wire"). */
        window.erpFvConcluirComFlush = function (wire) {
            if (! wire || window.__erpFvFinClosing || window.__erpFvConcluirLock) return Promise.resolve();
            const alpine = window.erpFvIsLivewireComponent(wire) ? null : wire;
            let gravando = false;
            try {
                const comp = window.erpFvResolveFinComponent(wire);
                if (comp && typeof comp.get === 'function') gravando = !! comp.get('gravando');
                else if (alpine) gravando = !! alpine.gravando;
            } catch (e) { /* ignore */ }
            if (gravando) return Promise.resolve();

            const payload = window.erpFvCollectValoresPayload();
            const selectedIndex = Number.isInteger(window.__erpFvPayNav?.index) ? window.__erpFvPayNav.index : 0;
            const clienteEl = document.getElementById('erp-fv-fin-cliente');
            const clienteBusca = clienteEl ? String(clienteEl.value || '') : '';
            const cpfEl = document.getElementById('erp-fv-finalizar-cpf');
            const infosEl = document.getElementById('erp-fv-finalizar-informacoes');
            const cpfNota = cpfEl ? String(cpfEl.value || '') : '';
            const observacoes = infosEl ? String(infosEl.value || '') : '';

            window.__erpFvConcluirLock = true;
            window.erpFvSetConcluirBusy(true);

            // Fecha o modal na hora (Celeron): se falhar, remorph/restauração devolve.
            const finRoot = document.querySelector('.erp-fv-fin');
            if (finRoot && finRoot.getAttribute('data-erp-fv-fin-closing') !== '1') {
                finRoot.setAttribute('data-erp-fv-fin-closing', '1');
                finRoot.style.display = 'none';
                finRoot.setAttribute('aria-hidden', 'true');
            }

            const restoreFinIfStillOpen = () => {
                const leftover = document.querySelector('.erp-fv-fin[data-erp-fv-fin-closing="1"]');
                if (! leftover || ! leftover.isConnected) return;
                let etapa = '';
                try {
                    const comp = window.erpFvResolveFinComponent(wire);
                    etapa = comp?.get?.('etapa') || '';
                } catch (e) { /* ignore */ }
                if (etapa === 'finalizacao') {
                    leftover.style.display = '';
                    leftover.removeAttribute('aria-hidden');
                    leftover.removeAttribute('data-erp-fv-fin-closing');
                    window.erpFvSetConcluirBusy(false);
                }
            };

            return Promise.resolve(
                window.erpFvCall(
                    wire,
                    'faturarPedidoComFlush',
                    payload,
                    selectedIndex,
                    clienteBusca,
                    cpfNota,
                    observacoes,
                    window.erpFvCollectAjustePayload?.() || {}
                )
            )
                .then(() => {
                    queueMicrotask(() => {
                        restoreFinIfStillOpen();
                        if (document.querySelector('.erp-fv-fin:not([data-erp-fv-fin-closing="1"])')) {
                            window.erpFvSetConcluirBusy(false);
                        }
                    });
                })
                .catch((err) => {
                    restoreFinIfStillOpen();
                    window.erpFvSetConcluirBusy(false);
                    try { console.warn('[fv-fin] falha ao concluir', err); } catch (e) { /* ignore */ }
                })
                .finally(() => {
                    window.__erpFvConcluirLock = false;
                });
        };

        /** Overlay presente no DOM (x-show) só conta se estiver visível. */
        window.erpFvIsVisibleEl = function (el) {
            if (! el || ! el.isConnected) return false;
            if (el.hasAttribute('x-cloak')) return false;
            if (el.getAttribute('aria-hidden') === 'true') return false;
            const style = window.getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') return false;
            return el.getClientRects().length > 0;
        };

        /** Esc/Voltar/X: fecha visual na hora; 1 sync (etapa=venda). */
        window.erpFvFecharFinalizacaoInstantaneo = function (wire) {
            if (window.__erpFvFinClosing) return Promise.resolve();
            const root = document.querySelector('.erp-fv-fin');
            if (! root || root.getAttribute('data-erp-fv-fin-closing') === '1') return Promise.resolve();
            if (document.getElementById('erp-fv-fin-cadastro-title')) {
                return Promise.resolve(window.erpFvCall(wire, 'cancelarCadastrarClienteFinalizar')).catch(() => null);
            }

            let comp = null;
            try {
                comp = window.erpFvResolveFinComponent(wire);
                if (comp?.get?.('gravando') || (! window.erpFvIsLivewireComponent(wire) && wire?.gravando)) {
                    return Promise.resolve();
                }
            } catch (e) { /* ignore */ }

            if (document.querySelector('.erp-fv-transporte-modal')) {
                return Promise.resolve(window.erpFvCall(wire, 'fecharFvTransporteModal')).catch(() => null);
            }

            // Parcelas ficam SEMPRE no DOM (x-show). Nao usar só querySelector —
            // senão Esc/Voltar chama cancelarFvTabelaPrazoConsulta (no-op) e o F4 nao fecha.
            const parcelasOverlay = root.querySelector('.erp-pdv-parcelas-overlay');
            const tabelasPrazo = document.querySelector('#erp-fv-parcelas-tabelas');
            const parcelasAbertas = (() => {
                try {
                    if (comp?.get?.('fvTabelaPrazoConsulta')) return true;
                } catch (e) { /* ignore */ }
                try {
                    if (! window.erpFvIsLivewireComponent(wire) && wire?.fvTabelaPrazoConsulta) return true;
                } catch (e) { /* ignore */ }
                return window.erpFvIsVisibleEl(parcelasOverlay);
            })();
            if (parcelasAbertas || window.erpFvIsVisibleEl(tabelasPrazo)) {
                if (window.erpFvIsVisibleEl(tabelasPrazo) || (comp?.get?.('fvTabelasPrazoListaAberta'))) {
                    return Promise.resolve(window.erpFvCall(wire, 'fecharFvTabelasPrazoPredefinidas')).catch(() => null);
                }
                return Promise.resolve(window.erpFvCall(wire, 'cancelarFvTabelaPrazoConsulta')).catch(() => null);
            }
            // Overlay sempre no DOM (x-show): só fecha se realmente aberto.
            const canhotoAberto = (() => {
                try {
                    if (comp?.get?.('finalizarCartaoCanhotoAberta')) return true;
                } catch (e) { /* ignore */ }
                try {
                    if (! window.erpFvIsLivewireComponent(wire) && wire?.finalizarCartaoCanhotoAberta) return true;
                } catch (e) { /* ignore */ }
                return false;
            })();
            if (canhotoAberto) {
                return Promise.resolve(window.erpFvCall(wire, 'cancelFinalizarCartaoCanhoto')).catch(() => null);
            }

            const payload = window.erpFvCollectValoresPayload();
            const selectedIndex = Number.isInteger(window.__erpFvPayNav?.index) ? window.__erpFvPayNav.index : 0;
            const cpfEl = document.getElementById('erp-fv-finalizar-cpf');
            const infosEl = document.getElementById('erp-fv-finalizar-informacoes');
            const cpfNota = cpfEl ? String(cpfEl.value || '') : '';
            const observacoes = infosEl ? String(infosEl.value || '') : '';

            window.__erpFvFinClosing = true;
            window.erpFvFinClienteRestoreCommitted?.();
            window.erpFvCloseFinClienteLookup?.();
            root.setAttribute('data-erp-fv-fin-closing', '1');
            root.style.display = 'none';
            root.setAttribute('aria-hidden', 'true');
            window.__erpFvPayNav = { index: 0, focusEpoch: 0, navigating: false, concluirFocused: false };

            return Promise.resolve(
                window.erpFvCall(
                    wire,
                    'voltarParaVendaComFlush',
                    payload,
                    selectedIndex,
                    cpfNota,
                    observacoes,
                    window.erpFvCollectAjustePayload?.() || {}
                )
            )
                .then(() => {
                    const leftover = document.querySelector('.erp-fv-fin[data-erp-fv-fin-closing="1"]');
                    if (leftover) {
                        leftover.style.display = '';
                        leftover.removeAttribute('aria-hidden');
                        leftover.removeAttribute('data-erp-fv-fin-closing');
                    }
                })
                .catch(() => {
                    if (root.isConnected) {
                        root.style.display = '';
                        root.removeAttribute('aria-hidden');
                        root.removeAttribute('data-erp-fv-fin-closing');
                    }
                })
                .finally(() => {
                    window.__erpFvFinClosing = false;
                });
        };

        /**
         * Setas: só DOM (foco + seleção). Não preenche restante e não fala com o servidor.
         */
        window.erpFvMovePagamentoSelection = function (delta) {
            const root = document.querySelector('.erp-fv-fin');
            if (! root) return;

            const rows = window.erpFvPayRows(root);
            if (! rows.length) return;

            let current = Number.isInteger(window.__erpFvPayNav?.index)
                ? window.__erpFvPayNav.index
                : rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
            if (current < 0 || current >= rows.length) {
                current = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
            }
            if (current < 0) current = 0;

            const next = Math.max(0, Math.min(rows.length - 1, current + Number(delta || 0)));
            window.erpFvApplyPagamentoSelection(next, { focus: true, fromServer: false });
        };

        if (! window.__erpFvAjusteInputBound) {
            window.__erpFvAjusteInputBound = true;

            const isAjusteInput = (el) => el instanceof HTMLInputElement
                && !! el.closest?.('.erp-fv-fin__ajuste')
                && (el.dataset?.erpFvAjuste || el.closest('.erp-fv-fin'));

            const selecionarAjuste = (el) => {
                if (! isAjusteInput(el)) return;
                el.removeAttribute('readonly');
                try {
                    el.select();
                } catch (_) {
                    // ignore
                }
            };

            // Clique/foco: valor já selecionado (mesmo padrão do CPF / valor pagamento).
            document.addEventListener('focusin', (event) => selecionarAjuste(event.target), true);
            document.addEventListener('mouseup', (event) => {
                const el = event.target;
                if (! isAjusteInput(el)) return;
                event.preventDefault();
                selecionarAjuste(el);
            }, true);

            document.addEventListener('input', (event) => {
                const el = event.target;
                if (! (el instanceof HTMLInputElement) || ! el.dataset?.erpFvAjuste) return;
                if (! el.closest('.erp-fv-fin')) return;
                // Bubble: money-br já formatou o campo antes de recalcular o par.
                window.erpFvRecalcAjusteLocal?.(el.dataset.erpFvAjuste);
            });

            document.addEventListener('blur', (event) => {
                const el = event.target;
                if (! (el instanceof HTMLInputElement) || ! el.dataset?.erpFvAjuste) return;
                if (! el.closest('.erp-fv-fin')) return;
                window.erpFvRecalcAjusteLocal?.(el.dataset.erpFvAjuste);
            }, false);
        }

        document.addEventListener('input', (event) => {
            const el = event.target;
            if (! (el instanceof HTMLInputElement)) return;
            if (! el.id || ! el.id.startsWith('erp-fv-finalizar-valor-')) return;
            const root = el.closest('.erp-fv-fin');
            if (! root) return;
            const row = el.closest('tr');
            row?.classList.toggle('erp-pdv-finalizar__pay-row--filled', window.erpFvParseMoneyBr(el.value) > 0.009);
            window.erpFvUpdateFinTotaisUi(root);
        }, true);

        (() => {
            let pending = false;
            const schedule = () => {
                if (pending) return;
                pending = true;
                queueMicrotask(() => {
                    pending = false;
                    if (document.querySelector('.erp-fv-fin [data-erp-fv-ajuste]')) {
                        window.erpFvRecalcAjusteLocal?.(null, { rebalance: false });
                    }
                });
            };
            const bind = () => {
                if (! window.Livewire || typeof window.Livewire.hook !== 'function') return;
                if (window.__erpFvAjusteMorphHook) return;
                window.__erpFvAjusteMorphHook = true;
                window.Livewire.hook('morph.updated', ({ el }) => {
                    if (! el?.querySelector?.('[data-erp-fv-total-pagar]') && ! el?.matches?.('[data-erp-fv-total-pagar]')) return;
                    schedule();
                });
            };
            bind();
            document.addEventListener('livewire:init', bind);
        })();

        window.erpFvFlushPagamentosToWire = function (wire) {
            if (! wire || typeof wire.flushValoresPagamento !== 'function') {
                return Promise.resolve();
            }
            const payload = {};
            document.querySelectorAll('[id^="erp-fv-finalizar-valor-"]').forEach((el) => {
                const m = String(el.id).match(/^erp-fv-finalizar-valor-(\d+)$/);
                if (m) {
                    payload[m[1]] = el.value;
                }
            });
            const selectedIndex = Number.isInteger(window.__erpFvPayNav?.index)
                ? window.__erpFvPayNav.index
                : 0;
            const clienteEl = document.getElementById('erp-fv-fin-cliente');
            const clienteBusca = clienteEl ? String(clienteEl.value || '') : '';
            // Cliente do F4: exige cadastro selecionado (não texto livre) antes do F10.
            const syncCliente = typeof wire.sincronizarClienteFinalizacaoBusca === 'function'
                ? Promise.resolve(wire.sincronizarClienteFinalizacaoBusca(clienteBusca))
                : Promise.resolve(true);

            return syncCliente.then((ok) => {
                if (ok === false) {
                    return Promise.reject(new Error('fv-cliente-inconsistente'));
                }

                return Promise.resolve(window.erpFvFlushNotaFooterToWire?.(wire, true)).then((notaOk) => {
                    if (notaOk === false) {
                        return Promise.reject(new Error('fv-cpf-nota-invalido'));
                    }

                    // Valores + índice local — F10 nunca fatura com estado de seta não sincronizado.
                    return wire.flushValoresPagamento(payload, selectedIndex);
                });
            });
        };

        window.erpFvFlushNotaFooterToWire = function (wire, validarCpf) {
            if (! wire || typeof wire.flushCpfNotaEObservacoes !== 'function') {
                return Promise.resolve(true);
            }

            const cpfEl = document.getElementById('erp-fv-finalizar-cpf');
            const infosEl = document.getElementById('erp-fv-finalizar-informacoes');
            const cpfNota = cpfEl ? String(cpfEl.value || '') : '';
            const observacoes = infosEl ? String(infosEl.value || '') : '';

            return Promise.resolve(wire.flushCpfNotaEObservacoes(cpfNota, observacoes, validarCpf !== false));
        };

        window.erpFvSyncFinCpfNota = function (value) {
            const el = document.getElementById('erp-fv-finalizar-cpf');
            if (! el) return;
            el.value = value == null ? '' : String(value);
        };

        document.addEventListener('livewire:init', () => {
            Livewire.on('erp-fv-fin-cpf-synced', (payload) => {
                const detail = Array.isArray(payload) ? payload[0] : payload;
                const value = detail && typeof detail === 'object' && 'value' in detail
                    ? detail.value
                    : detail;
                window.erpFvSyncFinCpfNota(value);
            });
        });

        const NUM_SELECTOR = '.erp-fv-tv-root input[inputmode="decimal"], .erp-fv-tv-root input[inputmode="numeric"], .erp-fv-tv-root input[data-mask]';
        const NAV_KEYS = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];

        function isNumericField(el) {
            return el instanceof HTMLInputElement
                && el.matches(NUM_SELECTOR)
                && el.dataset.mask !== 'date-br';
        }

        document.addEventListener('keydown', (event) => {
            if (! isNumericField(event.target)) return;
            if (NAV_KEYS.includes(event.key) || event.ctrlKey || event.metaKey || event.altKey) return;
            if (event.key.length === 1 && ! /[0-9.,]/.test(event.key)) event.preventDefault();
        }, true);

        document.addEventListener('paste', (event) => {
            if (! isNumericField(event.target)) return;
            const raw = (event.clipboardData || window.clipboardData)?.getData('text') ?? '';
            if (/^[0-9.,\s]*$/.test(raw)) return;
            event.preventDefault();
            const limpo = raw.replace(/[^0-9.,]/g, '');
            document.execCommand('insertText', false, limpo);
        }, true);

        // Rede de segurança: valor colado/preenchido por outros meios.
        document.addEventListener('input', (event) => {
            if (! isNumericField(event.target)) return;
            const limpo = event.target.value.replace(/[^0-9.,]/g, '');
            if (limpo !== event.target.value) event.target.value = limpo;
        }, true);
    })();

    document.addEventListener('livewire:navigated', () => window.ErpMasks?.refresh?.(document));
    document.addEventListener('livewire:init', () => {
        Livewire.hook('morph.updated', () => {
            window.ErpMasks?.refresh?.(document);
            const root = document.querySelector('.erp-fv-fin');
            if (! root) {
                // Modal fechado: zera navegação para o próximo F4 não herdar índice velho.
                window.__erpFvPayNav = { index: 0, focusEpoch: 0, navigating: false, concluirFocused: false };
                window.__erpFvFinClosing = false;
                return;
            }
            if (window.__erpFvPayNav?.concluirFocused) {
                return;
            }
            // Remorph (blur/cliente) reaplicaria selectedPagamentoIndex stale do PHP.
            // Só restaura índice local depois que o usuário navegou com seta.
            if ((window.__erpFvPayNav?.focusEpoch || 0) > 0) {
                window.erpFvApplyPagamentoSelection?.(window.__erpFvPayNav.index, {
                    focus: false,
                    fromServer: true,
                });
                return;
            }
            const rows = window.erpFvPayRows?.(root) || [];
            const selected = rows.findIndex((row) => row.classList.contains('erp-pdv__grid-row--selected'));
            if (selected >= 0) {
                window.__erpFvPayNav.index = selected;
            }
        });
    });
</script>
<script>
    (function () {
        if (window.__erpFvImprimirPosVendaNavBound) return;
        window.__erpFvImprimirPosVendaNavBound = true;

        const btns = () => Array.from(
            document.querySelectorAll('[data-erp-fv-imprimir-actions] [data-erp-fv-imprimir-btn]')
        ).filter((el) => {
            // Há 2 "nao" no DOM (x-show); só o visível conta.
            if (!(el instanceof HTMLButtonElement) || el.disabled) return false;
            return el.offsetParent !== null || el.getClientRects().length > 0;
        });

        const focusBtn = (btn) => {
            if (!(btn instanceof HTMLButtonElement) || btn.disabled) return;
            document.querySelectorAll('[data-erp-fv-imprimir-actions] .is-erp-focus').forEach((el) => {
                el.classList.remove('is-erp-focus');
            });
            btn.classList.add('is-erp-focus');
            try {
                btn.focus({ preventScroll: true, focusVisible: true });
            } catch (e) {
                btn.focus({ preventScroll: true });
            }
        };

        const activateOnce = (btn) => {
            if (!btn || btn.disabled) return;
            if (window.__erpFvImprimirPosVendaBusy) return;
            window.__erpFvImprimirPosVendaBusy = true;
            focusBtn(btn);
            btn.click();
            // busy só libera na próxima abertura do modal (evita Enter repetido / duplo clique teclado).
        };

        window.erpFvImprimirPosVendaFocusDefault = () => {
            window.__erpFvImprimirPosVendaBusy = false;
            window.__erpFvImprimirPosVendaOpening = false;
            window.__erpFvImprimirPosVendaOpened = false;
            const list = btns();
            if (!list.length) return;
            const nao = list.find((el) => el.dataset.erpFvImprimirBtn === 'nao') || list[list.length - 1];
            focusBtn(nao);
        };

        window.erpFvImprimirPosVendaCycle = (delta) => {
            const list = btns();
            if (list.length < 2) {
                focusBtn(list[0]);
                return;
            }
            const active = document.activeElement;
            let idx = list.indexOf(active);
            if (idx < 0) {
                idx = list.findIndex((el) => el.dataset.erpFvImprimirBtn === 'nao');
                if (idx < 0) idx = list.length - 1;
            }
            const next = (idx + (delta < 0 ? -1 : 1) + list.length) % list.length;
            focusBtn(list[next]);
        };

        window.erpFvImprimirPosVendaActivateFocused = () => {
            const list = btns();
            const active = document.activeElement;
            if (active instanceof HTMLButtonElement && list.includes(active)) {
                activateOnce(active);
                return;
            }
            const nao = list.find((el) => el.dataset.erpFvImprimirBtn === 'nao') || list[list.length - 1];
            activateOnce(nao);
        };

        window.erpFvImprimirPosVendaActivateNao = () => {
            const list = btns();
            const nao = list.find((el) => el.dataset.erpFvImprimirBtn === 'nao') || list[list.length - 1];
            activateOnce(nao);
        };

        /**
         * Impressão nativa no mesmo gesto do clique (ErpPrintFila / iframe — sem nova aba).
         * URL já está em $wire.fvImprimirPosVendaUrl desde o pós-F10.
         * Não abortar por __erpFvImprimirPosVendaBusy: o Enter seta busy e depois dispara click.
         */
        window.erpFvImprimirPosVendaAbrirAgora = ($wire, modo) => {
            if (! $wire || $wire.fvImprimirPosVendaProcessando) {
                return;
            }
            if (window.__erpFvImprimirPosVendaOpening) {
                return;
            }
            window.__erpFvImprimirPosVendaOpening = true;
            window.__erpFvImprimirPosVendaBusy = true;

            const urlRaw = String($wire.fvImprimirPosVendaUrl || '').trim();
            if (! urlRaw) {
                window.__erpFvImprimirPosVendaOpening = false;
                $wire.dispensarImprimirPosVenda();
                return;
            }

            // ErpPrintFila chama print() no iframe: remove auto=1 para não abrir o diálogo 2x.
            const urlSemAuto = (() => {
                try {
                    const u = new URL(urlRaw, window.location.origin);
                    u.searchParams.delete('auto');
                    return u.toString();
                } catch (_) {
                    return urlRaw
                        .replace(/([?&])auto=\d+/g, '$1')
                        .replace(/[?&]$/, '')
                        .replace(/\?&/, '?')
                        .replace(/&&+/g, '&');
                }
            })();

            const concluirOk = () => {
                window.__erpFvImprimirPosVendaOpened = true;
                window.__erpFvImprimirPosVendaOpening = false;
                $wire.finalizarAposPerguntaImprimir();
            };

            const falhouAbrir = () => {
                window.__erpFvImprimirPosVendaOpening = false;
                if (modo === 'manual' && ! $wire.fvAposConcluirPermanecer) {
                    window.location.assign(urlRaw);
                    return;
                }
                $wire.marcarPopupImpressaoBloqueado();
            };

            if (window.ErpPrintFila && typeof window.ErpPrintFila.imprimir === 'function') {
                try {
                    window.ErpPrintFila.imprimir(urlSemAuto);
                    concluirOk();
                    return;
                } catch (e) {
                    falhouAbrir();
                    return;
                }
            }

            // Fallback (mesmo padrão do PDV): iframe oculto + ?auto=1 dispara print no relatório.
            try {
                document.getElementById('erp-fv-print-frame')?.remove();
                const iframe = document.createElement('iframe');
                iframe.id = 'erp-fv-print-frame';
                iframe.src = urlRaw.includes('auto=')
                    ? urlRaw.replace(/([?&])auto=\d/, '$1auto=1')
                    : `${urlRaw}${urlRaw.includes('?') ? '&' : '?'}auto=1`;
                iframe.title = 'Impressão TV';
                iframe.setAttribute('aria-hidden', 'true');
                iframe.style.cssText = 'position:fixed;width:0;height:0;border:0;opacity:0;pointer-events:none;left:-9999px;top:-9999px;';
                iframe.addEventListener('load', () => {
                    window.setTimeout(() => iframe.remove(), 120000);
                }, { once: true });
                document.body.appendChild(iframe);
                concluirOk();
            } catch (e) {
                falhouAbrir();
            }
        };
    })();
</script>
@php
    $fvLookupJsPath = public_path('js/erp-fv-tela-venda-lookup.js');
    $fvLookupJsVersion = is_file($fvLookupJsPath) ? (string) filemtime($fvLookupJsPath) : '1';
    $fvGuardJsPath = public_path('js/erp-fv-tela-venda-guard.js');
    $fvGuardJsVersion = is_file($fvGuardJsPath) ? (string) filemtime($fvGuardJsPath) : '1';
    $fvEnterJsPath = public_path('js/erp-fv-tela-venda-enter.js');
    $fvEnterJsVersion = is_file($fvEnterJsPath) ? (string) filemtime($fvEnterJsPath) : '1';
    $fvDescontoJsPath = public_path('js/erp-desconto-item-modal.js');
    $fvDescontoJsVersion = is_file($fvDescontoJsPath) ? (string) filemtime($fvDescontoJsPath) : '1';
    $fvOverlayFitJsPath = public_path('js/erp-form-overlay-fit.js');
    $fvOverlayFitJsVersion = is_file($fvOverlayFitJsPath) ? (string) filemtime($fvOverlayFitJsPath) : '1';
@endphp
<script src="{{ asset('js/erp-desconto-item-modal.js') }}?v={{ $fvDescontoJsVersion }}"></script>
<script src="{{ asset('js/erp-form-overlay-fit.js') }}?v={{ $fvOverlayFitJsVersion }}" defer></script>
<script src="{{ asset('js/erp-fv-tela-venda-guard.js') }}?v={{ $fvGuardJsVersion }}" defer></script>
<script src="{{ asset('js/erp-fv-tela-venda-enter.js') }}?v={{ $fvEnterJsVersion }}" defer></script>
<script src="{{ asset('js/erp-fv-tela-venda-lookup.js') }}?v={{ $fvLookupJsVersion }}" defer></script>
