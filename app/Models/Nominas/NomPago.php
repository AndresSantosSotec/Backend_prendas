<?php

namespace App\Models\Nominas;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class NomPago extends Model
{
    use SoftDeletes;

    protected $table = 'nom_pagos';

    protected $fillable = [
        'correlativo', 'periodo_id', 'empleado_id', 'departamento_id', 'sucursal_id',
        'tipo_pago', 'anio', 'mes', 'fecha_pago', 'fecha_inicio', 'fecha_fin',
        'dias_laborados', 'salario_ordinario', 'horas_extra_monto', 'bonificacion_incentivo',
        'comisiones', 'otros_ingresos', 'total_devengado',
        'igss_laboral', 'isr_retenido', 'embargos_judiciales', 'anticipo_descontado',
        'prestamos_descontados', 'otros_descuentos', 'total_deducciones', 'salario_neto',
        'igss_patronal', 'irtra', 'intecap', 'complemento_igss',
        'estado', 'poliza_id', 'override_manual', 'motivo_override',
        'detalle_calculo', 'observaciones', 'usuario_id',
        'aplicado_por', 'aplicado_en', 'anulado_por', 'anulado_en', 'motivo_anulacion',
    ];

    protected $casts = [
        'fecha_pago' => 'date:Y-m-d',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'dias_laborados' => 'decimal:2',
        'salario_ordinario' => 'decimal:2',
        'horas_extra_monto' => 'decimal:2',
        'bonificacion_incentivo' => 'decimal:2',
        'comisiones' => 'decimal:2',
        'otros_ingresos' => 'decimal:2',
        'total_devengado' => 'decimal:2',
        'igss_laboral' => 'decimal:2',
        'isr_retenido' => 'decimal:2',
        'embargos_judiciales' => 'decimal:2',
        'anticipo_descontado' => 'decimal:2',
        'prestamos_descontados' => 'decimal:2',
        'otros_descuentos' => 'decimal:2',
        'total_deducciones' => 'decimal:2',
        'salario_neto' => 'decimal:2',
        'igss_patronal' => 'decimal:2',
        'irtra' => 'decimal:2',
        'intecap' => 'decimal:2',
        'complemento_igss' => 'decimal:2',
        'override_manual' => 'boolean',
        'aplicado_en' => 'datetime',
        'anulado_en' => 'datetime',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NomPeriodo::class, 'periodo_id');
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function poliza(): BelongsTo
    {
        return $this->belongsTo(NomPoliza::class, 'poliza_id');
    }

    public function descuentos(): HasMany
    {
        return $this->hasMany(NomPagoDescuento::class, 'pago_id');
    }
}
