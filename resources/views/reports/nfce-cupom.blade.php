<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>{{ $pageTitle ?? ('NFC-e #' . str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT)) }}</title>
    <style>
        @php($bobinaMm = (int) ($bobinaMm ?? ((($bobinaWidth ?? 48) <= 32) ? 58 : 80)))
        @page { margin: 4mm; size: {{ $bobinaMm }}mm auto; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Courier New', Courier, monospace;
            font-size: 10px;
            color: #111;
            margin: 0;
            padding: 8px;
            max-width: {{ $bobinaMm }}mm;
            line-height: 1.3;
        }
        h1, h2 {
            margin: 0;
            text-align: center;
            font-size: 11px;
            line-height: 1.3;
        }
        .meta {
            margin-bottom: 6px;
            line-height: 1.3;
            text-align: center;
        }
        .meta--left { text-align: left; }
        .meta--info {
            text-align: left;
            margin: 4px 0 6px;
            white-space: pre-wrap;
        }
        .meta--info .info-line { margin: 0; }
        .meta--info .info-line--title {
            font-weight: 700;
            text-align: center;
            margin-bottom: 2px;
        }
        .divider {
            border-top: 1px dashed #333;
            margin: 6px 0;
        }
        .itens {
            margin: 0 0 4px;
            white-space: pre;
            font-size: 9px;
            letter-spacing: -0.02em;
            line-height: 1.22;
            /* Sem transform: scaleX — em drivers térmicos a seção de itens saía em branco. */
        }
        .itens .hdr {
            font-weight: 700;
            border-bottom: 1px dashed #333;
            margin-bottom: 2px;
            padding-bottom: 1px;
        }
        .itens .row { margin: 0 0 0.45em; }
        .totais {
            border-top: 1px dashed #333;
            padding-top: 4px;
            line-height: 1.4;
        }
        .totais div {
            display: flex;
            justify-content: space-between;
        }
        .totais .total-final {
            font-weight: 700;
            font-size: 11px;
        }
        .economizou {
            margin-top: 4px;
            font-weight: 700;
            display: flex;
            justify-content: space-between;
        }
        .rtc-totais {
            margin-top: 4px;
            white-space: pre;
            font-size: 9px;
            line-height: 1.25;
        }
        .fiscal-qr {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 4px;
            width: 100%;
        }
        .fiscal-qr__code {
            flex: 0 0 46%;
            width: 46%;
            max-width: 46%;
            height: auto;
        }
        .fiscal-qr__code svg {
            width: 100% !important;
            height: auto !important;
            display: block;
        }
        .fiscal-qr__info {
            flex: 1 1 54%;
            min-width: 0;
            text-align: left;
            font-size: 10.5px;
            line-height: 1.35;
            font-weight: 600;
        }
        .fiscal-qr__info strong {
            display: block;
            font-size: 11px;
            font-weight: 700;
        }
        .chave {
            font-size: 10px;
            line-height: 1.3;
            word-break: break-all;
        }
        .barcode {
            display: block;
            width: 100%;
            max-height: 36px;
            object-fit: contain;
            margin: 3px 0;
        }
        .toolbar { margin-bottom: 10px; }
        .via-label {
            text-align: center;
            font-size: 9px;
            margin: 10px 0 6px;
            border-top: 1px dashed #999;
            padding-top: 6px;
        }
        @media print {
            .toolbar { display: none; }
            body { padding: 0; }
            .page-break { page-break-before: always; }
        }
    </style>
