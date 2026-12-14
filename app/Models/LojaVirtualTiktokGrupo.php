<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Categoria da TikTok Shop memorizada para um grupo de produtos do ERP, por loja virtual.
 */
class LojaVirtualTiktokGrupo extends Model
{
    protected $table = 'loja_virtual_tiktok_grupos';

    protected $fillable = [
        'loja_virtual_id',
        'grupo',
        'grupo_chave',
        'categoria_id',
        'categoria_nome',
        'categoria_versao',
        'atributos',
    ];

    protected function casts(): array
    {
        return [
            'atributos' => 'array',
        ];
    }

    /** Chave de comparação do grupo: sem espaços sobrando e sem diferença de maiúsculas/minúsculas. */
    public static function chave(?string $grupo): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $grupo)));
    }
}
