<?php

namespace App\Support\Fiscal;

use App\Support\ForcaVendas\ForcaVendasMargemVendaCalculator;

/**
 * Rateio fiscal (somente XML) do desconto/acréscimo de cabeçalho da NFC-e.
 * Não altera venda, itens persistidos, caixa, estoque ou financeiro.
 *
 * Base: valor líquido do item após desconto individual. O vDesc do item no XML
 * fica desconto_item + parcela do cabeçalho (sem duplicar o individual no total).
 */
final class NfceDescontoCabecalhoRateio
{
    /**
     * @param  list<array{
     *     valor_bruto: float,
     *     desconto_item: float,
     *     acrescimo_item: float,
     *     liquido: float
     * }>  $linhas
     * @return array{
     *     linhas: list<array{
     *         valor_bruto: float,
     *         desconto_item: float,
     *         acrescimo_item: float,
     *         liquido: float,
     *         desconto_xml: float,
     *         acrescimo_xml: float,
     *         liquido_xml: float,
     *         rateio_desconto: float,
     *         rateio_acrescimo: float
     *     }>,
     *     valor_produtos: float,
     *     valor_desconto: float,
     *     valor_acrescimo: float,
     *     valor_nota: float
     * }
     */
    public static function aplicar(array $linhas, float $descontoCabecalho, float $acrescimoCabecalho, float $valorNota): array
    {
        $descontoCabecalho = round(max(0.0, $descontoCabecalho), 2);
        $acrescimoCabecalho = round(max(0.0, $acrescimoCabecalho), 2);
        $valorNota = round($valorNota, 2);

        $liquidos = [];
        foreach ($linhas as $i => $linha) {
            $linhas[$i]['valor_bruto'] = round((float) ($linha['valor_bruto'] ?? 0), 2);
            $linhas[$i]['desconto_item'] = round(max(0.0, (float) ($linha['desconto_item'] ?? 0)), 2);
            $linhas[$i]['acrescimo_item'] = round(max(0.0, (float) ($linha['acrescimo_item'] ?? 0)), 2);
            $linhas[$i]['liquido'] = round(max(0.0, (float) ($linha['liquido'] ?? 0)), 2);
            $liquidos[$i] = $linhas[$i]['liquido'];
        }

        $rateioDesc = self::ratear($liquidos, $descontoCabecalho);
        $rateioAcres = self::ratear($liquidos, $acrescimoCabecalho);

        foreach ($linhas as $i => $linha) {
            $rateioD = round((float) ($rateioDesc[$i] ?? 0), 2);
            $rateioA = round((float) ($rateioAcres[$i] ?? 0), 2);
            $descontoXml = round($linha['desconto_item'] + $rateioD, 2);
            $acrescimoXml = round($linha['acrescimo_item'] + $rateioA, 2);
            $linhas[$i]['rateio_desconto'] = $rateioD;
            $linhas[$i]['rateio_acrescimo'] = $rateioA;
            $linhas[$i]['desconto_xml'] = $descontoXml;
            $linhas[$i]['acrescimo_xml'] = $acrescimoXml;
            $linhas[$i]['liquido_xml'] = round($linha['valor_bruto'] - $descontoXml + $acrescimoXml, 2);
        }

        $linhas = self::fecharValorNota($linhas, $valorNota);

        $valorProdutos = round(array_sum(array_column($linhas, 'valor_bruto')), 2);
        $valorDesconto = round(array_sum(array_column($linhas, 'desconto_xml')), 2);
        $valorAcrescimo = round(array_sum(array_column($linhas, 'acrescimo_xml')), 2);

        return [
            'linhas' => $linhas,
            'valor_produtos' => $valorProdutos,
            'valor_desconto' => $valorDesconto,
            'valor_acrescimo' => $valorAcrescimo,
            'valor_nota' => $valorNota,
        ];
    }

