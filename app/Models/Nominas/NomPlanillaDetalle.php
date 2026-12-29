<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPlanillaDetalle extends Model
{
    protected $table = 'nom_planilla_detalles';

    protected $fillable = [
        'periodo_id', 'empleado_id', 'dias_laborados', 'dias_suspension',
        'salario_ordinario', 'horas_extra_monto', 'bonificacion_incentivo', 'otros_ingresos',
        'total_devengado', 'igss_laboral', 'isr_mensual', 'base_isr_variable', 'credito_iva',
        'anticipo_descontado', 'prestamo_descontado', 'otros_descuentos', 'total_deducciones',
        'salario_neto', 'igss_patronal', 'irtra', 'intecap', 'complemento_igss', 'es_anticipo',
    ];

    protected $casts = [
        'salario_ordinario' => 'decimal:2',
        'horas_extra_monto' => 'decimal:2',
        'bonificacion_incentivo' => 'decimal:2',
        'otros_ingresos' => 'decimal:2',
        'total_devengado' => 'decimal:2',
        'igss_laboral' => 'decimal:2',
        'isr_mensual' => 'decimal:2',
        'base_isr_variable' => 'decimal:2',
        'credito_iva' => 'decimal:2',
        'anticipo_descontado' => 'decimal:2',
        'prestamo_descontado' => 'decimal:2',
        'otros_descuentos' => 'decimal:2',
        'total_deducciones' => 'decimal:2',
        'salario_neto' => 'decimal:2',
        'igss_patronal' => 'decimal:2',
        'irtra' => 'decimal:2',
        'intecap' => 'decimal:2',
        'complemento_igss' => 'decimal:2',
        'es_anticipo' => 'boolean',
    ];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NomPeriodo::class, 'periodo_id');
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
