<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NomFrecuenciaPago extends Model
{
    protected $table = 'nom_frecuencias_pago';
    protected $fillable = [
        'codigo', 'nombre', 'dias_periodo', 'tipo', 'pagos_mes',
        'porcentaje_anticipo_default', 'activo',
    ];
    protected $casts = [
        'dias_periodo' => 'integer',
        'pagos_mes' => 'decimal:2',
        'porcentaje_anticipo_default' => 'decimal:2',
        'activo' => 'boolean',
    ];

    public function empleados(): HasMany
    {
        return $this->hasMany(NomEmpleado::class, 'frecuencia_pago_id');
    }
}
