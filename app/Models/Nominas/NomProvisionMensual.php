<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomProvisionMensual extends Model
{
    protected $table = 'nom_provisiones_mensuales';
    protected $fillable = [
        'periodo_id', 'empleado_id', 'departamento_id', 'anio', 'mes', 'sueldo_devengado_real',
        'tasa_indemnizacion', 'prov_aguinaldo', 'prov_bono14', 'prov_vacaciones',
        'prov_indemnizacion', 'diario_id', 'poliza_id',
    ];
    protected $casts = [
        'sueldo_devengado_real' => 'decimal:2',
        'tasa_indemnizacion' => 'decimal:4',
        'prov_aguinaldo' => 'decimal:2',
        'prov_bono14' => 'decimal:2',
        'prov_vacaciones' => 'decimal:2',
        'prov_indemnizacion' => 'decimal:2',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
