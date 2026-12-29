<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomDescuentoRecurrente extends Model
{
    protected $table = 'nom_descuentos_recurrentes';
    protected $fillable = [
        'empleado_id', 'tipo_descuento', 'concepto', 'monto_mensual',
        'monto_total', 'saldo_pendiente', 'prioridad', 'observaciones',
        'fecha_inicio', 'fecha_fin', 'activo', 'usuario_id',
    ];
    protected $casts = [
        'monto_mensual' => 'decimal:2',
        'monto_total' => 'decimal:2',
        'saldo_pendiente' => 'decimal:2',
        'prioridad' => 'integer',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'activo' => 'boolean',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
