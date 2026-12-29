<?php

namespace App\Http\Requests\ActivosFijos;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarMovimientoAfRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tipo' => 'required|in:traslado_sucursal,cambio_responsable,mantenimiento,retorno_mantenimiento,mejora,baja',
            'fecha' => 'required|date',
            'valor_nuevo' => 'nullable|string|max:180',
            'sucursal_destino_id' => 'nullable|integer|exists:sucursales,id',
            'monto' => 'nullable|numeric|min:0',
            'observaciones' => 'nullable|string|max:255',
        ];
    }
}
