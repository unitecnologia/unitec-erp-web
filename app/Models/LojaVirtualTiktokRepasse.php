<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Repasse (statement) da TikTok Shop guardado para a futura conciliacao. Etapa 5.1: so consulta e armazenamento;
 * nenhum registro daqui baixa titulo, estorna ou lanca no Livro Caixa.
 */
class LojaVirtualTiktokRepasse extends Model
{
    public const PAGO = 'PAID';

    public const PROCESSANDO = 'PROCESSING';

    public const FALHOU = 'FAILED';

    protected $table = 'loja_virtual_tiktok_repasses';

    protected $fillable = [
        'loja_virtual_id',
        'statement_id',
        'statement_time',
        'moeda',
        'status_pagamento',
        'payment_id',
        'pago_em',
        'valor_receita',
        'valor_taxas',
        'valor_frete',
        'valor_ajustes',
        'valor_liquido',
        'valor_reserva',
        'valor_a_pagar',
        'itens_total',
        'itens_gravados',
        'itens_completos_em',
        'consultado_em',
        'ultimo_erro',
    ];

    protected function casts(): array
    {
        return [
            'statement_time' => 'integer',
            'pago_em' => 'datetime',
            'valor_receita' => 'decimal:2',
            'valor_taxas' => 'decimal:2',
            'valor_frete' => 'decimal:2',
            'valor_ajustes' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
            'valor_reserva' => 'decimal:2',
            'valor_a_pagar' => 'decimal:2',
            'itens_total' => 'integer',
            'itens_gravados' => 'integer',
            'itens_completos_em' => 'datetime',
            'consultado_em' => 'datetime',
        ];
    }

    public function itens(): HasMany
    {
        return $this->hasMany(LojaVirtualTiktokRepasseItem::class, 'repasse_id');
    }

    /** As tabelas da 5.1 existem? "Existe" fica em cache para sempre; "nao existe" vale 10 min (banco ainda sem a migration). */
    public static function tabelaExiste(): bool
    {
        $chave = 'erp:tiktok:tem_repasses';
        $guardado = Cache::get($chave);

        if ($guardado !== null) {
            return (int) $guardado === 1;
        }

        try {
            $existe = Schema::hasTable('loja_virtual_tiktok_repasses') && Schema::hasTable('loja_virtual_tiktok_repasse_itens');
        } catch (\Throwable) {
            return false;
        }

        if ($existe) {
            Cache::forever($chave, 1);
        } else {
            Cache::put($chave, 0, now()->addMinutes(10));
        }

        return $existe;
    }
}
