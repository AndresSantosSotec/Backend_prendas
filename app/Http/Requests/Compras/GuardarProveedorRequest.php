<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class GuardarProveedorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nit' => 'required|string|max:30',
            'razon_social' => 'required|string|max:180',
            'nombre_comercial' => 'nullable|string|max:180',
            'regimen_fiscal' => 'nullable|string|max:80',
            'telefono' => 'nullable|string|max:40',
            'direccion' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:120',
            'activo' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'nit.required' => 'El NIT del proveedor es obligatorio.',
            'razon_social.required' => 'La razón social del proveedor es obligatoria.',
        ];
    }
}
