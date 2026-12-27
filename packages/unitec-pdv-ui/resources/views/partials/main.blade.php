{{--
    Miolo compartilhado da tela do PDV (header + corpo + toolbar + rodapé).
    FONTE ÚNICA: incluído tanto pelo PDV do ERP quanto pelo PDV offline via
    @include('pdvui::partials.main'). Depende de propriedades/métodos expostos
    pelo componente ($this->...) — no ERP pela página Filament, no offline pelo
    trait Unitec\PdvUi\Concerns\ProvidesPdvScreenDefaults.
--}}
<div
    class="erp-pdv__header"
    data-marquee="{{ filled($this->pdvMarqueeTexto) ? '1' : '0' }}"
    data-venda-andamento="{{ count($this->cupomItens) > 0 ? '1' : '0' }}"
>
    {{-- Padrão: título do caixa. Após 30s parado e sem venda, o JS troca pelo letreiro. --}}
    <h1 class="erp-pdv__title">{{ $this->caixaTitulo }}</h1>

    @if (filled($this->pdvMarqueeTexto))
        <div class="erp-pdv__marquee" aria-hidden="true">
            <div class="erp-pdv__marquee-track">
                <span class="erp-pdv__title erp-pdv__marquee-text">{{ $this->pdvMarqueeTexto }}</span>
                <span class="erp-pdv__title erp-pdv__marquee-text">{{ $this->pdvMarqueeTexto }}</span>
            </div>
        </div>
    @endif
</div>

