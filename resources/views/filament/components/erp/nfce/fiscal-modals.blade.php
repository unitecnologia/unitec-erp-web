@if ($this->nfceFiscalModal === 'conflito539')
    <div
        class="erp-lookup-modal erp-nfce-fiscal-modal"
        wire:keydown.escape.window="closeNfceFiscalModal"
        wire:keydown.f5.prevent="confirmarConflito539ETransmitir"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeNfceFiscalModal"></div>

        <div class="erp-lookup-modal__window" role="dialog" aria-modal="true" aria-labelledby="erp-nfce-conflito539-title">
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-nfce-conflito539-title">Conflito de numeração (539)</span>
                <button type="button" class="erp-lookup-modal__close" wire:click="closeNfceFiscalModal" title="Fechar">✕</button>
            </div>

            <div class="erp-lookup-modal__body">
                <p class="erp-nfce-fiscal-modal__hint">
                    O número desta NFC-e já está em uso por outra chave. O sistema <strong>não troca a numeração
                    sozinho</strong>: nada foi enviado. Antes de confirmar, verifique (na consulta pública da SEFAZ,
                    se necessário) que a chave conflitante pertence a outro documento e que
                    <strong>esta venda não possui NFC-e/NF-e autorizada</strong>.
                </p>

                @if (filled($this->nfceConfirmConflito539Chave))
                    <p class="erp-nfce-fiscal-modal__hint">
                        <strong>Chave conflitante</strong><br>
                        {{ $this->nfceConfirmConflito539Chave }}
                    </p>
                @endif

                @if (filled($this->nfceConfirmConflito539Mensagem))
                    <p class="erp-nfce-fiscal-modal__hint">{{ $this->nfceConfirmConflito539Mensagem }}</p>
                @endif

                <p class="erp-nfce-fiscal-modal__hint">
                    Ao confirmar, a NFC-e pendente será emitida com a <strong>próxima numeração disponível</strong>
                    e a sequência do terminal será ajustada. A venda original e documentos já autorizados permanecem intactos.
                </p>
            </div>

            <div class="erp-lookup-modal__actions erp-pcad-actions">
                <button
                    type="button"
                    wire:click="confirmarConflito539ETransmitir"
                    wire:loading.attr="disabled"
                    wire:target="confirmarConflito539ETransmitir"
                    class="erp-pcad-actions__btn"
                    data-erp-key="F5"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✓</span>
                    <span wire:loading.remove wire:target="confirmarConflito539ETransmitir" class="erp-pcad-actions__label"><kbd>F5</kbd> | Confirmar e renumerar</span>
                    <span wire:loading wire:target="confirmarConflito539ETransmitir" class="erp-pcad-actions__label">Transmitindo…</span>
                </button>
                <button type="button" wire:click="closeNfceFiscalModal" class="erp-pcad-actions__btn" data-erp-key="Escape">
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--exit">✕</span>
                    <span class="erp-pcad-actions__label"><kbd>ESC</kbd> | Fechar</span>
                </button>
            </div>
        </div>
    </div>
