<div
    @class([
        'erp-pdv',
        'erp-pdv--click-guard',
        'erp-pdv--fonte-grade-'.$this->pdvFonteGrade,
    ])
    data-caixa-aberto="{{ $this->caixaAberto ? '1' : '0' }}"
    data-exibe-f4="1"
    data-permite-desconto-item="{{ $this->pdvPermitirDescontoItem ? '1' : '0' }}"
    data-som-ativo="{{ $this->pdvSomAtivo ? '1' : '0' }}"
    data-exibe-mesas="{{ $this->pdvExibeMesas ? '1' : '0' }}"
    data-caixa-rapido="{{ $this->pdvCaixaRapido ? '1' : '0' }}"
    data-ler-peso-balanca="{{ $this->pdvLerPesoBalanca ? '1' : '0' }}"
    data-balanca-settings='@json($this->pdvBalancaSettings)'
    data-busca-balanca-barras="{{ $this->pdvBuscaBalancaBarras ? '1' : '0' }}"
    data-usa-tef="{{ $this->pdvUsaTef ? '1' : '0' }}"
    data-fonte-grade="{{ $this->pdvFonteGrade }}"
>
    {{-- Fonte única: mesmas telas/modais do PDV offline. --}}
    @include('pdvui::screen')

    @if ($this->overlayNfeOpen ?? false)
        <div
            class="erp-pdv-overlay erp-pdv-overlay--nfe"
            role="dialog"
            aria-modal="true"
            aria-label="NF-e Modelo 55"
            data-erp-pdv-overlay-type="nfe"
        >
            <div class="erp-pdv-overlay__backdrop"></div>

            <div class="erp-pdv-overlay__panel">
                <iframe
                    src="{{ $this->nfeOverlayUrl }}"
                    class="erp-pdv-overlay__iframe"
                    title="NF-e Modelo 55"
                    data-erp-pdv-overlay-iframe
                ></iframe>
            </div>
        </div>
    @endif

    @if ($this->pdvExibeMesas)
        @include('filament.components.erp.pdv.mesas.transferir-modal')
        @include('filament.components.erp.pdv.mesas.confirm-modals')
    @endif
</div>

@include('filament.components.erp.form-scripts')
@php
    $pdvOverlayFitJsPath = public_path('js/erp-form-overlay-fit.js');
    $pdvOverlayFitJsVersion = is_file($pdvOverlayFitJsPath) ? (string) filemtime($pdvOverlayFitJsPath) : (string) time();
@endphp
<script src="{{ asset('js/erp-form-overlay-fit.js') }}?v={{ $pdvOverlayFitJsVersion }}" defer></script>