<?php $pdvMesasPainelView = (bool) ($this->pdvExibeMesas ?? false) && view()->exists('filament.components.erp.pdv.mesas.painel'); ?>
<div @class(['erp-pdv__body', 'erp-pdv__body--mesas' => $pdvMesasPainelView])>
    <section class="erp-pdv__main-panel">
        <div class="erp-pdv__grid-wrap" id="erp-pdv-grid-wrap">
            @if ($this->pdvEmConsulta && $this->pdvSearchResults !== [])
                <table class="erp-pdv__grid erp-pdv__grid--consulta">
                    <colgroup>
                        <col class="erp-pdv__col-codigo">
                        <col class="erp-pdv__col-descricao">
                        <col class="erp-pdv__col-preco">
                        <col class="erp-pdv__col-qtd">
                        <col class="erp-pdv__col-und">
                        <col class="erp-pdv__col-local">
                    </colgroup>
                    <thead>
                        <tr>
                            <th>Código</th>
                            <th>Descrição</th>
                            <th class="erp-pdv__grid-col-num">Preço</th>
                            <th class="erp-pdv__grid-col-num">Estoque</th>
                            <th class="erp-pdv__grid-col-center">Und</th>
                            <th>Local</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->pdvSearchResults as $index => $produto)
                            <tr
                                wire:click="selectSearchResult({{ $index }})"
                                wire:dblclick="addSearchResultToCupom({{ $index }})"
                                wire:key="pdv-search-{{ $produto['product_id'] ?? $index }}"
                                id="erp-pdv-search-row-{{ $index }}"
                                data-index="{{ $index }}"
                                data-descricao="{{ $produto['descricao'] ?? '' }}"
                                data-foto-url="{{ $produto['foto_url'] ?? '' }}"
                                @class([
                                    'erp-pdv__grid-row',
                                    'erp-pdv__grid-row--selected' => $this->selectedSearchIndex === $index,
                                ])
                            >
                                <td class="erp-pdv__grid-col-codigo">{{ $produto['codigo'] ?? '—' }}</td>
                                <td class="erp-pdv__grid-col-descricao">{{ $produto['descricao'] ?? '—' }}</td>
                                <td class="erp-pdv__grid-col-num">{{ number_format((float) ($produto['preco'] ?? 0), 2, ',', '') }}</td>
                                <td class="erp-pdv__grid-col-num">
                                    @php $estoque = (float) ($produto['estoque'] ?? 0); @endphp
                                    {{ fmod($estoque, 1.0) === 0.0 ? (int) $estoque : number_format($estoque, 3, ',', '') }}
                                </td>
                                <td class="erp-pdv__grid-col-center">{{ $produto['unidade'] ?? 'UN' }}</td>
                                <td class="erp-pdv__grid-col-descricao">{{ $produto['localizacao'] ?? '' }}</td>
                            </tr>
                        @empty
                            <tr class="erp-pdv__grid-empty">
                                <td colspan="6">Nenhum produto encontrado.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($this->pdvHotPathEnabled ?? false)
                <livewire:erp.pdv-hot-path
                    :caixa-aberto="(bool) ($this->caixaAberto ?? false)"
                    wire:key="erp-pdv-hot-path-{{ $this->caixaSessaoId ?? 0 }}"
                />
            @else
                <table class="erp-pdv__grid erp-pdv__grid--cupom">
                    <colgroup>
                        <col class="erp-pdv__col-excluir">
                        <col class="erp-pdv__col-item">
                        <col class="erp-pdv__col-codigo">
                        <col class="erp-pdv__col-barras">
                        <col class="erp-pdv__col-descricao">
                        <col class="erp-pdv__col-qtd">
                        <col class="erp-pdv__col-und">
                        <col class="erp-pdv__col-preco">
                        <col class="erp-pdv__col-total">
                        @if (method_exists($this, 'openDescontoDoItemNaGrade'))
                            <col class="erp-pdv__col-desconto-item">
                        @endif
                    </colgroup>
                    <thead>
                        <tr>
                            <th class="erp-pdv__grid-col-center erp-pdv__th-excluir" aria-label="Excluir"></th>
                            <th class="erp-pdv__grid-col-center">Item</th>
                            <th>Código</th>
                            <th>Cód. Barras</th>
                            <th>Descrição</th>
                            <th class="erp-pdv__grid-col-center">Qtd</th>
                            <th class="erp-pdv__grid-col-center">Und.</th>
                            <th class="erp-pdv__grid-col-num">Preço R$</th>
                            <th class="erp-pdv__grid-col-num">Total R$</th>
                            @if (method_exists($this, 'openDescontoDoItemNaGrade'))
                                <th class="erp-pdv__grid-col-center erp-pdv__th-desconto-item" aria-label="Desconto"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse (array_reverse($this->cupomItens, true) as $index => $item)
                            <tr
                                wire:click="selectCupomItem({{ $index }})"
                                wire:key="pdv-item-{{ $index }}-{{ $item['product_id'] ?? $index }}"
                                id="erp-pdv-cupom-row-{{ $index }}"
                                @class([
                                    'erp-pdv__grid-row',
                                    'erp-pdv__grid-row--selected' => $this->pdvMostrarDetalheItem && $this->selectedCupomIndex === $index,
                                    'erp-pdv__grid-row--ultimo' => $this->lastLancadoCupomIndex === $index,
                                ])
                            >
                                <td class="erp-pdv__grid-col-center erp-pdv__td-excluir">
                                    <button
                                        type="button"
                                        class="erp-pdv__item-del"
                                        wire:click.stop="requestExcluirCupomItem({{ $index }})"
                                        title="Excluir item"
                                        aria-label="Excluir item {{ $index + 1 }}"
                                    >
                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <polyline points="3 6 5 6 21 6"/>
                                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>
                                            <path d="M10 11v6M14 11v6"/>
                                            <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>
                                        </svg>
                                    </button>
                                </td>
                                <td class="erp-pdv__grid-col-center">{{ $index + 1 }}</td>
                                <td class="erp-pdv__grid-col-codigo">{{ $item['codigo'] ?? '—' }}</td>
                                <td class="erp-pdv__grid-col-barras">{{ ($item['codigo_barras'] ?? '') !== '' ? $item['codigo_barras'] : '—' }}</td>
                                <td class="erp-pdv__grid-col-descricao">{{ $item['descricao'] ?? '—' }}</td>
                                <td class="erp-pdv__grid-col-center">{{ $this->formatCupomQuantidade((float) ($item['quantidade'] ?? 0)) }}</td>
                                <td class="erp-pdv__grid-col-center">{{ $item['unidade'] ?? 'UN' }}</td>
                                <td class="erp-pdv__grid-col-num">
                                    <span class="erp-pdv__preco-base">{{ number_format((float) ($item['preco_base'] ?? $item['preco'] ?? 0), 2, ',', '') }}</span>
                                    @if (($item['desconto'] ?? 0) > 0)
                                        <span class="erp-pdv__preco-dif erp-pdv__preco-dif--desconto">-{{ number_format((float) $item['desconto'], 2, ',', '') }}</span>
                                    @elseif (($item['acrescimo'] ?? 0) > 0)
                                        <span class="erp-pdv__preco-dif erp-pdv__preco-dif--acrescimo">+{{ number_format((float) $item['acrescimo'], 2, ',', '') }}</span>
                                    @endif
                                </td>
                                <td class="erp-pdv__grid-col-num">{{ number_format((float) ($item['total'] ?? 0), 2, ',', '') }}</td>
                                @if (method_exists($this, 'openDescontoDoItemNaGrade'))
                                    <td class="erp-pdv__grid-col-center erp-pdv__td-desconto-item">
                                        <button
                                            type="button"
                                            class="erp-pdv__item-pct"
                                            wire:click.stop="openDescontoDoItemNaGrade({{ $index }})"
                                            title="Desconto / Acréscimo"
                                            aria-label="Desconto do item {{ $index + 1 }}"
                                        >%</button>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr class="erp-pdv__grid-empty">
                                <td colspan="{{ method_exists($this, 'openDescontoDoItemNaGrade') ? 10 : 9 }}">&nbsp;</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
        </div>

        <div class="erp-pdv__product-line" id="erp-pdv-product-name" aria-live="polite">{{ $this->pdvPreviewProductName }}</div>
    </section>

    <aside class="erp-pdv__side-panel">
        @php($pdvLogoEmpresaUrl = method_exists($this, 'pdvLogoEmpresaUrl') ? $this->pdvLogoEmpresaUrl() : null)
        <div
            class="erp-pdv__product-photo"
            aria-label="Foto do produto"
            data-erp-pdv-product-photo
            @if ($pdvLogoEmpresaUrl) style="--erp-pdv-logo: url('{{ $pdvLogoEmpresaUrl }}')" @endif
        >
            @if ($this->pdvPreviewFotoUrl)
                <img
                    src="{{ $this->pdvPreviewFotoUrl }}"
                    alt="Foto do produto"
                    class="erp-pdv__product-photo-img"
                    wire:key="pdv-product-foto-{{ md5($this->pdvPreviewFotoUrl) }}"
                >
            @endif
        </div>

        <div class="erp-pdv__ultimo-troco" aria-label="Resumo da última venda finalizada">
            <span class="erp-pdv__ultimo-troco-heading">ÚLTIMA VENDA</span>
            <span class="erp-pdv__ultimo-troco-sep" aria-hidden="true">|</span>
            <span class="erp-pdv__ultimo-troco-part erp-pdv__ultimo-troco-part--minor">
                <span class="erp-pdv__ultimo-troco-k">VENDA</span>
                <span class="erp-pdv__ultimo-troco-v">{{ $this->pdvUltimoVendaTotal }}</span>
            </span>
            <span class="erp-pdv__ultimo-troco-sep" aria-hidden="true">|</span>
            <span class="erp-pdv__ultimo-troco-part erp-pdv__ultimo-troco-part--minor">
                <span class="erp-pdv__ultimo-troco-k">REC. DINHEIRO</span>
                <span class="erp-pdv__ultimo-troco-v">{{ $this->pdvUltimoRecebido }}</span>
            </span>
            <span class="erp-pdv__ultimo-troco-sep" aria-hidden="true">|</span>
            <span class="erp-pdv__ultimo-troco-part">
                <span class="erp-pdv__ultimo-troco-k">TROCO</span>
                <span class="erp-pdv__ultimo-troco-v erp-pdv__ultimo-troco-v--troco">{{ $this->pdvUltimoTroco }}</span>
            </span>
        </div>

        <div class="erp-pdv__search-box erp-pdv__codigo-box">
            <div class="erp-pdv__search-header" wire:ignore>
                <label class="erp-pdv__search-legend" for="erp-pdv-search">
                    CÓDIGO: <span id="erp-pdv-codigo-tipo-label">BARRAS</span>
                </label>
                <button
                    type="button"
                    id="erp-pdv-codigo-tipo-btn"
                    class="erp-pdv__search-mode-btn"
                    onclick="window.cyclePdvTipoCodigo?.()"
                    title="Alternar tipo de pesquisa (Insert): BARRAS → REFERÊNCIA → CÓDIGO INTERNO"
                    tabindex="-1"
                    data-erp-pdv-clickable
                >
                    <kbd>Insert</kbd> Alterar
                </button>
            </div>
            {{-- wire:ignore: Livewire não remonta o input após lançar item (mantém foco/caret). --}}
            <div
                class="erp-pdv__search-field"
                wire:ignore
                x-on:erp-pdv-acesso-rapido-consumir-codigo.window="
                    const detail = $event.detail ?? {};
                    const capturado = String(
                        detail.codigoCampo ?? window.__erpPdvArCodigoCapturado ?? ''
                    );
                    const atual = $refs.codigo ? String($refs.codigo.value) : String(q ?? '');
                    if (atual === capturado) {
                        q = '';
                        if ($refs.codigo) {
                            $refs.codigo.value = '';
                        }
                    } else if (atual !== '') {
                        window.__erpPdvArPreserveLocalCodigo = true;
                    }
                    window.__erpPdvArPendingOpen = false;
                    window.__erpPdvArCodigoCapturado = null;
                "
                x-data="{
                    q: '',
                    focusCodigo() {
                        const el = this.$refs.codigo;
                        if (! el || el.disabled) {
                            return;
                        }
                        try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); }
                        try {
                            const n = el.value.length;
                            el.setSelectionRange(n, n);
                        } catch (e) {}
                    },
                    looksLikeDescription(value) {
                        return /[A-Za-zÀ-ÿ]/.test(String(value ?? ''));
                    },
                    isReferenciaPrefix(value) {
                        return /^\s*=/.test(String(value ?? ''));
                    },
                    shouldLiveSyncSearch(value) {
                        const v = String(value ?? '');
                        if (v === '') {
                            return true;
                        }
                        if (window.getPdvTipoCodigo?.() === 'referencia') {
                            return false;
                        }
                        // =ref (também alfanumérica) e numérico puro: só Enter/HotPath.
                        if (this.isReferenciaPrefix(v) || ! this.looksLikeDescription(v)) {
                            return false;
                        }
                        return true;
                    },
                    syncDescriptionSearch() {
                        const value = String(this.$refs.codigo ? this.$refs.codigo.value : (this.q ?? ''));
                        this.q = value;
                        if (! this.shouldLiveSyncSearch(value)) {
                            return;
                        }
                        if (this.$wire && typeof this.$wire.set === 'function') {
                            this.$wire.set('pdvSearch', value);
                        }
                    },
                    onEnter() {
                        const input = this.$refs.codigo;
                        const codigo = String(input ? input.value : (this.q || '')).trim();
                        if (input) {
                            input.value = '';
                        }
                        this.q = '';
                        this.focusCodigo();
                        if (! codigo) {
                            window.enqueuePdvScan?.('', { allowEmpty: true });
                            return;
                        }
                        // Lista de descrição aberta: lança o selecionado por product_id
                        // (sem HotPath/lookup exato). Código/barras/= seguem o bip.
                        const consulta = document.querySelector('#erp-pdv-grid-wrap .erp-pdv__grid--consulta');
                        if (
                            consulta
                            && window.getPdvTipoCodigo?.() !== 'referencia'
                            && this.looksLikeDescription(codigo)
                            && ! this.isReferenciaPrefix(codigo)
                            && ! codigo.includes('*')
                            && this.$wire
                            && typeof this.$wire.beginLaunchFromSearch === 'function'
                        ) {
                            const selected = consulta.querySelector('.erp-pdv__grid-row--selected');
                            let index = selected
                                ? Number.parseInt(String(selected.dataset.index ?? '0'), 10)
                                : 0;
                            if (! Number.isFinite(index) || index < 0) {
                                index = 0;
                            }
                            this.$wire.beginLaunchFromSearch(index);
                            return;
                        }
                        window.enqueuePdvScan?.(codigo);
                    },
                    init() {
                        const onRefocus = () => this.focusCodigo();
                        window.addEventListener('erp-pdv-refocus-search', onRefocus);
                        this._erpPdvSearchCleanup = () => {
                            window.removeEventListener('erp-pdv-refocus-search', onRefocus);
                        };
                        if (this.$wire && typeof this.$wire.$watch === 'function') {
                            this.$wire.$watch('pdvSearch', (value) => {
                                const next = String(value ?? '');
                                // Espelha limpeza/descrição. Não sobrescreve =ref nem numérico local.
                                if (next !== '' && ! this.shouldLiveSyncSearch(next)) {
                                    return;
                                }
                                if (next === '') {
                                    if (window.__erpPdvArPreserveLocalCodigo) {
                                        window.__erpPdvArPreserveLocalCodigo = false;
                                        return;
                                    }
                                    const capturado = window.__erpPdvArCodigoCapturado;
                                    const atual = String(this.$refs.codigo ? this.$refs.codigo.value : (this.q ?? ''));
                                    if (capturado != null && atual !== String(capturado)) {
                                        return;
                                    }
                                }
                                if (this.q === next) {
                                    return;
                                }
                                this.q = next;
                                if (this.$refs.codigo) {
                                    this.$refs.codigo.value = next;
                                }
                            });
                        }
                    },
                    destroy() {
                        this._erpPdvSearchCleanup?.();
                    },
                }"
            >
                <input
                    x-ref="codigo"
                    id="erp-pdv-search"
                    type="text"
                    class="erp-pdv__search-input"
                    x-model="q"
                    x-bind:disabled="! $wire.caixaAberto"
                    x-on:input="syncDescriptionSearch()"
                    x-on:keydown.enter.prevent="onEnter()"
                    data-erp-uppercase
                    data-erp-pdv-clickable
                    autocomplete="off"
                >
            </div>
        </div>

        <div class="erp-pdv__totals">
            @if ($this->pdvShowLaunchFields)
                <div @class([
                    'erp-pdv__total-box',
                    'erp-pdv__total-box--active' => $this->pdvLaunchStep === 'qtd',
                ])>
                    <span class="erp-pdv__total-label">Qtde</span>
                    <input
                        id="erp-pdv-launch-qtd"
                        type="text"
                        wire:model="pdvLaunchQtd"
                        wire:keydown.enter.prevent="handlePdvLaunchQtdEnter($event.target.dataset.erpPdvLaunchLocal === '1')"
                        data-erp-pdv-launch-foco-local="{{ $this->pdvLaunchQtdFocoLocal ? '1' : '0' }}"
                        class="erp-pdv__total-input"
                        data-mask="quantity3"
                        @readonly($this->pdvLaunchStep !== 'qtd')
                        autocomplete="off"
                    >
                </div>
                <div @class([
                    'erp-pdv__total-box',
                    'erp-pdv__total-box--active' => $this->pdvLaunchStep === 'preco',
                ])>
                    <span class="erp-pdv__total-label">Preço</span>
                    <input
                        id="erp-pdv-launch-preco"
                        type="text"
                        wire:model.blur="pdvLaunchPreco"
                        wire:keydown.enter.prevent="handlePdvLaunchPrecoEnter($event.target.value)"
                        class="erp-pdv__total-input"
                        data-mask="money-br"
                        data-erp-pdv-money-input="1"
                        inputmode="decimal"
                        @readonly($this->pdvLaunchStep !== 'preco')
                        autocomplete="off"
                    >
                </div>
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Subtotal</span>
                    <span class="erp-pdv__total-value" id="erp-pdv-launch-subtotal">{{ $this->pdvLaunchItemTotal }}</span>
                </div>
            @elseif ($this->pdvMostrarDetalheItem)
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Qtde</span>
                    <span class="erp-pdv__total-value">{{ $this->cupomItemQtd }}</span>
                </div>
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Preço</span>
                    <span class="erp-pdv__total-value">{{ $this->cupomItemPreco }}</span>
                </div>
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Subtotal</span>
                    <span class="erp-pdv__total-value">{{ $this->cupomItemTotal }}</span>
                </div>
            @elseif (filled($this->pdvFlashQtd))
                <div class="erp-pdv__total-box erp-pdv__total-box--flash">
                    <span class="erp-pdv__total-label">Qtde</span>
                    <span class="erp-pdv__total-value">{{ $this->pdvFlashQtd }}</span>
                </div>
                <div class="erp-pdv__total-box erp-pdv__total-box--flash">
                    <span class="erp-pdv__total-label">Preço</span>
                    <span class="erp-pdv__total-value">{{ $this->pdvFlashPreco }}</span>
                </div>
                <div class="erp-pdv__total-box erp-pdv__total-box--flash">
                    <span class="erp-pdv__total-label">Subtotal</span>
                    <span class="erp-pdv__total-value">{{ $this->pdvFlashTotal }}</span>
                </div>
            @else
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Qtde</span>
                    <span class="erp-pdv__total-value">0</span>
                </div>
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Preço</span>
                    <span class="erp-pdv__total-value">0,00</span>
                </div>
                <div class="erp-pdv__total-box">
                    <span class="erp-pdv__total-label">Subtotal</span>
                    <span class="erp-pdv__total-value">0,00</span>
                </div>
            @endif
        </div>

        <div class="erp-pdv__total-box erp-pdv__total-box--grand">
            <span class="erp-pdv__total-label">Total</span>
            <span class="erp-pdv__total-value">{{ $this->cupomTotal }}</span>
        </div>
    </aside>

    {{-- Painel Mesas (só ERP, terminal com flag Mesas). Fica após o painel lateral no DOM; o CSS o posiciona à esquerda. --}}
    @if ($pdvMesasPainelView)
        @include('filament.components.erp.pdv.mesas.painel')
    @endif
