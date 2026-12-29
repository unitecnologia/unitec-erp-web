@php
    use App\Support\Erp\Reports\ContaPagarRelatorio;
    $colCount = max(count($columns), 1);
    $agrupar = $agrupar ?? 'nenhum';
@endphp
<style>
    @page {
        size: A4 landscape;
        margin: 7mm 6mm 10mm 6mm;
        @bottom-right {
            content: "Pág. " counter(page) " / " counter(pages);
            font-size: 8px;
            font-family: Arial, Helvetica, sans-serif;
        }
    }

    .cr-pagar-doc {
        font-family: Arial, Helvetica, sans-serif;
        font-size: 8px;
        line-height: 1.12;
        color: #111;
    }

    .cr-pagar-doc__frame {
        padding: 1.5mm 2mm 2mm;
    }

    .cr-pagar-doc__header {
        display: table;
        width: 100%;
    }

    .cr-pagar-doc__logo-cell,
    .cr-pagar-doc__company-cell {
        display: table-cell;
        vertical-align: middle;
    }

    .cr-pagar-doc__logo-cell {
        width: 9mm;
        padding-right: 2mm;
    }

    .cr-pagar-doc__logo {
        width: 8mm;
        height: 8mm;
        text-align: center;
    }

    .cr-pagar-doc__logo img {
        max-width: 8mm;
        max-height: 8mm;
    }

    .cr-pagar-doc__company-name {
        display: block;
        font-size: 10px;
        font-weight: 700;
        line-height: 1.15;
    }

    .cr-pagar-doc__company-cell {
        font-size: 7.5px;
        line-height: 1.15;
    }

    .cr-pagar-doc__rule {
        height: 0;
        border: none;
        border-top: 1px solid #111;
        margin: 0.8mm 0;
    }

    .cr-pagar-doc__title {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.03em;
        margin: 0.4mm 0;
        text-align: center;
    }

    .cr-pagar-doc__filters {
        display: flex;
        flex-wrap: wrap;
        gap: 0.4mm 2.4mm;
        margin: 0.4mm 0 1.4mm;
        padding-bottom: 0.6mm;
        font-size: 7.5px;
        line-height: 1.25;
        clear: both;
    }

    .cr-pagar-doc__table {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
    }

    .cr-pagar-doc__table th,
    .cr-pagar-doc__table td {
        border: 1px solid #666;
        padding: 0.28mm 0.55mm;
        font-size: 7.5px;
        line-height: 1.12;
        vertical-align: middle;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .cr-pagar-doc__table th {
        font-size: 7px;
        font-weight: 700;
        background: #e8eef6;
        text-align: left;
    }

    .cr-pagar-doc__table td.num,
    .cr-pagar-doc__table th.num {
        text-align: right;
    }

    .cr-pagar-doc__table tbody tr.cr-pagar-doc__data td {
        background: #fff;
    }

    .cr-pagar-doc__table tbody tr.cr-pagar-doc__data--alt td {
        background: #f4f7fb;
    }

    .cr-pagar-doc__group td {
        background: #d9e4f2 !important;
        font-weight: 700;
        font-size: 8px;
        padding: 0.45mm 0.7mm;
    }

    .cr-pagar-doc__subtotal td {
        background: #eef3f9 !important;
        font-weight: 700;
        font-size: 7.5px;
    }

    .cr-pagar-doc__empty {
        text-align: center;
        padding: 3mm !important;
    }

    .cr-pagar-doc__resumo {
        width: 100%;
        margin-top: 1.2mm;
        border-collapse: collapse;
    }

    .cr-pagar-doc__resumo td {
        border: 1px solid #333;
        padding: 0.55mm 1.1mm;
        font-size: 8px;
        font-weight: 700;
        background: #f3f6fb;
        white-space: nowrap;
    }

    .cr-pagar-doc__footer {
        margin-top: 1mm;
        font-size: 7.5px;
        display: flex;
        justify-content: space-between;
    }

    @media print {
        .cr-pagar-doc__frame {
            padding: 0;
        }

        .cr-pagar-doc__table thead {
            display: table-header-group;
        }

        .cr-pagar-doc__table tr,
        .cr-pagar-doc__resumo tr {
            break-inside: avoid;
            page-break-inside: avoid;
        }
    }
</style>
<div class="cr-pagar-doc">
    <div class="cr-pagar-doc__frame">
        <div class="cr-pagar-doc__header">
            <div class="cr-pagar-doc__logo-cell">
                <div class="cr-pagar-doc__logo">
                    @if (filled($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="Logomarca">
                    @elseif (filled($logoUrl ?? null))
                        <img src="{{ $logoUrl }}" alt="Logomarca">
                    @endif
                </div>
            </div>
            <div class="cr-pagar-doc__company-cell">
                <span class="cr-pagar-doc__company-name">{{ mb_strtoupper($empresa?->nome ?? 'UNITECNOLOGIA SISTEMAS', 'UTF-8') }}</span>
                <span>
                    @if (filled($empresaEndereco))
                        {{ $empresaEndereco }}
                        &nbsp;&nbsp;
                    @endif
                    FONE: {{ $empresa?->telefone ?: '' }}
                </span>
            </div>
        </div>

        <hr class="cr-pagar-doc__rule">
        <div class="cr-pagar-doc__title">{{ $reportTitle }}</div>

        <div class="cr-pagar-doc__filters">
            @foreach ($summaryLines as $line)
                <span>| {{ $line }}</span>
            @endforeach
            <span>| QTD: {{ $resumo['qtd'] }}</span>
        </div>

        <table class="cr-pagar-doc__table">
            <colgroup>
                @foreach ($columns as $column)
                    <col style="width: {{ ContaPagarRelatorio::columnWidthPercent($column, $columns) }}">
                @endforeach
            </colgroup>
            <thead>
                <tr>
                    @foreach ($columns as $column)
                        <th class="{{ ContaPagarRelatorio::isNumericColumn($column) ? 'num' : '' }}">
                            {{ $columnLabels[$column] ?? $column }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @php $printed = 0; @endphp
                @forelse ($groups as $group)
                    @if ($agrupar !== 'nenhum')
                        <tr class="cr-pagar-doc__group">
                            <td colspan="{{ $colCount }}">{{ mb_strtoupper(ContaPagarRelatorio::agruparLabels()[$agrupar] ?? 'GRUPO', 'UTF-8') }}: {{ $group['label'] }}</td>
                        </tr>
                    @endif

                    @foreach ($group['rows'] as $row)
                        @php $printed++; @endphp
                        <tr class="cr-pagar-doc__data{{ $printed % 2 === 0 ? ' cr-pagar-doc__data--alt' : '' }}">
                            @foreach ($columns as $column)
                                <td class="{{ ContaPagarRelatorio::isNumericColumn($column) ? 'num' : '' }}">
                                    {{ ContaPagarRelatorio::cellValue($row, $column) }}
                                </td>
                            @endforeach
                        </tr>
                    @endforeach

                    @if ($agrupar !== 'nenhum')
                        <tr class="cr-pagar-doc__subtotal">
                            <td colspan="{{ $colCount }}">{{ ContaPagarRelatorio::totalsLabel($group['totals'], 'SUBTOTAL') }}</td>
                        </tr>
                    @endif
                @empty
                    <tr>
                        <td colspan="{{ $colCount }}" class="cr-pagar-doc__empty">
                            Nenhum título encontrado com os filtros atuais.
                        </td>
                    </tr>
                @endforelse

                @if ($printed === 0 && count($groups) > 0)
                    <tr>
                        <td colspan="{{ $colCount }}" class="cr-pagar-doc__empty">
                            Nenhum título encontrado com os filtros atuais.
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>

        <table class="cr-pagar-doc__resumo">
            <tr>
                <td>{{ $resumo['qtd'] }} títulos</td>
                <td>Valor original {{ ContaPagarRelatorio::formatMoney((float) $resumo['valor']) }}</td>
                <td>Pago {{ ContaPagarRelatorio::formatMoney((float) $resumo['pago']) }}</td>
                <td>Saldo {{ ContaPagarRelatorio::formatMoney((float) $resumo['saldo']) }}</td>
                <td>Juros {{ ContaPagarRelatorio::formatMoney((float) $resumo['juros']) }}</td>
                <td>Multas {{ ContaPagarRelatorio::formatMoney((float) $resumo['multa']) }}</td>
                <td>Valor corrigido {{ ContaPagarRelatorio::formatMoney((float) $resumo['valor_corrigido']) }}</td>
            </tr>
        </table>

        <div class="cr-pagar-doc__footer">
            <span>Relatório emitido em {{ $printedAt->format('d/m/Y - H:i:s') }}</span>
            <span class="cr-pagar-doc__page">A4 paisagem</span>
        </div>
    </div>
</div>
