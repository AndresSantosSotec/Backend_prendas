<?php

namespace App\Models\Security;

use Illuminate\Database\Eloquent\Model;

class PermisoCatalogo extends Model
{
    protected $table = 'permisos_catalogo';

    protected $fillable = [
        'key',
        'modulo_key',
        'grupo',
        'tipo',
        'label',
        'descripcion',
        'niveles_validos',
        'descripciones_niveles',
        'default_roles',
        'conflictos_segregacion',
        'es_opt_in',
        'sincronizado_en',
        'orden',
    ];

    protected $casts = [
        'niveles_validos' => 'array',
        'descripciones_niveles' => 'array',
        'default_roles' => 'array',
        'conflictos_segregacion' => 'array',
        'es_opt_in' => 'boolean',
        'sincronizado_en' => 'datetime',
        'orden' => 'integer',
    ];
}
