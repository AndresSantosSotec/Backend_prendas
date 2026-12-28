<?php

namespace App\Http\Controllers;

use App\Models\CreditoPrendario;
use App\Services\PagoService;
use App\Exports\CreditosVigentesExport;
use App\Exports\ReporteTablaExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReporteCreditosController extends Controller
{
    private const ESTADOS_FINALES = [
        'pagado',
        'cancelado',
        'incobrable',
        'liquidado',
        'rematado',
        'vendido',
        'recuperado',
        'rescatado',
        'anulado',
        'rechazado',
    ];

    public function __construct(private readonly PagoService $pagoService)
    {
    }

    private function validateRequest(Request $request): array
    {
        return $request->validate([
            'fecha_corte' => 'nullable|date',
            'fecha_hasta' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'fecha_desde' => 'nullable|date',
            'fecha_inicio' => 'nullable|date',
            'sucursal_id' => 'nullable|integer',
        ]);
    }

    private function resolveFechaCorte(Request $request): Carbon
    {
        $fecha = $request->fecha_corte
            ?? $request->fecha_hasta
            ?? $request->fecha_fin
            ?? now()->toDateString();

        return Carbon::parse($fecha)->endOfDay();
    }

    private function buildQuery(Request $request, Carbon $fechaCorte)
    {
        $query = CreditoPrendario::with([
            'cliente:id,nombres,apellidos',
            'sucursal:id,nombre',
            'prendas:id,credito_prendario_id,descripcion',
            'prendas.ventaDetalles' => fn ($vd) => $vd
                ->whereHas('venta', fn ($v) => $v->whereIn('estado', ['pagada', 'completada', 'plan_pagos'])
                    ->whereDate('fecha_venta', '<=', $fechaCorte->toDateString()))
                ->with(['venta:id,estado,fecha_venta,total_final,codigo_venta']),
            'prendas.venta' => fn ($v) => $v->whereIn('estado', ['pagada', 'completada', 'plan_pagos'])
                ->whereDate('fecha_venta', '<=', $fechaCorte->toDateString()),
            'planPagos' => fn ($planPagos) => $planPagos->orderBy('numero_cuota'),
            'movimientos' => fn ($movimientos) => $movimientos
                ->where('estado', 'activo')
                ->whereDate('fecha_movimiento', '<=', $fechaCorte->toDateString())
                ->orderBy('fecha_movimiento', 'asc')
                ->orderBy('id', 'asc'),
        ])
            ->whereNotNull('fecha_desembolso')
            ->whereDate('fecha_desembolso', '<=', $fechaCorte->toDateString())
            ->withoutTrashed();

        $fechaDesde = $request->fecha_desde ?? $request->fecha_inicio;
        if ($fechaDesde) {
            $query->whereDate('fecha_desembolso', '>=', $fechaDesde);
        }

        if ($request->sucursal_id) {
            $query->where('sucursal_id', $request->sucursal_id);
        }

        return $query->orderBy('fecha_desembolso', 'desc')->orderBy('id', 'desc');
    }

    private function resolveFechaFinalizacion(CreditoPrendario $credito): ?Carbon
    {
        if ($credito->estado === 'pagado' && $credito->fecha_ultimo_pago) {
            return Carbon::parse($credito->fecha_ultimo_pago)->endOfDay();
        }

        if ($credito->fecha_cancelacion) {
            return Carbon::parse($credito->fecha_cancelacion)->endOfDay();
        }

        if ($credito->fecha_incobrable) {
            return Carbon::parse($credito->fecha_incobrable)->endOfDay();
        }

        if (in_array($credito->estado, ['vendido', 'recuperado', 'rescatado', 'anulado', 'rechazado', 'liquidado', 'rematado'], true)) {
            return $credito->updated_at ? Carbon::parse($credito->updated_at)->endOfDay() : null;
        }

        return null;
    }

    private function fueFinalizadoAntesDeCorte(CreditoPrendario $credito, Carbon $fechaCorte): bool
    {
        if (!in_array($credito->estado, self::ESTADOS_FINALES, true)) {
            return false;
        }

        $fechaFinalizacion = $this->resolveFechaFinalizacion($credito);

        return $fechaFinalizacion ? $fechaFinalizacion->lte($fechaCorte) : false;
    }

    private function calcularInteresGenerado(CreditoPrendario $credito, Carbon $fechaCorte, float $interesCobrado): float
    {
        if ($credito->planPagos->isNotEmpty()) {
            return (float) $credito->planPagos
                ->sum(fn ($cuota) => (float) ($cuota->interes_proyectado ?? 0));
        }

        return (float) ($credito->interes_generado ?? 0);
    }

    private function calcularEstadoCorte(CreditoPrendario $credito, Carbon $fechaCorte, float $capitalPendiente): string
    {
        if ($capitalPendiente <= 0) {
            return 'pagado';
        }

        $tieneCuotasVencidas = $credito->planPagos->contains(function ($cuota) use ($fechaCorte) {
            if (!$cuota->fecha_vencimiento || !$cuota->fecha_vencimiento->lte($fechaCorte)) {
                return false;
            }

            return ((float) ($cuota->monto_pendiente ?? 0)) > 0
                || in_array($cuota->estado, ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'], true);
        });

        if ($tieneCuotasVencidas) {
            return $credito->estado === 'en_mora' ? 'en_mora' : 'vencido';
        }

        if ($credito->fecha_vencimiento && $credito->fecha_vencimiento->lt($fechaCorte)) {
            return 'vencido';
        }

        return 'vigente';
    }

    private function compilarCreditos($creditos, Carbon $fechaCorte): array
    {
        $items = [];

        foreach ($creditos as $credito) {
            if ($this->fueFinalizadoAntesDeCorte($credito, $fechaCorte)) {
                continue;
            }

            $montoOtorgado = (float) ($credito->monto_desembolsado ?: $credito->monto_aprobado ?: $credito->monto_solicitado ?: 0);

            // Recuperación de capital por medio de ventas de prendas del crédito
            $recuperadoVentasDetalles = (float) $credito->prendas->sum(function ($prenda) {
                return $prenda->ventaDetalles->sum(fn ($d) => (float) ($d->total ?? 0));
            });
            $recuperadoVentasDirectas = (float) $credito->prendas->sum(function ($prenda) {
                if ($prenda->venta && $prenda->ventaDetalles->isEmpty()) {
                    return (float) ($prenda->venta->precio_final ?: $prenda->venta->total_final ?: 0);
                }
                return 0;
            });
            $recuperadoVentas = round($recuperadoVentasDetalles + $recuperadoVentasDirectas, 2);

            $capitalCobrado = (float) $credito->movimientos->sum(fn ($mov) => (float) ($mov->capital ?? 0));
            $interesCobrado = (float) $credito->movimientos->sum(fn ($mov) => (float) ($mov->interes ?? 0));
            $moraCobrada = (float) $credito->movimientos->sum(fn ($mov) => (float) ($mov->mora ?? 0));
            $otrosCobrados = (float) $credito->movimientos->sum(fn ($mov) => (float) ($mov->otros_cargos ?? 0));
            $totalCobradoMovimientos = (float) $credito->movimientos->sum(fn ($mov) => (float) ($mov->monto_total ?? 0));

            // El capital pendiente descuenta tanto los abonos de clientes como las ventas de prendas en garantía
            $capitalPendiente = round(max(0, $montoOtorgado - $capitalCobrado - $recuperadoVentas), 2);
            $interesGenerado = round(max(0, $this->calcularInteresGenerado($credito, $fechaCorte, $interesCobrado)), 2);
            $interesCobrado = round(max(0, $interesCobrado), 2);
            $interesPendiente = round(max(0, $interesGenerado - $interesCobrado), 2);
            $totalCobrado = round(max(0, $totalCobradoMovimientos + $recuperadoVentas), 2);

            if ($capitalPendiente <= 0) {
                continue;
            }

            $descripcionPrendas = $credito->prendas
                ->pluck('descripcion')
                ->filter()
                ->implode(' | ');

            $estadoCorte = $this->calcularEstadoCorte($credito, $fechaCorte, $capitalPendiente);

            $items[] = [
                'numero_credito' => $credito->numero_credito,
                'cliente' => trim(($credito->cliente->nombres ?? '') . ' ' . ($credito->cliente->apellidos ?? '')) ?: 'Cliente sin nombre',
                'sucursal' => $credito->sucursal?->nombre ?? '-',
                'estado_corte' => $estadoCorte,
                'fecha_desembolso' => $credito->fecha_desembolso?->format('d/m/Y'),
                'fecha_vencimiento' => $credito->fecha_vencimiento?->format('d/m/Y'),
                'articulos' => $descripcionPrendas ?: '-',
                'monto_otorgado' => round($montoOtorgado, 2),
                'capital_cobrado' => round($capitalCobrado, 2),
                'recuperado_ventas' => $recuperadoVentas,
                'capital_pendiente' => $capitalPendiente,
                'interes_generado' => $interesGenerado,
                'interes_cobrado' => $interesCobrado,
                'interes_pendiente' => $interesPendiente,
                'mora_cobrada' => round(max(0, $moraCobrada), 2),
                'otros_cobrados' => round(max(0, $otrosCobrados), 2),
                'total_cobrado' => $totalCobrado,
            ];
        }

        return $items;
    }

    private function calcularEstadisticas(array $items): array
    {
        return [
            'total_creditos' => count($items),
            'total_otorgado' => round(array_sum(array_column($items, 'monto_otorgado')), 2),
            'capital_cobrado' => round(array_sum(array_column($items, 'capital_cobrado')), 2),
            'recuperado_ventas' => round(array_sum(array_column($items, 'recuperado_ventas')), 2),
            'capital_pendiente' => round(array_sum(array_column($items, 'capital_pendiente')), 2),
            'interes_generado' => round(array_sum(array_column($items, 'interes_generado')), 2),
            'interes_cobrado' => round(array_sum(array_column($items, 'interes_cobrado')), 2),
            'interes_pendiente' => round(array_sum(array_column($items, 'interes_pendiente')), 2),
            'total_cobrado' => round(array_sum(array_column($items, 'total_cobrado')), 2),
        ];
    }

    public function vistaPrevia(Request $request)
    {
        $this->validateRequest($request);

        $fechaCorte = $this->resolveFechaCorte($request);
        $creditos = $this->buildQuery($request, $fechaCorte)->get();
        $items = $this->compilarCreditos($creditos, $fechaCorte);

        return response()->json([
            'success' => true,
            'data' => [
                'creditos' => $items,
                'estadisticas' => $this->calcularEstadisticas($items),
                'fecha_corte' => $fechaCorte->format('Y-m-d'),
                'total_registros' => count($items),
            ],
        ]);
    }

    public function generarPDF(Request $request)
    {
        $this->validateRequest($request);

        $fechaCorte = $this->resolveFechaCorte($request);
        $creditos = $this->buildQuery($request, $fechaCorte)->get();
        $items = $this->compilarCreditos($creditos, $fechaCorte);
        $estadisticas = $this->calcularEstadisticas($items);

        $html = view('reportes.creditos-vigentes', [
            'creditos' => $items,
            'estadisticas' => $estadisticas,
            'fecha_corte' => $fechaCorte->format('d/m/Y'),
            'generado_por' => Auth::user()->name ?? 'Sistema',
            'generado_en' => now()->format('d/m/Y H:i'),
        ])->render();

        $pdf = Pdf::loadHTML($html)->setPaper('A4', 'landscape');

        return $pdf->download('reporte-creditos-vigentes-' . $fechaCorte->format('Y-m-d') . '.pdf');
    }

    public function generarExcel(Request $request)
    {
        $this->validateRequest($request);

        $fechaCorte = $this->resolveFechaCorte($request);
        $creditos = $this->buildQuery($request, $fechaCorte)->get();
        $items = $this->compilarCreditos($creditos, $fechaCorte);
        $estadisticas = $this->calcularEstadisticas($items);

        $usuario = Auth::user()?->name ?? 'Sistema';
        $fileName = 'Reporte_Creditos_Vigentes_' . $fechaCorte->format('Y-m-d') . '.xlsx';

        return Excel::download(
            new CreditosVigentesExport($items, $estadisticas, $fechaCorte->format('d/m/Y'), $usuario),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // REPORTE DE PAGOS REALIZADOS DE EMPEÑOS / CRÉDITOS POR DÍA O RANGO
    // =========================================================================

    private function buildPagosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $tipoMovimiento = $request->input('tipo_movimiento');
        $formaPago = $request->input('forma_pago');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = \App\Models\CreditoMovimiento::with(['creditoPrendario.cliente', 'usuario', 'sucursal'])
            ->where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        if ($tipoMovimiento && $tipoMovimiento !== 'todos') {
            $query->where('tipo_movimiento', $tipoMovimiento);
        }

        if ($formaPago && $formaPago !== 'todas') {
            $query->where('forma_pago', $formaPago);
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_movimiento', 'like', $like)
                    ->orWhere('observaciones', 'like', $like)
                    ->orWhereHas('creditoPrendario', function ($qc) use ($like) {
                        $qc->where('numero_credito', 'like', $like)
                            ->orWhereHas('cliente', function ($qcl) use ($like) {
                                $qcl->where('nombres', 'like', $like)
                                    ->orWhere('apellidos', 'like', $like)
                                    ->orWhere('codigo_cliente', 'like', $like);
                            });
                    })
                    ->orWhereHas('usuario', fn ($qu) => $qu->where('name', 'like', $like));
            });
        }

        $movimientos = $query->orderBy('fecha_movimiento', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $tipoLabels = [
            'pago_total' => 'Liquidación',
            'renovacion' => 'Renovación / Refrendo',
            'pago_parcial' => 'Abono / Libre',
            'pago' => 'Pago Cuota',
            'pago_adelantado' => 'Adelanto',
            'pago_interes' => 'Pago Interés',
            'condonacion' => 'Condonación',
            'ajuste' => 'Ajuste',
        ];

        $items = $movimientos->map(function ($m) use ($tipoLabels) {
            $credito = $m->creditoPrendario;
            $cliente = $credito?->cliente;
            $clienteNombre = $cliente
                ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? ''))
                : '—';

            return [
                'id' => $m->id,
                'fecha_movimiento' => $m->fecha_movimiento ? \Carbon\Carbon::parse($m->fecha_movimiento)->format('Y-m-d') : '',
                'fecha_registro' => $m->fecha_registro ? \Carbon\Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : '',
                'numero_movimiento' => $m->numero_movimiento,
                'numero_credito' => $credito?->numero_credito ?? '—',
                'cliente' => $clienteNombre,
                'cliente_codigo' => $cliente?->codigo_cliente ?? '',
                'tipo_movimiento' => $m->tipo_movimiento,
                'tipo_label' => $tipoLabels[$m->tipo_movimiento] ?? ucfirst((string) $m->tipo_movimiento),
                'forma_pago' => $m->forma_pago ?? 'efectivo',
                'capital' => round((float) $m->capital, 2),
                'interes' => round((float) $m->interes, 2),
                'mora' => round((float) $m->mora, 2),
                'otros_cargos' => round((float) $m->otros_cargos, 2),
                'monto_total' => round((float) $m->monto_total, 2),
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
                'observaciones' => $m->observaciones ?? '',
            ];
        })->values()->all();

        $estadisticas = [
            'total_pagos' => count($items),
            'total_recaudado' => round(array_sum(array_column($items, 'monto_total')), 2),
            'total_capital' => round(array_sum(array_column($items, 'capital')), 2),
            'total_interes' => round(array_sum(array_column($items, 'interes')), 2),
            'total_mora' => round(array_sum(array_column($items, 'mora')), 2),
            'total_otros' => round(array_sum(array_column($items, 'otros_cargos')), 2),
            'por_tipo' => collect($items)->groupBy('tipo_label')->map(fn ($g) => [
                'cantidad' => $g->count(),
                'total' => round($g->sum('monto_total'), 2),
            ])->all(),
            'por_forma_pago' => collect($items)->groupBy('forma_pago')->map(fn ($g) => [
                'cantidad' => $g->count(),
                'total' => round($g->sum('monto_total'), 2),
            ])->all(),
        ];

        return [
            'items' => $items,
            'estadisticas' => $estadisticas,
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
        ];
    }

    public function vistaPreviaPagos(Request $request)
    {
        $data = $this->buildPagosData($request);

        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => [
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_fin' => $data['fecha_fin'],
            ],
        ]);
    }

    public function generarPDFPagos(Request $request)
    {
        $data = $this->buildPagosData($request);
        $items = $data['items'];
        $est = $data['estadisticas'];
        $empresa = env('EMPRESA_NOMBRE', 'Sistema de Gestión de Empeños');
        $usuario = Auth::user()?->name ?? 'Sistema';
        $generado = now()->format('d/m/Y H:i');

        $rowsHtml = '';
        foreach ($items as $idx => $it) {
            $rowsHtml .= '<tr>'
                . '<td style="text-align:center;">' . ($idx + 1) . '</td>'
                . '<td>' . e($it['fecha_registro'] ?: $it['fecha_movimiento']) . '</td>'
                . '<td>' . e($it['numero_credito']) . '</td>'
                . '<td>' . e($it['cliente']) . '</td>'
                . '<td>' . e($it['tipo_label']) . '</td>'
                . '<td>' . e(ucfirst($it['forma_pago'])) . '</td>'
                . '<td style="text-align:right;">Q ' . number_format($it['capital'], 2) . '</td>'
                . '<td style="text-align:right;">Q ' . number_format($it['interes'], 2) . '</td>'
                . '<td style="text-align:right;">Q ' . number_format($it['mora'], 2) . '</td>'
                . '<td style="text-align:right;font-weight:bold;">Q ' . number_format($it['monto_total'], 2) . '</td>'
                . '<td>' . e($it['cajero']) . '</td>'
                . '</tr>';
        }
        if ($rowsHtml === '') {
            $rowsHtml = '<tr><td colspan="11" style="text-align:center;padding:16px;color:#666;">No se registraron pagos en el período seleccionado.</td></tr>';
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
            . 'table.data th{background:#1e40af;color:#fff;padding:5px 4px;text-align:left;font-size:8px;}'
            . 'table.data td{border-bottom:1px solid #e2e8f0;padding:4px;}'
            . 'table.data tbody tr:nth-child(even){background:#f8fafc;}'
            . 'tfoot td{background:#f1f5f9;font-weight:bold;border-top:2px solid #1e40af;padding:5px 4px;}'
            . '</style></head><body>'
            . '<h2>' . e($empresa) . ' — Reporte de Pagos de Empeños</h2>'
            . '<div class="meta">Período: ' . e($data['fecha_inicio']) . ' al ' . e($data['fecha_fin']) . ' | Generado por: ' . e($usuario) . ' | ' . e($generado) . '</div>'
            . '<table class="kpis"><tr>'
            . '<td><strong>Total Pagos:</strong> ' . $est['total_pagos'] . '</td>'
            . '<td><strong>Capital:</strong> Q ' . number_format($est['total_capital'], 2) . '</td>'
            . '<td><strong>Interés:</strong> Q ' . number_format($est['total_interes'], 2) . '</td>'
            . '<td><strong>Mora:</strong> Q ' . number_format($est['total_mora'], 2) . '</td>'
            . '<td><strong>Total Recaudado:</strong> Q ' . number_format($est['total_recaudado'], 2) . '</td>'
            . '</tr></table>'
            . '<table class="data"><thead><tr>'
            . '<th>#</th><th>Fecha / Hora</th><th>No. Crédito</th><th>Cliente</th><th>Tipo</th><th>Forma Pago</th>'
            . '<th style="text-align:right;">Capital</th><th style="text-align:right;">Interés</th><th style="text-align:right;">Mora</th><th style="text-align:right;">Total</th><th>Cajero</th>'
            . '</tr></thead><tbody>' . $rowsHtml . '</tbody><tfoot><tr>'
            . '<td colspan="6" style="text-align:right;">TOTALES (' . $est['total_pagos'] . ' pagos):</td>'
            . '<td style="text-align:right;">Q ' . number_format($est['total_capital'], 2) . '</td>'
            . '<td style="text-align:right;">Q ' . number_format($est['total_interes'], 2) . '</td>'
            . '<td style="text-align:right;">Q ' . number_format($est['total_mora'], 2) . '</td>'
            . '<td style="text-align:right;">Q ' . number_format($est['total_recaudado'], 2) . '</td>'
            . '<td></td></tr></tfoot></table></body></html>';

        $pdf = Pdf::loadHTML($html)->setPaper('A4', 'landscape');
        $fileName = 'reporte-pagos-empenos-' . $data['fecha_inicio'] . '-al-' . $data['fecha_fin'] . '.pdf';
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    public function generarExcelPagos(Request $request)
    {
        $data = $this->buildPagosData($request);
        $items = $data['items'];
        $est = $data['estadisticas'];
        $usuario = Auth::user()?->name ?? 'Sistema';
        $fileName = 'Reporte_Pagos_Empenos_' . $data['fecha_inicio'] . '_al_' . $data['fecha_fin'] . '.xlsx';

        $headers = [
            'Fecha / Hora', 'No. Movimiento', 'No. Crédito', 'Cliente', 'Tipo Pago',
            'Forma Pago', 'Capital', 'Interés', 'Mora', 'Otros Cargos', 'Total Pagado',
            'Cajero', 'Sucursal', 'Observaciones',
        ];

        $rows = array_map(fn ($it) => [
            $it['fecha_registro'] ?: $it['fecha_movimiento'],
            $it['numero_movimiento'],
            $it['numero_credito'],
            $it['cliente'],
            $it['tipo_label'],
            ucfirst((string) $it['forma_pago']),
            (float) ($it['capital'] ?? 0),
            (float) ($it['interes'] ?? 0),
            (float) ($it['mora'] ?? 0),
            (float) ($it['otros_cargos'] ?? 0),
            (float) ($it['monto_total'] ?? 0),
            $it['cajero'],
            $it['sucursal'],
            $it['observaciones'],
        ], $items);

        $summaryRows = [[
            'TOTALES', '', '', $est['total_pagos'] . ' pagos', '', '',
            (float) ($est['total_capital'] ?? 0),
            (float) ($est['total_interes'] ?? 0),
            (float) ($est['total_mora'] ?? 0),
            (float) ($est['total_otros'] ?? 0),
            (float) ($est['total_recaudado'] ?? 0),
            '', '', '',
        ]];

        $kpis = [
            'Total Pagos' => (int) ($est['total_pagos'] ?? 0),
            'Capital' => (float) ($est['total_capital'] ?? 0),
            'Interés' => (float) ($est['total_interes'] ?? 0),
            'Mora' => (float) ($est['total_mora'] ?? 0),
            'Total Recaudado' => (float) ($est['total_recaudado'] ?? 0),
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Pagos de Empeños',
                'Reporte de Pagos de Empeños',
                'Período: ' . $data['fecha_inicio'] . ' al ' . $data['fecha_fin'],
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8, 9, 10],
                [],
                $usuario
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }
}