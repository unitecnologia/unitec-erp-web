{{--
  Select de vendedor no fechamento (PDV / Tela de Venda / OS).
  Sem digitação livre; setas + Enter + mouse. editable=false trava o valor atual.
--}}
@php
    $valor = isset($valor) && $valor !== null && $valor !== '' ? (int) $valor : null;
    $rotulo = trim((string) ($rotulo ?? ''));
    if ($rotulo === '') {
        $rotulo = ! empty($editable) ? 'Selecione' : '—';
    }
    $itens = collect($itens ?? [])
        ->map(static function ($op): array {
            $op = (array) $op;

            return [
                'id' => (int) ($op['id'] ?? 0),
                'nome' => (string) ($op['nome'] ?? $op['label'] ?? ''),
            ];
        })
        ->filter(static fn (array $op): bool => $op['id'] > 0 && $op['nome'] !== '')
        ->values()
        ->all();
    $editable = (bool) ($editable ?? false);
    $wireKey = (string) ($wireKey ?? 'fin-vendedor-'.($valor ?? 0));
    $buttonId = (string) ($buttonId ?? '');
    $ariaLabel = (string) ($ariaLabel ?? 'Vendedor da venda');
    $emptyText = (string) ($emptyText ?? 'Nenhum vendedor');
    $wireMethod = (string) ($wireMethod ?? '');
    $fieldLabel = (string) ($fieldLabel ?? 'Vendedor');
@endphp
<label class="erp-pdv-finalizar__field erp-fv-fin__field--vendedor">
    <span class="erp-pdv-finalizar__label">{{ $fieldLabel }}</span>
    @if ($editable)
        <div
            class="erp-fv-tv__combo"
            wire:key="{{ $wireKey }}"
            x-data="{
                open: false,
                ativo: 0,
                valor: @js($valor),
                rotulo: @js($rotulo),
                itens: @js($itens),
                wireMethod: @js($wireMethod),
                abrir() {
                    this.open = true;
                    const idx = this.itens.findIndex(o => o.id === this.valor);
                    this.ativo = idx >= 0 ? idx : 0;
                },
                mover(d) {
                    if (! this.open) { this.abrir(); return; }
                    const total = this.itens.length;
                    if (total === 0) return;
                    this.ativo = (this.ativo + d + total) % total;
                    this.$nextTick(() => this.$refs.panel?.querySelector('.is-active')?.scrollIntoView({ block: 'nearest' }));
                },
                confirmar() {
                    const op = this.itens[this.ativo];
                    if (op) this.escolher(op.id, op.nome);
                },
                escolher(id, nome) {
                    this.valor = id;
                    this.rotulo = nome;
                    this.open = false;
                    if (this.wireMethod) {
                        $wire[this.wireMethod](id);
                    }
                },
            }"
            @click.outside="open = false"
            @keydown.escape.stop="open = false"
        >
            <button
                type="button"
                @if ($buttonId !== '') id="{{ $buttonId }}" @endif
                class="erp-fv-tv__combo-btn"
                @click="open ? open = false : abrir()"
                @keydown.arrow-down.prevent="mover(1)"
                @keydown.arrow-up.prevent="mover(-1)"
                @keydown.enter.prevent="open ? confirmar() : abrir()"
                :aria-expanded="open.toString()"
                aria-label="{{ $ariaLabel }}"
            >
                <span class="erp-fv-tv__combo-btn-label" x-text="rotulo"></span>
                <span class="erp-fv-tv__combo-btn-caret" aria-hidden="true">▾</span>
            </button>
            <div class="erp-fv-tv__combo-panel" x-ref="panel" x-show="open" x-cloak x-transition.opacity.duration.100ms>
                <template x-for="(op, i) in itens" :key="op.id">
                    <button
                        type="button"
                        class="erp-fv-tv__combo-item"
                        :class="{ 'is-active': i === ativo || op.id === valor }"
                        @mouseenter="ativo = i"
                        @click="escolher(op.id, op.nome)"
                        x-text="op.nome"
                    ></button>
                </template>
                <template x-if="itens.length === 0">
                    <div class="erp-fv-tv__combo-empty">{{ $emptyText }}</div>
                </template>
            </div>
        </div>
    @else
        <div class="erp-fv-tv__combo is-locked">
            <button
                type="button"
                @if ($buttonId !== '') id="{{ $buttonId }}" @endif
                class="erp-fv-tv__combo-btn"
                disabled
                tabindex="-1"
                aria-label="{{ $ariaLabel }}"
            >
                <span class="erp-fv-tv__combo-btn-label">{{ $rotulo }}</span>
                <span class="erp-fv-tv__combo-btn-caret" aria-hidden="true">▾</span>
            </button>
        </div>
    @endif
</label>
