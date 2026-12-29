<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarChequeRecibidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'cuenta_contrapartida_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'numero_cheque' => 'required|string|max:60',
            'banco_emisor' => 'required|string|max:120',
            'librador' => 'nullable|string|max:180',
            'fecha_recepcion' => 'required|date',
            'fecha_deposito' => 'nullable|date',
            'observacion' => 'nullable|string|max:255',
            'registrar_poliza_deposito' => 'nullable|boolean',
            'monto' => 'required|numeric|min:0.01',
        ];
    }
}
