@if ($this->lancamentoLotesModalOpen)
    <div class="erp-lookup-modal erp-compras-lotes-modal" style="z-index:100050;">
        <div class="erp-lookup-modal__backdrop" wire:click="fecharLancamentoLotesModal"></div>
        <div
            class="erp-compras-lotes-modal__dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-compras-lotes-title"
            wire:click.stop
        >
            <header class="erp-compras-lotes-modal__titlebar">
                <div class="erp-compras-lotes-modal__title-block">
                    <span id="erp-compras-lotes-title" class="erp-compras-lotes-modal__title">Lotes e validade</span>
                    <span class="erp-compras-lotes-modal__subtitle" title="{{ $this->lancamentoLotesProdutoLabel }}">
                        {{ $this->lancamentoLotesProdutoLabel }}
                    </span>
                </div>
                <button
                    type="button"
                    class="erp-compras-lotes-modal__close"
                    wire:click="fecharLancamentoLotesModal"
                    title="Fechar"
                    aria-label="Fechar"
                >✕</button>
            </header>

            <div class="erp-compras-lotes-modal__body">
                <div class="erp-compras-lotes-modal__summary">
                    <div class="erp-compras-lotes-modal__summary-qtd">
                        <span class="erp-compras-lotes-modal__summary-label">Qtd. da entrada</span>
                        <strong class="erp-compras-lotes-modal__summary-value">{{ $this->lancamentoLotesQtdEsperada }}</strong>
                    </div>
                    <p class="erp-compras-lotes-modal__summary-note">
                        Informe um ou mais lotes. A soma das quantidades deve bater exatamente com a entrada.
                    </p>
                </div>

                <div class="erp-compras-lotes-modal__grid-wrap">
                    <table class="erp-compras-lotes-modal__grid">
                        <thead>
                            <tr>
                                <th scope="col">Lote</th>
                                <th scope="col">Validade</th>
                                <th scope="col" class="is-num">Qtd</th>
                                <th scope="col" class="is-action"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->lancamentoLotesDraft as $li => $loteRow)
                                <tr wire:key="lanc-lote-{{ $li }}">
                                    <td>
                                        <input
                                            type="text"
                                            class="erp-compras-lotes-modal__input"
                                            wire:model="lancamentoLotesDraft.{{ $li }}.lote"
                                            value="{{ $loteRow['lote'] ?? '' }}"
                                            maxlength="60"
                                            placeholder="Código do lote"
                                            autocomplete="off"
                                        >
                                    </td>
                                    <td>
                                        <input
                                            type="text"
                                            class="erp-compras-lotes-modal__input"
                                            wire:model="lancamentoLotesDraft.{{ $li }}.data_validade"
                                            value="{{ $loteRow['data_validade'] ?? '' }}"
                                            placeholder="dd/mm/aaaa"
                                            data-mask="date-br"
                                            autocomplete="off"
                                        >
                                    </td>
                                    <td class="is-num">
                                        <input
                                            type="text"
                                            class="erp-compras-lotes-modal__input erp-compras-lotes-modal__input--num"
                                            wire:model="lancamentoLotesDraft.{{ $li }}.quantidade"
                                            value="{{ $loteRow['quantidade'] ?? '' }}"
                                            data-mask="quantity3"
                                            autocomplete="off"
                                        >
                                    </td>
                                    <td class="is-action">
                                        <button
                                            type="button"
                                            class="erp-compras-lotes-modal__remove"
                                            wire:click="removerLancamentoLoteLinha({{ $li }})"
                                            title="Remover linha"
                                            aria-label="Remover linha"
                                        >✕</button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="erp-compras-lotes-modal__empty">
                                        Nenhum lote informado. Use <strong>+ Lote</strong> para adicionar.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <footer class="erp-compras-lotes-modal__footer">
                    <button
                        type="button"
                        class="erp-compras-lotes-modal__btn erp-compras-lotes-modal__btn--ghost"
                        wire:click="adicionarLancamentoLoteLinha"
                    >+ Lote</button>
                    <div class="erp-compras-lotes-modal__footer-actions">
                        @if ($this->lancamentoLotesPodeDesabilitarAtual())
                            <button
                                type="button"
                                class="erp-compras-lotes-modal__btn erp-compras-lotes-modal__btn--ghost"
                                wire:click="desabilitarLancamentoLoteProduto"
                                title="Desfaz o Habilitar se clicou sem querer"
                            >Desabilitar controle</button>
                        @endif
                        <button
                            type="button"
                            class="erp-compras-lotes-modal__btn erp-compras-lotes-modal__btn--danger"
                            wire:click="fecharLancamentoLotesModal"
                        >Cancelar</button>
                        <button
                            type="button"
                            class="erp-compras-lotes-modal__btn erp-compras-lotes-modal__btn--primary"
                            wire:click="salvarLancamentoLotesModal"
                        >Salvar</button>
                    </div>
                </footer>
            </div>
        </div>
    </div>
@endif
