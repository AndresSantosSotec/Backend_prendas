<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarCatalogoChequeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id') ? (int) $this->route('id') : null;
        $uniqueNombre = Rule::unique('banco_catalogo_cheques', 'nombre');
        if ($id) {
            $uniqueNombre->ignore($id);
        }

        return [
            'nombre' => ['required', 'string', 'max:50', $uniqueNombre],
            'activo' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre del campo adicional es obligatorio.',
            'nombre.max' => 'El nombre no puede superar 50 caracteres.',
            'nombre.unique' => 'Ya existe un campo en el catálogo de cheques con ese nombre.',
        ];
    }
}
