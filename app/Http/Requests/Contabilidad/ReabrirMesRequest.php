<?php

namespace App\Http\Requests\Contabilidad;

use Illuminate\Foundation\Http\FormRequest;

class ReabrirMesRequest extends FormRequest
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
            'motivo' => 'required|string|min:5|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'motivo.required' => 'Debe indicar un motivo para reabrir un período contable cerrado.',
            'motivo.min' => 'El motivo de reapertura debe tener al menos 5 caracteres.',
        ];
    }
}
