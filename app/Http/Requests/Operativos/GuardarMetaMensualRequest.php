<?php

namespace App\Http\Requests\Operativos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarMetaMensualRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'meta_colocacion' => 'required|numeric|min:0',
            'meta_refrendos' => 'nullable|numeric|min:0',
            'meta_recuperacion' => 'nullable|numeric|min:0',
            'meta_ventas' => 'nullable|numeric|min:0',
            'notas' => 'nullable|string|max:500',
        ];
    }
}
