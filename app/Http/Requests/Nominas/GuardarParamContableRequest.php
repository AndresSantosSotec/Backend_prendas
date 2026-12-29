<?php

namespace App\Http\Requests\Nominas;

use App\Services\Nominas\NominaContabilidadService;
use Illuminate\Foundation\Http\FormRequest;

class GuardarParamContableRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        $rules = [
            'vigente_desde' => 'required|date',
            'nombre' => 'required|string|max:120',
            'porcentaje_anticipo_global' => 'nullable|numeric|min:0|max:100',
            'tasa_indemnizacion' => 'nullable|numeric|min:0|max:100',
            'base_indemnizacion_tipo' => 'nullable|in:CON_PRESTACIONES,SOLO_SUELDO',
            'incluir_incentivo_isr' => 'nullable|boolean',
            'tasa_complemento_igss' => 'nullable|numeric|min:0|max:100',
            'tasa_igss_laboral' => 'nullable|numeric|min:0|max:100',
            'tasa_igss_patronal' => 'nullable|numeric|min:0|max:100',
            'tasa_irtra' => 'nullable|numeric|min:0|max:100',
            'tasa_intecap' => 'nullable|numeric|min:0|max:100',
            'base_minima_igss' => 'nullable|numeric|min:0',
            'activo' => 'nullable|boolean',
            'repartos' => 'nullable|array',
            'repartos.*.departamento_id' => 'required_with:repartos|integer|exists:nom_departamentos,id',
            'repartos.*.actividad' => 'nullable|string|max:120',
            'repartos.*.porcentaje' => 'required_with:repartos|numeric|min:0|max:100',
            'repartos.*.cta_gasto_override_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'repartos.*.cta_isr_override_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
        ];
        foreach (NominaContabilidadService::CAMPOS_CUENTAS as $campo) {
            $rules[$campo] = 'nullable|integer|exists:ctb_nomenclatura,id';
        }
        return $rules;
    }
}
