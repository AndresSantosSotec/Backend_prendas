<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;

class GuardarIncidenciaRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'empleado_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|exists:nom_empleados,id',
            'anio' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|min:2020|max:2100',
            'mes' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|min:1|max:12',
            'tipo' => ($isUpdate ? 'sometimes|' : 'required|') . 'in:SUSPENSION_IGSS,MATERNIDAD,FALTA,FALTA_INJUSTIFICADA,PERMISO_SIN_GOCE,PERMISO_CON_GOCE,INCAPACIDAD,HORAS_EXTRA,VACACIONES,BONO_VARIABLE',
            'fecha' => 'nullable|date',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'dias' => 'nullable|numeric|min:0',
            'con_goce' => 'nullable|boolean',
            'cantidad' => 'nullable|numeric|min:0',
            'monto' => 'nullable|numeric|min:0',
            'observaciones' => 'nullable|string|max:255',
            'estado' => $isUpdate ? 'sometimes|in:ACTIVA,APLICADA,ANULADA' : 'nullable|in:ACTIVA,APLICADA,ANULADA',
        ];
    }
}
