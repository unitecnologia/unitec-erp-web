<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Dados e situação da publicação de um produto da loja virtual na TikTok Shop.
 */
class LojaVirtualTiktokPublicacao extends Model
{
    public const NAO_PUBLICADO = 'nao_publicado';

    public const EM_ANALISE = 'em_analise';

    public const PUBLICADO = 'publicado';

    public const ERRO = 'erro';

    protected $table = 'loja_virtual_tiktok_publicacoes';

    protected $fillable = [
        'loja_virtual_id',
        'product_id',
    ];

    protected function casts(): array
    {
        return [
            'atributos' => 'array',
            'midias' => 'array',
            'categoria_do_grupo' => 'boolean',
            'peso_kg' => 'decimal:3',
            'comprimento_cm' => 'integer',
            'largura_cm' => 'integer',
            'altura_cm' => 'integer',
            'erro_em' => 'datetime',
            'enviado_em' => 'datetime',
            'verificado_em' => 'datetime',
        ];
    }

    public static function rotulo(?string $situacao): string
    {
        return match ($situacao) {
            self::EM_ANALISE => 'Em análise',
            self::PUBLICADO => 'Publicado',
            self::ERRO => 'Erro',
            default => 'Não publicado',
        };
    }
}
