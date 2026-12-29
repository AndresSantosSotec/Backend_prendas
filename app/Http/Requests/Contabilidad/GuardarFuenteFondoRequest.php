<?php

namespace App\Http\Requests\Contabilidad;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarFuenteFondoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'codigo' => [
                $id ? 'sometimes' : 'required',
                'string',
                'max:30',
                Rule::unique('ctb_fuentes_fondos', 'codigo')->ignore($id),
            ],
            'nombre' => ($id ? 'sometimes|' : '') . 'required|string|max:120',
            'tipo' => ($id ? 'sometimes|' : '') . 'required|in:PROPIO,BANCARIO,INVERSIONISTA,OTRO',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ];
    }
}
