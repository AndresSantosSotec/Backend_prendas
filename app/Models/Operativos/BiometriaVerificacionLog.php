<?php

namespace App\Models\Operativos;

use Illuminate\Database\Eloquent\Model;

class BiometriaVerificacionLog extends Model
{
    protected $table = 'biometria_verificaciones_log';

    protected $fillable = [
        'cliente_id',
        'credito_prendario_id',
        'contexto',
        'resultado',
        'score',
        'usuario_id',
        'sucursal_id',
        'dispositivo',
        'observaciones',
    ];

    protected $casts = [
        'score' => 'decimal:2',
    ];
}
