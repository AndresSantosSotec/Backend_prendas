<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomConceptoIngreso extends Model
{
    protected $table = 'nom_conceptos_ingreso';

    protected $fillable = [
        'codigo', 'nombre', 'afecto_igss', 'afecto_isr', 'es_comision', 'activo',
    ];

    protected $casts = [
        'afecto_igss' => 'boolean',
        'afecto_isr' => 'boolean',
        'es_comision' => 'boolean',
        'activo' => 'boolean',
    ];
}
