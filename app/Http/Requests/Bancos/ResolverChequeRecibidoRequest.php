<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class ResolverChequeRecibidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'estado' => 'required|in:ACREDITADO,RECHAZADO',
            'fecha_resolucion' => 'nullable|date',
            'motivo_rechazo' => 'required_if:estado,RECHAZADO|nullable|string|max:255',
            'observacion' => 'nullable|string|max:255',
            'cuenta_contrapartida_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
        ];
    }

    public function messages(): array
    {
        return [
            'motivo_rechazo.required_if' => 'Debe indicar el motivo del rechazo del cheque.',
        ];
    }
}
