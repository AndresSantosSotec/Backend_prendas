<?php

namespace App\Services\Bancos;

use App\Models\Bancos\ChequePlantilla;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ChequePlantillaService
{
    public function listar()
    {
        return ChequePlantilla::with([
            'banco:id,nombre',
            'cuentaBancaria:id,nombre_banco,numero_cuenta',
        ])
            ->orderByDesc('cuenta_bancaria_id')
            ->orderByDesc('banco_id')
            ->orderByDesc('sucursal_id')
            ->orderBy('nombre')
            ->get();
    }

    /**
     * Resolución jerárquica: cuenta → banco → sucursal → default general.
     */
    public function resolverParaCheque(
        ?int $cuentaBancariaId,
        ?int $bancoId,
        ?int $sucursalId,
        ?string $modoPreferido = null
    ): ?ChequePlantilla {
        if (!Schema::hasTable('cheque_plantillas')) {
            return null;
        }

        $base = fn () => ChequePlantilla::query()
            ->where('activo', true)
            ->when($modoPreferido, fn ($q) => $q->where('modo', strtoupper($modoPreferido)));

        if ($cuentaBancariaId) {
            $match = $base()->where('cuenta_bancaria_id', $cuentaBancariaId)->first();
            if ($match) {
                return $match;
            }
        }

        if ($bancoId) {
            $match = $base()
                ->where('banco_id', $bancoId)
                ->whereNull('cuenta_bancaria_id')
                ->first();
            if ($match) {
                return $match;
            }
        }

        if ($sucursalId) {
            $match = $base()
                ->where('sucursal_id', $sucursalId)
                ->whereNull('banco_id')
                ->whereNull('cuenta_bancaria_id')
                ->first();
            if ($match) {
                return $match;
            }
        }

        return $base()
            ->whereNull('sucursal_id')
            ->whereNull('banco_id')
            ->whereNull('cuenta_bancaria_id')
            ->orderBy('id')
            ->first();
    }

    public function guardar(array $data): ChequePlantilla
    {
        $modo = strtoupper((string) ($data['modo'] ?? 'COORDENADAS'));
        if (!in_array($modo, ['COORDENADAS', 'HTML_CUSTOM'], true)) {
            throw new InvalidArgumentException('Modo inválido. Use COORDENADAS o HTML_CUSTOM.');
        }

        $orgCode = '01';
        if (Schema::hasTable('configuraciones_sistema')) {
            $orgCode = (string) (DB::table('configuraciones_sistema')->where('clave', 'organizacion_code')->value('valor') ?: '01');
        }

        $configMm = $modo === 'COORDENADAS'
            ? (!empty($data['config_mm']) && is_array($data['config_mm']) ? $data['config_mm'] : $this->configMmDefault())
            : null;

        return ChequePlantilla::create([
            'organizacion_code' => $orgCode,
            'sucursal_id' => !empty($data['sucursal_id']) ? (int) $data['sucursal_id'] : null,
            'banco_id' => !empty($data['banco_id']) ? (int) $data['banco_id'] : null,
            'cuenta_bancaria_id' => !empty($data['cuenta_bancaria_id']) ? (int) $data['cuenta_bancaria_id'] : null,
            'nombre' => trim((string) $data['nombre']),
            'modo' => $modo,
            'config_mm' => $configMm,
            'html_template' => $modo === 'HTML_CUSTOM' ? ($data['html_template'] ?? null) : null,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ]);
    }

    public function actualizar(int $id, array $data): ChequePlantilla
    {
        $plantilla = ChequePlantilla::findOrFail($id);

        if (isset($data['modo'])) {
            $modo = strtoupper((string) $data['modo']);
            if (!in_array($modo, ['COORDENADAS', 'HTML_CUSTOM'], true)) {
                throw new InvalidArgumentException('Modo inválido. Use COORDENADAS o HTML_CUSTOM.');
            }
            $plantilla->modo = $modo;
        }

        foreach (['nombre', 'sucursal_id', 'banco_id', 'cuenta_bancaria_id', 'html_template', 'activo'] as $campo) {
            if (array_key_exists($campo, $data)) {
                $plantilla->{$campo} = $data[$campo] === '' ? null : $data[$campo];
            }
        }

        if (array_key_exists('config_mm', $data)) {
            $plantilla->config_mm = $data['config_mm'] ?: $this->configMmDefault();
        } elseif ($plantilla->modo === 'COORDENADAS' && empty($plantilla->config_mm)) {
            $plantilla->config_mm = $this->configMmDefault();
        }

        $plantilla->save();
        return $plantilla->fresh(['banco:id,nombre', 'cuentaBancaria:id,nombre_banco,numero_cuenta']);
    }

    public function eliminar(int $id): void
    {
        $plantilla = ChequePlantilla::findOrFail($id);
        $activasRestantes = ChequePlantilla::where('activo', true)->where('id', '!=', $id)->count();
        if ($plantilla->activo && $activasRestantes === 0) {
            throw new InvalidArgumentException('No puedes eliminar la única plantilla activa de cheques.');
        }

        $plantilla->delete();
    }

    public function renderHtmlCustom(ChequePlantilla $plantilla, array $vars): string
    {
        $html = (string) ($plantilla->html_template ?? '');
        foreach ($vars as $clave => $valor) {
            $html = str_replace('{{' . $clave . '}}', e((string) $valor), $html);
            $html = str_replace('{{ ' . $clave . ' }}', e((string) $valor), $html);
        }
        return $html;
    }

    public function configMmDefault(): array
    {
        return [
            'calibrable' => true,
            'ancho_mm' => 215.9,
            'alto_mm' => 279.4,
            'orientacion' => 'portrait',
            'fuente' => 'DejaVu Sans',
            'tamano_fuente' => 10,
            'campos' => [
                'lugar_y_fecha' => ['x_mm' => 118, 'y_mm' => 18, 'width_mm' => 82, 'align' => 'right', 'font_size' => 9, 'bold' => false],
                'monto_numero' => ['x_mm' => 155, 'y_mm' => 32, 'width_mm' => 45, 'align' => 'right', 'font_size' => 11, 'bold' => true],
                'beneficiario' => ['x_mm' => 28, 'y_mm' => 42, 'width_mm' => 150, 'align' => 'left', 'font_size' => 10, 'bold' => true],
                'monto_letras' => ['x_mm' => 22, 'y_mm' => 52, 'width_mm' => 175, 'align' => 'left', 'font_size' => 9, 'bold' => false],
                'no_negociable' => ['x_mm' => 22, 'y_mm' => 64, 'width_mm' => 50, 'align' => 'left', 'font_size' => 9, 'bold' => true],
                'voucher_numero' => ['x_mm' => 18, 'y_mm' => 118, 'width_mm' => 40, 'align' => 'left', 'font_size' => 9, 'bold' => true],
                'voucher_banco_cuenta' => ['x_mm' => 60, 'y_mm' => 118, 'width_mm' => 90, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_poliza' => ['x_mm' => 155, 'y_mm' => 118, 'width_mm' => 42, 'align' => 'right', 'font_size' => 8, 'bold' => false],
                'voucher_empeno' => ['x_mm' => 18, 'y_mm' => 126, 'width_mm' => 70, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_fecha' => ['x_mm' => 100, 'y_mm' => 126, 'width_mm' => 40, 'align' => 'left', 'font_size' => 8, 'bold' => false],
                'voucher_concepto' => ['x_mm' => 18, 'y_mm' => 134, 'width_mm' => 180, 'align' => 'left', 'font_size' => 8, 'bold' => false],
            ],
        ];
    }
}
