@php
    use App\Models\DevolucaoCompra;
    use App\Support\Erp\ErpMoney;

    $editable = $this->formSituacao === DevolucaoCompra::SITUACAO_ABERTA;
    $statusLabel = match ($this->formSituacao) {
        DevolucaoCompra::SITUACAO_FINALIZADA => 'FINALIZADA',
        DevolucaoCompra::SITUACAO_CANCELADA => 'CANCELADA',
        default => 'ABERTO',
    };
@endphp

@if ($this->lancamentoModalOpen)
    <div
        class="erp-lookup-modal erp-devcompra-lancamento-modal"
        @if (! $this->compraSelecionarModalOpen) wire:keydown.escape.window="closeLancamentoModal" @endif
        x-data
        x-on:keydown.window="
            if (! $wire.lancamentoModalOpen) return;
            if ($wire.compraSelecionarModalOpen) return;
            if (event.key === 'F2') { event.preventDefault(); $wire.saveLancamento(false); }
            if (event.key === 'F3') { event.preventDefault(); $wire.finalizeLancamento(); }
            if (event.ctrlKey && (event.key === 'Delete' || event.key === 'Del')) {
                event.preventDefault();
                $wire.removeSelectedItem();
            }
        "
    >
        <div class="erp-lookup-modal__backdrop erp-devcompra-lancamento-modal__backdrop" wire:click="closeLancamentoModal"></div>

        <div
            class="erp-lookup-modal__window erp-devcompra-lancamento-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-devcompra-lancamento-title"
            wire:click.stop
        >
            <div class="erp-lookup-modal__titlebar erp-devcompra-lancamento-modal__titlebar">
                <span id="erp-devcompra-lancamento-title">Lançamento de Devolução de Compra</span>
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    wire:click="closeLancamentoModal"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-lookup-modal__body erp-devcompra-lancamento-modal__body">
                <div class="erp-devcompra-lancamento-modal__toolbar">
                    <div class="erp-devcompra-lancamento-modal__toolbar-actions">
                        <button
                            type="button"
                            class="erp-devcompra-lancamento-modal__tool-btn"
                            wire:click="saveLancamento(false)"
                            @disabled(! $editable)
                            title="Gravar"
                        >
                            <span class="erp-devcompra-lancamento-modal__tool-icon">💾</span>
                            <span class="erp-devcompra-lancamento-modal__tool-label"><kbd>F2</kbd> | Gravar</span>
                        </button>
                        <button
                            type="button"
                            class="erp-devcompra-lancamento-modal__tool-btn"
                            wire:click="finalizeLancamento"
                            @disabled(! $editable)
                            title="Finalizar"
                        >
                            <span class="erp-devcompra-lancamento-modal__tool-icon">✓</span>
                            <span class="erp-devcompra-lancamento-modal__tool-label"><kbd>F3</kbd> | Finalizar</span>
                        </button>
                        <button
                            type="button"
                            class="erp-devcompra-lancamento-modal__tool-btn erp-devcompra-lancamento-modal__tool-btn--exit"
                            wire:click="closeLancamentoModal"
                            title="Sair"
                        >
                            <span class="erp-devcompra-lancamento-modal__tool-icon">✕</span>
                            <span class="erp-devcompra-lancamento-modal__tool-label"><kbd>ESC</kbd> | Sair</span>
                        </button>
                    </div>

                    <div @class([
                        'erp-devcompra-lancamento-modal__status-box',
                        'erp-devcompra-lancamento-modal__status-box--aberta' => $this->formSituacao === DevolucaoCompra::SITUACAO_ABERTA,
                        'erp-devcompra-lancamento-modal__status-box--finalizada' => $this->formSituacao === DevolucaoCompra::SITUACAO_FINALIZADA,
                        'erp-devcompra-lancamento-modal__status-box--cancelada' => $this->formSituacao === DevolucaoCompra::SITUACAO_CANCELADA,
                    ])>
                        {{ $statusLabel }}
                    </div>
                </div>

                <div class="erp-devcompra-lancamento-modal__header">
                    <div class="erp-devcompra-lancamento-modal__form-row">
                        <div class="erp-devcompra-lancamento-modal__form-group erp-devcompra-lancamento-modal__compra-lookup">
                            <label class="erp-devcompra-lancamento-modal__form-label" for="erp-devcompra-compra-numero">Compra nº</label>
                            <div class="erp-devcompra-lancamento-modal__compra-field">
                                <input
                                    id="erp-devcompra-compra-numero"
                                    type="text"
                                    class="erp-devcompra-lancamento-modal__form-input erp-devcompra-lancamento-modal__form-input--compra"
                                    wire:model.live.debounce.300ms="formCompraNumero"
                                    wire:keydown.enter.prevent="importarCompra"
                                    @disabled(! $editable)
                                    autocomplete="off"
                                >
                                <button
                                    type="button"
                                    class="erp-devcompra-lancamento-modal__import-btn"
                                    wire:click="openCompraSelecionarModal"
                                    @disabled(! $editable)
                                >Selecionar compra</button>

                                @if ($this->compraLookupOpen && count($this->compraLookupResults) > 0)
                                    <div class="erp-devcompra-lancamento-modal__lookup">
                                        @foreach ($this->compraLookupResults as $result)
                                            <button
                                                type="button"
                                                class="erp-devcompra-lancamento-modal__lookup-item"
                                                wire:click="selectCompra({{ $result['id'] }})"
                                            >
                                                <span class="erp-devcompra-lancamento-modal__lookup-num">{{ $result['numero'] }}</span>
                                                <span class="erp-devcompra-lancamento-modal__lookup-meta">{{ $result['data'] }}</span>
                                                <span class="erp-devcompra-lancamento-modal__lookup-name">{{ $result['fornecedor'] }}</span>
                                                <span class="erp-devcompra-lancamento-modal__lookup-total">R$ {{ $result['total'] }}</span>
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        <div class="erp-devcompra-lancamento-modal__form-group">
                            <label class="erp-devcompra-lancamento-modal__form-label">Empresa</label>
                            <span class="erp-devcompra-lancamento-modal__form-input erp-devcompra-lancamento-modal__form-input--empresa" aria-readonly="true">
                                {{ $this->formEmpresa !== '' ? $this->formEmpresa : '—' }}
                            </span>
                        </div>

                        <div class="erp-devcompra-lancamento-modal__form-group erp-devcompra-lancamento-modal__form-group--grow">
                            <label class="erp-devcompra-lancamento-modal__form-label">Fornecedor</label>
                            <span class="erp-devcompra-lancamento-modal__form-input erp-devcompra-lancamento-modal__form-input--fornecedor" aria-readonly="true">
                                {{ $this->formFornecedor !== '' ? $this->formFornecedor : '—' }}
                            </span>
                        </div>
                    </div>

                    <div class="erp-devcompra-lancamento-modal__form-row">
                        <div class="erp-devcompra-lancamento-modal__form-group erp-devcompra-lancamento-modal__form-group--grow">
                            <label class="erp-devcompra-lancamento-modal__form-label" for="erp-devcompra-obs">Observação</label>
                            <input
                                id="erp-devcompra-obs"
                                type="text"
                                class="erp-devcompra-lancamento-modal__form-input erp-devcompra-lancamento-modal__form-input--obs"
                                wire:model="formObservacoes"
                                maxlength="250"
                                @disabled(! $editable)
                            >
                        </div>

                        <div class="erp-devcompra-lancamento-modal__form-group erp-devcompra-lancamento-modal__form-group--garantia">
                            <label class="erp-devcompra-lancamento-modal__form-label" for="erp-devcompra-troca-garantia">Troca em garantia</label>
                            <input
                                id="erp-devcompra-troca-garantia"
                                type="checkbox"
                                class="erp-devcompra-lancamento-modal__form-checkbox"
                                wire:model="formTrocaEmGarantia"
                                @disabled(! $editable)
                            >
                        </div>

                        <div class="erp-devcompra-lancamento-modal__form-group">
                            <label class="erp-devcompra-lancamento-modal__form-label" for="erp-devcompra-data">Data</label>
                            <input
                                id="erp-devcompra-data"
                                type="date"
                                class="erp-devcompra-lancamento-modal__form-input erp-devcompra-lancamento-modal__form-input--date"
                                wire:model="formData"
                                @disabled(! $editable)
                            >
                        </div>
                    </div>
                </div>

                <p class="erp-devcompra-lancamento-modal__grid-hint">
                    Clique nas teclas <strong>CTRL + Delete</strong> para excluir ITEM
                </p>

                <div class="erp-lookup-modal__grid-wrap erp-devcompra-lancamento-modal__grid-wrap">
                    <table class="erp-lookup-modal__grid erp-devcompra-lancamento-modal__grid">
                        <thead>
                            <tr>
                                <th class="erp-devcompra-lancamento-modal__col-code">Código</th>
                                <th class="erp-devcompra-lancamento-modal__col-description">Produto</th>
                                <th class="erp-devcompra-lancamento-modal__num erp-devcompra-lancamento-modal__col-quantity">Comprada</th>
                                <th class="erp-devcompra-lancamento-modal__num erp-devcompra-lancamento-modal__col-return">Devolver</th>
                                <th class="erp-devcompra-lancamento-modal__num erp-devcompra-lancamento-modal__col-price">Preço unit.</th>
                                <th class="erp-devcompra-lancamento-modal__num erp-devcompra-lancamento-modal__col-total">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->formItens as $index => $item)
                                <tr
                                    wire:key="devcompra-item-{{ $index }}-{{ $item['compra_item_id'] ?? $index }}"
                                    wire:click="selectItem({{ $index }})"
                                    @class(['erp-lookup-modal__row--selected' => $this->selectedItemIndex === $index])
                                >
                                    <td class="erp-devcompra-lancamento-modal__center erp-devcompra-lancamento-modal__product-code">{{ $item['produto_codigo'] ?: '—' }}</td>
                                    <td class="erp-devcompra-lancamento-modal__product-description">{{ $item['produto_descricao'] ?: '—' }}</td>
                                    <td class="erp-devcompra-lancamento-modal__num">
                                        <span class="erp-devcompra-lancamento-modal__quantity-value">
                                            {{ number_format((float) ($item['qtd_comprada'] ?? 0), 3, ',', '.') }}
                                        </span>
                                    </td>
                                    <td class="erp-devcompra-lancamento-modal__num">
                                        @if ($editable)
                                            <input
                                                type="text"
                                                class="erp-devcompra-lancamento-modal__qty-input"
                                                value="{{ number_format((float) ($item['qtd'] ?? 0), 3, ',', '.') }}"
                                                wire:change="updateItemQtd({{ $index }}, $event.target.value)"
                                                inputmode="decimal"
                                                autocomplete="off"
                                            >
                                        @else
                                            {{ number_format((float) ($item['qtd'] ?? 0), 3, ',', '.') }}
                                        @endif
                                    </td>
                                    <td class="erp-devcompra-lancamento-modal__num">
                                        <span class="erp-devcompra-lancamento-modal__price-value">
                                            R$ {{ ErpMoney::formatBr((float) ($item['preco'] ?? 0)) }}
                                        </span>
                                    </td>
                                    <td class="erp-devcompra-lancamento-modal__num">
                                        <span class="erp-devcompra-lancamento-modal__total-value">
                                            R$ {{ ErpMoney::formatBr((float) ($item['total'] ?? 0)) }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="erp-lookup-modal__empty">
                                        Importe uma compra para carregar os itens.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="erp-devcompra-lancamento-modal__footer">
                    <span class="erp-devcompra-lancamento-modal__footer-label">TOTAL</span>
                    <span class="erp-devcompra-lancamento-modal__footer-value">
                        R$ {{ number_format((float) $this->formTotal, 2, ',', '.') }}
                    </span>
                </div>
            </div>
        </div>
    </div>
@endif

@if ($this->compraSelecionarModalOpen)
    @php
        $totalPages = max(1, (int) ceil($this->compraSelecionarTotal / $this->compraSelecionarPorPagina));
    @endphp

    <div
        class="erp-lookup-modal erp-devcompra-selecionar-compra-modal"
        wire:keydown.escape.window="closeCompraSelecionarModal"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeCompraSelecionarModal"></div>

        <div
            class="erp-lookup-modal__window erp-devcompra-selecionar-compra-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-devcompra-selecionar-compra-title"
            wire:click.stop
        >
            <div class="erp-lookup-modal__titlebar erp-devcompra-selecionar-compra-modal__titlebar">
                <span id="erp-devcompra-selecionar-compra-title">Selecionar compra para devolução</span>
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    wire:click="closeCompraSelecionarModal"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-devcompra-selecionar-compra-modal__body">
                <div class="erp-devcompra-selecionar-compra-modal__search">
                    <label for="erp-devcompra-selecionar-busca">Localizar</label>
                    <input
                        id="erp-devcompra-selecionar-busca"
                        type="search"
                        wire:model.live.debounce.300ms="compraSelecionarBusca"
                        placeholder="Número, nota, fornecedor ou chave da NF-e"
                        autocomplete="off"
                        autofocus
                    >
                    <span>{{ $this->compraSelecionarTotal }} compra(s)</span>
                </div>

                <div class="erp-devcompra-selecionar-compra-modal__table-wrap">
                    <table class="erp-devcompra-selecionar-compra-modal__table">
                        <thead>
                            <tr>
                                <th>Compra</th>
                                <th>Data</th>
                                <th>Nº Nota</th>
                                <th>Fornecedor</th>
                                <th>Situação</th>
                                <th class="is-money">Total</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->compraSelecionarResults as $compra)
                                <tr wire:key="devcompra-select-compra-{{ $compra['id'] }}">
                                    <td class="is-number">{{ ltrim($compra['numero'], '0') ?: '0' }}</td>
                                    <td>{{ $compra['data'] }}</td>
                                    <td>{{ $compra['numero_nota'] }}</td>
                                    <td class="is-fornecedor">{{ $compra['fornecedor'] }}</td>
                                    <td><span class="erp-devcompra-selecionar-compra-modal__status">{{ $compra['status'] }}</span></td>
                                    <td class="is-money">R$ {{ $compra['total'] }}</td>
                                    <td class="is-action">
                                        <button
                                            type="button"
                                            wire:click="selectCompraFromSelecionarModal({{ $compra['id'] }})"
                                        >Selecionar</button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="is-empty">
                                        Nenhuma compra encontrada.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="erp-devcompra-selecionar-compra-modal__footer">
                    <span>Página {{ $this->compraSelecionarPagina }} de {{ $totalPages }}</span>
                    <div>
                        <button
                            type="button"
                            wire:click="compraSelecionarPaginaAnterior"
                            @disabled($this->compraSelecionarPagina <= 1)
                        >← Anterior</button>
                        <button
                            type="button"
                            wire:click="compraSelecionarProximaPagina"
                            @disabled($this->compraSelecionarPagina >= $totalPages)
                        >Próxima →</button>
                        <button
                            type="button"
                            class="is-close"
                            wire:click="closeCompraSelecionarModal"
                        ><kbd>ESC</kbd> Fechar</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif
