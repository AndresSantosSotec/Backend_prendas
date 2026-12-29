<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarSaldoBancoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'cuenta_bancaria_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|exists:ctb_bancos,id',
            'anio' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|min:2000|max:2100',
            'mes' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|min:1|max:12',
            'saldo_inicial' => 'required|numeric',
        ];
    }

    public function messages(): array
    {
        return [
            'cuenta_bancaria_id.required' => 'Debe seleccionar una cuenta bancaria.',
            'cuenta_bancaria_id.exists' => 'La cuenta bancaria seleccionada no existe.',
            'anio.required' => 'El año es obligatorio.',
            'mes.required' => 'El mes es obligatorio.',
            'mes.between' => 'El mes debe estar entre 1 y 12.',
            'saldo_inicial.required' => 'El saldo inicial es obligatorio.',
            'saldo_inicial.numeric' => 'El saldo inicial debe ser un valor numérico.',
        ];
    }
}
