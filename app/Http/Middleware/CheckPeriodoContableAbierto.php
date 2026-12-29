<?php

namespace App\Http\Middleware;

use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class CheckPeriodoContableAbierto
{
    public function __construct(private readonly PeriodoContableService $periodoService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        // Nunca bloquear apertura/reapertura/cierre de meses para evitar deadlock
        if ($request->is('api/v1/contabilidad/meses/*')) {
            return $next($request);
        }

        [$fecha, $sucursalId] = $this->resolverFechaYSucursal($request);

        if ($fecha && $this->periodoService->estaCerrado($fecha, $sucursalId)) {
            $dt = Carbon::parse($fecha);
            $etiqueta = str_pad((string) $dt->month, 2, '0', STR_PAD_LEFT) . '/' . $dt->year;

            return response()->json([
                'success' => false,
                'code' => 'PERIODO_CONTABLE_CERRADO',
                'message' => "El período contable {$etiqueta} se encuentra CERRADO. Solicita a Contabilidad reabrir el mes en Contabilidad → Cierres de Mes antes de registrar, editar o anular operaciones.",
            ], 422);
        }

        return $next($request);
    }

    /**
     * Resuelve la fecha efectiva y la sucursal de la operación (input explícito,
     * anio/mes, o registro existente en BD cuando se edita/anula/elimina).
     *
     * @return array{0: string|null, 1: int|null}
     */
    private function resolverFechaYSucursal(Request $request): array
    {
        $sucursalId = $request->filled('sucursal_id') && $request->input('sucursal_id') !== 'todas'
            ? (int) $request->input('sucursal_id')
            : null;

        $camposFecha = [
            'fecha',
            'fecha_contabilizacion',
            'fecha_documento',
            'fecha_movimiento',
            'fecha_apertura',
            'fecha_venta',
            'fecha_compra',
            'fecha_factura',
            'fecha_pago',
            'fecha_desembolso',
            'fecha_solicitud',
        ];

        foreach ($camposFecha as $campo) {
            $valor = $request->input($campo);
            if (!empty($valor)) {
                return [(string) $valor, $sucursalId];
            }
        }

        if ($request->filled('anio') && $request->filled('mes')) {
            $anio = (int) $request->input('anio');
            $mes = (int) $request->input('mes');
            if ($anio >= 2000 && $anio <= 2100 && $mes >= 1 && $mes <= 12) {
                return [Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString(), $sucursalId];
            }
        }

        // Inspeccionar registro existente cuando se edita, elimina o anula por ID
        $id = $request->route('movimiento_id')
            ?? $request->route('id')
            ?? $request->route('credito_id');

        if ($id && is_numeric($id)) {
            $resolved = $this->resolverDesdeRegistro($request->path(), (int) $id);
            if ($resolved[0] !== null) {
                return [$resolved[0], $sucursalId ?? $resolved[1]];
            }
        }

        return [now()->toDateString(), $sucursalId];
    }

    /**
     * @return array{0: string|null, 1: int|null}
     */
    private function resolverDesdeRegistro(string $path, int $id): array
    {
        $mapa = [
            'contabilidad/asientos' => ['ctb_diario', 'fecha_contabilizacion', 'sucursal_id'],
            'contabilidad/diario' => ['ctb_diario', 'fecha_contabilizacion', 'sucursal_id'],
            'contabilidad/bancos-operacion/movimientos' => ['banco_movimientos', 'fecha', 'sucursal_id'],
            'contabilidad/bancos-operacion/cheques' => ['banco_movimientos', 'fecha', 'sucursal_id'],
            'contabilidad/compras-operativas' => ['compras_operativas', 'fecha_factura', 'sucursal_id'],
            'contabilidad/fel/notas-credito' => ['fel_notas_credito', 'fecha_emision', 'sucursal_id'],
            'contabilidad/nominas/pagos' => ['nom_pagos', 'fecha_pago', 'sucursal_id'],
            'contabilidad/nominas/polizas' => ['nom_polizas', 'fecha_contable', 'sucursal_id'],
            'contabilidad/activos-fijos' => ['af_activos', 'fecha_adquisicion', 'sucursal_id'],
            'creditos-prendarios/' => ['creditos_prendarios', 'fecha_desembolso', 'sucursal_id'],
            'ventas/' => ['ventas', 'fecha_venta', 'sucursal_id'],
            'compras/' => ['compras', 'fecha_compra', 'sucursal_id'],
            'otros-gastos/movimientos' => ['otro_gasto_movimientos', 'fecha', 'sucursal_id'],
            'cajas/movimientos' => ['movimiento_cajas', 'created_at', 'sucursal_id'],
            'bovedas-movimientos' => ['boveda_movimientos', 'created_at', 'sucursal_id'],
            'recibos/' => ['recibos', 'fecha', 'sucursal_id'],
        ];

        // Caso especial: anulación de movimiento de crédito
        if (str_contains($path, 'movimientos/') && str_contains($path, 'creditos-prendarios/')) {
            return $this->consultarFechaTabla('credito_movimientos', $id, 'fecha_movimiento', 'sucursal_id');
        }

        foreach ($mapa as $prefijo => [$tabla, $colFecha, $colSucursal]) {
            if (str_contains($path, $prefijo)) {
                return $this->consultarFechaTabla($tabla, $id, $colFecha, $colSucursal);
            }
        }

        return [null, null];
    }

    /**
     * @return array{0: string|null, 1: int|null}
     */
    private function consultarFechaTabla(string $tabla, int $id, string $colFecha, string $colSucursal): array
    {
        try {
            if (!Schema::hasTable($tabla) || !Schema::hasColumn($tabla, $colFecha)) {
                return [null, null];
            }

            $cols = [$colFecha];
            $tieneSuc = Schema::hasColumn($tabla, $colSucursal);
            if ($tieneSuc) {
                $cols[] = $colSucursal;
            }

            $row = DB::table($tabla)->where('id', $id)->select($cols)->first();
            if (!$row || empty($row->{$colFecha})) {
                return [null, null];
            }

            return [
                Carbon::parse($row->{$colFecha})->toDateString(),
                $tieneSuc && isset($row->{$colSucursal}) ? (int) $row->{$colSucursal} : null,
            ];
        } catch (\Throwable $e) {
            return [null, null];
        }
    }
}
