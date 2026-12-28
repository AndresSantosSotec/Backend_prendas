<?php

namespace App\Http\Controllers;

use App\Exports\PaqueteGerencialExport;
use App\Exports\ReporteTablaExport;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Models\Prenda;
use App\Models\Sucursal;
use App\Models\VentaDetalle;
use App\Services\PagoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;

class ReporteGerencialController extends Controller
{
    public function __construct(private readonly PagoService $pagoService)
    {
    }

    // =========================================================================
    // 1. ANTIGÜEDAD DE CARTERA (AGING / MORA POR TRAMOS)
    // =========================================================================

    private function buildAntiguedadCarteraData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $categoriaId = $request->input('categoria_id');
        $hoy = Carbon::now()->startOfDay();

        $query = CreditoPrendario::with(['prendas'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->where('capital_pendiente', '>', 0);

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }
        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('prendas', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }

        $tramos = [
            'al_dia' => ['tramo' => 'Al Día (No Vencidos)', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
            '1_7' => ['tramo' => '1 a 7 días de atraso', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
            '8_15' => ['tramo' => '8 a 15 días de atraso', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
            '16_30' => ['tramo' => '16 a 30 días de atraso', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
            '31_60' => ['tramo' => '31 a 60 días de atraso', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
            '61_mas' => ['tramo' => 'Más de 60 días de atraso', 'contratos' => 0, 'capital' => 0.0, 'interes' => 0.0, 'mora' => 0.0, 'total' => 0.0],
        ];

        $creditos = $query->get();
        foreach ($creditos as $c) {
            $diasAtraso = 0;
            if ($c->fecha_vencimiento) {
                $venc = Carbon::parse($c->fecha_vencimiento)->startOfDay();
                if ($hoy->gt($venc)) {
                    $diasAtraso = (int) $venc->diffInDays($hoy);
                }
            }

            $bucket = match (true) {
                $diasAtraso <= 0 => 'al_dia',
                $diasAtraso <= 7 => '1_7',
                $diasAtraso <= 15 => '8_15',
                $diasAtraso <= 30 => '16_30',
                $diasAtraso <= 60 => '31_60',
                default => '61_mas',
            };

            $deuda = $this->pagoService->calcularDeudaAlDia($c);
            $cap = (float) ($deuda['capital_pendiente'] ?? $c->capital_pendiente);
            $int = (float) ($deuda['interes_acumulado'] ?? 0);
            $mor = (float) ($deuda['mora_acumulada'] ?? 0);
            $tot = (float) ($deuda['total_para_liquidar'] ?? ($cap + $int + $mor));

            $tramos[$bucket]['contratos']++;
            $tramos[$bucket]['capital'] += $cap;
            $tramos[$bucket]['interes'] += $int;
            $tramos[$bucket]['mora'] += $mor;
            $tramos[$bucket]['total'] += $tot;
        }

        $totalCapital = array_sum(array_column($tramos, 'capital'));
        $items = [];
        foreach ($tramos as $key => $t) {
            $pct = $totalCapital > 0 ? ($t['capital'] / $totalCapital) * 100 : 0.0;
            $items[] = [
                'tramo' => $t['tramo'],
                'contratos' => $t['contratos'],
                'capital_pendiente' => round($t['capital'], 2),
                'interes_pendiente' => round($t['interes'], 2),
                'mora_pendiente' => round($t['mora'], 2),
                'total_adeudado' => round($t['total'], 2),
                'porcentaje_cartera' => round($pct, 2),
            ];
        }

        $capitalVencido = round($totalCapital - $tramos['al_dia']['capital'], 2);
        $indiceMora = $totalCapital > 0 ? round(($capitalVencido / $totalCapital) * 100, 2) : 0.0;

        $estadisticas = [
            'total_contratos' => $creditos->count(),
            'capital_total' => round($totalCapital, 2),
            'capital_al_dia' => round($tramos['al_dia']['capital'], 2),
            'capital_vencido' => $capitalVencido,
            'indice_mora_pct' => $indiceMora,
        ];

        return compact('items', 'estadisticas');
    }

    public function vistaPreviaAntiguedadCartera(Request $request)
    {
        $data = $this->buildAntiguedadCarteraData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
        ]);
    }

    public function generarPDFAntiguedadCartera(Request $request)
    {
        $data = $this->buildAntiguedadCarteraData($request);
        $headers = ['Tramo de Antigüedad', 'Contratos', 'Capital Pendiente', 'Interés Acum.', 'Mora Acum.', 'Total Cartera', '% Cartera'];
        $rows = array_map(fn ($it) => [
            $it['tramo'], $it['contratos'],
            'Q ' . number_format($it['capital_pendiente'], 2),
            'Q ' . number_format($it['interes_pendiente'], 2),
            'Q ' . number_format($it['mora_pendiente'], 2),
            'Q ' . number_format($it['total_adeudado'], 2),
            number_format($it['porcentaje_cartera'], 2) . '%',
        ], $data['items']);
        $kpis = [
            'Contratos Activos' => $data['estadisticas']['total_contratos'],
            'Capital Total' => 'Q ' . number_format($data['estadisticas']['capital_total'], 2),
            'Capital Vencido' => 'Q ' . number_format($data['estadisticas']['capital_vencido'], 2),
            'Índice de Mora' => number_format($data['estadisticas']['indice_mora_pct'], 2) . '%',
        ];
        $totales = [
            'TOTAL CARTERA',
            $data['estadisticas']['total_contratos'],
            'Q ' . number_format($data['estadisticas']['capital_total'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'interes_pendiente')), 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'mora_pendiente')), 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'total_adeudado')), 2),
            '100.00%',
        ];

        return $this->renderTablaPDF(
            'Antigüedad de Cartera (Aging / Mora por Tramos)',
            'Corte al ' . now()->format('d/m/Y'),
            $kpis,
            $headers,
            $rows,
            'antiguedad-cartera-' . now()->format('Y-m-d') . '.pdf',
            [1, 2, 3, 4, 5, 6],
            $totales
        );
    }

    public function generarExcelAntiguedadCartera(Request $request)
    {
        $data = $this->buildAntiguedadCarteraData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        return Excel::download(
            $this->makeAntiguedadSheet($data, $usuario),
            'Antiguedad_Cartera_' . now()->format('Y-m-d') . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    private function makeAntiguedadSheet(array $data, string $usuario): ReporteTablaExport
    {
        $headers = ['Tramo de Antigüedad', 'Contratos', 'Capital Pendiente', 'Interés Acumulado', 'Mora Acumulada', 'Total Cartera', '% Cartera'];
        $rows = array_map(fn ($it) => [
            $it['tramo'], (int) $it['contratos'],
            (float) $it['capital_pendiente'], (float) $it['interes_pendiente'],
            (float) $it['mora_pendiente'], (float) $it['total_adeudado'],
            (float) $it['porcentaje_cartera'],
        ], $data['items']);
        $summaryRows = [[
            'TOTAL CARTERA',
            (int) $data['estadisticas']['total_contratos'],
            (float) $data['estadisticas']['capital_total'],
            round(array_sum(array_column($data['items'], 'interes_pendiente')), 2),
            round(array_sum(array_column($data['items'], 'mora_pendiente')), 2),
            round(array_sum(array_column($data['items'], 'total_adeudado')), 2),
            100.0,
        ]];
        $kpis = [
            'Contratos' => (int) $data['estadisticas']['total_contratos'],
            'Capital Total' => (float) $data['estadisticas']['capital_total'],
            'Capital Vencido' => (float) $data['estadisticas']['capital_vencido'],
        ];

        return new ReporteTablaExport(
            'Antigüedad Cartera',
            'Antigüedad de Cartera (Aging / Mora por Tramos)',
            'Corte al ' . now()->format('d/m/Y') . ' | Índice de Mora: ' . number_format($data['estadisticas']['indice_mora_pct'], 2) . '%',
            $kpis,
            $headers,
            $rows,
            $summaryRows,
            [2, 3, 4, 5],
            [6],
            $usuario
        );
    }

    // =========================================================================
    // 2. PRÓXIMOS A VENCER (COBRANZA PREVENTIVA)
    // =========================================================================

    private function buildProximosVencerData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $categoriaId = $request->input('categoria_id');
        $diasAnticipacion = (int) ($request->input('dias_anticipacion') ?: 7);
        $buscar = trim((string) $request->input('buscar', ''));
        $hoy = Carbon::now()->startOfDay();
        $limite = $hoy->copy()->addDays($diasAnticipacion);

        $query = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])
            ->whereIn('estado', ['vigente'])
            ->where('capital_pendiente', '>', 0)
            ->whereNotNull('fecha_vencimiento')
            ->whereDate('fecha_vencimiento', '>=', $hoy->toDateString())
            ->whereDate('fecha_vencimiento', '<=', $limite->toDateString());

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
                    ->orWhereHas('cliente', fn ($qcl) => $qcl->where('nombres', 'like', $like)->orWhere('apellidos', 'like', $like)->orWhere('telefono', 'like', $like))
                    ->orWhereHas('prendas', fn ($qp) => $qp->where('descripcion', 'like', $like));
            });
        }

        $creditos = $query->orderBy('fecha_vencimiento', 'asc')->get();

        $items = $creditos->map(function (CreditoPrendario $c) use ($hoy) {
            $venc = Carbon::parse($c->fecha_vencimiento)->startOfDay();
            $diasRestantes = (int) $hoy->diffInDays($venc);
            $deuda = $this->pagoService->calcularDeudaAlDia($c);
            $cliente = $c->cliente;
            $prendas = $c->prendas->map(fn ($p) => trim((string) $p->descripcion))->filter()->implode(' | ') ?: '—';

            return [
                'id' => $c->id,
                'numero_credito' => $c->numero_credito,
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'telefono' => $cliente?->telefono ?? '—',
                'prendas' => $prendas,
                'fecha_vencimiento' => $venc->format('d/m/Y'),
                'dias_restantes' => $diasRestantes,
                'capital_pendiente' => round((float) ($deuda['capital_pendiente'] ?? $c->capital_pendiente), 2),
                'interes_pendiente' => round((float) ($deuda['interes_acumulado'] ?? 0), 2),
                'total_adeudado' => round((float) ($deuda['total_para_liquidar'] ?? 0), 2),
                'sucursal' => $c->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $estadisticas = [
            'total_contratos' => count($items),
            'vencen_hoy' => count(array_filter($items, fn ($i) => $i['dias_restantes'] === 0)),
            'capital_por_vencer' => round(array_sum(array_column($items, 'capital_pendiente')), 2),
            'interes_proyectado' => round(array_sum(array_column($items, 'interes_pendiente')), 2),
        ];

        return compact('items', 'estadisticas', 'diasAnticipacion');
    }

    public function vistaPreviaProximosVencer(Request $request)
    {
        $data = $this->buildProximosVencerData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
        ]);
    }

    public function generarPDFProximosVencer(Request $request)
    {
        $data = $this->buildProximosVencerData($request);
        $headers = ['#', 'No. Crédito', 'Cliente', 'Teléfono', 'Prenda(s)', 'Vencimiento', 'Días Rest.', 'Capital', 'Interés', 'Liquidación'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['numero_credito'], $it['cliente'], $it['telefono'],
                mb_strimwidth($it['prendas'], 0, 42, '...'), $it['fecha_vencimiento'],
                $it['dias_restantes'] === 0 ? 'HOY' : $it['dias_restantes'] . ' d',
                'Q ' . number_format($it['capital_pendiente'], 2),
                'Q ' . number_format($it['interes_pendiente'], 2),
                'Q ' . number_format($it['total_adeudado'], 2),
            ];
        }
        $kpis = [
            'Contratos' => $data['estadisticas']['total_contratos'],
            'Vencen Hoy' => $data['estadisticas']['vencen_hoy'],
            'Capital por Vencer' => 'Q ' . number_format($data['estadisticas']['capital_por_vencer'], 2),
            'Interés Proyectado' => 'Q ' . number_format($data['estadisticas']['interes_proyectado'], 2),
        ];
        $totales = [
            '', 'TOTALES', $data['estadisticas']['total_contratos'] . ' contratos', '', '', '', '',
            'Q ' . number_format($data['estadisticas']['capital_por_vencer'], 2),
            'Q ' . number_format($data['estadisticas']['interes_proyectado'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'total_adeudado')), 2),
        ];

        return $this->renderTablaPDF(
            "Contratos Próximos a Vencer (Próximos {$data['diasAnticipacion']} días)",
            'Corte al ' . now()->format('d/m/Y'),
            $kpis,
            $headers,
            $rows,
            'proximos-a-vencer-' . now()->format('Y-m-d') . '.pdf',
            [6, 7, 8, 9],
            $totales
        );
    }

    public function generarExcelProximosVencer(Request $request)
    {
        $data = $this->buildProximosVencerData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['No. Crédito', 'Cliente', 'Teléfono', 'Prenda(s)', 'Fecha Vencimiento', 'Días Restantes', 'Capital Pendiente', 'Interés al Día', 'Total Liquidación', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['numero_credito'], $it['cliente'], $it['telefono'], $it['prendas'],
            $it['fecha_vencimiento'], (int) $it['dias_restantes'],
            (float) $it['capital_pendiente'], (float) $it['interes_pendiente'], (float) $it['total_adeudado'],
            $it['sucursal'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_contratos'] . ' contratos', '', '', '', '',
            (float) $data['estadisticas']['capital_por_vencer'],
            (float) $data['estadisticas']['interes_proyectado'],
            round(array_sum(array_column($data['items'], 'total_adeudado')), 2),
            '',
        ]];
        $kpis = [
            'Por Vencer' => (int) $data['estadisticas']['total_contratos'],
            'Vencen Hoy' => (int) $data['estadisticas']['vencen_hoy'],
            'Capital' => (float) $data['estadisticas']['capital_por_vencer'],
            'Interés' => (float) $data['estadisticas']['interes_proyectado'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Próximos a Vencer',
                "Contratos Próximos a Vencer ({$data['diasAnticipacion']} días)",
                'Corte al ' . now()->format('d/m/Y'),
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8],
                [],
                $usuario
            ),
            'Proximos_A_Vencer_' . now()->format('Y-m-d') . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 3. AUDITORÍA DE DESCUENTOS, CONDONACIONES Y ANULACIONES
    // =========================================================================

    private function buildAuditoriaDescuentosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $buscar = trim((string) $request->input('buscar', ''));

        $items = [];

        // A) Movimientos con condonación, reversión, anulación o descuento en observaciones/datos_adicionales
        $movsQ = CreditoMovimiento::with(['creditoPrendario.cliente', 'usuario', 'sucursal'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin)
            ->where(function ($q) {
                $q->whereIn('tipo_movimiento', ['condonacion', 'reversion', 'ajuste'])
                    ->orWhereIn('estado', ['reversado', 'anulado'])
                    ->orWhere('observaciones', 'like', '%descuento%')
                    ->orWhere('observaciones', 'like', '%condon%');
            });

        if ($sucursalId && $sucursalId !== 'todas') {
            $movsQ->where('sucursal_id', (int) $sucursalId);
        }

        foreach ($movsQ->orderByDesc('fecha_movimiento')->get() as $m) {
            $credito = $m->creditoPrendario;
            $cliente = $credito?->cliente;
            $extra = is_array($m->datos_adicionales) ? $m->datos_adicionales : [];
            $montoDescuento = (float) ($extra['monto_descuento'] ?? $extra['descuento'] ?? 0);

            $tipoEvento = match (true) {
                in_array($m->estado, ['reversado', 'anulado'], true) || $m->tipo_movimiento === 'reversion' => 'Anulación / Reversión Pago',
                $m->tipo_movimiento === 'condonacion' => 'Condonación',
                $montoDescuento > 0 || str_contains(mb_strtolower((string) $m->observaciones), 'descuento') => 'Descuento en Pago',
                default => 'Ajuste Manual',
            };

            $items[] = [
                'fecha_registro' => $m->fecha_registro ? Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
                'tipo_evento' => $tipoEvento,
                'numero_credito' => $credito?->numero_credito ?? '—',
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'monto_afectado' => round($montoDescuento > 0 ? $montoDescuento : (float) $m->monto_total, 2),
                'motivo' => trim((string) ($m->motivo_reversion ?: $m->observaciones ?: $m->concepto ?: '—')),
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
            ];
        }

        // B) Créditos anulados/rechazados o con descuento de interés otorgado en el período
        $credQ = CreditoPrendario::with(['cliente', 'cajero', 'sucursal'])
            ->whereDate('updated_at', '>=', $fechaInicio)
            ->whereDate('updated_at', '<=', $fechaFin)
            ->where(function ($q) {
                $q->whereIn('estado', ['anulado', 'rechazado'])
                    ->orWhere('porcentaje_descuento_interes', '>', 0);
            });

        if ($sucursalId && $sucursalId !== 'todas') {
            $credQ->where('sucursal_id', (int) $sucursalId);
        }

        foreach ($credQ->get() as $c) {
            $cliente = $c->cliente;
            $esAnulado = in_array($c->estado, ['anulado', 'rechazado'], true);
            $items[] = [
                'fecha_registro' => $c->updated_at ? $c->updated_at->format('d/m/Y H:i') : '—',
                'tipo_evento' => $esAnulado ? 'Crédito ' . ucfirst((string) $c->estado) : 'Descuento Tasa (' . number_format((float) $c->porcentaje_descuento_interes, 2) . '%)',
                'numero_credito' => $c->numero_credito,
                'cliente' => $cliente ? trim(($cliente->nombres ?? '') . ' ' . ($cliente->apellidos ?? '')) : '—',
                'monto_afectado' => round((float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0), 2),
                'motivo' => trim((string) ($c->motivo_rechazo ?: $c->descuento_interes_motivo ?: $c->observaciones ?: '—')),
                'cajero' => $c->cajero?->name ?? 'Sistema',
                'sucursal' => $c->sucursal?->nombre ?? '—',
            ];
        }

        if ($buscar !== '') {
            $needle = mb_strtolower($buscar);
            $items = array_values(array_filter($items, fn ($it) =>
                str_contains(mb_strtolower($it['numero_credito']), $needle) ||
                str_contains(mb_strtolower($it['cliente']), $needle) ||
                str_contains(mb_strtolower($it['cajero']), $needle) ||
                str_contains(mb_strtolower($it['tipo_evento']), $needle) ||
                str_contains(mb_strtolower($it['motivo']), $needle)
            ));
        }

        $anulaciones = count(array_filter($items, fn ($i) => str_contains($i['tipo_evento'], 'Anula') || str_contains($i['tipo_evento'], 'Rechaz')));
        $descuentos = count($items) - $anulaciones;

        $estadisticas = [
            'total_eventos' => count($items),
            'total_anulaciones' => $anulaciones,
            'total_descuentos_condonaciones' => $descuentos,
            'monto_total_afectado' => round(array_sum(array_column($items, 'monto_afectado')), 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaAuditoriaDescuentos(Request $request)
    {
        $data = $this->buildAuditoriaDescuentosData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFAuditoriaDescuentos(Request $request)
    {
        $data = $this->buildAuditoriaDescuentosData($request);
        $headers = ['#', 'Fecha / Hora', 'Tipo Evento', 'No. Crédito', 'Cliente', 'Monto Afectado', 'Motivo / Observación', 'Usuario'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['fecha_registro'], $it['tipo_evento'], $it['numero_credito'],
                $it['cliente'], 'Q ' . number_format($it['monto_afectado'], 2),
                mb_strimwidth($it['motivo'], 0, 55, '...'), $it['cajero'],
            ];
        }
        $kpis = [
            'Total Eventos' => $data['estadisticas']['total_eventos'],
            'Anulaciones / Reversiones' => $data['estadisticas']['total_anulaciones'],
            'Descuentos / Condonaciones' => $data['estadisticas']['total_descuentos_condonaciones'],
            'Monto Afectado' => 'Q ' . number_format($data['estadisticas']['monto_total_afectado'], 2),
        ];
        $totales = [
            '', '', 'TOTALES', $data['estadisticas']['total_eventos'] . ' eventos', '',
            'Q ' . number_format($data['estadisticas']['monto_total_afectado'], 2), '', '',
        ];

        return $this->renderTablaPDF(
            'Auditoría de Descuentos, Condonaciones y Anulaciones',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'auditoria-descuentos-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [5],
            $totales
        );
    }

    public function generarExcelAuditoriaDescuentos(Request $request)
    {
        $data = $this->buildAuditoriaDescuentosData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Fecha / Hora', 'Tipo Evento', 'No. Crédito', 'Cliente', 'Monto Afectado', 'Motivo / Observación', 'Usuario', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha_registro'], $it['tipo_evento'], $it['numero_credito'], $it['cliente'],
            (float) $it['monto_afectado'], $it['motivo'], $it['cajero'], $it['sucursal'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_eventos'] . ' eventos', '', '',
            (float) $data['estadisticas']['monto_total_afectado'], '', '', '',
        ]];
        $kpis = [
            'Eventos' => (int) $data['estadisticas']['total_eventos'],
            'Anulaciones' => (int) $data['estadisticas']['total_anulaciones'],
            'Descuentos' => (int) $data['estadisticas']['total_descuentos_condonaciones'],
            'Monto Afectado' => (float) $data['estadisticas']['monto_total_afectado'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Auditoría Descuentos',
                'Auditoría de Descuentos, Condonaciones y Anulaciones',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [4],
                [],
                $usuario
            ),
            'Auditoria_Descuentos_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 4. PRENDAS REMATADAS / VENDIDAS VS. CAPITAL PRESTADO
    // =========================================================================

    private function buildRematesVentasData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $categoriaId = $request->input('categoria_id');
        $buscar = trim((string) $request->input('buscar', ''));

        $query = VentaDetalle::with(['venta.sucursal', 'venta.cliente', 'prenda.categoriaProducto', 'prenda.creditoPrendario'])
            ->whereNotNull('prenda_id')
            ->whereHas('venta', function ($q) use ($fechaInicio, $fechaFin, $sucursalId) {
                $q->whereNotIn('estado', ['cancelada', 'anulada'])
                    ->whereDate('fecha_venta', '>=', $fechaInicio)
                    ->whereDate('fecha_venta', '<=', $fechaFin);
                if ($sucursalId && $sucursalId !== 'todas') {
                    $q->where('sucursal_id', (int) $sucursalId);
                }
            });

        if ($categoriaId && $categoriaId !== 'todas') {
            $query->whereHas('prenda', fn ($qp) => $qp->where('categoria_producto_id', (int) $categoriaId));
        }

        if ($buscar !== '') {
            $like = '%' . $buscar . '%';
            $query->where(function ($q) use ($like) {
                $q->where('descripcion', 'like', $like)
                    ->orWhere('codigo', 'like', $like)
                    ->orWhereHas('prenda', fn ($qp) => $qp->where('codigo_prenda', 'like', $like)->orWhere('descripcion', 'like', $like));
            });
        }

        $detalles = $query->orderByDesc('id')->get();

        $items = $detalles->map(function (VentaDetalle $d) {
            $venta = $d->venta;
            $prenda = $d->prenda;
            $costoPrestamo = (float) ($prenda?->valor_prestamo ?? 0);
            $precioVendido = (float) ($d->total ?: $d->subtotal ?: 0);
            $utilidad = $precioVendido - $costoPrestamo;
            $margenPct = $costoPrestamo > 0 ? ($utilidad / $costoPrestamo) * 100 : 0.0;

            return [
                'fecha_venta' => $venta?->fecha_venta ? Carbon::parse($venta->fecha_venta)->format('d/m/Y') : '—',
                'codigo_venta' => $venta?->codigo_venta ?? '—',
                'numero_credito' => $prenda?->creditoPrendario?->numero_credito ?? '—',
                'codigo_prenda' => $prenda?->codigo_prenda ?? ($d->codigo ?: '—'),
                'categoria' => $prenda?->categoriaProducto?->nombre ?? '—',
                'descripcion' => (string) ($prenda?->descripcion ?: $d->descripcion ?: '—'),
                'valor_prestamo' => round($costoPrestamo, 2),
                'precio_final' => round($precioVendido, 2),
                'utilidad' => round($utilidad, 2),
                'margen' => round($margenPct, 2),
                'sucursal' => $venta?->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $totalCosto = round(array_sum(array_column($items, 'valor_prestamo')), 2);
        $totalVenta = round(array_sum(array_column($items, 'precio_final')), 2);
        $totalUtilidad = round($totalVenta - $totalCosto, 2);

        $estadisticas = [
            'prendas_vendidas' => count($items),
            'total_costo_prestamo' => $totalCosto,
            'total_vendido' => $totalVenta,
            'utilidad_neta' => $totalUtilidad,
            'margen_promedio_pct' => $totalCosto > 0 ? round(($totalUtilidad / $totalCosto) * 100, 2) : 0.0,
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaRematesVentas(Request $request)
    {
        $data = $this->buildRematesVentasData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFRematesVentas(Request $request)
    {
        $data = $this->buildRematesVentasData($request);
        $headers = ['#', 'Fecha Venta', 'Venta', 'Crédito', 'Prenda', 'Categoría', 'Costo Préstamo', 'Precio Venta', 'Utilidad', 'Margen %'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['fecha_venta'], $it['codigo_venta'], $it['numero_credito'],
                mb_strimwidth($it['descripcion'], 0, 40, '...'), $it['categoria'],
                'Q ' . number_format($it['valor_prestamo'], 2),
                'Q ' . number_format($it['precio_final'], 2),
                'Q ' . number_format($it['utilidad'], 2),
                number_format($it['margen'], 2) . '%',
            ];
        }
        $kpis = [
            'Prendas Vendidas' => $data['estadisticas']['prendas_vendidas'],
            'Costo / Préstamo' => 'Q ' . number_format($data['estadisticas']['total_costo_prestamo'], 2),
            'Total Vendido' => 'Q ' . number_format($data['estadisticas']['total_vendido'], 2),
            'Utilidad Real' => 'Q ' . number_format($data['estadisticas']['utilidad_neta'], 2),
        ];
        $totales = [
            '', '', 'TOTALES', $data['estadisticas']['prendas_vendidas'] . ' prendas', '', '',
            'Q ' . number_format($data['estadisticas']['total_costo_prestamo'], 2),
            'Q ' . number_format($data['estadisticas']['total_vendido'], 2),
            'Q ' . number_format($data['estadisticas']['utilidad_neta'], 2),
            number_format($data['estadisticas']['margen_promedio_pct'], 2) . '%',
        ];

        return $this->renderTablaPDF(
            'Prendas Rematadas / Vendidas vs. Capital Prestado',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'remates-vs-prestamo-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [6, 7, 8, 9],
            $totales
        );
    }

    public function generarExcelRematesVentas(Request $request)
    {
        $data = $this->buildRematesVentasData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Fecha Venta', 'Código Venta', 'No. Crédito', 'Código Prenda', 'Categoría', 'Descripción', 'Costo / Préstamo', 'Precio Vendido', 'Utilidad / Pérdida', 'Margen %', 'Sucursal'];
        $rows = array_map(fn ($it) => [
            $it['fecha_venta'], $it['codigo_venta'], $it['numero_credito'], $it['codigo_prenda'],
            $it['categoria'], $it['descripcion'],
            (float) $it['valor_prestamo'], (float) $it['precio_final'], (float) $it['utilidad'], (float) $it['margen'],
            $it['sucursal'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['prendas_vendidas'] . ' prendas', '', '', '', '',
            (float) $data['estadisticas']['total_costo_prestamo'],
            (float) $data['estadisticas']['total_vendido'],
            (float) $data['estadisticas']['utilidad_neta'],
            (float) $data['estadisticas']['margen_promedio_pct'],
            '',
        ]];
        $kpis = [
            'Prendas' => (int) $data['estadisticas']['prendas_vendidas'],
            'Costo Préstamo' => (float) $data['estadisticas']['total_costo_prestamo'],
            'Total Vendido' => (float) $data['estadisticas']['total_vendido'],
            'Utilidad Real' => (float) $data['estadisticas']['utilidad_neta'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Remates vs Préstamo',
                'Prendas Rematadas / Vendidas vs. Capital Prestado',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8],
                [9],
                $usuario
            ),
            'Remates_VS_Prestamo_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 5. TOP CLIENTES / CONCENTRACIÓN DE CARTERA
    // =========================================================================

    private function buildTopClientesData(Request $request): array
    {
        $sucursalId = $request->input('sucursal_id');
        $limite = (int) ($request->input('limite') ?: 50);
        $buscar = trim((string) $request->input('buscar', ''));
        $hoy = Carbon::now()->startOfDay();

        $query = CreditoPrendario::with(['cliente'])
            ->whereNotIn('estado', ['anulado', 'rechazado']);

        if ($sucursalId && $sucursalId !== 'todas') {
            $query->where('sucursal_id', (int) $sucursalId);
        }

        $clientes = [];
        foreach ($query->get() as $c) {
            $cl = $c->cliente;
            if (!$cl) {
                continue;
            }
            $cid = $cl->id;
            if (!isset($clientes[$cid])) {
                $clientes[$cid] = [
                    'codigo_cliente' => $cl->codigo_cliente ?? '—',
                    'cliente' => trim(($cl->nombres ?? '') . ' ' . ($cl->apellidos ?? '')),
                    'telefono' => $cl->telefono ?? '—',
                    'contratos_totales' => 0,
                    'contratos_activos' => 0,
                    'contratos_vencidos' => 0,
                    'capital_pendiente' => 0.0,
                    'total_prestado_historico' => 0.0,
                    'interes_pagado' => 0.0,
                ];
            }

            $clientes[$cid]['contratos_totales']++;
            $clientes[$cid]['total_prestado_historico'] += (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0);
            $clientes[$cid]['interes_pagado'] += (float) ($c->interes_pagado ?? 0);

            if (in_array($c->estado, ['vigente', 'vencido', 'en_mora'], true) && (float) $c->capital_pendiente > 0) {
                $clientes[$cid]['contratos_activos']++;
                $clientes[$cid]['capital_pendiente'] += (float) $c->capital_pendiente;
                if ($c->fecha_vencimiento && Carbon::parse($c->fecha_vencimiento)->startOfDay()->lt($hoy)) {
                    $clientes[$cid]['contratos_vencidos']++;
                }
            }
        }

        $items = array_values(array_map(function ($r) {
            $r['capital_pendiente'] = round($r['capital_pendiente'], 2);
            $r['total_prestado_historico'] = round($r['total_prestado_historico'], 2);
            $r['interes_pagado'] = round($r['interes_pagado'], 2);
            return $r;
        }, $clientes));

        if ($buscar !== '') {
            $needle = mb_strtolower($buscar);
            $items = array_values(array_filter($items, fn ($i) =>
                str_contains(mb_strtolower($i['cliente']), $needle) ||
                str_contains(mb_strtolower($i['codigo_cliente']), $needle) ||
                str_contains(mb_strtolower($i['telefono']), $needle)
            ));
        }

        usort($items, fn ($a, $b) => ($b['capital_pendiente'] <=> $a['capital_pendiente']) ?: ($b['interes_pagado'] <=> $a['interes_pagado']));
        $items = array_slice($items, 0, max(10, min($limite, 200)));

        $estadisticas = [
            'total_clientes' => count($items),
            'capital_concentrado' => round(array_sum(array_column($items, 'capital_pendiente')), 2),
            'intereses_generados' => round(array_sum(array_column($items, 'interes_pagado')), 2),
            'clientes_con_mora' => count(array_filter($items, fn ($i) => $i['contratos_vencidos'] > 0)),
        ];

        return compact('items', 'estadisticas', 'limite');
    }

    public function vistaPreviaTopClientes(Request $request)
    {
        $data = $this->buildTopClientesData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
        ]);
    }

    public function generarPDFTopClientes(Request $request)
    {
        $data = $this->buildTopClientesData($request);
        $headers = ['#', 'Código', 'Cliente', 'Teléfono', 'Totales', 'Activos', 'Vencidos', 'Capital Activo', 'Histórico Prestado', 'Interés Pagado'];
        $rows = [];
        foreach ($data['items'] as $idx => $it) {
            $rows[] = [
                $idx + 1, $it['codigo_cliente'], $it['cliente'], $it['telefono'],
                $it['contratos_totales'], $it['contratos_activos'], $it['contratos_vencidos'],
                'Q ' . number_format($it['capital_pendiente'], 2),
                'Q ' . number_format($it['total_prestado_historico'], 2),
                'Q ' . number_format($it['interes_pagado'], 2),
            ];
        }
        $kpis = [
            'Clientes Listados' => $data['estadisticas']['total_clientes'],
            'Capital Concentrado' => 'Q ' . number_format($data['estadisticas']['capital_concentrado'], 2),
            'Intereses Pagados' => 'Q ' . number_format($data['estadisticas']['intereses_generados'], 2),
            'Con Contratos Vencidos' => $data['estadisticas']['clientes_con_mora'],
        ];
        $totales = [
            '', '', 'TOTALES', '',
            array_sum(array_column($data['items'], 'contratos_totales')),
            array_sum(array_column($data['items'], 'contratos_activos')),
            array_sum(array_column($data['items'], 'contratos_vencidos')),
            'Q ' . number_format($data['estadisticas']['capital_concentrado'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'total_prestado_historico')), 2),
            'Q ' . number_format($data['estadisticas']['intereses_generados'], 2),
        ];

        return $this->renderTablaPDF(
            "Top {$data['limite']} Clientes y Concentración de Cartera",
            'Corte al ' . now()->format('d/m/Y'),
            $kpis,
            $headers,
            $rows,
            'top-clientes-' . now()->format('Y-m-d') . '.pdf',
            [4, 5, 6, 7, 8, 9],
            $totales
        );
    }

    public function generarExcelTopClientes(Request $request)
    {
        $data = $this->buildTopClientesData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Código Cliente', 'Cliente', 'Teléfono', 'Contratos Totales', 'Activos', 'Vencidos', 'Capital Activo', 'Histórico Prestado', 'Interés Pagado'];
        $rows = array_map(fn ($it) => [
            $it['codigo_cliente'], $it['cliente'], $it['telefono'],
            (int) $it['contratos_totales'], (int) $it['contratos_activos'], (int) $it['contratos_vencidos'],
            (float) $it['capital_pendiente'], (float) $it['total_prestado_historico'], (float) $it['interes_pagado'],
        ], $data['items']);
        $summaryRows = [[
            'TOTALES', $data['estadisticas']['total_clientes'] . ' clientes', '',
            array_sum(array_column($data['items'], 'contratos_totales')),
            array_sum(array_column($data['items'], 'contratos_activos')),
            array_sum(array_column($data['items'], 'contratos_vencidos')),
            (float) $data['estadisticas']['capital_concentrado'],
            round(array_sum(array_column($data['items'], 'total_prestado_historico')), 2),
            (float) $data['estadisticas']['intereses_generados'],
        ]];
        $kpis = [
            'Clientes' => (int) $data['estadisticas']['total_clientes'],
            'Capital Activo' => (float) $data['estadisticas']['capital_concentrado'],
            'Intereses Pagados' => (float) $data['estadisticas']['intereses_generados'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Top Clientes',
                "Top {$data['limite']} Clientes y Concentración de Cartera",
                'Corte al ' . now()->format('d/m/Y'),
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [6, 7, 8],
                [],
                $usuario
            ),
            'Top_Clientes_' . now()->format('Y-m-d') . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 6. COMPARATIVO ENTRE SUCURSALES
    // =========================================================================

    private function buildComparativoSucursalesData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $hoy = Carbon::now()->startOfDay();

        $sucursales = Sucursal::orderBy('id')->get();
        $items = [];

        foreach ($sucursales as $s) {
            $empenosPeriodo = CreditoPrendario::where('sucursal_id', $s->id)
                ->whereNotIn('estado', ['anulado', 'rechazado'])
                ->where(function ($q) use ($fechaInicio, $fechaFin) {
                    $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                        ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                            $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                        });
                })->get();

            $cobrosPeriodo = CreditoMovimiento::where('sucursal_id', $s->id)
                ->where('estado', 'activo')
                ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
                ->whereDate('fecha_movimiento', '>=', $fechaInicio)
                ->whereDate('fecha_movimiento', '<=', $fechaFin)
                ->get();

            $carteraActiva = CreditoPrendario::where('sucursal_id', $s->id)
                ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
                ->where('capital_pendiente', '>', 0)
                ->get();

            $colocado = round((float) $empenosPeriodo->sum(fn ($c) => (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0)), 2);
            $cobrado = round((float) $cobrosPeriodo->sum('monto_total'), 2);
            $intereses = round((float) $cobrosPeriodo->sum('interes') + (float) $cobrosPeriodo->sum('mora'), 2);
            $carteraTotal = round((float) $carteraActiva->sum('capital_pendiente'), 2);
            $carteraVencida = round((float) $carteraActiva->filter(fn ($c) => $c->fecha_vencimiento && Carbon::parse($c->fecha_vencimiento)->startOfDay()->lt($hoy))->sum('capital_pendiente'), 2);
            $moraPct = $carteraTotal > 0 ? round(($carteraVencida / $carteraTotal) * 100, 2) : 0.0;

            $items[] = [
                'sucursal' => $s->nombre,
                'contratos' => $empenosPeriodo->count(),
                'capital_colocado' => $colocado,
                'total_cobrado' => $cobrado,
                'total_ingresos' => $intereses,
                'capital_pendiente' => $carteraTotal,
                'capital_vencido' => $carteraVencida,
                'mora_pct' => $moraPct,
                'neto_caja' => round($cobrado - $colocado, 2),
            ];
        }

        $totalCartera = round(array_sum(array_column($items, 'capital_pendiente')), 2);
        $totalVencida = round(array_sum(array_column($items, 'capital_vencido')), 2);

        $estadisticas = [
            'total_sucursales' => count($items),
            'total_colocado' => round(array_sum(array_column($items, 'capital_colocado')), 2),
            'total_cobrado' => round(array_sum(array_column($items, 'total_cobrado')), 2),
            'cartera_total' => $totalCartera,
            'indice_mora_global' => $totalCartera > 0 ? round(($totalVencida / $totalCartera) * 100, 2) : 0.0,
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function vistaPreviaComparativoSucursales(Request $request)
    {
        $data = $this->buildComparativoSucursalesData($request);
        return response()->json([
            'success' => true,
            'data' => $data['items'],
            'estadisticas' => $data['estadisticas'],
            'periodo' => ['fecha_inicio' => $data['fechaInicio'], 'fecha_fin' => $data['fechaFin']],
        ]);
    }

    public function generarPDFComparativoSucursales(Request $request)
    {
        $data = $this->buildComparativoSucursalesData($request);
        $headers = ['Sucursal', 'Empeños', 'Colocado', 'Cobrado', 'Ingresos (Int+Mora)', 'Cartera Vigente', 'Cartera Vencida', '% Mora', 'Flujo Neto'];
        $rows = array_map(fn ($it) => [
            $it['sucursal'], $it['contratos'],
            'Q ' . number_format($it['capital_colocado'], 2),
            'Q ' . number_format($it['total_cobrado'], 2),
            'Q ' . number_format($it['total_ingresos'], 2),
            'Q ' . number_format($it['capital_pendiente'], 2),
            'Q ' . number_format($it['capital_vencido'], 2),
            number_format($it['mora_pct'], 2) . '%',
            'Q ' . number_format($it['neto_caja'], 2),
        ], $data['items']);
        $kpis = [
            'Sucursales' => $data['estadisticas']['total_sucursales'],
            'Total Colocado' => 'Q ' . number_format($data['estadisticas']['total_colocado'], 2),
            'Total Cobrado' => 'Q ' . number_format($data['estadisticas']['total_cobrado'], 2),
            'Cartera Total' => 'Q ' . number_format($data['estadisticas']['cartera_total'], 2),
            'Mora Global' => number_format($data['estadisticas']['indice_mora_global'], 2) . '%',
        ];
        $totales = [
            'TOTAL CONSOLIDADO',
            array_sum(array_column($data['items'], 'contratos')),
            'Q ' . number_format($data['estadisticas']['total_colocado'], 2),
            'Q ' . number_format($data['estadisticas']['total_cobrado'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'total_ingresos')), 2),
            'Q ' . number_format($data['estadisticas']['cartera_total'], 2),
            'Q ' . number_format(array_sum(array_column($data['items'], 'capital_vencido')), 2),
            number_format($data['estadisticas']['indice_mora_global'], 2) . '%',
            'Q ' . number_format(array_sum(array_column($data['items'], 'neto_caja')), 2),
        ];

        return $this->renderTablaPDF(
            'Comparativo Operativo y de Cartera entre Sucursales',
            "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
            $kpis,
            $headers,
            $rows,
            'comparativo-sucursales-' . $data['fechaInicio'] . '-al-' . $data['fechaFin'] . '.pdf',
            [1, 2, 3, 4, 5, 6, 7, 8],
            $totales
        );
    }

    public function generarExcelComparativoSucursales(Request $request)
    {
        $data = $this->buildComparativoSucursalesData($request);
        $usuario = Auth::user()?->name ?? 'Sistema';
        $headers = ['Sucursal', 'Empeños', 'Capital Colocado', 'Total Cobrado', 'Ingresos (Int+Mora)', 'Cartera Vigente', 'Cartera Vencida', '% Mora', 'Flujo Neto'];
        $rows = array_map(fn ($it) => [
            $it['sucursal'], (int) $it['contratos'],
            (float) $it['capital_colocado'], (float) $it['total_cobrado'], (float) $it['total_ingresos'],
            (float) $it['capital_pendiente'], (float) $it['capital_vencido'], (float) $it['mora_pct'],
            (float) $it['neto_caja'],
        ], $data['items']);
        $summaryRows = [[
            'TOTAL CONSOLIDADO',
            array_sum(array_column($data['items'], 'contratos')),
            (float) $data['estadisticas']['total_colocado'],
            (float) $data['estadisticas']['total_cobrado'],
            round(array_sum(array_column($data['items'], 'total_ingresos')), 2),
            (float) $data['estadisticas']['cartera_total'],
            round(array_sum(array_column($data['items'], 'capital_vencido')), 2),
            (float) $data['estadisticas']['indice_mora_global'],
            round(array_sum(array_column($data['items'], 'neto_caja')), 2),
        ]];
        $kpis = [
            'Sucursales' => (int) $data['estadisticas']['total_sucursales'],
            'Colocado' => (float) $data['estadisticas']['total_colocado'],
            'Cobrado' => (float) $data['estadisticas']['total_cobrado'],
            'Cartera Total' => (float) $data['estadisticas']['cartera_total'],
        ];

        return Excel::download(
            new ReporteTablaExport(
                'Comparativo Sucursales',
                'Comparativo Operativo y de Cartera entre Sucursales',
                "Período: {$data['fechaInicio']} al {$data['fechaFin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                [2, 3, 4, 5, 6, 8],
                [7],
                $usuario
            ),
            'Comparativo_Sucursales_' . $data['fechaInicio'] . '_al_' . $data['fechaFin'] . '.xlsx',
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // 7. PAQUETE GERENCIAL CIERRE DEL DÍA (1 SOLO EXCEL MULTI-HOJA .XLSX)
    // =========================================================================

    public function generarPaqueteGerencialExcel(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? $fechaInicio;
        $sucursalId = $request->input('sucursal_id');
        $usuario = Auth::user()?->name ?? 'Sistema';

        // Hoja 1: Antigüedad de Cartera
        $agingData = $this->buildAntiguedadCarteraData($request);
        $hojaAging = $this->makeAntiguedadSheet($agingData, $usuario);

        // Hoja 2: Pagos del Período
        $pagosQ = CreditoMovimiento::with(['creditoPrendario.cliente', 'usuario', 'sucursal'])
            ->where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);
        if ($sucursalId && $sucursalId !== 'todas') {
            $pagosQ->where('sucursal_id', (int) $sucursalId);
        }
        $pagos = $pagosQ->orderByDesc('fecha_movimiento')->get();
        $pagosRows = $pagos->map(fn ($m) => [
            $m->fecha_registro ? Carbon::parse($m->fecha_registro)->format('d/m/Y H:i') : ($m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—'),
            $m->creditoPrendario?->numero_credito ?? '—',
            $m->creditoPrendario?->cliente ? trim(($m->creditoPrendario->cliente->nombres ?? '') . ' ' . ($m->creditoPrendario->cliente->apellidos ?? '')) : '—',
            (string) $m->tipo_movimiento,
            ucfirst((string) ($m->forma_pago ?? 'efectivo')),
            (float) $m->capital,
            (float) $m->interes,
            (float) $m->mora,
            (float) $m->monto_total,
            $m->usuario?->name ?? 'Sistema',
        ])->values()->all();
        $hojaPagos = new ReporteTablaExport(
            'Pagos del Período',
            'Pagos Recibidos de Empeños',
            "Período: {$fechaInicio} al {$fechaFin}",
            ['Pagos' => count($pagosRows), 'Total Recaudado' => round((float) $pagos->sum('monto_total'), 2)],
            ['Fecha / Hora', 'No. Crédito', 'Cliente', 'Tipo', 'Forma Pago', 'Capital', 'Interés', 'Mora', 'Total Pagado', 'Cajero'],
            $pagosRows,
            [['TOTALES', count($pagosRows) . ' pagos', '', '', '', round((float) $pagos->sum('capital'), 2), round((float) $pagos->sum('interes'), 2), round((float) $pagos->sum('mora'), 2), round((float) $pagos->sum('monto_total'), 2), '']],
            [5, 6, 7, 8],
            [],
            $usuario
        );

        // Hoja 3: Empeños Otorgados
        $empenosQ = CreditoPrendario::with(['cliente', 'prendas.categoriaProducto'])
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->where(function ($q) use ($fechaInicio, $fechaFin) {
                $q->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin])
                    ->orWhere(function ($q2) use ($fechaInicio, $fechaFin) {
                        $q2->whereNull('fecha_desembolso')->whereBetween('fecha_solicitud', [$fechaInicio, $fechaFin]);
                    });
            });
        if ($sucursalId && $sucursalId !== 'todas') {
            $empenosQ->where('sucursal_id', (int) $sucursalId);
        }
        $empenos = $empenosQ->orderByDesc('id')->get();
        $empRows = $empenos->map(fn ($c) => [
            ($c->fecha_desembolso ?? $c->fecha_solicitud)?->format('d/m/Y') ?? '—',
            $c->numero_credito,
            $c->cliente ? trim(($c->cliente->nombres ?? '') . ' ' . ($c->cliente->apellidos ?? '')) : '—',
            $c->prendas->map(fn ($p) => $p->categoriaProducto?->nombre)->filter()->unique()->implode(', ') ?: '—',
            (float) ($c->valor_tasacion ?? 0),
            (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0),
            $c->fecha_vencimiento?->format('d/m/Y') ?? '—',
            (string) $c->estado,
        ])->values()->all();
        $totalDesem = round((float) $empenos->sum(fn ($c) => (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0)), 2);
        $hojaEmpenos = new ReporteTablaExport(
            'Empeños Diarios',
            'Empeños Otorgados del Período',
            "Período: {$fechaInicio} al {$fechaFin}",
            ['Contratos' => count($empRows), 'Total Desembolsado' => $totalDesem],
            ['Fecha', 'No. Crédito', 'Cliente', 'Categoría', 'Avalúo', 'Prestado', 'Vencimiento', 'Estado'],
            $empRows,
            [['TOTALES', count($empRows) . ' contratos', '', '', round((float) $empenos->sum('valor_tasacion'), 2), $totalDesem, '', '']],
            [4, 5],
            [],
            $usuario
        );

        // Hoja 4: Próximos a Vencer (7 días)
        $proxData = $this->buildProximosVencerData($request);
        $hojaProx = new ReporteTablaExport(
            'Próximos a Vencer',
            "Próximos a Vencer ({$proxData['diasAnticipacion']} días)",
            'Corte al ' . now()->format('d/m/Y'),
            ['Por Vencer' => $proxData['estadisticas']['total_contratos'], 'Capital' => $proxData['estadisticas']['capital_por_vencer']],
            ['No. Crédito', 'Cliente', 'Teléfono', 'Vencimiento', 'Días Rest.', 'Capital', 'Interés', 'Liquidación'],
            array_map(fn ($i) => [$i['numero_credito'], $i['cliente'], $i['telefono'], $i['fecha_vencimiento'], (int) $i['dias_restantes'], (float) $i['capital_pendiente'], (float) $i['interes_pendiente'], (float) $i['total_adeudado']], $proxData['items']),
            [['TOTALES', $proxData['estadisticas']['total_contratos'] . ' contratos', '', '', '', (float) $proxData['estadisticas']['capital_por_vencer'], (float) $proxData['estadisticas']['interes_proyectado'], round(array_sum(array_column($proxData['items'], 'total_adeudado')), 2)]],
            [5, 6, 7],
            [],
            $usuario
        );

        // Hoja 5: Comparativo Sucursales
        $sucData = $this->buildComparativoSucursalesData($request);
        $hojaSuc = new ReporteTablaExport(
            'Sucursales',
            'Comparativo entre Sucursales',
            "Período: {$fechaInicio} al {$fechaFin}",
            ['Sucursales' => $sucData['estadisticas']['total_sucursales'], 'Cartera Total' => $sucData['estadisticas']['cartera_total']],
            ['Sucursal', 'Empeños', 'Colocado', 'Cobrado', 'Ingresos', 'Cartera Vigente', 'Cartera Vencida', '% Mora', 'Flujo Neto'],
            array_map(fn ($i) => [$i['sucursal'], (int) $i['contratos'], (float) $i['capital_colocado'], (float) $i['total_cobrado'], (float) $i['total_ingresos'], (float) $i['capital_pendiente'], (float) $i['capital_vencido'], (float) $i['mora_pct'], (float) $i['neto_caja']], $sucData['items']),
            [['TOTALES', array_sum(array_column($sucData['items'], 'contratos')), (float) $sucData['estadisticas']['total_colocado'], (float) $sucData['estadisticas']['total_cobrado'], round(array_sum(array_column($sucData['items'], 'total_ingresos')), 2), (float) $sucData['estadisticas']['cartera_total'], round(array_sum(array_column($sucData['items'], 'capital_vencido')), 2), (float) $sucData['estadisticas']['indice_mora_global'], round(array_sum(array_column($sucData['items'], 'neto_caja')), 2)]],
            [2, 3, 4, 5, 6, 8],
            [7],
            $usuario
        );

        // Hoja 6: Resumen Operativo
        $flujo = round((float) $pagos->sum('monto_total') - $totalDesem, 2);
        $hojaResumen = new ReporteTablaExport(
            'Resumen Gerencial',
            'Paquete Gerencial — Cierre Consolidado',
            "Período: {$fechaInicio} al {$fechaFin}",
            ['Cobros' => round((float) $pagos->sum('monto_total'), 2), 'Desembolsos' => $totalDesem, 'Flujo Neto' => $flujo],
            ['Indicador', 'Cantidad', 'Monto'],
            [
                ['Pagos Recibidos (Total)', count($pagosRows), round((float) $pagos->sum('monto_total'), 2)],
                ['  • Capital Recuperado', $pagos->where('capital', '>', 0)->count(), round((float) $pagos->sum('capital'), 2)],
                ['  • Intereses Cobrados', $pagos->where('interes', '>', 0)->count(), round((float) $pagos->sum('interes'), 2)],
                ['  • Mora Cobrada', $pagos->where('mora', '>', 0)->count(), round((float) $pagos->sum('mora'), 2)],
                ['Empeños Otorgados (Salidas)', count($empRows), $totalDesem],
                ['Cartera Vigente Total', $agingData['estadisticas']['total_contratos'], $agingData['estadisticas']['capital_total']],
                ['Cartera Vencida', 0, $agingData['estadisticas']['capital_vencido']],
            ],
            [['FLUJO NETO DE EMPEÑOS (Cobros - Desembolsos)', '', $flujo]],
            [2],
            [],
            $usuario
        );

        $fileName = 'Paquete_Gerencial_Empenos_' . $fechaInicio . '_al_' . $fechaFin . '.xlsx';

        return Excel::download(
            new PaqueteGerencialExport([
                $hojaResumen,
                $hojaPagos,
                $hojaEmpenos,
                $hojaAging,
                $hojaProx,
                $hojaSuc,
            ]),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    // =========================================================================
    // HELPER PDF (DomPDF)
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
