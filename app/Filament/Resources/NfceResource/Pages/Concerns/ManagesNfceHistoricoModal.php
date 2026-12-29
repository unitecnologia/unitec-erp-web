<?php

namespace App\Filament\Resources\NfceResource\Pages\Concerns;

use Livewire\Attributes\On;

trait ManagesNfceHistoricoModal
{
    /**
     * O detalhe abre no componente {@see \App\Livewire\Erp\NfceHistoricoModal}.
     * Aqui só sincroniza a linha selecionada (ações F2–F8) sem redesenhar a página.
     */
    #[On('erp-nfce-open-historico')]
    public function openNfceHistorico(int $id): void
    {
        $this->highlightRecord($id);
    }
}
