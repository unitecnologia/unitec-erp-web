@if ($this->planoContaRapidoModalOpen)
    <div
        class="erp-pagar-plano-rapido"
        wire:key="pagar-plano-rapido"
        x-data="{ saving: false }"
        x-on:keydown.window="
            if (! $wire.planoContaRapidoModalOpen) return;
            if ($event.key === 'Escape') {
                $event.preventDefault();
                $event.stopPropagation();
                if (saving || $wire.planoContaRapidoSalvando) return;
                $wire.closePlanoContaRapidoModal();
                return;
            }
            if ($event.key === 'F5') {
                $event.preventDefault();
                if ($event.repeat || saving || $wire.planoContaRapidoSalvando) return;
                saving = true;
                Promise.resolve($wire.salvarPlanoContaRapido()).finally(() => { saving = false });
            }
        "
        x-on:erp-pagar-plano-rapido-focus.window="$nextTick(() => {
            const el = document.getElementById('erp-pagar-plano-rapido-conta');
            if (el) { el.focus(); el.select && el.select(); }
        })"
    >
        <div class="erp-pagar-plano-rapido__backdrop" wire:click="closePlanoContaRapidoModal"></div>

        <div
            class="erp-pagar-plano-rapido__dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-pagar-plano-rapido-title"
            wire:click.stop
        >
            <header class="erp-pagar-plano-rapido__titlebar">
                <span id="erp-pagar-plano-rapido-title">Novo plano de contas</span>
                <button
                    type="button"
                    class="erp-pagar-plano-rapido__close"
                    wire:click="closePlanoContaRapidoModal"
                    title="ESC | Cancelar"
                    aria-label="Fechar"
                    x-bind:disabled="saving"
                >&times;</button>
            </header>

            <div class="erp-pagar-plano-rapido__body">
                <label class="erp-pagar-plano-rapido__field">
                    <span>Conta completa</span>
                    <input
                        id="erp-pagar-plano-rapido-conta"
                        type="text"
                        class="erp-pagar-form-modal__input"
                        wire:model="planoContaRapidoForm.conta_completa"
                        maxlength="80"
                        data-erp-uppercase
                        autocomplete="off"
                    >
                </label>
                @error('planoContaRapidoForm.conta_completa') <em class="erp-pagar-form-modal__error">{{ $message }}</em> @enderror

                <label class="erp-pagar-plano-rapido__field">
                    <span>Descrição</span>
                    <input
                        type="text"
                        class="erp-pagar-form-modal__input"
                        wire:model="planoContaRapidoForm.descricao"
                        maxlength="120"
                        data-erp-uppercase
                        autocomplete="off"
                    >
                </label>
                @error('planoContaRapidoForm.descricao') <em class="erp-pagar-form-modal__error">{{ $message }}</em> @enderror

                <label class="erp-pagar-plano-rapido__field">
                    <span>Tipo</span>
                    <select class="erp-pagar-form-modal__input" wire:model="planoContaRapidoForm.dc">
                        <option value="">—</option>
                        <option value="C">CRÉDITO</option>
                        <option value="D">DÉBITO</option>
                    </select>
                </label>
                @error('planoContaRapidoForm.dc') <em class="erp-pagar-form-modal__error">{{ $message }}</em> @enderror
            </div>

            <footer class="erp-pagar-plano-rapido__footer">
                <button
                    type="button"
                    class="erp-pagar-form-modal__btn erp-pagar-form-modal__btn--save"
                    x-bind:disabled="saving"
                    wire:loading.attr="disabled"
                    wire:target="salvarPlanoContaRapido"
                    x-on:click="
                        if (saving || $wire.planoContaRapidoSalvando) return;
                        saving = true;
                        Promise.resolve($wire.salvarPlanoContaRapido()).finally(() => { saving = false });
                    "
                >
                    <kbd>F5</kbd> | Gravar
                </button>
                <button
                    type="button"
                    class="erp-pagar-form-modal__btn erp-pagar-form-modal__btn--exit"
                    wire:click="closePlanoContaRapidoModal"
                    x-bind:disabled="saving"
                    wire:loading.attr="disabled"
                    wire:target="salvarPlanoContaRapido"
                >
                    <kbd>ESC</kbd> | Cancelar
                </button>
            </footer>
        </div>
    </div>
@endif
