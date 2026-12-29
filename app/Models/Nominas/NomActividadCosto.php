<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomActividadCosto extends Model
{
    protected $table = 'nom_actividades_costo';

    protected $fillable = ['codigo', 'nombre', 'descripcion', 'activo'];

    protected $casts = ['activo' => 'boolean'];
}
