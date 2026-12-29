<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomVacacion extends Model
{
    protected $table = 'nom_vacaciones';

    protected $fillable = [
        'empleado_id', 'contrato_id', 'ciclo_inicio', 'ciclo_fin',
        'modalidad', 'fecha_inicio', 'fecha_fin', 'dias_derecho',
        'dias_solicitados', 'monto_pagado', 'estado', 'pago_id',
        'observaciones', 'usuario_id',
    ];

    protected $casts = [
        'ciclo_inicio' => 'date:Y-m-d',
        'ciclo_fin' => 'date:Y-m-d',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'dias_derecho' => 'decimal:2',
        'dias_solicitados' => 'decimal:2',
        'monto_pagado' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(NomContrato::class, 'contrato_id');
    }
}
