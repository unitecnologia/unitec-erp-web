@if ($this->notaOriginalId)
    {{-- Consulta somente leitura: mesmo DANFE da tela Notas de Fornecedores (iframe da rota existente). --}}
    <div
        class="erp-lookup-modal erp-devcompra-lancamento-modal erp-devcompra-nota-modal"
        wire:keydown.escape.window="closeNotaOriginal"
    >
        <div class="erp-lookup-modal__backdrop erp-devcompra-lancamento-modal__backdrop" wire:click="closeNotaOriginal"></div>

        <div
            class="erp-lookup-modal__window erp-devcompra-lancamento-modal__window"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-devcompra-nota-title"
        >
            <div class="erp-lookup-modal__titlebar erp-devcompra-lancamento-modal__titlebar">
                <span id="erp-devcompra-nota-title">Nota de entrada original</span>
                <button type="button" class="erp-lookup-modal__close" wire:click="closeNotaOriginal" title="Fechar">✕</button>
            </div>

            <div class="erp-devcompra-nota-modal__body">
                <iframe
                    class="erp-devcompra-nota-modal__frame"
                    src="{{ route('erp.reports.nota-fornecedor-danfe', ['nota' => $this->notaOriginalId, 'embed' => 1]) }}"
                    title="DANFE da nota de entrada"
                ></iframe>
            </div>
        </div>
    </div>
@endif
