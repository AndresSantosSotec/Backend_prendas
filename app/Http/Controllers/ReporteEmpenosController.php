<?php

namespace App\Http\Controllers;

use App\Exports\ReporteTablaExport;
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
use Maatwebsite\Excel\Facades\Excel;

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
        $categoriaId = $request->input('categoria_id');
        $buscar = trim((string) $request->input('buscar', ''));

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

        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_credito', 'like', $like)
                    ->orWhereHas('cliente', function ($qcl) use ($like) {
                        $qcl->where('nombres', 'like', $like)
                            ->orWhere('apellidos', 'like', $like)
                            ->orWhere('codigo_cliente', 'like', $like);
                    })
                    ->orWhereHas('prendas', fn ($qp) => $qp->where('descripcion', 'like', $like)->orWhere('codigo_prenda', 'like', $like));
            });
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

        $totales = [
            '', '', 'TOTALES', $data['estadisticas']['total_contratos'] . ' contratos', '', '', '', '',
            'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
            'Q ' . number_format($data['estadisticas']['total_prestado'], 2),
        ];

        return $this->renderTablaPDF(
            'Reporte de Empeños Diarios (Colocación)',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'reporte-empenos-diarios-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [8, 9],
            $totales
        );
    }

    public function generarExcelEmpenosDiarios(Request $request)
    {
        $data = $this->buildEmpenosDiariosData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Fecha', 'No. Crédito', 'Cliente', 'Código Cliente', 'Categoría', 'Prendas', 'Tasa %', 'Tipo Interés', 'Plazo (días)', 'Vencimiento', 'Estado', 'Avalúo', 'Monto Prestado', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha'], $it['numero_credito'], $it['cliente'], $it['cliente_codigo'],
            $it['categoria'], $it['prendas'], (float) ($it['tasa_interes'] ?? 0), $it['tipo_interes'],
            (int) ($it['plazo_dias'] ?? 0), $it['fecha_vencimiento'], $it['estado'],
            (float) ($it['valor_tasacion'] ?? 0),
            (float) ($it['monto_prestado'] ?? 0),
            $it['sucursal'],
        ], $data['items']);

        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_contratos'] . ' contratos', '', '', '', '', '', '', '', '', '',
            (float) ($data['estadisticas']['total_avaluo'] ?? 0),
            (float) ($data['estadisticas']['total_prestado'] ?? 0),
            '',
        ]];

        $kpis = [
            'Total Contratos' => (int) ($data['estadisticas']['total_contratos'] ?? 0),
            'Total Avalúo' => (float) ($data['estadisticas']['total_avaluo'] ?? 0),
            'Total Desembolsado' => (float) ($data['estadisticas']['total_prestado'] ?? 0),
            'Préstamo Promedio' => (float) ($data['estadisticas']['promedio_prestamo'] ?? 0),
        ];

        $fileName = 'Reporte_Empenos_Diarios_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx';

        return Excel::download(
            new ReporteTablaExport(
                'Empeños Diarios',
                'Reporte de Empeños Diarios (Colocación)',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [11, 12],
                [6],
                $usuario
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 2. CONTRATOS VENCIDOS Y PRÓXIMOS A REMATE / ENAJENACIÓN
    // =========================================================================

    private function buildVencidosData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $diasEnajenacion = (int) ($request->input('dias_enajenacion') ?: 14);
        $categoriaId = $request->input('categoria_id');
        $soloRemate = (string) $request->input('solo_remate', 'todos');
        $buscar = trim((string) $request->input('buscar', ''));
        $hoy = Carbon::now()->startOfDay();

        $query = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '<', $hoy->toDateString());

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_credito', 'like', $like)
                    ->orWhereHas('cliente', function ($qcl) use ($like) {
                        $qcl->where('nombres', 'like', $like)
                            ->orWhere('apellidos', 'like', $like)
                            ->orWhere('telefono', 'like', $like);
                    })
                    ->orWhereHas('prendas', fn ($qp) => $qp->where('descripcion', 'like', $like)->orWhere('codigo_prenda', 'like', $like));
            });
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

        if ($soloRemate === 'listos') {
            $items = array_values(array_filter($items, fn ($i) => $i['listo_remate']));
        } elseif ($soloRemate === 'en_atraso') {
            $items = array_values(array_filter($items, fn ($i) => !$i['listo_remate']));
        }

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

        $totales = [
            '', 'TOTALES', $data['estadisticas']['total_vencidos'] . ' vencidos', '', '', '', '',
            'Q ' . number_format($data['estadisticas']['capital_en_riesgo'], 2),
            'Q ' . number_format($data['estadisticas']['interes_acumulado'], 2),
            'Q ' . number_format($data['estadisticas']['total_adeudado'], 2),
            $data['estadisticas']['listos_remate'] . ' remate',
        ];

        return $this->renderTablaPDF(
            'Reporte de Contratos Vencidos y Próximos a Remate',
            'Corte al ' . now()->format('d/m/Y') . " | Regla enajenación: {$data['diasEnajenacion']} días",
            $kpis,
            $headers,
            $rows,
            'reporte-vencidos-remate-' . now()->format('Y-m-d') . '.pdf',
            [7, 8, 9],
            $totales
        );
    }

    public function generarExcelVencidos(Request $request)
    {
        $data = $this->buildVencidosData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['No. Crédito', 'Cliente', 'Teléfono', 'Prendas', 'Fecha Vencimiento', 'Días Atraso', 'Capital Pendiente', 'Interés Pendiente', 'Mora Pendiente', 'Total Adeudado', 'Estado Remate', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['numero_credito'], $it['cliente'], $it['telefono'], $it['prendas'],
            $it['fecha_vencimiento'], (int) ($it['dias_atraso'] ?? 0),
            (float) ($it['capital_pendiente'] ?? 0),
            (float) ($it['interes_pendiente'] ?? 0),
            (float) ($it['mora_pendiente'] ?? 0),
            (float) ($it['total_adeudado'] ?? 0),
            $it['estado_remate'], $it['sucursal'],
        ], $data['items']);

        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_vencidos'] . ' vencidos', '', '', '', '',
            (float) ($data['estadisticas']['capital_en_riesgo'] ?? 0),
            (float) ($data['estadisticas']['interes_acumulado'] ?? 0),
            0.0,
            (float) ($data['estadisticas']['total_adeudado'] ?? 0),
            $data['estadisticas']['listos_remate'] . ' para remate', '',
        ]];

        $kpis = [
            'Créditos Vencidos' => (int) ($data['estadisticas']['total_vencidos'] ?? 0),
            'Listos para Remate' => (int) ($data['estadisticas']['listos_remate'] ?? 0),
            'Capital en Riesgo' => (float) ($data['estadisticas']['capital_en_riesgo'] ?? 0),
            'Total Adeudado' => (float) ($data['estadisticas']['total_adeudado'] ?? 0),
        ];

        $fileName = 'Reporte_Vencidos_Remate_' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(
            new ReporteTablaExport(
                'Vencidos y Remate',
                'Reporte de Contratos Vencidos y Próximos a Remate',
                'Corte al ' . now()->format('d/m/Y') . " | Regla enajenación: {$data['diasEnajenacion']} días",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8, 9],
                [],
                $usuario
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 3. INVENTARIO DE PRENDAS EN CUSTODIA (BODEGA)
    // =========================================================================

    private function buildCustodiaData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $categoriaId = $request->input('categoria_id');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = Prenda::with(['categoriaProducto', 'creditoPrendario.cliente', 'sucursal'])
            ->where('estado', 'en_custodia');

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        if ($categoriaId && $categoriaId !== 'todas') {
            $query->where('categoria_producto_id', (int) $categoriaId);
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('codigo_prenda', 'like', $like)
                    ->orWhere('descripcion', 'like', $like)
                    ->orWhere('ubicacion_fisica', 'like', $like)
                    ->orWhere('seccion', 'like', $like)
                    ->orWhereHas('creditoPrendario', function ($qc) use ($like) {
                        $qc->where('numero_credito', 'like', $like)
                            ->orWhereHas('cliente', function ($qcl) use ($like) {
                                $qcl->where('nombres', 'like', $like)
                                    ->orWhere('apellidos', 'like', $like);
                            });
                    });
            });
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

        $totales = [
            '', 'TOTALES', $data['estadisticas']['total_prendas'] . ' prendas', '', '', '', '', '',
            'Q ' . number_format($data['estadisticas']['total_costo_prestamo'], 2),
            'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
        ];

        return $this->renderTablaPDF(
            'Inventario de Prendas en Custodia (Bodega)',
            'Corte al ' . now()->format('d/m/Y'),
            $kpis,
            $headers,
            $rows,
            'inventario-prendas-custodia-' . now()->format('Y-m-d') . '.pdf',
            [8, 9],
            $totales
        );
    }

    public function generarExcelCustodia(Request $request)
    {
        $data = $this->buildCustodiaData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Código Prenda', 'No. Crédito', 'Cliente', 'Categoría', 'Descripción', 'Ubicación', 'Fecha Ingreso', 'Costo / Préstamo', 'Avalúo', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['codigo_prenda'], $it['numero_credito'], $it['cliente'], $it['categoria'],
            $it['descripcion'], $it['ubicacion'], $it['fecha_ingreso'],
            (float) ($it['valor_prestamo'] ?? 0),
            (float) ($it['valor_tasacion'] ?? 0),
            $it['sucursal'],
        ], $data['items']);

        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_prendas'] . ' prendas', '', '', '', '', '',
            (float) ($data['estadisticas']['total_costo_prestamo'] ?? 0),
            (float) ($data['estadisticas']['total_avaluo'] ?? 0),
            '',
        ]];

        $kpis = [
            'Prendas en Custodia' => (int) ($data['estadisticas']['total_prendas'] ?? 0),
            'Total Costo / Préstamo' => (float) ($data['estadisticas']['total_costo_prestamo'] ?? 0),
            'Total Avalúo' => (float) ($data['estadisticas']['total_avaluo'] ?? 0),
        ];

        $fileName = 'Inventario_Prendas_Custodia_' . now()->format('Y-m-d') . '.xlsx';

        return Excel::download(
            new ReporteTablaExport(
                'Prendas en Custodia',
                'Inventario de Prendas en Custodia (Bodega)',
                'Corte al ' . now()->format('d/m/Y'),
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [7, 8],
                [],
                $usuario
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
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

        $totales = [
            '', 'FLUJO NETO OPERATIVO (Entradas - Salidas)', '', '',
            'Q ' . number_format($data['estadisticas']['flujo_neto'], 2),
        ];

        return $this->renderTablaPDF(
            'Resumen Ejecutivo / Cuadre Operativo Diario',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'resumen-ejecutivo-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [4],
            $totales
        );
    }

    public function generarExcelResumenEjecutivo(Request $request)
    {
        $data = $this->buildResumenEjecutivoData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Concepto / Rubro', 'Naturaleza', 'Operaciones', 'Monto'];
        $rows = array_map(fn ($r) => [
            $r['rubro'], $r['tipo'], (int) ($r['cantidad'] ?? 0), (float) ($r['monto'] ?? 0),
        ], $data['rubros']);

        $summaryRows = [
            ['TOTAL ENTRADAS (+)', '', '', (float) ($data['estadisticas']['total_entradas'] ?? 0)],
            ['TOTAL SALIDAS (-)', '', '', (float) ($data['estadisticas']['total_salidas'] ?? 0)],
            ['FLUJO NETO OPERATIVO', '', '', (float) ($data['estadisticas']['flujo_neto'] ?? 0)],
        ];

        $kpis = [
            'Total Entradas' => (float) ($data['estadisticas']['total_entradas'] ?? 0),
            'Total Salidas' => (float) ($data['estadisticas']['total_salidas'] ?? 0),
        ];

        $fileName = 'Resumen_Ejecutivo_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx';

        return Excel::download(
            new ReporteTablaExport(
                'Resumen Ejecutivo',
                'Resumen Ejecutivo / Cuadre Operativo Diario',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [3],
                [],
                $usuario
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 5. REFRENDOS / RENOVACIONES DEL PERÍODO
    // =========================================================================

    private function buildRefrendosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $formaPago = $request->input('forma_pago');
        $categoriaId = $request->input('categoria_id');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = CreditoMovimiento::with(['creditoPrendario.cliente', 'creditoPrendario.prendas.categoriaProducto', 'usuario', 'sucursal'])
            ->where('estado', 'activo')
            ->where('tipo_movimiento', 'renovacion')
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }
        if ($formaPago && $formaPago !== 'todas') {
            $query->where('forma_pago', $formaPago);
        }
        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('creditoPrendario.prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }
        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_movimiento', 'like', $like)
                    ->orWhereHas('creditoPrendario', function ($qc) use ($like) {
                        $qc->where('numero_credito', 'like', $like)
                            ->orWhereHas('cliente', fn ($qcl) => $qcl->where('nombres', 'like', $like)->orWhere('apellidos', 'like', $like));
                    })
                    ->orWhereHas('usuario', fn ($qu) => $qu->where('name', 'like', $like));
            });
        }

        $movs = $query->orderByDesc('fecha_movimiento')->orderByDesc('id')->get();

        $items = $movs->map(function (CreditoMovimiento $m) {
            $credito = $m->creditoPrendario;
            $cliente = $credito?->cliente;
            $categorias = $credito?->prendas?->map(fn ($p) => $p->categoriaProducto?->nombre)->filter()->unique()->implode(', ') ?: '—';

            return [
                'id' => $m->id,
                'fecha_registro' => $m->fecha_registro ? Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
                'numero_credito' => $credito?->numero_credito ?? '—',
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'categoria' => $categorias,
                'forma_pago' => ucfirst((string) ($m->forma_pago ?? 'efectivo')),
                'interes' => round((float) $m->interes, 2),
                'mora' => round((float) $m->mora, 2),
                'monto_total' => round((float) $m->monto_total, 2),
                'fecha_vencimiento' => $credito?->fecha_vencimiento ? Carbon::parse($credito->fecha_vencimiento)->format('d/m/Y') : '—',
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_refrendos' => count($items),
            'total_interes' => round(array_sum(array_column($items, 'interes')), 2),
            'total_mora' => round(array_sum(array_column($items, 'mora')), 2),
            'total_recaudado' => round(array_sum(array_column($items, 'monto_total')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaRefrendos(Request $request)
    {
        $data = $this->buildRefrendosData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFRefrendos(Request $request)
    {
        $data = $this->buildRefrendosData($request);
        $headers = ['#', 'Fecha / Hora', 'No. Crédito', 'Cliente', 'Categoría', 'Forma Pago', 'Interés', 'Mora', 'Total Pagado', 'Nuevo Venc.', 'Cajero'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['fecha_registro'], $it['numero_credito'], $it['cliente'],
                $it['categoria'], $it['forma_pago'],
                'Q ' . number_format($it['interes'], 2),
                'Q ' . number_format($it['mora'], 2),
                'Q ' . number_format($it['monto_total'], 2),
                $it['fecha_vencimiento'], $it['cajero'],
            ];
        }
        $kpis = [
            'Total Refrendos' => $data['estadisticas']['total_refrendos'],
            'Intereses' => 'Q ' . number_format($data['estadisticas']['total_interes'], 2),
            'Mora' => 'Q ' . number_format($data['estadisticas']['total_mora'], 2),
            'Total Recaudado' => 'Q ' . number_format($data['estadisticas']['total_recaudado'], 2),
        ];
        $totales = [
            '', '', 'TOTALES', $data['estadisticas']['total_refrendos'] . ' refrendos', '', '',
            'Q ' . number_format($data['estadisticas']['total_interes'], 2),
            'Q ' . number_format($data['estadisticas']['total_mora'], 2),
            'Q ' . number_format($data['estadisticas']['total_recaudado'], 2),
            '', '',
        ];

        return $this->renderTablaPDF(
            'Reporte de Refrendos y Renovaciones',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'reporte-refrendos-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [6, 7, 8],
            $totales
        );
    }

    public function generarExcelRefrendos(Request $request)
    {
        $data = $this->buildRefrendosData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Fecha / Hora', 'No. Crédito', 'Cliente', 'Categoría', 'Forma Pago', 'Interés', 'Mora', 'Total Pagado', 'Nuevo Vencimiento', 'Cajero', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha_registro'], $it['numero_credito'], $it['cliente'], $it['categoria'],
            $it['forma_pago'], (float) $it['interes'], (float) $it['mora'], (float) $it['monto_total'],
            $it['fecha_vencimiento'], $it['cajero'], $it['sucursal'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_refrendos'] . ' refrendos', '', '', '',
            (float) $data['estadisticas']['total_interes'],
            (float) $data['estadisticas']['total_mora'],
            (float) $data['estadisticas']['total_recaudado'],
            '', '', '',
        ]];
        $kpis = [
            'Total Refrendos' => (int) $data['estadisticas']['total_refrendos'],
            'Intereses' => (float) $data['estadisticas']['total_interes'],
            'Mora' => (float) $data['estadisticas']['total_mora'],
            'Total Recaudado' => (float) $data['estadisticas']['total_recaudado'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Refrendos',
                'Reporte de Refrendos y Renovaciones',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [5, 6, 7],
                [],
                $usuario
            ),
            'Reporte_Refrendos_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 6. DESEMPEÑOS / LIQUIDACIONES (PRENDAS RECUPERADAS)
    // =========================================================================

    private function buildDesempenosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $formaPago = $request->input('forma_pago');
        $categoriaId = $request->input('categoria_id');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = CreditoMovimiento::with(['creditoPrendario.cliente', 'creditoPrendario.prendas.categoriaProducto', 'usuario', 'sucursal'])
            ->where('estado', 'activo')
            ->where('tipo_movimiento', 'pago_total')
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }
        if ($formaPago && $formaPago !== 'todas') {
            $query->where('forma_pago', $formaPago);
        }
        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('creditoPrendario.prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }
        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_movimiento', 'like', $like)
                    ->orWhereHas('creditoPrendario', function ($qc) use ($like) {
                        $qc->where('numero_credito', 'like', $like)
                            ->orWhereHas('cliente', fn ($qcl) => $qcl->where('nombres', 'like', $like)->orWhere('apellidos', 'like', $like))
                            ->orWhereHas('prendas', fn ($qp) => $qp->where('descripcion', 'like', $like));
                    });
            });
        }

        $movs = $query->orderByDesc('fecha_movimiento')->orderByDesc('id')->get();

        $items = $movs->map(function (CreditoMovimiento $m) {
            $credito = $m->creditoPrendario;
            $cliente = $credito?->cliente;
            $prendas = $credito?->prendas?->map(fn ($p) => trim((string) $p->descripcion))->filter()->implode(' | ') ?: '—';
            $categorias = $credito?->prendas?->map(fn ($p) => $p->categoriaProducto?->nombre)->filter()->unique()->implode(', ') ?: '—';

            return [
                'id' => $m->id,
                'fecha_registro' => $m->fecha_registro ? Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
                'numero_credito' => $credito?->numero_credito ?? '—',
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'categoria' => $categorias,
                'prendas' => $prendas,
                'forma_pago' => ucfirst((string) ($m->forma_pago ?? 'efectivo')),
                'capital' => round((float) $m->capital, 2),
                'interes' => round((float) $m->interes, 2),
                'mora' => round((float) $m->mora, 2),
                'monto_total' => round((float) $m->monto_total, 2),
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_desempenos' => count($items),
            'total_capital' => round(array_sum(array_column($items, 'capital')), 2),
            'total_interes' => round(array_sum(array_column($items, 'interes')), 2),
            'total_mora' => round(array_sum(array_column($items, 'mora')), 2),
            'total_recaudado' => round(array_sum(array_column($items, 'monto_total')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaDesempenos(Request $request)
    {
        $data = $this->buildDesempenosData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFDesempenos(Request $request)
    {
        $data = $this->buildDesempenosData($request);
        $headers = ['#', 'Fecha / Hora', 'No. Crédito', 'Cliente', 'Prenda(s)', 'Forma Pago', 'Capital', 'Interés', 'Mora', 'Total', 'Cajero'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['fecha_registro'], $it['numero_credito'], $it['cliente'],
                mb_strimwidth($it['prendas'], 0, 42, '...'), $it['forma_pago'],
                'Q ' . number_format($it['capital'], 2),
                'Q ' . number_format($it['interes'], 2),
                'Q ' . number_format($it['mora'], 2),
                'Q ' . number_format($it['monto_total'], 2),
                $it['cajero'],
            ];
        }
        $kpis = [
            'Desempeños' => $data['estadisticas']['total_desempenos'],
            'Capital Recuperado' => 'Q ' . number_format($data['estadisticas']['total_capital'], 2),
            'Interés Ganado' => 'Q ' . number_format($data['estadisticas']['total_interes'], 2),
            'Total Cobrado' => 'Q ' . number_format($data['estadisticas']['total_recaudado'], 2),
        ];
        $totales = [
            '', '', 'TOTALES', $data['estadisticas']['total_desempenos'] . ' liquidaciones', '', '',
            'Q ' . number_format($data['estadisticas']['total_capital'], 2),
            'Q ' . number_format($data['estadisticas']['total_interes'], 2),
            'Q ' . number_format($data['estadisticas']['total_mora'], 2),
            'Q ' . number_format($data['estadisticas']['total_recaudado'], 2),
            '',
        ];

        return $this->renderTablaPDF(
            'Reporte de Desempeños y Liquidaciones',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'reporte-desempenos-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [6, 7, 8, 9],
            $totales
        );
    }

    public function generarExcelDesempenos(Request $request)
    {
        $data = $this->buildDesempenosData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Fecha / Hora', 'No. Crédito', 'Cliente', 'Categoría', 'Prenda(s) Devueltas', 'Forma Pago', 'Capital', 'Interés', 'Mora', 'Total Cobrado', 'Cajero', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha_registro'], $it['numero_credito'], $it['cliente'], $it['categoria'],
            $it['prendas'], $it['forma_pago'],
            (float) $it['capital'], (float) $it['interes'], (float) $it['mora'], (float) $it['monto_total'],
            $it['cajero'], $it['sucursal'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_desempenos'] . ' liquidaciones', '', '', '', '',
            (float) $data['estadisticas']['total_capital'],
            (float) $data['estadisticas']['total_interes'],
            (float) $data['estadisticas']['total_mora'],
            (float) $data['estadisticas']['total_recaudado'],
            '', '',
        ]];
        $kpis = [
            'Total Desempeños' => (int) $data['estadisticas']['total_desempenos'],
            'Capital Recuperado' => (float) $data['estadisticas']['total_capital'],
            'Interés Ganado' => (float) $data['estadisticas']['total_interes'],
            'Total Cobrado' => (float) $data['estadisticas']['total_recaudado'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Desempeños',
                'Reporte de Desempeños y Liquidaciones',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8, 9],
                [],
                $usuario
            ),
            'Reporte_Desempenos_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 7. RENTABILIDAD E INGRESOS POR CATEGORÍA DE PRENDA
    // =========================================================================

    private function buildRentabilidadCategoriaData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');

        $empenosQ = CreditoPrendario::with(['prendas.categoriaProducto'])
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                        $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                    });
            });

        $pagosQ = CreditoMovimiento::with(['creditoPrendario.prendas.categoriaProducto'])
            ->where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId && $sucursalId !== 'todas') {
            $empenosQ->where('sucursal_id', (int) $sucursalId);
            $pagosQ->where('sucursal_id', (int) $sucursalId);
        }

        $grupos = [];
        $ensure = function (string $cat) use (&$grupos) {
            if (!isset($grupos[$cat])) {
                $grupos[$cat] = [
                    'categoria' => $cat,
                    'contratos' => 0,
                    'capital_colocado' => 0.0,
                    'capital_recuperado' => 0.0,
                    'interes_cobrado' => 0.0,
                    'mora_cobrada' => 0.0,
                    'total_ingresos' => 0.0,
                    'rendimiento_pct' => 0.0,
                ];
            }
        };

        foreach ($empenosQ->get() as $c) {
            $cat = $c->prendas->first()?->categoriaProducto?->nombre ?? 'Sin Categoría';
            $ensure($cat);
            $grupos[$cat]['contratos']++;
            $grupos[$cat]['capital_colocado'] += (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0);
        }

        foreach ($pagosQ->get() as $m) {
            $cat = $m->creditoPrendario?->prendas?->first()?->categoriaProducto?->nombre ?? 'Sin Categoría';
            $ensure($cat);
            $grupos[$cat]['capital_recuperado'] += (float) $m->capital;
            $grupos[$cat]['interes_cobrado'] += (float) $m->interes;
            $grupos[$cat]['mora_cobrada'] += (float) $m->mora;
        }

        $items = [];
        foreach ($grupos as $g) {
            $ingresos = $g['interes_cobrado'] + $g['mora_cobrada'];
            $base = $g['capital_colocado'] > 0 ? $g['capital_colocado'] : $g['capital_recuperado'];
            $pct = $base > 0 ? ($ingresos / $base) * 100 : 0.0;
            $items[] = [
                'categoria' => $g['categoria'],
                'contratos' => $g['contratos'],
                'capital_colocado' => round($g['capital_colocado'], 2),
                'capital_recuperado' => round($g['capital_recuperado'], 2),
                'interes_cobrado' => round($g['interes_cobrado'], 2),
                'mora_cobrada' => round($g['mora_cobrada'], 2),
                'total_ingresos' => round($ingresos, 2),
                'rendimiento_pct' => round($pct, 2),
            ];
        }

        usort($items, fn ($a, $b) => $b['total_ingresos'] <=> $a['total_ingresos']);

        $estadisticas = [
            'total_categorias' => count($items),
            'total_colocado' => round(array_sum(array_column($items, 'capital_colocado')), 2),
            'total_recuperado' => round(array_sum(array_column($items, 'capital_recuperado')), 2),
            'total_ingresos' => round(array_sum(array_column($items, 'total_ingresos')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaRentabilidadCategoria(Request $request)
    {
        $data = $this->buildRentabilidadCategoriaData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFRentabilidadCategoria(Request $request)
    {
        $data = $this->buildRentabilidadCategoriaData($request);
        $headers = ['#', 'Categoría', 'Contratos', 'Capital Colocado', 'Capital Recuperado', 'Intereses', 'Mora', 'Total Ingresos', 'Rendimiento %'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['categoria'], $it['contratos'],
                'Q ' . number_format($it['capital_colocado'], 2),
                'Q ' . number_format($it['capital_recuperado'], 2),
                'Q ' . number_format($it['interes_cobrado'], 2),
                'Q ' . number_format($it['mora_cobrada'], 2),
                'Q ' . number_format($it['total_ingresos'], 2),
                number_format($it['rendimiento_pct'], 2) . '%',
            ];
        }
        $kpis = [
            'Categorías Activas' => $data['estadisticas']['total_categorias'],
            'Capital Colocado' => 'Q ' . number_format($data['estadisticas']['total_colocado'], 2),
            'Capital Recuperado' => 'Q ' . number_format($data['estadisticas']['total_recuperado'], 2),
            'Ingresos (Int + Mora)' => 'Q ' . number_format($data['estadisticas']['total_ingresos'], 2),
        ];
        $totales = [
            '', 'TOTALES', array_sum(array_column($data['items'], 'contratos')),
            'Q ' . number_format($data['estadisticas']['total_colocado'], 2),
            'Q ' . number_format($data['estadisticas']['total_recuperado'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'interes_cobrado')), 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'mora_cobrada')), 2),
            'Q ' . number_format($data['estadisticas']['total_ingresos'], 2),
            '',
        ];

        return $this->renderTablaPDF(
            'Rentabilidad e Ingresos por Categoría',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'rentabilidad-categoria-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [2, 3, 4, 5, 6, 7, 8],
            $totales
        );
    }

    public function generarExcelRentabilidadCategoria(Request $request)
    {
        $data = $this->buildRentabilidadCategoriaData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Categoría', 'Contratos', 'Capital Colocado', 'Capital Recuperado', 'Intereses Cobrados', 'Mora Cobrada', 'Total Ingresos', 'Rendimiento %'];
        $rows = array_map(fn ($it) => [
            $it['categoria'], (int) $it['contratos'],
            (float) $it['capital_colocado'], (float) $it['capital_recuperado'],
            (float) $it['interes_cobrado'], (float) $it['mora_cobrada'],
            (float) $it['total_ingresos'], (float) $it['rendimiento_pct'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', array_sum(array_column($data['items'], 'contratos')),
            (float) $data['estadisticas']['total_colocado'],
            (float) $data['estadisticas']['total_recuperado'],
            round(array_sum(array_column($data['items'], 'interes_cobrado')), 2),
            round(array_sum(array_column($data['items'], 'mora_cobrada')), 2),
            (float) $data['estadisticas']['total_ingresos'],
            '',
        ]];
        $kpis = [
            'Categorías' => (int) $data['estadisticas']['total_categorias'],
            'Capital Colocado' => (float) $data['estadisticas']['total_colocado'],
            'Capital Recuperado' => (float) $data['estadisticas']['total_recuperado'],
            'Total Ingresos' => (float) $data['estadisticas']['total_ingresos'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Rentabilidad Categoría',
                'Rentabilidad e Ingresos por Categoría',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [2, 3, 4, 5, 6],
                [7],
                $usuario
            ),
            'Rentabilidad_Categoria_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 8. ARQUEO Y MOVIMIENTOS POR CAJERO
    // =========================================================================

    private function buildArqueoCajeroData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');

        $pagosQ = CreditoMovimiento::with(['usuario'])
            ->where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        $empenosQ = CreditoPrendario::with(['cajero', 'tasador'])
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                        $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                    });
            });

        if ($sucursalId && $sucursalId !== 'todas') {
            $pagosQ->where('sucursal_id', (int) $sucursalId);
            $empenosQ->where('sucursal_id', (int) $sucursalId);
        }

        $cajeros = [];
        $ensure = function (string $nombre) use (&$cajeros) {
            if (!isset($cajeros[$nombre])) {
                $cajeros[$nombre] = [
                    'cajero' => $nombre,
                    'num_cobros' => 0,
                    'cobros_efectivo' => 0.0,
                    'cobros_banco' => 0.0,
                    'cobros_otros' => 0.0,
                    'total_cobrado' => 0.0,
                    'num_empenos' => 0,
                    'total_desembolsado' => 0.0,
                    'neto_caja' => 0.0,
                ];
            }
        };

        foreach ($pagosQ->get() as $m) {
            $nombre = $m->usuario?->name ?? 'Sistema';
            $ensure($nombre);
            $monto = (float) $m->monto_total;
            $fp = strtolower((string) ($m->forma_pago ?? 'efectivo'));
            $cajeros[$nombre]['num_cobros']++;
            $cajeros[$nombre]['total_cobrado'] += $monto;
            if ($fp === 'efectivo') {
                $cajeros[$nombre]['cobros_efectivo'] += $monto;
            } elseif (in_array($fp, ['transferencia', 'deposito_bancario', 'deposito'], true)) {
                $cajeros[$nombre]['cobros_banco'] += $monto;
            } else {
                $cajeros[$nombre]['cobros_otros'] += $monto;
            }
        }

        foreach ($empenosQ->get() as $c) {
            $nombre = $c->cajero?->name ?? $c->tasador?->name ?? 'Sistema';
            $ensure($nombre);
            $monto = (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0);
            $cajeros[$nombre]['num_empenos']++;
            $cajeros[$nombre]['total_desembolsado'] += $monto;
        }

        $items = [];
        foreach ($cajeros as $row) {
            $row['cobros_efectivo'] = round($row['cobros_efectivo'], 2);
            $row['cobros_banco'] = round($row['cobros_banco'], 2);
            $row['cobros_otros'] = round($row['cobros_otros'], 2);
            $row['total_cobrado'] = round($row['total_cobrado'], 2);
            $row['total_desembolsado'] = round($row['total_desembolsado'], 2);
            $row['neto_caja'] = round($row['total_cobrado'] - $row['total_desembolsado'], 2);
            $items[] = $row;
        }

        usort($items, fn ($a, $b) => $b['total_cobrado'] <=> $a['total_cobrado']);

        $estadisticas = [
            'total_cajeros' => count($items),
            'total_efectivo' => round(array_sum(array_column($items, 'cobros_efectivo')), 2),
            'total_banco' => round(array_sum(array_column($items, 'cobros_banco')), 2),
            'total_cobrado' => round(array_sum(array_column($items, 'total_cobrado')), 2),
            'total_desembolsado' => round(array_sum(array_column($items, 'total_desembolsado')), 2),
            'neto_total' => round(array_sum(array_column($items, 'neto_caja')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaArqueoCajero(Request $request)
    {
        $data = $this->buildArqueoCajeroData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFArqueoCajero(Request $request)
    {
        $data = $this->buildArqueoCajeroData($request);
        $headers = ['#', 'Cajero', 'Cobros', 'Efectivo', 'Banco / Transf.', 'Tarjeta / Otros', 'Total Cobrado', 'Empeños', 'Desembolsado', 'Neto'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['cajero'], $it['num_cobros'],
                'Q ' . number_format($it['cobros_efectivo'], 2),
                'Q ' . number_format($it['cobros_banco'], 2),
                'Q ' . number_format($it['cobros_otros'], 2),
                'Q ' . number_format($it['total_cobrado'], 2),
                $it['num_empenos'],
                'Q ' . number_format($it['total_desembolsado'], 2),
                'Q ' . number_format($it['neto_caja'], 2),
            ];
        }
        $kpis = [
            'Cajeros' => $data['estadisticas']['total_cajeros'],
            'Cobrado Efectivo' => 'Q ' . number_format($data['estadisticas']['total_efectivo'], 2),
            'Cobrado Banco' => 'Q ' . number_format($data['estadisticas']['total_banco'], 2),
            'Total Cobrado' => 'Q ' . number_format($data['estadisticas']['total_cobrado'], 2),
            'Desembolsado' => 'Q ' . number_format($data['estadisticas']['total_desembolsado'], 2),
        ];
        $totales = [
            '', 'TOTALES', array_sum(array_column($data['items'], 'num_cobros')),
            'Q ' . number_format($data['estadisticas']['total_efectivo'], 2),
            'Q ' . number_format($data['estadisticas']['total_banco'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'cobros_otros')), 2),
            'Q ' . number_format($data['estadisticas']['total_cobrado'], 2),
            array_sum(array_column($data['items'], 'num_empenos')),
            'Q ' . number_format($data['estadisticas']['total_desembolsado'], 2),
            'Q ' . number_format($data['estadisticas']['neto_total'], 2),
        ];

        return $this->renderTablaPDF(
            'Arqueo y Movimientos por Cajero',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'arqueo-cajero-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [2, 3, 4, 5, 6, 7, 8, 9],
            $totales
        );
    }

    public function generarExcelArqueoCajero(Request $request)
    {
        $data = $this->buildArqueoCajeroData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Cajero', 'No. Cobros', 'Efectivo', 'Banco / Transf.', 'Tarjeta / Otros', 'Total Cobrado', 'No. Empeños', 'Total Desembolsado', 'Neto en Caja'];
        $rows = array_map(fn ($it) => [
            $it['cajero'], (int) $it['num_cobros'],
            (float) $it['cobros_efectivo'], (float) $it['cobros_banco'], (float) $it['cobros_otros'],
            (float) $it['total_cobrado'], (int) $it['num_empenos'],
            (float) $it['total_desembolsado'], (float) $it['neto_caja'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', array_sum(array_column($data['items'], 'num_cobros')),
            (float) $data['estadisticas']['total_efectivo'],
            (float) $data['estadisticas']['total_banco'],
            round(array_sum(array_column($data['items'], 'cobros_otros')), 2),
            (float) $data['estadisticas']['total_cobrado'],
            array_sum(array_column($data['items'], 'num_empenos')),
            (float) $data['estadisticas']['total_desembolsado'],
            (float) $data['estadisticas']['neto_total'],
        ]];
        $kpis = [
            'Total Cobrado' => (float) $data['estadisticas']['total_cobrado'],
            'Efectivo' => (float) $data['estadisticas']['total_efectivo'],
            'Desembolsado' => (float) $data['estadisticas']['total_desembolsado'],
            'Flujo Neto' => (float) $data['estadisticas']['neto_total'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Arqueo por Cajero',
                'Arqueo y Movimientos por Cajero',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [2, 3, 4, 5, 7, 8],
                [],
                $usuario
            ),
            'Arqueo_Cajero_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // HELPER COMÚN PHP (DomPDF)
    // =========================================================================

    private function renderTablaPDF(
        string $titulo,
        string $subtitulo,
        array $kpis,
        array $headers,
        array $rows,
        string $fileName,
        array $rightAlignCols = [],
        array $totalesRow = []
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

        $tfoot = '';
        if (!empty($totalesRow)) {
            $tfoot .= '<tfoot><tr>';
            foreach ($totalesRow as $i => $cell) {
                $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
                $tfoot .= '<td style="' . $align . '">' . e((string) $cell) . '</td>';
            }
            $tfoot .= '</tr></tfoot>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            . '@page{margin:14mm 10mm;}'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:8.5px;color:#111;}'
            . 'h2{margin:0 0 3px 0;font-size:13px;color:#1e3a8a;} .meta{color:#555;margin-bottom:8px;font-size:8.5px;}'
            . '.kpis{width:100%;border-collapse:collapse;margin-bottom:10px;}'
            . '.kpis td{border:1px solid #cbd5e1;padding:5px 8px;background:#f8fafc;}'
            . 'table.data{width:100%;border-collapse:collapse;}'
            . 'table.data thead{display:table-header-group;}'
            . 'table.data tr{page-break-inside:avoid;}'
            . 'table.data th{background:#1e40af;color:#fff;padding:5px 4px;font-size:8px;}'
            . 'table.data td{border-bottom:1px solid #e2e8f0;padding:4px;}'
            . 'table.data tbody tr:nth-child(even){background:#f8fafc;}'
            . 'table.data tfoot td{background:#f1f5f9;font-weight:bold;border-top:2px solid #1e40af;padding:5px 4px;}'
            . '</style></head><body>'
            . '<h2>' . e($empresa) . ' — ' . e($titulo) . '</h2>'
            . '<div class="meta">' . e($subtitulo) . ' | Generado por: ' . e($usuario) . ' | ' . e($generado) . '</div>'
            . '<table class="kpis"><tr>' . $kpisHtml . '</tr></table>'
            . '<table class="data"><thead><tr>' . $ths . '</tr></thead><tbody>' . $tbody . '</tbody>' . $tfoot . '</table>'
            . '</body></html>';

        $pdf = Pdf::loadHTML($html)->setPaper('A4', 'landscape');
        return request()->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }
}
