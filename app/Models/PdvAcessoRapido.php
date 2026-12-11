<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PdvAcessoRapido extends Model
{
    protected $table = 'pdv_acesso_rapido';

    protected $fillable = [
        'terminal_id',
        'empresa_id',
        'slots_count',
        'itens',
        'abas',
    ];

    protected function casts(): array
    {
        return [
            'slots_count' => 'integer',
            'itens' => 'array',
            'abas' => 'array',
        ];
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * @return list<array{pos: int, product_id: int}>
     */
    public function itensNormalizados(): array
    {
        return self::normalizeItensList($this->itens);
    }

    /**
     * @param  mixed  $itens
     * @return list<array{pos: int, product_id: int}>
     */
    public static function normalizeItensList(mixed $itens): array
    {
        $out = [];

        foreach (is_array($itens) ? $itens : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $pos = (int) ($row['pos'] ?? -1);
            $productId = (int) ($row['product_id'] ?? 0);

            if ($pos < 0 || $productId <= 0) {
                continue;
            }

            $out[] = [
                'pos' => $pos,
                'product_id' => $productId,
            ];
        }

        return $out;
    }

    /**
     * Abas do Acesso Rápido. Favoritos sempre existe.
     * Cada aba de grupo guarda atalhos próprios em `itens`.
     *
     * @return list<array{type: string, grupo: ?string, label: string, itens: list<array{pos: int, product_id: int}>}>
     */
    public function abasNormalizadas(): array
    {
        $out = [];
        $hasFavoritos = false;
        $grupos = [];

        foreach (is_array($this->abas) ? $this->abas : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = strtolower(trim((string) ($row['type'] ?? '')));

            if ($type === 'favoritos') {
                if ($hasFavoritos) {
                    continue;
                }

                $out[] = [
                    'type' => 'favoritos',
                    'grupo' => null,
                    'label' => 'Favoritos',
                    'itens' => self::normalizeItensList($row['itens'] ?? []),
                ];
                $hasFavoritos = true;

                continue;
            }

            if ($type !== 'grupo') {
                continue;
            }

            $grupo = mb_strtoupper(trim((string) ($row['grupo'] ?? $row['nome'] ?? '')), 'UTF-8');

            if ($grupo === '' || isset($grupos[$grupo])) {
                continue;
            }

            $grupos[$grupo] = true;
            $label = trim((string) ($row['label'] ?? ''));
            $out[] = [
                'type' => 'grupo',
                'grupo' => $grupo,
                'label' => $label !== '' ? mb_strtoupper($label, 'UTF-8') : $grupo,
                'itens' => self::normalizeItensList($row['itens'] ?? []),
            ];
        }

        if (! $hasFavoritos) {
            array_unshift($out, [
                'type' => 'favoritos',
                'grupo' => null,
                'label' => 'Favoritos',
                'itens' => [],
            ]);
        }

        return $out;
    }
}
