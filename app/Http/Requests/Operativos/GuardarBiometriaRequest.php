<?php

namespace App\Http\Requests\Operativos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarBiometriaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cliente_id' => 'required|integer|exists:clientes,id',
            'credito_prendario_id' => 'nullable|integer',
            'dedo' => 'nullable|string|max:40',
            'contexto' => 'nullable|string|max:50',
            'template' => 'required|string|min:8|max:10000',
            'dispositivo' => 'nullable|string|max:100',
        ];
    }
}
