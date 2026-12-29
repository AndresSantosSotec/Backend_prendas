<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarRetencionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tipo' => 'required|in:ISR,IVA',
            'sentido' => 'required|in:SOPORTADA,PRACTICADA',
            'proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'compra_operativa_id' => 'nullable|integer|exists:compras_operativas,id',
            'numero_constancia' => 'required|string|max:80',
            'fecha' => 'required|date',
            'base' => 'required|numeric|min:0.01',
            'porcentaje' => 'required|numeric|min:0.01|max:100',
            'observaciones' => 'nullable|string|max:255',
        ];
    }
}
