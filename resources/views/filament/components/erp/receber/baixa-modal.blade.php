@if ($this->baixaModalOpen)
    <div
        wire:key="erp-receber-baixa-modal"
        class="erp-lookup-modal erp-receber-baixa-modal"
        x-data
        x-on:erp-receber-baixa-concluida.window="$el.remove()"
        wire:keydown.escape.window="handleBaixaModalEscape"
        x-on:keydown.window="
            if (! $wire.baixaModalOpen) return;
            if (! $wire.finalizarCartaoCanhotoAberta) return;
            const k = $event.key || '';
            if (k === 'F2') { $event.preventDefault(); $wire.gerarParcelasCartaoCanhoto(); return; }
            if (k === 'F7') { $event.preventDefault(); $wire.concluirCartaoCanhoto(); return; }
        "
        x-on:erp-pdv-focus-finalizar-cartao-canhoto.window="
            $nextTick(() => {
                const root = $el;
                const overlay = root.querySelector('.erp-receber-baixa-canhoto-overlay');
                if (overlay && $wire.finalizarCartaoCanhotoAberta) {
                    overlay.removeAttribute('x-cloak');
                    if (window.getComputedStyle(overlay).display === 'none') {
                        overlay.style.display = 'flex';
                    }
                }
                const total = document.getElementById('erp-cr-canhoto-total');
                if (total && $wire.crCanhotoTotalLabel != null) total.value = String($wire.crCanhotoTotalLabel);
                if ($wire.finalizarCartaoConsultaTaxasAberta) {
                    const consulta = document.getElementById('erp-cr-cartao-consulta-taxas');
                    consulta?.querySelector?.('button.erp-pdv-modal__btn--primary')?.focus?.();
                    return;
                }
                const el = document.getElementById('erp-cr-canhoto-nsu');
                el?.focus();
                el?.select?.();
            })
        "
        x-on:erp-receber-focus-baixa-apos-canhoto.window="
            $nextTick(() => {
                const forma = document.getElementById('erp-receber-baixa-forma');
                if (forma) {
                    forma.focus({ preventScroll: true });
                    return;
                }
                document.querySelector('.erp-receber-baixa-modal__btn--ok')?.focus?.({ preventScroll: true });
            })
        "
    >
        <div class="erp-lookup-modal__backdrop" wire:click="handleBaixaModalEscape"></div>

        <div
            class="erp-lookup-modal__window erp-receber-baixa-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-receber-baixa-modal-title"
            wire:click.stop
        >
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-receber-baixa-modal-title">Baixar conta a receber</span>
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    wire:click="closeBaixaModal"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-lookup-modal__body erp-receber-baixa-modal__body">
                    <section class="erp-receber-baixa-modal__card">
                        <h4 class="erp-receber-baixa-modal__card-title">Dados do título</h4>
                        <div class="erp-receber-baixa-modal__kv erp-receber-baixa-modal__kv--full">
                            <span>Cliente</span>
                            <strong>{{ $this->baixaDados['cliente'] ?? '—' }}</strong>
                        </div>
                        <div class="erp-receber-baixa-modal__facts">
                            <div class="erp-receber-baixa-modal__kv">
                                <span>Documento</span>
                                <strong>{{ $this->baixaDados['documento'] ?? '—' }}</strong>
                            </div>
                            <div class="erp-receber-baixa-modal__kv">
                                <span>Emissão</span>
                                <strong>{{ $this->baixaDados['emissao'] ?? '—' }}</strong>
                            </div>
                            <div class="erp-receber-baixa-modal__kv">
                                <span>Vencimento</span>
                                <strong>{{ $this->baixaDados['vencimento'] ?? '—' }}</strong>
                            </div>
                            <div class="erp-receber-baixa-modal__kv">
                                <span>Valor do título</span>
                                <strong>{{ $this->baixaDados['valor'] ?? '—' }}</strong>
                            </div>
                            <div class="erp-receber-baixa-modal__kv">
                                <span>Valor já recebido</span>
                                <strong>{{ $this->baixaDados['valor_recebido'] ?? '—' }}</strong>
                            </div>
                            <div class="erp-receber-baixa-modal__kv erp-receber-baixa-modal__kv--saldo">
                                <span>Saldo atual</span>
                                <strong>{{ $this->baixaDados['saldo'] ?? '—' }}</strong>
                            </div>
                        </div>
                    </section>

                    <div class="erp-receber-baixa-modal__grid">
                        <label class="erp-receber-baixa-modal__field erp-receber-baixa-modal__field--wide">
                            <span class="erp-receber-baixa-modal__label">Plano de contas</span>
                            <select
                                id="erp-receber-baixa-plano"
                                class="erp-receber-baixa-modal__select"
                                wire:model.live="baixaPlanoContaId"
                            >
                                @foreach ($this->baixaPlanosOptions as $plano)
                                    <option value="{{ $plano['id'] }}">{{ $plano['label'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Meio de pagamento</span>
                            <select
                                id="erp-receber-baixa-forma"
                                class="erp-receber-baixa-modal__select"
                                wire:model.live="baixaFormaPagamentoId"
                                autofocus
                            >
                                @foreach ($this->baixaFormasOptions as $forma)
                                    <option value="{{ $forma['id'] }}">{{ $forma['label'] }}</option>
                                @endforeach
                            </select>
                            @if ($this->finalizarCartaoCanhotoConfirmado)
                                <small class="erp-receber-baixa-modal__hint">Canhoto POS confirmado — acréscimo/repasse à parte do principal.</small>
                            @endif
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Conta de destino</span>
                            @if ($this->baixaMovimentaCaixa)
                                <select class="erp-receber-baixa-modal__select" wire:model="baixaCaixaContaId">
                                    @foreach ($this->baixaCaixasOptions as $caixa)
                                        <option value="{{ $caixa['id'] }}">{{ $caixa['label'] }}</option>
                                    @endforeach
                                </select>
                            @else
                                <input type="text" class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro" value="Não movimenta o caixa" readonly tabindex="-1">
                            @endif
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Saldo</span>
                            <input type="text" class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro" value="{{ $this->baixaSaldo }}" readonly tabindex="-1">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Dias de atraso</span>
                            <input type="text" class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro" value="{{ $this->baixaDiasAtraso }}" readonly tabindex="-1">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Juros %</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaPercJuros" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Juros R$</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaJuros" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Multa %</span>
                            <input type="text" class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro" value="{{ $this->baixaMultaPct }}" readonly tabindex="-1">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Multa R$</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaMulta" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field erp-receber-baixa-modal__field--wide">
                            <span class="erp-receber-baixa-modal__label">Saldo com juros</span>
                            <input type="text" class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro" value="{{ $this->baixaSaldoComJuros }}" readonly tabindex="-1">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Desconto %</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaPercDesconto" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Desconto R$</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaDesconto" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Acréscimo %</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaPercAcrescimo" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Acréscimo R$</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaAcrescimo" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Valor a receber</span>
                            <input
                                type="text"
                                class="erp-receber-baixa-modal__select erp-receber-baixa-modal__select--ro erp-receber-baixa-modal__select--accent"
                                x-bind:value="$wire.baixaValorAReceber"
                                value="{{ $this->baixaValorAReceber }}"
                                readonly
                                tabindex="-1"
                            >
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Valor recebido</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model.blur="baixaValorRecebido" inputmode="decimal">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Data do pagamento</span>
                            <input type="date" class="erp-receber-baixa-modal__select" wire:model.live="baixaData">
                        </label>
                        <label class="erp-receber-baixa-modal__field">
                            <span class="erp-receber-baixa-modal__label">Nº do cheque</span>
                            <input type="text" class="erp-receber-baixa-modal__select" wire:model="baixaCheque" maxlength="40">
                        </label>
                    </div>
            </div>

            <div class="erp-receber-baixa-modal__footer">
                <button
                    type="button"
                    class="erp-receber-baixa-modal__btn erp-receber-baixa-modal__btn--cancel"
                    wire:click="closeBaixaModal"
                >Cancelar</button>
                <button
                    type="button"
                    class="erp-receber-baixa-modal__btn erp-receber-baixa-modal__btn--ok"
                    wire:click="confirmarBaixaConta"
                    wire:loading.attr="disabled"
                    wire:target="confirmarBaixaConta"
                    @disabled($this->baixaConfirmando)
                >OK</button>
            </div>
        </div>

        {{-- Canhoto POS / consulta taxas: overlay dentro do modal de baixa (à frente da janela). --}}
        @include('filament.components.erp.receber.baixa-canhoto')
    </div>
@endif
