<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomIncidencia extends Model
{
    protected $table = 'nom_incidencias';
    protected $fillable = [
        'empleado_id', 'anio', 'mes', 'tipo', 'fecha', 'fecha_inicio', 'fecha_fin',
        'dias', 'con_goce', 'cantidad', 'monto', 'observaciones', 'estado', 'usuario_id',
    ];
    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'dias' => 'decimal:2',
        'con_goce' => 'boolean',
        'cantidad' => 'decimal:2',
        'monto' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
