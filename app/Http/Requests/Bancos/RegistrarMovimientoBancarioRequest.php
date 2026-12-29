<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarMovimientoBancarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'tipo' => 'required|in:CHEQUE,DEPOSITO,NOTA_CREDITO,NOTA_DEBITO,TRANSFERENCIA_SALIDA',
            'numero_documento' => 'required|string|max:60',
            'fecha' => 'required|date',
            'fecha_contable' => 'nullable|date',
            'fecha_bancaria' => 'nullable|date',
            'beneficiario' => 'nullable|string|max:180',
            'destino' => 'nullable|string|max:255',
            'proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'concepto' => 'required|string|max:255',
            'negociable' => 'nullable|boolean',
            'monto' => 'required|numeric|min:0.01',
            'cuenta_destino_id' => 'required_if:tipo,TRANSFERENCIA_SALIDA|nullable|integer|exists:ctb_bancos,id|different:cuenta_bancaria_id',
            'origen_fondos' => 'nullable|in:CAJA,BOVEDA,OTRO',
            'boveda_id' => 'nullable|integer|exists:bovedas,id',
            'fuente_fondo_id' => 'nullable|integer|exists:ctb_fuentes_fondos,id',
            'tipo_asignacion' => 'nullable|in:byUser,byAgency',
            'usuario_asignado_id' => 'nullable|integer|exists:users,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'cuenta_contrapartida_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'idempotency_key' => 'nullable|string|max:100',
            'detalles' => 'nullable|array',
            'detalles.*.cuenta_contable_id' => 'required_with:detalles|integer|exists:ctb_nomenclatura,id',
            'detalles.*.fuente_fondo_id' => 'nullable|integer|exists:ctb_fuentes_fondos,id',
            'detalles.*.descripcion' => 'nullable|string|max:200',
            'detalles.*.debe' => 'required_with:detalles|numeric|min:0',
            'detalles.*.haber' => 'nullable|numeric|min:0',
            'detalles.*.es_depreciable' => 'nullable|boolean',
            'detalles.*.af_categoria_id' => 'nullable|integer',
            'adicionales' => 'nullable|array',
            'adicionales.*.catalogo_id' => 'required_with:adicionales|integer|exists:banco_catalogo_cheques,id',
            'adicionales.*.valor' => 'nullable|string|max:50',
        ];
    }

    public function messages(): array
    {
        return [
            'cuenta_destino_id.required_if' => 'Debe seleccionar la cuenta bancaria destino para la transferencia.',
            'cuenta_destino_id.different' => 'La cuenta destino debe ser diferente a la cuenta origen.',
            'monto.min' => 'El monto debe ser mayor a 0.00.',
        ];
    }
}
