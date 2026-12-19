<div x-data style="display: contents">
    <template x-if="$wire.overlayProductOpen">
        <div class="erp-form-overlay" role="dialog" aria-modal="true" aria-label="Cadastro de Produtos">
            <div
                class="erp-form-overlay__backdrop"
                @click="$wire.closeProductOverlay()"
            ></div>

            <div class="erp-form-overlay__panel">
                <iframe
                    src="{{ $this->productOverlayUrl }}"
                    class="erp-form-overlay__iframe"
                    title="Cadastro de Produtos"
                    data-erp-form-overlay-iframe
                ></iframe>
            </div>
        </div>
    </template>
</div>
