<?php

namespace App\Http\Requests\Contabilidad;

use Illuminate\Foundation\Http\FormRequest;

class GuardarPlantillaPolizaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nombre' => 'required|string|max:140',
            'descripcion' => 'nullable|string|max:255',
            'tipo_poliza_id' => 'nullable|integer|exists:ctb_tipo_poliza,id',
            'fuente_fondo_id' => 'nullable|integer|exists:ctb_fuentes_fondos,id',
            'activo' => 'nullable|boolean',
            'detalles' => 'required|array|min:2',
            'detalles.*.cuenta_contable_id' => 'required|integer|exists:ctb_nomenclatura,id',
            'detalles.*.naturaleza' => 'required|in:DEBE,HABER',
            'detalles.*.porcentaje' => 'required|numeric|min:0.01|max:100',
            'detalles.*.concepto_linea' => 'nullable|string|max:200',
        ];
    }

    public function messages(): array
    {
        return [
            'detalles.min' => 'Una plantilla semiautomática debe contener al menos 2 líneas (DEBE y HABER).',
        ];
    }
}
