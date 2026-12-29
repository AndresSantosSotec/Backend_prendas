<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class AbonarCxPRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fecha' => 'required|date',
            'forma_pago' => 'required|in:banco,transferencia,cheque,caja,efectivo,otro',
            'cuenta_bancaria_id' => 'required_if:forma_pago,banco,transferencia,cheque|nullable|integer|exists:ctb_bancos,id',
            'referencia' => 'nullable|string|max:80',
            'monto' => 'required|numeric|min:0.01',
            'idempotency_key' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'cuenta_bancaria_id.required_if' => 'Debe seleccionar la cuenta bancaria para pagos por banco, transferencia o cheque.',
            'monto.min' => 'El monto del abono debe ser mayor a Q 0.00.',
        ];
    }
}
