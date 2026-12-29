<?php

namespace App\Http\Controllers;

use App\Http\Requests\Contabilidad\CerrarMesRequest;
use App\Http\Requests\Contabilidad\GenerarPartidaPlantillaRequest;
use App\Http\Requests\Contabilidad\GuardarFuenteFondoRequest;
use App\Http\Requests\Contabilidad\GuardarPlantillaPolizaRequest;
use App\Http\Requests\Contabilidad\ReabrirMesRequest;
use App\Models\Contabilidad\CtbFuenteFondo;
use App\Models\Contabilidad\CtbMes;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\CtbPlantillaPoliza;
use App\Models\Contabilidad\CtbPlantillaPolizaDetalle;
use App\Services\AuditoriaService;
use App\Services\Contabilidad\ContabilidadAvanzadaService;
use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ContabilidadAvanzadaController extends BaseReporteController
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ContabilidadAvanzadaService $avanzadaService
    ) {
    }

    // ==================== CIERRES DE MES ====================

    public function listarMeses(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $sucursalId = $this->resolverSucursalPermitida($request);

        $rows = CtbMes::query()
            ->where('anio', $anio)
            ->when($sucursalId, fn ($q) => $q->where(fn ($s) => $s->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id')))
            ->orderBy('mes')
            ->get()
            ->keyBy('mes');

        $meses = [];
        for ($m = 1; $m <= 12; $m++) {
            $r = $rows->get($m);
            $meses[] = [
                'id' => $r?->id,
                'anio' => $anio,
                'mes' => $m,
                'estado' => $r?->estado ?? 'ABIERTO',
                'cerrado_en' => $r?->cerrado_en?->toDateTimeString(),
                'reabierto_en' => $r?->reabierto_en?->toDateTimeString(),
                'motivo_reapertura' => $r?->motivo_reapertura,
            ];
        }

        return response()->json(['success' => true, 'data' => $meses]);
    }

    public function cerrarMes(CerrarMesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $sucursalId = $data['sucursal_id'] ?? null;

        $mes = CtbMes::updateOrCreate(
            ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $sucursalId],
            [
                'estado' => 'CERRADO',
                'cerrado_por' => Auth::id(),
                'cerrado_en' => now(),
            ]
        );

        AuditoriaService::log(
            modulo: 'contabilidad',
            accion: 'cerrar_mes',
            tabla: 'ctb_meses',
            registroId: (string) $mes->id,
            datosNuevos: ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $sucursalId, 'estado' => 'CERRADO'],
            descripcion: "Cierre del período contable {$data['mes']}/{$data['anio']}"
        );

        return response()->json([
            'success' => true,
            'data' => $mes,
            'message' => "Mes {$data['mes']}/{$data['anio']} cerrado correctamente.",
        ]);
    }

    public function reabrirMes(ReabrirMesRequest $request): JsonResponse
    {
        $data = $request->validated();
        $sucursalId = $data['sucursal_id'] ?? null;

        $mes = CtbMes::updateOrCreate(
            ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $sucursalId],
            [
                'estado' => 'ABIERTO',
                'reabierto_por' => Auth::id(),
                'reabierto_en' => now(),
                'motivo_reapertura' => $data['motivo'],
            ]
        );

        AuditoriaService::log(
            modulo: 'contabilidad',
            accion: 'reabrir_mes',
            tabla: 'ctb_meses',
            registroId: (string) $mes->id,
            datosNuevos: ['anio' => $data['anio'], 'mes' => $data['mes'], 'sucursal_id' => $sucursalId, 'estado' => 'ABIERTO', 'motivo' => $data['motivo']],
            descripcion: "Reapertura auditada del período {$data['mes']}/{$data['anio']}: {$data['motivo']}"
        );

        return response()->json([
            'success' => true,
            'data' => $mes,
            'message' => "Mes {$data['mes']}/{$data['anio']} reabierto con auditoría.",
        ]);
    }

    // ==================== FUENTES DE FONDOS ====================

    public function listarFuentesFondos(Request $request): JsonResponse
    {
        $soloActivas = $request->boolean('solo_activas');
        $items = CtbFuenteFondo::query()
            ->when($soloActivas, fn ($q) => $q->where('activo', true))
            ->orderBy('codigo')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarFuenteFondo(GuardarFuenteFondoRequest $request): JsonResponse
    {
        $data = $request->validated();

        $fuente = CtbFuenteFondo::create([
            'codigo' => strtoupper(trim($data['codigo'])),
            'nombre' => trim($data['nombre']),
            'tipo' => $data['tipo'],
            'descripcion' => $data['descripcion'] ?? null,
            'activo' => $data['activo'] ?? true,
        ]);

        AuditoriaService::log('contabilidad', 'crear_fuente_fondo', 'ctb_fuentes_fondos', (string) $fuente->id, null, $fuente->toArray(), "Fuente de fondos '{$fuente->nombre}' creada");

        return response()->json([
            'success' => true,
            'id' => $fuente->id,
            'data' => $fuente,
            'message' => 'Fuente de fondos registrada.',
        ], 201);
    }

    public function actualizarFuenteFondo(GuardarFuenteFondoRequest $request, int $id): JsonResponse
    {
        $fuente = CtbFuenteFondo::findOrFail($id);
        $antes = $fuente->toArray();
        $data = $request->validated();

        if (isset($data['codigo'])) {
            $data['codigo'] = strtoupper(trim($data['codigo']));
        }
        if (isset($data['nombre'])) {
            $data['nombre'] = trim($data['nombre']);
        }

        $fuente->update($data);

        AuditoriaService::log('contabilidad', 'editar_fuente_fondo', 'ctb_fuentes_fondos', (string) $fuente->id, $antes, $fuente->fresh()->toArray(), "Fuente de fondos '{$fuente->nombre}' actualizada");

        return response()->json([
            'success' => true,
            'data' => $fuente->fresh(),
            'message' => 'Fuente de fondos actualizada.',
        ]);
    }

    public function toggleFuenteFondo(int $id): JsonResponse
    {
        $fuente = CtbFuenteFondo::findOrFail($id);
        $antes = $fuente->activo;
        $fuente->activo = !$fuente->activo;
        $fuente->save();

        AuditoriaService::log('contabilidad', 'toggle_fuente_fondo', 'ctb_fuentes_fondos', (string) $fuente->id, ['activo' => $antes], ['activo' => $fuente->activo], "Estado de fuente '{$fuente->nombre}' actualizado");

        return response()->json([
            'success' => true,
            'data' => $fuente,
            'message' => $fuente->activo ? 'Fuente de fondos activada.' : 'Fuente de fondos desactivada.',
        ]);
    }

    // ==================== PARTIDAS SEMIAUTOMÁTICAS ====================

    public function listarPlantillas(Request $request): JsonResponse
    {
        $incluirInactivas = $request->boolean('incluir_inactivas');
        $plantillas = CtbPlantillaPoliza::with(['detalles.cuentaContable:id,codigo_cuenta,nombre_cuenta,acepta_movimientos', 'tipoPoliza:id,codigo,nombre', 'fuenteFondo:id,codigo,nombre'])
            ->when(!$incluirInactivas, fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')
            ->get();

        $result = $plantillas->map(fn ($p) => [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'descripcion' => $p->descripcion,
            'tipo_poliza_id' => $p->tipo_poliza_id,
            'tipo_poliza' => $p->tipoPoliza,
            'fuente_fondo_id' => $p->fuente_fondo_id,
            'fuente_fondo' => $p->fuenteFondo,
            'activo' => $p->activo,
            'detalles' => $p->detalles->map(fn ($d) => [
                'id' => $d->id,
                'cuenta_contable_id' => $d->cuenta_contable_id,
                'codigo_cuenta' => $d->cuentaContable?->codigo_cuenta,
                'nombre_cuenta' => $d->cuentaContable?->nombre_cuenta,
                'naturaleza' => $d->naturaleza,
                'porcentaje' => (float) $d->porcentaje,
                'concepto_linea' => $d->concepto_linea,
            ])->values(),
        ]);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function guardarPlantilla(GuardarPlantillaPolizaRequest $request): JsonResponse
    {
        $data = $request->validated();

        $error = $this->validarDetallesPlantilla($data['detalles']);
        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        $plantilla = DB::transaction(function () use ($data) {
            $p = CtbPlantillaPoliza::create([
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'tipo_poliza_id' => $data['tipo_poliza_id'] ?? null,
                'fuente_fondo_id' => $data['fuente_fondo_id'] ?? null,
                'activo' => $data['activo'] ?? true,
                'creado_por' => Auth::id(),
            ]);

            foreach ($data['detalles'] as $det) {
                CtbPlantillaPolizaDetalle::create([
                    'plantilla_id' => $p->id,
                    'cuenta_contable_id' => $det['cuenta_contable_id'],
                    'naturaleza' => $det['naturaleza'],
                    'porcentaje' => $det['porcentaje'],
                    'concepto_linea' => $det['concepto_linea'] ?? null,
                ]);
            }

            return $p;
        });

        AuditoriaService::log('contabilidad', 'crear_plantilla_poliza', 'ctb_plantillas_poliza', (string) $plantilla->id, null, $plantilla->load('detalles')->toArray(), "Plantilla '{$plantilla->nombre}' creada");

        return response()->json([
            'success' => true,
            'id' => $plantilla->id,
            'data' => $plantilla,
            'message' => 'Plantilla de partida semiautomática creada.',
        ], 201);
    }

    public function actualizarPlantilla(GuardarPlantillaPolizaRequest $request, int $id): JsonResponse
    {
        $plantilla = CtbPlantillaPoliza::findOrFail($id);
        $data = $request->validated();

        $error = $this->validarDetallesPlantilla($data['detalles']);
        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        DB::transaction(function () use ($plantilla, $data) {
            $plantilla->update([
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'tipo_poliza_id' => $data['tipo_poliza_id'] ?? null,
                'fuente_fondo_id' => $data['fuente_fondo_id'] ?? null,
                'activo' => $data['activo'] ?? $plantilla->activo,
            ]);

            $plantilla->detalles()->delete();
            foreach ($data['detalles'] as $det) {
                CtbPlantillaPolizaDetalle::create([
                    'plantilla_id' => $plantilla->id,
                    'cuenta_contable_id' => $det['cuenta_contable_id'],
                    'naturaleza' => $det['naturaleza'],
                    'porcentaje' => $det['porcentaje'],
                    'concepto_linea' => $det['concepto_linea'] ?? null,
                ]);
            }
        });

        AuditoriaService::log('contabilidad', 'editar_plantilla_poliza', 'ctb_plantillas_poliza', (string) $plantilla->id, null, $data, "Plantilla '{$plantilla->nombre}' actualizada");

        return response()->json([
            'success' => true,
            'data' => $plantilla->fresh('detalles'),
            'message' => 'Plantilla de partida semiautomática actualizada.',
        ]);
    }

    public function togglePlantilla(int $id): JsonResponse
    {
        $plantilla = CtbPlantillaPoliza::findOrFail($id);
        $plantilla->activo = !$plantilla->activo;
        $plantilla->save();

        AuditoriaService::log('contabilidad', 'toggle_plantilla_poliza', 'ctb_plantillas_poliza', (string) $plantilla->id, null, ['activo' => $plantilla->activo], "Plantilla '{$plantilla->nombre}' " . ($plantilla->activo ? 'activada' : 'desactivada'));

        return response()->json([
            'success' => true,
            'data' => $plantilla,
            'message' => $plantilla->activo ? 'Plantilla activada.' : 'Plantilla desactivada.',
        ]);
    }

    public function generarPartidaDesdePlantilla(GenerarPartidaPlantillaRequest $request, int $id): JsonResponse
    {
        $data = $request->validated();
        $sucursalId = $data['sucursal_id'] ?? $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;

        try {
            $diario = $this->avanzadaService->generarPartidaDesdePlantilla($id, array_merge($data, [
                'sucursal_id' => $sucursalId,
            ]), Auth::id());

            return response()->json([
                'success' => true,
                'data' => $diario,
                'message' => "Partida {$diario->numero_comprobante} generada y cuadrada exitosamente.",
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'code' => 'PERIODO_CONTABLE_CERRADO', 'message' => $e->getMessage()], 422);
        }
    }

    private function validarDetallesPlantilla(array $detalles): ?string
    {
        $sumDebe = 0.0;
        $sumHaber = 0.0;

        foreach ($detalles as $det) {
            $cuenta = CtbNomenclatura::find($det['cuenta_contable_id']);
            if ($cuenta && isset($cuenta->acepta_movimientos) && !$cuenta->acepta_movimientos) {
                return "La cuenta {$cuenta->codigo_cuenta} ({$cuenta->nombre_cuenta}) no es cuenta de detalle.";
            }
            if ($det['naturaleza'] === 'DEBE') {
                $sumDebe += (float) $det['porcentaje'];
            } else {
                $sumHaber += (float) $det['porcentaje'];
            }
        }

        if ($sumDebe <= 0 || $sumHaber <= 0) {
            return 'La plantilla debe incluir al menos una línea al DEBE y una al HABER.';
        }

        if (abs($sumDebe - $sumHaber) >= 0.01) {
            return "Los porcentajes de DEBE ({$sumDebe}%) y HABER ({$sumHaber}%) deben cuadrar.";
        }

        return null;
    }

    // ==================== ESTADOS FINANCIEROS COMPARATIVOS Y CONSOLIDADO ====================

    public function estadoResultadosComparativo(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $dtIni = Carbon::parse($fechaInicio);
        $dtFin = Carbon::parse($fechaFin);
        $antIni = $request->input('fecha_inicio_anterior') ?? $dtIni->copy()->subMonth()->toDateString();
        $antFin = $request->input('fecha_fin_anterior') ?? $dtFin->copy()->subMonth()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $fuenteFondoId = $request->filled('fuente_fondo_id') ? (int) $request->input('fuente_fondo_id') : null;
        $centroCostoId = $request->filled('centro_costo_sucursal_id') ? (int) $request->input('centro_costo_sucursal_id') : null;

        $actual = $this->avanzadaService->obtenerEstadoResultados($fechaInicio, $fechaFin, $sucursalId, $fuenteFondoId, $centroCostoId);
        $anterior = $this->avanzadaService->obtenerEstadoResultados($antIni, $antFin, $sucursalId, $fuenteFondoId, $centroCostoId);

        $mapAnt = [];
        foreach (array_merge($anterior['ingresos']['cuentas'] ?? [], $anterior['costos']['cuentas'] ?? [], $anterior['gastos']['cuentas'] ?? []) as $c) {
            $mapAnt[$c['codigo_cuenta'] ?? ''] = (float) ($c['saldo'] ?? 0);
        }

        $items = [];
        $vistos = [];
        foreach (['ingresos' => 'INGRESO', 'costos' => 'COSTO', 'gastos' => 'GASTO'] as $key => $grupo) {
            foreach (($actual[$key]['cuentas'] ?? []) as $c) {
                $cod = (string) ($c['codigo_cuenta'] ?? '');
                $vistos[$cod] = true;
                $mAct = round((float) ($c['saldo'] ?? 0), 2);
                $mAnt = round($mapAnt[$cod] ?? 0.0, 2);
                $var = round($mAct - $mAnt, 2);
                $varPct = abs($mAnt) > 0.009 ? round(($var / abs($mAnt)) * 100, 2) : ($mAct != 0.0 ? 100.0 : 0.0);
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

        foreach (array_merge($anterior['ingresos']['cuentas'] ?? [], $anterior['costos']['cuentas'] ?? [], $anterior['gastos']['cuentas'] ?? []) as $c) {
            $cod = (string) ($c['codigo_cuenta'] ?? '');
            if (isset($vistos[$cod])) {
                continue;
            }
            $mAnt = round((float) ($c['saldo'] ?? 0), 2);
            $items[] = [
                'grupo' => strtoupper((string) ($c['tipo'] ?? '')),
                'codigo_cuenta' => $cod,
                'nombre_cuenta' => (string) ($c['nombre_cuenta'] ?? ''),
                'periodo_anterior' => $mAnt,
                'periodo_actual' => 0.00,
                'variacion' => round(0.0 - $mAnt, 2),
                'variacion_pct' => abs($mAnt) > 0.009 ? -100.0 : 0.0,
            ];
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

    public function balanceGeneralComparativo(Request $request, string $formato = 'json')
    {
        $fechaActual = $request->input('fecha_corte') ?? $request->input('fecha_fin') ?? now()->toDateString();
        $fechaAnterior = $request->input('fecha_corte_anterior') ?? Carbon::parse($fechaActual)->subMonth()->endOfMonth()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $fuenteFondoId = $request->filled('fuente_fondo_id') ? (int) $request->input('fuente_fondo_id') : null;

        $res = $this->avanzadaService->obtenerBalanceGeneralComparativo($fechaActual, $fechaAnterior, $sucursalId, $fuenteFondoId);
        $items = $res['items'];
        $stats = $res['estadisticas'];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $stats]);
        }

        $headers = ['Grupo', 'Código', 'Cuenta', "Corte Ant. ({$fechaAnterior})", "Corte Act. ({$fechaActual})", 'Variación Q', 'Variación %'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['grupo'], $i['codigo_cuenta'], $i['nombre_cuenta'], 'Q ' . number_format($i['saldo_anterior'], 2), 'Q ' . number_format($i['saldo_actual'], 2), 'Q ' . number_format($i['variacion'], 2), number_format($i['variacion_pct'], 2) . '%'], $items);
            return $this->renderPdfInstitucional($request, 'Balance General Comparativo', "Corte actual {$fechaActual} vs. anterior {$fechaAnterior}", ['Activos Ant.' => 'Q ' . number_format($stats['total_activos_anterior'], 2), 'Activos Act.' => 'Q ' . number_format($stats['total_activos_actual'], 2), 'Variación Act.' => 'Q ' . number_format($stats['variacion_activos'], 2)], $headers, $rows, "balance-general-comparativo-{$fechaActual}.pdf", [3, 4, 5, 6], ['TOTAL ACTIVOS', '', '', 'Q ' . number_format($stats['total_activos_anterior'], 2), 'Q ' . number_format($stats['total_activos_actual'], 2), 'Q ' . number_format($stats['variacion_activos'], 2), ''], 'landscape', ['Contador General', 'Gerencia']);
        }

        $rows = array_map(fn ($i) => [$i['grupo'], $i['codigo_cuenta'], $i['nombre_cuenta'], (float) $i['saldo_anterior'], (float) $i['saldo_actual'], (float) $i['variacion'], (float) $i['variacion_pct']], $items);
        $summary = [['TOTAL ACTIVOS', '', '', $stats['total_activos_anterior'], $stats['total_activos_actual'], $stats['variacion_activos'], '']];
        return $this->descargarExcelInstitucional($request, 'BG Comparativo', 'Balance General Comparativo', "Corte {$fechaActual} vs. {$fechaAnterior}", ['Activos Actuales' => $stats['total_activos_actual']], $headers, $rows, $summary, "BG_Comparativo_{$fechaActual}.xlsx", [3, 4, 5], [6], [1]);
    }

    public function estadoCambiosPatrimonio(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfYear()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $res = $this->avanzadaService->obtenerEstadoCambiosPatrimonio($fechaInicio, $fechaFin, $sucursalId);
        $items = $res['items'];
        $stats = $res['estadisticas'];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $stats]);
        }

        $headers = ['Código', 'Cuenta Patrimonial', 'Saldo Inicial', 'Aumentos', 'Disminuciones', 'Saldo Final'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['codigo_cuenta'], $i['nombre_cuenta'], 'Q ' . number_format($i['saldo_inicial'], 2), 'Q ' . number_format($i['aumentos'], 2), 'Q ' . number_format($i['disminuciones'], 2), 'Q ' . number_format($i['saldo_final'], 2)], $items);
            return $this->renderPdfInstitucional($request, 'Estado de Cambios en el Patrimonio', "Período {$fechaInicio} al {$fechaFin}", ['Patrimonio Inicial' => 'Q ' . number_format($stats['total_inicial'], 2), 'Resultado' => 'Q ' . number_format($stats['resultado_periodo'], 2), 'Patrimonio Final' => 'Q ' . number_format($stats['total_final'], 2)], $headers, $rows, "cambios-patrimonio-{$fechaFin}.pdf", [2, 3, 4, 5], ['TOTALES', '', 'Q ' . number_format($stats['total_inicial'], 2), 'Q ' . number_format($stats['total_aumentos'], 2), 'Q ' . number_format($stats['total_disminuciones'], 2), 'Q ' . number_format($stats['total_final'], 2)], 'portrait', ['Contador General', 'Gerencia']);
        }

        $rows = array_map(fn ($i) => [$i['codigo_cuenta'], $i['nombre_cuenta'], (float) $i['saldo_inicial'], (float) $i['aumentos'], (float) $i['disminuciones'], (float) $i['saldo_final']], $items);
        $summary = [['TOTALES', '', $stats['total_inicial'], $stats['total_aumentos'], $stats['total_disminuciones'], $stats['total_final']]];
        return $this->descargarExcelInstitucional($request, 'Cambios Patrimonio', 'Estado de Cambios en el Patrimonio', "Período {$fechaInicio} al {$fechaFin}", ['Patrimonio Final' => $stats['total_final']], $headers, $rows, $summary, "Cambios_Patrimonio_{$fechaFin}.xlsx", [2, 3, 4, 5], [], [0]);
    }

    public function partidaConsolidada(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $fuenteFondoId = $request->filled('fuente_fondo_id') ? (int) $request->input('fuente_fondo_id') : null;

        $res = $this->avanzadaService->obtenerPartidaConsolidada($fechaInicio, $fechaFin, $sucursalId, $fuenteFondoId);
        $items = $res['items'];
        $stats = $res['estadisticas'];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $stats]);
        }

        $headers = ['Código', 'Cuenta', 'Tipo', 'Pólizas', 'Total Debe', 'Total Haber'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['codigo_cuenta'], $i['nombre_cuenta'], $i['tipo'], (string) $i['cantidad_polizas'], 'Q ' . number_format($i['total_debe'], 2), 'Q ' . number_format($i['total_haber'], 2)], $items);
            return $this->renderPdfInstitucional($request, 'Partida Contable Consolidada', "Período {$fechaInicio} al {$fechaFin}", ['Total Debe' => 'Q ' . number_format($stats['total_debe'], 2), 'Total Haber' => 'Q ' . number_format($stats['total_haber'], 2), 'Cuadre' => $stats['cuadra'] ? 'EXACTO' : 'DESCUADRE'], $headers, $rows, "partida-consolidada-{$fechaFin}.pdf", [3, 4, 5], ['TOTALES', count($items) . ' cuentas', '', '', 'Q ' . number_format($stats['total_debe'], 2), 'Q ' . number_format($stats['total_haber'], 2)], 'portrait', ['Contador General', 'Gerencia']);
        }

        $rows = array_map(fn ($i) => [$i['codigo_cuenta'], $i['nombre_cuenta'], $i['tipo'], (int) $i['cantidad_polizas'], (float) $i['total_debe'], (float) $i['total_haber']], $items);
        $summary = [['TOTALES', '', '', '', $stats['total_debe'], $stats['total_haber']]];
        return $this->descargarExcelInstitucional($request, 'Partida Consolidada', 'Partida Contable Consolidada', "Período {$fechaInicio} al {$fechaFin}", ['Total Debe' => $stats['total_debe'], 'Total Haber' => $stats['total_haber']], $headers, $rows, $summary, "Partida_Consolidada_{$fechaFin}.xlsx", [4, 5], [], [0]);
    }

    public function retencionesIsrPorPagar(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $res = $this->avanzadaService->obtenerRetencionesIsrPorPagar($fechaInicio, $fechaFin, $sucursalId);
        $items = $res['items'];
        $stats = $res['estadisticas'];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $stats]);
        }

        $headers = ['Fecha', 'Constancia', 'Sentido', 'NIT', 'Proveedor', 'Base', '% ISR', 'Monto ISR'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['fecha'], $i['numero_constancia'], $i['sentido'], $i['proveedor_nit'], $i['proveedor_nombre'], 'Q ' . number_format($i['base'], 2), number_format($i['porcentaje'], 2) . '%', 'Q ' . number_format($i['monto'], 2)], $items);
            return $this->renderPdfInstitucional($request, 'Reporte de Retenciones de ISR por Pagar', "Período {$fechaInicio} al {$fechaFin}", ['Constancias' => $stats['cantidad'], 'Base Total' => 'Q ' . number_format($stats['total_base'], 2), 'ISR Total' => 'Q ' . number_format($stats['total_isr'], 2)], $headers, $rows, "retenciones-isr-{$fechaFin}.pdf", [5, 6, 7], ['TOTALES', $stats['cantidad'] . ' reg.', '', '', '', 'Q ' . number_format($stats['total_base'], 2), '', 'Q ' . number_format($stats['total_isr'], 2)], 'landscape', ['Contador General', 'Gerencia']);
        }

        $rows = array_map(fn ($i) => [$i['fecha'], $i['numero_constancia'], $i['sentido'], $i['proveedor_nit'], $i['proveedor_nombre'], (float) $i['base'], (float) $i['porcentaje'], (float) $i['monto']], $items);
        $summary = [['TOTALES', '', '', '', '', $stats['total_base'], '', $stats['total_isr']]];
        return $this->descargarExcelInstitucional($request, 'Retenciones ISR', 'Reporte de Retenciones de ISR por Pagar', "Período {$fechaInicio} al {$fechaFin}", ['Total ISR' => $stats['total_isr']], $headers, $rows, $summary, "Retenciones_ISR_{$fechaFin}.xlsx", [5, 7], [6], [1, 3]);
    }

    public function flujoEfectivo(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $res = $this->avanzadaService->obtenerFlujoEfectivo($fechaInicio, $fechaFin, $sucursalId);
        $items = $res['items'];
        $stats = $res['estadisticas'];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $stats]);
        }

        $headers = ['Actividad', 'Origen / Concepto', 'Entradas', 'Salidas', 'Flujo Neto'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['actividad'], $i['concepto'], 'Q ' . number_format($i['entradas'], 2), 'Q ' . number_format($i['salidas'], 2), 'Q ' . number_format($i['flujo_neto'], 2)], $items);
            return $this->renderPdfInstitucional(
                $request,
                'Estado de Flujo de Efectivo',
                "Período {$fechaInicio} al {$fechaFin}",
                [
                    'Saldo Inicial' => 'Q ' . number_format($stats['saldo_inicial'], 2),
                    'Flujo Neto' => 'Q ' . number_format($stats['flujo_neto'], 2),
                    'Saldo Final' => 'Q ' . number_format($stats['saldo_final'], 2),
                ],
                $headers,
                $rows,
                "flujo-efectivo-{$fechaFin}.pdf",
                [2, 3, 4],
                ['FLUJO NETO', '', '', '', 'Q ' . number_format($stats['flujo_neto'], 2)],
                'portrait',
                ['Contador General', 'Gerencia']
            );
        }

        $rows = array_map(fn ($i) => [$i['actividad'], $i['concepto'], (float) $i['entradas'], (float) $i['salidas'], (float) $i['flujo_neto']], $items);
        $summary = [['FLUJO NETO', '', round(array_sum(array_column($items, 'entradas')), 2), round(array_sum(array_column($items, 'salidas')), 2), $stats['flujo_neto']]];
        return $this->descargarExcelInstitucional(
            $request,
            'Flujo de Efectivo',
            'Estado de Flujo de Efectivo',
            "Período {$fechaInicio} al {$fechaFin} | Saldo Inicial: Q" . number_format($stats['saldo_inicial'], 2) . ' | Saldo Final: Q' . number_format($stats['saldo_final'], 2),
            ['Saldo Inicial' => $stats['saldo_inicial'], 'Saldo Final' => $stats['saldo_final']],
            $headers,
            $rows,
            $summary,
            "Flujo_Efectivo_{$fechaFin}.xlsx",
            [2, 3, 4]
        );
    }
}
