<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;

class GuardarIsrParametroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'departamento_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|min:0',
            'vigente_desde' => ($isUpdate ? 'sometimes|' : 'required|') . 'date',
            'tasa_primer_tramo' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0|max:100',
            'tasa_segundo_tramo' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0|max:100',
            'deduccion_personal' => 'nullable|numeric|min:0',
            'limite_primer_tramo' => 'nullable|numeric|min:0',
            'tope_planilla_iva' => 'nullable|numeric|min:0',
            'activo' => 'nullable|boolean',
        ];
    }
}
