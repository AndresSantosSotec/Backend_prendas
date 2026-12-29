<?php

namespace App\Http\Controllers;

use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbMovimiento;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\CtbTipoPoliza;
use App\Models\Contabilidad\CtbBanco;
use App\Services\ContabilidadService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Barryvdh\DomPDF\Facade\Pdf;

class ContabilidadController extends Controller
{
    protected ContabilidadService $contabilidadService;

    public function __construct(ContabilidadService $contabilidadService)
    {
        $this->contabilidadService = $contabilidadService;
    }

    // ==================== NOMENCLATURA (PLAN DE CUENTAS) ====================

    /**
     * Listar plan de cuentas con estructura jerárquica
     */
    public function nomenclatura(Request $request): JsonResponse
    {
        $query = CtbNomenclatura::query()
            ->with(['padre:id,codigo_cuenta,nombre_cuenta']);

        // Filtros
        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        if ($request->filled('nivel')) {
            $query->where('nivel', $request->nivel);
        }

        if ($request->filled('activas') && $request->activas === 'true') {
            $query->where('estado', true);
        }

        $soloDetalle = $request->boolean('acepta_movimientos')
            || $request->boolean('solo_detalle')
            || ($request->filled('con_movimientos') && in_array((string) $request->con_movimientos, ['true', '1'], true));
        if ($soloDetalle) {
            $query->where('acepta_movimientos', true);
        }

        if ($request->filled('busqueda')) {
            $busqueda = $request->busqueda;
            $query->where(function($q) use ($busqueda) {
                $q->where('codigo_cuenta', 'like', "%{$busqueda}%")
                  ->orWhere('nombre_cuenta', 'like', "%{$busqueda}%");
            });
        }

        // Ordenamiento
        $query->orderBy('codigo_cuenta');

        // Paginación
        $perPage = $request->input('per_page', 50);
        $cuentas = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $cuentas->items(),
            'pagination' => [
                'total' => $cuentas->total(),
                'per_page' => $cuentas->perPage(),
                'current_page' => $cuentas->currentPage(),
                'last_page' => $cuentas->lastPage(),
            ]
        ]);
    }

    /**
     * Obtener estructura jerárquica del plan de cuentas (árbol)
     */
    public function nomenclaturaArbol(): JsonResponse
    {
        $cuentas = CtbNomenclatura::where('estado', true)
            ->whereNull('cuenta_padre_id')
            ->with(['hijos' => function($q) {
                $q->where('estado', true)
                  ->with(['hijos' => function($q2) {
                      $q2->where('estado', true);
                  }])
                  ->orderBy('codigo_cuenta');
            }])
            ->orderBy('codigo_cuenta')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $cuentas
        ]);
    }

    /**
     * Crear nueva cuenta contable
     */
    public function crearCuenta(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'codigo_cuenta' => 'required|string|max:20|unique:ctb_nomenclatura,codigo_cuenta',
            'nombre_cuenta' => 'required|string|max:255',
            'tipo' => 'required|in:activo,pasivo,patrimonio,ingreso,gasto,costos,cuentas_orden',
            'naturaleza' => 'required|in:deudora,acreedora',
            'nivel' => 'required|integer|min:1|max:5',
            'cuenta_padre_id' => 'nullable|exists:ctb_nomenclatura,id',
            'acepta_movimientos' => 'boolean',
            'requiere_auxiliar' => 'boolean',
            'categoria_flujo' => 'in:operacion,inversion,financiamiento,ninguno',
        ]);

        $cuenta = CtbNomenclatura::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Cuenta contable creada exitosamente',
            'data' => $cuenta
        ], 201);
    }

    /**
     * Actualizar cuenta contable
     */
    public function actualizarCuenta(Request $request, int $id): JsonResponse
    {
        $cuenta = CtbNomenclatura::findOrFail($id);

        $validated = $request->validate([
            'codigo_cuenta' => 'string|max:20|unique:ctb_nomenclatura,codigo_cuenta,' . $id,
            'nombre_cuenta' => 'string|max:255',
            'tipo' => 'in:activo,pasivo,patrimonio,ingreso,gasto,costos,cuentas_orden',
            'naturaleza' => 'in:deudora,acreedora',
            'nivel' => 'integer|min:1|max:5',
            'cuenta_padre_id' => 'nullable|exists:ctb_nomenclatura,id',
            'acepta_movimientos' => 'boolean',
            'requiere_auxiliar' => 'boolean',
            'categoria_flujo' => 'in:operacion,inversion,financiamiento,ninguno',
            'estado' => 'boolean',
        ]);

        $cuenta->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Cuenta contable actualizada',
            'data' => $cuenta
        ]);
    }

    // ==================== TIPOS DE PÓLIZA ====================

    /**
     * Listar tipos de póliza
     */
    public function tiposPoliza(): JsonResponse
    {
        $tipos = CtbTipoPoliza::where('activo', true)
            ->orderBy('codigo')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $tipos
        ]);
    }

    // ==================== LIBRO DIARIO ====================

    /**
     * Listar asientos contables (libro diario)
     */
    public function diario(Request $request): JsonResponse
    {
        $query = CtbDiario::query()
            ->with([
                'tipoPoliza:id,codigo,nombre',
                'sucursal:id,nombre',
                'usuario:id,name',
                'movimientos:id,diario_id,cuenta_contable_id,debe,haber',
                'movimientos.cuentaContable:id,codigo_cuenta,nombre_cuenta'
            ]);

        // Filtros de fecha
        if ($request->filled('fecha_inicio')) {
            $query->where('fecha_contabilizacion', '>=', $request->fecha_inicio);
        }
        if ($request->filled('fecha_fin')) {
            $query->where('fecha_contabilizacion', '<=', $request->fecha_fin);
        }

        // Filtros específicos
        if ($request->filled('tipo_poliza_id')) {
            $query->where('tipo_poliza_id', $request->tipo_poliza_id);
        }

        if ($request->filled('tipo_origen')) {
            $query->where('tipo_origen', $request->tipo_origen);
        }

        if ($request->filled('sucursal_id')) {
            $query->where('sucursal_id', $request->sucursal_id);
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }

        if ($request->filled('busqueda')) {
            $busqueda = $request->busqueda;
            $query->where(function($q) use ($busqueda) {
                $q->where('numero_comprobante', 'like', "%{$busqueda}%")
                  ->orWhere('numero_documento', 'like', "%{$busqueda}%")
                  ->orWhere('glosa', 'like', "%{$busqueda}%");
            });
        }

        // Ordenamiento
        $query->orderBy('fecha_contabilizacion', 'desc')
              ->orderBy('numero_comprobante', 'desc');

        // Paginación
        $perPage = $request->input('per_page', 20);
        $asientos = $query->paginate($perPage);

        // Calcular totales
        $totales = $asientos->getCollection()->map(function($asiento) {
            $totalDebe = $asiento->movimientos->sum('debe');
            $totalHaber = $asiento->movimientos->sum('haber');
            $asiento->total_debe = $totalDebe;
            $asiento->total_haber = $totalHaber;
            $asiento->cuadrado = abs($totalDebe - $totalHaber) < 0.01;
            return $asiento;
        });

        return response()->json([
            'success' => true,
            'data' => $totales,
            'pagination' => [
                'total' => $asientos->total(),
                'per_page' => $asientos->perPage(),
                'current_page' => $asientos->currentPage(),
                'last_page' => $asientos->lastPage(),
            ]
        ]);
    }

    /**
     * Ver detalle de un asiento contable
     */
    public function verAsiento(int $id): JsonResponse
    {
        $asiento = CtbDiario::with([
            'tipoPoliza',
            'moneda',
            'sucursal',
            'usuario',
            'creditoPrendario',
            'movimientoCredito',
            'venta',
            'caja',
            'aprobadoPor',
            'anuladoPor',
            'movimientos' => function($q) {
                $q->with(['cuentaContable', 'cliente', 'bancoCTB']);
            }
        ])->findOrFail($id);

        // Calcular totales
        $asiento->total_debe = $asiento->movimientos->sum('debe');
        $asiento->total_haber = $asiento->movimientos->sum('haber');
        $asiento->cuadrado = abs($asiento->total_debe - $asiento->total_haber) < 0.01;

        return response()->json([
            'success' => true,
            'data' => $asiento
        ]);
    }

    // ==================== BALANCES Y MAYORES ====================

    /**
     * Balance de comprobación (sumas y saldos)
     */
    public function balanceComprobacion(Request $request): JsonResponse
    {
        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('SUM(m.debe) as total_debe'),
                DB::raw('SUM(m.haber) as total_haber'),
                DB::raw('SUM(m.debe) - SUM(m.haber) as saldo')
            )
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin]);

        // Filtro por sucursal
        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $balance = $query
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        // Calcular totales generales
        $totalDebe = $balance->sum('total_debe');
        $totalHaber = $balance->sum('total_haber');
        $diferencia = abs($totalDebe - $totalHaber);

        return response()->json([
            'success' => true,
            'data' => [
                'cuentas' => $balance,
                'totales' => [
                    'total_debe' => $totalDebe,
                    'total_haber' => $totalHaber,
                    'diferencia' => $diferencia,
                    'cuadrado' => $diferencia < 0.01
                ],
                'periodo' => [
                    'fecha_inicio' => $fechaInicio,
                    'fecha_fin' => $fechaFin
                ],
                'sucursal_id' => $sucursalId
            ]
        ]);
    }

    /**
     * Libro mayor de una cuenta
     */
    public function libroMayor(Request $request): JsonResponse
    {
        $request->validate([
            'cuenta_id' => 'required|exists:ctb_nomenclatura,id'
        ]);

        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $cuenta = CtbNomenclatura::findOrFail($request->cuenta_id);

        // Saldo inicial (antes del período)
        $querySaldoInicial = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->where('m.cuenta_contable_id', $request->cuenta_id)
            ->where('d.estado', '!=', 'anulado')
            ->where('d.fecha_contabilizacion', '<', $fechaInicio);

        if ($sucursalId) {
            $querySaldoInicial->where('d.sucursal_id', $sucursalId);
        }

        $saldoInicial = $querySaldoInicial
            ->select(DB::raw('COALESCE(SUM(m.debe), 0) - COALESCE(SUM(m.haber), 0) as saldo'))
            ->first()->saldo ?? 0;

        // Movimientos del período
        $queryMovimientos = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->where('m.cuenta_contable_id', $request->cuenta_id)
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin]);

        if ($sucursalId) {
            $queryMovimientos->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $queryMovimientos
            ->select(
                'd.fecha_contabilizacion as fecha',
                'd.numero_comprobante',
                'd.numero_documento',
                'd.glosa',
                'm.detalle',
                'm.debe',
                'm.haber'
            )
            ->orderBy('d.fecha_contabilizacion')
            ->orderBy('d.numero_comprobante')
            ->get();

        // Calcular saldo acumulado
        $saldoActual = $saldoInicial;
        $movimientosConSaldo = $movimientos->map(function($mov) use (&$saldoActual) {
            $saldoActual += $mov->debe - $mov->haber;
            $mov->saldo = $saldoActual;
            return $mov;
        });

        return response()->json([
            'success' => true,
            'data' => [
                'cuenta' => $cuenta,
                'saldo_inicial' => $saldoInicial,
                'movimientos' => $movimientosConSaldo,
                'saldo_final' => $saldoActual,
                'totales' => [
                    'total_debe' => $movimientos->sum('debe'),
                    'total_haber' => $movimientos->sum('haber')
                ],
                'periodo' => [
                    'fecha_inicio' => $fechaInicio,
                    'fecha_fin' => $fechaFin
                ]
            ]
        ]);
    }

    // ==================== REPORTES PDF ====================

    /**
     * Generar PDF del libro diario
     */
    private function obtenerAsientosLibroDiario(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio', date('Y-m-01'));
        $fechaFin = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');
        $tipoPolizaId = $request->input('tipo_poliza_id');
        $estado = $request->input('estado');

        $query = CtbDiario::with([
            'tipoPoliza:id,codigo,nombre',
            'sucursal:id,nombre',
            'movimientos.cuentaContable:id,codigo_cuenta,nombre_cuenta'
        ])
        ->whereBetween('fecha_contabilizacion', [$fechaInicio, $fechaFin]);

        if ($estado && $estado !== 'todos') {
            $query->where('estado', $estado);
        } else {
            $query->where('estado', '!=', 'anulado');
        }

        if ($sucursalId) {
            $query->where('sucursal_id', $sucursalId);
        }

        if ($tipoPolizaId) {
            $query->where('tipo_poliza_id', $tipoPolizaId);
        }

        $asientos = $query
            ->orderBy('fecha_contabilizacion')
            ->orderBy('numero_comprobante')
            ->get();

        $asientos->transform(function ($asiento) {
            $asiento->total_debe = $asiento->movimientos->sum('debe');
            $asiento->total_haber = $asiento->movimientos->sum('haber');
            return $asiento;
        });

        $totalGeneral = [
            'debe' => $asientos->sum('total_debe'),
            'haber' => $asientos->sum('total_haber'),
        ];

        return [$asientos, $totalGeneral, $fechaInicio, $fechaFin];
    }

    public function libroDiarioPdf(Request $request)
    {
        [$asientos, $totalGeneral, $fechaInicio, $fechaFin] = $this->obtenerAsientosLibroDiario($request);

        $pdf = Pdf::loadView('reportes.contabilidad.libro-diario', [
            'asientos' => $asientos,
            'totalGeneral' => $totalGeneral,
            'fechaInicio' => $fechaInicio,
            'fechaFin' => $fechaFin,
            'generado_por' => Auth::user()->name ?? 'Sistema',
            'fecha_generacion' => now()->format('d/m/Y H:i')
        ]);

        return $pdf->download('libro-diario-' . $fechaInicio . '-' . $fechaFin . '.pdf');
    }

    public function libroDiarioExcel(Request $request)
    {
        [$asientos, $totalGeneral, $fechaInicio, $fechaFin] = $this->obtenerAsientosLibroDiario($request);

        $filename = 'libro-diario-' . $fechaInicio . '-' . $fechaFin . '.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () use ($asientos, $totalGeneral) {
            $file = fopen('php://output', 'w');
            // BOM UTF-8 para compatibilidad con Excel
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($file, [
                'Fecha',
                'Comprobante',
                'Tipo Póliza',
                'No. Documento',
                'Glosa / Concepto',
                'Código Cuenta',
                'Cuenta Contable',
                'Detalle',
                'Debe',
                'Haber',
                'Estado',
            ]);

            foreach ($asientos as $asiento) {
                $fecha = $asiento->fecha_contabilizacion
                    ? \Carbon\Carbon::parse($asiento->fecha_contabilizacion)->format('d/m/Y')
                    : '';
                $tipoPoliza = $asiento->tipoPoliza->codigo ?? '';

                foreach ($asiento->movimientos as $mov) {
                    fputcsv($file, [
                        $fecha,
                        $asiento->numero_comprobante,
                        $tipoPoliza,
                        $asiento->numero_documento ?? '',
                        $asiento->glosa ?? '',
                        $mov->cuentaContable->codigo_cuenta ?? '',
                        $mov->cuentaContable->nombre_cuenta ?? '',
                        $mov->detalle ?? '',
                        number_format((float) $mov->debe, 2, '.', ''),
                        number_format((float) $mov->haber, 2, '.', ''),
                        $asiento->estado ?? '',
                    ]);
                }
            }

            fputcsv($file, [
                '', '', '', '', '', '', '', 'TOTAL GENERAL',
                number_format((float) $totalGeneral['debe'], 2, '.', ''),
                number_format((float) $totalGeneral['haber'], 2, '.', ''),
                '',
            ]);

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Generar PDF del balance de comprobación
     */
    public function balanceComprobacionPdf(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->select(
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('SUM(m.debe) as total_debe'),
                DB::raw('SUM(m.haber) as total_haber'),
                DB::raw('SUM(m.debe) - SUM(m.haber) as saldo')
            )
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin]);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $balance = $query
            ->groupBy('n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $totales = [
            'debe' => $balance->sum('total_debe'),
            'haber' => $balance->sum('total_haber'),
            'diferencia' => abs($balance->sum('total_debe') - $balance->sum('total_haber'))
        ];

        $pdf = Pdf::loadView('reportes.contabilidad.balance-comprobacion', [
            'cuentas' => $balance,
            'totales' => $totales,
            'fechaInicio' => $fechaInicio,
            'fechaFin' => $fechaFin,
            'generado_por' => Auth::user()->name ?? 'Sistema',
            'fecha_generacion' => now()->format('d/m/Y H:i')
        ]);

        return $pdf->download('balance-comprobacion-' . $fechaInicio . '-' . $fechaFin . '.pdf');
    }

    /**
     * Generar PDF del libro mayor
     */
    public function libroMayorPdf(Request $request)
    {
        $request->validate([
            'cuenta_id' => 'required|exists:ctb_nomenclatura,id'
        ]);

        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $cuenta = CtbNomenclatura::findOrFail($request->cuenta_id);

        // Saldo inicial
        $querySaldo = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->where('m.cuenta_contable_id', $request->cuenta_id)
            ->where('d.estado', '!=', 'anulado')
            ->where('d.fecha_contabilizacion', '<', $fechaInicio);

        if ($sucursalId) {
            $querySaldo->where('d.sucursal_id', $sucursalId);
        }

        $saldoInicial = $querySaldo
            ->select(DB::raw('COALESCE(SUM(m.debe), 0) - COALESCE(SUM(m.haber), 0) as saldo'))
            ->first()->saldo ?? 0;

        // Movimientos del período
        $queryMov = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->where('m.cuenta_contable_id', $request->cuenta_id)
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin]);

        if ($sucursalId) {
            $queryMov->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $queryMov
            ->select(
                'd.fecha_contabilizacion as fecha',
                'd.numero_comprobante',
                'd.numero_documento',
                'd.glosa',
                'm.detalle',
                'm.debe',
                'm.haber'
            )
            ->orderBy('d.fecha_contabilizacion')
            ->orderBy('d.numero_comprobante')
            ->get();

        // Calcular saldo acumulado
        $saldoActual = $saldoInicial;
        $movimientosConSaldo = $movimientos->map(function($mov) use (&$saldoActual) {
            $saldoActual += $mov->debe - $mov->haber;
            $mov->saldo = $saldoActual;
            return $mov;
        });

        $pdf = Pdf::loadView('reportes.contabilidad.libro-mayor', [
            'cuenta' => $cuenta,
            'saldoInicial' => $saldoInicial,
            'movimientos' => $movimientosConSaldo,
            'saldoFinal' => $saldoActual,
            'totales' => [
                'debe' => $movimientos->sum('debe'),
                'haber' => $movimientos->sum('haber')
            ],
            'fechaInicio' => $fechaInicio,
            'fechaFin' => $fechaFin,
            'generado_por' => Auth::user()->name ?? 'Sistema',
            'fecha_generacion' => now()->format('d/m/Y H:i')
        ]);

        return $pdf->download('libro-mayor-' . $cuenta->codigo_cuenta . '-' . $fechaFin . '.pdf');
    }

    // ==================== ESTADO DE RESULTADOS ====================

    /**
     * Estado de Resultados (Ingresos, Costos, Gastos, Utilidad)
     */
    public function estadoResultados(Request $request): JsonResponse
    {
        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin    = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId  = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin])
            ->whereIn('n.tipo', ['ingreso', 'gasto', 'costos']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $ingresos = [];
        $gastos   = [];
        $costos   = [];

        foreach ($movimientos as $mov) {
            $saldo = $mov->naturaleza === 'acreedora'
                ? $mov->total_haber - $mov->total_debe
                : $mov->total_debe - $mov->total_haber;

            $item = [
                'id'            => $mov->id,
                'codigo_cuenta' => $mov->codigo_cuenta,
                'nombre_cuenta' => $mov->nombre_cuenta,
                'tipo'          => $mov->tipo,
                'total_debe'    => (float) $mov->total_debe,
                'total_haber'   => (float) $mov->total_haber,
                'saldo'         => (float) $saldo,
            ];

            if ($mov->tipo === 'ingreso') {
                $ingresos[] = $item;
            } elseif ($mov->tipo === 'gasto') {
                $gastos[] = $item;
            } elseif ($mov->tipo === 'costos') {
                $costos[] = $item;
            }
        }

        $totalIngresos  = array_sum(array_column($ingresos, 'saldo'));
        $totalCostos    = array_sum(array_column($costos, 'saldo'));
        $totalGastos    = array_sum(array_column($gastos, 'saldo'));
        $utilidadBruta  = $totalIngresos - $totalCostos;
        $utilidadNeta   = $utilidadBruta - $totalGastos;

        return response()->json([
            'success' => true,
            'data' => [
                'ingresos' => $ingresos,
                'costos'   => $costos,
                'gastos'   => $gastos,
                'totales'  => [
                    'total_ingresos' => (float) $totalIngresos,
                    'total_costos'   => (float) $totalCostos,
                    'total_gastos'   => (float) $totalGastos,
                    'utilidad_bruta' => (float) $utilidadBruta,
                    'utilidad_neta'  => (float) $utilidadNeta,
                ],
                'periodo' => [
                    'fecha_inicio' => $fechaInicio,
                    'fecha_fin'    => $fechaFin,
                ],
            ],
        ]);
    }

    /**
     * PDF — Estado de Resultados
     */
    public function estadoResultadosPdf(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio', date('Y-01-01'));
        $fechaFin    = $request->input('fecha_fin', date('Y-m-d'));
        $sucursalId  = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$fechaInicio, $fechaFin])
            ->whereIn('n.tipo', ['ingreso', 'gasto', 'costos']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $ingresos = [];
        $gastos   = [];
        $costos   = [];

        foreach ($movimientos as $mov) {
            $saldo = $mov->naturaleza === 'acreedora'
                ? $mov->total_haber - $mov->total_debe
                : $mov->total_debe - $mov->total_haber;

            $item = [
                'codigo_cuenta' => $mov->codigo_cuenta,
                'nombre_cuenta' => $mov->nombre_cuenta,
                'tipo'          => $mov->tipo,
                'saldo'         => (float) $saldo,
            ];

            if ($mov->tipo === 'ingreso') {
                $ingresos[] = $item;
            } elseif ($mov->tipo === 'gasto') {
                $gastos[] = $item;
            } elseif ($mov->tipo === 'costos') {
                $costos[] = $item;
            }
        }

        $totalIngresos = array_sum(array_column($ingresos, 'saldo'));
        $totalCostos   = array_sum(array_column($costos, 'saldo'));
        $totalGastos   = array_sum(array_column($gastos, 'saldo'));
        $utilidadBruta = $totalIngresos - $totalCostos;
        $utilidadNeta  = $utilidadBruta - $totalGastos;

        $datosPlantilla = \App\Services\PdfDocumentoService::obtenerDatosPlantilla('estado_resultados', $sucursalId, [
            'ingresos'      => $ingresos,
            'costos'        => $costos,
            'gastos'        => $gastos,
            'totales'       => [
                'total_ingresos' => $totalIngresos,
                'total_costos'   => $totalCostos,
                'total_gastos'   => $totalGastos,
                'utilidad_bruta' => $utilidadBruta,
                'utilidad_neta'  => $utilidadNeta,
            ],
            'fechaInicio'       => $fechaInicio,
            'fechaFin'          => $fechaFin,
            'generado_por'      => Auth::user()->name ?? 'Sistema',
            'fecha_generacion'  => now()->format('d/m/Y H:i'),
        ]);

        $vista = \App\Services\PdfDocumentoService::resolverVista('estado_resultados', 'reportes.contabilidad.estado-resultados', $sucursalId);
        $pdf = Pdf::loadView($vista, $datosPlantilla)->setPaper('letter', 'portrait');

        return $pdf->download('estado-resultados-' . $fechaFin . '.pdf');
    }

    // ==================== BALANCE GENERAL ====================

    /**
     * Balance General (Activos, Pasivos, Patrimonio)
     */
    public function balanceGeneral(Request $request): JsonResponse
    {
        $fechaCorte = $request->input('fecha_corte', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->where('d.estado', '!=', 'anulado')
            ->where('d.fecha_contabilizacion', '<=', $fechaCorte)
            ->whereIn('n.tipo', ['activo', 'pasivo', 'patrimonio']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $activos    = [];
        $pasivos    = [];
        $patrimonio = [];

        foreach ($movimientos as $mov) {
            $saldo = $mov->naturaleza === 'deudora'
                ? $mov->total_debe - $mov->total_haber
                : $mov->total_haber - $mov->total_debe;

            $item = [
                'id'            => $mov->id,
                'codigo_cuenta' => $mov->codigo_cuenta,
                'nombre_cuenta' => $mov->nombre_cuenta,
                'tipo'          => $mov->tipo,
                'total_debe'    => (float) $mov->total_debe,
                'total_haber'   => (float) $mov->total_haber,
                'saldo'         => (float) $saldo,
            ];

            if ($mov->tipo === 'activo') {
                $activos[] = $item;
            } elseif ($mov->tipo === 'pasivo') {
                $pasivos[] = $item;
            } elseif ($mov->tipo === 'patrimonio') {
                $patrimonio[] = $item;
            }
        }

        $totalActivos           = array_sum(array_column($activos, 'saldo'));
        $totalPasivos           = array_sum(array_column($pasivos, 'saldo'));
        $totalPatrimonio        = array_sum(array_column($patrimonio, 'saldo'));
        $totalPasivoPatrimonio  = $totalPasivos + $totalPatrimonio;
        $diferencia             = $totalActivos - $totalPasivoPatrimonio;

        return response()->json([
            'success' => true,
            'data' => [
                'activos'    => $activos,
                'pasivos'    => $pasivos,
                'patrimonio' => $patrimonio,
                'totales' => [
                    'total_activos'             => (float) $totalActivos,
                    'total_pasivos'             => (float) $totalPasivos,
                    'total_patrimonio'          => (float) $totalPatrimonio,
                    'total_pasivo_y_patrimonio' => (float) $totalPasivoPatrimonio,
                    'diferencia'                => (float) $diferencia,
                    'cuadrado'                  => abs($diferencia) < 0.01,
                ],
                'fecha_corte' => $fechaCorte,
            ],
        ]);
    }

    /**
     * PDF — Balance General
     */
    public function balanceGeneralPdf(Request $request)
    {
        $fechaCorte = $request->input('fecha_corte', date('Y-m-d'));
        $sucursalId = $request->input('sucursal_id');

        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->where('d.estado', '!=', 'anulado')
            ->where('d.fecha_contabilizacion', '<=', $fechaCorte)
            ->whereIn('n.tipo', ['activo', 'pasivo', 'patrimonio']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $activos    = [];
        $pasivos    = [];
        $patrimonio = [];

        foreach ($movimientos as $mov) {
            $saldo = $mov->naturaleza === 'deudora'
                ? $mov->total_debe - $mov->total_haber
                : $mov->total_haber - $mov->total_debe;

            $item = [
                'codigo_cuenta' => $mov->codigo_cuenta,
                'nombre_cuenta' => $mov->nombre_cuenta,
                'tipo'          => $mov->tipo,
                'saldo'         => (float) $saldo,
            ];

            if ($mov->tipo === 'activo') {
                $activos[] = $item;
            } elseif ($mov->tipo === 'pasivo') {
                $pasivos[] = $item;
            } elseif ($mov->tipo === 'patrimonio') {
                $patrimonio[] = $item;
            }
        }

        $totalActivos          = array_sum(array_column($activos, 'saldo'));
        $totalPasivos          = array_sum(array_column($pasivos, 'saldo'));
        $totalPatrimonio       = array_sum(array_column($patrimonio, 'saldo'));
        $totalPasivoPatrimonio = $totalPasivos + $totalPatrimonio;
        $diferencia            = $totalActivos - $totalPasivoPatrimonio;

        $datosPlantilla = \App\Services\PdfDocumentoService::obtenerDatosPlantilla('balance_general', $sucursalId, [
            'activos'              => $activos,
            'pasivos'              => $pasivos,
            'patrimonio'           => $patrimonio,
            'totales' => [
                'total_activos'             => $totalActivos,
                'total_pasivos'             => $totalPasivos,
                'total_patrimonio'          => $totalPatrimonio,
                'total_pasivo_y_patrimonio' => $totalPasivoPatrimonio,
                'diferencia'                => $diferencia,
                'cuadrado'                  => abs($diferencia) < 0.01,
            ],
            'fechaCorte'        => $fechaCorte,
            'generado_por'      => Auth::user()->name ?? 'Sistema',
            'fecha_generacion'  => now()->format('d/m/Y H:i'),
        ]);

        $vista = \App\Services\PdfDocumentoService::resolverVista('balance_general', 'reportes.contabilidad.balance-general', $sucursalId);
        $pdf = Pdf::loadView($vista, $datosPlantilla)->setPaper('letter', 'portrait');

        return $pdf->download('balance-general-' . $fechaCorte . '.pdf');
    }

    // ==================== DASHBOARD CONTABLE ====================

    /**
     * Resumen contable para dashboard
     */
    public function dashboard(): JsonResponse
    {
        $inicioMes = date('Y-m-01');
        $hoy = date('Y-m-d');

        // Totales del mes
        $totalesMes = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->where('d.estado', '!=', 'anulado')
            ->whereBetween('d.fecha_contabilizacion', [$inicioMes, $hoy])
            ->select(
                DB::raw('SUM(m.debe) as total_debe'),
                DB::raw('SUM(m.haber) as total_haber'),
                DB::raw('COUNT(DISTINCT d.id) as total_asientos')
            )
            ->first();

        // Asientos por tipo de origen
        $porTipoOrigen = CtbDiario::where('estado', '!=', 'anulado')
            ->whereBetween('fecha_contabilizacion', [$inicioMes, $hoy])
            ->select('tipo_origen', DB::raw('COUNT(*) as cantidad'))
            ->groupBy('tipo_origen')
            ->get();

        // Últimos asientos
        $ultimosAsientos = CtbDiario::with(['tipoPoliza:id,codigo,nombre'])
            ->where('estado', '!=', 'anulado')
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'totales_mes' => [
                    'total_debe' => $totalesMes->total_debe ?? 0,
                    'total_haber' => $totalesMes->total_haber ?? 0,
                    'total_asientos' => $totalesMes->total_asientos ?? 0,
                    'cuadrado' => abs(($totalesMes->total_debe ?? 0) - ($totalesMes->total_haber ?? 0)) < 0.01
                ],
                'por_tipo_origen' => $porTipoOrigen,
                'ultimos_asientos' => $ultimosAsientos,
                'periodo' => [
                    'inicio' => $inicioMes,
                    'fin' => $hoy
                ]
            ]
        ]);
    }

    /**
     * Diagnostic endpoint para verificar la contabilidad en servidores de desarrollo y producción
     */
    public function estadoSistema(): JsonResponse
    {
        $config = [
            'auto_asientos' => (bool) config('contabilidad.auto_asientos', false),
            'auto_desembolso' => (bool) config('contabilidad.auto_asientos_por_operacion.desembolso_credito', false),
            'auto_pago' => (bool) config('contabilidad.auto_asientos_por_operacion.pago_credito', false),
            'auto_venta' => (bool) config('contabilidad.auto_asientos_por_operacion.venta_prenda', false),
            'requiere_aprobacion' => (bool) config('contabilidad.requiere_aprobacion', false),
            'moneda_defecto' => config('contabilidad.moneda_defecto', 'GTQ'),
        ];

        $cuentasCount = CtbNomenclatura::count();
        $polizasCount = CtbTipoPoliza::count();
        $parametrizacionesCount = \App\Models\Contabilidad\CtbParametrizacionCuenta::count();
        $totalAsientos = CtbDiario::count();
        $ultimosAsientos = CtbDiario::latest()->limit(5)->get();

        return response()->json([
            'success' => true,
            'contabilidad_activa' => true,
            'registro_siempre_activo' => true,
            'mensaje' => 'Las operaciones del día generan su póliza aunque CONTABILIDAD_AUTO_ASIENTOS esté en false.',
            'configuracion' => $config,
            'resumen_base_datos' => [
                'total_cuentas_nomenclatura' => $cuentasCount,
                'total_tipos_poliza' => $polizasCount,
                'total_parametrizaciones' => $parametrizacionesCount,
                'total_asientos_generados' => $totalAsientos,
            ],
            'ultimos_asientos' => $ultimosAsientos,
        ]);
    }
}
