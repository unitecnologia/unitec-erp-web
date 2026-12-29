@if ($this->viewModalOpen)
    @php
        $conta = $this->viewModalData['conta'] ?? [];
        $fornecedor = $this->viewModalData['fornecedor'] ?? [];
        $parcelas = $this->viewModalData['parcelas'] ?? [];
        $pagamentos = $this->viewModalData['pagamentos'] ?? [];
    @endphp

    <div
        class="erp-lookup-modal erp-pagar-view-modal"
        wire:keydown.escape.window="closeContaPagarView"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeContaPagarView"></div>

        <div
            class="erp-lookup-modal__window erp-pagar-view-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-pagar-view-modal-title"
        >
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-pagar-view-modal-title">{{ $this->viewModalData['titulo'] ?? 'Conta a pagar' }}</span>
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    wire:click="closeContaPagarView"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-lookup-modal__body erp-pagar-view-modal__body">
                <div class="erp-pagar-view-modal__section erp-pagar-view-modal__section--resumo">
                    <h3 class="erp-pagar-view-modal__section-title">Título</h3>
                    <div class="erp-pagar-view-modal__fields">
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Número</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['numero'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Documento</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['documento'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Núm. compra</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['num_compra'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Nota fiscal</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['nota_fiscal'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field erp-pagar-view-modal__field--wide">
                            <span class="erp-pagar-view-modal__label">Histórico</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['historico'] ?? '—' }}</span>
                        </div>
                    </div>
                    <div class="erp-pagar-view-modal__fields">
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Emissão</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['emissao'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Vencimento</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['vencimento'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Competência</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['competencia'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Pago em</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['pago_em'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Situação</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['situacao'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field erp-pagar-view-modal__field--wide">
                            <span class="erp-pagar-view-modal__label">Plano DRE</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['plano'] ?? '—' }}</span>
                        </div>
                    </div>
                    <div class="erp-pagar-view-modal__fields">
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Valor</span>
                            <span class="erp-pagar-view-modal__value erp-pagar-view-modal__value--valor">{{ $conta['valor'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Desconto</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['desconto'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Juros</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['juros'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Multa</span>
                            <span class="erp-pagar-view-modal__value">{{ $conta['multa'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Pago</span>
                            <span class="erp-pagar-view-modal__value erp-pagar-view-modal__value--pago">{{ $conta['valor_pago'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Saldo</span>
                            <span class="erp-pagar-view-modal__value erp-pagar-view-modal__value--saldo">{{ $conta['saldo'] ?? '—' }}</span>
                        </div>
                    </div>
                </div>

                <div class="erp-pagar-view-modal__section erp-pagar-view-modal__section--resumo">
                    <h3 class="erp-pagar-view-modal__section-title">Fornecedor</h3>
                    <div class="erp-pagar-view-modal__fields">
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Nome</span>
                            <span class="erp-pagar-view-modal__value">{{ $fornecedor['nome'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Fantasia</span>
                            <span class="erp-pagar-view-modal__value">{{ $fornecedor['fantasia'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">CPF/CNPJ</span>
                            <span class="erp-pagar-view-modal__value">{{ $fornecedor['cpf_cnpj'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Telefone</span>
                            <span class="erp-pagar-view-modal__value">{{ $fornecedor['fone'] ?? '—' }}</span>
                        </div>
                        <div class="erp-pagar-view-modal__field">
                            <span class="erp-pagar-view-modal__label">Cidade/UF</span>
                            <span class="erp-pagar-view-modal__value">{{ ($fornecedor['cidade'] ?? '—') . ' / ' . ($fornecedor['uf'] ?? '—') }}</span>
                        </div>
                    </div>
                </div>

                <div class="erp-pagar-view-modal__section">
                    <h3 class="erp-pagar-view-modal__section-title">Parcelas</h3>
                    <div class="erp-pagar-view-modal__grid-wrap">
                        <table class="erp-pagar-view-modal__grid">
                            <thead>
                                <tr>
                                    <th>Nº</th>
                                    <th>Documento</th>
                                    <th>Vencimento</th>
                                    <th class="erp-pagar-view-modal__num">Valor</th>
                                    <th class="erp-pagar-view-modal__num">Valor pago</th>
                                    <th class="erp-pagar-view-modal__num">Saldo</th>
                                    <th>Situação</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($parcelas as $parcela)
                                    <tr @class(['erp-pagar-view-modal__row--atual' => ($parcela['atual'] ?? '0') === '1'])>
                                        <td class="erp-pagar-view-modal__center">{{ $parcela['numero'] ?? '—' }}</td>
                                        <td>{{ $parcela['documento'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__center">{{ $parcela['vencimento'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $parcela['valor'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $parcela['valor_pago'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $parcela['saldo'] ?? '—' }}</td>
                                        <td>{{ $parcela['situacao'] ?? '—' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="erp-pagar-view-modal__empty">Nenhuma parcela encontrada.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="erp-pagar-view-modal__section">
                    <h3 class="erp-pagar-view-modal__section-title">Pagamentos</h3>
                    <div class="erp-pagar-view-modal__grid-wrap">
                        <table class="erp-pagar-view-modal__grid">
                            <thead>
                                <tr>
                                    <th>Data</th>
                                    <th class="erp-pagar-view-modal__num">Valor pago</th>
                                    <th class="erp-pagar-view-modal__num">Juros</th>
                                    <th class="erp-pagar-view-modal__num">Multa</th>
                                    <th class="erp-pagar-view-modal__num">Desconto</th>
                                    <th>Forma</th>
                                    <th>Plano</th>
                                    <th>Conta</th>
                                    <th>Cheque</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($pagamentos as $pagamento)
                                    <tr>
                                        <td class="erp-pagar-view-modal__center">{{ $pagamento['data'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $pagamento['valor_pago'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $pagamento['juros'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $pagamento['multa'] ?? '—' }}</td>
                                        <td class="erp-pagar-view-modal__num">{{ $pagamento['desconto'] ?? '—' }}</td>
                                        <td>{{ $pagamento['forma'] ?? '—' }}</td>
                                        <td>{{ $pagamento['plano'] ?? '—' }}</td>
                                        <td>{{ $pagamento['conta'] ?? '—' }}</td>
                                        <td>{{ $pagamento['cheque'] ?? '—' }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="9" class="erp-pagar-view-modal__empty">Nenhuma baixa registrada para este título.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="erp-pagar-view-modal__footer">
                <button
                    type="button"
                    class="erp-pagar-view-modal__fechar"
                    wire:click="closeContaPagarView"
                >Fechar</button>
            </div>
        </div>
    </div>
@endif
