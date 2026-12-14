@if (isset($getLivewire()->plataformasDaPagina[$record->getKey()]))
    <button
        type="button"
        class="erp-exp-acoes"
        wire:click.stop="abrirAcoesPlataforma({{ $record->getKey() }})"
        title="Ver detalhes e ações da plataforma"
        aria-label="Ver detalhes e ações da plataforma"
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
    </button>
@endif