</div>

<div class="erp-pdv__toolbar">
    <div class="erp-pdv__toolbar-start">
        <button type="button" wire:click="handlePdvEscape" class="erp-pdv__tool-btn erp-pdv__tool-btn--exit">
            @include('pdvui::partials.tool-icon', ['name' => 'exit'])
            <kbd class="erp-pdv__tool-fn">ESC</kbd>
            <span class="erp-pdv__tool-label">Sair</span>
        </button>
    </div>

    <div class="erp-pdv__toolbar-brand" aria-hidden="true">
        <img
            src="{{ asset('img/erp/brand/unitecnologia-logo-branca.png') }}"
            alt=""
            class="erp-pdv__toolbar-logo"
            decoding="async"
        >
    </div>

    @php($caixaAberto = (bool) ($this->caixaAberto ?? false))
    <div class="erp-pdv__toolbar-actions">
        <button type="button" wire:click="openMenuFiscal" class="erp-pdv__tool-btn" title="Menu Fiscal">
            @include('pdvui::partials.tool-icon', ['name' => 'menu-fiscal'])
            <span class="erp-pdv__tool-label">Menu Fiscal</span>
        </button>
        <button type="button" wire:click="openImportarModal" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'import'])
            <kbd class="erp-pdv__tool-fn">F5</kbd>
            <span class="erp-pdv__tool-label">Importar</span>
        </button>
        <button type="button" wire:click="cancelarCupom" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'cancel'])
            <kbd class="erp-pdv__tool-fn">F6</kbd>
            <span class="erp-pdv__tool-label">Cancela</span>
        </button>
        <button type="button" wire:click="openFinalizarVenda" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'finish'])
            <kbd class="erp-pdv__tool-fn">F7</kbd>
            <span class="erp-pdv__tool-label">Finaliza</span>
        </button>
        <button type="button" wire:click="openSuspenderVendaModal" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'pause'])
            <span class="erp-pdv__tool-label erp-pdv__tool-label--tight">Suspender venda</span>
        </button>
        <button type="button" wire:click="openVendasEsperaModal" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'import'])
            <span class="erp-pdv__tool-label erp-pdv__tool-label--tight">Recuperar venda</span>
        </button>
        <button
            type="button"
            @if (method_exists($this, 'openPdvAcessoRapidoComCodigo'))
                x-data
                x-on:click.prevent="$wire.openPdvAcessoRapidoComCodigo(document.getElementById('erp-pdv-search')?.value ?? '', window.nextPdvAcessoRapidoOpenToken?.() ?? 0)"
            @else
                wire:click="openPdvModal('acesso_rapido')"
            @endif
            class="erp-pdv__tool-btn"
            @disabled(! $caixaAberto)
            title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}"
        >
            @include('pdvui::partials.tool-icon', ['name' => 'acesso-rapido'])
            <kbd class="erp-pdv__tool-fn">F3</kbd>
            <span class="erp-pdv__tool-label erp-pdv__tool-label--tight">Acesso Rápido</span>
        </button>
        <button type="button" wire:click="openBuscaPrecoModal" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'busca-preco'])
            <kbd class="erp-pdv__tool-fn">Ctrl+L</kbd>
            <span class="erp-pdv__tool-label">Busca Preço</span>
        </button>
        <button type="button" wire:click="openPdvModal('sangria')" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'sangria'])
            <kbd class="erp-pdv__tool-fn">F9</kbd>
            <span class="erp-pdv__tool-label">Sangria</span>
        </button>
        <button type="button" wire:click="openPdvModal('suprimento')" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'suprimento'])
            <kbd class="erp-pdv__tool-fn">F10</kbd>
            <span class="erp-pdv__tool-label">Suprimento</span>
        </button>
        <button type="button" wire:click="openPersonOverlay" class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'cliente'])
            <span class="erp-pdv__tool-label erp-pdv__tool-label--tight">Cad. Clientes</span>
        </button>
        <button type="button" @if (! empty($this->productOverlayUrl ?? null)) data-erp-pdv-open-product @else wire:click="openProductOverlay" @endif class="erp-pdv__tool-btn" @disabled(! $caixaAberto) title="{{ $caixaAberto ? '' : 'Abra o caixa (F2) para usar' }}">
            @include('pdvui::partials.tool-icon', ['name' => 'produto'])
            <span class="erp-pdv__tool-label">Cad. Produto</span>
        </button>
        <button
            type="button"
            wire:click="openPdvModal('options')"
            class="erp-pdv__tool-btn erp-pdv__tool-btn--options"
            id="erp-pdv-options-btn"
        >
            @include('pdvui::partials.tool-icon', ['name' => 'options'])
            <kbd class="erp-pdv__tool-fn">F1</kbd>
            <span class="erp-pdv__tool-label">Opções</span>
        </button>
    </div>