</head>
<body>
    @unless ($embed ?? false)
        <div class="toolbar">
            <button type="button" onclick="window.print()">Imprimir</button>
        </div>
    @endunless

    @for ($via = 1; $via <= $copias; $via++)
        @if ($via > 1)
            <div class="page-break"></div>
        @endif

        @if ($copias > 1)
            <div class="via-label">Via {{ $via }} de {{ $copias }}</div>
        @endif

        <h1>{{ $emitente['fantasia'] ?: $emitente['nome'] }}</h1>
        <div class="meta">
            <div>{{ $emitente['nome'] }}</div>
            <div>CNPJ: {{ $emitente['cnpj'] }} IE: {{ $emitente['ie'] }}</div>
            <div>{{ $emitente['endereco'] }}</div>
            <div>{{ $emitente['municipio'] }} — {{ $emitente['uf'] }}</div>
            @if ($emitente['telefone'] !== '')
                <div>Fone: {{ $emitente['telefone'] }}</div>
            @endif
        </div>

        <div class="meta meta--info">
            @foreach (($infoHeaderLines ?? []) as $index => $infoLine)
                <div @class(['info-line', 'info-line--title' => $index === 0])>{{ $infoLine }}</div>
            @endforeach
        </div>

        <div class="divider"></div>

        <div class="itens">
            @foreach (($itemHeaderLines ?? [$itemHeader]) as $hdrLinha)
                <div class="hdr">{{ $hdrLinha }}</div>
            @endforeach
            @foreach ($itemLines as $index => $linhas)
                @foreach ($linhas as $linha)
                    <div class="row">{{ $linha }}</div>
                @endforeach
            @endforeach
        </div>

        <div class="totais">
            <div><span>Subtotal</span><span>R$ {{ number_format((float) ($danfeSubtotal ?? $venda->subtotal), 2, ',', '') }}</span></div>
            @if ((float) ($danfeDesconto ?? $venda->desconto) > 0)
                <div><span>Desconto</span><span>R$ {{ number_format((float) ($danfeDesconto ?? $venda->desconto), 2, ',', '') }}</span></div>
            @endif
            @if ((float) ($danfeAcrescimo ?? $venda->acrescimo) > 0)
                <div><span>Acréscimo</span><span>R$ {{ number_format((float) ($danfeAcrescimo ?? $venda->acrescimo), 2, ',', '') }}</span></div>
            @endif
            <div class="total-final"><span>TOTAL NFC-e</span><span>R$ {{ number_format((float) ($totalNfceImpressao ?? $venda->total), 2, ',', '') }}</span></div>
            @if ((float) ($danfeTroco ?? $venda->troco) > 0)
                <div><span>Troco</span><span>R$ {{ number_format((float) ($danfeTroco ?? $venda->troco), 2, ',', '') }}</span></div>
            @endif
            @if (($economizado ?? 0) > 0)
                <div class="economizou"><span>Voce economizou</span><span>R$ {{ number_format((float) $economizado, 2, ',', '') }}</span></div>
            @endif
        </div>

        @if ($venda->pagamentos->isNotEmpty())
            <div class="meta meta--left" style="margin-top: 4px;">
                <div><strong>Formas de pagamento</strong></div>
                @foreach ($venda->pagamentos as $pagamento)
                    <div>{{ $pagamento->linhaCupom() }}</div>
                @endforeach
            </div>
        @else
            <div class="meta meta--left" style="margin-top: 4px;">
                <div>Pagamento: {{ $venda->forma_pagamento }}</div>
            </div>
        @endif

        @if (! empty($rtcDanfeLinhas) && is_array($rtcDanfeLinhas))
            <div class="meta meta--left rtc-totais">
                @foreach ($rtcDanfeLinhas as $linhaRtc)
                    <div>{{ $linhaRtc }}</div>
                @endforeach
            </div>
        @endif

        @if (filled($cpfNota ?? null))
            <div class="meta meta--left" style="margin-top: 4px;">CPF: {{ $cpfNota }}</div>
        @endif

        @if ($venda->observacoes)
            <div class="meta meta--left" style="margin-top: 4px;">{{ $venda->observacoes }}</div>
        @endif

        <div class="divider"></div>

        @if ($barcodeDataUri)
            <img class="barcode" src="{{ $barcodeDataUri }}" alt="Código de barras da chave NFC-e">
        @endif

        <div class="fiscal-qr">
            <div class="fiscal-qr__code">{!! $qrSvg !!}</div>
            <div class="fiscal-qr__info">
                <strong>{{ ($simulada ?? true) ? 'Protocolo (simulado)' : 'Protocolo de autorização' }}</strong>
                <div>{{ $protocoloFormatado }}</div>
                <div>Nº {{ $numeroNf }}</div>
                <div>Série {{ $serie }} · Modelo {{ $modelo }}</div>
                <div style="margin-top: 3px;"><strong>Chave de acesso</strong></div>
                <div class="chave">
                    @foreach (\App\Support\Erp\Printing\EscPos\NfceQrInfoRaster::wrapChave((string) ($chave ?? ''), 20) as $chaveLinha)
                        <div>{{ $chaveLinha }}</div>
                    @endforeach
                </div>
            </div>
        </div>

        @if ($obsNfce !== '')
            <div class="meta meta--left" style="margin-top: 4px;">{{ $obsNfce }}</div>
        @endif

        @if (! empty($mensagemCreditoDanfeNfce))
            <div class="meta meta--left" style="margin-top: 6px; font-weight: 800; text-transform: uppercase;">
                {{ $mensagemCreditoDanfeNfce }}
            </div>
        @endif

        @if (! empty($mensagensLegaisNfce) && is_array($mensagensLegaisNfce))
            <div class="meta meta--left" style="margin-top: 4px;">
                @foreach ($mensagensLegaisNfce as $mensagemLegal)
                    @if ($mensagemLegal !== ($mensagemCreditoDanfeNfce ?? null))
                        <div>{{ $mensagemLegal }}</div>
                    @endif
                @endforeach
            </div>
        @endif

        <div class="meta" style="margin-top: 6px;">
            @forelse (($linhasIbpt ?? []) as $linhaIbpt)
                <div class="meta meta--left">{{ $linhaIbpt }}</div>
            @empty
                <div class="meta meta--left">Tributos aprox. conforme Lei 12.741/2012 — IBPT.</div>
            @endforelse
            @unless ($simulada ?? true)
                <div>Consulte pela chave de acesso</div>
            @endunless
            <div>Impresso em {{ $printedAt->format('d/m/Y H:i:s') }}</div>
            <div style="margin-top: 4px; font-weight: 800; text-transform: uppercase;">DESENVOLVIDO POR UNITECNOLOGIA SISTEMAS LTDA</div>
        </div>
    @endfor

    @if ($autoPrint)
        <script>
            window.addEventListener('load', () => {
                window.setTimeout(() => window.print(), 300);
            });
        </script>
    @endif
</body>
</html>
