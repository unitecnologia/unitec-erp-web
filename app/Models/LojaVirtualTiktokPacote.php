<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Pacote de um pedido da TikTok Shop (ids e dados de logística vindos da consulta de pedidos), guardado
 * para a futura expedição. Nesta etapa só é gravado, nunca usado para enviar ou imprimir nada.
 */
class LojaVirtualTiktokPacote extends Model
{
    protected $table = 'loja_virtual_tiktok_pacotes';

    protected $fillable = [
        'loja_virtual_id',
        'forca_vendas_order_id',
        'tiktok_order_id',
        'package_id',
        'tracking_number',
        'shipping_provider_id',
        'shipping_provider',
        'shipping_type',
        'fulfillment_type',
        'delivery_option_id',
        'delivery_option_name',
        'warehouse_id',
        'rts_time',
        'rts_sla_time',
        'tts_sla_time',
        'collection_due_time',
        'handover_method',
        'envio_solicitado_em',
        'etiqueta_impressa_em',
    ];

    protected function casts(): array
    {
        return [
            'envio_solicitado_em' => 'datetime',
            'etiqueta_impressa_em' => 'datetime',
        ];
    }

    /** As colunas da expedição (4.2) existem? Em cache; "não existe" vale 10 min (banco ainda sem a migration). */
    public static function temColunasExpedicao(): bool
    {
        $chave = 'erp:tiktok:tem_pacotes_expedicao';
        $guardado = Cache::get($chave);

        if ($guardado !== null) {
            return (int) $guardado === 1;
        }

        try {
            $existe = Schema::hasColumn('loja_virtual_tiktok_pacotes', 'envio_solicitado_em');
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
