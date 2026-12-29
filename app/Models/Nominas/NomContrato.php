<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomContrato extends Model
{
    protected $table = 'nom_contratos';

    protected $fillable = [
        'empleado_id', 'numero_ciclo', 'fecha_ingreso', 'fecha_baja',
        'motivo_baja', 'salario_inicial', 'puesto', 'estado',
        'finiquito_id', 'usuario_id',
    ];

    protected $casts = [
        'numero_ciclo' => 'integer',
        'fecha_ingreso' => 'date:Y-m-d',
        'fecha_baja' => 'date:Y-m-d',
        'salario_inicial' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
