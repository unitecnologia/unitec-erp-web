@php
    $totalLiquido = $this->totalLiquido();
    $restante = $this->valorRestante();
    $troco = $this->troco();
    $ajusteBase = round(array_sum(array_map(
        static fn (array $i): float => (float) ($i['total'] ?? 0),
        $this->itens,
    )), 2);
    $davTitulo = $this->davNumero
        ? 'Forma de Pagamento — DAV '.$this->davNumero
        : 'Forma de Pagamento';
@endphp

<div
    class="erp-pdv-modal erp-pdv-modal--centered erp-pdv-modal--payment erp-fv-fin"
    role="dialog"
    aria-modal="true"
    aria-labelledby="erp-fv-fin-title"
    x-data
    x-on:keydown.window.capture="
        if (window.__erpFvFinClosing || window.__erpFvConcluirLock) return;
        if ($wire.etapa !== 'finalizacao') return;
        if ($wire.gravando) return;
        if ($wire.finalizarCartaoCanhotoAberta) return;
        if ($wire.fvTabelaPrazoConsulta) return;
        if ($wire.fvTransporteModalOpen) return;
        const t = $event.target;
        if (
            t?.id === 'erp-fv-fin-cliente'
            || t?.id === 'erp-fv-finalizar-cpf'
            || t?.id === 'erp-fv-finalizar-informacoes'
            || t?.closest?.('[data-erp-dividir-conta]')
        ) return;
        if ($event.ctrlKey || $event.altKey || $event.metaKey) return;
        const k = ($event.key || '').toUpperCase();
        const inValor = typeof t?.id === 'string' && t.id.startsWith('erp-fv-finalizar-valor-');
        const inAjuste = !! t?.dataset?.erpFvAjuste && !! t?.closest?.('.erp-fv-fin__ajuste');
        const inNumeric = inValor || inAjuste;
        if (! /^[A-Z]$/.test(k) && ! /^F([1-9]|1[0-2])$/.test(k)) return;
        if (inNumeric && /^[A-Z]$/.test(k)) {
            $event.preventDefault();
        }
        const atalhos = Array.from(document.querySelectorAll('.erp-fv-fin .erp-pdv-finalizar__kbd'))
            .map((el) => (el.textContent || '').trim().toUpperCase())
            .filter((v) => /^[A-Z]$/.test(v) || /^F([1-9]|1[0-2])$/.test(v));
        if (! atalhos.includes(k)) return;
        if ($event.repeat) return;
        $event.preventDefault();
        $event.stopPropagation();
        if (inAjuste) {
            window.erpFvRecalcAjusteLocal?.(t.dataset.erpFvAjuste, { forceRebalance: true });
        } else if (inValor && t && window.ErpMasks?.finalizeMaskValue) {
            t.value = window.ErpMasks.finalizeMaskValue(t);
            window.ErpMasks.apply?.(t, { sync: false });
        }
        window.erpFvSelectPagamentoByAtalhoLocal?.(k, $wire);
    "
    x-on:erp-fv-focus-pagamento.window="
        const d = $event.detail?.[0] ?? $event.detail ?? {};
        const epoch = window.__erpFvPayNav?.focusEpoch ?? 0;
        $nextTick(() => {
            // Resposta Livewire atrasada não pode roubar foco após navegação local / Concluir.
            if ((window.__erpFvPayNav?.focusEpoch ?? 0) !== epoch) return;
            if (window.__erpFvPayNav?.concluirFocused) return;
            window.erpFvApplyPagamentoSelection?.(Number(d.index ?? 0), {
                focus: true,
                fromServer: true,
                valor: d.valor ?? null,
            });
        })
    "
    x-on:erp-fv-focus-finalizar-ok.window="
        $nextTick(() => {
            window.erpFvFocusConcluirBtn?.();
        })
    "
    x-on:erp-fv-focus-finalizar-parcelas.window="
        $nextTick(() => {
            // skipRender não remonta HTML: Alpine x-show + sync local dos inputs.
            const overlay = document.querySelector('.erp-fv-fin .erp-pdv-parcelas-overlay');
            if (overlay && $wire.fvTabelaPrazoConsulta) {
                overlay.removeAttribute('x-cloak');
                if (window.getComputedStyle(overlay).display === 'none') {
                    overlay.style.display = 'flex';
                }
            }
            const qtd = document.getElementById('erp-fv-parcelas-qtd');
            const intervalo = document.getElementById('erp-fv-parcelas-intervalo');
            const total = document.getElementById('erp-fv-parcelas-total');
            if (qtd && $wire.fvParcelasQtd != null) qtd.value = String($wire.fvParcelasQtd);
            if (intervalo && $wire.fvParcelasIntervalo != null) intervalo.value = String($wire.fvParcelasIntervalo);
            if (total && $wire.fvParcelasModalTotal != null) total.value = String($wire.fvParcelasModalTotal);
            qtd?.focus();
            qtd?.select?.();
        })
    "
    x-on:erp-fv-focus-finalizar-tabelas-predefinidas.window="
        $nextTick(() => {
            document.querySelector('#erp-fv-parcelas-tabelas .erp-pdv__grid-row--selected')
                ?.scrollIntoView({ block: 'nearest' });
        })
    "
    x-on:erp-pdv-focus-finalizar-cartao-canhoto.window="
        $nextTick(() => {
            // skipRender: overlay já no DOM (x-show); força visível e foca NSU.
            const overlay = document.querySelector('.erp-fv-fin .erp-pdv-canhoto-overlay');
            if (overlay && $wire.finalizarCartaoCanhotoAberta) {
                overlay.removeAttribute('x-cloak');
                if (window.getComputedStyle(overlay).display === 'none') {
                    overlay.style.display = 'flex';
                }
            }
            const total = document.getElementById('erp-fv-canhoto-total');
            if (total && $wire.fvCanhotoTotalLabel != null) total.value = String($wire.fvCanhotoTotalLabel);
            const el = document.getElementById('erp-fv-canhoto-nsu');
            el?.focus();
            el?.select?.();
        })
    "
    x-on:erp-fv-sync-fin-apos-repasse-cartao.window="
        $nextTick(() => window.erpFvSyncFinAposRepasseCartao?.($event.detail))
    "
    x-on:erp-fv-scroll-cliente-sugestao.window="
        $nextTick(() => {
            document.getElementById('erp-fv-fin-cliente-sug-' + ($event.detail.index ?? 0))?.scrollIntoView({ block: 'nearest' });
        })
    "
