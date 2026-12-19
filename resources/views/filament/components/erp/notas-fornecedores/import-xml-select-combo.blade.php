@props([
    'value' => '',
    'itemIndex' => 0,
    'field' => 'grupo',
    'title' => '',
    'emptyLabel' => '—',
    'panelWidth' => 180,
    'enterNav' => false,
    'center' => false,
])

@php
    $current = trim((string) $value);
    $display = $current !== '' ? $current : $emptyLabel;
@endphp

<div class="erp-nf-xml-combo {{ $center ? 'erp-nf-xml-combo--center' : '' }}">
    <button
        type="button"
        class="erp-nf-xml-combo__trigger erp-nf-forn-import-xml-modal__cell-input"
        data-xml-combo-trigger
        data-combo-type="{{ $field }}"
        data-item-index="{{ (int) $itemIndex }}"
        data-value="{{ $current }}"
        data-empty-label="{{ $emptyLabel }}"
        data-panel-width="{{ (int) $panelWidth }}"
        onclick="event.stopPropagation(); window.dispatchEvent(new CustomEvent('erp-nf-xml-open-combo', { detail: { btn: this } }))"
        @if ($enterNav) data-erp-xml-enter @endif
        title="{{ $title !== '' ? $title : 'Selecionar' }}"
    >
        <span class="erp-nf-xml-combo__value">{{ $display }}</span>
        <span class="erp-nf-xml-combo__chevron" aria-hidden="true"></span>
    </button>
</div>
