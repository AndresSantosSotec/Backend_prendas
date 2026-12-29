<?php

namespace App\Models\Operativos;

use Illuminate\Database\Eloquent\Model;

class NotificacionUsuarioEstado extends Model
{
    protected $table = 'notificaciones_usuario_estado';

    protected $fillable = [
        'notificacion_id',
        'user_id',
        'leida',
        'leida_en',
        'eliminada',
        'eliminada_en',
    ];

    protected $casts = [
        'leida' => 'boolean',
        'leida_en' => 'datetime',
        'eliminada' => 'boolean',
        'eliminada_en' => 'datetime',
    ];
}
