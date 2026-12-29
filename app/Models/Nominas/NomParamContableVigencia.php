<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NomParamContableVigencia extends Model
{
    protected $table = 'nom_param_contable_vigencias';

    protected $fillable = [
        'vigente_desde', 'nombre',
        'porcentaje_anticipo_global', 'tasa_indemnizacion', 'base_indemnizacion_tipo',
        'incluir_incentivo_isr', 'tasa_complemento_igss',
        'tasa_igss_laboral', 'tasa_igss_patronal', 'tasa_irtra', 'tasa_intecap', 'base_minima_igss',
        'cta_anticipo_id', 'cta_deposito_anticipo_id', 'cta_sueldos_pagar_id', 'cta_banco_caja_id',
        'cta_gasto_sueldos_id', 'cta_gasto_bonificacion_id', 'cta_gasto_horas_extra_id', 'cta_gasto_comisiones_id',
        'cta_gasto_cuota_patronal_id', 'cta_gasto_aguinaldo_id', 'cta_gasto_bono14_id',
        'cta_gasto_vacaciones_id', 'cta_gasto_indemnizacion_id', 'cta_gasto_complemento_igss_id',
        'cta_pasivo_igss_id', 'cta_pasivo_isr_id', 'cta_pasivo_descuentos_id', 'cta_pasivo_judiciales_id',
        'cta_prov_aguinaldo_id', 'cta_prov_bono14_id', 'cta_prov_vacaciones_id', 'cta_prov_indemnizacion_id',
        'activo', 'usuario_id',
    ];

    protected $casts = [
        'vigente_desde' => 'date:Y-m-d',
        'porcentaje_anticipo_global' => 'decimal:2',
        'tasa_indemnizacion' => 'decimal:4',
        'incluir_incentivo_isr' => 'boolean',
        'tasa_complemento_igss' => 'decimal:2',
        'tasa_igss_laboral' => 'decimal:2',
        'tasa_igss_patronal' => 'decimal:2',
        'tasa_irtra' => 'decimal:2',
        'tasa_intecap' => 'decimal:2',
        'base_minima_igss' => 'decimal:2',
        'activo' => 'boolean',
    ];

    public function repartos(): HasMany
    {
        return $this->hasMany(NomParamRepartoDepto::class, 'vigencia_id');
    }
}
