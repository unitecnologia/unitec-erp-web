@php
    $chave = $getLivewire()->plataformasDaPagina[$record->getKey()] ?? null;
    $plataforma = \App\Support\Erp\Expedicao\ExpedicaoPlataformas::dados($chave);
@endphp

@if ($plataforma)
    <span class="erp-exp-plat erp-exp-plat--{{ $plataforma['cor'] }}">{{ $plataforma['label'] }}</span>
@else
    <span class="erp-exp-tt__vazio">—</span>
@endif
