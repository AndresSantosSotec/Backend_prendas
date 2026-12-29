<?php

namespace App\Http\Requests\Contabilidad;

use Illuminate\Foundation\Http\FormRequest;

class GenerarPartidaPlantillaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'monto' => 'required|numeric|min:0.01',
            'fecha_contabilizacion' => 'required|date',
            'glosa' => 'nullable|string|max:500',
            'numero_documento' => 'nullable|string|max:50',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'centro_costo_sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'fuente_fondo_id' => 'nullable|integer|exists:ctb_fuentes_fondos,id',
        ];
    }
}
