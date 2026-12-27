<?php

namespace App\Filament\Gestor\Pages\Auth;

use App\Filament\Pages\Auth\Login as ErpLogin;
use App\Models\Empresa;
use App\Support\Erp\RequestOrigin;
use App\Support\Gestor\GestorMultiEmpresaService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;

class GestorLogin extends ErpLogin
{
    protected string $view = 'filament.gestor.pages.auth.login';

    protected Width|string|null $maxWidth = Width::Large;

    public ?string $deviceLimitError = null;

    public ?string $hubReturnUrl = null;

    public function mount(): void
    {
        if (Empresa::configuracaoInicialPendente()) {
            $this->redirect(RequestOrigin::toBrowserUrl(Filament::getPanel('admin')->getLoginUrl()));

            return;
        }

        $this->hubReturnUrl = app(GestorMultiEmpresaService::class)->capturarHubReturnDaRequest();

        $flash = session()->pull('device_limit_error');
        $this->deviceLimitError = filled($flash) ? (string) $flash : null;

        parent::mount();
    }

    protected function getAuthenticateFormAction(): Action
    {
        return Action::make('authenticate')
            ->label('Entrar')
            ->submit('authenticate');
    }

    protected function getCancelFormAction(): Action
    {
        return Action::make('cancel')
            ->label('Limpar')
            ->color('gray')
            ->outlined()
            ->extraAttributes(['class' => 'gestor-login__btn-secondary'])
            ->action(fn (): mixed => $this->cancel());
    }
}
