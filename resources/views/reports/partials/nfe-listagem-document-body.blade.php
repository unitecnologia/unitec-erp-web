@php
    use App\Support\Erp\Reports\NfeListagemReport;

    $columnTotals = NfeListagemReport::columnTotals($nfes, $columns);
    $hasNfes = count($nfes) > 0;
    $inutilizacoesRows = $inutilizacoesRows ?? [];
    $temInutilizacoes = count($inutilizacoesRows) > 0;
@endphp
<div class="nfe-list-doc">
    <div class="nfe-list-doc__frame">
        <div class="nfe-list-doc__header">
            <div class="nfe-list-doc__logo-cell">
                <div class="nfe-list-doc__logo">
                    @if (filled($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="Logomarca">
                    @elseif (filled($logoUrl ?? null))
                        <img src="{{ $logoUrl }}" alt="Logomarca">
                    @else
                        <span class="nfe-list-doc__logo-fallback">U</span>
                    @endif
                </div>
            </div>

            <div class="nfe-list-doc__company-cell">
                <span class="nfe-list-doc__company-name">{{ mb_strtoupper($empresa?->nome ?? 'UNITECNOLOGIA SISTEMAS', 'UTF-8') }}</span>
                @if (filled($empresa?->responsavel))
                    <span>{{ mb_strtoupper($empresa->responsavel, 'UTF-8') }}<br></span>
                @endif
                @if (filled($empresaEndereco))
                    <span>{{ $empresaEndereco }}<br></span>
                @endif
                <span>
                    FONE: {{ $empresa?->telefone ?: '' }}&nbsp;&nbsp;EMAIL: {{ $empresa?->email ?: '' }}
                </span>
            </div>
        </div>

        <hr class="nfe-list-doc__rule">

        <div class="nfe-list-doc__title">{{ $reportTitle }}</div>

        <div class="nfe-list-doc__filters">
            <span>| SITUAÇÃO: {{ mb_strtoupper($statusLabel, 'UTF-8') }}</span>
            <span>| ORDENADO: {{ mb_strtoupper($orderLabel, 'UTF-8') }}</span>
            @if ($locateLabel ?? null)
                <span>| LOCALIZAR: {{ mb_strtoupper($locateLabel, 'UTF-8') }}</span>
            @endif
        </div>

        <table class="nfe-list-doc__table">
            <colgroup>
                @foreach ($columns as $column)
                    <col style="width: {{ NfeListagemReport::columnWidthPercent($column) }};">
                @endforeach
            </colgroup>
            <thead>
                <tr>
                    @foreach ($columns as $column)
                        <th @class([
                            NfeListagemReport::columnCssClass($column),
                            'num' => NfeListagemReport::isNumericColumn($column),
                        ])>
                            {{ $columnLabels[$column] ?? $column }}
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($nfes as $nfe)
                    <tr>
                        @foreach ($columns as $column)
                            <td @class([
                                NfeListagemReport::columnCssClass($column),
                                'num' => NfeListagemReport::isNumericColumn($column),
                            ])>
                                {{ NfeListagemReport::cellValue($nfe, $column) }}
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($columns) }}" class="nfe-list-doc__empty">Nenhuma NF-e encontrada.</td>
                    </tr>
                @endforelse
            </tbody>
            @if ($hasNfes)
                <tfoot>
                    <tr class="nfe-list-doc__totals">
                        @foreach ($columns as $column)
                            <td @class([
                                NfeListagemReport::columnCssClass($column),
                                'num' => NfeListagemReport::isNumericColumn($column),
                            ])>
                                {{ $columnTotals[$column] }}
                            </td>
                        @endforeach
                    </tr>
                </tfoot>
            @endif
        </table>

        <div class="nfe-list-doc__footer">
            <span>Relatório emitido em {{ $printedAt->format('d/m/Y - H:i:s') }}</span>
            <span class="nfe-list-doc__footer-page">Pág. 1</span>
        </div>
    </div>

    @if ($temInutilizacoes)
        <div class="nfe-list-doc__frame" style="margin-top: 8mm;">
            <div class="nfe-list-doc__title">NUMERAÇÕES INUTILIZADAS</div>
            <table class="nfe-list-doc__table">
                <thead>
                    <tr>
                        <th>SÉRIE</th>
                        <th>FAIXA</th>
                        <th>DATA</th>
                        <th>PROTOCOLO</th>
                        <th>JUSTIFICATIVA</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($inutilizacoesRows as $row)
                        <tr>
                            <td>{{ $row['serie'] }}</td>
                            <td>{{ $row['faixa'] }}</td>
                            <td>{{ $row['data'] }}</td>
                            <td>{{ $row['protocolo'] }}</td>
                            <td>{{ $row['justificativa'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
