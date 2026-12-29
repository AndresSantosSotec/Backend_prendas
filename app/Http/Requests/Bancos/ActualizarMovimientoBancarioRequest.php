<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarMovimientoBancarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cuenta_bancaria_id' => 'sometimes|integer|exists:ctb_bancos,id',
            'cuenta_destino_id' => 'nullable|integer|exists:ctb_bancos,id|different:cuenta_bancaria_id',
            'numero_documento' => 'sometimes|string|max:60',
            'fecha' => 'sometimes|date',
            'fecha_contable' => 'nullable|date',
            'fecha_bancaria' => 'nullable|date',
            'beneficiario' => 'nullable|string|max:180',
            'destino' => 'nullable|string|max:255',
            'proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'concepto' => 'sometimes|string|max:255',
            'negociable' => 'nullable|boolean',
            'monto' => 'sometimes|numeric|min:0.01',
            'origen_fondos' => 'nullable|in:CAJA,BOVEDA,OTRO',
            'boveda_id' => 'nullable|integer|exists:bovedas,id',
            'fuente_fondo_id' => 'nullable|integer|exists:ctb_fuentes_fondos,id',
            'tipo_asignacion' => 'nullable|in:byUser,byAgency',
            'usuario_asignado_id' => 'nullable|integer|exists:users,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'cuenta_contrapartida_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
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
            'cuenta_destino_id.different' => 'La cuenta destino debe ser diferente a la cuenta origen.',
            'monto.min' => 'El monto debe ser mayor a 0.00.',
        ];
    }
}
