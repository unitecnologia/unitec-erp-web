<div
    x-data
    x-on:keydown.window="
        if (! $wire.cancelarConfirmOpen) return;
        if ($event.key === 'Escape') { $event.preventDefault(); $wire.cancelCancelarDevolucao(); }
        if ($event.key === 'Enter') { $event.preventDefault(); $wire.confirmCancelarDevolucao(); }
    "
>
    @include('filament.components.erp.aviso-modal', [
        'open' => $this->cancelarConfirmOpen,
        'tone' => 'warning',
        'titleId' => 'erp-devcompra-cancelar-title',
        'title' => 'Cancelar devolução',
        'lines' => [
            'Cancelar esta devolução?',
            'A devolução cancelada não poderá mais ser alterada nem finalizada.',
        ],
        'primaryLabel' => 'Sim',
        'primaryAction' => 'confirmCancelarDevolucao',
        'secondaryLabel' => 'Não',
        'secondaryAction' => 'cancelCancelarDevolucao',
        'escapeAction' => 'cancelCancelarDevolucao',
        'backdropAction' => 'cancelCancelarDevolucao',
    ])
</div>
