@if ($this->showTransferForm)
    @php
        $somenteLeitura = (bool) $this->transferFormSomenteLeitura;
        $depositos = $this->depositosEmpresaAtiva();
        $totais = $this->transferTotais();
        $tiposPreco = $this->tiposPrecoTransferencia();
        $tipoPreco = \App\Support\Erp\EstoqueTransferenciaPreco::normalizar((string) ($this->transferForm['tipo_preco'] ?? ''));
        $precoDigitado = $tipoPreco === \App\Support\Erp\EstoqueTransferenciaPreco::DIGITADO;
        $dataIso = (string) ($this->transferForm['data'] ?? '');
        $dataBr = $dataIso;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dataIso, $dataPartes) === 1) {
            $dataBr = $dataPartes[3].'/'.$dataPartes[2].'/'.$dataPartes[1];
        }
        $origemId = (string) ($this->transferForm['estoque_origem_id'] ?? '');
        $destinoId = (string) ($this->transferForm['estoque_destino_id'] ?? '');
        $origemLabel = '—';
        $destinoLabel = '—';
        foreach ($depositos as $dep) {
            if ((string) $dep['id'] === $origemId) {
                $origemLabel = $dep['label'];
            }
            if ((string) $dep['id'] === $destinoId) {
                $destinoLabel = $dep['label'];
            }
        }
    @endphp
    <div
        class="erp-estoque-transf-modal"
        data-erp-transf-readonly="{{ $somenteLeitura ? '1' : '0' }}"
        data-erp-transf-digitado="{{ (! $somenteLeitura && $precoDigitado) ? '1' : '0' }}"
        x-on:keydown.escape.window="$wire.handleTransferEscape()"
    >
        <div class="erp-estoque-transf-modal__backdrop" wire:click="closeTransferForm"></div>

        <div class="erp-estoque-transf-modal__window" role="dialog" aria-modal="true" aria-labelledby="erp-transf-modal-title" wire:click.stop>
            <div class="erp-estoque-transf-modal__titlebar">
                <span id="erp-transf-modal-title">
                    {{ $somenteLeitura ? 'Transferência '.$this->transferForm['numero'] : 'Transferência de Estoque' }}
                </span>
                <button type="button" class="erp-estoque-transf-modal__close" wire:click="closeTransferForm" title="Fechar">✕</button>
            </div>

            <div class="erp-estoque-transf-modal__body">
                <section class="erp-estoque-transf-modal__panel erp-estoque-transf-modal__panel--topo">
                    <div class="erp-estoque-transf-modal__meta">
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--xs erp-estoque-transf-modal__field--locked">
                            <span>Número</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['numero'] ?? '' }}">
                        </div>
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--sm erp-estoque-transf-modal__field--locked">
                            <span>Data</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $dataBr }}">
                        </div>
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--xs erp-estoque-transf-modal__field--locked">
                            <span>Situação</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['situacao'] ?? '' }}">
                        </div>
                        @if ($somenteLeitura)
                            <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--md erp-estoque-transf-modal__field--locked">
                                <span>Tipo de preço</span>
                                <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $tiposPreco[$tipoPreco] ?? $tipoPreco }}">
                            </div>
                        @else
                            <label class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--md">
                                <span>Tipo de preço</span>
                                <select wire:model.live="transferForm.tipo_preco">
                                    @foreach ($tiposPreco as $valor => $rotulo)
                                        <option value="{{ $valor }}">{{ $rotulo }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                        <label class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow">
                            <span>Observações</span>
                            <input type="text" wire:model="transferForm.observacoes" @disabled($somenteLeitura) maxlength="250" autocomplete="off">
                        </label>
                    </div>
                    <div class="erp-estoque-transf-modal__meta erp-estoque-transf-modal__meta--sub">
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--md erp-estoque-transf-modal__field--locked">
                            <span>Usuário</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['usuario'] ?? '—' }}">
                        </div>
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--md erp-estoque-transf-modal__field--locked">
                            <span>Aceite</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['aceite'] ?? '—' }}">
                        </div>
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--sm erp-estoque-transf-modal__field--locked">
                            <span>Data aceite</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['aceite_em'] ?? '—' }}">
                        </div>
                        <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow erp-estoque-transf-modal__field--locked">
                            <span>Fiscal</span>
                            <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['fiscal'] ?? 'Interna — sem NF-e' }}">
                        </div>
                    </div>
                    <div class="erp-estoque-transf-modal__meta erp-estoque-transf-modal__meta--sub">
                        @if ($somenteLeitura)
                            <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow erp-estoque-transf-modal__field--locked">
                                <span>Funcionário responsável</span>
                                <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['funcionario'] ?? '—' }}">
                            </div>
                            <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow erp-estoque-transf-modal__field--locked">
                                <span>Plano de contas</span>
                                <input type="text" readonly tabindex="-1" data-erp-locked="1" aria-readonly="true" value="{{ $this->transferForm['plano_contas'] ?? '—' }}">
                            </div>
                        @else
                            <label class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow">
                                <span>Funcionário responsável</span>
                                <select wire:model="transferForm.funcionario_id">
                                    <option value="">Selecione…</option>
                                    @foreach ($this->transferFuncionarios as $func)
                                        <option value="{{ $func['id'] }}">{{ $func['label'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--grow">
                                <span>Plano de contas</span>
                                <select wire:model="transferForm.plano_conta_id">
                                    <option value="">Selecione…</option>
                                    @foreach ($this->transferPlanosContas as $plano)
                                        <option value="{{ $plano['id'] }}">{{ $plano['label'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endif
                    </div>

                    <div class="erp-estoque-transf-modal__depositos">
                        <label class="erp-estoque-transf-modal__deposito erp-estoque-transf-modal__deposito--origem">
                            <span>Origem</span>
                            @if ($somenteLeitura)
                                <strong>{{ $origemLabel }}</strong>
                            @else
                                <select wire:model.live="transferForm.estoque_origem_id">
                                    <option value="">Selecione…</option>
                                    @foreach ($depositos as $dep)
                                        <option value="{{ $dep['id'] }}">{{ $dep['label'] }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </label>

                        <button
                            type="button"
                            class="erp-estoque-transf-modal__invert"
                            wire:click="inverterDepositos"
                            @disabled($somenteLeitura)
                            title="Inverter origem e destino"
                        >⇄</button>

                        <label class="erp-estoque-transf-modal__deposito erp-estoque-transf-modal__deposito--destino">
                            <span>Destino</span>
                            @if ($somenteLeitura)
                                <strong>{{ $destinoLabel }}</strong>
                            @else
                                <select wire:model.live="transferForm.estoque_destino_id">
                                    <option value="">Selecione…</option>
                                    @foreach ($depositos as $dep)
                                        <option value="{{ $dep['id'] }}">{{ $dep['label'] }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </label>
                    </div>
                </section>

                @unless ($somenteLeitura)
                    <section class="erp-estoque-transf-modal__panel erp-estoque-transf-modal__panel--busca">
                        <div class="erp-estoque-transf-modal__atalhos">
                            <button type="button" class="erp-estoque-transf-modal__btn" wire:click="repetirUltimaTransferencia">
                                Repetir última transferência
                            </button>
                            <button type="button" class="erp-estoque-transf-modal__btn" wire:click="reporSaidasDestino">
                                Repor saídas
                            </button>
                            <div class="erp-estoque-transf-modal__periodo" role="group" aria-label="Período da reposição">
                                <label>
                                    <input type="radio" wire:model.live="transferForm.reposicao_periodo" value="hoje">
                                    Hoje
                                </label>
                                <label>
                                    <input type="radio" wire:model.live="transferForm.reposicao_periodo" value="ontem">
                                    Ontem
                                </label>
                                <label>
                                    <input type="radio" wire:model.live="transferForm.reposicao_periodo" value="personalizado">
                                    Personalizado
                                </label>
                                @if (($this->transferForm['reposicao_periodo'] ?? 'hoje') === 'personalizado')
                                    <input type="date" wire:model="transferForm.reposicao_de" class="erp-estoque-transf-modal__periodo-data">
                                    <span>a</span>
                                    <input type="date" wire:model="transferForm.reposicao_ate" class="erp-estoque-transf-modal__periodo-data">
                                @endif
                            </div>
                        </div>
                        <div class="erp-estoque-transf-modal__inclusao">
                            <label class="erp-estoque-transf-modal__busca">
                                <span>Código / barras / descrição</span>
                                <div class="erp-estoque-transf-modal__busca-wrap">
                                    <input
                                        id="erp-transf-busca"
                                        type="text"
                                        data-erp-transf-busca
                                        autocomplete="off"
                                        placeholder="Bipe ou digite e pressione Enter"
                                    >
                                    <div class="erp-estoque-transf-modal__suggest" data-erp-transf-suggest hidden></div>
                                </div>
                            </label>
                            <label class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--inc">
                                <span>Quantidade</span>
                                <input
                                    type="text"
                                    data-erp-transf-inc-qtd
                                    value="{{ $this->transferInclusaoQtd }}"
                                    inputmode="decimal"
                                    autocomplete="off"
                                >
                            </label>
                            <div class="erp-estoque-transf-modal__field erp-estoque-transf-modal__field--inc{{ $precoDigitado ? '' : ' erp-estoque-transf-modal__field--locked' }}">
                                <span>Valor Unitário</span>
                                <input
                                    type="text"
                                    data-erp-transf-inc-preco
                                    value="{{ $this->transferInclusaoValor }}"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    @if (! $precoDigitado)
                                        readonly
                                        tabindex="-1"
                                        data-erp-locked="1"
                                        aria-readonly="true"
                                    @endif
                                >
                            </div>
                        </div>
                    </section>
                @endunless

                <section class="erp-estoque-transf-modal__panel erp-estoque-transf-modal__panel--itens">
                    <div class="erp-estoque-transf-modal__grid-wrap">
                        <table class="erp-estoque-transf-modal__grid">
                            <thead>
                                <tr>
                                    <th>Código</th>
                                    <th>Produto</th>
                                    <th>Unidade</th>
                                    <th>Saldo Origem</th>
                                    <th>Saldo Destino</th>
                                    <th>Qtd. Transferir</th>
                                    <th>Valor Unitário</th>
                                    <th>Total</th>
                                    <th>Saldo Final Origem</th>
                                    <th>Saldo Final Destino</th>
                                    @unless ($somenteLeitura)
                                        <th class="erp-estoque-transf-modal__col-acao"></th>
                                    @endunless
                                </tr>
                            </thead>
                            <tbody data-erp-transf-grid>
                                @forelse ($this->transferItens as $idx => $item)
                                    @php
                                        $qtdN = \App\Support\Erp\BrDecimal::parse($item['qtd'] ?? 0, 3);
                                        $origemN = (float) ($item['saldo_origem_n'] ?? 0);
                                        $destinoN = (float) ($item['saldo_destino_n'] ?? 0);
                                        $unitN = (float) ($item['valor_unitario_n'] ?? 0);
                                    @endphp
                                    <tr
                                        data-erp-transf-row="{{ $idx }}"
                                        data-saldo-origem="{{ $origemN }}"
                                        data-saldo-destino="{{ $destinoN }}"
                                        data-valor-unitario="{{ $unitN }}"
                                    >
                                        <td>{{ $item['codigo'] }}</td>
                                        <td class="erp-estoque-transf-modal__prod" title="{{ $item['descricao'] }}">{{ $item['descricao'] }}</td>
                                        <td class="erp-estoque-transf-modal__un">{{ $item['unidade'] }}</td>
                                        <td class="erp-estoque-transf-modal__num" data-erp-transf-saldo-origem>{{ $item['saldo_origem'] }}</td>
                                        <td class="erp-estoque-transf-modal__num" data-erp-transf-saldo-destino>{{ $item['saldo_destino'] }}</td>
                                        <td class="erp-estoque-transf-modal__num">
                                            @if ($somenteLeitura)
                                                {{ $item['qtd'] }}
                                            @else
                                                <input
                                                    type="text"
                                                    class="erp-estoque-transf-modal__qtd"
                                                    data-erp-transf-qtd
                                                    data-row-index="{{ $idx }}"
                                                    value="{{ $item['qtd'] }}"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                >
                                            @endif
                                        </td>
                                        <td class="erp-estoque-transf-modal__num">
                                            @if (! $somenteLeitura && $precoDigitado)
                                                <input
                                                    type="text"
                                                    class="erp-estoque-transf-modal__qtd"
                                                    data-erp-transf-preco
                                                    data-row-index="{{ $idx }}"
                                                    value="{{ $item['valor_unitario'] ?? '0,00' }}"
                                                    inputmode="decimal"
                                                    autocomplete="off"
                                                >
                                            @else
                                                <span data-erp-transf-unitario>{{ $item['valor_unitario'] ?? '0,00' }}</span>
                                            @endif
                                        </td>
                                        <td class="erp-estoque-transf-modal__num" data-erp-transf-total>{{ $item['valor_total'] ?? '0,00' }}</td>
                                        <td class="erp-estoque-transf-modal__num" data-erp-transf-final-origem>{{ number_format($origemN - $qtdN, 3, ',', '.') }}</td>
                                        <td class="erp-estoque-transf-modal__num" data-erp-transf-final-destino>{{ number_format($destinoN + $qtdN, 3, ',', '.') }}</td>
                                        @unless ($somenteLeitura)
                                            <td class="erp-estoque-transf-modal__acao">
                                                <button type="button" data-erp-transf-remove="{{ $idx }}" title="Remover" aria-label="Remover">✕</button>
                                            </td>
                                        @endunless
                                    </tr>
                                @empty
                                    <tr data-erp-transf-empty>
                                        <td colspan="{{ $somenteLeitura ? 10 : 11 }}">Nenhum item</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                @if ($somenteLeitura && $this->transferMovimentacoes !== [])
                    <section class="erp-estoque-transf-modal__panel erp-estoque-transf-modal__panel--hist">
                        <div class="erp-estoque-transf-modal__hist-wrap">
                            <table class="erp-estoque-transf-modal__hist">
                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th>Tipo</th>
                                        <th>Depósito</th>
                                        <th>Qtd</th>
                                        <th>Saldo ant.</th>
                                        <th>Saldo at.</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($this->transferMovimentacoes as $mov)
                                        <tr>
                                            <td>{{ $mov['data'] }}</td>
                                            <td>{{ $mov['tipo'] }}</td>
                                            <td>{{ $mov['deposito'] }}</td>
                                            <td>{{ $mov['qtd'] }}</td>
                                            <td>{{ $mov['saldo_antes'] }}</td>
                                            <td>{{ $mov['saldo_depois'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif
            </div>

            <footer class="erp-estoque-transf-modal__footer">
                <div class="erp-estoque-transf-modal__totais">
                    <span>Produtos: <strong data-erp-transf-total-produtos>{{ $totais['produtos'] }}</strong></span>
                    <span>Quantidade: <strong data-erp-transf-total-qtd>{{ $totais['quantidade'] }}</strong></span>
                    <span>Valor: <strong data-erp-transf-total-valor>{{ $totais['valor'] ?? '0,00' }}</strong></span>
                </div>
                <div class="erp-estoque-transf-modal__acoes">
                    <span class="erp-estoque-transf-modal__status" data-erp-transf-status hidden></span>
                    <button type="button" class="erp-estoque-transf-modal__btn" data-erp-transf-print>Imprimir</button>
                    <button type="button" class="erp-estoque-transf-modal__btn" wire:click="closeTransferForm">
                        {{ $somenteLeitura ? 'Fechar' : 'Cancelar' }}
                    </button>
                    @unless ($somenteLeitura)
                        <button
                            type="button"
                            class="erp-estoque-transf-modal__btn erp-estoque-transf-modal__btn--ok"
                            data-erp-transf-confirm
                            wire:loading.attr="disabled"
                            wire:target="confirmarTransferencia"
                        >
                            <span data-erp-transf-confirm-idle>Confirmar (F5)</span>
                            <span data-erp-transf-confirm-busy hidden>Confirmando…</span>
                        </button>
                    @endunless
                </div>
            </footer>
        </div>
    </div>
@endif
