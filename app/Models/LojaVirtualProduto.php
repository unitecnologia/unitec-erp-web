<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LojaVirtualProduto extends Model
{
    protected $table = 'loja_virtual_produtos';

    protected $fillable = [
        'loja_virtual_id',
        'product_id',
        'ativo',
        'ordem',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'ordem' => 'integer',
            'sync_preco' => 'decimal:2',
            'sync_estoque' => 'integer',
            'sync_em' => 'datetime',
            'sync_erro_em' => 'datetime',
        ];
    }

    public function loja(): BelongsTo
    {
        return $this->belongsTo(LojaVirtual::class, 'loja_virtual_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Vinculado a um SKU da plataforma externa (TikTok Shop). */
    public function estaVinculadoExterno(): bool
    {
        return filled($this->externo_produto_id) && filled($this->externo_sku_id);
    }
}
