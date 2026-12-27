<?php

namespace App\Support\Erp\Nfe;

use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\PdvVenda;
use App\Models\PdvVendaItem;
use App\Models\Venda;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use RuntimeException;

/**
 * Monta o rascunho da NF-e de retaguarda a partir da venda do PDV.
 * No fluxo atual, estoque, caixa e financeiro só se movimentam após a transmissão.
 */
class NfePdvVendaService
{
    public function __construct(
        private readonly NfeVendaMercadoriaService $vendaMercadoria = new NfeVendaMercadoriaService(),
    ) {}

    /**
     * @return array{
     *     venda_id: int,
     *     pdv_venda_id: int,
     *     cliente_id: int,
     *     finalidade: string,
     *     movimento: string,
     *     data_emissao: string,
     *     data_saida: string,
     *     numero_pedido: string,
     *     natureza_operacao: string,
     *     forma_pgto: string,
     *     meio_pgto: string,
     *     obs_contribuinte: string,
     *     faturas: list<array{numero: string, data_vencimento: string, valor: string}>,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function montarPayload(PdvVenda $pdvVenda): array
    {
        $pdvVenda->loadMissing(['itens.product', 'pagamentos', 'person', 'venda', 'sessao']);

        $venda = $pdvVenda->venda;

        if ($venda instanceof Venda) {
            $this->vendaMercadoria->validar($venda);
        }

        $cliente = $pdvVenda->person ?? $venda?->cliente;

        if ($cliente === null && (int) ($pdvVenda->person_id ?? 0) <= 0) {
            throw new RuntimeException('A venda do PDV não possui cliente vinculado.');
        }

        if ($pdvVenda->itens->isEmpty()) {
            throw new RuntimeException('A venda do PDV não possui itens para emitir NF-e.');
        }

        $empresaId = (int) ($venda?->empresa_id ?? $pdvVenda->sessao?->empresa_id ?? ErpContext::currentEmpresaId() ?? 0);
        $empresa = $empresaId > 0 ? Empresa::query()->find($empresaId) : null;

        if ($empresa === null) {
            throw new RuntimeException('Empresa não identificada para a venda do PDV.');
        }

        $cfop = $this->vendaMercadoria->cfopVendaParaCliente($empresa, $cliente);
        $numeroPedido = ltrim((string) ($pdvVenda->numero ?? $venda?->numero ?? ''), '0');
        $numeroPedido = $numeroPedido !== '' ? $numeroPedido : (string) ($pdvVenda->numero ?? '');
        $data = $venda?->data?->format('Y-m-d') ?? now()->format('Y-m-d');

        $rows = [];

        foreach ($pdvVenda->itens as $item) {
            if (! $item instanceof PdvVendaItem) {
                continue;
            }

            $productId = (int) ($item->product_id ?? 0);

            if ($productId <= 0) {
                continue;
            }

            $rows[] = [
                'product_id' => $productId,
                'quantidade' => (float) $item->quantidade,
                'valor_unitario' => (float) $item->preco_unitario,
                'desconto' => round((float) ($item->desconto ?? 0), 2),
                'outros' => round((float) ($item->acrescimo ?? 0), 2),
                'descricao' => (string) ($item->descricao ?: $item->product?->descricao ?? ''),
                'cfop' => (string) $cfop,
                'pedido' => $numeroPedido,
            ];
        }

        if ($rows === []) {
            throw new RuntimeException('Nenhum item da venda possui produto vinculado para NF-e.');
        }

        $rows = $this->ratearExtra($rows, (float) ($pdvVenda->desconto ?? 0), 'desconto');
        $rows = $this->ratearExtra($rows, (float) ($pdvVenda->acrescimo ?? 0), 'outros');

        $formaLabel = $this->rotuloPagamentos($pdvVenda);
        $meioLabel = $this->rotuloMeioPagamento($pdvVenda);
        $faturas = $this->montarFaturas($pdvVenda);
        $obs = 'Venda PDV nº '.$numeroPedido.'.';

        if ($formaLabel !== '') {
            $obs .= ' Pagamentos: '.$formaLabel.'.';
        }

        $obsVenda = trim((string) ($pdvVenda->observacoes ?? ''));

        if ($obsVenda !== '') {
            $obs .= ' '.$obsVenda;
        }

        return [
            'venda_id' => (int) ($venda?->id ?? 0),
            'pdv_venda_id' => (int) $pdvVenda->id,
            'cliente_id' => (int) ($cliente?->id ?? $venda?->cliente_id ?? $pdvVenda->person_id ?? 0),
            'finalidade' => 'normal',
            'movimento' => 'saida',
            'data_emissao' => $data,
            'data_saida' => $data,
            'numero_pedido' => $numeroPedido,
            'natureza_operacao' => $this->vendaMercadoria->naturezaDeCfop($cfop),
            'forma_pgto' => $faturas !== [] ? 'a_prazo' : $this->vendaMercadoria->formaPgtoDeRotulo($meioLabel !== '' ? $meioLabel : $formaLabel),
            'meio_pgto' => $this->vendaMercadoria->meioPgtoDeRotulo($meioLabel !== '' ? $meioLabel : $formaLabel),
            'obs_contribuinte' => $obs,
            'faturas' => $faturas,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function ratearExtra(array $rows, float $valor, string $campo): array
    {
        $valor = round($valor, 2);

        if ($valor <= 0.009 || $rows === []) {
            return $rows;
        }

        $pesos = [];
        $soma = 0.0;

        foreach ($rows as $index => $row) {
            $peso = max(0.0, round(((float) $row['quantidade']) * ((float) $row['valor_unitario']), 2));
            $pesos[$index] = $peso;
            $soma += $peso;
        }

        $alocado = 0.0;
        $ultimo = array_key_last($rows);

        foreach ($rows as $index => $row) {
            if ($index === $ultimo) {
                $parte = round($valor - $alocado, 2);
            } elseif ($soma <= 0) {
                $parte = 0.0;
            } else {
                $parte = round($valor * ($pesos[$index] / $soma), 2);
                $alocado += $parte;
            }

            $rows[$index][$campo] = round(((float) ($row[$campo] ?? 0)) + $parte, 2);
        }

        return $rows;
    }

    private function rotuloMeioPagamento(PdvVenda $pdvVenda): string
    {
        $principal = $pdvVenda->pagamentos
            ->sortByDesc(fn ($pagamento): float => (float) ($pagamento->valor ?? 0))
            ->first();

        $forma = trim((string) ($principal?->forma ?? $pdvVenda->forma_pagamento ?? ''));

        return $forma;
    }

    private function rotuloPagamentos(PdvVenda $pdvVenda): string
    {
        if ($pdvVenda->pagamentos->isEmpty()) {
            return trim((string) ($pdvVenda->forma_pagamento ?? ''));
        }

        return $pdvVenda->pagamentos
            ->map(function ($pagamento): string {
                $forma = trim((string) ($pagamento->forma ?? ''));
                $valor = ErpMoney::formatBr((float) ($pagamento->valor ?? 0));

                return $forma !== '' ? $forma.' R$ '.$valor : '';
            })
            ->filter(fn (string $linha): bool => $linha !== '')
            ->implode(' / ');
    }

    /**
     * @return list<array{numero: string, data_vencimento: string, valor: string}>
     */
    private function montarFaturas(PdvVenda $pdvVenda): array
    {
        $contas = ContaReceber::query()
            ->where('pdv_venda_id', (int) $pdvVenda->id)
            ->orderBy('vencimento')
            ->orderBy('id')
            ->get();

        if ($contas->isEmpty()) {
            $snapshot = session('erp.pdv.nfe55_finalizar');
            $pagamentos = is_array($snapshot['pagamentos'] ?? null)
                ? $snapshot['pagamentos']
                : $pdvVenda->pagamentos
                    ->map(fn ($pagamento): array => [
                        'forma' => (string) ($pagamento->forma ?? ''),
                        'valor' => ErpMoney::formatBr((float) ($pagamento->valor ?? 0)),
                    ])
                    ->all();

            return (new \App\Support\Erp\Pdv\PdvVendaFinanceiroService())->preverFaturasNfe(
                $pagamentos,
                is_array($snapshot['tabela_prazo'] ?? null) ? $snapshot['tabela_prazo'] : null,
                is_array($snapshot['cartao_canhoto'] ?? null) ? $snapshot['cartao_canhoto'] : null,
            );
        }

        $faturas = [];

        foreach ($contas->values() as $index => $conta) {
            $faturas[] = [
                'numero' => str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'data_vencimento' => $conta->vencimento?->format('Y-m-d') ?? '',
                'valor' => ErpMoney::formatBr((float) ($conta->valor ?? 0)),
            ];
        }

        return $faturas;
    }

