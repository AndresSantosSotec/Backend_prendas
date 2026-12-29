<?php

namespace App\Http\Requests\Operativos;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarEstadoTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'estado' => 'required|in:ABIERTO,EN_PROCESO,RESUELTO,CERRADO',
            'resolucion' => 'nullable|string|max:2000',
        ];
    }
}
