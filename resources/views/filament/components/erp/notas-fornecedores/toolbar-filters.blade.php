@php
    $dataFiltro = static function (?string $value): array {
        $value = trim((string) $value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1
            && checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return [
                'iso' => $value,
                'br' => sprintf('%02d/%02d/%04d', (int) $matches[3], (int) $matches[2], (int) $matches[1]),
            ];
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches) === 1
            && checkdate((int) $matches[2], (int) $matches[1], (int) $matches[3])) {
            return [
                'iso' => sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[2], (int) $matches[1]),
                'br' => sprintf('%02d/%02d/%04d', (int) $matches[1], (int) $matches[2], (int) $matches[3]),
            ];
        }

        return ['iso' => '', 'br' => ''];
    };

    $periodoDeData = $dataFiltro($this->periodoDe);
    $periodoAteData = $dataFiltro($this->periodoAte);

    $periodoDeIso = $periodoDeData['iso'];
    $periodoAteIso = $periodoAteData['iso'];
    $periodoDeValor = $periodoDeData['br'];
    $periodoAteValor = $periodoAteData['br'];
@endphp

<div class="erp-nfe__locate erp-nfe__filtro-unificado">
    <span class="erp-nfe__locate-label">Período</span>
    <div class="erp-nfe__locate-controls">
        <div
            class="erp-nfe__search-date-range"
            wire:key="nf-forn-filter-periodo-entrada"
            wire:ignore
            data-erp-date-group
            data-erp-date-auto-apply="1"
            data-erp-date-apply-method="applyPeriodFilterAuto"
        >
            <label class="erp-nfe__period-label">
                de
                <input
                    type="date"
                    data-erp-date
                    data-wire-field="periodoDe"
                    data-erp-date-wire="iso"
                    data-erp-date-initial="{{ $periodoDeIso }}"
                    value="{{ $periodoDeValor }}"
                    inputmode="numeric"
                    autocomplete="off"
                    placeholder="dd/mm/aaaa"
                    class="erp-nfe__period-input erp-nfe__period-from erp-date-input"
                >
            </label>
            <label class="erp-nfe__period-label">
                até
                <input
                    type="date"
                    data-erp-date
                    data-wire-field="periodoAte"
                    data-erp-date-wire="iso"
                    data-erp-date-initial="{{ $periodoAteIso }}"
                    value="{{ $periodoAteValor }}"
                    inputmode="numeric"
                    autocomplete="off"
                    placeholder="dd/mm/aaaa"
                    class="erp-nfe__period-input erp-nfe__period-to erp-date-input"
                >
            </label>
        </div>

        <select wire:model.live="searchColumn" class="erp-nfe__select erp-nfe__search-field">
            @foreach ($filterFields as $value => $label)
                <option value="{{ $value }}">{{ $label }}</option>
            @endforeach
        </select>

        <input
            type="text"
            wire:model.live="localSearch"
            wire:keydown.enter="applyFilter"
            wire:key="nf-forn-filter-text-{{ $this->searchColumn }}"
            class="erp-nfe__input erp-nfe__search-text"
            placeholder="DIGITE AQUI SUA PESQUISA"
            autocomplete="off"
            @if ($this->searchColumn === 'nome') data-erp-uppercase @endif
            @if (in_array($this->searchColumn, ['chave', 'cnpj'], true)) inputmode="numeric" @endif
            @if ($this->searchColumn === 'chave') maxlength="44" @endif
        >

        <button
            type="button"
            wire:click="applyFilter"
            onclick="window.ErpDatepicker?.commitAllIn(this.closest('.erp-nfe') ?? document)"
            class="erp-nfe__btn erp-nfe__btn--filter"
        >
            Filtrar
        </button>
    </div>
</div>
