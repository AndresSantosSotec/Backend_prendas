<?php

namespace App\Http\Requests\Operativos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'sucursal_id' => 'nullable|integer',
            'asignado_a' => 'nullable|integer',
            'categoria' => 'nullable|string|max:60',
            'prioridad' => 'required|in:BAJA,MEDIA,ALTA,URGENTE',
            'asunto' => 'required|string|max:180',
            'descripcion' => 'required|string|min:5',
        ];
    }
}
