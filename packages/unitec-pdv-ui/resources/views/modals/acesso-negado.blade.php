@if (($this->activeModal ?? null) === 'acesso_negado')
    <div class="erp-pdv-modal erp-pdv-modal--centered" role="dialog" aria-labelledby="erp-pdv-acesso-negado-title">
        <div class="erp-pdv-modal__backdrop erp-pdv-modal__backdrop--solid"></div>
        <div class="erp-pdv-modal__window erp-pdv-modal__window--small">
            <header class="erp-pdv-modal__header">
                <h2 id="erp-pdv-acesso-negado-title">{{ $this->pdvAcessoNegadoTitle }}</h2>
            </header>
            <div class="erp-pdv-modal__body">
                @foreach ($this->pdvAcessoNegadoLines as $linha)
                    <p class="erp-pdv-modal__hint">{!! $linha !!}</p>
                @endforeach
                @if (filled($this->pdvAcessoNegadoHint ?? null))
                    <p class="erp-pdv-modal__hint">{{ $this->pdvAcessoNegadoHint }}</p>
                @endif
            </div>
            <footer class="erp-pdv-modal__footer">
                <button type="button" wire:click="dismissPdvAcessoNegado" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary">Voltar</button>
            </footer>
        </div>
    </div>
@endif
