<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Controle do envio do XML da NF-e (modelo 55 autorizada) à TikTok Shop, por pedido + pacote + chave.
 * O XML não é copiado para cá: sempre lido de nfes.xml (autorizado, intocado).
 */
class LojaVirtualTiktokNfeEnvio extends Model
{
    public const PENDENTE = 'pendente';

    public const ENVIADO = 'enviado';

    public const PROCESSANDO = 'processando';

    public const ACEITO = 'aceito';

    public const REJEITADO = 'rejeitado';

    public const ERRO = 'erro';

    /** A TikTok informou que o pedido não exige nota (ou foi cancelado): nada a enviar. */
    public const DISPENSADO = 'dispensado';

    protected $table = 'loja_virtual_tiktok_nfe_envios';

    protected $fillable = [
        'loja_virtual_id',
        'forca_vendas_order_id',
        'tiktok_order_id',
        'package_id',
        'nfe_id',
        'chave',
        'status',
        'tentativas',
        'proxima_tentativa_em',
        'ultima_tentativa_em',
        'enviado_em',
        'verificado_em',
        'confirmado_em',
        'ultimo_erro',
    ];

    protected function casts(): array
    {
        return [
            'tentativas' => 'integer',
            'proxima_tentativa_em' => 'datetime',
            'ultima_tentativa_em' => 'datetime',
            'enviado_em' => 'datetime',
            'verificado_em' => 'datetime',
            'confirmado_em' => 'datetime',
        ];
    }

    /**
     * A tabela existe? Em cache (o Monitor atualiza a cada poucos segundos): "existe" fica para sempre,
     * "não existe" vale por 10 min (banco ainda sem a migration).
     */
    public static function tabelaExiste(): bool
    {
        $chave = 'erp:tiktok:tem_nfe_envios';
        $guardado = Cache::get($chave);

        if ($guardado !== null) {
            return (int) $guardado === 1;
        }

        try {
            $existe = Schema::hasTable('loja_virtual_tiktok_nfe_envios');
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
