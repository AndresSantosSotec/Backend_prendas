<?php

namespace App\Http\Requests\ActivosFijos;

use Illuminate\Foundation\Http\FormRequest;

class EjecutarDepreciacionRequest extends FormRequest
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
            'bloque' => 'nullable|in:mensual,trimestral,semestral,anual',
            'solo_vista_previa' => 'nullable|boolean',
        ];
    }
}