>
    <div
        class="erp-pdv-modal__backdrop"
        x-on:click.prevent="window.erpFvFecharFinalizacaoInstantaneo?.($wire)"
    ></div>

    <div class="erp-pdv-modal__window erp-pdv-modal__window--finalizar">
        <header class="erp-pdv-modal__header erp-pdv-modal__header--with-close">
            <h2 id="erp-fv-fin-title">{{ $davTitulo }}</h2>
            <button
                type="button"
                class="erp-pdv-modal__close"
                title="Fechar"
                x-on:click.prevent="window.erpFvFecharFinalizacaoInstantaneo?.($wire)"
            >✕</button>
        </header>

        <div class="erp-pdv-finalizar">
            <div class="erp-pdv-finalizar__top erp-fv-fin__top">
                <div class="erp-fv-fin__cliente-row">
                    <label
                        class="erp-pdv-finalizar__field erp-fv-fin__field--cliente erp-fv-fin__field--suggest"
                        data-fv-cliente-lookup-url="{{ route('erp.fv.clientes-lookup') }}"
                    >
                        <span class="erp-pdv-finalizar__label">Cliente</span>
                        {{--
                          Sem wire:model.live: digitar não remorpha o F4.
                          Commit só em selecionarCliente (lista) — texto livre não troca o cliente.
                        --}}
                        <input
                            type="text"
                            class="erp-pdv-finalizar__input"
                            id="erp-fv-fin-cliente"
                            value="{{ $this->clienteBusca }}"
                            data-fv-cliente-committed="{{ $this->clienteBusca }}"
                            placeholder="Buscar cliente por nome, código ou CPF/CNPJ…"
                            autocomplete="off"
                            aria-autocomplete="list"
                            aria-expanded="false"
                            aria-controls="erp-fv-fin-cliente-sugestoes"
                            x-on:focus="$el.select()"
                            x-on:mouseup.stop.prevent="$el.select()"
                            x-on:blur="
                                $nextTick(() => {
                                    if (document.activeElement?.closest?.('#erp-fv-fin-cliente-lookup-root')) return;
                                    window.erpFvFinClienteRestoreCommitted?.();
                                })
                            "
                        >
                        <div id="erp-fv-fin-cliente-lookup-root" class="erp-fv-fin__cliente-lookup-root" wire:ignore></div>
                    </label>
                </div>
                @if ($this->fvRateioPessoa)
                    <div
                        class="erp-pdv-finalizar__split"
                        data-erp-dividir-conta
                        data-erp-dividir-total="{{ number_format((float) $totalLiquido, 2, '.', '') }}"
                        x-data="erpDividirContaStepper({
                            initial: {{ (int) max(1, (int) ($this->fvDividirPor ?? 1)) }},
                            total: {{ (float) $totalLiquido }},
                            wirePath: 'fvDividirPor',
                        })"
                    >
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--split erp-pdv-finalizar__field--dividir">
                            <span class="erp-pdv-finalizar__label">Dividir</span>
                            <div class="erp-pdv-finalizar__dividir">
                                <input
                                    id="erp-fv-dividir-por"
                                    type="number"
                                    min="1"
                                    step="1"
                                    inputmode="numeric"
                                    value="{{ (int) max(1, (int) ($this->fvDividirPor ?? 1)) }}"
                                    class="erp-pdv-finalizar__input erp-pdv-finalizar__input--num erp-pdv-finalizar__dividir-input"
                                    x-model.number="pessoas"
                                    x-on:input="onInput()"
                                    x-on:blur="onBlur()"
                                    x-on:keydown.arrow-up.stop.prevent="bump(1)"
                                    x-on:keydown.arrow-down.stop.prevent="bump(-1)"
                                    autocomplete="off"
                                    aria-label="Dividir a conta por quantidade de pessoas"
                                >
                                <div class="erp-pdv-finalizar__dividir-spinners" aria-hidden="true">
                                    <button type="button" tabindex="-1" class="erp-pdv-finalizar__dividir-btn" title="Aumentar" x-on:click.prevent="bump(1)">▲</button>
                                    <button type="button" tabindex="-1" class="erp-pdv-finalizar__dividir-btn" title="Diminuir" x-on:click.prevent="bump(-1)">▼</button>
                                </div>
                            </div>
                        </label>
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--split">
                            <span class="erp-pdv-finalizar__label">Valor por Pessoa:</span>
                            <span class="erp-pdv-finalizar__money" aria-live="polite">
                                <span class="erp-pdv-finalizar__money-rs">R$</span>
                                <span class="erp-pdv-finalizar__money-value" x-text="valorTexto">{{ $this->fvValorPorPessoa }}</span>
                            </span>
                        </label>
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total-pagar">
                            <span class="erp-pdv-finalizar__label">Total à Pagar:</span>
                            <span
                                class="erp-pdv-finalizar__total-pagar-value"
                                data-erp-fv-total-pagar
                                data-erp-dividir-total-src
                                aria-live="polite"
                            >{{ $this->formatMoney($totalLiquido) }}</span>
                        </label>
                    </div>
                @else
                    <div class="erp-pdv-finalizar__split erp-pdv-finalizar__split--single">
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total-pagar">
                            <span class="erp-pdv-finalizar__label">Total à Pagar:</span>
                            <span
                                class="erp-pdv-finalizar__total-pagar-value"
                                data-erp-fv-total-pagar
                                aria-live="polite"
                            >{{ $this->formatMoney($totalLiquido) }}</span>
                        </label>
                    </div>
                @endif
            </div>

            @include('filament.components.erp.forca-vendas.tela-venda.finalizacao-parcelas')
            @include('filament.components.erp.forca-vendas.tela-venda.finalizacao-canhoto')

            <div class="erp-pdv-finalizar__body">
                <div class="erp-pdv-finalizar__grid-wrap">
                    <table class="erp-pdv__grid erp-pdv-finalizar__grid">
                        <colgroup>
                            <col class="erp-pdv-finalizar__col-forma">
                            <col class="erp-pdv-finalizar__col-valor">
                            <col class="erp-pdv-finalizar__col-atalho">
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Forma de Pagamento</th>
                                <th class="erp-pdv__grid-col-num">Valor</th>
                                <th class="erp-pdv__grid-col-center">Atalho</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->meiosPagamento as $index => $meio)
                                @php
                                    $forma = mb_strtoupper((string) ($meio['descricao'] ?? ''), 'UTF-8');
                                    $icone = match (true) {
                                        str_contains($forma, 'DINHEIRO') => 'cash',
                                        str_contains($forma, 'PIX') => 'pix',
                                        str_contains($forma, 'DÉBITO'), str_contains($forma, 'DEBITO') => 'debit',
                                        str_contains($forma, 'CRÉDITO'), str_contains($forma, 'CREDITO') => 'credit',
                                        \App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper::isFormaCrediario($forma) => 'wallet',
                                        str_contains($forma, 'CHEQUE') => 'cheque',
                                        str_contains($forma, 'BOLETO') => 'boleto',
                                        str_contains($forma, 'TRANSFER'), str_contains($forma, 'DEP') => 'transfer',
                                        default => 'cash',
                                    };
                                    $temValor = \App\Support\Erp\ErpMoney::parseBr($meio['valor'] ?? '0') > 0;
                                    $pdvFlags = [
                                        'forma' => (string) ($meio['descricao'] ?? ''),
                                        'tipo' => (string) ($meio['tipo'] ?? ''),
                                        'tipo_movimento' => (string) ($meio['tipo_movimento'] ?? ''),
                                        'usa_tef' => $meio['usa_tef'] ?? false,
                                    ];
                                    $fvAPrazo = \App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper::isFormaAPrazoPagamento($pdvFlags);
                                    $fvPrecisaParcelas = \App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper::precisaParcelasCarne($pdvFlags);
                                    $fvCartao = \App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper::isFormaCartao($pdvFlags);
                                    $fvTef = \App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper::isFormaTef($pdvFlags);
                                    $fvTroca = mb_strtolower((string) ($meio['tipo_movimento'] ?? $meio['tipo'] ?? ''), 'UTF-8') === 'troca'
                                        || mb_strtolower((string) ($meio['tipo'] ?? ''), 'UTF-8') === 'troca';
                                @endphp
                                <tr
                                    wire:key="fv-meio-{{ $meio['id'] }}"
                                    x-on:mousedown="window.erpFvApplyPagamentoSelection?.({{ $index }}, { focus: false, fromServer: false })"
                                    x-on:click.prevent="$wire.selectPagamentoRow({{ $index }}, false)"
                                    id="erp-fv-finalizar-row-{{ $index }}"
                                    data-erp-fv-pay-index="{{ $index }}"
                                    data-icone="{{ $icone }}"
                                    data-fv-a-prazo="{{ $fvAPrazo ? '1' : '0' }}"
                                    data-fv-precisa-parcelas="{{ $fvPrecisaParcelas ? '1' : '0' }}"
                                    data-fv-cartao="{{ $fvCartao ? '1' : '0' }}"
                                    data-fv-tef="{{ $fvTef ? '1' : '0' }}"
                                    data-fv-troca="{{ $fvTroca ? '1' : '0' }}"
                                    @class([
                                        'erp-pdv__grid-row',
                                        'erp-pdv-finalizar__pay-row',
                                        'erp-pdv-finalizar__pay-row--filled' => $temValor,
                                        'erp-pdv__grid-row--selected' => $this->selectedPagamentoIndex === $index,
                                    ])
                                >
                                    <td>
                                        <span class="erp-pdv-finalizar__forma">
                                            <span class="erp-pdv-finalizar__forma-icon erp-pdv-finalizar__forma-icon--{{ $icone }}" aria-hidden="true"></span>
                                            <span class="erp-pdv-finalizar__forma-nome">{{ $meio['descricao'] }}</span>
                                        </span>
                                    </td>
                                    <td class="erp-pdv__grid-col-num">
                                        <span class="erp-pdv-finalizar__valor-wrap" wire:ignore>
                                            <span class="erp-pdv-finalizar__valor-rs">R$</span>
                                            {{--
                                              Sem wire:model.blur: seta troca o foco e o blur NÃO gera request.
                                              Sem atributo wire:model o ErpMasks formata no blur mas não chama wire.set.
                                              Valor fica no DOM até flush (Enter / atalho / clique / F10).
                                            --}}
                                            <input
                                                id="erp-fv-finalizar-valor-{{ $index }}"
                                                type="text"
                                                value="{{ $meio['valor'] ?? '0,00' }}"
                                                x-on:focus="
                                                    window.erpFvApplyPagamentoSelection?.({{ $index }}, { focus: false, fromServer: true });
                                                    $el.select();
                                                "
                                                {{-- mouseup do browser cancela o select() do focus; prevent restaura o destaque azul --}}
                                                x-on:mouseup.stop.prevent="$el.select()"
                                                x-on:click.stop="
                                                    window.erpFvApplyPagamentoSelection?.({{ $index }}, { focus: false, fromServer: true });
                                                    $el.select();
                                                "
                                                x-on:keydown.enter.prevent="
                                                    if ($event.repeat) return;
                                                    $event.stopPropagation();
                                                    window.erpFvConfirmarValorEnterLocal?.({{ $index }}, $wire);
                                                "
                                                class="erp-pdv-finalizar__grid-input"
                                                data-mask="money-br"
                                                inputmode="decimal"
                                                autocomplete="off"
                                            >
                                        </span>
                                    </td>
                                    <td
                                        class="erp-pdv__grid-col-center erp-pdv-finalizar__atalho"
                                        @if (filled($meio['atalho'] ?? null))
                                            x-on:click.stop.prevent="window.erpFvSelectPagamentoByAtalhoLocal?.('{{ $meio['atalho'] }}', $wire)"
                                        @endif
                                    >
                                        @if (filled($meio['atalho'] ?? null))
                                            <kbd class="erp-pdv-finalizar__kbd">{{ $meio['atalho'] }}</kbd>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <aside
                    class="erp-pdv-finalizar__totais-panel"
                    aria-label="Totais da venda"
                    data-erp-fv-ajuste-base="{{ number_format($ajusteBase, 2, '.', '') }}"
                >
                    <div class="erp-pdv-finalizar__totais">
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total">
                            <span class="erp-pdv-finalizar__label">Subtotal:</span>
                            <span class="erp-pdv-finalizar__money" aria-live="polite">
                                <span class="erp-pdv-finalizar__money-rs">R$</span>
                                <span class="erp-pdv-finalizar__money-value">{{ $this->formatMoney($this->totalBruto()) }}</span>
                            </span>
                        </label>
                        {{-- Sem wire:model.live: cada tecla recalcula no DOM (sem request nem remorph). --}}
                        <div class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-fv-fin__ajuste" title="Acréscimo rateado nos itens">
                            <span class="erp-pdv-finalizar__label">Acréscimo:</span>
                            <div class="erp-fv-fin__ajuste-inputs">
                                <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                    <span class="erp-fv-fin__ajuste-suffix">%</span>
                                    <input
                                        type="text"
                                        id="erp-fv-ajuste-acrescimo-pct"
                                        data-erp-fv-ajuste="acrescimo-pct"
                                        value="{{ $this->acrescimoPedidoPct }}"
                                        class="erp-pdv-finalizar__input erp-pdv-finalizar__input--num erp-fv-tv__input--acr"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        aria-label="Acréscimo percentual"
                                        x-on:focus="$el.removeAttribute('readonly'); $el.select()"
                                        x-on:mouseup.stop.prevent="$el.select()"
                                    >
                                </label>
                                <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                    <span class="erp-fv-fin__ajuste-suffix">R$</span>
                                    <input
                                        type="text"
                                        id="erp-fv-ajuste-acrescimo-valor"
                                        data-erp-fv-ajuste="acrescimo-valor"
                                        value="{{ $this->acrescimoPedidoValor }}"
                                        class="erp-pdv-finalizar__input erp-pdv-finalizar__input--num erp-fv-tv__input--acr"
                                        data-mask="money-br"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        aria-label="Acréscimo em reais"
                                        x-on:focus="$el.removeAttribute('readonly'); $el.select()"
                                        x-on:mouseup.stop.prevent="$el.select()"
                                    >
                                </label>
                            </div>
                        </div>
                        @if ($this->fvDescontoVendaHabilitado())
                        <div class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-fv-fin__ajuste" title="Desconto rateado nos itens">
                            <span class="erp-pdv-finalizar__label">Desconto:</span>
                            <div class="erp-fv-fin__ajuste-inputs">
                                <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                    <span class="erp-fv-fin__ajuste-suffix">%</span>
                                    <input
                                        type="text"
                                        id="erp-fv-ajuste-desconto-pct"
                                        data-erp-fv-ajuste="desconto-pct"
                                        value="{{ $this->descontoPedidoPct }}"
                                        class="erp-pdv-finalizar__input erp-pdv-finalizar__input--num erp-fv-tv__input--desc"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        aria-label="Desconto percentual"
                                        x-on:focus="$el.removeAttribute('readonly'); $el.select()"
                                        x-on:mouseup.stop.prevent="$el.select()"
                                    >
                                </label>
                                <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                    <span class="erp-fv-fin__ajuste-suffix">R$</span>
                                    <input
                                        type="text"
                                        id="erp-fv-ajuste-desconto-valor"
                                        data-erp-fv-ajuste="desconto-valor"
                                        value="{{ $this->descontoPedidoValor }}"
                                        class="erp-pdv-finalizar__input erp-pdv-finalizar__input--num erp-fv-tv__input--desc"
                                        data-mask="money-br"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        aria-label="Desconto em reais"
                                        x-on:focus="$el.removeAttribute('readonly'); $el.select()"
                                        x-on:mouseup.stop.prevent="$el.select()"
                                    >
                                </label>
                            </div>
                        </div>
                        @endif
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total">
                            <span class="erp-pdv-finalizar__label">Valor Restante:</span>
                            <span class="erp-pdv-finalizar__money" aria-live="polite">
                                <span class="erp-pdv-finalizar__money-rs">R$</span>
                                <span class="erp-pdv-finalizar__money-value" data-erp-fv-restante>{{ $this->formatMoney($restante) }}</span>
                            </span>
                        </label>
                        <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-pdv-finalizar__field--troco">
                            <span class="erp-pdv-finalizar__label">Troco:</span>
                            <span class="erp-pdv-finalizar__money" aria-live="polite">
                                <span class="erp-pdv-finalizar__money-rs">R$</span>
                                <span class="erp-pdv-finalizar__money-value" data-erp-fv-troco>{{ $this->formatMoney($troco) }}</span>
                            </span>
                        </label>
                    </div>
                </aside>
            </div>

            <div class="erp-pdv-finalizar__footer erp-fv-fin__nota-footer">
                <div class="erp-pdv-finalizar__footer-main erp-pdv-finalizar__footer-row">
                    <div class="erp-pdv-finalizar__cpf-wrap">
                        <span class="erp-pdv-finalizar__section-title">CPF na Nota</span>
                        <div class="erp-pdv-finalizar__cpf-input-wrap">
                            {{-- Sem wire:model.live: valor no DOM até flush (F10 / atalho / Voltar). --}}
                            <input
                                id="erp-fv-finalizar-cpf"
                                type="text"
                                value="{{ $this->cpfNota }}"
                                class="erp-pdv-finalizar__input erp-pdv-finalizar__input--cpf erp-pdv-finalizar__cpf-input"
                                data-mask="cpf-cnpj"
                                data-mask-pessoa="fisica"
                                inputmode="numeric"
                                maxlength="14"
                                autocomplete="off"
                                x-on:focus="$el.select()"
                                x-on:mouseup.stop.prevent="$el.select()"
                            >
                        </div>
                    </div>
                    <div class="erp-pdv-finalizar__informacoes-col">
                        <span class="erp-pdv-finalizar__section-title">Informações Adicionais</span>
                        <div class="erp-pdv-finalizar__informacoes-wrap">
                            {{-- Mesma propriedade $observacoes da Observação do Pedido. --}}
                            <textarea
                                id="erp-fv-finalizar-informacoes"
                                class="erp-pdv-finalizar__informacoes"
                                spellcheck="false"
                            >{{ $this->observacoes }}</textarea>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <footer
            class="erp-pdv-modal__footer erp-pdv-finalizar__footer-actions erp-fv-fin__footer"
            data-erp-atalho-concluir="{{ $this->atalhoConcluirVenda() }}"
        >
            <div class="erp-pdv-finalizar__operacao-botoes">
                <button
                    type="button"
                    class="erp-pdv-modal__btn erp-fv-fin__transporte-btn{{ $this->fvTransportePayload() ? ' is-filled' : '' }}"
                    wire:click="abrirFvTransporteModal"
                    id="erp-fv-finalizar-op-transporte"
                    title="Transportadora, volumes e peso (mesmo da NF-e){{ $this->atalhoConcluirVenda() === 'F9' ? '' : ' — F9' }}"
                    aria-pressed="{{ $this->fvTransportePayload() ? 'true' : 'false' }}"
                >
                    <span>Transportadora</span>
                    @if ($resumo = $this->fvTransporteResumo())
                        <span class="erp-fv-fin__transporte-resumo">{{ $resumo }}</span>
                    @endif
                </button>
                <button
                    type="button"
                    class="erp-pdv-modal__btn erp-pdv-modal__btn--primary erp-pdv-finalizar__operacao-btn erp-pdv-finalizar__operacao-btn--concluir"
                    x-on:click.prevent="
                        if ($wire.gravando) return;
                        if (window.__erpFvConcluirLock) return;
                        window.erpFvConcluirComFlush?.($wire);
                    "
                    x-on:keydown.enter.prevent="
                        if ($event.repeat) return;
                        if ($wire.gravando) return;
                        if (window.__erpFvConcluirLock) return;
                        $event.stopPropagation();
                        window.erpFvConcluirComFlush?.($wire);
                    "
                    wire:loading.attr="disabled"
                    wire:target="faturarPedidoComFlush,faturarPedido"
                    @disabled($this->gravando)
                    id="erp-fv-finalizar-op-concluir"
                >
                    <kbd>{{ $this->atalhoConcluirVenda() }}</kbd>
                    <span
                        data-erp-fv-concluir-idle
                        wire:loading.remove
                        wire:target="faturarPedidoComFlush,faturarPedido"
                    >Concluir</span>
                    <span
                        data-erp-fv-concluir-busy
                        wire:loading
                        wire:target="faturarPedidoComFlush,faturarPedido"
                        hidden
                    >Concluindo…</span>
                </button>
            </div>
            <button
                type="button"
                class="erp-pdv-modal__btn erp-fv-fin__voltar-btn"
                title="Voltar à Tela de Venda (não cancela a venda)"
                data-erp-fv-fin-voltar
                x-on:click.prevent.stop="window.erpFvFecharFinalizacaoInstantaneo?.($wire)"
            >
                <kbd>Esc</kbd> Voltar
            </button>
        </footer>
            @if ($this->finalizarConfirmCadastrarCliente)
                @include('filament.components.erp.shared.confirm-cadastrar-cliente-fechamento', [
                    'titleId' => 'erp-fv-fin-cadastro-title',
                    'simId' => 'erp-fv-fin-cadastro-sim',
                    'naoId' => 'erp-fv-fin-cadastro-nao',
                ])
            @endif
    </div>
</div>

@include('filament.components.erp.forca-vendas.tela-venda.finalizacao-transporte')
