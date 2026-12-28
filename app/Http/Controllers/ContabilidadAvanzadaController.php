<?php

namespace App\Http\Controllers;

use App\Models\CtbNomenclatura;
use App\Services\Contabilidad\PeriodoContableService;
use App\Services\ContabilidadService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ContabilidadAvanzadaController extends BaseReporteController
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ContabilidadService $contabilidadService
    ) {
    }

    // ==================== CIERRES DE MES ====================

    public function listarMeses(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $sucursalId = $this->resolverSucursalPermitida($request);

        $rows = DB::table('ctb_meses')
            ->where('anio', $anio)
            ->when($sucursalId, fn ($q) => $q->where(fn ($s) => $s->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id')))
            ->orderBy('mes')
            ->get()
            ->keyBy('mes');

        $meses = [];
        for ($m = 1; $m <= 12; $m++) {
            $r = $rows->get($m);
            $meses[] = [
                'anio' => $anio,
                'mes' => $m,
                'estado' => $r->estado ?? 'ABIERTO',
                'cerrado_en' => $r->cerrado_en ?? null,
                'reabierto_en' => $r->reabierto_en ?? null,
                'motivo_reapertura' => $r->motivo_reapertura ?? null,
            ];
        }

        return response()->json(['success' => true, 'data' => $meses]);
    }

    public function cerrarMes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer',
        ]);

        $sucursalId = $data['sucursal_id'] ?? null;
        DB::table('ctb_meses')->updateOrInsert(
            ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $sucursalId],
            [
                'estado' => 'CERRADO',
                'cerrado_por' => Auth::id(),
                'cerrado_en' => now(),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json(['success' => true, 'message' => "Mes {$data['mes']}/{$data['anio']} cerrado correctamente."]);
    }

    public function reabrirMes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer',
            'motivo' => 'required|string|min:5|max:255',
        ]);

        DB::table('ctb_meses')->updateOrInsert(
            ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $data['sucursal_id'] ?? null],
            [
                'estado' => 'ABIERTO',
                'reabierto_por' => Auth::id(),
                'reabierto_en' => now(),
                'motivo_reapertura' => $data['motivo'],
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json(['success' => true, 'message' => "Mes {$data['mes']}/{$data['anio']} reabierto con auditoría."]);
    }

    // ==================== FUENTES DE FONDOS ====================

    public function listarFuentesFondos(): JsonResponse
    {
        $items = DB::table('ctb_fuentes_fondos')->orderBy('codigo')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarFuenteFondo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo' => 'required|string|max:30|unique:ctb_fuentes_fondos,codigo',
            'nombre' => 'required|string|max:120',
            'tipo' => 'required|in:PROPIO,BANCARIO,INVERSIONISTA,OTRO',
            'descripcion' => 'nullable|string|max:255',
        ]);

        $id = DB::table('ctb_fuentes_fondos')->insertGetId([
            'codigo' => strtoupper(trim($data['codigo'])),
            'nombre' => trim($data['nombre']),
            'tipo' => $data['tipo'],
            'descripcion' => $data['descripcion'] ?? null,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Fuente de fondos registrada.'], 201);
    }

    // ==================== PARTIDAS SEMIAUTOMÁTICAS ====================

    public function listarPlantillas(): JsonResponse
    {
        $plantillas = DB::table('ctb_plantillas_poliza')->where('activo', true)->orderBy('nombre')->get();
        $detalles = DB::table('ctb_plantillas_poliza_detalles')
            ->join('ctb_nomenclatura', 'ctb_nomenclatura.id', '=', 'ctb_plantillas_poliza_detalles.cuenta_contable_id')
            ->select('ctb_plantillas_poliza_detalles.*', 'ctb_nomenclatura.codigo_cuenta', 'ctb_nomenclatura.nombre_cuenta')
            ->get()
            ->groupBy('plantilla_id');

        $result = $plantillas->map(fn ($p) => [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'descripcion' => $p->descripcion,
            'tipo_poliza_id' => $p->tipo_poliza_id,
            'fuente_fondo_id' => $p->fuente_fondo_id,
            'detalles' => $detalles->get($p->id, collect())->values(),
        ]);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function guardarPlantilla(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:140',
            'descripcion' => 'nullable|string|max:255',
            'tipo_poliza_id' => 'nullable|integer',
            'fuente_fondo_id' => 'nullable|integer',
            'detalles' => 'required|array|min:2',
            'detalles.*.cuenta_contable_id' => 'required|integer|exists:ctb_nomenclatura,id',
            'detalles.*.naturaleza' => 'required|in:DEBE,HABER',
            'detalles.*.porcentaje' => 'required|numeric|min:0.01|max:100',
            'detalles.*.concepto_linea' => 'nullable|string|max:200',
        ]);

        // Validar solo cuentas de detalle y que DEBE % == HABER %
        $sumDebe = 0.0;
        $sumHaber = 0.0;
        foreach ($data['detalles'] as $det) {
            $cuenta = CtbNomenclatura::find($det['cuenta_contable_id']);
            if ($cuenta && isset($cuenta->acepta_movimientos) && !$cuenta->acepta_movimientos) {
                return response()->json(['success' => false, 'message' => "La cuenta {$cuenta->codigo_cuenta} no es cuenta de detalle."], 422);
            }
            if ($det['naturaleza'] === 'DEBE') {
                $sumDebe += (float) $det['porcentaje'];
            } else {
                $sumHaber += (float) $det['porcentaje'];
            }
        }
        if (abs($sumDebe - $sumHaber) >= 0.01) {
            return response()->json(['success' => false, 'message' => "Los porcentajes de DEBE ({$sumDebe}%) y HABER ({$sumHaber}%) deben cuadrar."], 422);
        }

        $id = DB::transaction(function () use ($data) {
            $pid = DB::table('ctb_plantillas_poliza')->insertGetId([
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'tipo_poliza_id' => $data['tipo_poliza_id'] ?? null,
                'fuente_fondo_id' => $data['fuente_fondo_id'] ?? null,
                'activo' => true,
                'creado_por' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($data['detalles'] as $det) {
                DB::table('ctb_plantillas_poliza_detalles')->insert([
                    'plantilla_id' => $pid,
                    'cuenta_contable_id' => $det['cuenta_contable_id'],
                    'naturaleza' => $det['naturaleza'],
                    'porcentaje' => $det['porcentaje'],
                    'concepto_linea' => $det['concepto_linea'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            return $pid;
        });

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Plantilla de partida semiautomática creada.'], 201);
    }

    // ==================== ESTADOS FINANCIEROS COMPARATIVOS ====================

    public function estadoResultadosComparativo(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $dtIni = Carbon::parse($fechaInicio);
        $dtFin = Carbon::parse($fechaFin);
        $antIni = $request->input('fecha_inicio_anterior') ?? $dtIni->copy()->subMonth()->toDateString();
        $antFin = $request->input('fecha_fin_anterior') ?? $dtFin->copy()->subMonth()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $actual = $this->contabilidadService->obtenerEstadoResultados($fechaInicio, $fechaFin, $sucursalId);
        $anterior = $this->contabilidadService->obtenerEstadoResultados($antIni, $antFin, $sucursalId);

        $mapAnt = [];
        foreach (array_merge($anterior['ingresos']['cuentas'] ?? [], $anterior['gastos']['cuentas'] ?? []) as $c) {
            $mapAnt[$c['codigo_cuenta'] ?? ''] = (float) ($c['saldo'] ?? 0);
        }

        $items = [];
        foreach (['ingresos' => 'INGRESO', 'gastos' => 'GASTO'] as $key => $grupo) {
            foreach (($actual[$key]['cuentas'] ?? []) as $c) {
                $cod = (string) ($c['codigo_cuenta'] ?? '');
                $mAct = round((float) ($c['saldo'] ?? 0), 2);
                $mAnt = round($mapAnt[$cod] ?? 0.0, 2);
                $var = round($mAct - $mAnt, 2);
                $varPct = abs($mAnt) > 0.009 ? round(($var / abs($mAnt)) * 100, 2) : ($mAct > 0 ? 100.0 : 0.0);
                $items[] = [
                    'grupo' => $grupo,
                    'codigo_cuenta' => $cod,
                    'nombre_cuenta' => (string) ($c['nombre_cuenta'] ?? ''),
                    'periodo_anterior' => $mAnt,
                    'periodo_actual' => $mAct,
                    'variacion' => $var,
                    'variacion_pct' => $varPct,
                ];
            }
        }

        $utilAct = round((float) ($actual['utilidad_neta'] ?? 0), 2);
        $utilAnt = round((float) ($anterior['utilidad_neta'] ?? 0), 2);
        $estadisticas = [
            'utilidad_anterior' => $utilAnt,
            'utilidad_actual' => $utilAct,
            'variacion_utilidad' => round($utilAct - $utilAnt, 2),
        ];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $estadisticas]);
        }

        $headers = ['Grupo', 'Código', 'Cuenta', "Anterior ({$antIni} al {$antFin})", "Actual ({$fechaInicio} al {$fechaFin})", 'Variación Q', 'Variación %'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['grupo'], $i['codigo_cuenta'], $i['nombre_cuenta'], 'Q ' . number_format($i['periodo_anterior'], 2), 'Q ' . number_format($i['periodo_actual'], 2), 'Q ' . number_format($i['variacion'], 2), number_format($i['variacion_pct'], 2) . '%'], $items);
            return $this->renderPdfInstitucional($request, 'Estado de Resultados Comparativo', "Actual: {$fechaInicio} al {$fechaFin} vs. Anterior: {$antIni} al {$antFin}", ['Utilidad Ant.' => 'Q ' . number_format($utilAnt, 2), 'Utilidad Actual' => 'Q ' . number_format($utilAct, 2), 'Variación' => 'Q ' . number_format($estadisticas['variacion_utilidad'], 2)], $headers, $rows, "estado-resultados-comparativo-{$fechaFin}.pdf", [3, 4, 5, 6], ['UTILIDAD NETA', '', '', 'Q ' . number_format($utilAnt, 2), 'Q ' . number_format($utilAct, 2), 'Q ' . number_format($estadisticas['variacion_utilidad'], 2), ''], 'landscape', ['Contador General', 'Gerencia']);
        }

        $rows = array_map(fn ($i) => [$i['grupo'], $i['codigo_cuenta'], $i['nombre_cuenta'], (float) $i['periodo_anterior'], (float) $i['periodo_actual'], (float) $i['variacion'], (float) $i['variacion_pct']], $items);
        $summary = [['UTILIDAD NETA', '', '', $utilAnt, $utilAct, $estadisticas['variacion_utilidad'], '']];
        return $this->descargarExcelInstitucional($request, 'ER Comparativo', 'Estado de Resultados Comparativo', "Actual: {$fechaInicio} al {$fechaFin} vs. {$antIni} al {$antFin}", ['Utilidad Actual' => $utilAct], $headers, $rows, $summary, "ER_Comparativo_{$fechaFin}.xlsx", [3, 4, 5], [6], [1]);
    }
}
