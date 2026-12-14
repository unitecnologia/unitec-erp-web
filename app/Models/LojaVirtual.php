<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class LojaVirtual extends Model
{
    public const PLATAFORMA_SITE = 'site';

    public const PLATAFORMA_TIKTOK_SHOP = 'tiktok_shop';

    public const PLATAFORMA_MERCADO_LIVRE = 'mercado_livre';

    /** URL fixa exibida para lojas TikTok Shop (a coluna url é obrigatória no schema). */
    public const TIKTOK_URL_PADRAO = 'https://seller-br.tiktok.com';

    /** URL fixa exibida para lojas Mercado Livre (a coluna url é obrigatória no schema). */
    public const MERCADO_LIVRE_URL_PADRAO = 'https://www.mercadolivre.com.br';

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
        'plataforma',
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

    public function tiktok(): HasOne
    {
        return $this->hasOne(LojaVirtualTiktok::class, 'loja_virtual_id');
    }

    public function meli(): HasOne
    {
        return $this->hasOne(LojaVirtualMeli::class, 'loja_virtual_id');
    }

    public function ehTiktokShop(): bool
    {
        return $this->plataforma === self::PLATAFORMA_TIKTOK_SHOP;
    }

    public function ehMercadoLivre(): bool
    {
        return $this->plataforma === self::PLATAFORMA_MERCADO_LIVRE;
    }

    /** Loja de marketplace: sem URL/credencial de site, conectada por OAuth. */
    public function ehMarketplace(): bool
    {
        return $this->ehTiktokShop() || $this->ehMercadoLivre();
    }
}