    /**
     * Campos fiscais que o operador pode complementar sem alterar o valor da venda.
     *
     * @var list<string>
     */
    private const CAMPOS_FISCAIS_ITEM = [
        'cfop', 'cst', 'csosn', 'ncm', 'origem', 'cest', 'info_adicionais',
        'cst_ipi', 'aliq_ipi', 'cst_pis', 'aliq_pis_icms',
        'cst_cofins', 'aliq_cofins_icms', 'aliq_icms', 'p_red_bc_icms', 'mod_bc_icms',
        'mod_bc_st', 'p_mva_st', 'p_red_bc_st', 'aliq_icms_st',
        'p_fcp', 'p_fcp_st', 'motivo_desoneracao', 'ind_deduz_deson',
        'class_trib', 'cst_ibs_cbs', 'alq_cbs', 'alq_ibs_mun', 'alq_ibs_uf',
        'p_red_ibs', 'p_red_cbs',
    ];

    /**
     * Mantém quantidade, preço, desconto e acréscimo da venda e preserva o complemento fiscal já informado.
     *
     * @param  list<array<string, mixed>>  $rowsVenda
     * @param  list<array<string, mixed>>  $rowsAtuais
     * @return list<array<string, mixed>>
     */
    public function mesclarComplementoFiscal(array $rowsVenda, array $rowsAtuais): array
    {
        $usados = [];

        foreach ($rowsVenda as $index => $rowVenda) {
            $productId = (int) ($rowVenda['product_id'] ?? 0);
            $atual = null;

            if (isset($rowsAtuais[$index]) && (int) ($rowsAtuais[$index]['product_id'] ?? 0) === $productId) {
                $atual = $rowsAtuais[$index];
                $usados[$index] = true;
            } else {
                foreach ($rowsAtuais as $atualIndex => $rowAtual) {
                    if (isset($usados[$atualIndex])) {
                        continue;
                    }

                    if ((int) ($rowAtual['product_id'] ?? 0) === $productId) {
                        $atual = $rowAtual;
                        $usados[$atualIndex] = true;
                        break;
                    }
                }
            }

            if ($atual === null) {
                continue;
            }

            foreach (self::CAMPOS_FISCAIS_ITEM as $campo) {
                if (array_key_exists($campo, $atual) && $atual[$campo] !== null && $atual[$campo] !== '') {
                    $rowsVenda[$index][$campo] = $atual[$campo];
                }
            }
        }

        return $rowsVenda;
    }

