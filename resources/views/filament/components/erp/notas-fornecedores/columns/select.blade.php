@php
    $record = $getRecord();
    $marcado = (int) $this->highlightedRecordId === (int) $record->getKey();
@endphp

<input
    type="checkbox"
    class="erp-nf-forn__check"
    @if ($marcado) checked @endif
    data-nf-forn-id="{{ $record->getKey() }}"
    wire:click.stop="alternarSelecionado({{ $record->getKey() }}, $event.target.checked)"
    wire:key="nf-forn-sel-{{ $record->getKey() }}-{{ $marcado ? '1' : '0' }}"
    title="{{ $marcado ? 'Desmarcar nota' : 'Marcar nota' }}"
    aria-label="{{ $marcado ? 'Desmarcar nota' : 'Marcar nota' }}"
/>
