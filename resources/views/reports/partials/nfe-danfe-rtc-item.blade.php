@php
    $infoAdProd = trim((string) ($item['info_adicionais'] ?? ''));
    $cClass = trim((string) ($item['c_class_trib'] ?? ''));
    $temIbscbs = ! empty($item['tem_ibscbs']);
    $temIs = ! empty($item['tem_is']);
    $temMono = ! empty($item['tem_mono']);
    $monoAdRem = ! empty($item['mono_ad_rem']);
@endphp
<tr class="danfe-rtc__item">
    <td class="danfe-rtc__desc">
        {{ $item['codigo'] }} — {{ $item['descricao'] }}
        @if ($infoAdProd !== '')
            <span class="danfe-rtc__sub">{{ $infoAdProd }}</span>
        @endif
        <span class="danfe-rtc__sub">NCM {{ $item['ncm'] }}@if ($cClass !== '') · cClassTrib {{ $cClass }}@endif</span>
    </td>
    <td class="danfe-rtc__center">
        {{ $item['cst'] }}<br>{{ $item['cfop'] }}
        @if (filled($item['cst_ibs_cbs'] ?? null))
            <span class="danfe-rtc__sub">IBS {{ $item['cst_ibs_cbs'] }}</span>
        @endif
    </td>
    <td class="danfe-rtc__right">
        {{ $item['quant'] }}<br>{{ $item['un'] }}
    </td>
    <td class="danfe-rtc__right">{{ $item['valor_unit'] }}</td>
    <td class="danfe-rtc__right">{{ $item['valor_total'] }}</td>
    <td>
        @if (filled($item['base_icms'] ?? null))
            <span class="danfe-rtc__stack">ICMS {{ $item['base_icms'] }}</span>
        @endif
        @if ($temIbscbs && filled($item['base_ibs_cbs'] ?? null))
            <span class="danfe-rtc__stack">IBS/CBS {{ $item['base_ibs_cbs'] }}</span>
        @endif
        @if ($temIs && filled($item['base_is'] ?? null))
            <span class="danfe-rtc__stack">IS {{ $item['base_is'] }}</span>
        @endif
        @if ($temMono && filled($item['mono_base'] ?? null))
            <span class="danfe-rtc__stack">MONO {{ $item['mono_base'] }}</span>
        @endif
        @if (filled($item['base_ipi'] ?? null) && ((float) str_replace(['.', ','], ['', '.'], (string) ($item['valor_ipi'] ?? '0'))) > 0)
            <span class="danfe-rtc__stack">IPI {{ $item['base_ipi'] }}</span>
        @endif
    </td>
    <td>
        @if (filled($item['aliq_icms'] ?? null))
            <span class="danfe-rtc__stack">ICMS {{ $item['aliq_icms'] }}%</span>
        @endif
        @if ($temMono)
            @if ($monoAdRem)
                @if (filled($item['mono_aliq_ibs'] ?? null))
                    <span class="danfe-rtc__stack">IBS {{ $item['mono_aliq_ibs'] }}</span>
                @endif
                @if (filled($item['mono_aliq_cbs'] ?? null))
                    <span class="danfe-rtc__stack">CBS {{ $item['mono_aliq_cbs'] }}</span>
                @endif
            @else
                @if (filled($item['mono_aliq_ibs'] ?? null))
                    <span class="danfe-rtc__stack">IBS {{ $item['mono_aliq_ibs'] }}%</span>
                @endif
                @if (filled($item['mono_aliq_cbs'] ?? null))
                    <span class="danfe-rtc__stack">CBS {{ $item['mono_aliq_cbs'] }}%</span>
                @endif
            @endif
        @elseif ($temIbscbs)
            @if (filled($item['aliq_ibs_uf'] ?? null))
                <span class="danfe-rtc__stack">IBS UF {{ $item['aliq_ibs_uf'] }}%</span>
            @endif
            @if (filled($item['aliq_ibs_mun'] ?? null))
                <span class="danfe-rtc__stack">IBS MUN {{ $item['aliq_ibs_mun'] }}%</span>
            @endif
            @if (filled($item['aliq_cbs'] ?? null))
                <span class="danfe-rtc__stack">CBS {{ $item['aliq_cbs'] }}%</span>
            @endif
        @endif
        @if ($temIs)
            @if (filled($item['aliq_is_espec'] ?? null) && ((float) str_replace(['.', ','], ['', '.'], (string) $item['aliq_is_espec'])) > 0)
                <span class="danfe-rtc__stack">IS {{ $item['aliq_is_espec'] }}{{ filled($item['u_trib_is'] ?? null) ? '/'.$item['u_trib_is'] : '' }}</span>
            @endif
            @if (filled($item['aliq_is'] ?? null) && ((float) str_replace(['.', ','], ['', '.'], (string) $item['aliq_is'])) > 0)
                <span class="danfe-rtc__stack">IS {{ $item['aliq_is'] }}%</span>
            @endif
        @endif
        @if (filled($item['aliq_ipi'] ?? null) && ((float) str_replace(['.', ','], ['', '.'], (string) $item['aliq_ipi'])) > 0)
            <span class="danfe-rtc__stack">IPI {{ $item['aliq_ipi'] }}%</span>
        @endif
    </td>
    <td>
        @if (filled($item['valor_icms'] ?? null))
            <span class="danfe-rtc__stack">ICMS {{ $item['valor_icms'] }}</span>
        @endif
        @if ($temMono)
            @if (filled($item['mono_valor_ibs'] ?? null))
                <span class="danfe-rtc__stack">IBS {{ $item['mono_valor_ibs'] }}</span>
            @endif
            @if (filled($item['mono_valor_cbs'] ?? null))
                <span class="danfe-rtc__stack">CBS {{ $item['mono_valor_cbs'] }}</span>
            @endif
        @elseif ($temIbscbs)
            @if (filled($item['valor_ibs_uf'] ?? null))
                <span class="danfe-rtc__stack">IBS UF {{ $item['valor_ibs_uf'] }}</span>
            @endif
            @if (filled($item['valor_ibs_mun'] ?? null))
                <span class="danfe-rtc__stack">IBS MUN {{ $item['valor_ibs_mun'] }}</span>
            @endif
            @if (filled($item['valor_cbs'] ?? null))
                <span class="danfe-rtc__stack">CBS {{ $item['valor_cbs'] }}</span>
            @endif
        @endif
        @if ($temIs && filled($item['valor_is'] ?? null))
            <span class="danfe-rtc__stack">IS {{ $item['valor_is'] }}</span>
        @endif
        @if (filled($item['valor_ipi'] ?? null) && ((float) str_replace(['.', ','], ['', '.'], (string) $item['valor_ipi'])) > 0)
            <span class="danfe-rtc__stack">IPI {{ $item['valor_ipi'] }}</span>
        @endif
    </td>
</tr>
