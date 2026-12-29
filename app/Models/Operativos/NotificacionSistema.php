<?php

namespace App\Models\Operativos;

use Illuminate\Database\Eloquent\Model;

class NotificacionSistema extends Model
{
    protected $table = 'notificaciones_sistema';

    protected $fillable = [
        'user_id',
        'rol_destino',
        'sucursal_id',
        'tipo',
        'titulo',
        'mensaje',
        'modulo',
        'url_modulo',
        'referencia_id',
        'prioridad',
        'datos_extra',
        'leida',
        'leida_en',
    ];

    protected $casts = [
        'leida' => 'boolean',
        'leida_en' => 'datetime',
        'datos_extra' => 'array',
    ];
}
