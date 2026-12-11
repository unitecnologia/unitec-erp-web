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
}
