<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class PdvCaixaMovimento extends Model
{
    protected $table = 'pdv_caixa_movimentos';

    protected $fillable = [
        'pdv_caixa_sessao_id',
        'user_id',
        'tipo',
        'historico',
        'forma_pagamento',
        'plano_conta_codigo',
        'sangria_destino',
        'entrada',
        'saida',
        'pdv_venda_id',
    ];

    protected function casts(): array
    {
        return [
            'entrada' => 'decimal:2',
            'saida' => 'decimal:2',
        ];
    }

    /**
     * Operador do lançamento novo. Sem a coluna, ou sem operador, o payload segue sem user_id.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function comOperador(array $payload, ?int $userId): array
    {
        if (! Schema::hasColumn((new static)->getTable(), 'user_id')) {
            unset($payload['user_id']);

            return $payload;
        }

        if ($userId !== null && $userId > 0) {
            $payload['user_id'] = $userId;
        }

        return $payload;
    }

    public function sessao(): BelongsTo
    {
        return $this->belongsTo(PdvCaixaSessao::class, 'pdv_caixa_sessao_id');
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(PdvVenda::class, 'pdv_venda_id');
    }
}