    /**
     * @param  list<float>  $liquidos
     * @return list<float>
     */
    public static function ratear(array $liquidos, float $cabecalho): array
    {
        $n = count($liquidos);
        $partes = array_fill(0, $n, 0.0);
        $cabecalho = round(max(0.0, $cabecalho), 2);

        if ($cabecalho <= 0 || $n === 0) {
            return $partes;
        }

        $elegiveis = [];
        $bases = [];

        foreach ($liquidos as $i => $liq) {
            $liq = round(max(0.0, (float) $liq), 2);
            if ($liq <= 0) {
                continue;
            }
            $elegiveis[] = (int) $i;
            $bases[] = ['total' => $liq];
        }

        if ($bases === []) {
            return $partes;
        }

        $base = round(array_sum(array_column($bases, 'total')), 2);
        $alvo = min($cabecalho, $base);
        $rateio = ForcaVendasMargemVendaCalculator::ratearValorNosItens($alvo, $base, $bases);

        foreach ($rateio as $ei => $parte) {
            $i = $elegiveis[$ei];
            $cap = round((float) $liquidos[$i], 2);
            $partes[$i] = min(round((float) $parte, 2), $cap);
        }

        $soma = round(array_sum($partes), 2);
        $resto = round($alvo - $soma, 2);

        if ($resto > 0) {
            for ($k = count($elegiveis) - 1; $k >= 0 && $resto > 0; $k--) {
                $i = $elegiveis[$k];
                $cap = round(round((float) $liquidos[$i], 2) - $partes[$i], 2);
                if ($cap <= 0) {
                    continue;
                }
                $add = min($cap, $resto);
                $partes[$i] = round($partes[$i] + $add, 2);
                $resto = round($resto - $add, 2);
            }
        }

        if ($resto < 0) {
            for ($k = count($elegiveis) - 1; $k >= 0 && $resto < 0; $k--) {
                $i = $elegiveis[$k];
                $sub = min($partes[$i], -$resto);
                $partes[$i] = round($partes[$i] - $sub, 2);
                $resto = round($resto + $sub, 2);
            }
        }

        return $partes;
    }

    /**
     * Ajusta só a parcela de cabeçalho (nunca reduz vDesc abaixo do desconto individual)
     * para vProd − vDesc + vOutro = total original da venda.
     *
     * @param  list<array<string, float>>  $linhas
     * @return list<array<string, float>>
     */
    public static function fecharValorNota(array $linhas, float $valorNota): array
    {
        if ($linhas === []) {
            return $linhas;
        }

        $calc = self::liquidoItens($linhas);
        $delta = round($calc - $valorNota, 2);

        if (abs($delta) < 0.005) {
            return $linhas;
        }

        $ordem = array_keys($linhas);
        usort($ordem, static function (int $a, int $b) use ($linhas): int {
            $pesoA = (float) ($linhas[$a]['liquido'] ?? 0);
            $pesoB = (float) ($linhas[$b]['liquido'] ?? 0);

            return $pesoB <=> $pesoA;
        });

        foreach ($ordem as $i) {
            $delta = round(self::liquidoItens($linhas) - $valorNota, 2);
            if (abs($delta) < 0.005) {
                break;
            }

            if ($delta > 0) {
                $linhas[$i]['rateio_desconto'] = round($linhas[$i]['rateio_desconto'] + $delta, 2);
            } else {
                $reduzir = min($linhas[$i]['rateio_desconto'], -$delta);
                $linhas[$i]['rateio_desconto'] = round($linhas[$i]['rateio_desconto'] - $reduzir, 2);
                $ainda = round(-$delta - $reduzir, 2);
                if ($ainda > 0) {
                    $linhas[$i]['rateio_acrescimo'] = round($linhas[$i]['rateio_acrescimo'] + $ainda, 2);
                }
            }

            $linhas[$i]['desconto_xml'] = round($linhas[$i]['desconto_item'] + $linhas[$i]['rateio_desconto'], 2);
            $linhas[$i]['acrescimo_xml'] = round($linhas[$i]['acrescimo_item'] + $linhas[$i]['rateio_acrescimo'], 2);
            $linhas[$i]['liquido_xml'] = round(
                $linhas[$i]['valor_bruto'] - $linhas[$i]['desconto_xml'] + $linhas[$i]['acrescimo_xml'],
                2,
            );
        }

        return $linhas;
    }

    /**
     * Troco fiscal: diferença já existente entre soma dos vPag e o vNF.
     * Não cria pagamento nem altera o financeiro.
     */
    public static function valorTrocoXml(float $somaPagamentos, float $valorNota, float $trocoVenda = 0.0): float
    {
        $somaPagamentos = round($somaPagamentos, 2);
        $valorNota = round($valorNota, 2);
        $diff = round($somaPagamentos - $valorNota, 2);

        if ($diff <= 0) {
            return 0.0;
        }

        $trocoVenda = round(max(0.0, $trocoVenda), 2);
        if ($trocoVenda > 0 && abs($trocoVenda - $diff) < 0.005) {
            return $trocoVenda;
        }

        return $diff;
    }

    /**
     * @param  list<array<string, float>>  $linhas
     */
    private static function liquidoItens(array $linhas): float
    {
        $soma = 0.0;
        foreach ($linhas as $linha) {
            $soma += round(
                (float) $linha['valor_bruto'] - (float) $linha['desconto_xml'] + (float) $linha['acrescimo_xml'],
                2,
            );
        }

        return round($soma, 2);
    }
}
