<?php

namespace App\Http\Requests\Nominas;

use App\Services\Nominas\NominaParametrizacionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarRepartoContableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'departamento_id' => 'required|integer|exists:nom_departamentos,id',
            'concepto' => ['required', 'string', Rule::in(NominaParametrizacionService::CONCEPTOS_REPARTO)],
            'vigente_desde' => 'required|date',
            'vigente_hasta' => 'nullable|date|after_or_equal:vigente_desde',
            'permitir_parcial' => 'nullable|boolean',
            'lineas' => 'required|array|min:1',
            'lineas.*.actividad_costo_id' => 'required|integer|exists:nom_actividades_costo,id',
            'lineas.*.cuenta_contable_id' => 'required|integer|exists:ctb_nomenclatura,id',
            'lineas.*.porcentaje' => 'required|numeric|gt:0|max:100',
        ];
    }
}
