@if ($this->activeModal === 'finalizar')
    @php
        $finalizarBackdropAction = match (true) {
            $this->finalizarConfirmSair => 'cancelCloseFinalizar',
            $this->finalizarConfirmImprimir => 'cancelFinalizarImprimir',
            $this->finalizarConfirmCadastrarCliente => 'cancelarCadastrarClienteFinalizar',
            $this->finalizarSuperTefConfirmNovaCobranca => 'voltarConfirmacaoNovaCobrancaSuperTef',
            $this->finalizarSuperTefResolverAberta => 'voltarResolverPagamentoAnteriorSuperTef',
            default => 'requestCloseFinalizar',
        };
    @endphp
    <div class="erp-pdv-modal erp-pdv-modal--centered erp-pdv-modal--payment" role="dialog" aria-labelledby="erp-pdv-finalizar-title">
        <div
            class="erp-pdv-modal__backdrop"
            wire:click="{{ $finalizarBackdropAction }}"
        ></div>

        <div class="erp-pdv-modal__window erp-pdv-modal__window--finalizar">
            <header class="erp-pdv-modal__header erp-pdv-modal__header--with-close">
                <h2 id="erp-pdv-finalizar-title">Forma de Pagamento</h2>
                <button
                    type="button"
                    class="erp-pdv-modal__close"
                    wire:click="{{ $finalizarBackdropAction }}"
                    title="Fechar"
                >✕</button>
            </header>

            <div
                class="erp-pdv-finalizar"
                data-erp-pdv-fin-sessao="{{ $this->finalizarSessaoId }}"
                data-erp-pdv-pag-padrao-dinheiro="{{ $this->pdvConfig()->pagamentoPadraoDinheiro() ? '1' : '0' }}"
                data-erp-pdv-fin-last-total="{{ number_format((float) $this->finalizarTotalVendaValor(), 2, '.', '') }}"
            >
                <div class="erp-pdv-finalizar__top">
                    {{-- Mesma linha da Tela de Vendas: Cliente | Vendedor | Dividir | Valor por Pessoa | Total --}}
                    <div class="erp-fv-fin__top erp-pdv-finalizar__top-row">
                        <div class="erp-fv-fin__cliente-row">
                            <label
                                class="erp-pdv-finalizar__field erp-pdv-finalizar__field--cliente erp-fv-fin__field--cliente erp-fv-fin__field--suggest"
                                data-fv-cliente-lookup-url="{{ route('erp.fv.clientes-lookup') }}"
                            >
                                <span class="erp-pdv-finalizar__label"><u>F2</u> Cliente</span>
                                {{-- Sem wire:model.live: digitar não remorpha; commit só na seleção. --}}
                                <input
                                    id="erp-pdv-finalizar-cliente"
                                    type="text"
                                    class="erp-pdv-finalizar__input"
                                    value="{{ $this->finalizarClienteSearch }}"
                                    data-fv-cliente-committed="{{ $this->finalizarClienteSearch }}"
                                    data-erp-uppercase
                                    placeholder="Buscar cliente por nome, código ou CPF/CNPJ…"
                                    autocomplete="off"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="erp-pdv-finalizar-cliente-sugestoes"
                                    x-on:focus="$el.select()"
                                    x-on:mouseup.stop.prevent="$el.select()"
                                    x-on:blur="
                                        $nextTick(() => {
                                            if (document.activeElement?.closest?.('#erp-pdv-finalizar-cliente-lookup-root')) return;
                                            window.ErpFinClienteLookup?.restore('pdv');
                                        })
                                    "
                                >
                                <div id="erp-pdv-finalizar-cliente-lookup-root" class="erp-fv-fin__cliente-lookup-root" wire:ignore></div>
                            </label>
                            @include('filament.components.erp.shared.btn-cadastrar-cliente', [
                                'title' => 'Cadastrar cliente',
                                'disabled' => false,
                                'variant' => 'fechamento',
                            ])
                        </div>

                        @include('filament.components.erp.shared.vendedor-combo', [
                            'valor' => $this->finalizarVendedorId,
                            'rotulo' => $this->finalizarVendedorLabel,
                            'itens' => $this->finalizarVendedorOpcoes,
                            'editable' => (bool) ($this->pdvSolicitarVendedorCadaVenda ?? false),
                            'wireMethod' => 'selecionarVendedorFinalizar',
                            'wireKey' => 'pdv-fin-vendedor-'.((int) ($this->finalizarVendedorId ?? 0)),
                            'buttonId' => 'erp-pdv-finalizar-vendedor',
                            'fieldLabel' => 'Vendedor',
                            'emptyText' => 'Nenhum vendedor',
                        ])

                        @if ($this->pdvRateioPessoa)
                            <div
                                class="erp-pdv-finalizar__split"
                                data-erp-dividir-conta
                                data-erp-dividir-total="{{ number_format((float) $this->finalizarTotalVendaValor(), 2, '.', '') }}"
                                x-data="erpDividirContaStepper({
                                    initial: {{ (int) max(1, (int) ($this->finalizarForm['dividir_por'] ?? 1)) }},
                                    total: {{ (float) $this->finalizarTotalVendaValor() }},
                                    wirePath: 'finalizarForm.dividir_por',
                                })"
                            >
                                <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--split erp-pdv-finalizar__field--dividir">
                                    <span class="erp-pdv-finalizar__label">Dividir</span>
                                    <div class="erp-pdv-finalizar__dividir">
                                        <input
                                            id="erp-pdv-dividir-por"
                                            type="number"
                                            min="1"
                                            step="1"
                                            inputmode="numeric"
                                            value="{{ (int) max(1, (int) ($this->finalizarForm['dividir_por'] ?? 1)) }}"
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
                                        <span class="erp-pdv-finalizar__money-value" x-text="valorTexto">{{ $this->finalizarValorPorPessoa }}</span>
                                    </span>
                                </label>
                                <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total-pagar">
                                    <span class="erp-pdv-finalizar__label">Total à Pagar:</span>
                                    <span
                                        class="erp-pdv-finalizar__total-pagar-value"
                                        data-erp-dividir-total-src
                                        data-erp-pdv-fin-total
                                        aria-live="polite"
                                    >{{ $this->finalizarTotalAPagar }}</span>
                                </label>
                            </div>
                        @else
                            <div class="erp-pdv-finalizar__split erp-pdv-finalizar__split--single">
                                <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total-pagar">
                                    <span class="erp-pdv-finalizar__label">Total à Pagar:</span>
                                    <span
                                        class="erp-pdv-finalizar__total-pagar-value"
                                        data-erp-pdv-fin-total
                                        aria-live="polite"
                                    >{{ $this->finalizarTotalAPagar }}</span>
                                </label>
                            </div>
                        @endif
                    </div>

                    @if ($this->finalizarCreditoClienteResumo)
                        <div class="erp-pdv-finalizar__credito">
                            <span>Crédito disponível: R$ {{ $this->finalizarCreditoClienteResumo }}</span>
                        </div>
                    @endif

                    @if ($this->finalizarLimiteClienteResumo)
                        <div class="erp-pdv-finalizar__limite">
                            <span>Limite: R$ {{ $this->finalizarLimiteClienteResumo['limite'] }}</span>
                            <span>Em aberto: R$ {{ $this->finalizarLimiteClienteResumo['aberto'] }}</span>
                            <span>Disponível: R$ {{ $this->finalizarLimiteClienteResumo['disponivel'] }}</span>
                        </div>
                    @endif
                </div>

                @if ($this->finalizarCartaoCanhotoAberta)
                    <div class="erp-pdv-canhoto-overlay" role="dialog" aria-labelledby="erp-pdv-canhoto-title">
                        <div class="erp-pdv-parcelas erp-pdv-canhoto">
                            <header class="erp-pdv-parcelas__header">
                                <h3 id="erp-pdv-canhoto-title">
                                    @if ($this->finalizarCartaoModoSuperTef)
                                        SuperTEF Crédito | Parcelas
                                    @else
                                        Canhoto POS | Contas a Receber
                                    @endif
                                </h3>
                                <button type="button" class="erp-pdv-modal__close" wire:click="cancelFinalizarCartaoCanhoto" title="Fechar">✕</button>
                            </header>

                            <div class="erp-pdv-parcelas__toolbar">
                                <div class="erp-pdv-parcelas__avulso">
                                    <span class="erp-pdv-parcelas__avulso-title">
                                        @if ($this->finalizarCartaoModoSuperTef)
                                            Parcelas (cadastro da forma)
                                        @else
                                            Dados do canhoto
                                        @endif
                                    </span>
                                    <div class="erp-pdv-parcelas__avulso-fields erp-pdv-canhoto__linha-dados">
                                        <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--total">
                                            <span>Total</span>
                                            <input type="text" value="{{ \Unitec\PdvUi\Support\PdvMoney::formatBr($this->finalizarCartaoTotalValor) }}" readonly tabindex="-1">
                                        </label>
                                        @unless ($this->finalizarCartaoModoSuperTef)
                                            <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--nsu">
                                                <span>NSU</span>
                                                <input id="erp-pdv-canhoto-nsu" type="text" wire:model="finalizarCartaoNsu" autocomplete="off">
                                            </label>
                                            <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--autorizacao">
                                                <span>Autorização</span>
                                                <input id="erp-pdv-canhoto-autorizacao" type="text" wire:model="finalizarCartaoAutorizacao" autocomplete="off">
                                            </label>
                                            <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--maquininha">
                                                <span>Maquininha</span>
                                                <select id="erp-pdv-canhoto-maquininha" wire:model.live="finalizarCartaoMaquininha">
                                                    <option value="">— Selecione —</option>
                                                    @foreach ($this->cartaoMaquininhaOptions as $nome)
                                                        <option value="{{ $nome }}">{{ $nome }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--bandeira">
                                                <span>Bandeira</span>
                                                <select id="erp-pdv-canhoto-bandeira" wire:model.live="finalizarCartaoBandeira">
                                                    <option value="">— Selecione —</option>
                                                    @foreach ($this->cartaoBandeiraOptions as $nome)
                                                        <option value="{{ $nome }}">{{ $nome }}</option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endunless
                                    </div>
                                    <div class="erp-pdv-parcelas__avulso-fields" style="margin-top:0.5rem;">
                                        @if ($this->finalizarCartaoOcultarEscolhaParcelas)
                                            <p class="erp-pdv-pix-qr__hint" style="margin:0">À vista (1x) — informe NSU/autorização e conclua.</p>
                                            @if (! $this->finalizarCartaoModoSuperTef && $this->finalizarCartaoConsultarTaxasDisponivel)
                                                <button type="button" class="erp-pdv-modal__btn erp-pdv-canhoto-consultar-taxas" wire:click="abrirConsultaTaxasCartaoCanhoto" title="Consultar taxas cadastradas">
                                                    🔍 Consultar taxas
                                                </button>
                                            @endif
                                        @elseif (! $this->finalizarCartaoModoSuperTef || $this->finalizarCartaoModoPrazo === 'financeiro')
                                            <label class="erp-pdv-parcelas__field">
                                                <span>Qtd. Parcelas</span>
                                                <input id="erp-pdv-canhoto-qtd" type="text" wire:model.live="finalizarCartaoParcelasQtd" data-mask="integer" autocomplete="off" @disabled($this->finalizarCartaoModoSuperTef && $this->finalizarCartaoModoPrazo === 'tabela')">
                                            </label>
                                            <label class="erp-pdv-parcelas__field">
                                                <span>Intervalo (dias)</span>
                                                <input id="erp-pdv-canhoto-intervalo" type="text" wire:model="finalizarCartaoIntervalo" data-mask="integer" autocomplete="off" @disabled($this->finalizarCartaoModoSuperTef && $this->finalizarCartaoModoPrazo === 'tabela')">
                                            </label>
                                            <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="gerarParcelasCartaoCanhoto" @disabled($this->finalizarCartaoModoSuperTef && $this->finalizarCartaoModoPrazo === 'tabela')">
                                                <kbd>F2</kbd> Gerar
                                            </button>
                                            @if (! $this->finalizarCartaoModoSuperTef && $this->finalizarCartaoConsultarTaxasDisponivel)
                                                <button type="button" class="erp-pdv-modal__btn erp-pdv-canhoto-consultar-taxas" wire:click="abrirConsultaTaxasCartaoCanhoto" title="Consultar taxas cadastradas">
                                                    🔍 Consultar taxas
                                                </button>
                                            @endif
                                        @else
                                            <p class="erp-pdv-pix-qr__hint" style="margin:0">Modo Tabela de Prazo: use F8 e escolha uma condição cadastrada na forma.</p>
                                        @endif
                                    </div>
                                </div>

                                <div class="erp-pdv-parcelas__toolbar-actions">
                                    @if ($this->finalizarCartaoModoSuperTef && $this->finalizarCartaoModoPrazo === 'tabela')
                                        <button type="button" class="erp-pdv-modal__btn" wire:click="abrirTabelasCartaoPredefinidas">
                                            <kbd>F8</kbd> Tabelas
                                        </button>
                                    @endif
                                    <button type="button" class="erp-pdv-modal__btn" wire:click="cancelFinalizarCartaoCanhoto">
                                        <kbd>F4</kbd> Cancelar
                                    </button>
                                </div>
                            </div>

                            @if (! $this->finalizarCartaoModoSuperTef && $this->finalizarCartaoConsultaTaxasAberta)
                                <div class="erp-pdv-parcelas__tabelas erp-pdv-canhoto-consulta-taxas" id="erp-pdv-cartao-consulta-taxas" role="dialog" aria-label="Consultar taxas">
                                    <div class="erp-pdv-parcelas__tabelas-head">
                                        <strong>Consultar taxas</strong>
                                        <button type="button" class="erp-pdv-parcelas__tabelas-close" wire:click="fecharConsultaTaxasCartaoCanhoto" title="Fechar">✕</button>
                                    </div>
                                    <p class="erp-pdv-canhoto-consulta-taxas__meta">
                                        <span>{{ $this->finalizarCartaoMaquininha !== '' ? $this->finalizarCartaoMaquininha : '—' }}</span>
                                        <span>·</span>
                                        <span>{{ $this->finalizarCartaoBandeira !== '' ? $this->finalizarCartaoBandeira : '—' }}</span>
                                        <span>·</span>
                                        <span>Total R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr($this->finalizarCartaoTotalValor) }}</span>
                                    </p>
                                    <div class="erp-pdv-parcelas__tabelas-list">
                                        <table class="erp-pdv__grid erp-pdv-parcelas__tabelas-grid erp-pdv-canhoto-consulta-taxas__grid">
                                            <thead>
                                                <tr>
                                                    <th>Parcelas</th>
                                                    <th class="erp-pdv__grid-col-num">Taxa %</th>
                                                    <th class="erp-pdv__grid-col-num">Taxa R$</th>
                                                    <th class="erp-pdv__grid-col-num">Líquido</th>
                                                    <th class="erp-pdv__grid-col-num">Total a cobrar</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($this->finalizarCartaoConsultaTaxasRows as $index => $taxaRow)
                                                    <tr
                                                        data-erp-pdv-consulta-taxa-index="{{ $index }}"
                                                        wire:key="pdv-cartao-consulta-taxa-{{ $index }}-{{ $taxaRow['qtd'] }}"
                                                        @class([
                                                            'erp-pdv__grid-row',
                                                            'erp-pdv__grid-row--selected' => $this->selectedFinalizarCartaoConsultaTaxaIndex === $index,
                                                        ])
                                                    >
                                                        <td>{{ $taxaRow['label'] ?? (($taxaRow['qtd'] ?? 0).'x') }}</td>
                                                        <td class="erp-pdv__grid-col-num">{{ $taxaRow['taxa_label'] ?? '—' }}</td>
                                                        <td class="erp-pdv__grid-col-num erp-pdv-canhoto-taxa__valor">R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr((float) ($taxaRow['valor_taxa'] ?? 0)) }}</td>
                                                        <td class="erp-pdv__grid-col-num erp-pdv-canhoto-taxa__liquido">R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr((float) ($taxaRow['valor_liquido'] ?? 0)) }}</td>
                                                        <td class="erp-pdv__grid-col-num">R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr((float) ($taxaRow['valor_cobrado'] ?? 0)) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="erp-pdv-parcelas__tabelas-actions">
                                        <button type="button" id="erp-pdv-consulta-taxa-usar" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary">
                                            Enter | Usar parcela
                                        </button>
                                        <button type="button" class="erp-pdv-modal__btn" wire:click="fecharConsultaTaxasCartaoCanhoto">
                                            ESC | Voltar
                                        </button>
                                    </div>
                                </div>
                            @endif

                            @if ($this->finalizarCartaoModoSuperTef && $this->finalizarCartaoTabelasListaAberta)
                                <div class="erp-pdv-parcelas__tabelas" id="erp-pdv-cartao-tabelas">
                                    <div class="erp-pdv-parcelas__tabelas-head">
                                        <strong>Condições da forma</strong>
                                        <button type="button" class="erp-pdv-parcelas__tabelas-close" wire:click="fecharTabelasCartaoPredefinidas" title="Fechar">✕</button>
                                    </div>
                                    <div class="erp-pdv-parcelas__tabelas-list">
                                        <table class="erp-pdv__grid erp-pdv-parcelas__tabelas-grid">
                                            <thead>
                                                <tr>
                                                    <th>Prazo</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($this->finalizarCartaoTabelasPredefinidas as $index => $tabela)
                                                    <tr
                                                        wire:click="selectFinalizarCartaoTabelaPredefinida({{ $index }})"
                                                        wire:dblclick="aplicarTabelaCartaoPredefinida"
                                                        wire:key="pdv-cartao-tabela-{{ $index }}-{{ $tabela['tabela_prazo_id'] }}"
                                                        @class([
                                                            'erp-pdv__grid-row',
                                                            'erp-pdv__grid-row--selected' => $this->selectedFinalizarCartaoTabelaIndex === $index,
                                                        ])
                                                    >
                                                        <td>{{ $tabela['label'] ?? $tabela['dias'] ?? '—' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="erp-pdv-parcelas__tabelas-actions">
                                        <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="aplicarTabelaCartaoPredefinida">
                                            Enter | Usar tabela
                                        </button>
                                        <button type="button" class="erp-pdv-modal__btn" wire:click="fecharTabelasCartaoPredefinidas">
                                            ESC | Voltar
                                        </button>
                                    </div>
                                </div>
                            @endif

                            <div class="erp-pdv-parcelas__grid-wrap" id="erp-pdv-finalizar-cartao-canhoto">
                                <table class="erp-pdv__grid erp-pdv-parcelas__grid">
                                    <thead>
                                        <tr>
                                            <th>Documento</th>
                                            <th>Vencimento</th>
                                            <th class="erp-pdv__grid-col-num">Valor</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($this->finalizarCartaoParcelasRows as $index => $row)
                                            <tr
                                                wire:click="selectFinalizarCartaoParcelaRow({{ $index }})"
                                                wire:key="pdv-cartao-parcela-{{ $index }}"
                                                id="erp-pdv-finalizar-canhoto-row-{{ $index }}"
                                                @class([
                                                    'erp-pdv__grid-row',
                                                    'erp-pdv__grid-row--selected' => $this->selectedFinalizarCartaoParcelaIndex === $index,
                                                ])
                                            >
                                                <td>{{ $row['documento'] ?? '—' }}</td>
                                                <td>{{ $row['vencimento'] ?? '—' }}</td>
                                                <td class="erp-pdv__grid-col-num">R$ {{ $row['valor'] ?? '0,00' }}</td>
                                            </tr>
                                        @empty
                                            <tr class="erp-pdv__grid-empty">
                                                <td colspan="3">
                                                @if ($this->finalizarCartaoModoSuperTef)
                                                    @if ($this->finalizarCartaoModoPrazo === 'tabela')
                                                        Use F8 | Tabelas e escolha uma condição cadastrada.
                                                    @else
                                                        Informe Qtd. Parcelas + Intervalo e use F2 | Gerar.
                                                    @endif
                                                @else
                                                    Informe NSU/Autorização/Bandeira e use F2 | Gerar parcelas.
                                                @endif
                                            </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>

                            <footer class="erp-pdv-parcelas__footer">
                                <div class="erp-pdv-parcelas__footer-meta">
                                    <div class="erp-pdv-parcelas__total">
                                        <span>Total Parcelas</span>
                                        <strong>{{ $this->finalizarCartaoParcelasTotalLabel !== '' ? 'R$ '.$this->finalizarCartaoParcelasTotalLabel : '' }}</strong>
                                    </div>
                                    @if (! $this->finalizarCartaoModoSuperTef && is_array($this->finalizarCartaoTaxaPreview))
                                        <div
                                            class="erp-pdv-canhoto-taxa"
                                            title="{{ $this->finalizarCartaoRepasseMarcado ? 'Taxa repassada ao consumidor (acréscimo na venda).' : 'Sem repasse: valor bruto da venda permanece inalterado. Taxa apenas informativa/prevista.' }}"
                                            data-taxa-origem="{{ $this->finalizarCartaoTaxaOrigemLabel }}"
                                        >
                                            @if ($this->finalizarCartaoTaxaCadastrada)
                                                <span class="erp-pdv-canhoto-taxa__pct">Taxa {{ $this->finalizarCartaoTaxaPercentualLabel }}</span>
                                                <span class="erp-pdv-canhoto-taxa__valor">R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr((float) ($this->finalizarCartaoTaxaPreview['valor_taxa'] ?? 0)) }}</span>
                                                <span class="erp-pdv-canhoto-taxa__liquido">Líquido R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr((float) ($this->finalizarCartaoTaxaPreview['valor_liquido'] ?? 0)) }}</span>
                                            @else
                                                <span class="erp-pdv-canhoto-taxa__nao-cadastrada">Taxa não cadastrada</span>
                                            @endif
                                        </div>
                                    @endif
                                    @if (! $this->finalizarCartaoModoSuperTef && ($this->finalizarCartaoRepasseDisponivel || $this->finalizarCartaoRepasseAviso !== ''))
                                        <div class="erp-pdv-canhoto-repasse">
                                            @if ($this->finalizarCartaoRepasseDisponivel)
                                                <label class="erp-pdv-canhoto-repasse__check" title="Repasse integral: valor cobrado = valor / (1 - taxa/100)">
                                                    <input type="checkbox" wire:model.live="finalizarCartaoRepasseMarcado">
                                                    <span>Repassar taxa ao consumidor</span>
                                                    @if ($this->finalizarCartaoRepasseMarcado && $this->finalizarCartaoRepasseValorAplicado > 0)
                                                        <strong>+ R$ {{ \Unitec\PdvUi\Support\PdvMoney::formatBr($this->finalizarCartaoRepasseValorAplicado) }}</strong>
                                                    @endif
                                                </label>
                                            @endif
                                            @if ($this->finalizarCartaoRepasseAviso !== '')
                                                <p class="erp-pdv-canhoto-repasse__aviso">{{ $this->finalizarCartaoRepasseAviso }}</p>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                                <div class="erp-pdv-parcelas__footer-actions">
                                    <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="concluirCartaoCanhoto">
                                        <kbd>F7</kbd> Concluir
                                    </button>
                                </div>
                            </footer>
                        </div>
                    </div>
                @endif

                @if ($this->finalizarSuperTefAberta)
                    <div
                        class="erp-pdv-canhoto-overlay erp-pdv-pix-qr-overlay"
                        role="dialog"
                        aria-labelledby="erp-pdv-supertef-title"
                        @if ($this->finalizarSuperTefDevePollar())
                            wire:poll.4s="pollFinalizarSuperTef"
                        @endif
                    >
                        {{-- 1ª pintura do modal: um único envio (lock no PHP evita reenvio em remount). --}}
                        @if ($this->finalizarSuperTefEnviando && ! $this->finalizarSuperTefEnvioLock && $this->finalizarSuperTefErro === '')
                            <div wire:init="enviarSuperTefPdvAgora" class="hidden" aria-hidden="true"></div>
                        @endif
                        {{-- Fora do wire:poll: grava Pedido/NFC-e e abre Sim/Não de impressão. --}}
                        @if ($this->finalizarSuperTefAguardandoConclusao ?? false)
                            <div wire:init="concluirVendaAposSuperTefPago" class="hidden" aria-hidden="true"></div>
                        @endif
                        <div class="erp-pdv-parcelas erp-pdv-pix-qr" style="max-width:22rem">
                            <header class="erp-pdv-parcelas__header">
                                <h3 id="erp-pdv-supertef-title">SuperTEF @if ($this->finalizarSuperTefModalidadeLabel !== '') — {{ $this->finalizarSuperTefModalidadeLabel }} @endif</h3>
                                <button type="button" class="erp-pdv-modal__close" wire:click="cancelFinalizarSuperTef" title="Fechar janela (não cancela a cobrança)" @disabled($this->finalizarSuperTefCancelando)>✕</button>
                            </header>
                            <div class="erp-pdv-pix-qr__body">
                                <div class="erp-pdv-pix-qr__valor">
                                    <span>Valor</span>
                                    <strong>R$ {{ $this->finalizarSuperTefValorLabel !== '' ? $this->finalizarSuperTefValorLabel : '0,00' }}</strong>
                                </div>
                                @if ($this->finalizarSuperTefPosLabel !== '')
                                    <p class="erp-pdv-pix-qr__status">POS {{ $this->finalizarSuperTefPosLabel }}</p>
                                @endif
                                @if ($this->finalizarSuperTefErro !== '')
                                    <p class="erp-pdv-pix-qr__erro">{{ $this->finalizarSuperTefErro }}</p>
                                    @if ($this->finalizarSuperTefStatus !== '')
                                        <p class="erp-pdv-pix-qr__hint" aria-live="polite">{{ $this->finalizarSuperTefStatus }}</p>
                                    @endif
                                @else
                                    <p class="erp-pdv-pix-qr__hint" aria-live="polite">{{ $this->finalizarSuperTefStatus !== '' ? $this->finalizarSuperTefStatus : 'Aguardando pagamento.' }}</p>
                                    @if ($this->finalizarSuperTefEnviando || $this->finalizarSuperTefCancelando || ($this->finalizarSuperTefIntencaoId && $this->finalizarSuperTefDevePollar()))
                                        <div class="erp-pdv-supertef-pulse" aria-hidden="true"></div>
                                    @endif
                                @endif
                                @if ($this->finalizarSuperTefOrderId !== '')
                                    <p class="erp-pdv-pix-qr__status">{{ $this->finalizarSuperTefOrderId }}</p>
                                @endif
                            </div>
                            <footer class="erp-pdv-parcelas__footer">
                                <div class="erp-pdv-parcelas__footer-actions">
                                    <button type="button" class="erp-pdv-modal__btn" wire:click="cancelFinalizarSuperTef" title="Fecha a janela sem cancelar a cobrança" @disabled($this->finalizarSuperTefEnviando || $this->finalizarSuperTefCancelando || $this->finalizarSuperTefStatus === 'Finalizando pedido.')>
                                        <kbd>ESC</kbd> Fechar
                                    </button>
                                    @if ($this->finalizarSuperTefPodeCancelarPagamento())
                                        <button type="button" class="erp-pdv-modal__btn" wire:click="cancelarPagamentoSuperTef" wire:loading.attr="disabled" wire:target="cancelarPagamentoSuperTef">
                                            Cancelar pagamento
                                        </button>
                                    @endif
                                    @if ($this->finalizarSuperTefIntencaoId && ! $this->finalizarSuperTefEnviando && ! $this->finalizarSuperTefCancelando && $this->finalizarSuperTefStatus !== 'Finalizando pedido.' && $this->finalizarSuperTefStatus !== 'Pedido concluído')
                                        <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="pollFinalizarSuperTef">
                                            Consultar
                                        </button>
                                    @endif
                                </div>
                            </footer>
                        </div>
                    </div>
                @elseif ($this->finalizarPixQrAberta)
                    <div
                        class="erp-pdv-canhoto-overlay erp-pdv-pix-qr-overlay"
                        role="dialog"
                        aria-labelledby="erp-pdv-pix-qr-title"
                        @if ($this->finalizarPixCobrancaId && ! $this->finalizarPixQrGerando && $this->finalizarPixErro === '' && $this->finalizarPixStatus !== 'Pago')
                            wire:poll.2s="pollFinalizarPixQrcode"
                        @endif
                    >
                        <div class="erp-pdv-parcelas erp-pdv-pix-qr">
                            <header class="erp-pdv-parcelas__header">
                                <h3 id="erp-pdv-pix-qr-title">Pagamento Pix | QR Code</h3>
                                <button type="button" class="erp-pdv-modal__close" wire:click="cancelFinalizarPixQrcode" title="Fechar">✕</button>
                            </header>

                            <div class="erp-pdv-pix-qr__body">
                                <div class="erp-pdv-pix-qr__valor">
                                    <span>Valor</span>
                                    <strong>R$ {{ $this->finalizarPixValorLabel !== '' ? $this->finalizarPixValorLabel : '0,00' }}</strong>
                                </div>

                                @if ($this->finalizarPixErro !== '')
                                    <p class="erp-pdv-pix-qr__erro">{{ $this->finalizarPixErro }}</p>
                                    <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="gerarPixQrcodePdvAgora">
                                        Tentar novamente
                                    </button>
                                @elseif (filled($this->finalizarPixQrImagem))
                                    <img
                                        class="erp-pdv-pix-qr__img"
                                        src="{{ $this->finalizarPixQrImagem }}"
                                        alt="QR Code Pix"
                                    >
                                @elseif (filled($this->finalizarPixCopiaCola))
                                    <p class="erp-pdv-pix-qr__hint">QR gerado. Use o Pix Copia e Cola abaixo.</p>
                                @else
                                    <p class="erp-pdv-pix-qr__hint">{{ $this->finalizarPixStatus !== '' ? $this->finalizarPixStatus : 'Gerando QR Code…' }}</p>
                                @endif

                                @if (filled($this->finalizarPixCopiaCola))
                                    <label class="erp-pdv-pix-qr__copia">
                                        <span>Pix Copia e Cola</span>
                                        <textarea readonly rows="3" onclick="this.select()">{{ $this->finalizarPixCopiaCola }}</textarea>
                                    </label>
                                @endif

                                <p class="erp-pdv-pix-qr__status" aria-live="polite">{{ $this->finalizarPixStatus }}</p>

                                @if ($this->finalizarPixExpiraEmTs > 0 && $this->finalizarPixErro === '' && ! $this->finalizarPixQrGerando)
                                    <div
                                        class="erp-pdv-pix-qr__countdown"
                                        wire:ignore
                                        x-data="erpPdvPixCountdown({{ (int) $this->finalizarPixExpiraEmTs }}, {{ (int) $this->finalizarPixDuracaoSegundos }})"
                                        x-init="start()"
                                    >
                                        <div class="erp-pdv-pix-qr__countdown-row">
                                            <span>Tempo restante</span>
                                            <strong x-text="label"></strong>
                                        </div>
                                        <div class="erp-pdv-pix-qr__bar" role="progressbar" :aria-valuenow="pct" aria-valuemin="0" aria-valuemax="100">
                                            <div class="erp-pdv-pix-qr__bar-fill" :style="'width:' + pct + '%'" :class="{ 'is-low': pct <= 20 }"></div>
                                        </div>
                                    </div>
                                @endif
                            </div>

                            <footer class="erp-pdv-parcelas__footer">
                                <div class="erp-pdv-parcelas__footer-actions">
                                    <button type="button" class="erp-pdv-modal__btn" wire:click="cancelFinalizarPixQrcode">
                                        <kbd>ESC</kbd> Cancelar
                                    </button>
                                    @if ($this->finalizarPixCobrancaId && $this->finalizarPixErro === '' && ! $this->finalizarPixQrGerando)
                                        <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="pollFinalizarPixQrcode">
                                            Consultar pagamento
                                        </button>
                                    @endif
                                </div>
                            </footer>
                        </div>
                    </div>
                @elseif ($this->finalizarTabelaPrazoEmConsulta)
                    <div class="erp-pdv-parcelas-overlay" role="dialog" aria-labelledby="erp-pdv-parcelas-title">
                        <div class="erp-pdv-parcelas">
                            <header class="erp-pdv-parcelas__header">
                                <h3 id="erp-pdv-parcelas-title">Contas Receber | Parcelas</h3>
                                <button type="button" class="erp-pdv-modal__close" wire:click="cancelFinalizarTabelaPrazoConsulta" title="Fechar">✕</button>
                            </header>

                            <div class="erp-pdv-parcelas__toolbar">
                                <div class="erp-pdv-parcelas__avulso">
                                    <span class="erp-pdv-parcelas__avulso-title">Avulso</span>
                                    <div class="erp-pdv-parcelas__avulso-fields">
                                        <label class="erp-pdv-parcelas__field">
                                            <span>Total</span>
                                            <input type="text" value="{{ \Unitec\PdvUi\Support\PdvMoney::formatBr($this->finalizarCrediarioTotalValor) }}" readonly tabindex="-1">
                                        </label>
                                        <label class="erp-pdv-parcelas__field">
                                            <span>Parcelas</span>
                                            <input
                                                id="erp-pdv-parcelas-qtd"
                                                type="text"
                                                wire:model="finalizarParcelasQtd"
                                                data-mask="integer"
                                                autocomplete="off"
                                            >
                                        </label>
                                        <label class="erp-pdv-parcelas__field">
                                            <span>Intervalo</span>
                                            <input
                                                id="erp-pdv-parcelas-intervalo"
                                                type="text"
                                                wire:model="finalizarParcelasIntervalo"
                                                data-mask="integer"
                                                autocomplete="off"
                                            >
                                        </label>
                                        <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="gerarParcelasCrediario">
                                            <kbd>F2</kbd> Gerar
                                        </button>
                                    </div>
                                </div>

                                <div class="erp-pdv-parcelas__toolbar-actions">
                                    <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--info" wire:click="abrirTabelasPrazoPredefinidas">
                                        <kbd>F8</kbd> Tabelas
                                    </button>
                                    <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--danger" wire:click="excluirParcelaCrediario">
                                        <kbd>F3</kbd> Excluir
                                    </button>
                                    <button type="button" class="erp-pdv-modal__btn" wire:click="cancelFinalizarTabelaPrazoConsulta">
                                        <kbd>F4</kbd> Cancelar
                                    </button>
                                </div>
                            </div>

                            @if ($this->finalizarTabelasPrazoListaAberta)
                                <div class="erp-pdv-parcelas__tabelas" id="erp-pdv-parcelas-tabelas">
                                    <div class="erp-pdv-parcelas__tabelas-head">
                                        <strong>Prazos pré-definidos</strong>
                                        <button type="button" class="erp-pdv-parcelas__tabelas-close" wire:click="fecharTabelasPrazoPredefinidas" title="Fechar">✕</button>
                                    </div>
                                    <div class="erp-pdv-parcelas__tabelas-list">
                                        <table class="erp-pdv__grid erp-pdv-parcelas__tabelas-grid">
                                            <thead>
                                                <tr>
                                                    <th>Dias</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($this->finalizarTabelasPrazoPredefinidas as $index => $tabela)
                                                    <tr
                                                        wire:click="selectFinalizarTabelaPredefinida({{ $index }})"
                                                        wire:dblclick="aplicarTabelaPrazoPredefinida"
                                                        wire:key="pdv-tabela-predef-{{ $index }}-{{ $tabela['tabela_prazo_id'] }}"
                                                        id="erp-pdv-tabela-predef-row-{{ $index }}"
                                                        @class([
                                                            'erp-pdv__grid-row',
                                                            'erp-pdv__grid-row--selected' => $this->selectedFinalizarTabelaPredefinidaIndex === $index,
                                                        ])
                                                    >
                                                        <td>{{ $tabela['label'] ?? $tabela['dias'] ?? '—' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="erp-pdv-parcelas__tabelas-actions">
                                        <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="aplicarTabelaPrazoPredefinida">
                                            Enter | Usar tabela
                                        </button>
                                        <button type="button" class="erp-pdv-modal__btn" wire:click="fecharTabelasPrazoPredefinidas">
                                            ESC | Voltar
                                        </button>
                                    </div>
                                </div>
                            @endif

                            <div class="erp-pdv-parcelas__grid-wrap" id="erp-pdv-finalizar-tabela-prazo">
                                <table class="erp-pdv__grid erp-pdv-parcelas__grid">
                                    <thead>
                                        <tr>
                                            <th>Documento</th>
                                            <th>Vencimento</th>
                                            <th class="erp-pdv__grid-col-num">Valor</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($this->finalizarParcelasRows as $index => $row)
                                            <tr
                                                wire:click="selectFinalizarParcelaRow({{ $index }})"
                                                wire:key="pdv-parcela-{{ $index }}"
                                                id="erp-pdv-finalizar-prazo-row-{{ $index }}"
                                                @class([
                                                    'erp-pdv__grid-row',
                                                    'erp-pdv__grid-row--selected' => $this->selectedFinalizarParcelaIndex === $index,
                                                ])
                                            >
                                                <td>{{ $row['documento'] ?? '—' }}</td>
                                                <td>{{ $row['vencimento'] ?? '—' }}</td>
                                                <td class="erp-pdv__grid-col-num">R$ {{ $row['valor'] ?? '0,00' }}</td>
                                            </tr>
                                        @empty
                                            <tr class="erp-pdv__grid-empty">
                                                <td colspan="3">Avulso: Parcelas/Intervalo + F2 | Gerar — ou F8 | Tabelas pré-definidas.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>

                            <footer class="erp-pdv-parcelas__footer">
                                <div class="erp-pdv-parcelas__total">
                                    <span>Total Parcelas</span>
                                    <strong>{{ $this->finalizarParcelasTotalLabel !== '' ? 'R$ '.$this->finalizarParcelasTotalLabel : '' }}</strong>
                                </div>
                                <div class="erp-pdv-parcelas__footer-actions">
                                    <button type="button" class="erp-pdv-modal__btn" wire:click="abrirCarneImpressao">
                                        <kbd>F6</kbd> Carnê
                                    </button>
                                    <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="concluirParcelasCrediario">
                                        <kbd>F7</kbd> Concluir
                                    </button>
                                </div>
                            </footer>

                            @if ($this->finalizarCarneImpressaoAberta)
                                <div class="erp-pdv-carne-print" role="dialog" aria-labelledby="erp-pdv-carne-print-title">
                                    <div class="erp-pdv-carne-print__backdrop" wire:click="fecharCarneImpressao"></div>
                                    <div class="erp-pdv-carne-print__window">
                                        <header class="erp-pdv-carne-print__header">
                                            <h3 id="erp-pdv-carne-print-title">Impressão</h3>
                                            <button type="button" class="erp-pdv-modal__close" wire:click="fecharCarneImpressao" title="Fechar">✕</button>
                                        </header>
                                        <div class="erp-pdv-carne-print__body">
                                            <div class="erp-pdv-carne-print__icon" aria-hidden="true">🖨</div>
                                            <div class="erp-pdv-carne-print__options">
                                                <button type="button" id="erp-pdv-carne-print-a4-capa" class="erp-pdv-carne-print__option" wire:click="escolherCarneImpressaoA4ComCapa">
                                                    <kbd>1</kbd> A4 com capa
                                                </button>
                                                <button type="button" id="erp-pdv-carne-print-a4" class="erp-pdv-carne-print__option" wire:click="escolherCarneImpressaoA4">
                                                    <kbd>2</kbd> A4 só parcelas
                                                </button>
                                                <button type="button" id="erp-pdv-carne-print-bobina" class="erp-pdv-carne-print__option" wire:click="escolherCarneImpressaoBobina80">
                                                    <kbd>3</kbd> bobina 80
                                                </button>
                                                <button type="button" id="erp-pdv-carne-print-sair" class="erp-pdv-carne-print__option erp-pdv-carne-print__option--exit" wire:click="fecharCarneImpressao">
                                                    Sair
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                @elseif (filled($this->finalizarTabelaPrazoLabel))
                    <div class="erp-pdv-finalizar__prazo-resumo">
                        <span>Parcelas:</span>
                        <strong>{{ $this->finalizarTabelaPrazoLabel }}</strong>
                    </div>
                @endif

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
                                    <th><u>F8</u> Forma de Pagamento</th>
                                    <th class="erp-pdv__grid-col-num">Valor</th>
                                    <th class="erp-pdv__grid-col-center">Atalho</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($this->finalizarPagamentos as $index => $pagamento)
                                    @php
                                        $forma = mb_strtoupper($pagamento['forma'] ?? '', 'UTF-8');
                                        $tipo = strtolower($pagamento['tipo'] ?? '');
                                        $linhaCredito = ! empty($pagamento['credito_cliente_linha'])
                                            || \App\Models\ClienteCreditoMovimentacao::isFormaPdv((string) ($pagamento['forma'] ?? ''));
                                        $icone = $linhaCredito ? 'voucher' : (match ($tipo) {
                                            'dinheiro' => 'cash',
                                            'pix' => 'pix',
                                            'cartao_debito' => 'debit',
                                            'cartao_credito' => 'credit',
                                            'crediario' => 'wallet',
                                            'cheque' => 'cheque',
                                            'boleto' => 'boleto',
                                            'deposito', 'tef' => 'transfer',
                                            'troca' => 'voucher',
                                            default => match (true) {
                                                str_contains($forma, 'DINHEIRO') => 'cash',
                                                str_contains($forma, 'PIX') => 'pix',
                                                str_contains($forma, 'DÉBITO'), str_contains($forma, 'DEBITO') => 'debit',
                                                str_contains($forma, 'CRÉDITO'), str_contains($forma, 'CREDITO') => 'credit',
                                                \Unitec\PdvUi\Support\PdvFormas::isFormaCrediario($forma) => 'wallet',
                                                str_contains($forma, 'CHEQUE') => 'cheque',
                                                str_contains($forma, 'BOLETO') => 'boleto',
                                                str_contains($forma, 'TRANSFER'), str_contains($forma, 'DEP'), str_contains($forma, 'TEF') => 'transfer',
                                                str_contains($forma, 'VALE'), str_contains($forma, 'TROCA') => 'voucher',
                                                default => 'cash',
                                            },
                                        });
                                        $temValor = \Unitec\PdvUi\Support\PdvMoney::parseBr($pagamento['valor'] ?? '0') > 0;
                                    @endphp
                                    <tr
                                        wire:click="selectPagamentoRow({{ $index }})"
                                        wire:key="pdv-pagamento-{{ $index }}"
                                        id="erp-pdv-finalizar-row-{{ $index }}"
                                        data-icone="{{ $icone }}"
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
                                                <span class="erp-pdv-finalizar__forma-nome">
                                                    {{ $pagamento['forma'] }}
                                                    @if ($linhaCredito && $this->finalizarCreditoClienteResumo)
                                                        <span class="erp-pdv-finalizar__forma-disponivel"> — disponível R$ {{ $this->finalizarCreditoClienteResumo }}</span>
                                                    @endif


                                                </span>
                                            </span>
                                        </td>
                                        <td class="erp-pdv__grid-col-num">
                                            <span class="erp-pdv-finalizar__valor-wrap">
                                                <span class="erp-pdv-finalizar__valor-rs">R$</span>
                                                <input
                                                    id="erp-pdv-finalizar-valor-{{ $index }}"
                                                    type="text"
                                                    wire:model.blur="finalizarPagamentos.{{ $index }}.valor"
                                                    wire:focus="selectPagamentoRow({{ $index }})"
                                                    class="erp-pdv-finalizar__grid-input"
                                                    data-mask="money-br"
                                                    data-erp-pdv-money-input="1"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                >
                                            </span>
                                        </td>
                                        <td
                                            class="erp-pdv__grid-col-center erp-pdv-finalizar__atalho"
                                            data-erp-pdv-fin-atalho="{{ $pagamento['atalho'] }}"
                                        ><kbd class="erp-pdv-finalizar__kbd">{{ $pagamento['atalho'] }}</kbd></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <aside
                        class="erp-pdv-finalizar__totais-panel"
                        aria-label="Totais da venda"
                        data-erp-fv-ajuste-base="{{ number_format((float) $this->finalizarSubtotalValor(), 2, '.', '') }}"
                    >
                        <div class="erp-pdv-finalizar__totais">
                            <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total">
                                <span class="erp-pdv-finalizar__label">Subtotal:</span>
                                <span class="erp-pdv-finalizar__money" aria-live="polite">
                                    <span class="erp-pdv-finalizar__money-rs">R$</span>
                                    <span class="erp-pdv-finalizar__money-value">{{ $this->finalizarSubtotal }}</span>
                                </span>
                            </label>
                            {{-- Sem wire:model.live: % ↔ R$ no DOM (igual Tela de Vendas). --}}
                            <div class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-fv-fin__ajuste" title="Acréscimo da venda">
                                    <span class="erp-pdv-finalizar__label">Acréscimo:</span>
                                    <div class="erp-fv-fin__ajuste-inputs">
                                        <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                            <span class="erp-fv-fin__ajuste-suffix">%</span>
                                            <input
                                                type="text"
                                                data-erp-fv-ajuste="acrescimo-pct"
                                                value="{{ $this->finalizarForm['acrescimo_venda_pct'] ?? '0,00' }}"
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
                                                data-erp-fv-ajuste="acrescimo-valor"
                                                value="{{ $this->finalizarForm['acrescimo_venda'] ?? '0,00' }}"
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
                            @if ($this->pdvHabilitarDescontoVenda)
                                <div class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-fv-fin__ajuste" title="Desconto da venda">
                                    <span class="erp-pdv-finalizar__label">Ctrl+D - DESCONTO:</span>
                                    <div class="erp-fv-fin__ajuste-inputs">
                                        <label class="erp-fv-fin__ajuste-field" wire:ignore>
                                            <span class="erp-fv-fin__ajuste-suffix">%</span>
                                            <input
                                                type="text"
                                                data-erp-fv-ajuste="desconto-pct"
                                                value="{{ $this->finalizarForm['desconto_venda_pct'] ?? '0,00' }}"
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
                                                data-erp-fv-ajuste="desconto-valor"
                                                value="{{ $this->finalizarForm['desconto_venda'] ?? '0,00' }}"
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
                                    <span class="erp-pdv-finalizar__money-value" data-erp-pdv-fin-restante>{{ $this->finalizarValorRestante }}</span>
                                </span>
                            </label>
                            <label class="erp-pdv-finalizar__field erp-pdv-finalizar__field--total erp-pdv-finalizar__field--troco">
                                <span class="erp-pdv-finalizar__label">Troco:</span>
                                <span class="erp-pdv-finalizar__money" aria-live="polite">
                                    <span class="erp-pdv-finalizar__money-rs">R$</span>
                                    <span class="erp-pdv-finalizar__money-value" data-erp-pdv-fin-troco>{{ $this->finalizarTroco }}</span>
                                </span>
                            </label>
                        </div>
                    </aside>
                </div>

                <div class="erp-pdv-finalizar__footer">
                    <div class="erp-pdv-finalizar__footer-main erp-pdv-finalizar__footer-row">
                        <div class="erp-pdv-finalizar__cpf-wrap">
                            <span class="erp-pdv-finalizar__section-title"><u>F6</u> - CPF na Nota</span>
                            <div class="erp-pdv-finalizar__cpf-input-wrap">
                                <input
                                    id="erp-pdv-finalizar-cpf"
                                    type="text"
                                    wire:model="finalizarForm.cpf_nota"
                                    class="erp-pdv-finalizar__input erp-pdv-finalizar__input--cpf erp-pdv-finalizar__cpf-input"
                                    data-mask="cpf-cnpj"
                                    data-mask-pessoa="fisica"
                                    inputmode="numeric"
                                    maxlength="14"
                                    autocomplete="off"
                                >
                            </div>
                        </div>
                        <div class="erp-pdv-finalizar__informacoes-col">
                            <span class="erp-pdv-finalizar__section-title">Informações Adicionais</span>
                            <div class="erp-pdv-finalizar__informacoes-wrap">
                                <textarea
                                    id="erp-pdv-finalizar-informacoes"
                                    wire:model="finalizarForm.informacoes_adicionais"
                                    class="erp-pdv-finalizar__informacoes"
                                    spellcheck="false"
                                ></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <footer
                class="erp-pdv-modal__footer erp-pdv-finalizar__footer-actions"
                data-operacao-unica="{{ $this->pdvFinalizarOperacaoUnica ?? '' }}"
                data-pix-qr="{{ $this->finalizarTemPixGerarQrcodeComValor() && ! $this->finalizarPixQrConfirmado ? '1' : '0' }}"
                data-supertef="{{ $this->finalizarTemSuperTefComValor() && ! $this->finalizarSuperTefConfirmado ? '1' : '0' }}"
            >
                <div class="erp-pdv-finalizar__operacao-botoes">
                    @foreach ($this->pdvFinalizarOperacaoBotoes as $botao)
                        <button
                            type="button"
                            wire:click="confirmFinalizarComOperacao('{{ $botao['key'] }}')"
                            @class([
                                'erp-pdv-modal__btn',
                                'erp-pdv-finalizar__operacao-btn',
                                'erp-pdv-finalizar__operacao-btn--pedido' => ! $botao['fiscal'],
                                'erp-pdv-finalizar__operacao-btn--fiscal' => $botao['fiscal'],
                                'erp-pdv-modal__btn--primary' => $botao['primary'],
                            ])
                            data-operacao="{{ $botao['key'] }}"
                            data-atalho="{{ $botao['atalho'] }}"
                            id="erp-pdv-finalizar-op-{{ $botao['key'] }}"
                        >
                            <kbd>{{ $botao['atalho'] }}</kbd>
                            <span>{{ $botao['label'] }}</span>
                        </button>
                    @endforeach
                </div>
                <button type="button" wire:click="requestCloseFinalizar" class="erp-pdv-modal__btn erp-pdv-modal__btn--danger">
                    <kbd>Esc</kbd> Cancelar
                </button>
            </footer>

            @if ($this->finalizarSuperTefResolverAberta)
                <div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="erp-pdv-supertef-resolver-title">
                    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
                        <header class="erp-pdv-modal__header">
                            <h2 id="erp-pdv-supertef-resolver-title">SuperTEF</h2>
                        </header>
                        <div class="erp-pdv-modal__body">
                            <p class="erp-pdv-modal__confirm-text">
                                Existe um pagamento anterior pendente nesta maquininha.
                            </p>
                            @if ($this->finalizarSuperTefResolverStatusLabel !== '')
                                <p class="erp-pdv-pix-qr__status">{{ $this->finalizarSuperTefResolverStatusLabel }}</p>
                            @endif
                            @if ($this->finalizarSuperTefResolverDetalhe !== '')
                                <p class="erp-pdv-pix-qr__status">{{ $this->finalizarSuperTefResolverDetalhe }}</p>
                            @endif
                        </div>
                        <footer class="erp-pdv-modal__footer">
                            <button
                                type="button"
                                wire:click="voltarResolverPagamentoAnteriorSuperTef"
                                class="erp-pdv-modal__btn"
                                @disabled($this->finalizarSuperTefResolverBusy)
                            >Voltar</button>
                            @if ($this->finalizarSuperTefResolverConfirmCancelar)
                                <button
                                    type="button"
                                    wire:click="confirmarCancelamentoPagamentoAnteriorSuperTef"
                                    class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                    wire:loading.attr="disabled"
                                    wire:target="confirmarCancelamentoPagamentoAnteriorSuperTef"
                                >Confirmar cancelamento</button>
                            @else
                                <button
                                    type="button"
                                    wire:click="verificarPagamentoAnteriorSuperTef"
                                    class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                    wire:loading.attr="disabled"
                                    wire:target="verificarPagamentoAnteriorSuperTef"
                                    @disabled($this->finalizarSuperTefResolverBusy)
                                >Verificar pagamento anterior</button>
                                @if ($this->finalizarSuperTefResolverPodeCancelar())
                                    <button
                                        type="button"
                                        wire:click="solicitarCancelamentoPagamentoAnteriorSuperTef"
                                        class="erp-pdv-modal__btn"
                                    >Cancelar cobrança anterior</button>
                                @endif
                                @if ($this->finalizarSuperTefResolverPodeTratarPago())
                                    <button
                                        type="button"
                                        wire:click="tratarPagamentoAnteriorAprovadoSuperTef"
                                        class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                    >Tratar pagamento aprovado</button>
                                @endif
                                @if ($this->finalizarSuperTefResolverPosLiberada())
                                    <button
                                        type="button"
                                        wire:click="voltarResolverPagamentoAnteriorSuperTef"
                                        class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                    >Continuar</button>
                                @endif
                            @endif
                        </footer>
                    </div>
                </div>
            @endif

            @if ($this->finalizarSuperTefConfirmNovaCobranca)
                <div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="erp-pdv-supertef-recon-title">
                    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
                        <header class="erp-pdv-modal__header">
                            <h2 id="erp-pdv-supertef-recon-title">SuperTEF</h2>
                        </header>
                        <div class="erp-pdv-modal__body">
                            <p class="erp-pdv-modal__confirm-text">
                                Existe um pagamento anterior aprovado aguardando reconciliação. Deseja iniciar uma nova cobrança para este pedido?
                            </p>
                        </div>
                        <footer class="erp-pdv-modal__footer">
                            <button
                                type="button"
                                wire:click="voltarConfirmacaoNovaCobrancaSuperTef"
                                class="erp-pdv-modal__btn"
                            >Voltar</button>
                            <button
                                type="button"
                                wire:click="confirmarNovaCobrancaSuperTef"
                                class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                wire:loading.attr="disabled"
                                wire:target="confirmarNovaCobrancaSuperTef"
                            >Iniciar nova cobrança</button>
                        </footer>
                    </div>
                </div>
            @endif

            @if ($this->finalizarConfirmImprimir)
                <div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="erp-pdv-finalizar-imprimir-title">
                    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
                        <header class="erp-pdv-modal__header">
                            <h2 id="erp-pdv-finalizar-imprimir-title">Impressão</h2>
                        </header>
                        <div class="erp-pdv-modal__body">
                            <p class="erp-pdv-modal__confirm-text">
                                Deseja imprimir o documento?
                            </p>
                        </div>
                        <footer class="erp-pdv-modal__footer">
                            <button
                                type="button"
                                wire:click="confirmFinalizarImprimir(true)"
                                class="erp-pdv-modal__btn"
                                id="erp-pdv-finalizar-imprimir-sim"
                            >Sim</button>
                            <button
                                type="button"
                                wire:click="confirmFinalizarImprimir(false)"
                                class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                id="erp-pdv-finalizar-imprimir-nao"
                            >Não</button>
                        </footer>
                    </div>
                </div>
            @endif

            @if ($this->finalizarConfirmCadastrarCliente)
                <div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="erp-pdv-finalizar-cadastro-title">
                    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
                        <header class="erp-pdv-modal__header">
                            <h2 id="erp-pdv-finalizar-cadastro-title">Cliente</h2>
                        </header>
                        <div class="erp-pdv-modal__body">
                            <p class="erp-pdv-modal__confirm-text">
                                Cliente não encontrado. Deseja cadastrá-lo agora?
                            </p>
                        </div>
                        <footer class="erp-pdv-modal__footer">
                            <button
                                type="button"
                                wire:click="confirmarCadastrarClienteFinalizar"
                                class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                id="erp-pdv-finalizar-cadastro-sim"
                            >Sim</button>
                            <button
                                type="button"
                                wire:click="cancelarCadastrarClienteFinalizar"
                                class="erp-pdv-modal__btn"
                                id="erp-pdv-finalizar-cadastro-nao"
                            >Não</button>
                        </footer>
                    </div>
                </div>
            @endif

            @if ($this->finalizarConfirmSair)
                <div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="erp-pdv-finalizar-sair-title">
                    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
                        <header class="erp-pdv-modal__header">
                            <h2 id="erp-pdv-finalizar-sair-title">Confirmação</h2>
                        </header>
                        <div class="erp-pdv-modal__body">
                            <p class="erp-pdv-modal__confirm-text">
                                Tem certeza de que deseja sair da tela de forma de pagamento?
                            </p>
                        </div>
                        <footer class="erp-pdv-modal__footer">
                            <button
                                type="button"
                                wire:click="confirmCloseFinalizar"
                                class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                                id="erp-pdv-finalizar-sair-sim"
                            >Sim</button>
                            <button
                                type="button"
                                wire:click="cancelCloseFinalizar"
                                class="erp-pdv-modal__btn"
                                id="erp-pdv-finalizar-sair-nao"
                            >Não</button>
                        </footer>
                    </div>
                </div>
            @endif

            @if (filled($this->finalizarAlertaTitulo))
                <div class="erp-pdv-finalizar-aviso" role="alertdialog" aria-labelledby="erp-pdv-finalizar-aviso-title">
                    <div class="erp-pdv-naoencontrado__box">
                        <div class="erp-pdv-naoencontrado__icon" aria-hidden="true">!</div>
                        <h2 id="erp-pdv-finalizar-aviso-title" class="erp-pdv-naoencontrado__title">
                            {{ $this->finalizarAlertaTitulo }}
                        </h2>
                        @if (filled($this->finalizarAlertaDetalhe))
                            <p class="erp-pdv-naoencontrado__codigo">{{ $this->finalizarAlertaDetalhe }}</p>
                        @endif
                        <button
                            type="button"
                            wire:click="fecharFinalizarAlerta"
                            class="erp-pdv-naoencontrado__btn"
                            id="erp-pdv-finalizar-aviso-ok"
                        >OK</button>
                        @if (! str_contains((string) $this->finalizarAlertaTitulo, 'SUPERTEF'))
                            <p class="erp-pdv-naoencontrado__hint">
                                Preencha o pagamento e clique em OK para continuar.
                            </p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
@endif
