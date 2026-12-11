<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LojaVirtual extends Model
{
    protected $table = 'lojas_virtuais';

    /**
     * Nunca serializar a credencial (Livewire/JSON/logs). Acesso explícito via atributo continua ok.
     *
     * @var list<string>
     */
    protected $hidden = [
        'credencial',
    ];

    protected $fillable = [
        'uuid',
        'empresa_id',
        'nome',
        'url',
        'credencial',
        'price_table_id',
        'estoque_id',
        'ativo',
        'catalogo_sincronizado_em',
        'catalogo_assinatura',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $loja): void {
            if (blank($loja->uuid)) {
                $loja->uuid = (string) Str::uuid();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'credencial' => SafeEncryptedString::class,
            'catalogo_sincronizado_em' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function priceTable(): BelongsTo
    {
        return $this->belongsTo(PriceTable::class, 'price_table_id');
    }

    public function estoque(): BelongsTo
    {
        return $this->belongsTo(Estoque::class, 'estoque_id');
    }

    public function produtos(): HasMany
    {
        return $this->hasMany(LojaVirtualProduto::class, 'loja_virtual_id');
    }

    public function produtosAtivos(): HasMany
    {
        return $this->produtos()->where('ativo', true);
    }
}
