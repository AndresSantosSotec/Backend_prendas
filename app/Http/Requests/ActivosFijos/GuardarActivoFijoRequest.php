<?php

namespace App\Http\Requests\ActivosFijos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarActivoFijoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'af_categoria_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|exists:af_categorias,id',
            'nombre' => ($isUpdate ? 'sometimes|' : 'required|') . 'string|max:180',
            'descripcion' => 'nullable|string|max:255',
            'marca' => 'nullable|string|max:80',
            'modelo' => 'nullable|string|max:80',
            'serie' => 'nullable|string|max:100',
            'ubicacion' => 'nullable|string|max:140',
            'responsable_nombre' => 'nullable|string|max:160',
            'responsable_user_id' => 'nullable|integer|exists:users,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'fecha_adquisicion' => ($isUpdate ? 'sometimes|' : 'required|') . 'date',
            'costo_adquisicion' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0.01',
            'valor_residual' => 'nullable|numeric|min:0',
            'bandeja_pendiente_id' => 'nullable|integer|exists:af_bandeja_pendientes,id',
            'foto' => 'nullable|image|max:4096',
        ];
    }
}
