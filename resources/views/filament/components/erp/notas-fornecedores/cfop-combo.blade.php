@props([
    'value' => '',
    'itemIndex' => null,
    'compact' => false,
])

@php
    $current = preg_replace('/\D/', '', (string) $value) ?: '';
    $display = $current !== '' ? $current : '—';
@endphp

<div class="erp-nf-cfop-combo {{ $compact ? 'erp-nf-cfop-combo--compact' : '' }}">
    <button
        type="button"
        class="erp-nf-cfop-combo__trigger {{ $compact ? 'erp-nf-forn-import-xml-modal__cell-input erp-nf-forn-import-xml-modal__cell-input--center' : '' }}"
        data-xml-combo-trigger
        data-combo-type="cfop"
        data-item-index="{{ $itemIndex === null ? '' : (int) $itemIndex }}"
        data-value="{{ $current }}"
        @if ($itemIndex === null) data-xml-cfop-header @endif
        onclick="event.stopPropagation(); window.dispatchEvent(new CustomEvent('erp-nf-xml-open-combo', { detail: { btn: this } }))"
        title="Escolher CFOP de entrada"
    >
        <span class="erp-nf-cfop-combo__value">{{ $display }}</span>
        <span class="erp-nf-cfop-combo__chevron" aria-hidden="true"></span>
    </button>
</div>
