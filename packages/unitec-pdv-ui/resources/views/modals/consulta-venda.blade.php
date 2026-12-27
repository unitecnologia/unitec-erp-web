@if ($this->activeModal === 'consulta_venda')
    @php
        $consultaDocs = $this->consultaVendaDetalhe['documentos'] ?? null;
        $consultaAcao = $this->consultaVendaAcaoPadrao ?? 'documento';
        $consultaAcaoPrimaria = $consultaAcao === 'documento' ? ($consultaDocs['principal'] ?? null) : $consultaAcao;
        $consultaBotoes = [
            'pedido' => ['metodo' => 'imprimirPedidoConsultaVenda', 'label' => 'Pedido', 'kbd' => 'Ctrl+P'],
            'nfce' => ['metodo' => 'imprimirNfceConsultaVenda', 'label' => 'NFC-e', 'kbd' => 'Ctrl+I'],
            'nfe' => ['metodo' => 'imprimirNfeConsultaVenda', 'label' => 'NF-e', 'kbd' => 'Ctrl+E'],
        ];
    @endphp
    <div class="erp-pdv-modal" role="dialog" aria-label="Consulta, reimpressão e estorno de venda" wire:keydown.escape="cancelConsultaVenda">
        <div class="erp-pdv-modal__backdrop" wire:click="cancelConsultaVenda"></div>
        <div class="erp-pdv-modal__window erp-pdv-modal__window--wide erp-pdv-modal__window--consulta-venda">
            <header class="erp-pdv-modal__header">
                <h2>Ctrl+O — Consulta / Reimpressão / Estorno</h2>
            </header>
            <div class="erp-pdv-modal__body erp-pdv-consulta-venda">
                <div class="erp-pdv-consulta-venda__list">
                    <label class="erp-pdv-modal__label" for="erp-pdv-consulta-venda-search">Número da venda, NFC-e ou vendedor</label>
                    <input
                        id="erp-pdv-consulta-venda-search"
                        type="text"
                        wire:model.live.debounce.150ms="consultaVendaSearch"
                        class="erp-pdv-modal__input"
                        data-erp-uppercase
                        autocomplete="off"
                    >
                    <div class="erp-pdv-modal__grid-scroll erp-pdv-consulta-venda__grid-scroll">
                        <table class="erp-pdv__grid erp-pdv__grid--consulta-venda erp-pdv-modal__grid">
                            <colgroup>
                                <col class="erp-pdv-consulta-venda__col-flag">
                                <col class="erp-pdv-consulta-venda__col-numero">
                                <col class="erp-pdv-consulta-venda__col-documento">
                                <col class="erp-pdv-consulta-venda__col-forma">
                                <col class="erp-pdv-consulta-venda__col-total">
                            </colgroup>
                            <thead>
                                <tr>
                                    <th class="erp-pdv__grid-col-flag" aria-label="Marcar"></th>
                                    <th>Número</th>
                                    <th>Documento</th>
                                    <th class="erp-pdv-consulta-venda__col-forma-header">FORMA DE PAGAMENTO</th>
                                    <th class="erp-pdv-consulta-venda__cell-total">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($this->consultaVendaResults as $index => $row)
                                    @php($isSelected = $this->isConsultaVendaRowSelected((int) $index))
                                    <tr
                                        wire:click="selectConsultaVendaRow({{ $index }})"
                                        wire:key="pdv-consulta-venda-{{ $row['venda_id'] ?? $index }}"
                                        id="erp-pdv-consulta-venda-row-{{ $index }}"
                                        @class([
                                            'erp-pdv__grid-row',
                                            'erp-pdv__grid-row--marked' => $isSelected,
                                        ])
                                    >
                                        <td
                                            class="erp-pdv__grid-col-flag"
                                            wire:click.stop="selectConsultaVendaRow({{ $index }})"
                                        >
                                            <span
                                                class="erp-pdv-consulta-venda__checkbox-visual"
                                                aria-hidden="true"
                                            ></span>
                                            <span class="erp-pdv-consulta-venda__checkbox-label">
                                                {{ $isSelected ? 'Marcada' : 'Não marcada' }}
                                            </span>
                                        </td>
                                        <td class="erp-pdv-consulta-venda__cell-numero">{{ $row['numero'] ?? '—' }}</td>
                                        <td class="erp-pdv-consulta-venda__cell-documento" title="{{ $row['documento'] ?? '' }}">{{ $row['documento'] ?? '—' }}</td>
                                        <td class="erp-pdv-consulta-venda__cell-forma" title="{{ $row['forma'] ?? '—' }}">{{ $row['forma'] ?? '—' }}</td>
                                        <td class="erp-pdv-consulta-venda__cell-total">
                                            <div class="erp-pdv-consulta-venda__total-line">
                                                <span class="erp-pdv-consulta-venda__total-currency">R$</span>
                                                <span class="erp-pdv-consulta-venda__total-value">{{ $row['total'] ?? '0,00' }}</span>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr class="erp-pdv__grid-empty">
                                        <td colspan="5">Nenhuma venda neste caixa.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($this->consultaVendaDetalhe)
                    <div class="erp-pdv-consulta-venda__detail">
                        <h3 class="erp-pdv-consulta-venda__detail-title">
                            Venda #{{ $this->consultaVendaDetalhe['numero'] ?? '—' }}
                        </h3>
                        <p class="erp-pdv-consulta-venda__detail-meta">
                            <span>Cliente: {{ $this->consultaVendaDetalhe['cliente'] ?? '—' }}</span>
                            <span>Total: R$ {{ $this->consultaVendaDetalhe['total'] ?? '0,00' }}</span>
                        </p>

                        @if ($consultaDocs)
                            <ul class="erp-pdv-consulta-venda__docs" aria-label="Documentos da venda">
                                @foreach (['nfe', 'nfce', 'pedido'] as $tipoDoc)
                                    @continue(! ($consultaDocs[$tipoDoc]['existe'] ?? false))
                                    <li @class([
                                        'erp-pdv-consulta-venda__doc',
                                        'erp-pdv-consulta-venda__doc--bloqueado' => ! ($consultaDocs[$tipoDoc]['disponivel'] ?? false),
                                    ])>
                                        <strong>{{ $consultaDocs[$tipoDoc]['rotulo'] ?? '' }}</strong>
                                        @if (filled($consultaDocs[$tipoDoc]['motivo'] ?? null))
                                            <small>{{ $consultaDocs[$tipoDoc]['motivo'] }}</small>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <div class="erp-pdv-consulta-venda__section">
                            <strong>Itens</strong>
                            <div class="erp-pdv-consulta-venda__items-scroll">
                                <table class="erp-pdv-consulta-venda__items-grid">
                                    <thead>
                                        <tr>
                                            <th>Descrição</th>
                                            <th class="erp-pdv__grid-col-num">Qtd</th>
                                            <th class="erp-pdv__grid-col-num">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($this->consultaVendaDetalhe['itens'] ?? [] as $item)
                                            <tr>
                                                <td class="erp-pdv-consulta-venda__item-desc">{{ $item['descricao'] ?? '—' }}</td>
                                                <td class="erp-pdv__grid-col-num">
                                                    {{ number_format((float) ($item['quantidade'] ?? 0), 3, ',', '.') }}
                                                </td>
                                                <td class="erp-pdv__grid-col-num">R$ {{ $item['total'] ?? '0,00' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        @if (! empty($this->consultaVendaDetalhe['pagamentos']))
                            <div class="erp-pdv-consulta-venda__section">
                                <strong>Pagamentos</strong>
                                <table class="erp-pdv-consulta-venda__pagamentos-grid">
                                    <tbody>
                                        @foreach ($this->consultaVendaDetalhe['pagamentos'] as $pag)
                                            <tr>
                                                <td>{{ $pag['forma'] ?? '—' }}</td>
                                                <td class="erp-pdv__grid-col-num">R$ {{ $pag['valor'] ?? '0,00' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        <dl class="erp-pdv-consulta-venda__resumo" aria-label="Resumo financeiro da venda">
                            <div class="erp-pdv-consulta-venda__resumo-item">
                                <dt>Subtotal</dt>
                                <dd>R$ {{ $this->consultaVendaDetalhe['subtotal'] ?? '0,00' }}</dd>
                            </div>
                            <div class="erp-pdv-consulta-venda__resumo-item erp-pdv-consulta-venda__resumo-item--total">
                                <dt>Total da venda</dt>
                                <dd>R$ {{ $this->consultaVendaDetalhe['total'] ?? '0,00' }}</dd>
                            </div>
                            <div class="erp-pdv-consulta-venda__resumo-item">
                                <dt>Acréscimo</dt>
                                <dd>R$ {{ $this->consultaVendaDetalhe['acrescimo'] ?? '0,00' }}</dd>
                            </div>
                            <div class="erp-pdv-consulta-venda__resumo-item">
                                <dt>Valor recebido</dt>
                                <dd>{{ filled($this->consultaVendaDetalhe['recebido'] ?? null) ? 'R$ '.$this->consultaVendaDetalhe['recebido'] : '—' }}</dd>
                            </div>
                            <div class="erp-pdv-consulta-venda__resumo-item">
                                <dt>Desconto</dt>
                                <dd>R$ {{ $this->consultaVendaDetalhe['desconto'] ?? '0,00' }}</dd>
                            </div>
                            <div class="erp-pdv-consulta-venda__resumo-item erp-pdv-consulta-venda__resumo-item--troco">
                                <dt>Troco</dt>
                                <dd>R$ {{ $this->consultaVendaDetalhe['troco'] ?? '0,00' }}</dd>
                            </div>
                        </dl>
                    </div>
                @else
                    <div class="erp-pdv-consulta-venda__detail erp-pdv-consulta-venda__detail--empty">
                        <p class="erp-pdv-modal__hint">Selecione uma venda para ver os detalhes.</p>
                    </div>
                @endif
            </div>
            <footer class="erp-pdv-modal__footer">
                @foreach ($consultaBotoes as $tipoDoc => $botao)
                    <button
                        type="button"
                        wire:click="{{ $botao['metodo'] }}"
                        @disabled(! ($consultaDocs[$tipoDoc]['disponivel'] ?? false))
                        title="{{ $consultaDocs[$tipoDoc]['motivo'] ?? ($consultaDocs[$tipoDoc]['rotulo'] ?? '') }}"
                        @class([
                            'erp-pdv-modal__btn',
                            'erp-pdv-modal__btn--primary' => $consultaAcaoPrimaria === $tipoDoc && ($consultaDocs[$tipoDoc]['disponivel'] ?? false),
                        ])
                    ><kbd>{{ $botao['kbd'] }}</kbd> {{ $botao['label'] }}</button>
                @endforeach
                <button
                    type="button"
                    wire:click="requestEstornarConsultaVenda"
                    @disabled(! $consultaDocs)
                    class="erp-pdv-modal__btn erp-pdv-modal__btn--danger"
                ><kbd>F6</kbd> Estornar / Cancelar</button>
                <button type="button" wire:click="cancelConsultaVenda" class="erp-pdv-modal__btn"><kbd>Esc</kbd> Fechar</button>
            </footer>
        </div>
    </div>
@endif
