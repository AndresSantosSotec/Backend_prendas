<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomIsrParametro extends Model
{
    protected $table = 'nom_isr_parametros';

    protected $fillable = [
        'departamento_id', 'vigente_desde', 'tasa_primer_tramo', 'tasa_segundo_tramo',
        'deduccion_personal', 'limite_primer_tramo', 'tope_planilla_iva', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'vigente_desde' => 'date:Y-m-d',
        'tasa_primer_tramo' => 'decimal:4',
        'tasa_segundo_tramo' => 'decimal:4',
        'deduccion_personal' => 'decimal:2',
        'limite_primer_tramo' => 'decimal:2',
        'tope_planilla_iva' => 'decimal:2',
        'activo' => 'boolean',
    ];
}
