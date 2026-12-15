<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Estado da Distribuição DF-e por CNPJ + ambiente fiscal (tp_amb 1 = produção, 2 = homologação).
 * Ver migration create_dfe_distribuicao_controle_table.
 */
class DfeDistribuicaoControle extends Model
{
    protected $table = 'dfe_distribuicao_controle';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tp_amb' => 'integer',
            'bloqueado_ate' => 'datetime',
            'consulta_lock_ate' => 'datetime',
            'lote_pendente_falhas' => 'integer',
        ];
    }
}
