<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cloudflare Tunnel / reverse proxy: respeitar X-Forwarded-* (HTTPS real).
        $middleware->trustProxies(at: '*');

        // Global: Filament não usa o grupo `web` — só o middleware do painel.
        // Sem isso, asset()/logo no /admin/login ficam com 127.0.0.1 atrás do túnel.
        $middleware->append(\App\Http\Middleware\SyncUrlOriginFromRequest::class);
        $middleware->append(\App\Http\Middleware\LanSessionCookieSecurity::class);
        // Rodapé padrão dos viewers de relatório (Voltar ao Topo / Fechar); só HTML de tela.
        $middleware->append(\App\Http\Middleware\InjectReportViewerEndActions::class);
        // Antes do StartSession da rota: serializa só as requisições do PDV (cupom na sessão).
        $middleware->append(\App\Http\Middleware\SerializePdvSessionRequests::class);

        $middleware->web(prepend: [
            \App\Http\Middleware\EnsureStorageFrameworkDirectories::class,
        ]);

        // Apps (Mesas, Forca de Vendas...) tambem respeitam atualizacao em andamento / versao incompativel com o banco.
        $middleware->api(append: [
            \App\Http\Middleware\EnsureAmbienteProtegido::class,
        ]);

        // Status/reset do update rodam sem sessão (StartSession removido na rota).
        $middleware->validateCsrfTokens(except: [
            'admin/erp-update/status',
            'admin/erp-update/reset',
            'admin/erp/pdv-mesas/pulso',
        ]);

        $middleware->alias([
            'erp.permission' => \App\Http\Middleware\EnsureErpPermission::class,
            'forcavendas.pairing' => \App\Http\Middleware\EnsureForcaVendasPairing::class,
            'forcavendas.device' => \App\Http\Middleware\EnsureForcaVendasDeviceApproved::class,
            'forcavendas.device.user' => \App\Http\Middleware\EnsureForcaVendasDeviceUser::class,
            'vendasinternas.device' => \App\Http\Middleware\EnsureVendasInternasDeviceApproved::class,
            'vendasinternas.device.user' => \App\Http\Middleware\EnsureVendasInternasDeviceUser::class,
            'unitecos.device' => \App\Http\Middleware\EnsureUnitecOsDeviceApproved::class,
            'unitecos.device.user' => \App\Http\Middleware\EnsureUnitecOsDeviceUser::class,
            'entregas.device' => \App\Http\Middleware\EnsureEntregasDeviceApproved::class,
            'mesas.device' => \App\Http\Middleware\EnsureMesasDeviceApproved::class,
            'mesas.user' => \App\Http\Middleware\EnsureMesasAppUser::class,
            'pdv.carga.token' => \App\Http\Middleware\EnsurePdvCargaToken::class,
            'pdv.terminal.ativo' => \App\Http\Middleware\EnsurePdvTerminalAtivo::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
