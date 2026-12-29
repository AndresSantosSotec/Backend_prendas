<?php

namespace App\Models\Nominas;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPrestacionPago extends Model
{
    protected $table = 'nom_prestaciones_pagos';
    protected $fillable = [
        'empleado_id', 'periodo_id', 'tipo', 'anio', 'fecha_pago', 'modalidad',
        'dias_calculados', 'salario_promedio', 'salario_pendiente', 'incentivo_proporcional',
        'indemnizacion', 'aguinaldo', 'bono14', 'vacaciones', 'preaviso',
        'descuento_prestamos', 'igss_finiquito', 'monto_total', 'saldo_pendiente',
        'despido_injustificado', 'override_manual', 'motivo_override',
        'diario_id', 'poliza_id', 'estado', 'observaciones', 'usuario_id',
    ];
    protected $casts = [
        'fecha_pago' => 'date:Y-m-d',
        'salario_promedio' => 'decimal:2',
        'salario_pendiente' => 'decimal:2',
        'incentivo_proporcional' => 'decimal:2',
        'indemnizacion' => 'decimal:2',
        'aguinaldo' => 'decimal:2',
        'bono14' => 'decimal:2',
        'vacaciones' => 'decimal:2',
        'preaviso' => 'decimal:2',
        'descuento_prestamos' => 'decimal:2',
        'igss_finiquito' => 'decimal:2',
        'monto_total' => 'decimal:2',
        'saldo_pendiente' => 'decimal:2',
        'despido_injustificado' => 'boolean',
        'override_manual' => 'boolean',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