</div>

<footer class="erp-pdv__status">
    <span class="erp-pdv__status-empresa" title="{{ $this->pdvStatusBar['empresa'] ?? '—' }}">
        Empresa: {{ $this->pdvStatusBar['empresa'] ?? '—' }}
    </span>
    <span>Usuário: {{ $this->pdvStatusBar['usuario'] }}</span>
    <span title="Use F2 ou Opções para abrir/fechar o caixa">
        Caixa: {{ $this->pdvStatusBar['caixa'] ?? ($this->pdvStatusBar['conta'] ?? '—') }}
    </span>
    @if (! empty($this->pdvStatusBar['vendedor_editavel']))
        <span
            class="erp-pdv__status-action"
            role="button"
            tabindex="0"
            wire:click="openStatusVendedorModal"
            wire:keydown.enter.prevent="openStatusVendedorModal"
            title="Alterar vendedor da venda"
        >Vendedor: {{ $this->pdvStatusBar['vendedor'] ?? '—' }}</span>
    @else
        <span title="Abra o caixa para alterar o vendedor">
            Vendedor: {{ $this->pdvStatusBar['vendedor'] ?? '—' }}
        </span>
    @endif
    @if (! empty($this->pdvStatusBar['estoque_editavel']))
        <span
            class="erp-pdv__status-action"
            role="button"
            tabindex="0"
            wire:click="openStatusEstoqueModal"
            wire:keydown.enter.prevent="openStatusEstoqueModal"
            title="Alterar estoque da venda"
        >Estoque: {{ $this->pdvStatusBar['estoque'] ?? '—' }}</span>
    @else
        <span title="{{ $this->caixaAberto ? 'Estoque bloqueado com itens no cupom' : 'Abra o caixa para alterar o estoque' }}">
            Estoque: {{ $this->pdvStatusBar['estoque'] ?? '—' }}
        </span>
    @endif
    @if (! empty($this->pdvStatusBar['tabela_editavel']))
        <span
            class="erp-pdv__status-action"
            role="button"
            tabindex="0"
            wire:click="openTabelaPrecoModal"
            wire:keydown.enter.prevent="openTabelaPrecoModal"
            title="Alterar tabela de preço"
        >Tabela: {{ $this->pdvStatusBar['tabela_preco'] ?? '—' }}</span>
    @else
        <span title="{{ $this->pdvHabilitarTabelaPreco ? 'Abra o caixa para alterar a tabela' : 'Tabela de preço desabilitada nos parâmetros' }}">
            Tabela: {{ $this->pdvStatusBar['tabela_preco'] ?? '—' }}
        </span>
    @endif
    <span id="erp-pdv-status-clock">Data/Hora: {{ $this->pdvStatusBar['data_hora'] }}</span>
    <span class="erp-pdv__status-keys" aria-label="Indicadores do teclado">
        <span id="erp-pdv-status-caps" class="erp-pdv__status-key erp-pdv__status-key--off" aria-pressed="false" title="Caps Lock">CAPS</span>
        <span id="erp-pdv-status-num" class="erp-pdv__status-key erp-pdv__status-key--off" aria-pressed="false" title="Num Lock">NUM</span>
    </span>
</footer>
