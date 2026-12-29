<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPlanillaIva extends Model
{
    protected $table = 'nom_planilla_iva';
    protected $fillable = [
        'empleado_id', 'anio', 'credito_iva_anual', 'tope_aplicado',
        'encolar_ajuste_isr', 'ajuste_aplicado_en', 'observaciones', 'usuario_id',
    ];
    protected $casts = [
        'credito_iva_anual' => 'decimal:2',
        'tope_aplicado' => 'decimal:2',
        'encolar_ajuste_isr' => 'boolean',
        'ajuste_aplicado_en' => 'datetime',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
