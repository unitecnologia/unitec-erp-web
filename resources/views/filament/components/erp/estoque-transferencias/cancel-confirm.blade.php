@include('filament.components.erp.aviso-modal', [
    'open' => $this->showTransferCancelConfirm,
    'tone' => 'warning',
    'titleId' => 'erp-transf-cancel-title',
    'title' => 'Cancelar transferência',
    'lines' => [
        'A transferência <strong>'.e($this->transferCancelNumero).'</strong> será cancelada.',
        'Os saldos de origem e destino serão estornados. O histórico da transferência será preservado.',
    ],
    'hint' => 'Esta ação não pode ser desfeita.',
    'primaryLabel' => 'Cancelar transferência',
    'primaryAction' => 'confirmarCancelarTransferencia',
    'secondaryLabel' => 'Voltar',
    'secondaryAction' => 'fecharCancelarTransferencia',
    'escapeAction' => 'fecharCancelarTransferencia',
])
