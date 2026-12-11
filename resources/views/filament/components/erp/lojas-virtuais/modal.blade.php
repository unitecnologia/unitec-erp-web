@if ($this->showForm)
    @php
        $empresas = $this->empresaOptions();
        $tabelas = $this->priceTableOptions();
        $estoques = $this->estoqueOptions();
    @endphp
    <div
        class="erp-promo-modal erp-loja-virtual-modal"
        x-data
        x-on:keydown.escape.window="$wire.closeForm()"
        x-on:keydown.window="
            if ($event.key === 'F2') { $event.preventDefault(); $wire.saveLojaVirtual(); }
        "
    >
        <div class="erp-promo-modal__backdrop" wire:click="closeForm"></div>

        <div class="erp-promo-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="erp-loja-virtual-title">
            <div class="erp-promo-modal__titlebar">
                <span id="erp-loja-virtual-title">{{ $this->formId ? 'Alterar loja virtual' : 'Nova loja virtual' }}</span>
                <button type="button" class="erp-promo-modal__close" wire:click="closeForm" aria-label="Fechar">&times;</button>
            </div>

            <div class="erp-promo-modal__body">
                <section class="erp-loja-virtual-modal__header">
                    <label class="erp-promo-field erp-promo-field--wide">
                        <span>Nome</span>
                        <input type="text" wire:model="form.nome" maxlength="120" class="erp-promo-field__input" data-erp-uppercase autofocus>
                    </label>
                    @error('form.nome') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field erp-promo-field--wide">
                        <span>URL do site</span>
                        <input type="url" wire:model="form.url" maxlength="500" class="erp-promo-field__input" placeholder="https://...">
                    </label>
                    @error('form.url') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field">
                        <span>Empresa</span>
                        <select wire:model.live="form.empresa_id" class="erp-promo-field__input">
                            <option value="">— Selecione —</option>
                            @foreach ($empresas as $id => $nome)
                                <option value="{{ $id }}">{{ $nome }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.empresa_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field">
                        <span>Tabela de preços</span>
                        <select wire:model="form.price_table_id" class="erp-promo-field__input">
                            <option value="">Varejo (padrão)</option>
                            @foreach ($tabelas as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.price_table_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field">
                        <span>Estoque de origem</span>
                        <select wire:model="form.estoque_id" class="erp-promo-field__input">
                            <option value="">— Selecione —</option>
                            @foreach ($estoques as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.estoque_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field erp-promo-field--check">
                        <span>Ativa</span>
                        <input type="checkbox" wire:model="form.ativo">
                    </label>

                    <div class="erp-loja-virtual-modal__credencial">
                        <label class="erp-promo-field erp-promo-field--wide">
                            <span>Credencial {{ $this->formId && ! $this->credencialGeradaAgora ? '(deixe em branco para manter)' : '' }}</span>
                            <input
                                type="text"
                                wire:model="form.credencial_nova"
                                class="erp-promo-field__input"
                                autocomplete="off"
                                data-erp-allow-browser-hints="1"
                                @if ($this->formId && ! $this->credencialGeradaAgora) placeholder="••••••••••••" @endif
                            >
                        </label>
                        <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="gerarNovaCredencial">Gerar</button>
                        @error('form.credencial_nova') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror
                        @if ($this->credencialGeradaAgora)
                            <p class="erp-loja-virtual-modal__hint">Copie a credencial agora — ela fica cifrada no ERP e não será exibida novamente.</p>
                        @endif
                    </div>

                    @if (! empty($this->form['uuid']))
                        <p class="erp-loja-virtual-modal__uuid">UUID: <code>{{ $this->form['uuid'] }}</code></p>
                    @endif
                </section>

                <section class="erp-promo-modal__produtos">
                    <div class="erp-promo-modal__produtos-head">
                        <h3>Produtos publicados <small>({{ $this->catalogoPreviewCount }} ativos)</small></h3>
                        <div class="erp-promo-add">
                            <input
                                type="text"
                                class="erp-promo-field__input erp-promo-add__input"
                                placeholder="Código ou nome…"
                                wire:model.live.debounce.200ms="itemProdutoSearch"
                                wire:focus="abrirProdutoLookup"
                                wire:keydown.enter.prevent="confirmarInclusaoProduto($event.target.value)"
                                wire:keydown.arrow-down.prevent="moverProdutoSelecionado(1)"
                                wire:keydown.arrow-up.prevent="moverProdutoSelecionado(-1)"
                                autocomplete="off"
                                data-erp-uppercase
                            >
                            <button type="button" class="erp-promo-add__btn" wire:click="confirmarInclusaoProduto">+ Adicionar</button>
                        </div>
                    </div>

                    @if ($this->produtoLookupOpen && $this->produtoResults !== [])
                        <div class="erp-promo-lookup">
                            @foreach ($this->produtoResults as $i => $sug)
                                <button
                                    type="button"
                                    class="erp-promo-lookup__row {{ $this->produtoSelecionadoIndex === $i ? 'is-selected' : '' }}"
                                    wire:click="selecionarProdutoInclusao({{ (int) $sug['id'] }})"
                                >
                                    <span class="erp-promo-lookup__code">{{ $sug['codigo'] }}</span>
                                    <span class="erp-promo-lookup__name">{{ $sug['descricao'] }}</span>
                                    <span class="erp-promo-lookup__price">R$ {{ $sug['preco'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div class="erp-promo-grid-wrap">
                        <table class="erp-promo-grid">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th>Grupo</th>
                                    <th class="is-num">Preço</th>
                                    <th class="is-center">Publicar</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($this->itens as $index => $item)
                                    <tr class="{{ empty($item['ativo']) ? 'is-inactive' : '' }}">
                                        <td>
                                            <strong>{{ $item['codigo'] }}</strong>
                                            <span>{{ $item['descricao'] }}</span>
                                        </td>
                                        <td>{{ $item['grupo'] ?: '—' }}</td>
                                        <td class="is-num">{{ $item['preco'] }}</td>
                                        <td class="is-center">
                                            <input
                                                type="checkbox"
                                                @checked(! empty($item['ativo']))
                                                wire:click.prevent="toggleItemAtivo({{ $index }})"
                                            >
                                        </td>
                                        <td class="is-center">
                                            <button type="button" class="erp-promo-grid__remove" wire:click="removerItemLoja({{ $index }})" title="Remover">×</button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="erp-promo-grid__empty">Nenhum produto selecionado. O cadastro de produtos não é duplicado — apenas vinculado à loja.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <div class="erp-promo-modal__footer">
                <button type="button" class="erp-promo-modal__btn" wire:click="closeForm">Cancelar</button>
                <button type="button" class="erp-promo-modal__btn erp-promo-modal__btn--primary" wire:click="saveLojaVirtual"><kbd>F2</kbd> Salvar</button>
            </div>
        </div>
    </div>
@endif
