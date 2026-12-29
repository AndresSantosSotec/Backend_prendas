<?php

namespace App\Http\Requests\Bancos;

use Illuminate\Foundation\Http\FormRequest;

class GuardarConciliacionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            // Modo mensual retrocompatible
            'anio' => 'required_without_all:fecha_inicio,fecha_fin|nullable|integer|min:2020|max:2100',
            'mes' => 'required_without_all:fecha_inicio,fecha_fin|nullable|integer|min:1|max:12',
            'movimientos_conciliados' => 'nullable|array',
            'movimientos_conciliados.*' => 'integer',
            // Modo rango Fase 4 (Microsystem Plus)
            'fecha_inicio' => 'required_without_all:anio,mes|nullable|date',
            'fecha_fin' => 'required_without_all:anio,mes|nullable|date|after_or_equal:fecha_inicio',
            'conciliacion_id' => 'nullable|integer|exists:banco_conciliaciones,id',
            'estado' => 'nullable|in:BORRADOR,CERRADA,CONCILIADA',
            'diarios_en_transito' => 'nullable|array',
            'diarios_en_transito.*' => 'integer',
            'detalles' => 'nullable|array',
            'detalles.*.diario_id' => 'required_with:detalles|integer',
            'detalles.*.banco_movimiento_id' => 'nullable|integer',
            'detalles.*.en_transito' => 'required_with:detalles|boolean',
            // Comunes
            'saldo_banco' => 'required|numeric',
            'ajustes' => 'nullable|numeric',
            'observaciones' => 'nullable|string|max:1000',
        ];
    }
}
