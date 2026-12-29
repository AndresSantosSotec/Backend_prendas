<?php

namespace App\Http\Requests\Bancos;

use App\Models\Contabilidad\CtbBanco;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarCuentaBancariaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('tipo_cuenta') === 'monetaria') {
            $this->merge(['tipo_cuenta' => 'monetario']);
        }
        if (!$this->filled('banco_id') && $this->filled('tb_banco_id')) {
            $this->merge(['banco_id' => $this->input('tb_banco_id')]);
        }
        if ($this->filled('fecha_apertura')) {
            try {
                $this->merge([
                    'fecha_apertura' => \Carbon\Carbon::parse($this->input('fecha_apertura'))->toDateString(),
                ]);
            } catch (\Throwable $e) {
                // El validador reportará la fecha inválida.
            }
        } elseif ($this->exists('fecha_apertura') && $this->input('fecha_apertura') === '') {
            $this->merge(['fecha_apertura' => null]);
        }
    }

    public function rules(): array
    {
        $isUpdate = $this->isMethod('PUT') || $this->isMethod('PATCH');
        $id = $this->route('id') ? (int) $this->route('id') : null;
        $bancoId = $this->input('banco_id') ?: $this->input('tb_banco_id');
        if (!$bancoId && $id) {
            $bancoId = CtbBanco::where('id', $id)->value('banco_id');
        }

        $uniqueNumeroCuenta = Rule::unique('ctb_bancos', 'numero_cuenta')
            ->where(function ($query) use ($bancoId) {
                if ($bancoId) {
                    $query->where('banco_id', (int) $bancoId);
                }
                return $query->whereNull('deleted_at');
            });

        if ($id) {
            $uniqueNumeroCuenta->ignore($id);
        }

        return [
            'banco_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|exists:tb_bancos,id',
            'tb_banco_id' => 'nullable|integer|exists:tb_bancos,id',
            'cuenta_contable_id' => ($isUpdate ? 'sometimes|' : 'required|') . 'integer|exists:ctb_nomenclatura,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'moneda_id' => 'nullable|integer|exists:monedas,id',
            'numero_cuenta' => [
                $isUpdate ? 'sometimes' : 'required',
                'string',
                'max:50',
                $uniqueNumeroCuenta,
            ],
            'tipo_cuenta' => ($isUpdate ? 'sometimes|' : 'required|') . 'in:corriente,ahorro,monetario',
            'saldo_inicial' => 'nullable|numeric',
            'correlativo_cheque_actual' => 'nullable|integer|min:1',
            'fecha_apertura' => 'nullable|date',
            'estado' => 'nullable|in:activa,inactiva,cerrada',
            'permite_sobregiros' => 'nullable|boolean',
            'limite_sobregiro' => 'nullable|numeric|min:0',
            'observaciones' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'banco_id.required' => 'Debe seleccionar una institución bancaria del catálogo.',
            'banco_id.exists' => 'El banco seleccionado no existe.',
            'cuenta_contable_id.required' => 'Debe vincular una cuenta contable de detalle.',
            'numero_cuenta.required' => 'El número de cuenta bancaria es obligatorio.',
            'numero_cuenta.unique' => 'Ya existe una cuenta con ese número en la institución bancaria seleccionada.',
            'tipo_cuenta.in' => 'El tipo de cuenta debe ser corriente, ahorro o monetario.',
        ];
    }
}
