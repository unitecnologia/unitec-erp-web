@if ($this->activeModal === 'busca_preco')
    <div class="erp-pdv-modal" role="dialog" aria-label="Consulta preço">
        <div class="erp-pdv-modal__backdrop" wire:click="cancelBuscaPreco"></div>
        <div class="erp-pdv-modal__window erp-pdv-modal__window--busca-preco">
            <header class="erp-pdv-modal__header">
                <h2>Ctrl+L — Busca Preço</h2>
            </header>
            <div class="erp-pdv-modal__body erp-pdv-busca-preco__body">
                <label class="erp-pdv-modal__label" for="erp-pdv-busca-preco-search">Código, barras ou descrição</label>
                <input
                    id="erp-pdv-busca-preco-search"
                    type="text"
                    wire:model.live.debounce.150ms="buscaPrecoSearch"
                    wire:keydown.enter.prevent="submitBuscaPreco($event.target.value)"
                    class="erp-pdv-modal__input erp-pdv-busca-preco__input"
                    data-erp-uppercase
                    autocomplete="off"
                >
                @if ($this->buscaPrecoResult)
                    <div class="erp-pdv-busca-preco__resultado">
                        <p class="erp-pdv-busca-preco__descricao">{{ $this->buscaPrecoResult['descricao'] ?? '—' }}</p>
                        <p class="erp-pdv-busca-preco__valor">
                            <span class="erp-pdv-busca-preco__valor-label">Preço</span>
                            <span class="erp-pdv-busca-preco__valor-num">R$ {{ $this->buscaPrecoPrecoVendaFormatado }}</span>
                        </p>
                        @if ($this->buscaPrecoPrecoTabelaFormatado)
                            <p class="erp-pdv-busca-preco__valor erp-pdv-busca-preco__valor--tabela">
                                <span class="erp-pdv-busca-preco__valor-label">Tab. Preço</span>
                                <span class="erp-pdv-busca-preco__valor-num">R$ {{ $this->buscaPrecoPrecoTabelaFormatado }}</span>
                            </p>
                        @endif
                        <dl class="erp-pdv-busca-preco__details">
                            <div><dt>Código</dt><dd>{{ $this->buscaPrecoResult['codigo'] ?? '—' }}</dd></div>
                            <div><dt>Referência</dt><dd>{{ $this->buscaPrecoResult['referencia'] ?? '' }}</dd></div>
                            <div><dt>Barras</dt><dd>{{ $this->buscaPrecoResult['codigo_barras'] ?? '' }}</dd></div>
                            <div><dt>Unidade</dt><dd>{{ $this->buscaPrecoResult['unidade'] ?? 'UN' }}</dd></div>
                            <div><dt>Estoque</dt>
                                <dd>
                                    @php $estoque = (float) ($this->buscaPrecoResult['estoque'] ?? 0); @endphp
                                    {{ fmod($estoque, 1.0) === 0.0 ? (int) $estoque : number_format($estoque, 3, ',', '') }}
                                </dd>
                            </div>
                            @if ($this->buscaPrecoResult['em_promocao'] ?? false)
                                <div><dt>Promoção</dt><dd>Sim</dd></div>
                            @endif
                        </dl>
                    </div>
                @else
                    <p class="erp-pdv-modal__hint erp-pdv-busca-preco__hint">Bipe o produto ou digite código, barras ou descrição e pressione Enter.</p>
                @endif
            </div>
            <footer class="erp-pdv-modal__footer">
                <button type="button" wire:click="confirmBuscaPreco" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary">Fechar</button>
            </footer>
        </div>
    </div>
@endif
