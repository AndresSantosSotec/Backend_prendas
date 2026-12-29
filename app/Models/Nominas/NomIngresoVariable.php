<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomIngresoVariable extends Model
{
    protected $table = 'nom_ingresos_variables';

    protected $fillable = [
        'empleado_id', 'concepto_ingreso_id', 'anio', 'mes', 'fecha',
        'monto', 'observaciones', 'estado', 'pago_id', 'usuario_id',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'monto' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function concepto(): BelongsTo
    {
        return $this->belongsTo(NomConceptoIngreso::class, 'concepto_ingreso_id');
    }
}
