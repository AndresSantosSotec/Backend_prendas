<?php

namespace App\Http\Requests\Compras;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarCompraOperativaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'proveedor_id' => 'required|integer|exists:proveedores,id',
            'serie' => 'nullable|string|max:30',
            'numero_factura' => 'required|string|max:60',
            'uuid_dte' => 'nullable|string|max:80',
            'fecha_factura' => 'required|date',
            'fecha_vencimiento' => 'nullable|date',
            'condicion_pago' => 'required|in:CONTADO,CREDITO',
            'clasificacion' => 'required|in:BIEN,SERVICIO,MIXTO',
            'forma_pago' => 'nullable|in:efectivo,caja,banco,transferencia,cheque,otro',
            'cuenta_bancaria_id' => 'nullable|integer|exists:ctb_bancos,id',
            'exento' => 'nullable|numeric|min:0',
            'xml_raw' => 'nullable|string',
            'detalles' => 'required|array|min:1',
            'detalles.*.descripcion' => 'required|string|max:220',
            'detalles.*.tipo' => 'required|in:BIEN,SERVICIO',
            'detalles.*.cantidad' => 'required|numeric|min:0.01',
            'detalles.*.precio_unitario' => 'required|numeric|min:0.01',
            'detalles.*.cuenta_contable_id' => 'nullable|integer|exists:ctb_nomenclatura,id',
            'detalles.*.es_depreciable' => 'nullable|boolean',
            'detalles.*.af_categoria_id' => 'nullable|integer',
        ];
    }

    public function messages(): array
    {
        return [
            'proveedor_id.required' => 'Debe seleccionar un proveedor.',
            'numero_factura.required' => 'El número de factura es obligatorio.',
            'detalles.required' => 'Debe agregar al menos una línea de detalle.',
            'detalles.min' => 'Debe agregar al menos una línea de detalle.',
        ];
    }
}
