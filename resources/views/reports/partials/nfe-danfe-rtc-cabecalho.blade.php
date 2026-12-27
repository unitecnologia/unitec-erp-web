<table class="danfe-rtc danfe-rtc__cabecalho" cellspacing="0" cellpadding="0">
    <colgroup>
        <col style="width: 40%;">
        <col style="width: 22%;">
        <col style="width: 38%;">
    </colgroup>
    <tr>
        <td>
            @php
                $emitenteFantasia = trim((string) ($emitente['fantasia'] ?? ''));
                $emitenteRazao = trim((string) ($emitente['nome'] ?? ''));
                $mostrarFantasia = $emitenteFantasia !== ''
                    && mb_strtoupper($emitenteFantasia, 'UTF-8') !== mb_strtoupper($emitenteRazao, 'UTF-8');
                $logoSrc = filled($logoDataUri ?? null) ? $logoDataUri : null;
                $folhaAtual = $folhaAtual ?? 1;
                $folhaTotal = $folhaTotal ?? 1;
            @endphp
            <table class="danfe-rtc__emitente" cellspacing="0" cellpadding="0">
                <tr>
                    <td class="danfe-rtc__emitente-text">
                        <span class="danfe-rtc__value">{{ $emitenteRazao }}</span>
                        @if ($mostrarFantasia)
                            <span class="danfe-rtc__value">{{ $emitenteFantasia }}</span>
                        @endif
                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $emitente['endereco'] }}</span>
                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $emitente['municipio'] }} - {{ $emitente['uf'] }}</span>
                        <span class="danfe-rtc__value danfe-rtc__value--normal">Fone: {{ $emitente['telefone'] ?: '' }}</span>
                    </td>
                    @if (filled($logoSrc))
                        <td class="danfe-rtc__emitente-logo">
                            <img src="{{ $logoSrc }}" alt="">
                        </td>
                    @endif
                </tr>
            </table>
        </td>
        <td style="text-align: center;">
            <div class="danfe-rtc__title">{{ ($espelho ?? false) ? 'ESPELHO' : 'DANFE' }}</div>
            <div class="danfe-rtc__subtitle">
                @if ($espelho ?? false)
                    Pré-visualização da<br>Nota Fiscal Eletrônica
                @else
                    Documento Auxiliar da<br>Nota Fiscal Eletrônica
                @endif
            </div>
            <div class="danfe-rtc__tipo">{{ $tipoOperacao }} - {{ $tipoOperacaoLabel }}</div>
            <div class="danfe-rtc__value danfe-rtc__value--center" style="margin-top: 3px;">Nº {{ $numeroNota }}</div>
            <div class="danfe-rtc__value danfe-rtc__value--center">Série {{ $serie }}</div>
            <div class="danfe-rtc__folha-html">Folha {{ $folhaAtual }}/{{ $folhaTotal }}</div>
        </td>
        <td>
            @if ($barcodeDataUri)
                <img src="{{ $barcodeDataUri }}" alt="Código de barras" class="danfe-rtc__barcode">
            @endif
            <div class="danfe-rtc__chave">CHAVE DE ACESSO</div>
            <div class="danfe-rtc__chave">{{ $chaveFormatada }}</div>
            @unless ($espelho ?? false)
                <div class="danfe-rtc__portal" style="margin-top: 3px;">
                    Consulta de autenticidade no portal nacional da NF-e<br>
                    www.nfe.fazenda.gov.br/portal ou no site da Sefaz Autorizadora
                </div>
            @endunless
        </td>
    </tr>
    <tr>
        <td colspan="2">
            <span class="danfe-rtc__label">NATUREZA DA OPERAÇÃO</span>
            <span class="danfe-rtc__value">{{ $naturezaOperacao }}</span>
        </td>
        <td>
            <span class="danfe-rtc__label">PROTOCOLO DE AUTORIZAÇÃO DE USO</span>
            <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $protocolo ?: '' }}</span>
        </td>
    </tr>
    <tr>
        <td>
            <span class="danfe-rtc__label">INSCRIÇÃO ESTADUAL</span>
            <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $emitente['ie'] ?: '' }}</span>
        </td>
        <td>
            <span class="danfe-rtc__label">IE DO SUBST. TRIB.</span>
            <span class="danfe-rtc__value danfe-rtc__value--normal">{{ ($emitente['ie_st'] ?? '') ?: '' }}</span>
        </td>
        <td>
            <span class="danfe-rtc__label">CNPJ / CPF</span>
            <span class="danfe-rtc__value">{{ $emitente['cnpj'] }}</span>
        </td>
    </tr>
    <tr>
        <td>
            <span class="danfe-rtc__label">CÓDIGO DO REGIME TRIBUTÁRIO</span>
            <span class="danfe-rtc__value">{{ $crtLabel ?: ($crt ?? '') }}</span>
        </td>
        <td colspan="2">
            <span class="danfe-rtc__label">TIPO DE REGIME DE APURAÇÃO DO IBS E DA CBS</span>
            <span class="danfe-rtc__value danfe-rtc__value--normal">&nbsp;</span>
        </td>
    </tr>
</table>
