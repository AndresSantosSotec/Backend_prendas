<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Models\OtroGastoMovimiento;
use App\Models\Prenda;
use App\Models\Venta;
use App\Services\PagoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReporteEmpenosController extends Controller
{
    public function __construct(private readonly PagoService $pagoService)
    {
    }

    // =========================================================================
    // 1. EMPEÑOS DIARIOS (CONTRATOS / DESEMBOLSOS DEL PERÍODO)
    // =========================================================================

    private function buildEmpenosDiariosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $estado = $request->input('estado');

        $query = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto', 'tasador'])
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                        $q2->whereNull('fecha_desembolso')
                            ->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                    });
            });

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        if ($estado && $estado !== 'todos') {
            $query->where('estado', $estado);
        }

        $creditos = $query->orderByDesc('fecha_desembolso')->orderByDesc('id')->get();

        $items = $creditos->map(function (CreditoPrendario $c) {
            $cliente = $c->cliente;
            $prendasDesc = $c->prendas->map(fn ($p) => trim((string) $p->descripcion))->filter()->implode(' | ');
            $categorias = $c->prendas->map(fn ($p) => $p->categoriaProducto?->nombre)->filter()->unique()->implode(', ');
            $monto = (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: $c->monto_solicitado ?: 0);

            return [
                'id' => $c->id,
                'fecha' => ($c->fecha_desembolso ?? $c->fecha_solicitud)?->format('d/m/Y') ?? '—',
                'numero_credito' => $c->numero_credito,
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'cliente_codigo' => $cliente?->codigo_cliente ?? '',
                'prendas' => $prendasDesc ?: '—',
                'categoria' => $categorias ?: '—',
                'valor_tasacion' => round((float) ($c->valor_tasacion ?? 0), 2),
                'monto_prestado' => round($monto, 2),
                'tasa_interes' => (float) ($c->tasa_interes ?? 0),
                'tipo_interes' => (string) ($c->tipo_interes ?? 'mensual'),
                'plazo_dias' => (int) ($c->plazo_dias ?? 0),
                'fecha_vencimiento' => $c->fecha_vencimiento?->format('d/m/Y') ?? '—',
                'estado' => (string) $c->estado,
                'sucursal' => $c->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_contratos' => count($items),
            'total_prestado' => round(array_sum(array_column($items, 'monto_prestado')), 2),
            'total_avaluo' => round(array_sum(array_column($items, 'valor_tasacion')), 2),
            'promedio_prestamo' => count($items) > 0 ? round(array_sum(array_column($items, 'monto_prestado')) / count($items), 2) : 0.0,
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaEmpenosDiarios(Request $request)
    {
        $data = $this->buildEmpenosDiariosData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFEmpenosDiarios(Request $request)
    {
        $data = $this->buildEmpenosDiariosData($request);
        $headers = ['#', 'Fecha', 'No. Crédito', 'Cliente', 'Categoría', 'Prenda(s)', 'Tasa', 'Vencimiento', 'Avalúo', 'Prestado'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1,
                $it['fecha'],
                $it['numero_credito'],
                $it['cliente'],
                $it['categoria'],
                mb_strimwidth($it['prendas'], 0, 55, '...'),
                number_format($it['tasa_interes'], 2) . '% (' . $it['tipo_interes'] . ')',
                $it['fecha_vencimiento'],
                'Q ' . number_format($it['valor_tasacion'], 2),
                'Q ' . number_format($it['monto_prestado'], 2),
            ];
        }
        $kpis = [
            'Total Contratos' => $data['estadisticas']['total_contratos'],
            'Total Avalúo' => 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
            'Total Desembolsado' => 'Q ' . number_format($data['estadisticas']['total_prestado'], 2),
            'Préstamo Promedio' => 'Q ' . number_format($data['estadisticas']['promedio_prestamo'], 2),
        ];

        return $this->renderTablaPDF(
            'Reporte de Empeños Diarios (Colocación)',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'reporte-empenos-diarios-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [8, 9]
        );
    }

    public function generarExcelEmpenosDiarios(Request $request)
    {
        $data = $this->buildEmpenosDiariosData($request);
        $headers = ['Fecha', 'No. Crédito', 'Cliente', 'Código Cliente', 'Categoría', 'Prendas', 'Tasa %', 'Tipo Interés', 'Plazo (días)', 'Vencimiento', 'Estado', 'Avalúo', 'Monto Prestado', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha'], $it['numero_credito'], $it['cliente'], $it['cliente_codigo'],
            $it['categoria'], $it['prendas'], $it['tasa_interes'], $it['tipo_interes'],
            $it['plazo_dias'], $it['fecha_vencimiento'], $it['estado'],
            number_format($it['valor_tasacion'], 2, '.', ''),
            number_format($it['monto_prestado'], 2, '.', ''),
            $it['sucursal'],
        ], $data['items']);
        $rows[] = [
            'TOTALES', $data['estadisticas']['total_contratos'] . ' contratos', '', '', '', '', '', '', '', '', '',
            number_format($data['estadisticas']['total_avaluo'], 2, '.', ''),
            number_format($data['estadisticas']['total_prestado'], 2, '.', ''),
            '',
        ];

        return $this->streamCsv('Reporte_Empenos_Diarios_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.csv', $headers, $rows);
    }

    // =========================================================================
    // 2. CONTRATOS VENCIDOS Y PRÓXIMOS A REMATE / ENAJENACIÓN
    // =========================================================================

    private function buildVencidosData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $diasEnajenacion = (int) ($request->input('dias_enajenacion') ?: 14);
        $hoy = Carbon::now()->startOfDay();

        $query = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '<', $hoy->toDateString());

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        $creditos = $query->orderBy('fecha_vencimiento', 'asc')->get();

        $items = $creditos->map(function (CreditoPrendario $c) use ($hoy, $diasEnajenacion) {
            $fechaVenc = Carbon::parse($c->fecha_vencimiento)->startOfDay();
            $diasAtraso = (int) max(0, $fechaVenc->diffInDays($hoy));
            $deuda = $this->pagoService->calcularDeudaAlDia($c);
            $cliente = $c->cliente;
            $prendasDesc = $c->prendas->map(fn ($p) => trim((string) $p->descripcion))->filter()->implode(' | ');
            $listoRemate = $diasAtraso >= $diasEnajenacion;

            return [
                'id' => $c->id,
                'numero_credito' => $c->numero_credito,
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'telefono' => $cliente?->telefono ?? '—',
                'prendas' => $prendasDesc ?: '—',
                'fecha_vencimiento' => $fechaVenc->format('d/m/Y'),
                'dias_atraso' => $diasAtraso,
                'capital_pendiente' => round((float) ($deuda['capital_pendiente'] ?? $c->capital_pendiente), 2),
                'interes_pendiente' => round((float) ($deuda['interes_acumulado'] ?? 0), 2),
                'mora_pendiente' => round((float) ($deuda['mora_acumulada'] ?? 0), 2),
                'total_adeudado' => round((float) ($deuda['total_para_liquidar'] ?? 0), 2),
                'estado_remate' => $listoRemate ? 'Listo para Remate' : 'En Atraso',
                'listo_remate' => $listoRemate,
                'sucursal' => $c->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_vencidos' => count($items),
            'listos_remate' => count(array_filter($items, fn ($i) => $i['listo_remate'])),
            'capital_en_riesgo' => round(array_sum(array_column($items, 'capital_pendiente')), 2),
            'interes_acumulado' => round(array_sum(array_column($items, 'interes_pendiente')), 2),
            'total_adeudado' => round(array_sum(array_column($items, 'total_adeudado')), 2),
        ];

        return compact('items', 'estadisticas', 'diasEnajenacion');
    }

    public function vistaPreviaVencidos(Request $request)
    {
        $data = $this->buildVencidosData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
        ]);
    }

    public function generarPDFVencidos(Request $request)
    {
        $data = $this->buildVencidosData($request);
        $headers = ['#', 'No. Crédito', 'Cliente', 'Teléfono', 'Prenda(s)', 'Vencimiento', 'Días Atraso', 'Capital', 'Interés', 'Total', 'Estado'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1,
                $it['numero_credito'],
                $it['cliente'],
                $it['telefono'],
                mb_strimwidth($it['prendas'], 0, 45, '...'),
                $it['fecha_vencimiento'],
                $it['dias_atraso'] . ' d',
                'Q ' . number_format($it['capital_pendiente'], 2),
                'Q ' . number_format($it['interes_pendiente'], 2),
                'Q ' . number_format($it['total_adeudado'], 2),
                $it['estado_remate'],
            ];
        }
        $kpis = [
            'Créditos Vencidos' => $data['estadisticas']['total_vencidos'],
            'Listos para Remate' => $data['estadisticas']['listos_remate'],
            'Capital en Riesgo' => 'Q ' . number_format($data['estadisticas']['capital_en_riesgo'], 2),
            'Total Adeudado' => 'Q ' . number_format($data['estadisticas']['total_adeudado'], 2),
        ];

        return $this->renderTablaPDF(
            'Reporte de Contratos Vencidos y Próximos a Remate',
            'Corte al ' . now()->format('d/m/Y') . " | Regla enajenación: {$data['diasEnajenacion']} días",
            $kpis,
            $headers,
            $rows,
            'reporte-vencidos-remate-' . now()->format('Y-m-d') . '.pdf',
            [7, 8, 9]
        );
    }

    public function generarExcelVencidos(Request $request)
    {
        $data = $this->buildVencidosData($request);
        $headers = ['No. Crédito', 'Cliente', 'Teléfono', 'Prendas', 'Fecha Vencimiento', 'Días Atraso', 'Capital Pendiente', 'Interés Pendiente', 'Mora Pendiente', 'Total Adeudado', 'Estado Remate', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['numero_credito'], $it['cliente'], $it['telefono'], $it['prendas'],
            $it['fecha_vencimiento'], $it['dias_atraso'],
            number_format($it['capital_pendiente'], 2, '.', ''),
            number_format($it['interes_pendiente'], 2, '.', ''),
            number_format($it['mora_pendiente'], 2, '.', ''),
            number_format($it['total_adeudado'], 2, '.', ''),
            $it['estado_remate'], $it['sucursal'],
        ], $data['items']);
        $rows[] = [
            'TOTALES', $data['estadisticas']['total_vencidos'] . ' vencidos', '', '', '', '',
            number_format($data['estadisticas']['capital_en_riesgo'], 2, '.', ''),
            number_format($data['estadisticas']['interes_acumulado'], 2, '.', ''),
            '',
            number_format($data['estadisticas']['total_adeudado'], 2, '.', ''),
            $data['estadisticas']['listos_remate'] . ' para remate', '',
        ];

        return $this->streamCsv('Reporte_Vencidos_Remate_' . now()->format('Y-m-d') . '.csv', $headers, $rows);
    }

    // =========================================================================
    // 3. INVENTARIO DE PRENDAS EN CUSTODIA (BODEGA)
    // =========================================================================

    private function buildCustodiaData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');

        $query = Prenda::with(['categoriaProducto', 'creditoPrendario.cliente', 'sucursal'])
            ->where('estado', 'en_custodia');

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        $prendas = $query->orderByDesc('fecha_ingreso')->orderByDesc('id')->get();

        $items = $prendas->map(function (Prenda $p) {
            $credito = $p->creditoPrendario;
            $cliente = $credito?->cliente;

            return [
                'id' => $p->id,
                'codigo_prenda' => $p->codigo_prenda,
                'numero_credito' => $credito?->numero_credito ?? '—',
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'categoria' => $p->categoriaProducto?->nombre ?? '—',
                'descripcion' => (string) $p->descripcion,
                'ubicacion' => $p->ubicacion_fisica ?: ($p->seccion ?: '—'),
                'fecha_ingreso' => $p->fecha_ingreso ? Carbon::parse($p->fecha_ingreso)->format('d/m/Y') : '—',
                'valor_prestamo' => round((float) ($p->valor_prestamo ?? 0), 2),
                'valor_tasacion' => round((float) ($p->valor_tasacion ?? 0), 2),
                'sucursal' => $p->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_prendas' => count($items),
            'total_costo_prestamo' => round(array_sum(array_column($items, 'valor_prestamo')), 2),
            'total_avaluo' => round(array_sum(array_column($items, 'valor_tasacion')), 2),
            'por_categoria' => collect($items)->groupBy('categoria')->map(fn ($g) => [
                'cantidad' => $g->count(),
                'costo' => round($g->sum('valor_prestamo'), 2),
                'avaluo' => round($g->sum('valor_tasacion'), 2),
            ])->all(),
        ];

        return compact('items', 'estadisticas');
    }

    public function vistaPreviaCustodia(Request $request)
    {
        $data = $this->buildCustodiaData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
        ]);
    }

    public function generarPDFCustodia(Request $request)
    {
        $data = $this->buildCustodiaData($request);
        $headers = ['#', 'Código', 'No. Crédito', 'Cliente', 'Categoría', 'Descripción', 'Ubicación', 'Ingreso', 'Costo/Préstamo', 'Avalúo'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1,
                $it['codigo_prenda'],
                $it['numero_credito'],
                $it['cliente'],
                $it['categoria'],
                mb_strimwidth($it['descripcion'], 0, 48, '...'),
                $it['ubicacion'],
                $it['fecha_ingreso'],
                'Q ' . number_format($it['valor_prestamo'], 2),
                'Q ' . number_format($it['valor_tasacion'], 2),
            ];
        }
        $kpis = [
            'Prendas en Custodia' => $data['estadisticas']['total_prendas'],
            'Total Costo / Préstamo' => 'Q ' . number_format($data['estadisticas']['total_costo_prestamo'], 2),
            'Total Avalúo' => 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
        ];

        return $this->renderTablaPDF(
            'Inventario de Prendas en Custodia (Bodega)',
            'Corte al ' . now()->format('d/m/Y'),
            $kpis,
            $headers,
            $rows,
            'inventario-prendas-custodia-' . now()->format('Y-m-d') . '.pdf',
            [8, 9]
        );
    }

    public function generarExcelCustodia(Request $request)
    {
        $data = $this->buildCustodiaData($request);
        $headers = ['Código Prenda', 'No. Crédito', 'Cliente', 'Categoría', 'Descripción', 'Ubicación', 'Fecha Ingreso', 'Costo / Préstamo', 'Avalúo', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['codigo_prenda'], $it['numero_credito'], $it['cliente'], $it['categoria'],
            $it['descripcion'], $it['ubicacion'], $it['fecha_ingreso'],
            number_format($it['valor_prestamo'], 2, '.', ''),
            number_format($it['valor_tasacion'], 2, '.', ''),
            $it['sucursal'],
        ], $data['items']);
        $rows[] = [
            'TOTALES', $data['estadisticas']['total_prendas'] . ' prendas', '', '', '', '', '',
            number_format($data['estadisticas']['total_costo_prestamo'], 2, '.', ''),
            number_format($data['estadisticas']['total_avaluo'], 2, '.', ''),
            '',
        ];

        return $this->streamCsv('Inventario_Prendas_Custodia_' . now()->format('Y-m-d') . '.csv', $headers, $rows);
    }

    // =========================================================================
    // 4. RESUMEN EJECUTIVO / CUADRE DEL DÍA (1 HOJA CONSOLIDADA)
    // =========================================================================

    private function buildResumenEjecutivoData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');

        $pagosQ = CreditoMovimiento::where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);
        $empenosQ = CreditoPrendario::whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                        $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                    });
            });
        $ventasQ = Venta::whereNotIn('estado', ['cancelada', 'anulada'])
            ->whereDate('fecha_venta', '>=', $fechaInicio)
            ->whereDate('fecha_venta', '<=', $fechaFin);
        $comprasQ = Compra::whereNotIn('estado', ['anulada', 'cancelada'])
            ->whereDate('created_at', '>=', $fechaInicio)
            ->whereDate('created_at', '<=', $fechaFin);
        $gastosQ = OtroGastoMovimiento::where('estado', '!=', 'anulado')
            ->whereDate('fecha', '>=', $fechaInicio)
            ->whereDate('fecha', '<=', $fechaFin);

        if ($sucursalId && $sucursalId !== 'todas') {
            $sid = (int) $sucursalId;
            $pagosQ->where('sucursal_id', $sid);
            $empenosQ->where('sucursal_id', $sid);
            $ventasQ->where('sucursal_id', $sid);
            $comprasQ->where('sucursal_id', $sid);
            $gastosQ->where('sucursal_id', $sid);
        }

        $pagos = $pagosQ->get();
        $empenos = $empenosQ->get();
        $ventas = $ventasQ->get();
        $compras = $comprasQ->get();
        $gastos = $gastosQ->get();

        $cobrosCapital = round((float) $pagos->sum('capital'), 2);
        $cobrosInteres = round((float) $pagos->sum('interes'), 2);
        $cobrosMora = round((float) $pagos->sum('mora'), 2);
        $cobrosOtros = round((float) $pagos->sum('otros_cargos'), 2);
        $totalCobros = round((float) $pagos->sum('monto_total'), 2);
        $totalVentas = round((float) $ventas->sum('total_pagado'), 2);

        $totalEmpenos = round((float) $empenos->sum(fn ($c) => (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0)), 2);
        $totalCompras = round((float) $compras->sum('monto_pagado'), 2);
        $totalGastos = round((float) $gastos->where('tipo', 'egreso')->sum('monto'), 2);
        $otrosIngresos = round((float) $gastos->where('tipo', 'ingreso')->sum('monto'), 2);

        $totalEntradas = round($totalCobros + $totalVentas + $otrosIngresos, 2);
        $totalSalidas = round($totalEmpenos + $totalCompras + $totalGastos, 2);
        $flujoNeto = round($totalEntradas - $totalSalidas, 2);

        $rubros = [
            ['rubro' => 'Cobros de Empeños — Capital Recuperado', 'tipo' => 'Entrada (+)', 'cantidad' => $pagos->where('capital', '>', 0)->count(), 'monto' => $cobrosCapital],
            ['rubro' => 'Cobros de Empeños — Intereses / Refrendos', 'tipo' => 'Entrada (+)', 'cantidad' => $pagos->where('interes', '>', 0)->count(), 'monto' => $cobrosInteres],
            ['rubro' => 'Cobros de Empeños — Mora y Otros Cargos', 'tipo' => 'Entrada (+)', 'cantidad' => $pagos->where('mora', '>', 0)->count(), 'monto' => round($cobrosMora + $cobrosOtros, 2)],
            ['rubro' => 'Ventas de Prendas (Cobrado)', 'tipo' => 'Entrada (+)', 'cantidad' => $ventas->count(), 'monto' => $totalVentas],
            ['rubro' => 'Otros Ingresos', 'tipo' => 'Entrada (+)', 'cantidad' => $gastos->where('tipo', 'ingreso')->count(), 'monto' => $otrosIngresos],
            ['rubro' => 'Empeños Otorgados (Desembolsos)', 'tipo' => 'Salida (-)', 'cantidad' => $empenos->count(), 'monto' => $totalEmpenos],
            ['rubro' => 'Compras Directas de Prendas', 'tipo' => 'Salida (-)', 'cantidad' => $compras->count(), 'monto' => $totalCompras],
            ['rubro' => 'Gastos Operativos', 'tipo' => 'Salida (-)', 'cantidad' => $gastos->where('tipo', 'egreso')->count(), 'monto' => $totalGastos],
        ];

        $estadisticas = [
            'total_entradas' => $totalEntradas,
            'total_salidas' => $totalSalidas,
            'flujo_neto' => $flujoNeto,
            'total_cobros_empenos' => $totalCobros,
            'total_empenos_otorgados' => $totalEmpenos,
        ];

        return compact('rubros', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaResumenEjecutivo(Request $request)
    {
        $data = $this->buildResumenEjecutivoData($request);
        return response()->json([
            'success' => true,
            'data' => $data['rubros'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFResumenEjecutivo(Request $request)
    {
        $data = $this->buildResumenEjecutivoData($request);
        $headers = ['#', 'Concepto / Rubro', 'Naturaleza', 'Operaciones', 'Monto'];
        $rows = [];
        foreach ($data['rubros'] as $idx => $r) {
            $rows[] = [
                $idx + 1,
                $r['rubro'],
                $r['tipo'],
                $r['cantidad'],
                'Q ' . number_format($r['monto'], 2),
            ];
        }
        $kpis = [
            'Total Entradas (+)' => 'Q ' . number_format($data['estadisticas']['total_entradas'], 2),
            'Total Salidas (-)' => 'Q ' . number_format($data['estadisticas']['total_salidas'], 2),
            'Flujo Neto Operativo' => 'Q ' . number_format($data['estadisticas']['flujo_neto'], 2),
        ];

        return $this->renderTablaPDF(
            'Resumen Ejecutivo / Cuadre Operativo Diario',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'resumen-ejecutivo-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [4]
        );
    }

    public function generarExcelResumenEjecutivo(Request $request)
    {
        $data = $this->buildResumenEjecutivoData($request);
        $headers = ['Concepto / Rubro', 'Naturaleza', 'Operaciones', 'Monto'];
        $rows = array_map(fn ($r) => [
            $r['rubro'], $r['tipo'], $r['cantidad'], number_format($r['monto'], 2, '.', ''),
        ], $data['rubros']);
        $rows[] = ['TOTAL ENTRADAS (+)', '', '', number_format($data['estadisticas']['total_entradas'], 2, '.', '')];
        $rows[] = ['TOTAL SALIDAS (-)', '', '', number_format($data['estadisticas']['total_salidas'], 2, '.', '')];
        $rows[] = ['FLUJO NETO OPERATIVO', '', '', number_format($data['estadisticas']['flujo_neto'], 2, '.', '')];

        return $this->streamCsv('Resumen_Ejecutivo_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.csv', $headers, $rows);
    }

    // =========================================================================
    // HELPERS COMUNES PHP (DomPDF + CSV UTF-8)
    // =========================================================================

    private function renderTablaPDF(
        string $titulo,
        string $subtitulo,
        array $kpis,
        array $headers,
        array $rows,
        string $fileName,
        array $rightAlignCols = []
    ) {
        $empresa = env('EMPRESA_NOMBRE', 'Sistema de Gestión de Empeños');
        $usuario = Auth::user()?->name ?? 'Sistema';
        $generado = now()->format('d/m/Y H:i');

        $kpisHtml = '';
        foreach ($kpis as $label => $val) {
            $kpisHtml .= '<td><strong>' . e($label) . ':</strong> ' . e((string) $val) . '</td>';
        }

        $ths = '';
        foreach ($headers as $i => $h) {
            $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
            $ths .= '<th style="' . $align . '">' . e($h) . '</th>';
        }

        $tbody = '';
        foreach ($rows as $row) {
            $tbody .= '<tr>';
            foreach ($row as $i => $cell) {
                $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
                $tbody .= '<td style="' . $align . '">' . e((string) $cell) . '</td>';
            }
            $tbody .= '</tr>';
        }
        if ($tbody === '') {
            $tbody = '<tr><td colspan="' . count($headers) . '" style="text-align:center;padding:16px;color:#666;">Sin registros para los filtros seleccionados.</td></tr>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111;}'
            . 'h2{margin:0 0 4px 0;font-size:14px;} .meta{color:#555;margin-bottom:10px;font-size:9px;}'
            . '.kpis{width:100%;border-collapse:collapse;margin-bottom:12px;}'
            . '.kpis td{border:1px solid #ddd;padding:6px 8px;background:#f8fafc;}'
            . 'table.data{width:100%;border-collapse:collapse;}'
            . 'table.data th{background:#1e293b;color:#fff;padding:5px;font-size:8.5px;}'
            . 'table.data td{border-bottom:1px solid #e2e8f0;padding:4px 5px;}'
            . '</style></head><body>'
            . '<h2>' . e($empresa) . ' — ' . e($titulo) . '</h2>'
            . '<div class="meta">' . e($subtitulo) . ' | Generado por: ' . e($usuario) . ' | ' . e($generado) . '</div>'
            . '<table class="kpis"><tr>' . $kpisHtml . '</tr></table>'
            . '<table class="data"><thead><tr>' . $ths . '</tr></thead><tbody>' . $tbody . '</tbody></table>'
            . '</body></html>';

        return Pdf::loadHTML($html)->setPaper('A4', 'landscape')->download($fileName);
    }

    private function streamCsv(string $fileName, array $headers, array $rows)
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
