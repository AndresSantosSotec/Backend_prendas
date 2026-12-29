<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NomPrestamoInterno extends Model
{
    protected $table = 'nom_prestamos_internos';
    protected $fillable = [
        'empleado_id', 'fecha_otorgamiento', 'monto_total',
        'cuota_mensual', 'saldo_pendiente', 'estado', 'observaciones', 'usuario_id',
    ];
    protected $casts = [
        'fecha_otorgamiento' => 'date:Y-m-d',
        'monto_total' => 'decimal:2',
        'cuota_mensual' => 'decimal:2',
        'saldo_pendiente' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function abonos(): HasMany
    {
        return $this->hasMany(NomPrestamoAbono::class, 'prestamo_id');
    }
}
