@php
    /** @var \App\Models\DevolucaoCompra $record */
    $numeroNota = trim((string) ($record->compra?->numero_nota ?? ''));
    $numeroNota = $numeroNota !== '' ? (ltrim($numeroNota, '0') ?: $numeroNota) : '';
@endphp

@if ($numeroNota !== '')
    <button
        type="button"
        class="erp-devcompra__nota-link"
        wire:click.stop="openNotaOriginal({{ (int) $record->id }})"
        title="Visualizar a nota de entrada"
    >
        <span>{{ $numeroNota }}</span>
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
    </button>
@else
    <span class="erp-devcompra__garantia-empty">—</span>
@endif
