<?php

namespace App\Http\Requests\Nominas;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarEmpleadoRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        $id = $this->route('id');
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');

        return [
            'codigo_empleado' => [
                'nullable',
                'string', 'max:30',
                Rule::unique('nom_empleados', 'codigo_empleado')->ignore($id),
            ],
            'cliente_id' => 'nullable|integer',
            'nombres' => ($isUpdate ? 'sometimes|' : 'required|') . 'string|max:120',
            'apellidos' => ($isUpdate ? 'sometimes|' : 'required|') . 'string|max:120',
            'dpi' => 'nullable|string|max:30',
            'nit' => 'nullable|string|max:30',
            'numero_igss' => 'nullable|string|max:40',
            'genero' => 'nullable|in:MASCULINO,FEMENINO,OTRO',
            'puesto' => ($isUpdate ? 'sometimes|' : 'required|') . 'string|max:120',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
            'frecuencia_pago_id' => 'nullable|integer|exists:nom_frecuencias_pago,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'jornada' => ($isUpdate ? 'sometimes|' : 'required|') . 'in:DIURNO,MIXTO,VESPERTINO,NOCTURNO',
            'regimen_igss' => ($isUpdate ? 'sometimes|' : 'required|') . 'in:GENERAL,SOLO_EMA,EXENTO',
            'salario_base' => ($isUpdate ? 'sometimes|' : 'required|') . 'numeric|min:0',
            'bonificacion_incentivo' => 'nullable|numeric|min:0',
            'dias_vacaciones_contrato' => 'nullable|integer|min:0|max:60',
            'anticipo_modo' => 'nullable|in:HEREDA,NINGUNO,PORCENTAJE,MONTO',
            'anticipo_valor' => 'nullable|numeric|min:0',
            'banco_nombre' => 'nullable|string|max:80',
            'cuenta_bancaria' => 'nullable|string|max:60',
            'cuenta_ahorro' => 'nullable|string|max:60',
            'telefono' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:120',
            'direccion' => 'nullable|string|max:255',
            'fecha_nacimiento' => 'nullable|date',
            'fecha_ingreso' => ($isUpdate ? 'sometimes|' : 'required|') . 'date',
            'fecha_baja' => 'nullable|date',
            'motivo_baja' => 'nullable|string|max:255',
            'tiene_igss' => 'nullable|boolean',
            'tiene_irtra' => 'nullable|boolean',
            'tiene_intecap' => 'nullable|boolean',
            'tiene_aguinaldo' => 'nullable|boolean',
            'tiene_bono14' => 'nullable|boolean',
            'tiene_vacaciones' => 'nullable|boolean',
            'estado' => 'nullable|in:ACTIVO,VACACIONES,SUSPENDIDO,INACTIVO',
            'es_pep' => 'nullable|boolean',
            'es_directivo' => 'nullable|boolean',
            'activo' => 'nullable|boolean',
            'fecha_vigencia_salario' => 'nullable|date',
            'motivo_cambio_salario' => 'nullable|string|max:255',
        ];
    }
}
