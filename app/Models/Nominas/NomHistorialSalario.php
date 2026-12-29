<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomHistorialSalario extends Model
{
    protected $table = 'nom_historial_salarios';
    protected $fillable = [
        'empleado_id', 'salario_anterior', 'salario_nuevo',
        'bonificacion_anterior', 'bonificacion_nueva',
        'fecha_vigencia', 'motivo', 'usuario_id',
    ];
    protected $casts = [
        'salario_anterior' => 'decimal:2',
        'salario_nuevo' => 'decimal:2',
        'bonificacion_anterior' => 'decimal:2',
        'bonificacion_nueva' => 'decimal:2',
        'fecha_vigencia' => 'date:Y-m-d',
    ];
}
