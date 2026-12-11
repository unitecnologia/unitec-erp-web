<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'forma_pagamento_id',
    'cartao_maquininha_id',
    'cartao_bandeira_id',
    'qtd_parcelas',
    'taxa_percentual',
])]
class CartaoTaxa extends Model
{
    public const QTD_PARCELAS_MIN = 1;

    /** Teto do POS manual / matriz de taxas (não altera SuperTEF). */
    public const QTD_PARCELAS_MAX = 36;

    /** Quantidade de parcelas por aba no cadastro (3 colunas × 4 linhas). */
    public const PARCELAS_POR_ABA = 12;

    protected $table = 'cartao_taxas';

    protected function casts(): array
    {
        return [
            'forma_pagamento_id' => 'integer',
            'cartao_maquininha_id' => 'integer',
            'cartao_bandeira_id' => 'integer',
            'qtd_parcelas' => 'integer',
            'taxa_percentual' => 'decimal:4',
        ];
    }

    public function formaPagamento(): BelongsTo
    {
        return $this->belongsTo(FormaPagamento::class);
    }

    public function maquininha(): BelongsTo
    {
        return $this->belongsTo(CartaoMaquininha::class, 'cartao_maquininha_id');
    }

    public function bandeira(): BelongsTo
    {
        return $this->belongsTo(CartaoBandeira::class, 'cartao_bandeira_id');
    }

    /**
     * Parcelas disponíveis para cadastro conforme o tipo da forma.
     *
     * @return list<array{qtd: int, label: string}>
     */
    public static function parcelasDisponiveisParaTipo(?string $tipo, ?int $maxParcelas = null): array
    {
        $tipo = mb_strtolower(trim((string) $tipo), 'UTF-8');

        if ($tipo === 'cartao_debito') {
            return [
                ['qtd' => 1, 'label' => 'Débito'],
            ];
        }

        if (! in_array($tipo, ['cartao_credito', 'tef'], true)) {
            return [];
        }

        $teto = self::QTD_PARCELAS_MAX;
        if ($maxParcelas !== null && $maxParcelas > 0) {
            $teto = max(1, min(self::QTD_PARCELAS_MAX, $maxParcelas));
        }

        $itens = [];
        for ($qtd = self::QTD_PARCELAS_MIN; $qtd <= $teto; $qtd++) {
            $itens[] = [
                'qtd' => $qtd,
                'label' => $qtd === 1 ? '1x (à vista)' : $qtd.'x',
            ];
        }

        return $itens;
    }

    /**
     * Agrupa parcelas em abas de {@see PARCELAS_POR_ABA} (ex.: 1x–12x, 13x–24x, 25x–36x).
     *
     * @param  list<array{qtd: int, label: string}>  $parcelas
     * @return list<array{index: int, label: string, de: int, ate: int, parcelas: list<array{qtd: int, label: string}>}>
     */
    public static function abasDeParcelas(array $parcelas): array
    {
        if ($parcelas === []) {
            return [];
        }

        $abas = [];
        foreach (array_chunk(array_values($parcelas), self::PARCELAS_POR_ABA) as $index => $chunk) {
            $de = (int) $chunk[0]['qtd'];
            $ate = (int) $chunk[array_key_last($chunk)]['qtd'];
            $abas[] = [
                'index' => $index,
                'label' => $de === $ate ? ($chunk[0]['label'] ?? $de.'x') : $de.'x–'.$ate.'x',
                'de' => $de,
                'ate' => $ate,
                'parcelas' => $chunk,
            ];
        }

        return $abas;
    }

    public static function comboKey(int $maquininhaId, int $bandeiraId): string
    {
        return $maquininhaId.':'.$bandeiraId;
    }
}
