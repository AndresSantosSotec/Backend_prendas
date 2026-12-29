<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarBancoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'nombre' => [
                'required',
                'string',
                'max:100',
                Rule::unique('tb_bancos', 'nombre')->ignore($id),
            ],
            'abreviatura' => 'nullable|string|max:10',
            'codigo_local' => 'nullable|string|max:10',
            'codigo_swift' => 'nullable|string|max:20',
            'activo' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre del banco es obligatorio.',
            'nombre.unique' => 'Ya existe un banco registrado con ese nombre.',
        ];
    }
}
