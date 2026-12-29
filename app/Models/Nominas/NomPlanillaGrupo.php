<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomPlanillaGrupo extends Model
{
    protected $table = 'nom_planilla_grupos';

    protected $fillable = [
        'tipo_planilla', 'nombre', 'departamentos_json', 'orden',
        'elaboro_nombre', 'elaboro_cargo', 'reviso_nombre', 'reviso_cargo',
        'vobo_nombre', 'vobo_cargo', 'activo',
    ];

    protected $casts = [
        'orden' => 'integer',
        'activo' => 'boolean',
    ];
}
