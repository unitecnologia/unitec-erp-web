<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EtiquetaModeloRegistro extends Model
{
    protected $table = 'etiqueta_modelos';

    protected $fillable = [
        'empresa_id',
        'codigo',
        'nome',
        'sistema',
        'origem',
        'largura_mm',
        'altura_mm',
        'layout',
    ];

    protected $casts = [
        'sistema' => 'boolean',
        'largura_mm' => 'float',
        'altura_mm' => 'float',
        'layout' => 'array',
    ];
}
