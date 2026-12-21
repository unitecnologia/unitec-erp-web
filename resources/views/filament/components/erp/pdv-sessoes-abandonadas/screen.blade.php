@php
    $confirmacao = $this->sessaoConfirmacao();
    $totalSessoes = count($this->sessoes);
@endphp

<div
    class="erp-pdv-sessoes"
    x-data
    x-on:keydown.escape.window="
        if ($wire.confirmOpen) { $event.preventDefault(); $wire.cancelarEncerramento(); }
        else { $event.preventDefault(); $wire.closeScreen(); }
    "
    x-on:keydown.window="
        if ($event.key === 'F5') { $event.preventDefault(); $wire.carregarSessoes(); }
    "
>
    <header class="erp-pdv-sessoes__titlebar">
        <div class="erp-pdv-sessoes__title-wrap">
            <span class="erp-pdv-sessoes__eyebrow">Financeiro</span>
            <span class="erp-pdv-sessoes__title">Sessões PDV Abertas</span>
        </div>
        <button
            type="button"
            class="erp-pdv-sessoes__close"
            wire:click="closeScreen"
            aria-label="Fechar"
            title="ESC | Fechar"
        >&times;</button>
    </header>

    <div class="erp-pdv-sessoes__table-wrap">
        <table class="erp-pdv-sessoes__table">
            <thead>
                <tr>
                    <th>Sessão</th>
                    <th>Situação</th>
                    <th>Terminal</th>
                    <th>Usuário</th>
                    <th>Conta</th>
                    <th>Abertura</th>
                    <th class="is-num">Saldo</th>
                    <th class="is-num">Dinheiro</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->sessoes as $linha)
                    <tr @class([
                        'erp-pdv-sessoes__row',
                        'erp-pdv-sessoes__row--orfa' => $linha['classe'] === 'orfa',
                        'erp-pdv-sessoes__row--abandonada' => $linha['classe'] === 'abandonada',
                        'erp-pdv-sessoes__row--operacao' => $linha['classe'] === 'operacao',
                    ])>
                        <td>#{{ $linha['id'] }}</td>
                        <td>
                            <span @class([
                                'erp-pdv-sessoes__badge',
                                'erp-pdv-sessoes__badge--orfa' => $linha['classe'] === 'orfa',
                                'erp-pdv-sessoes__badge--abandonada' => $linha['classe'] === 'abandonada',
                                'erp-pdv-sessoes__badge--operacao' => $linha['classe'] === 'operacao',
                            ])>{{ $linha['classe_label'] }}</span>
                        </td>
                        <td>{{ $linha['terminal'] }}</td>
                        <td>{{ $linha['usuario'] }}</td>
                        <td>{{ $linha['conta'] }}</td>
                        <td>{{ $linha['aberto_em'] }}</td>
                        <td class="is-num">{{ $linha['saldo_total'] }}</td>
                        <td class="is-num">{{ $linha['saldo_dinheiro'] }}</td>
                        <td class="is-acao">
                            @if ($linha['pode_encerrar'])
                                <button
                                    type="button"
                                    class="erp-pdv-sessoes__btn erp-pdv-sessoes__btn--danger"
                                    wire:click="abrirEncerramento({{ (int) $linha['id'] }})"
                                >
                                    Encerrar
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="erp-pdv-sessoes__empty">Nenhuma sessão PDV aberta nesta empresa.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="erp-pdv-sessoes__counter">
        @if ($totalSessoes === 1)
            1 sessão aberta
        @else
            {{ $totalSessoes }} sessões abertas
        @endif
    </div>

    <div class="erp-pdv-sessoes-actions">
        <button type="button" class="erp-pdv-sessoes-actions__btn erp-pdv-sessoes-actions__btn--primary" wire:click="carregarSessoes" title="Atualizar (F5)">
            <span class="erp-pdv-sessoes-actions__icon">↻</span>
            <span class="erp-pdv-sessoes-actions__label"><kbd>F5</kbd> Atualizar</span>
        </button>
        <button type="button" class="erp-pdv-sessoes-actions__btn erp-pdv-sessoes-actions__btn--close" wire:click="closeScreen" title="Fechar">
            <span class="erp-pdv-sessoes-actions__icon">X</span>
            <span class="erp-pdv-sessoes-actions__label">Fechar</span>
        </button>
    </div>
</div>

@if ($this->confirmOpen && $confirmacao)
    <div class="erp-pdv-sessoes-modal" wire:click="cancelarEncerramento">
        <section class="erp-pdv-sessoes-modal__dialog" role="dialog" aria-modal="true" wire:click.stop>
            <header class="erp-pdv-sessoes-modal__titlebar">
                <div>
                    <h2>Encerrar sessão #{{ $confirmacao['id'] }}</h2>
                    <p>{{ $confirmacao['classe_label'] }} · {{ $confirmacao['terminal'] }} · {{ $confirmacao['conta'] }}</p>
                </div>
            </header>
            <div class="erp-pdv-sessoes-modal__body">
                @if (($confirmacao['classe'] ?? '') === 'operacao')
                    <p class="erp-pdv-sessoes-modal__aviso">
                        Terminal ativo. Confira se não há venda em andamento.
                    </p>
                @endif
                <dl>
                    <div>
                        <dt>Saldo da sessão</dt>
                        <dd>R$ {{ $confirmacao['saldo_total'] }}</dd>
                    </div>
                    <div>
                        <dt>Saldo em dinheiro</dt>
                        <dd>R$ {{ $confirmacao['saldo_dinheiro'] }}</dd>
                    </div>
                </dl>
                <label>
                    <span>Dinheiro contado</span>
                    <input
                        type="text"
                        wire:model="dinheiroInformado"
                        data-mask="money-br"
                        data-erp-keep-empty="1"
                        inputmode="decimal"
                        autocomplete="off"
                        placeholder="0,00"
                    >
                    <small>Informe o valor conferido. R$ 0,00 é aceito quando digitado.</small>
                </label>
                <label>
                    <span>Motivo do encerramento</span>
                    <textarea
                        wire:model="motivoEncerramento"
                        rows="3"
                        maxlength="240"
                        autocomplete="off"
                    ></textarea>
                </label>
                <label class="erp-pdv-sessoes-modal__check">
                    <input type="checkbox" wire:model="confirmacaoEncerramento">
                    <span>Confirmo o encerramento desta sessão PDV.</span>
                </label>
            </div>
            <footer>
                <button type="button" class="erp-pdv-sessoes__btn" wire:click="cancelarEncerramento">
                    Cancelar
                </button>
                <button type="button" class="erp-pdv-sessoes__btn erp-pdv-sessoes__btn--danger" wire:click="confirmarEncerramento">
                    Confirmar encerramento
                </button>
            </footer>
        </section>
    </div>
@endif
