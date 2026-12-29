<?php

namespace App\Http\Requests\Operativos;

use Illuminate\Foundation\Http\FormRequest;

class ReestructurarPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fecha' => 'nullable|date',
            'motivo' => 'required|string|min:5|max:500',
            'capital_a_reestructurar' => 'nullable|numeric|min:0.01',
            'tasa_interes' => 'nullable|numeric|min:0|max:100',
            'tipo_interes' => 'nullable|in:diario,semanal,quincenal,mensual',
            'numero_cuotas' => 'nullable|integer|min:1|max:120',
            'fecha_primer_pago' => 'required|date',
            'cuotas_personalizadas' => 'nullable|array|min:1',
            'cuotas_personalizadas.*.fecha_vencimiento' => 'required_with:cuotas_personalizadas|date',
            'cuotas_personalizadas.*.capital_proyectado' => 'required_with:cuotas_personalizadas|numeric|min:0',
            'cuotas_personalizadas.*.interes_proyectado' => 'nullable|numeric|min:0',
        ];
    }
}
