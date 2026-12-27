@php
    $transportador = $transportador ?? [
        'nome' => '', 'cnpj' => '', 'ie' => '', 'endereco' => '', 'municipio' => '', 'uf' => '',
        'placa' => '', 'placa_uf' => '', 'antt' => '', 'mod_frete' => '', 'mod_frete_label' => '',
    ];
    $volumes = $volumes ?? [
        'quantidade' => '', 'especie' => '', 'marca' => '', 'numeracao' => '',
        'peso_bruto' => '', 'peso_liquido' => '',
    ];
    $duplicatas = $duplicatas ?? [];
    $fatura = $fatura ?? ['numero' => '', 'valor_original' => '', 'valor_desconto' => '', 'valor_liquido' => ''];
    $informacoesFisco = $informacoesFisco ?? '';
    $horaEntrada = $horaEntrada ?? '';
    $totais = $totais ?? [];
    $danfePages = $danfePages ?? [[
        'first' => true,
        'last' => true,
        'itens' => $itens ?? [],
        'fillMm' => 0,
    ]];
@endphp

@foreach ($danfePages as $danfePageIndex => $page)
    @php
        $folhaAtual = $danfePageIndex + 1;
        $folhaTotal = count($danfePages);
    @endphp
    <div class="danfe-rtc__page">
        @if (! empty($page['first']) && ($espelho ?? false))
            @include('reports.partials.nfe-espelho-banner')
        @endif

        @if (! empty($page['first']))
            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                <colgroup>
                    <col style="width: 41%;">
                    <col style="width: 41%;">
                    <col style="width: 18%;">
                </colgroup>
                <tr>
                    <td colspan="2" class="danfe-rtc__canhoto">
                        RECEBEMOS DE {{ $emitente['nome'] }} OS PRODUTOS/SERVIÇOS CONSTANTES DA NOTA FISCAL ELETRÔNICA INDICADA AO LADO.
                    </td>
                    <td style="text-align: center;">
                        <div class="danfe-rtc__value danfe-rtc__value--center">NF-e</div>
                        <div class="danfe-rtc__value danfe-rtc__value--center">Nº {{ $numeroNota }}</div>
                        <div class="danfe-rtc__value danfe-rtc__value--center">Série {{ $serie }}</div>
                    </td>
                </tr>
                <tr>
                    <td>
                        <span class="danfe-rtc__label">DATA DE RECEBIMENTO</span>
                        <span class="danfe-rtc__value danfe-rtc__value--normal">&nbsp;</span>
                    </td>
                    <td>
                        <span class="danfe-rtc__label">IDENTIFICAÇÃO E ASSINATURA DO RECEBEDOR</span>
                        <span class="danfe-rtc__value danfe-rtc__value--normal">&nbsp;</span>
                    </td>
                    <td>
                        <div class="danfe-rtc__folha-html">Folha {{ $folhaAtual }}/{{ $folhaTotal }}</div>
                    </td>
                </tr>
            </table>
        @endif

        <table class="danfe-rtc__doc" cellspacing="0" cellpadding="0">
            <colgroup>
                <col style="width: 28%;">
                <col style="width: 8%;">
                <col style="width: 8%;">
                <col style="width: 9%;">
                <col style="width: 9%;">
                <col style="width: 13%;">
                <col style="width: 12%;">
                <col style="width: 13%;">
            </colgroup>
            <thead>
                <tr class="danfe-rtc__doc-head">
                    <td colspan="8">
                        @include('reports.partials.nfe-danfe-rtc-cabecalho')
                    </td>
                </tr>
            </thead>
            <tbody>
                @if (! empty($page['first']))
                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <colgroup>
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                </colgroup>
                                <tr>
                                    <td colspan="5" class="danfe-rtc__section">DESTINATÁRIO / REMETENTE</td>
                                </tr>
                                <tr>
                                    <td colspan="3">
                                        <span class="danfe-rtc__label">NOME / RAZÃO SOCIAL</span>
                                        <span class="danfe-rtc__value">{{ $destinatario['nome'] }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">CNPJ / CPF</span>
                                        <span class="danfe-rtc__value">{{ $destinatario['cnpj'] }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">DATA DA EMISSÃO</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $dataEmissao }}</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="2">
                                        <span class="danfe-rtc__label">ENDEREÇO</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $destinatario['endereco'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">MUNICÍPIO</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $destinatario['municipio'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">UF</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $destinatario['uf'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">DATA DA ENTRADA / SAÍDA</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $dataEntrada }}</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <span class="danfe-rtc__label">FONE / FAX</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $destinatario['telefone'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">INSCRIÇÃO ESTADUAL</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $destinatario['ie'] ?: '' }}</span>
                                    </td>
                                    <td colspan="2">&nbsp;</td>
                                    <td>
                                        <span class="danfe-rtc__label">HORA DA ENTRADA / SAÍDA</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $horaEntrada ?: '' }}</span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @if ($duplicatas !== [] || filled($fatura['numero'] ?? null) || filled($fatura['valor_liquido'] ?? null))
                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td class="danfe-rtc__section">FATURA / DUPLICATAS</td>
                                </tr>
                                <tr>
                                    <td>
                                        @if ($duplicatas !== [])
                                            @foreach ($duplicatas as $dupIndex => $dup)
                                                @if ($dupIndex > 0) | @endif
                                                {{ $dup['numero'] ?: '—' }}
                                                {{ filled($dup['vencimento']) ? $dup['vencimento'] : '' }}
                                                {{ filled($dup['valor']) ? 'R$ '.$dup['valor'] : '' }}
                                            @endforeach
                                        @else
                                            Fat. {{ $fatura['numero'] ?: '—' }}
                                            @if (filled($fatura['valor_liquido'] ?? null))
                                                — Líq. R$ {{ $fatura['valor_liquido'] }}
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    @endif

                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <colgroup>
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                </colgroup>
                                <tr>
                                    <td colspan="5" class="danfe-rtc__section">TOTAL DOS PRODUTOS E TOTAL DA NOTA</td>
                                </tr>
                                <tr>
                                    <td><span class="danfe-rtc__label">VALOR TOTAL DOS PRODUTOS</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['total_produtos'] ?? '0,00' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO FRETE</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['frete'] ?? '0,00' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO SEGURO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['seguro'] ?? '0,00' }}</span></td>
                                    <td><span class="danfe-rtc__label">DESCONTO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['desconto'] ?? '0,00' }}</span></td>
                                    <td><span class="danfe-rtc__label">OUTRAS DESPESAS</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['outras'] ?? '0,00' }}</span></td>
                                </tr>
                                <tr>
                                    <td colspan="5"><span class="danfe-rtc__label">VALOR TOTAL DA NOTA</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['total_nota'] ?? '0,00' }}</span></td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <colgroup>
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                    <col style="width: 20%;">
                                </colgroup>
                                <tr>
                                    <td colspan="5" class="danfe-rtc__section">TOTAL DO ICMS / IPI</td>
                                </tr>
                                <tr>
                                    <td><span class="danfe-rtc__label">BASE DE CÁLCULO DO ICMS</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['base_icms'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO ICMS</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['valor_icms'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">BASE DE CÁLCULO DO ICMS ST</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['base_icms_st'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO ICMS ST</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['valor_icms_st'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO IPI</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['total_ipi'] ?? '' }}</span></td>
                                </tr>
                                @if (! empty($totais['tem_fcp']) || ! empty($totais['tem_difal']))
                                <tr>
                                    <td><span class="danfe-rtc__label">VALOR DO FCP</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_fcp'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO FCP ST</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_fcp_st'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">DIFAL UF DESTINO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['vicms_uf_dest'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">FCP UF DESTINO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['vfcp_uf_dest'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">ICMS UF REMETENTE</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['vicms_uf_remet'] ?? '' }}</span></td>
                                </tr>
                                @endif
                                @if (! empty($totais['tem_icms_mono']))
                                <tr>
                                    <td><span class="danfe-rtc__label">BC ICMS MONOFÁSICO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['q_bc_mono'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR ICMS MONOFÁSICO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_icms_mono'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">BC ICMS MONO RETENÇÃO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['q_bc_mono_reten'] ?? '' }}</span></td>
                                    <td colspan="2"><span class="danfe-rtc__label">VALOR ICMS MONO RETENÇÃO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_icms_mono_reten'] ?? '' }}</span></td>
                                </tr>
                                @endif
                            </table>
                        </td>
                    </tr>

                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <colgroup>
                                    <col style="width: 25%;">
                                    <col style="width: 25%;">
                                    <col style="width: 25%;">
                                    <col style="width: 25%;">
                                </colgroup>
                                <tr>
                                    <td colspan="4" class="danfe-rtc__section">TOTAL DO IBS / CBS / IS</td>
                                </tr>
                                <tr>
                                    <td><span class="danfe-rtc__label">VALOR DA CBS</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_cbs'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO IBS UF</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_ibs_uf'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO IBS MUNICÍPIO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_ibs_mun'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DO IMPOSTO SELETIVO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_is'] ?? '' }}</span></td>
                                </tr>
                                @if (! empty($totais['tem_rtc_mono']))
                                <tr>
                                    <td><span class="danfe-rtc__label">VALOR DO IBS MONOFÁSICO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_ibs_mono'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">VALOR DA CBS MONOFÁSICA</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_cbs_mono'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">IBS MONO RETENÇÃO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_ibs_mono_reten'] ?? '' }}</span></td>
                                    <td><span class="danfe-rtc__label">CBS MONO RETENÇÃO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $totais['v_cbs_mono_reten'] ?? '' }}</span></td>
                                </tr>
                                @endif
                            </table>
                        </td>
                    </tr>

                    <tr class="danfe-rtc__bloco">
                        <td colspan="8">
                            <table class="danfe-rtc" cellspacing="0" cellpadding="0">
                                <colgroup>
                                    <col style="width: 16.67%;">
                                    <col style="width: 16.67%;">
                                    <col style="width: 16.67%;">
                                    <col style="width: 16.67%;">
                                    <col style="width: 16.66%;">
                                    <col style="width: 16.66%;">
                                </colgroup>
                                <tr>
                                    <td colspan="6" class="danfe-rtc__section">TRANSPORTADOR / VOLUMES TRANSPORTADOS</td>
                                </tr>
                                <tr>
                                    <td colspan="2">
                                        <span class="danfe-rtc__label">NOME / RAZÃO SOCIAL</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['nome'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">FRETE POR CONTA</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['mod_frete_label'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">CÓDIGO ANTT</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['antt'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">PLACA</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $transportador['placa'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">UF</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $transportador['placa_uf'] ?: '' }}</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <span class="danfe-rtc__label">CNPJ / CPF</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['cnpj'] ?: '' }}</span>
                                    </td>
                                    <td colspan="3">
                                        <span class="danfe-rtc__label">ENDEREÇO</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['endereco'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">MUNICÍPIO</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--normal">{{ $transportador['municipio'] ?: '' }}</span>
                                    </td>
                                    <td>
                                        <span class="danfe-rtc__label">UF</span>
                                        <span class="danfe-rtc__value danfe-rtc__value--center">{{ $transportador['uf'] ?: '' }}</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td><span class="danfe-rtc__label">QUANTIDADE</span><span class="danfe-rtc__value danfe-rtc__value--center">{{ $volumes['quantidade'] ?: '' }}</span></td>
                                    <td><span class="danfe-rtc__label">ESPÉCIE</span><span class="danfe-rtc__value danfe-rtc__value--normal">{{ $volumes['especie'] ?: '' }}</span></td>
                                    <td><span class="danfe-rtc__label">MARCA</span><span class="danfe-rtc__value danfe-rtc__value--normal">{{ $volumes['marca'] ?: '' }}</span></td>
                                    <td><span class="danfe-rtc__label">NUMERAÇÃO</span><span class="danfe-rtc__value danfe-rtc__value--normal">{{ $volumes['numeracao'] ?: '' }}</span></td>
                                    <td><span class="danfe-rtc__label">PESO BRUTO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $volumes['peso_bruto'] ?: '' }}</span></td>
                                    <td><span class="danfe-rtc__label">PESO LÍQUIDO</span><span class="danfe-rtc__value danfe-rtc__value--right">{{ $volumes['peso_liquido'] ?: '' }}</span></td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                @endif

                <tr class="danfe-rtc__cols">
                    <th colspan="8" class="danfe-rtc__section" style="text-align: left;">DADOS DOS PRODUTOS / SERVIÇOS</th>
                </tr>
                <tr class="danfe-rtc__cols">
                    <th style="width: 28%;">DESCRIÇÃO DO PRODUTO / SERVIÇO</th>
                    <th style="width: 8%;">CST / CFOP</th>
                    <th style="width: 8%;">QTD / UN</th>
                    <th style="width: 9%;">VLR UNIT</th>
                    <th style="width: 9%;">VLR TOTAL</th>
                    <th style="width: 13%;">BASES DE CÁLCULO</th>
                    <th style="width: 12%;">ALÍQUOTAS</th>
                    <th style="width: 13%;">VALOR DOS TRIBUTOS</th>
                </tr>
                @foreach ($page['itens'] as $item)
                    @include('reports.partials.nfe-danfe-rtc-item', ['item' => $item])
                @endforeach
                <tr class="danfe-rtc__fill">
                    <td colspan="8" style="height: {{ number_format((float) ($page['fillMm'] ?? 0), 2, '.', '') }}mm;">&nbsp;</td>
                </tr>
                @if (! empty($page['last']))
                    <tr class="danfe-rtc__compl">
                        <td colspan="6">
                            <span class="danfe-rtc__label">INFORMAÇÕES COMPLEMENTARES</span>
                            <div class="danfe-rtc__info">{{ $informacoesComplementares }}</div>
                        </td>
                        <td colspan="2">
                            <span class="danfe-rtc__label">RESERVADO AO FISCO</span>
                            <div class="danfe-rtc__info">{{ $informacoesFisco }}</div>
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>
        <div class="danfe-rtc__rodape-externo">Unitecnologia Sistemas | www.unitecnologiasc.com.br</div>
    </div>
@endforeach
