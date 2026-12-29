@php
    use App\Support\Erp\ErpAssetVersion;
    use App\Support\Erp\ErpPageAssets;

    if (! filament()->auth()->check()) {
        return;
    }

    $version = ErpAssetVersion::bundle();
@endphp

<meta name="erp-asset-version" content="{{ $version }}-{{ \App\Support\Erp\ErpUpdateService::readInstalledVersion() }}">
{{-- no-browser-hints: só em SCRIPTS_AFTER (AdminPanelProvider) — evita parse/download duplicado. --}}
@if (ErpPageAssets::resourceSegment() === 'compras')
    <script src="{{ asset('js/erp-compras.js') }}?v={{ $version }}-v7" defer data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-lanc-enter.js') }}?v={{ $version }}-v24" data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-lanc-params.js') }}?v={{ $version }}" defer data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-lanc-select.js') }}?v={{ $version }}-v5" defer data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-lanc-grid.js') }}?v={{ $version }}-v9" defer data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-lanc-colunas.js') }}?v={{ $version }}-v4" defer data-navigate-track></script>
    <script src="{{ asset('js/erp-compras-parcelas.js') }}?v={{ $version }}-v5" data-navigate-track></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'estoque-transferencias')
    <script src="{{ asset('js/erp-estoque-transf.js') }}?v={{ $version }}-v9"></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'forca-vendas-monitor')
    <script src="{{ asset('js/erp-fv-monitor-cliente-lookup.js') }}?v={{ $version }}-v1"></script>
    <script src="{{ asset('js/erp-fv-monitor-colunas.js') }}?v={{ $version }}-v4"></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'contas-receber')
    <script src="{{ asset('js/erp-receber-form-enter.js') }}?v={{ $version }}"></script>
    <script src="{{ asset('js/erp-receber-list-search.js') }}?v={{ $version }}-v3"></script>
    <script src="{{ asset('js/erp-receber-boleto-venc-progress.js') }}?v={{ $version }}-v2"></script>
    <script src="{{ asset('js/erp-boleto-print.js') }}?v={{ $version }}-v2"></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'lojas-virtuais')
    <script src="{{ asset('js/erp-tiktok-midia.js') }}?v={{ $version }}-v2" defer></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'contas-pagar')
    <script src="{{ asset('js/erp-pagar-form-enter.js') }}?v={{ $version }}-v4" data-navigate-track></script>
    <script src="{{ asset('js/erp-pagar-list-search.js') }}?v={{ $version }}-v1"></script>
    <script src="{{ asset('js/erp-pagar-baixa-enter.js') }}?v={{ $version }}-v6" data-navigate-track></script>
    <script src="{{ asset('js/erp-pagar-parcelas.js') }}?v={{ $version }}-v5" data-navigate-track></script>
@endif
@php
    $descontoSegment = ErpPageAssets::resourceSegment();
    $descontoJsPath = public_path('js/erp-desconto-item-modal.js');
    $descontoJsVersion = is_file($descontoJsPath) ? (string) filemtime($descontoJsPath) : $version;
    $precisaDescontoJs = in_array($descontoSegment, [
        'forca-vendas-tela-venda',
        'orcamentos',
        'ordens-servico',
        'nfe',
        'nfse',
        'pdv',
    ], true) || ErpPageAssets::routeKind() === 'pdv';
@endphp
@if ($precisaDescontoJs)
    <script src="{{ asset('js/erp-desconto-item-modal.js') }}?v={{ $descontoJsVersion }}"></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'nfe')
    <script src="{{ asset('js/erp-nfe-lancamento.js') }}?v={{ $version }}-pdv-nfe-tb" defer></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'nfse')
    <script src="{{ asset('js/erp-nfse-lancamento.js') }}?v={{ $version }}" defer></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'ordens-servico')
    <script src="{{ asset('js/erp-print-fila.js') }}?v={{ $version }}-v1" defer></script>
@endif

@if (ErpPageAssets::resourceSegment() === 'notas-fornecedores')
    <script src="{{ asset('js/erp-notas-fornecedores.js') }}?v={{ $version }}-v5" defer></script>
@endif
@if (ErpPageAssets::resourceSegment() === 'permissoes')
    <script src="{{ asset('js/erp-permissoes.js') }}?v={{ $version }}-v1" defer></script>
@endif
{{-- Seletor de pasta do Backup usa wire:click + PowerShell (igual Balança). --}}

@if (ErpPageAssets::resourceSegment() === 'products' || ErpPageAssets::resourceSegment() === 'compras')
    <script src="{{ asset('js/erp-precif-enter-v5.js') }}?v={{ $version }}-v38-local-enter"></script>
@endif

@if (
    ErpPageAssets::routeKind() === 'dashboard'
    && \App\Support\Erp\ErpAccess::currentCan('dashboard.access')
    && \App\Support\Erp\EmpresaParametros::mostrarDashboardInicial()
)
    <script src="{{ asset('js/vendor/chart.umd.min.js') }}?v={{ $version }}"></script>
    <script src="{{ asset('js/erp-home-charts.js') }}?v={{ $version }}-dash-lite1" defer></script>
    {{-- Prefetch full-page desativado na Fase 1 (ENABLED=false em erp-warm-prefetch.js). --}}
    <script src="{{ asset('js/erp-warm-prefetch.js') }}?v={{ $version }}-fase1-noprefetch" defer></script>
@endif
