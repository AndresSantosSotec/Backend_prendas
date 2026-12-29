<?php

namespace App\Http\Requests\ActivosFijos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarCategoriaAfRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nombre' => 'required|string|max:120',
            'prefijo' => 'required|string|max:20',
            'porcentaje_depreciacion_anual' => 'required|numeric|min:0|max:100',
            'cuenta_activo_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'cuenta_gasto_dep_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'cuenta_dep_acumulada_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'activo' => 'nullable|boolean',
        ];
    }
}
