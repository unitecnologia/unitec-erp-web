<?php

namespace App\Filament\Resources\ContaPagarResource\Pages\Concerns;

use App\Support\Erp\Financeiro\ContaPagarDetalheService;
use Filament\Notifications\Notification;

trait ManagesContaPagarViewModal
{
    public bool $viewModalOpen = false;

    /** @var array<string, mixed> */
    public array $viewModalData = [];

    public function openContaPagarView(int $contaId): void
    {
        $dados = (new ContaPagarDetalheService())->montar($contaId);

        if ($dados === null) {
            Notification::make()
                ->title('Conta a pagar não encontrada.')
                ->danger()
                ->send();

            return;
        }

        $this->viewModalData = $dados;
        $this->viewModalOpen = true;
    }

    public function closeContaPagarView(): void
    {
        $this->viewModalOpen = false;
        $this->viewModalData = [];
    }
}