@elseif ($this->nfceFiscalModal === 'regularizarOriginal')
    <div
        class="erp-lookup-modal erp-nfce-fiscal-modal"
        wire:keydown.escape.window="closeNfceFiscalModal"
        wire:keydown.f5.prevent="confirmarRegularizacaoOriginal"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeNfceFiscalModal"></div>

        <div class="erp-lookup-modal__window" role="dialog" aria-modal="true" aria-labelledby="erp-nfce-regularizar-original-title">
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-nfce-regularizar-original-title">Regularizar NFC-e original substituída</span>
                <button type="button" class="erp-lookup-modal__close" wire:click="closeNfceFiscalModal" title="Fechar">✕</button>
            </div>

            <div class="erp-lookup-modal__body">
                <p class="erp-nfce-fiscal-modal__hint">
                    Esta contingência substituiu uma NFC-e original enviada sem resposta (registro anterior à
                    mudança do fluxo). Nada foi cancelado nem inutilizado ainda.
                </p>

                @if (filled($this->nfceRegularizarOriginalMensagem))
                    <p class="erp-nfce-fiscal-modal__hint">{{ $this->nfceRegularizarOriginalMensagem }}</p>
                @endif

                <p class="erp-nfce-fiscal-modal__hint">
                    Ao confirmar, a situação da original é <strong>consultada de novo na SEFAZ</strong> e só então
                    o evento é enviado. Fechar mantém a original pendente na aba Contingência.
                </p>
            </div>

            <div class="erp-lookup-modal__actions erp-pcad-actions">
                <button
                    type="button"
                    wire:click="confirmarRegularizacaoOriginal"
                    wire:loading.attr="disabled"
                    wire:target="confirmarRegularizacaoOriginal"
                    class="erp-pcad-actions__btn"
                    data-erp-key="F5"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✓</span>
                    <span wire:loading.remove wire:target="confirmarRegularizacaoOriginal" class="erp-pcad-actions__label"><kbd>F5</kbd> | Confirmar</span>
                    <span wire:loading wire:target="confirmarRegularizacaoOriginal" class="erp-pcad-actions__label">Enviando…</span>
                </button>
                <button type="button" wire:click="closeNfceFiscalModal" class="erp-pcad-actions__btn" data-erp-key="Escape">
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--exit">✕</span>
                    <span class="erp-pcad-actions__label"><kbd>ESC</kbd> | Fechar</span>
                </button>
            </div>
        </div>
    </div>
