<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class EmitirNotaCreditoFelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'venta_id' => 'required|integer|exists:ventas,id',
            'monto' => 'required|numeric|min:0.01',
            'motivo' => 'required|string|min:5|max:255',
            'fecha_emision' => 'nullable|date',
            'certificar_ahora' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'venta_id.required' => 'Debe seleccionar la venta/factura origen.',
            'motivo.min' => 'El motivo de la nota de crédito debe tener al menos 5 caracteres.',
        ];
    }
}
