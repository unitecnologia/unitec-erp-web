@php
    use App\Support\Erp\ErpAssetVersion;

    if (! filament()->auth()->check()) {
        return;
    }

    $version = ErpAssetVersion::bundle();
@endphp

@php
    $shellJsPath = public_path('js/erp-shell.js');
    $pdvJsPath = public_path('js/erp-pdv.js');
    $pdvLoaderPath = public_path('js/erp-pdv-loader.js');
    $shellJsVersion = $version.'-shell'.(is_file($shellJsPath) ? (int) filemtime($shellJsPath) : time());
    $pdvJsVersion = $version.'-pdv'.(is_file($pdvJsPath) ? (int) filemtime($pdvJsPath) : time());
    $pdvLoaderVersion = $version.'-pdvldr'.(is_file($pdvLoaderPath) ? (int) filemtime($pdvLoaderPath) : time());
    $silentPrintJsPath = public_path('js/erp-silent-print.js');
    $silentPrintJsVersion = $version.'-sp'.(is_file($silentPrintJsPath) ? (int) filemtime($silentPrintJsPath) : time());
    $pdvScriptUrl = asset('js/erp-pdv.js').'?v='.$pdvJsVersion;
@endphp
<script src="{{ asset('js/erp-shell.js') }}?v={{ $shellJsVersion }}-{{ \App\Support\Erp\ErpUpdateService::readInstalledVersion() }}"></script>
@php
    $dividirJsPath = public_path('js/erp-dividir-conta.js');
    $dividirJsVersion = $version.'-div'.(is_file($dividirJsPath) ? (int) filemtime($dividirJsPath) : time());
    $finAjusteJsPath = public_path('js/erp-fin-ajuste.js');
    $finAjusteJsVersion = $version.'-finaj'.(is_file($finAjusteJsPath) ? (int) filemtime($finAjusteJsPath) : time());
    $finClienteJsPath = public_path('js/erp-fin-cliente-lookup.js');
    $finClienteJsVersion = $version.'-fincli'.(is_file($finClienteJsPath) ? (int) filemtime($finClienteJsPath) : time());
@endphp
<script src="{{ asset('js/erp-dividir-conta.js') }}?v={{ $dividirJsVersion }}"></script>
<script src="{{ asset('js/erp-fin-ajuste.js') }}?v={{ $finAjusteJsVersion }}"></script>
<script src="{{ asset('js/erp-fin-cliente-lookup.js') }}?v={{ $finClienteJsVersion }}"></script>
{{-- PDV sob demanda: SPA não reexecuta script da tela; loader carrega/teardown ao entrar/sair. --}}
<script>
    window.__erpPdvScriptUrl = @json($pdvScriptUrl);
</script>
<script src="{{ asset('js/erp-pdv-loader.js') }}?v={{ $pdvLoaderVersion }}" defer></script>
<script>
    window.ErpDeviceConfig = {
        baseUrl: @json(config('unitec.device_service.base_url', 'http://127.0.0.1:9330')),
        apiKey: @json(config('unitec.device_service.api_key', '')),
        timeoutMs: {{ (int) config('unitec.device_service.timeout_ms', 2500) }},
        ensureUrl: @json(route('erp.device-service.ensure'))
    };
</script>
@php
    $deviceJsPath = public_path('js/erp-device-service.js');
    $deviceJsVersion = $version.'-dev'.(is_file($deviceJsPath) ? (int) filemtime($deviceJsPath) : time());
@endphp
<script src="{{ asset('js/erp-device-service.js') }}?v={{ $deviceJsVersion }}"></script>
<script src="{{ asset('js/erp-silent-print.js') }}?v={{ $silentPrintJsVersion }}"></script>
@include('filament.components.erp.form-scripts')
@if (request()->is('admin/orcamentos*'))
    <script src="{{ asset('js/erp-orcamentos.js') }}?v={{ $version }}"></script>
@endif
