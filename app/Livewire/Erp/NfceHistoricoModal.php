<?php

namespace App\Livewire\Erp;

use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\Nfce\NfceEmpresaEscopo;
use App\Support\Erp\Nfce\NfceHistoricoService;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Detalhe da NFC-e (olho). Componente próprio: abrir/fechar não redesenha a grade nem o Filament pai.
 */
class NfceHistoricoModal extends Component
{
    public bool $nfceHistoricoModalOpen = false;

    public ?int $nfceHistoricoNfceId = null;

    /** @var array<string, mixed> */
    public array $nfceHistoricoData = [];

    #[On('erp-nfce-open-historico')]
    public function openNfceHistorico(int $id): void
    {
        $dados = (new NfceHistoricoService())->montar($id);

        if ($dados === null) {
            Notification::make()
                ->title('NFC-e não encontrada.')
                ->danger()
                ->send();

            return;
        }

        $this->nfceHistoricoNfceId = $id;
        $this->nfceHistoricoData = $dados;
        $this->nfceHistoricoModalOpen = true;
    }

    public function closeNfceHistorico(): void
    {
        $this->nfceHistoricoModalOpen = false;
        $this->nfceHistoricoNfceId = null;
        $this->nfceHistoricoData = [];
    }

    public function baixarXmlNfceHistorico(): ?StreamedResponse
    {
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'nfce.access')) {
            return null;
        }

        $nfceId = (int) ($this->nfceHistoricoNfceId ?? 0);
        $nfce = $nfceId > 0
            ? NfceEmpresaEscopo::aplicar(
                PdvVendaNfce::query()->select(['id', 'empresa_id', 'chave', 'xml']),
                NfceEmpresaEscopo::empresaIdAtiva(),
            )->whereKey($nfceId)->first()
            : null;

        if ($nfce === null) {
            Notification::make()
                ->title('NFC-e não encontrada.')
                ->danger()
                ->send();

            return null;
        }

        $xml = trim((string) ($nfce->xml ?? ''));
        $chave = preg_replace('/\D/', '', (string) ($nfce->chave ?? '')) ?? '';

        if ($xml === '' || $chave === '') {
            Notification::make()
                ->title('XML da NFC-e não disponível.')
                ->body('Esta nota ainda não possui XML autorizado armazenado para download.')
                ->warning()
                ->send();

            return null;
        }

        return response()->streamDownload(function () use ($xml): void {
            echo $xml;
        }, $chave.'.xml', [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function render(): View
    {
        return view('livewire.erp.nfce-historico-modal');
    }
}
