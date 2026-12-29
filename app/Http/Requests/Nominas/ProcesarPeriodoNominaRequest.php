<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;

class ProcesarPeriodoNominaRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'tipo' => 'required|in:ANTICIPO,MENSUAL',
            'base_minima_igss' => 'nullable|numeric|min:0',
            'firmantes' => 'nullable|array',
        ];
    }
}
