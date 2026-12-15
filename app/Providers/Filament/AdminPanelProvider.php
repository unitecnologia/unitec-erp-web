<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\ComandosSistemaPage;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\AnaliseComprasPage;
use App\Filament\Pages\OutrasSaidasMovimentoPage;
use App\Filament\Pages\PdvPage;
use App\Http\Controllers\OAuth\MeliOAuthCallbackController;
use App\Support\Erp\ErpPageAssets;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->favicon(asset('favicon.png'))
            ->colors([
                'primary' => Color::Blue,
            ])
            ->darkMode(false)
            ->navigation(false)
            ->topbar(false)
            ->spa()
            ->maxContentWidth(Width::Full)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
                PdvPage::class,
                ComandosSistemaPage::class,
                OutrasSaidasMovimentoPage::class,
                AnaliseComprasPage::class,
            ])
            ->widgets([])
            ->assets([
                Css::make('erp-tokens', public_path('css/erp-tokens.css'))
                    ->relativePublicPath('css/erp-tokens.css'),
            ])
            ->renderHook(PanelsRenderHook::HEAD_START, fn (): \Illuminate\Contracts\View\View => view('filament.components.erp.pwa-head'))
            ->renderHook(PanelsRenderHook::HEAD_START, fn (): \Illuminate\Contracts\View\View => view('filament.components.erp.ui-density'))
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): \Illuminate\Contracts\View\View {
                if (! filament()->auth()->check()) {
                    return view('filament.components.erp.empty');
                }

                return view('filament.components.erp.page-boot');
            })
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): \Illuminate\Contracts\View\View {
                if (request()->is('admin/login')) {
                    return view('filament.components.erp.login-styles');
                }

                return view('filament.components.erp.empty');
            })
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): \Illuminate\Contracts\View\View {
                if (! ErpPageAssets::shouldLoadAuthenticatedAssets()) {
                    return view('filament.components.erp.empty');
                }

                return view('filament.components.erp.authenticated-core-styles');
            })
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): \Illuminate\Contracts\View\View {
                if (! ErpPageAssets::shouldLoadAuthenticatedAssets()) {
                    return view('filament.components.erp.empty');
                }

                return view('filament.components.erp.authenticated-module-styles');
            })
            ->renderHook(PanelsRenderHook::STYLES_AFTER, function (): \Illuminate\Contracts\View\View {
                if (! filament()->auth()->check()) {
                    return view('filament.components.erp.empty');
                }

                return view('filament.components.erp.head-assets');
            })
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): \Illuminate\Contracts\View\View => view('filament.components.erp.no-browser-hints'))
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, function (): \Illuminate\Contracts\View\View {
                if (! filament()->auth()->check()) {
                    return view('filament.components.erp.empty');
                }

                return view('filament.components.erp.shell-scripts');
            })
            ->renderHook(PanelsRenderHook::LAYOUT_START, fn (): \Illuminate\Contracts\View\View => view('filament.components.erp.shell-header'))
            ->authenticatedRoutes(function (): void {
                Route::get('/meli/oauth/callback', MeliOAuthCallbackController::class)
                    ->name('meli.oauth.callback');
            })
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                \App\Http\Middleware\EnsureBrowserDeviceCookie::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                AuthenticateSession::class,
                \App\Http\Middleware\EnsureAmbienteProtegido::class,
                \App\Http\Middleware\EnsureDatabaseUpToDate::class,
                \App\Http\Middleware\EnsureEmpresaCadastrada::class,
                \App\Http\Middleware\EnsureOnboardingCompleto::class,
                \App\Http\Middleware\EnsureEmpresaSelecionada::class,
                \App\Http\Middleware\EnsureLicencaAtiva::class,
                \App\Http\Middleware\EnsureLicensedBrowserDevice::class,
            ])
            // SPA/Livewire: reaplica só o gate de schema (login guest não tem este middleware na rota).
            ->persistentMiddleware([
                \App\Http\Middleware\EnsureAmbienteProtegido::class,
                \App\Http\Middleware\EnsureDatabaseUpToDate::class,
            ]);
    }
}
