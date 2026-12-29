@php
    $record = $getRecord();
    $key = (string) (int) $record->getKey();
    $marcado = in_array($key, $this->selecionados, true);
@endphp

<input
    type="checkbox"
    class="erp-estoque-transf-list__check"
    value="{{ $key }}"
    @checked($marcado)
    wire:key="transf-sel-{{ $key }}-{{ $marcado ? '1' : '0' }}"
    x-data
    @click.stop="
        const row = $el.closest('.fi-ta-row');
        if (row) {
            row.classList.toggle('erp-estoque-transf-row--checked', $el.checked);
        }
        $wire.syncSelecionado({{ (int) $record->getKey() }}, $el.checked);
    "
    aria-label="Selecionar transferência {{ $record->numero }}"
>
