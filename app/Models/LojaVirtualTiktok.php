<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conexão de uma Loja Virtual com a TikTok Shop, usando o app do próprio cliente.
 * App Secret e tokens são criptografados e nunca saem do banco local (hidden).
 */
class LojaVirtualTiktok extends Model
{
    public const STATUS_NAO_CONECTADA = 'nao_conectada';

    public const STATUS_PENDENTE = 'pendente';

    public const STATUS_CONECTADA = 'conectada';

    public const STATUS_REAUTORIZAR = 'reautorizar';

    public const STATUS_ERRO = 'erro';

    protected $table = 'loja_virtual_tiktok';

    /** @var list<string> */
    protected $hidden = [
        'app_secret',
        'access_token',
        'refresh_token',
        'oauth_state_hash',
    ];

    protected $fillable = [
        'loja_virtual_id',
        'status',
        'app_key',
        'app_secret',
        'service_id',
        'oauth_state_hash',
        'oauth_state_expira_em',
        'open_id',
        'access_token',
        'refresh_token',
        'access_expira_em',
        'refresh_expira_em',
        'shop_id',
        'shop_code',
        'shop_name',
        'shop_region',
        'seller_type',
        'seller_name',
        'shops',
        'granted_scopes',
        'vinculado_em',
        'testado_em',
        'ultimo_erro',
    ];

    protected function casts(): array
    {
        return [
            'app_secret' => SafeEncryptedString::class,
            'access_token' => SafeEncryptedString::class,
            'refresh_token' => SafeEncryptedString::class,
            'shops' => 'array',
            'granted_scopes' => 'array',
            'oauth_state_expira_em' => 'datetime',
            'access_expira_em' => 'datetime',
            'refresh_expira_em' => 'datetime',
            'vinculado_em' => 'datetime',
            'testado_em' => 'datetime',
        ];
    }

    public function loja(): BelongsTo
    {
        return $this->belongsTo(LojaVirtual::class, 'loja_virtual_id');
    }

    public function temCredenciais(): bool
    {
        return filled($this->app_key) && filled($this->app_secret) && filled($this->service_id);
    }

    /** Autorizada (mesmo que precise reautorizar): tem identidade de vendedor gravada. */
    public function estaConectada(): bool
    {
        return in_array($this->status, [self::STATUS_CONECTADA, self::STATUS_REAUTORIZAR], true)
            && filled($this->open_id);
    }

    /** shop_cipher da loja TikTok vinculada (exigido pelas APIs de loja). */
    public function shopCipher(): string
    {
        foreach ((array) $this->shops as $shop) {
            if (is_array($shop) && (string) ($shop['id'] ?? '') === (string) $this->shop_id) {
                return (string) ($shop['cipher'] ?? '');
            }
        }

        return '';
    }
}
