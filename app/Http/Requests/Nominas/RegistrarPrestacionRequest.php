<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarPrestacionRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'periodo_id' => 'nullable|integer|exists:nom_periodos,id',
            'tipo' => 'required|in:AGUINALDO,BONO14,VACACIONES,FINIQUITO',
            'fecha_pago' => 'required|date',
            'modalidad' => 'nullable|in:100,50_50',
            'dias_calculados' => 'nullable|integer|min:0',
            'salario_promedio' => 'nullable|numeric|min:0',
            'proyectar_al_30_nov' => 'nullable|boolean',
            'dias_proyectados' => 'nullable|integer|min:0',
            'dias_aguinaldo' => 'nullable|integer|min:0',
            'dias_bono14' => 'nullable|integer|min:0',
            'dias_vacaciones' => 'nullable|integer|min:0',
            'despido_injustificado' => 'nullable|boolean',
            'incluir_preaviso' => 'nullable|boolean',
            'observaciones' => 'nullable|string|max:255',
        ];
    }
}
