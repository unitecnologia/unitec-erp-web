<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Transacao de um repasse da TikTok Shop (pedido, ajuste ou reserva) com os valores separados e o vinculo com o
 * pedido do Monitor e o titulo do Contas a Receber. Somente informativo nesta etapa.
 */
class LojaVirtualTiktokRepasseItem extends Model
{
    protected $table = 'loja_virtual_tiktok_repasse_itens';

    protected $fillable = [
        'repasse_id',
        'loja_virtual_id',
        'chave',
        'tipo',
        'tiktok_order_id',
        'pedido_em',
        'ajuste_id',
        'reserva_id',
        'reserva_status',
        'reserva_liberacao_em',
        'forca_vendas_order_id',
        'conta_receber_id',
        'ajuste_posterior',
        'valor_bruto',
        'valor_desconto',
        'valor_desconto_plataforma',
        'valor_reembolso',
        'valor_receita',
        'valor_frete',
        'valor_comissao',
        'valor_taxa_item',
        'valor_taxas',
        'valor_ajuste',
        'valor_reserva',
        'valor_liquido',
        'detalhe',
    ];

    protected function casts(): array
    {
        return [
            'pedido_em' => 'datetime',
            'reserva_liberacao_em' => 'datetime',
            'ajuste_posterior' => 'boolean',
            'valor_bruto' => 'decimal:2',
            'valor_desconto' => 'decimal:2',
            'valor_desconto_plataforma' => 'decimal:2',
            'valor_reembolso' => 'decimal:2',
            'valor_receita' => 'decimal:2',
            'valor_frete' => 'decimal:2',
            'valor_comissao' => 'decimal:2',
            'valor_taxa_item' => 'decimal:2',
            'valor_taxas' => 'decimal:2',
            'valor_ajuste' => 'decimal:2',
            'valor_reserva' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
            'detalhe' => 'array',
        ];
    }

    public function repasse(): BelongsTo
    {
        return $this->belongsTo(LojaVirtualTiktokRepasse::class, 'repasse_id');
    }
}
