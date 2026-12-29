<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomIgssParametro extends Model
{
    protected $table = 'nom_igss_parametros';

    protected $fillable = [
        'vigente_desde', 'regimen', 'tasa_laboral', 'tasa_patronal',
        'tasa_intecap', 'tasa_irtra', 'tasa_complemento', 'base_minima',
        'activo', 'usuario_id',
    ];

    protected $casts = [
        'vigente_desde' => 'date:Y-m-d',
        'tasa_laboral' => 'decimal:4',
        'tasa_patronal' => 'decimal:4',
        'tasa_intecap' => 'decimal:4',
        'tasa_irtra' => 'decimal:4',
        'tasa_complemento' => 'decimal:4',
        'base_minima' => 'decimal:2',
        'activo' => 'boolean',
    ];
}
