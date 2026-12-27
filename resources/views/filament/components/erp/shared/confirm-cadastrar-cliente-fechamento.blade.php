{{-- Sim/Não: CPF/CNPJ válido não cadastrado no fechamento (OS / FV). --}}
@php
    $titleId = $titleId ?? 'erp-fin-cadastro-cliente-title';
    $simId = $simId ?? 'erp-fin-cadastro-cliente-sim';
    $naoId = $naoId ?? 'erp-fin-cadastro-cliente-nao';
    $confirmAction = $confirmAction ?? 'confirmarCadastrarClienteFinalizar';
    $cancelAction = $cancelAction ?? 'cancelarCadastrarClienteFinalizar';
@endphp
<div class="erp-pdv-finalizar__confirm" role="dialog" aria-labelledby="{{ $titleId }}">
    <div class="erp-pdv-finalizar__confirm-window erp-pdv-modal__window erp-pdv-modal__window--small">
        <header class="erp-pdv-modal__header">
            <h2 id="{{ $titleId }}">Cliente</h2>
        </header>
        <div class="erp-pdv-modal__body">
            <p class="erp-pdv-modal__confirm-text">
                Cliente não encontrado. Deseja cadastrá-lo agora?
            </p>
        </div>
        <footer class="erp-pdv-modal__footer">
            <button
                type="button"
                wire:click="{{ $confirmAction }}"
                class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                id="{{ $simId }}"
            >Sim</button>
            <button
                type="button"
                wire:click="{{ $cancelAction }}"
                class="erp-pdv-modal__btn"
                id="{{ $naoId }}"
            >Não</button>
        </footer>
    </div>
</div>
