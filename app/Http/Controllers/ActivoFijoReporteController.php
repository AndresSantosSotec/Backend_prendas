<?php

namespace App\Http\Controllers;

use App\Models\ActivosFijos\AfActivo;
use App\Models\ActivosFijos\AfDepreciacion;
use App\Models\ActivosFijos\AfMovimiento;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ActivoFijoReporteController extends BaseReporteController
{
    public function reporte(Request $request, string $reporte, string $formato = 'json')
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $anio = (int) $request->input('anio', now()->year);
        $mes = (int) $request->input('mes', now()->month);
        $desde = $request->input('fecha_inicio');
        $hasta = $request->input('fecha_fin');

        $payload = match ($reporte) {
            'por_sucursal' => $this->activosBase($sucursalId, 'sucursal'),
            'por_categoria' => $this->activosBase($sucursalId, 'categoria'),
            'por_estado' => $this->activosBase($sucursalId, 'estado'),
            'por_responsable' => $this->activosBase($sucursalId, 'responsable'),
            'bajas' => $this->reporteBajas($sucursalId),
            'depreciacion_mes' => $this->reporteDepreciacionMes($sucursalId, $anio, $mes),
            'depreciacion_general' => $this->reporteDepreciacionGeneral($sucursalId),
            'depreciacion_anual' => $this->reporteDepreciacionAnual($sucursalId, $anio),
            'depreciacion_comparativa' => $this->reporteDepreciacionComparativa($sucursalId, $anio),
            'depreciacion_rango' => $this->reporteDepreciacionRango($sucursalId, $desde, $hasta),
            'valor_libros' => $this->reporteValorLibros($sucursalId),
            'movimientos' => $this->reporteMovimientos($sucursalId, $desde, $hasta),
            'resumen_gerencial' => $this->reporteResumenGerencial($sucursalId),
            default => null,
        };

        if ($payload === null) {
            return response()->json(['success' => false, 'message' => "Reporte '{$reporte}' no válido."], 404);
        }

        if ($formato === 'json') {
            return response()->json([
                'success' => true,
                'reporte' => $reporte,
                'titulo' => $payload['titulo'],
                'subtitulo' => $payload['subtitulo'],
                'kpis' => $payload['kpis'],
                'headers' => $payload['headers'],
                'data' => $payload['rows'],
                'totales' => $payload['totales'] ?? [],
            ]);
        }

        if ($formato === 'pdf') {
            $pdfRows = array_map(function ($row) use ($payload) {
                $out = [];
                foreach ($row as $i => $val) {
                    $out[] = in_array($i, $payload['moneyCols'], true)
                        ? 'Q ' . number_format((float) $val, 2)
                        : (string) $val;
                }
                return $out;
            }, $payload['rows']);

            $pdfTotales = [];
            if (!empty($payload['totales'])) {
                foreach ($payload['totales'] as $i => $val) {
                    $pdfTotales[] = in_array($i, $payload['moneyCols'], true) && is_numeric($val)
                        ? 'Q ' . number_format((float) $val, 2)
                        : (string) $val;
                }
            }

            return $this->renderPdfInstitucional(
                $request,
                $payload['titulo'],
                $payload['subtitulo'],
                $payload['kpis'],
                $payload['headers'],
                $pdfRows,
                "af-{$reporte}-" . now()->format('Y-m-d') . '.pdf',
                $payload['moneyCols'],
                $pdfTotales
            );
        }

        return $this->descargarExcelInstitucional(
            $request,
            mb_substr($payload['titulo'], 0, 28),
            $payload['titulo'],
            $payload['subtitulo'],
            $payload['kpis'],
            $payload['headers'],
            $payload['rows'],
            !empty($payload['totales']) ? [$payload['totales']] : [],
            "af-{$reporte}-" . now()->format('Y-m-d') . '.xlsx',
            $payload['moneyCols'],
            $payload['percentCols'] ?? [],
            $payload['textCols'] ?? []
        );
    }

    private function activosBase(?int $sucursalId, string $agrupacion): array
    {
        $items = AfActivo::with(['categoria', 'sucursal'])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy($agrupacion === 'estado' ? 'estado' : ($agrupacion === 'responsable' ? 'responsable_nombre' : 'af_categoria_id'))
            ->orderBy('codigo_inventario')
            ->get();

        $titulos = [
            'sucursal' => 'Activos Fijos por Sucursal',
            'categoria' => 'Activos Fijos por Categoría',
            'estado' => 'Activos Fijos por Estado',
            'responsable' => 'Activos Fijos por Responsable',
        ];

        $headers = ['Código', 'Activo', 'Categoría', 'Sucursal', 'Responsable', 'Estado', 'Costo Adq.', 'Dep. Acum.', 'Valor Libros'];
        $rows = $items->map(fn ($a) => [
            (string) $a->codigo_inventario,
            (string) $a->nombre,
            (string) ($a->categoria?->nombre ?? '—'),
            (string) ($a->sucursal?->nombre ?? 'Central'),
            (string) ($a->responsable_nombre ?: 'Sin asignar'),
            (string) $a->estado,
            round((float) $a->costo_adquisicion, 2),
            round((float) $a->depreciacion_acumulada, 2),
            round((float) $a->valor_en_libros, 2),
        ])->values()->all();

        $costo = round((float) $items->sum('costo_adquisicion'), 2);
        $dep = round((float) $items->sum('depreciacion_acumulada'), 2);
        $libros = round((float) $items->sum('valor_en_libros'), 2);

        return [
            'titulo' => $titulos[$agrupacion],
            'subtitulo' => 'Corte al ' . now()->format('d/m/Y'),
            'kpis' => ['Activos' => $items->count(), 'Costo Total' => 'Q ' . number_format($costo, 2), 'Valor Libros' => 'Q ' . number_format($libros, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [6, 7, 8],
            'textCols' => [0],
            'totales' => ['TOTALES', $items->count() . ' activos', '', '', '', '', $costo, $dep, $libros],
        ];
    }

    private function reporteBajas(?int $sucursalId): array
    {
        $items = AfActivo::with('categoria')
            ->where('estado', 'BAJA')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderByDesc('fecha_baja')
            ->get();

        $headers = ['Código', 'Activo', 'Categoría', 'Fecha Baja', 'Motivo', 'Costo Orig.', 'Dep. Acum.', 'Valor Venta'];
        $rows = $items->map(fn ($a) => [
            (string) $a->codigo_inventario,
            (string) $a->nombre,
            (string) ($a->categoria?->nombre ?? '—'),
            $a->fecha_baja ? Carbon::parse($a->fecha_baja)->format('d/m/Y') : '—',
            (string) ($a->motivo_baja ?? '—'),
            round((float) $a->costo_adquisicion, 2),
            round((float) $a->depreciacion_acumulada, 2),
            round((float) ($a->valor_venta_baja ?? 0), 2),
        ])->values()->all();

        $costo = round((float) $items->sum('costo_adquisicion'), 2);
        $dep = round((float) $items->sum('depreciacion_acumulada'), 2);
        $venta = round((float) $items->sum('valor_venta_baja'), 2);

        return [
            'titulo' => 'Activos Fijos Dados de Baja',
            'subtitulo' => 'Historial patrimonial de bajas',
            'kpis' => ['Total Bajas' => $items->count(), 'Valor Venta' => 'Q ' . number_format($venta, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [5, 6, 7],
            'textCols' => [0],
            'totales' => ['TOTALES', '', '', '', '', $costo, $dep, $venta],
        ];
    }

    private function reporteDepreciacionMes(?int $sucursalId, int $anio, int $mes): array
    {
        $items = AfDepreciacion::with('activo.categoria')
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->when($sucursalId, fn ($q) => $q->whereHas('activo', fn ($w) => $w->where('sucursal_id', $sucursalId)))
            ->get();

        $headers = ['Código', 'Activo', 'Categoría', 'Días', 'Base Dep.', 'Dep. Mes', 'Dep. Acum.', 'Valor Libros'];
        $rows = $items->map(fn ($d) => [
            (string) ($d->activo?->codigo_inventario ?? ''),
            (string) ($d->activo?->nombre ?? ''),
            (string) ($d->activo?->categoria?->nombre ?? ''),
            "{$d->dias_periodo}/{$d->dias_anio}",
            round((float) $d->base_depreciable, 2),
            round((float) $d->monto_depreciacion, 2),
            round((float) $d->depreciacion_acumulada, 2),
            round((float) $d->valor_en_libros, 2),
        ])->values()->all();

        $totalMes = round((float) $items->sum('monto_depreciacion'), 2);
        return [
            'titulo' => 'Depreciación del Mes',
            'subtitulo' => 'Período ' . str_pad((string) $mes, 2, '0', STR_PAD_LEFT) . "/{$anio}",
            'kpis' => ['Registros' => $items->count(), 'Depreciación Mes' => 'Q ' . number_format($totalMes, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [4, 5, 6, 7],
            'textCols' => [0],
            'totales' => ['TOTALES', '', '', '', '', $totalMes, '', ''],
        ];
    }

    private function reporteDepreciacionGeneral(?int $sucursalId): array
    {
        $items = AfDepreciacion::with('activo.categoria')
            ->when($sucursalId, fn ($q) => $q->whereHas('activo', fn ($w) => $w->where('sucursal_id', $sucursalId)))
            ->orderByDesc('anio')->orderByDesc('mes')
            ->get();

        $headers = ['Período', 'Código', 'Activo', 'Categoría', 'Bloque', 'Monto Dep.', 'Dep. Acum.', 'Valor Libros'];
        $rows = $items->map(fn ($d) => [
            str_pad((string) $d->mes, 2, '0', STR_PAD_LEFT) . "/{$d->anio}",
            (string) ($d->activo?->codigo_inventario ?? ''),
            (string) ($d->activo?->nombre ?? ''),
            (string) ($d->activo?->categoria?->nombre ?? ''),
            (string) ($d->bloque ?? 'mensual'),
            round((float) $d->monto_depreciacion, 2),
            round((float) $d->depreciacion_acumulada, 2),
            round((float) $d->valor_en_libros, 2),
        ])->values()->all();

        $total = round((float) $items->sum('monto_depreciacion'), 2);
        return [
            'titulo' => 'Depreciación General Acumulada',
            'subtitulo' => 'Histórico de depreciaciones contabilizadas',
            'kpis' => ['Registros' => $items->count(), 'Total Depreciado' => 'Q ' . number_format($total, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [5, 6, 7],
            'textCols' => [1],
            'totales' => ['TOTALES', '', '', '', '', $total, '', ''],
        ];
    }

    private function reporteDepreciacionAnual(?int $sucursalId, int $anio): array
    {
        $items = AfDepreciacion::with('activo.categoria')
            ->where('anio', $anio)
            ->when($sucursalId, fn ($q) => $q->whereHas('activo', fn ($w) => $w->where('sucursal_id', $sucursalId)))
            ->get()
            ->groupBy('activo_fijo_id');

        $headers = ['Código', 'Activo', 'Categoría', 'Meses', 'Dep. Anual', 'Acumulada Final', 'Valor Libros'];
        $rows = [];
        $totalAnual = 0.0;
        foreach ($items as $grupo) {
            $ultimo = $grupo->sortByDesc('mes')->first();
            $sum = round((float) $grupo->sum('monto_depreciacion'), 2);
            $totalAnual = round($totalAnual + $sum, 2);
            $rows[] = [
                (string) ($ultimo->activo?->codigo_inventario ?? ''),
                (string) ($ultimo->activo?->nombre ?? ''),
                (string) ($ultimo->activo?->categoria?->nombre ?? ''),
                $grupo->count(),
                $sum,
                round((float) $ultimo->depreciacion_acumulada, 2),
                round((float) $ultimo->valor_en_libros, 2),
            ];
        }

        return [
            'titulo' => "Depreciación Anual {$anio}",
            'subtitulo' => 'Resumen consolidado por activo',
            'kpis' => ['Activos' => count($rows), 'Total Anual' => 'Q ' . number_format($totalAnual, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [4, 5, 6],
            'textCols' => [0],
            'totales' => ['TOTALES', '', '', '', $totalAnual, '', ''],
        ];
    }

    private function reporteDepreciacionComparativa(?int $sucursalId, int $anio): array
    {
        $anioAnt = $anio - 1;
        $activos = AfActivo::with('categoria')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $headers = ['Código', 'Activo', 'Categoría', "Dep. {$anioAnt}", "Dep. {$anio}", 'Variación'];
        $rows = [];
        $sumAnt = 0.0;
        $sumAct = 0.0;

        foreach ($activos as $a) {
            $dAnt = round((float) AfDepreciacion::where('activo_fijo_id', $a->id)->where('anio', $anioAnt)->sum('monto_depreciacion'), 2);
            $dAct = round((float) AfDepreciacion::where('activo_fijo_id', $a->id)->where('anio', $anio)->sum('monto_depreciacion'), 2);
            if ($dAnt == 0.0 && $dAct == 0.0) {
                continue;
            }
            $sumAnt = round($sumAnt + $dAnt, 2);
            $sumAct = round($sumAct + $dAct, 2);
            $rows[] = [
                (string) $a->codigo_inventario,
                (string) $a->nombre,
                (string) ($a->categoria?->nombre ?? ''),
                $dAnt,
                $dAct,
                round($dAct - $dAnt, 2),
            ];
        }

        return [
            'titulo' => "Depreciación Comparativa ({$anioAnt} vs {$anio})",
            'subtitulo' => 'Análisis interanual por activo',
            'kpis' => ["Total {$anioAnt}" => 'Q ' . number_format($sumAnt, 2), "Total {$anio}" => 'Q ' . number_format($sumAct, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [3, 4, 5],
            'textCols' => [0],
            'totales' => ['TOTALES', '', '', $sumAnt, $sumAct, round($sumAct - $sumAnt, 2)],
        ];
    }

    private function reporteDepreciacionRango(?int $sucursalId, ?string $desde, ?string $hasta): array
    {
        $fDesde = $desde ? Carbon::parse($desde) : now()->startOfYear();
        $fHasta = $hasta ? Carbon::parse($hasta) : now();
        $ini = ($fDesde->year * 100) + $fDesde->month;
        $fin = ($fHasta->year * 100) + $fHasta->month;

        $items = AfDepreciacion::with('activo.categoria')
            ->when($sucursalId, fn ($q) => $q->whereHas('activo', fn ($w) => $w->where('sucursal_id', $sucursalId)))
            ->get()
            ->filter(fn ($d) => (($d->anio * 100) + $d->mes) >= $ini && (($d->anio * 100) + $d->mes) <= $fin)
            ->values();

        $headers = ['Período', 'Código', 'Activo', 'Categoría', 'Monto Dep.', 'Valor Libros'];
        $rows = $items->map(fn ($d) => [
            str_pad((string) $d->mes, 2, '0', STR_PAD_LEFT) . "/{$d->anio}",
            (string) ($d->activo?->codigo_inventario ?? ''),
            (string) ($d->activo?->nombre ?? ''),
            (string) ($d->activo?->categoria?->nombre ?? ''),
            round((float) $d->monto_depreciacion, 2),
            round((float) $d->valor_en_libros, 2),
        ])->all();

        $total = round((float) $items->sum('monto_depreciacion'), 2);
        return [
            'titulo' => 'Depreciación por Rango de Fechas',
            'subtitulo' => "Del {$fDesde->format('d/m/Y')} al {$fHasta->format('d/m/Y')}",
            'kpis' => ['Registros' => $items->count(), 'Total Período' => 'Q ' . number_format($total, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [4, 5],
            'textCols' => [1],
            'totales' => ['TOTALES', '', '', '', $total, ''],
        ];
    }

    private function reporteValorLibros(?int $sucursalId): array
    {
        $items = AfActivo::with('categoria')
            ->whereIn('estado', ['ACTIVO', 'MANTENIMIENTO'])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('codigo_inventario')
            ->get();

        $headers = ['Código', 'Activo', 'Categoría', 'F. Adq.', 'Costo Adq.', 'V. Residual', 'Dep. Acum.', 'Valor Libros'];
        $rows = $items->map(fn ($a) => [
            (string) $a->codigo_inventario,
            (string) $a->nombre,
            (string) ($a->categoria?->nombre ?? ''),
            Carbon::parse($a->fecha_adquisicion)->format('d/m/Y'),
            round((float) $a->costo_adquisicion, 2),
            round((float) $a->valor_residual, 2),
            round((float) $a->depreciacion_acumulada, 2),
            round((float) $a->valor_en_libros, 2),
        ])->values()->all();

        $c = round((float) $items->sum('costo_adquisicion'), 2);
        $r = round((float) $items->sum('valor_residual'), 2);
        $d = round((float) $items->sum('depreciacion_acumulada'), 2);
        $l = round((float) $items->sum('valor_en_libros'), 2);

        return [
            'titulo' => 'Valor en Libros de Activos Fijos',
            'subtitulo' => 'Vigentes al ' . now()->format('d/m/Y'),
            'kpis' => ['Activos Vigentes' => $items->count(), 'Valor en Libros' => 'Q ' . number_format($l, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [4, 5, 6, 7],
            'textCols' => [0],
            'totales' => ['TOTALES', '', '', '', $c, $r, $d, $l],
        ];
    }

    private function reporteMovimientos(?int $sucursalId, ?string $desde, ?string $hasta): array
    {
        $items = AfMovimiento::with('activo')
            ->when($sucursalId, fn ($q) => $q->whereHas('activo', fn ($w) => $w->where('sucursal_id', $sucursalId)))
            ->when($desde, fn ($q) => $q->whereDate('fecha', '>=', $desde))
            ->when($hasta, fn ($q) => $q->whereDate('fecha', '<=', $hasta))
            ->orderByDesc('fecha')
            ->get();

        $headers = ['Fecha', 'Código', 'Activo', 'Tipo Movimiento', 'Anterior', 'Nuevo', 'Monto', 'Observaciones'];
        $rows = $items->map(fn ($m) => [
            Carbon::parse($m->fecha)->format('d/m/Y'),
            (string) ($m->activo?->codigo_inventario ?? ''),
            (string) ($m->activo?->nombre ?? ''),
            str_replace('_', ' ', strtoupper($m->tipo)),
            (string) ($m->valor_anterior ?? '—'),
            (string) ($m->valor_nuevo ?? '—'),
            round((float) $m->monto, 2),
            (string) ($m->observaciones ?? ''),
        ])->values()->all();

        $total = round((float) $items->sum('monto'), 2);
        return [
            'titulo' => 'Historial de Movimientos de Activos Fijos',
            'subtitulo' => 'Traslados, responsables, mantenimientos, mejoras y bajas',
            'kpis' => ['Movimientos' => $items->count(), 'Monto Total' => 'Q ' . number_format($total, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [6],
            'textCols' => [1],
            'totales' => ['TOTALES', '', '', '', '', '', $total, ''],
        ];
    }

    private function reporteResumenGerencial(?int $sucursalId): array
    {
        $grupos = AfActivo::with('categoria')
            ->whereIn('estado', ['ACTIVO', 'MANTENIMIENTO'])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get()
            ->groupBy(fn ($a) => $a->categoria?->nombre ?? 'Sin Categoría');

        $headers = ['Categoría Fiscal', 'Cant. Activos', '% Anual', 'Costo Adq.', 'Dep. Acum.', 'Valor Libros'];
        $rows = [];
        $tc = 0.0;
        $td = 0.0;
        $tl = 0.0;
        $cantTotal = 0;

        foreach ($grupos as $nombre => $items) {
            $c = round((float) $items->sum('costo_adquisicion'), 2);
            $d = round((float) $items->sum('depreciacion_acumulada'), 2);
            $l = round((float) $items->sum('valor_en_libros'), 2);
            $pct = (float) ($items->first()->categoria?->porcentaje_depreciacion_anual ?? 0);
            $rows[] = [$nombre, $items->count(), number_format($pct, 2) . '%', $c, $d, $l];
            $tc = round($tc + $c, 2);
            $td = round($td + $d, 2);
            $tl = round($tl + $l, 2);
            $cantTotal += $items->count();
        }

        return [
            'titulo' => 'Resumen Gerencial de Activos Fijos',
            'subtitulo' => 'Consolidado por categoría fiscal (Decreto 10-2012 Art. 27)',
            'kpis' => ['Total Activos' => $cantTotal, 'Costo Total' => 'Q ' . number_format($tc, 2), 'Valor Libros' => 'Q ' . number_format($tl, 2)],
            'headers' => $headers,
            'rows' => $rows,
            'moneyCols' => [3, 4, 5],
            'textCols' => [],
            'totales' => ['TOTALES', $cantTotal, '', $tc, $td, $tl],
        ];
    }
}
