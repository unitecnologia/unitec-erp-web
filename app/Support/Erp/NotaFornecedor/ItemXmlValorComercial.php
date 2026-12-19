<?php

namespace App\Support\Erp\NotaFornecedor;

/**
 * Valor da linha e custo por unidade de estoque a partir do vUnCom/qCom originais do XML.
 *
 * Qtd. Emb. = qCom: unidade comercial do XML; custo = vUnCom ÷ Qtd. Unid.
 * Emb × Unid = qCom: só reembalou a quantidade do XML; custo = vUnCom.
 * Outra quantidade: alteração comercial; linha = Emb × vUnCom.
 */
final class ItemXmlValorComercial
{
    private const TOLERANCIA_QTD = 0.0005;

    /**
     * @return array{total: float, custo: float}|null null sem vUnCom/qCom do XML.
     */
    public static function resolver(float $emb, float $unid, float $vUnCom, float $qCom, float $vProd): ?array
    {
        if ($vUnCom <= 0 || $qCom <= 0) {
            return null;
        }

        if ($unid <= 0) {
            $unid = 1.0;
        }

        $qComExibida = round($qCom, 3);
        $totalOriginal = $vProd > 0 ? round($vProd, 2) : round($qCom * $vUnCom, 2);

        if (abs($emb - $qComExibida) < self::TOLERANCIA_QTD) {
            return ['total' => $totalOriginal, 'custo' => $vUnCom / $unid];
        }

        if (abs(round($emb * $unid, 3) - $qComExibida) < self::TOLERANCIA_QTD) {
            return ['total' => $totalOriginal, 'custo' => $vUnCom];
        }

        return [
            'total' => $emb > 0 ? round($emb * $vUnCom, 2) : 0.0,
            'custo' => $vUnCom / $unid,
        ];
    }

    /**
     * Fator Qtd. Unid. que leva a quantidade comercial à quantidade gravada (3 casas).
     */
    public static function fatorConversao(float $qtdGravada, float $qtdComercial): ?float
    {
        if ($qtdGravada <= 0 || $qtdComercial <= 0) {
            return null;
        }

        $razao = $qtdGravada / $qtdComercial;

        foreach ([round($razao), round($razao, 3)] as $fator) {
            if ($fator > 0 && abs(round($qtdComercial * $fator, 3) - $qtdGravada) < self::TOLERANCIA_QTD) {
                return (float) $fator;
            }
        }

        return null;
    }
}
