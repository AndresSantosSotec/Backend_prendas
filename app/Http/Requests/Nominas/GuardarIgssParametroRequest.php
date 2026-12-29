<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;

class GuardarIgssParametroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'vigente_desde' => ($isUpdate ? 'sometimes|' : 'required|') . 'date',
            'regimen' => ($isUpdate ? 'sometimes|' : 'required|') . 'in:GENERAL,SOLO_EMA',
            'tasa_laboral' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0|max:100',
            'tasa_patronal' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0|max:100',
            'tasa_intecap' => 'nullable|numeric|min:0|max:100',
            'tasa_irtra' => 'nullable|numeric|min:0|max:100',
            'tasa_complemento' => 'nullable|numeric|min:0|max:100',
            'base_minima' => 'nullable|numeric|min:0',
            'activo' => 'nullable|boolean',
        ];
    }
}