@elseif (in_array($this->nfceFiscalModal, ['cancelar', 'inutilizar'], true))
    @php
        $minMotivo = \App\Support\Erp\Pdv\PdvEstornoMotivo::MIN_LENGTH;
        $maxMotivo = \App\Support\Erp\Pdv\PdvEstornoMotivo::MAX_LENGTH;
        $cancelLength = mb_strlen(trim($this->nfceCancelJustificativa), 'UTF-8');
        $inutilLength = mb_strlen(trim($this->nfceInutilizarJustificativa), 'UTF-8');
        $chaveSelecionada = $this->highlightedChave ?: '—';
    @endphp

    <div
        class="erp-lookup-modal erp-nfce-fiscal-modal"
        wire:keydown.escape.window="closeNfceFiscalModal"
        wire:keydown.f5.prevent="{{ $this->nfceFiscalModal === 'cancelar' ? 'confirmCancelarNfce' : 'confirmInutilizarNfce' }}"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeNfceFiscalModal"></div>

        <div class="erp-lookup-modal__window" role="dialog" aria-modal="true" aria-labelledby="erp-nfce-fiscal-modal-title">
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-nfce-fiscal-modal-title">
                    @if ($this->nfceFiscalModal === 'cancelar')
                        Cancelar NFC-e
                    @else
                        Inutilizar numeração
                    @endif
                </span>
                <button type="button" class="erp-lookup-modal__close" wire:click="closeNfceFiscalModal" title="Fechar">✕</button>
            </div>

            <div class="erp-lookup-modal__body">
                @if ($this->nfceFiscalModal === 'cancelar')
                    <p class="erp-nfce-fiscal-modal__hint">
                        <strong>Chave selecionada</strong><br>
                        {{ $chaveSelecionada }}
                    </p>

                    <div class="erp-nfce-fiscal-modal__field-group">
                        <label class="erp-nfce-fiscal-modal__label" for="nfce-cancel-justificativa">Justificativa do cancelamento</label>
                        <textarea
                            id="nfce-cancel-justificativa"
                            wire:model.live.debounce.150ms="nfceCancelJustificativa"
                            wire:keydown.ctrl.enter.prevent="confirmCancelarNfce"
                            class="erp-nfce-fiscal-modal__textarea"
                            rows="4"
                            maxlength="{{ $maxMotivo }}"
                            placeholder="Mínimo {{ $minMotivo }} caracteres"
                        ></textarea>
                        <p @class([
                            'erp-nfce-fiscal-modal__counter',
                            'erp-nfce-fiscal-modal__counter--ok' => $cancelLength >= $minMotivo,
                        ])>
                            {{ $cancelLength }}/{{ $maxMotivo }}
                            @if ($cancelLength < $minMotivo)
                                — faltam {{ $minMotivo - $cancelLength }} caracteres
                            @endif
                        </p>
                    </div>
                @else
                    @if (filled($this->nfceInutilizarOrigem))
                        <p class="erp-nfce-fiscal-modal__hint">{{ $this->nfceInutilizarOrigem }}</p>
                    @endif
                    <div class="erp-nfce-fiscal-modal__grid">
                        <label class="erp-nfce-fiscal-modal__field">
                            <span>Série</span>
                            <input type="number" min="1" wire:model="nfceInutilizarSerie" class="erp-nfce-fiscal-modal__input">
                        </label>
                        <label class="erp-nfce-fiscal-modal__field">
                            <span>Nº inicial</span>
                            <input type="number" min="1" wire:model="nfceInutilizarNumeroIni" class="erp-nfce-fiscal-modal__input">
                        </label>
                        <label class="erp-nfce-fiscal-modal__field">
                            <span>Nº final</span>
                            <input type="number" min="1" wire:model="nfceInutilizarNumeroFim" class="erp-nfce-fiscal-modal__input" placeholder="Opcional">
                        </label>
                    </div>

                    <div class="erp-nfce-fiscal-modal__field-group">
                        <label class="erp-nfce-fiscal-modal__label" for="nfce-inutilizar-justificativa">Justificativa</label>
                        <textarea
                            id="nfce-inutilizar-justificativa"
                            wire:model.live.debounce.150ms="nfceInutilizarJustificativa"
                            wire:keydown.ctrl.enter.prevent="confirmInutilizarNfce"
                            class="erp-nfce-fiscal-modal__textarea"
                            rows="4"
                            maxlength="{{ $maxMotivo }}"
                            placeholder="Mínimo {{ $minMotivo }} caracteres"
                        ></textarea>
                        <p @class([
                            'erp-nfce-fiscal-modal__counter',
                            'erp-nfce-fiscal-modal__counter--ok' => $inutilLength >= $minMotivo,
                        ])>
                            {{ $inutilLength }}/{{ $maxMotivo }}
                            @if ($inutilLength < $minMotivo)
                                — faltam {{ $minMotivo - $inutilLength }} caracteres
                            @endif
                        </p>
                    </div>
                @endif
            </div>

            <div class="erp-lookup-modal__actions erp-pcad-actions">
                @if ($this->nfceFiscalModal === 'cancelar')
                    <button
                        type="button"
                        wire:click="confirmCancelarNfce"
                        wire:loading.attr="disabled"
                        wire:target="confirmCancelarNfce"
                        class="erp-pcad-actions__btn"
                        data-erp-key="F5"
                        @disabled($cancelLength < $minMotivo)
                    >
                        <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✓</span>
                        <span wire:loading.remove wire:target="confirmCancelarNfce" class="erp-pcad-actions__label"><kbd>F5</kbd> | Confirmar</span>
                        <span wire:loading wire:target="confirmCancelarNfce" class="erp-pcad-actions__label">Cancelando…</span>
                    </button>
                @else
                    <button
                        type="button"
                        wire:click="confirmInutilizarNfce"
                        wire:loading.attr="disabled"
                        wire:target="confirmInutilizarNfce"
                        class="erp-pcad-actions__btn"
                        data-erp-key="F5"
                        @disabled($inutilLength < $minMotivo)
                    >
                        <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✓</span>
                        <span wire:loading.remove wire:target="confirmInutilizarNfce" class="erp-pcad-actions__label"><kbd>F5</kbd> | Inutilizar</span>
                        <span wire:loading wire:target="confirmInutilizarNfce" class="erp-pcad-actions__label">Inutilizando…</span>
                    </button>
                @endif
                <button type="button" wire:click="closeNfceFiscalModal" class="erp-pcad-actions__btn" data-erp-key="Escape">
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--exit">✕</span>
                    <span class="erp-pcad-actions__label"><kbd>ESC</kbd> | Fechar</span>
                </button>
            </div>
        </div>
    </div>
@endif