    /**
     * NF-e originada no PDV: o total fiscal (vNF) tem de ser igual ao total da venda, inclusive após tributos.
     */
    public function motivoTotalDivergenteDaVenda(Nfe $nfe): ?string
    {
        if (! (bool) ($nfe->origem_pdv ?? false)) {
            return null;
        }

        $pdvVendaId = (int) ($nfe->pdv_venda_id ?? 0);

        if ($pdvVendaId <= 0 && (int) ($nfe->venda_id ?? 0) > 0) {
            $pdvVendaId = (int) (PdvVenda::query()->where('venda_id', (int) $nfe->venda_id)->value('id') ?? 0);
        }

        $pdvVenda = $pdvVendaId > 0 ? PdvVenda::query()->find($pdvVendaId) : null;

        if ($pdvVenda === null) {
            return 'NF-e do PDV sem venda vinculada. Não é possível transmitir.';
        }

        $totalNfe = round((float) ($nfe->total ?? 0), 2);
        $totalVenda = round((float) ($pdvVenda->total ?? 0), 2);

        if (abs($totalNfe - $totalVenda) < 0.001) {
            return null;
        }

        return 'O total fiscal da NF-e (R$ '.ErpMoney::formatBr($totalNfe)
            .') deve ser igual ao total da venda do PDV (R$ '.ErpMoney::formatBr($totalVenda)
            .'). Ajuste o complemento tributário antes de transmitir.';
    }
}
