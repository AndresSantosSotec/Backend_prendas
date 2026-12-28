<?php

namespace App\Http\Controllers;

use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Models\Prenda;
use App\Models\Recibo;
use App\Models\Remate;
use App\Services\PagoService;
use App\Services\Reportes\CalculoPrendarioReporteService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReporteCarteraPrendariaController extends BaseReporteController
{
    public function __construct(
        private readonly PagoService $pagoService,
        private readonly CalculoPrendarioReporteService $calculoService
    ) {
    }

    // =========================================================================
    // 1. RECIBOS DE CAJA (ACTIVOS) Y RECIBOS ANULADOS
    // =========================================================================

    private function buildRecibosData(Request $request, bool $soloAnulados = false): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $this->resolverSucursalPermitida($request);
        $formaPago = $request->input('forma_pago');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = Recibo::with(['cliente', 'user', 'sucursal'])
            ->whereDate('created_at', '>=', $fechaInicio)
            ->whereDate('created_at', '<=', $fechaFin);

        if ($soloAnulados) {
            $query->whereIn('estado', ['anulado', 'cancelado', 'reversado']);
        } else {
            $query->whereNotIn('estado', ['anulado', 'cancelado', 'reversado']);
        }

        if ($sucursalId) {
            $query->where('sucursal_id', $sucursalId);
        }
        if ($formaPago && $formaPago !== 'todas') {
            $query->where('metodo_pago', $formaPago);
        }
        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_recibo', 'like', $like)
                    ->orWhere('concepto', 'like', $like)
                    ->orWhereHas('cliente', fn ($qc) => $qc->where('nombres', 'like', $like)->orWhere('apellidos', 'like', $like)->orWhere('dpi', 'like', $like));
            });
        }

        $recibos = $query->orderByDesc('created_at')->get();

        $items = $recibos->map(function ($r) {
            $cli = $r->cliente;
            return [
                'fecha_registro' => $r->created_at ? $r->created_at->format('d/m/Y H:i') : '—',
                'numero_recibo' => (string) ($r->numero_recibo ?? ('REC-' . $r->id)),
                'cliente' => $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : ((string) ($r->nombre_cliente ?? '—')),
                'dpi' => (string) ($cli?->dpi ?? '—'),
                'concepto' => (string) ($r->concepto ?? $r->tipo ?? 'Recibo de Caja'),
                'forma_pago' => ucfirst((string) ($r->metodo_pago ?? 'efectivo')),
                'monto_total' => round((float) ($r->monto ?? $r->total ?? 0), 2),
                'estado' => (string) ($r->estado ?? 'activo'),
                'motivo' => (string) ($r->motivo_anulacion ?? $r->observaciones ?? '—'),
                'cajero' => $r->user?->name ?? 'Sistema',
                'sucursal' => $r->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        // Complementar anulados con movimientos de crédito anulados/reversados
        if ($soloAnulados) {
            $movsQ = CreditoMovimiento::with(['creditoPrendario.cliente', 'usuario', 'sucursal'])
                ->whereDate('fecha_movimiento', '>=', $fechaInicio)
                ->whereDate('fecha_movimiento', '<=', $fechaFin)
                ->where(fn ($q) => $q->whereIn('estado', ['anulado', 'reversado'])->orWhere('tipo_movimiento', 'reversion'));
            if ($sucursalId) {
                $movsQ->where('sucursal_id', $sucursalId);
            }
            foreach ($movsQ->orderByDesc('fecha_movimiento')->get() as $m) {
                $cli = $m->creditoPrendario?->cliente;
                $items[] = [
                    'fecha_registro' => $m->fecha_reversion ? Carbon::parse($m->fecha_reversion)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
                    'numero_recibo' => (string) ($m->numero_recibo ?: $m->numero_movimiento),
                    'cliente' => $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : '—',
                    'dpi' => (string) ($cli?->dpi ?? '—'),
                    'concepto' => 'Pago Crédito ' . ($m->creditoPrendario?->numero_credito ?? ''),
                    'forma_pago' => ucfirst((string) ($m->forma_pago ?? 'efectivo')),
                    'monto_total' => round((float) $m->monto_total, 2),
                    'estado' => (string) $m->estado,
                    'motivo' => (string) ($m->motivo_reversion ?: $m->observaciones ?: 'Anulado'),
                    'cajero' => $m->usuario?->name ?? 'Sistema',
                    'sucursal' => $m->sucursal?->nombre ?? '—',
                ];
            }
        }

        $estadisticas = [
            'total_recibos' => count($items),
            'monto_total' => round(array_sum(array_column($items, 'monto_total')), 2),
            'efectivo' => round(array_sum(array_map(fn ($i) => strtolower($i['forma_pago']) === 'efectivo' ? $i['monto_total'] : 0, $items)), 2),
            'banco_otros' => round(array_sum(array_map(fn ($i) => strtolower($i['forma_pago']) !== 'efectivo' ? $i['monto_total'] : 0, $items)), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaRecibos(Request $request)
    {
        $data = $this->buildRecibosData($request, false);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfRecibos(Request $request)
    {
        $data = $this->buildRecibosData($request, false);
        $headers = ['#', 'Fecha / Hora', 'No. Recibo', 'Cliente', 'DPI', 'Concepto', 'Forma Pago', 'Monto', 'Cajero'];
        $rows = [];
        foreach ($data['items'] as $idx => $i) {
            $rows[] = [$idx + 1, $i['fecha_registro'], $i['numero_recibo'], $i['cliente'], $i['dpi'], mb_strimwidth($i['concepto'], 0, 40, '...'), $i['forma_pago'], 'Q ' . number_format($i['monto_total'], 2), $i['cajero']];
        }
        return $this->renderPdfInstitucional(
            $request,
            'Reporte de Recibos de Caja',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Total Recibos' => $data['estadisticas']['total_recibos'], 'Efectivo' => 'Q ' . number_format($data['estadisticas']['efectivo'], 2), 'Banco / Otros' => 'Q ' . number_format($data['estadisticas']['banco_otros'], 2), 'Total' => 'Q ' . number_format($data['estadisticas']['monto_total'], 2)],
            $headers,
            $rows,
            "recibos-caja-{$data['fechaInicio']}-al-{$data['fechaFin']}.pdf",
            [7],
            ['', '', 'TOTALES', $data['estadisticas']['total_recibos'] . ' recibos', '', '', '', 'Q ' . number_format($data['estadisticas']['monto_total'], 2), ''],
            'landscape',
            ['Elaboró / Cajero', 'Revisó / Supervisor', 'Vo. Bo. Gerencia']
        );
    }

    public function excelRecibos(Request $request)
    {
        $data = $this->buildRecibosData($request, false);
        $headers = ['Fecha / Hora', 'No. Recibo', 'Cliente', 'DPI', 'Concepto', 'Forma Pago', 'Monto', 'Estado', 'Cajero', 'Sucursal'];
        $rows = array_map(fn ($i) => [$i['fecha_registro'], $i['numero_recibo'], $i['cliente'], $i['dpi'], $i['concepto'], $i['forma_pago'], (float) $i['monto_total'], $i['estado'], $i['cajero'], $i['sucursal']], $data['items']);
        $summary = [['TOTALES', $data['estadisticas']['total_recibos'] . ' recibos', '', '', '', '', (float) $data['estadisticas']['monto_total'], '', '', '']];
        return $this->descargarExcelInstitucional(
            $request,
            'Recibos Caja',
            'Reporte de Recibos de Caja',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Recibos' => $data['estadisticas']['total_recibos'], 'Total' => (float) $data['estadisticas']['monto_total']],
            $headers,
            $rows,
            $summary,
            "Recibos_Caja_{$data['fechaInicio']}_al_{$data['fechaFin']}.xlsx",
            [6],
            [],
            [1, 3]
        );
    }

    public function vistaPreviaRecibosAnulados(Request $request)
    {
        $data = $this->buildRecibosData($request, true);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfRecibosAnulados(Request $request)
    {
        $data = $this->buildRecibosData($request, true);
        $headers = ['#', 'Fecha Anulación', 'No. Recibo', 'Cliente', 'DPI', 'Concepto', 'Forma Pago', 'Monto Anulado', 'Motivo', 'Usuario'];
        $rows = [];
        foreach ($data['items'] as $idx => $i) {
            $rows[] = [$idx + 1, $i['fecha_registro'], $i['numero_recibo'], $i['cliente'], $i['dpi'], mb_strimwidth($i['concepto'], 0, 32, '...'), $i['forma_pago'], 'Q ' . number_format($i['monto_total'], 2), mb_strimwidth($i['motivo'], 0, 35, '...'), $i['cajero']];
        }
        return $this->renderPdfInstitucional(
            $request,
            'Reporte de Recibos y Movimientos Anulados',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Anulados' => $data['estadisticas']['total_recibos'], 'Monto Anulado' => 'Q ' . number_format($data['estadisticas']['monto_total'], 2)],
            $headers,
            $rows,
            "recibos-anulados-{$data['fechaInicio']}-al-{$data['fechaFin']}.pdf",
            [7],
            ['', '', 'TOTALES', $data['estadisticas']['total_recibos'] . ' anulados', '', '', '', 'Q ' . number_format($data['estadisticas']['monto_total'], 2), '', ''],
            'landscape',
            ['Elaboró', 'Auditoría Interna', 'Vo. Bo. Gerencia']
        );
    }

    public function excelRecibosAnulados(Request $request)
    {
        $data = $this->buildRecibosData($request, true);
        $headers = ['Fecha Anulación', 'No. Recibo', 'Cliente', 'DPI', 'Concepto', 'Forma Pago', 'Monto Anulado', 'Estado', 'Motivo', 'Usuario', 'Sucursal'];
        $rows = array_map(fn ($i) => [$i['fecha_registro'], $i['numero_recibo'], $i['cliente'], $i['dpi'], $i['concepto'], $i['forma_pago'], (float) $i['monto_total'], $i['estado'], $i['motivo'], $i['cajero'], $i['sucursal']], $data['items']);
        $summary = [['TOTALES', $data['estadisticas']['total_recibos'] . ' anulados', '', '', '', '', (float) $data['estadisticas']['monto_total'], '', '', '', '']];
        return $this->descargarExcelInstitucional(
            $request,
            'Recibos Anulados',
            'Reporte de Recibos y Movimientos Anulados',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Anulados' => $data['estadisticas']['total_recibos'], 'Monto Anulado' => (float) $data['estadisticas']['monto_total']],
            $headers,
            $rows,
            $summary,
            "Recibos_Anulados_{$data['fechaInicio']}_al_{$data['fechaFin']}.xlsx",
            [6],
            [],
            [1, 3]
        );
    }

    // =========================================================================
    // 2. CARTERA CON GARANTÍA PRENDARIA, COBERTURA LTV Y SEMÁFORO
    // =========================================================================

    private function buildCarteraLtvData(Request $request): array
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $categoriaId = $request->input('categoria_id');
        $semaforoFiltro = strtoupper((string) $request->input('semaforo', 'TODOS'));
        $buscar = trim((string) $request->input('buscar', ''));
        $hoy = Carbon::now()->startOfDay();

        $query = CreditoPrendario::with(['cliente', 'sucursal', 'tasador', 'cajero', 'planInteres', 'prendas.categoriaProducto'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->where('capital_pendiente', '>', 0);

        if ($sucursalId) {
            $query->where('sucursal_id', $sucursalId);
        }
        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }
        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('numero_credito', 'like', $like)
                    ->orWhereHas('cliente', fn ($qc) => $qc->where('nombres', 'like', $like)->orWhere('apellidos', 'like', $like)->orWhere('dpi', 'like', $like))
                    ->orWhereHas('prendas', fn ($qp) => $qp->where('descripcion', 'like', $like)->orWhere('codigo_prenda', 'like', $like)->orWhere('serie', 'like', $like));
            });
        }

        $creditos = $query->orderBy('fecha_vencimiento', 'asc')->get();

        $conteos = ['VIGENTE' => 0, 'EN_GRACIA' => 0, 'LISTO_PARA_REMATE' => 0];
        $items = [];

        foreach ($creditos as $c) {
            $cli = $c->cliente;
            $prenda = $c->prendas->first();
            $prendasDesc = $c->prendas->map(fn ($p) => trim((string) $p->descripcion))->filter()->implode(' | ') ?: '—';
            $avaluo = (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $saldoCap = (float) $c->capital_pendiente;
            $ltv = $this->calculoService->calcularLTV($saldoCap, $avaluo);
            $cobertura = $this->calculoService->calcularCobertura($saldoCap, $avaluo);
            $diasGracia = (int) ($c->dias_gracia ?? 0);

            $venc = $c->fecha_vencimiento ? Carbon::parse($c->fecha_vencimiento)->startOfDay() : $hoy->copy();
            $limiteRescate = $this->calculoService->calcularFechaLimiteRescate($venc, $diasGracia);
            $semaforo = $this->calculoService->clasificarSemaforo($venc, $diasGracia, $hoy);
            $diasAtraso = $hoy->gt($venc) ? (int) $venc->diffInDays($hoy) : 0;

            $conteos[$semaforo]++;
            if ($semaforoFiltro !== 'TODOS' && $semaforoFiltro !== $semaforo) {
                continue;
            }

            $deuda = $this->pagoService->calcularDeudaAlDia($c);

            $items[] = [
                'numero_credito' => $c->numero_credito,
                'cliente' => $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : '—',
                'dpi' => (string) ($cli?->dpi ?? '—'),
                'telefono' => (string) ($cli?->telefono ?? '—'),
                'sucursal' => $c->sucursal?->nombre ?? '—',
                'valuador' => $c->tasador?->name ?? $c->cajero?->name ?? '—',
                'producto' => $c->planInteres?->nombre ?? ucfirst((string) $c->tipo_interes),
                'categoria' => $prenda?->categoriaProducto?->nombre ?? '—',
                'prendas' => $prendasDesc,
                'serie_ubicacion' => trim(($prenda?->serie ?: '') . ' ' . ($prenda?->ubicacion_fisica ?: $prenda?->seccion ?: '')) ?: '—',
                'fecha_desembolso' => $c->fecha_desembolso ? Carbon::parse($c->fecha_desembolso)->format('d/m/Y') : '—',
                'fecha_vencimiento' => $venc->format('d/m/Y'),
                'fecha_limite_rescate' => $limiteRescate->format('d/m/Y'),
                'dias_atraso' => $diasAtraso,
                'valor_tasacion' => round($avaluo, 2),
                'monto_prestado' => round((float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0), 2),
                'capital_pendiente' => round($saldoCap, 2),
                'interes_pendiente' => round((float) ($deuda['interes_acumulado'] ?? 0), 2),
                'mora_pendiente' => round((float) ($deuda['mora_acumulada'] ?? 0), 2),
                'ltv_pct' => $ltv,
                'cobertura_pct' => $cobertura,
                'semaforo' => $semaforo,
            ];
        }

        $totalAvaluo = round(array_sum(array_column($items, 'valor_tasacion')), 2);
        $totalCapital = round(array_sum(array_column($items, 'capital_pendiente')), 2);

        $estadisticas = [
            'total_creditos' => count($items),
            'total_avaluo' => $totalAvaluo,
            'capital_pendiente' => $totalCapital,
            'ltv_promedio_pct' => $this->calculoService->calcularLTV($totalCapital, $totalAvaluo),
            'cobertura_promedio_pct' => $this->calculoService->calcularCobertura($totalCapital, $totalAvaluo),
            'semaforo' => $conteos,
        ];

        return compact('items', 'estadisticas');
    }

    public function vistaPreviaCarteraLtv(Request $request)
    {
        $data = $this->buildCarteraLtvData($request);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfCarteraLtv(Request $request)
    {
        $data = $this->buildCarteraLtvData($request);
        $headers = ['Crédito', 'Cliente', 'DPI', 'Prenda', 'Venc.', 'Lím. Rescate', 'Atraso', 'Avalúo', 'Saldo Cap.', 'LTV %', 'Semáforo'];
        $rows = array_map(fn ($i) => [
            $i['numero_credito'], mb_strimwidth($i['cliente'], 0, 24, '...'), $i['dpi'], mb_strimwidth($i['prendas'], 0, 32, '...'),
            $i['fecha_vencimiento'], $i['fecha_limite_rescate'], $i['dias_atraso'] . 'd',
            'Q ' . number_format($i['valor_tasacion'], 2), 'Q ' . number_format($i['capital_pendiente'], 2),
            number_format($i['ltv_pct'], 2) . '%', $i['semaforo'],
        ], $data['items']);

        return $this->renderPdfInstitucional(
            $request,
            'Cartera con Garantía Prendaria y Cobertura LTV',
            'Corte al ' . now()->format('d/m/Y'),
            [
                'Créditos' => $data['estadisticas']['total_creditos'],
                'Avalúo Total' => 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
                'Saldo Capital' => 'Q ' . number_format($data['estadisticas']['capital_pendiente'], 2),
                'LTV Promedio' => number_format($data['estadisticas']['ltv_promedio_pct'], 2) . '%',
            ],
            $headers,
            $rows,
            'cartera-garantia-ltv-' . now()->format('Y-m-d') . '.pdf',
            [6, 7, 8, 9],
            ['TOTALES', $data['estadisticas']['total_creditos'] . ' créditos', '', '', '', '', '', 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2), 'Q ' . number_format($data['estadisticas']['capital_pendiente'], 2), number_format($data['estadisticas']['ltv_promedio_pct'], 2) . '%', ''],
            'landscape',
            ['Elaboró', 'Jefe de Cartera', 'Vo. Bo. Gerencia']
        );
    }

    public function excelCarteraLtv(Request $request)
    {
        $data = $this->buildCarteraLtvData($request);
        $headers = ['Código Crédito', 'Cliente', 'DPI', 'Teléfono', 'Sucursal', 'Valuador', 'Producto', 'Categoría', 'Prenda', 'Serie / Bóveda', 'F. Empeño', 'F. Vencimiento', 'Límite Rescate', 'Días Atraso', 'Avalúo', 'Prestado', 'Saldo Capital', 'Interés Pend.', 'Mora Pend.', 'LTV %', 'Cobertura %', 'Semáforo'];
        $rows = array_map(fn ($i) => [
            $i['numero_credito'], $i['cliente'], $i['dpi'], $i['telefono'], $i['sucursal'], $i['valuador'],
            $i['producto'], $i['categoria'], $i['prendas'], $i['serie_ubicacion'], $i['fecha_desembolso'],
            $i['fecha_vencimiento'], $i['fecha_limite_rescate'], (int) $i['dias_atraso'],
            (float) $i['valor_tasacion'], (float) $i['monto_prestado'], (float) $i['capital_pendiente'],
            (float) $i['interes_pendiente'], (float) $i['mora_pendiente'],
            (float) $i['ltv_pct'], (float) $i['cobertura_pct'], $i['semaforo'],
        ], $data['items']);
        $summary = [[
            'TOTALES', $data['estadisticas']['total_creditos'] . ' créditos', '', '', '', '', '', '', '', '', '', '', '', '',
            (float) $data['estadisticas']['total_avaluo'],
            round(array_sum(array_column($data['items'], 'monto_prestado')), 2),
            (float) $data['estadisticas']['capital_pendiente'],
            round(array_sum(array_column($data['items'], 'interes_pendiente')), 2),
            round(array_sum(array_column($data['items'], 'mora_pendiente')), 2),
            (float) $data['estadisticas']['ltv_promedio_pct'],
            (float) $data['estadisticas']['cobertura_promedio_pct'],
            '',
        ]];

        return $this->descargarExcelInstitucional(
            $request,
            'Cartera Garantía LTV',
            'Cartera con Garantía Prendaria y Cobertura LTV',
            'Corte al ' . now()->format('d/m/Y'),
            ['Créditos' => $data['estadisticas']['total_creditos'], 'Avalúo' => (float) $data['estadisticas']['total_avaluo'], 'Saldo Capital' => (float) $data['estadisticas']['capital_pendiente']],
            $headers,
            $rows,
            $summary,
            'Cartera_Garantia_LTV_' . now()->format('Y-m-d') . '.xlsx',
            [14, 15, 16, 17, 18],
            [19, 20],
            [0, 2, 3, 9]
        );
    }

    // =========================================================================
    // 3. ARQUEO FÍSICO DE BÓVEDA DE PRENDAS (CRUCE 1 A 1 CON HUÉRFANOS)
    // =========================================================================

    private function buildArqueoBovedaData(Request $request): array
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $categoriaId = $request->input('categoria_id');

        $prendasQ = Prenda::with(['categoriaProducto', 'creditoPrendario.cliente', 'sucursal'])
            ->where('estado', 'en_custodia');
        $creditosQ = CreditoPrendario::with(['cliente', 'sucursal', 'prendas'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->where('capital_pendiente', '>', 0);

        if ($sucursalId) {
            $prendasQ->where('sucursal_id', $sucursalId);
            $creditosQ->where('sucursal_id', $sucursalId);
        }
        if ($categoriaId && $categoriaId !== 'todas') {
            $prendasQ->where('categoria_producto_id', (int) $categoriaId);
        }

        $prendas = $prendasQ->orderBy('sucursal_id')->orderBy('ubicacion_fisica')->get();
        $creditosActivos = $creditosQ->get();
        $activosIds = $creditosActivos->pluck('id')->flip()->all();

        $items = [];
        $prendasSinCreditoActivo = 0;
        $creditosSinPrenda = 0;

        foreach ($prendas as $p) {
            $cred = $p->creditoPrendario;
            $tieneActivo = $cred && isset($activosIds[$cred->id]);
            $alerta = $tieneActivo ? 'OK — Cuadrado' : 'ALERTA: Prenda en custodia sin crédito activo';
            if (!$tieneActivo) {
                $prendasSinCreditoActivo++;
            }

            $items[] = [
                'sucursal' => $p->sucursal?->nombre ?? '—',
                'ubicacion' => trim(($p->ubicacion_fisica ?: '') . ' ' . ($p->seccion ?: '') . ' ' . ($p->estante ?: '')) ?: 'Sin ubicación',
                'codigo_prenda' => (string) $p->codigo_prenda,
                'numero_credito' => (string) ($cred?->numero_credito ?? 'SIN CRÉDITO'),
                'categoria' => $p->categoriaProducto?->nombre ?? '—',
                'descripcion' => trim((string) $p->descripcion . ($p->serie ? " (Serie: {$p->serie})" : '')),
                'estado_prenda' => (string) $p->estado,
                'valor_tasacion' => round((float) ($p->valor_tasacion ?? 0), 2),
                'capital_pendiente' => round((float) ($cred?->capital_pendiente ?? 0), 2),
                'fecha_ingreso' => $p->fecha_ingreso ? Carbon::parse($p->fecha_ingreso)->format('d/m/Y') : '—',
                'verificacion' => '[  ]',
                'alerta_cruce' => $alerta,
            ];
        }

        // Detectar créditos activos sin ninguna prenda en estado en_custodia
        foreach ($creditosActivos as $c) {
            $enCustodia = $c->prendas->where('estado', 'en_custodia')->count();
            if ($enCustodia === 0) {
                $creditosSinPrenda++;
                $items[] = [
                    'sucursal' => $c->sucursal?->nombre ?? '—',
                    'ubicacion' => 'NO REGISTRADA',
                    'codigo_prenda' => 'SIN PRENDA',
                    'numero_credito' => (string) $c->numero_credito,
                    'categoria' => '—',
                    'descripcion' => 'CRÉDITO ACTIVO SIN PRENDA EN CUSTODIA (' . trim(($c->cliente?->nombres ?? '') . ' ' . ($c->cliente?->apellidos ?? '')) . ')',
                    'estado_prenda' => 'FALTANTE',
                    'valor_tasacion' => round((float) ($c->valor_tasacion ?? 0), 2),
                    'capital_pendiente' => round((float) $c->capital_pendiente, 2),
                    'fecha_ingreso' => $c->fecha_desembolso ? Carbon::parse($c->fecha_desembolso)->format('d/m/Y') : '—',
                    'verificacion' => '[!]',
                    'alerta_cruce' => 'CRÍTICA: Crédito activo sin prenda en custodia',
                ];
            }
        }

        $estadisticas = [
            'prendas_custodia' => $prendas->count(),
            'creditos_activos' => $creditosActivos->count(),
            'prendas_huerfanas' => $prendasSinCreditoActivo,
            'creditos_sin_prenda' => $creditosSinPrenda,
            'total_avaluo' => round(array_sum(array_column($items, 'valor_tasacion')), 2),
            'total_capital' => round(array_sum(array_column($items, 'capital_pendiente')), 2),
        ];

        return compact('items', 'estadisticas');
    }

    public function vistaPreviaArqueoBoveda(Request $request)
    {
        $data = $this->buildArqueoBovedaData($request);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfArqueoBoveda(Request $request)
    {
        $data = $this->buildArqueoBovedaData($request);
        $headers = ['Ubicación', 'Cód. Prenda', 'Crédito', 'Categoría', 'Descripción / Serie', 'Avalúo', 'Saldo Cap.', 'Verif.', 'Estado Cruce'];
        $rows = array_map(fn ($i) => [
            $i['ubicacion'], $i['codigo_prenda'], $i['numero_credito'], $i['categoria'],
            mb_strimwidth($i['descripcion'], 0, 42, '...'),
            'Q ' . number_format($i['valor_tasacion'], 2), 'Q ' . number_format($i['capital_pendiente'], 2),
            $i['verificacion'], $i['alerta_cruce'],
        ], $data['items']);

        return $this->renderPdfInstitucional(
            $request,
            'Arqueo Físico de Bóveda de Prendas (Cruce 1 a 1)',
            'Corte al ' . now()->format('d/m/Y'),
            [
                'Prendas Custodia' => $data['estadisticas']['prendas_custodia'],
                'Créditos Activos' => $data['estadisticas']['creditos_activos'],
                'Prendas sin Créd.' => $data['estadisticas']['prendas_huerfanas'],
                'Créd. sin Prenda' => $data['estadisticas']['creditos_sin_prenda'],
            ],
            $headers,
            $rows,
            'arqueo-fisico-boveda-' . now()->format('Y-m-d') . '.pdf',
            [5, 6],
            ['TOTALES', $data['estadisticas']['prendas_custodia'] . ' prendas', '', '', '', 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2), 'Q ' . number_format($data['estadisticas']['total_capital'], 2), '', ''],
            'landscape',
            ['Custodio de Bóveda', 'Auditor / Verificador Físico', 'Vo. Bo. Gerencia']
        );
    }

    public function excelArqueoBoveda(Request $request)
    {
        $data = $this->buildArqueoBovedaData($request);
        $headers = ['Sucursal', 'Ubicación / Anaquel', 'Código Prenda', 'Código Crédito', 'Categoría', 'Descripción / Serie', 'Estado Prenda', 'Valor Avalúo', 'Saldo Capital', 'Fecha Ingreso', 'Verificación Física', 'Resultado Cruce'];
        $rows = array_map(fn ($i) => [
            $i['sucursal'], $i['ubicacion'], $i['codigo_prenda'], $i['numero_credito'], $i['categoria'],
            $i['descripcion'], $i['estado_prenda'], (float) $i['valor_tasacion'], (float) $i['capital_pendiente'],
            $i['fecha_ingreso'], $i['verificacion'], $i['alerta_cruce'],
        ], $data['items']);
        $summary = [['TOTALES', '', $data['estadisticas']['prendas_custodia'] . ' prendas', '', '', '', '', (float) $data['estadisticas']['total_avaluo'], (float) $data['estadisticas']['total_capital'], '', '', '']];

        return $this->descargarExcelInstitucional(
            $request,
            'Arqueo Bóveda Prendas',
            'Arqueo Físico de Bóveda de Prendas (Cruce 1 a 1)',
            'Corte al ' . now()->format('d/m/Y'),
            ['Prendas' => $data['estadisticas']['prendas_custodia'], 'Huérfanas' => $data['estadisticas']['prendas_huerfanas'], 'Sin Prenda' => $data['estadisticas']['creditos_sin_prenda']],
            $headers,
            $rows,
            $summary,
            'Arqueo_Fisico_Boveda_' . now()->format('Y-m-d') . '.xlsx',
            [7, 8],
            [],
            [2, 3]
        );
    }

    // =========================================================================
    // 4. DESEMPEÑO DE VALUADORES / TASADORES
    // =========================================================================

    private function buildValuadoresData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $query = CreditoPrendario::with(['tasador', 'cajero', 'sucursal', 'prendas'])
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(fn ($q2) => $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]));
            });

        if ($sucursalId) {
            $query->where('sucursal_id', $sucursalId);
        }

        $grupos = [];
        foreach ($query->get() as $c) {
            $nombre = $c->tasador?->name ?? $c->cajero?->name ?? 'Sin Asignar';
            $suc = $c->sucursal?->nombre ?? '—';
            $key = $nombre . '|' . $suc;
            if (!isset($grupos[$key])) {
                $grupos[$key] = [
                    'valuador' => $nombre,
                    'sucursal' => $suc,
                    'empenos_evaluados' => 0,
                    'total_avalado' => 0.0,
                    'total_prestado' => 0.0,
                    'rescatados' => 0,
                    'refrendos' => 0,
                    'adjudicados' => 0,
                    'perdida_remates' => 0.0,
                ];
            }
            $avaluo = (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $prestado = (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0);

            $grupos[$key]['empenos_evaluados']++;
            $grupos[$key]['total_avalado'] += $avaluo;
            $grupos[$key]['total_prestado'] += $prestado;
            $grupos[$key]['refrendos'] += (int) ($c->refrendos_realizados ?? 0);

            if (in_array($c->estado, ['pagado', 'liquidado', 'recuperado', 'rescatado'], true)) {
                $grupos[$key]['rescatados']++;
            } elseif (in_array($c->estado, ['rematado', 'vendido', 'incobrable'], true)) {
                $grupos[$key]['adjudicados']++;
                $venta = (float) $c->prendas->sum('precio_venta');
                if ($venta > 0 && $venta < $prestado) {
                    $grupos[$key]['perdida_remates'] += ($prestado - $venta);
                }
            }
        }

        $items = [];
        foreach ($grupos as $g) {
            $ltv = $this->calculoService->calcularLTV($g['total_prestado'], $g['total_avalado']);
            $pctAdj = $g['empenos_evaluados'] > 0 ? round(($g['adjudicados'] / $g['empenos_evaluados']) * 100, 2) : 0.0;
            $items[] = [
                'valuador' => $g['valuador'],
                'sucursal' => $g['sucursal'],
                'empenos_evaluados' => $g['empenos_evaluados'],
                'total_avalado' => round($g['total_avalado'], 2),
                'total_prestado' => round($g['total_prestado'], 2),
                'ltv_pct' => $ltv,
                'rescatados' => $g['rescatados'],
                'refrendos' => $g['refrendos'],
                'adjudicados' => $g['adjudicados'],
                'adjudicacion_pct' => $pctAdj,
                'perdida_remates' => round($g['perdida_remates'], 2),
            ];
        }

        usort($items, fn ($a, $b) => $b['total_prestado'] <=> $a['total_prestado']);

        $estadisticas = [
            'total_valuadores' => count($items),
            'total_empenos' => array_sum(array_column($items, 'empenos_evaluados')),
            'total_avalado' => round(array_sum(array_column($items, 'total_avalado')), 2),
            'total_prestado' => round(array_sum(array_column($items, 'total_prestado')), 2),
            'total_perdidas' => round(array_sum(array_column($items, 'perdida_remates')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaValuadores(Request $request)
    {
        $data = $this->buildValuadoresData($request);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfValuadores(Request $request)
    {
        $data = $this->buildValuadoresData($request);
        $headers = ['Valuador', 'Sucursal', 'Empeños', 'Avalado', 'Prestado', 'LTV %', 'Rescat.', 'Refrendos', 'Adjudic.', '% Adj.', 'Pérdida Rem.'];
        $rows = array_map(fn ($i) => [
            $i['valuador'], $i['sucursal'], $i['empenos_evaluados'],
            'Q ' . number_format($i['total_avalado'], 2), 'Q ' . number_format($i['total_prestado'], 2),
            number_format($i['ltv_pct'], 2) . '%', $i['rescatados'], $i['refrendos'], $i['adjudicados'],
            number_format($i['adjudicacion_pct'], 2) . '%', 'Q ' . number_format($i['perdida_remates'], 2),
        ], $data['items']);

        return $this->renderPdfInstitucional(
            $request,
            'Desempeño de Valuadores / Tasadores',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Valuadores' => $data['estadisticas']['total_valuadores'], 'Avalado' => 'Q ' . number_format($data['estadisticas']['total_avalado'], 2), 'Prestado' => 'Q ' . number_format($data['estadisticas']['total_prestado'], 2), 'Pérdidas' => 'Q ' . number_format($data['estadisticas']['total_perdidas'], 2)],
            $headers,
            $rows,
            "desempeno-valuadores-{$data['fechaInicio']}-al-{$data['fechaFin']}.pdf",
            [2, 3, 4, 5, 6, 7, 8, 9, 10],
            ['TOTALES', '', $data['estadisticas']['total_empenos'], 'Q ' . number_format($data['estadisticas']['total_avalado'], 2), 'Q ' . number_format($data['estadisticas']['total_prestado'], 2), '', '', '', '', '', 'Q ' . number_format($data['estadisticas']['total_perdidas'], 2)],
            'landscape',
            ['Elaboró', 'Gerencia de Operaciones']
        );
    }

    public function excelValuadores(Request $request)
    {
        $data = $this->buildValuadoresData($request);
        $headers = ['Valuador', 'Sucursal', 'Empeños Evaluados', 'Total Avalado', 'Total Prestado', 'LTV Promedio %', 'Rescatados', 'Refrendos', 'Adjudicados', '% Adjudicación', 'Pérdida Acumulada'];
        $rows = array_map(fn ($i) => [
            $i['valuador'], $i['sucursal'], (int) $i['empenos_evaluados'], (float) $i['total_avalado'], (float) $i['total_prestado'],
            (float) $i['ltv_pct'], (int) $i['rescatados'], (int) $i['refrendos'], (int) $i['adjudicados'], (float) $i['adjudicacion_pct'], (float) $i['perdida_remates'],
        ], $data['items']);
        $summary = [['TOTALES', '', $data['estadisticas']['total_empenos'], (float) $data['estadisticas']['total_avalado'], (float) $data['estadisticas']['total_prestado'], '', '', '', '', '', (float) $data['estadisticas']['total_perdidas']]];

        return $this->descargarExcelInstitucional(
            $request,
            'Desempeño Valuadores',
            'Desempeño de Valuadores / Tasadores',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Valuadores' => $data['estadisticas']['total_valuadores'], 'Prestado' => (float) $data['estadisticas']['total_prestado'], 'Pérdidas' => (float) $data['estadisticas']['total_perdidas']],
            $headers,
            $rows,
            $summary,
            "Desempeno_Valuadores_{$data['fechaInicio']}_al_{$data['fechaFin']}.xlsx",
            [3, 4, 10],
            [5, 9]
        );
    }

    // =========================================================================
    // 5. INGRESOS POR CUSTODIA, ALMACENAJE Y SEGUROS DE PRENDAS
    // =========================================================================

    private function buildCustodiaAlmacenajeData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $query = CreditoMovimiento::with(['creditoPrendario.cliente', 'sucursal', 'usuario'])
            ->where('estado', 'activo')
            ->where('otros_cargos', '>', 0)
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId) {
            $query->where('sucursal_id', $sucursalId);
        }

        $items = $query->orderByDesc('fecha_movimiento')->get()->map(function ($m) {
            $cli = $m->creditoPrendario?->cliente;
            return [
                'fecha_registro' => $m->fecha_registro ? Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
                'numero_recibo' => (string) ($m->numero_recibo ?: $m->numero_movimiento),
                'numero_credito' => (string) ($m->creditoPrendario?->numero_credito ?? '—'),
                'cliente' => $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : '—',
                'forma_pago' => ucfirst((string) ($m->forma_pago ?? 'efectivo')),
                'otros_cargos' => round((float) $m->otros_cargos, 2),
                'monto_total' => round((float) $m->monto_total, 2),
                'concepto' => (string) ($m->concepto ?: $m->observaciones ?: 'Almacenaje / Custodia / Seguro'),
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_operaciones' => count($items),
            'total_custodia_cargos' => round(array_sum(array_column($items, 'otros_cargos')), 2),
            'total_recibos' => round(array_sum(array_column($items, 'monto_total')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaCustodiaAlmacenaje(Request $request)
    {
        $data = $this->buildCustodiaAlmacenajeData($request);
        return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
    }

    public function pdfCustodiaAlmacenaje(Request $request)
    {
        $data = $this->buildCustodiaAlmacenajeData($request);
        $headers = ['Fecha / Hora', 'Recibo', 'Crédito', 'Cliente', 'Forma Pago', 'Custodia / Almacenaje', 'Total Recibo', 'Cajero'];
        $rows = array_map(fn ($i) => [
            $i['fecha_registro'], $i['numero_recibo'], $i['numero_credito'], $i['cliente'], $i['forma_pago'],
            'Q ' . number_format($i['otros_cargos'], 2), 'Q ' . number_format($i['monto_total'], 2), $i['cajero'],
        ], $data['items']);

        return $this->renderPdfInstitucional(
            $request,
            'Ingresos por Custodia, Almacenaje y Seguros de Prendas',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Operaciones' => $data['estadisticas']['total_operaciones'], 'Total Custodia / Cargos' => 'Q ' . number_format($data['estadisticas']['total_custodia_cargos'], 2)],
            $headers,
            $rows,
            "ingresos-custodia-almacenaje-{$data['fechaInicio']}-al-{$data['fechaFin']}.pdf",
            [5, 6],
            ['TOTALES', $data['estadisticas']['total_operaciones'] . ' op.', '', '', '', 'Q ' . number_format($data['estadisticas']['total_custodia_cargos'], 2), 'Q ' . number_format($data['estadisticas']['total_recibos'], 2), '']
        );
    }

    public function excelCustodiaAlmacenaje(Request $request)
    {
        $data = $this->buildCustodiaAlmacenajeData($request);
        $headers = ['Fecha / Hora', 'No. Recibo', 'No. Crédito', 'Cliente', 'Forma Pago', 'Custodia / Almacenaje / Seguro', 'Total Recibo', 'Concepto', 'Cajero', 'Sucursal'];
        $rows = array_map(fn ($i) => [$i['fecha_registro'], $i['numero_recibo'], $i['numero_credito'], $i['cliente'], $i['forma_pago'], (float) $i['otros_cargos'], (float) $i['monto_total'], $i['concepto'], $i['cajero'], $i['sucursal']], $data['items']);
        $summary = [['TOTALES', $data['estadisticas']['total_operaciones'] . ' op.', '', '', '', (float) $data['estadisticas']['total_custodia_cargos'], (float) $data['estadisticas']['total_recibos'], '', '', '']];

        return $this->descargarExcelInstitucional(
            $request,
            'Custodia y Almacenaje',
            'Ingresos por Custodia, Almacenaje y Seguros de Prendas',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            ['Operaciones' => $data['estadisticas']['total_operaciones'], 'Total Custodia' => (float) $data['estadisticas']['total_custodia_cargos']],
            $headers,
            $rows,
            $summary,
            "Ingresos_Custodia_Almacenaje_{$data['fechaInicio']}_al_{$data['fechaFin']}.xlsx",
            [5, 6],
            [],
            [1, 2]
        );
    }
}

