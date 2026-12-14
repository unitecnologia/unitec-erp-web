<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuração e conexão de uma Loja Virtual (plataforma Mercado Livre).
 * Client Secret e tokens são criptografados no banco local e nunca serializados (hidden).
 */
class LojaVirtualMeli extends Model
{
    protected $table = 'loja_virtual_meli';

    /** @var list<string> */
    protected $hidden = [
        'client_secret',
        'access_token',
        'refresh_token',
    ];

    protected $fillable = [
        'loja_virtual_id',
        'is_hub',
        'client_id',
        'client_secret',
        'redirect_uri',
        'app_url',
        'hub_url',
        'user_id',
        'nickname',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'vinculado_em',
    ];

    protected function casts(): array
    {
        return [
            'is_hub' => 'boolean',
            'client_secret' => SafeEncryptedString::class,
            'access_token' => SafeEncryptedString::class,
            'refresh_token' => SafeEncryptedString::class,
            'token_expires_at' => 'datetime',
            'vinculado_em' => 'datetime',
        ];
    }

    public function loja(): BelongsTo
    {
        return $this->belongsTo(LojaVirtual::class, 'loja_virtual_id');
    }

    public function estaConectada(): bool
    {
        return filled($this->access_token);
    }
}
