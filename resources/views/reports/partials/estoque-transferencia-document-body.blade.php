@php
    use App\Support\Erp\Reports\EstoqueTransferenciaReport;
@endphp
<style>
    .transf-doc__meta {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 3mm;
    }
    .transf-doc__meta td {
        width: 50%;
        border: 1px solid #bbb;
        padding: 1.4mm 1.8mm;
        vertical-align: top;
    }
    .transf-doc__rotulo {
        display: block;
        font-size: 9px;
        font-weight: 700;
        text-transform: uppercase;
        color: #333;
    }
    .transf-doc__valor {
        display: block;
        font-size: 11px;
        font-weight: 700;
    }
    .transf-doc__aviso {
        margin: 0 0 3mm;
        padding: 1.5mm 2mm;
        border: 1px solid #111;
        text-align: center;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.04em;
    }
    .transf-doc__obs {
        margin: 0 0 3mm;
        font-size: 10px;
    }
    .pessoa-list-doc__table thead {
        display: table-header-group;
    }
    .pessoa-list-doc__table tr,
    .transf-doc__assinaturas {
        page-break-inside: avoid;
    }
    .transf-doc__assinaturas {
        width: 100%;
        margin-top: 12mm;
        border-collapse: collapse;
    }
    .transf-doc__assinaturas td {
        width: 50%;
        padding: 0 8mm;
        text-align: center;
        font-size: 10px;
        vertical-align: bottom;
    }
    .transf-doc__assinaturas .linha {
        border-top: 1px solid #111;
        padding-top: 1.5mm;
        margin-top: 12mm;
    }
    @page {
        size: A4 portrait;
        margin: 10mm;
        @bottom-right {
            content: "Pág. " counter(page);
            font-size: 10px;
        }
    }
</style>
<div class="pessoa-list-doc">
    <div class="pessoa-list-doc__frame">
        <div class="pessoa-list-doc__header">
            <div class="pessoa-list-doc__logo-cell">
                <div class="pessoa-list-doc__logo">
                    @if (filled($logoDataUri))
                        <img src="{{ $logoDataUri }}" alt="Logomarca">
                    @elseif (filled($logoUrl ?? null))
                        <img src="{{ $logoUrl }}" alt="Logomarca">
                    @else
                        <span class="pessoa-list-doc__logo-fallback">U</span>
                    @endif
                </div>
            </div>

            <div class="pessoa-list-doc__company-cell">
                <span class="pessoa-list-doc__company-name">{{ mb_strtoupper($empresa?->nome ?? 'UNITECNOLOGIA SISTEMAS', 'UTF-8') }}</span>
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

        <hr class="pessoa-list-doc__rule">

        <div class="pessoa-list-doc__title">{{ $reportTitle }}</div>

        @if ($provisoria)
            <div class="transf-doc__aviso">DOCUMENTO PROVISÓRIO — TRANSFERÊNCIA AINDA NÃO CONFIRMADA</div>
        @endif

        <table class="transf-doc__meta">
            <tr>
                <td>
                    <span class="transf-doc__rotulo">Número</span>
                    <span class="transf-doc__valor">{{ $numero !== '' ? $numero : '—' }}</span>
                </td>
                <td>
                    <span class="transf-doc__rotulo">Data</span>
                    <span class="transf-doc__valor">{{ $data !== '' ? $data : '—' }}</span>
                </td>
            </tr>
            <tr>
                <td>
                    <span class="transf-doc__rotulo">Origem</span>
                    <span class="transf-doc__valor">{{ $origem }}</span>
                </td>
                <td>
                    <span class="transf-doc__rotulo">Destino</span>
                    <span class="transf-doc__valor">{{ $destino }}</span>
                </td>
            </tr>
            <tr>
                <td>
                    <span class="transf-doc__rotulo">Responsável</span>
                    <span class="transf-doc__valor">{{ $responsavel }}</span>
                </td>
                <td>
                    <span class="transf-doc__rotulo">Situação</span>
                    <span class="transf-doc__valor">{{ $situacao }}</span>
                </td>
            </tr>
            @if (filled($tipoPreco))
                <tr>
                    <td colspan="2">
                        <span class="transf-doc__rotulo">Tipo de preço</span>
                        <span class="transf-doc__valor">{{ $tipoPreco }}</span>
                    </td>
                </tr>
            @endif
        </table>

        @if (filled($observacoes))
            <p class="transf-doc__obs"><strong>Observações:</strong> {{ $observacoes }}</p>
        @endif

        <table class="pessoa-list-doc__table">
            <thead>
                <tr>
                    <th>CÓD.</th>
                    <th>DESCRIÇÃO</th>
                    <th>UN</th>
                    <th class="num">QTD.</th>
                    <th class="num">UNITÁRIO</th>
                    <th class="num">TOTAL</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($itens as $item)
                    <tr>
                        <td>{{ $item['codigo'] }}</td>
                        <td class="nome">{{ $item['descricao'] }}</td>
                        <td>{{ $item['unidade'] }}</td>
                        <td class="num">{{ EstoqueTransferenciaReport::formatQuantidade((float) $item['qtd']) }}</td>
                        <td class="num">{{ EstoqueTransferenciaReport::formatMoney((float) $item['valor_unitario']) }}</td>
                        <td class="num">{{ EstoqueTransferenciaReport::formatMoney((float) $item['valor_total']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="pessoa-list-doc__empty">Nenhum produto na transferência.</td>
                    </tr>
                @endforelse
            </tbody>
            @if (count($itens) > 0)
                <tfoot>
                    <tr class="pessoa-list-doc__totals">
                        <td colspan="3">TOTAIS</td>
                        <td class="num">{{ EstoqueTransferenciaReport::formatQuantidade((float) $totalQuantidade) }}</td>
                        <td></td>
                        <td class="num">{{ EstoqueTransferenciaReport::formatMoney((float) $totalValor) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>

        <table class="transf-doc__assinaturas">
            <tr>
                <td>
                    <div class="linha">Assinatura de entrega</div>
                </td>
                <td>
                    <div class="linha">Assinatura de recebimento</div>
                </td>
            </tr>
        </table>

        <div class="pessoa-list-doc__footer">
            <span>Relatório emitido em {{ $printedAt->format('d/m/Y - H:i:s') }}</span>
            <span class="pessoa-list-doc__footer-page">UNI Sistemas</span>
        </div>
    </div>
</div>
