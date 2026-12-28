<?php

namespace App\Http\Controllers;

use App\Services\Contabilidad\PeriodoContableService;
use App\Services\Nominas\NominaGuatemalaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class NominaOperativosCumplimientoController extends BaseReporteController
{
    public function __construct(
        private readonly NominaGuatemalaService $nominaService,
        private readonly PeriodoContableService $periodoService
    ) {
    }

    // ==================== FASE 5: NÓMINAS / RRHH GUATEMALA ====================

    public function listarEmpleados(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => DB::table('nom_empleados')->orderBy('apellidos')->get()]);
    }

    public function guardarEmpleado(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo_empleado' => 'required|string|max:30|unique:nom_empleados,codigo_empleado',
            'nombres' => 'required|string|max:120',
            'apellidos' => 'required|string|max:120',
            'dpi' => 'nullable|string|max:30',
            'nit' => 'nullable|string|max:30',
            'numero_igss' => 'nullable|string|max:40',
            'puesto' => 'required|string|max:120',
            'sucursal_id' => 'nullable|integer',
            'jornada' => 'required|in:DIURNO,MIXTO,NOCTURNO',
            'regimen_igss' => 'required|in:GENERAL,SOLO_EMA,EXENTO',
            'salario_base' => 'required|numeric|min:0',
            'bonificacion_incentivo' => 'nullable|numeric|min:0',
            'fecha_ingreso' => 'required|date',
            'es_pep' => 'nullable|boolean',
            'es_directivo' => 'nullable|boolean',
        ]);

        $id = DB::table('nom_empleados')->insertGetId([
            'codigo_empleado' => strtoupper(trim($data['codigo_empleado'])),
            'nombres' => trim($data['nombres']),
            'apellidos' => trim($data['apellidos']),
            'dpi' => $data['dpi'] ?? null,
            'nit' => $data['nit'] ?? null,
            'numero_igss' => $data['numero_igss'] ?? null,
            'puesto' => $data['puesto'],
            'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
            'jornada' => $data['jornada'],
            'regimen_igss' => $data['regimen_igss'],
            'salario_base' => round((float) $data['salario_base'], 2),
            'bonificacion_incentivo' => round((float) ($data['bonificacion_incentivo'] ?? 250.00), 2),
            'fecha_ingreso' => $data['fecha_ingreso'],
            'es_pep' => (bool) ($data['es_pep'] ?? false),
            'es_directivo' => (bool) ($data['es_directivo'] ?? false),
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Empleado registrado de forma autónoma.'], 201);
    }

    public function calcularPlanillaMensual(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'base_minima_igss' => 'nullable|numeric|min:0',
        ]);

        $empleados = DB::table('nom_empleados')->where('activo', true)->orderBy('apellidos')->get();
        $filas = [];
        foreach ($empleados as $e) {
            $calc = $this->nominaService->calcularNominaMensual([
                'salario_ordinario' => (float) $e->salario_base,
                'bonificacion_incentivo' => (float) $e->bonificacion_incentivo,
                'jornada' => $e->jornada,
                'regimen_igss' => $e->regimen_igss,
                'base_minima_igss' => (float) ($data['base_minima_igss'] ?? 0),
            ]);
            $filas[] = array_merge([
                'empleado_id' => $e->id,
                'codigo_empleado' => $e->codigo_empleado,
                'nombre' => trim($e->nombres . ' ' . $e->apellidos),
                'dpi' => $e->dpi ?? '—',
                'numero_igss' => $e->numero_igss ?? '—',
                'puesto' => $e->puesto,
            ], $calc);
        }

        return response()->json([
            'success' => true,
            'periodo' => "{$data['mes']}/{$data['anio']}",
            'total_devengado' => round(array_sum(array_column($filas, 'total_devengado')), 2),
            'total_igss_laboral' => round(array_sum(array_column($filas, 'igss_laboral')), 2),
            'total_isr' => round(array_sum(array_column($filas, 'isr_mensual')), 2),
            'total_neto' => round(array_sum(array_column($filas, 'salario_neto')), 2),
            'data' => $filas,
        ]);
    }

    // ==================== FASE 6: NOTIFICACIONES, METAS Y TICKETS ====================

    public function listarNotificaciones(): JsonResponse
    {
        $user = Auth::user();
        $items = DB::table('notificaciones_sistema')
            ->where(function ($q) use ($user) {
                $q->whereNull('user_id')->orWhere('user_id', $user?->id);
            })
            ->orderByDesc('created_at')
            ->limit(40)
            ->get();

        return response()->json([
            'success' => true,
            'no_leidas' => $items->where('leida', false)->count(),
            'data' => $items,
        ]);
    }

    public function marcarNotificacionLeida(int $id): JsonResponse
    {
        DB::table('notificaciones_sistema')->where('id', $id)->update(['leida' => true, 'leida_en' => now()]);
        return response()->json(['success' => true]);
    }

    public function listarMetas(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $mes = (int) ($request->input('mes') ?: now()->month);
        $items = DB::table('metas_mensuales')->where('anio', $anio)->where('mes', $mes)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarMeta(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer',
            'user_id' => 'nullable|integer',
            'meta_colocacion' => 'required|numeric|min:0',
            'meta_refrendos' => 'nullable|numeric|min:0',
            'meta_recuperacion' => 'nullable|numeric|min:0',
            'meta_ventas' => 'nullable|numeric|min:0',
        ]);

        $id = DB::table('metas_mensuales')->insertGetId([
            'anio' => $data['anio'],
            'mes' => $data['mes'],
            'sucursal_id' => $data['sucursal_id'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'meta_colocacion' => round((float) $data['meta_colocacion'], 2),
            'meta_refrendos' => round((float) ($data['meta_refrendos'] ?? 0), 2),
            'meta_recuperacion' => round((float) ($data['meta_recuperacion'] ?? 0), 2),
            'meta_ventas' => round((float) ($data['meta_ventas'] ?? 0), 2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Meta mensual guardada.'], 201);
    }

    public function listarTickets(): JsonResponse
    {
        $items = DB::table('tickets_internos')->orderByDesc('created_at')->limit(100)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function crearTicket(Request $request): JsonResponse
    {
        $data = $request->validate([
            'categoria' => 'nullable|string|max:60',
            'prioridad' => 'required|in:BAJA,MEDIA,ALTA,URGENTE',
            'asunto' => 'required|string|max:180',
            'descripcion' => 'required|string',
        ]);

        $codigo = 'TKT-' . now()->format('Ymd') . '-' . str_pad((string) (DB::table('tickets_internos')->count() + 1), 4, '0', STR_PAD_LEFT);
        $id = DB::table('tickets_internos')->insertGetId([
            'codigo' => $codigo,
            'sucursal_id' => Auth::user()?->sucursal_id,
            'creado_por' => Auth::id() ?? 1,
            'categoria' => $data['categoria'] ?? 'SOPORTE',
            'prioridad' => $data['prioridad'],
            'estado' => 'ABIERTO',
            'asunto' => $data['asunto'],
            'descripcion' => $data['descripcion'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'codigo' => $codigo, 'message' => 'Ticket interno creado.'], 201);
    }

    // ==================== FASE 7: CUMPLIMIENTO IVE / PLA AMPLIADO ====================

    public function listarRts(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => DB::table('cumplimiento_rts')->orderByDesc('fecha_deteccion')->get()]);
    }

    public function registrarRts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cliente_id' => 'nullable|integer',
            'fecha_deteccion' => 'required|date',
            'monto_sospechoso' => 'required|numeric|min:0',
            'modalidad' => 'nullable|string|max:80',
            'forma_pago' => 'nullable|string|max:60',
            'descripcion_hechos' => 'required|string|min:10',
        ]);

        $num = 'RTS-' . now()->format('Y') . '-' . str_pad((string) (DB::table('cumplimiento_rts')->count() + 1), 4, '0', STR_PAD_LEFT);
        $id = DB::table('cumplimiento_rts')->insertGetId([
            'numero_expediente' => $num,
            'cliente_id' => $data['cliente_id'] ?? null,
            'sucursal_id' => Auth::user()?->sucursal_id,
            'fecha_deteccion' => $data['fecha_deteccion'],
            'monto_sospechoso' => round((float) $data['monto_sospechoso'], 2),
            'modalidad' => $data['modalidad'] ?? null,
            'forma_pago' => $data['forma_pago'] ?? null,
            'descripcion_hechos' => $data['descripcion_hechos'],
            'estado' => 'EN_ANALISIS',
            'oficial_id' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'numero_expediente' => $num, 'message' => 'Expediente RTS creado.'], 201);
    }

    public function listarEstadosPatrimoniales(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => DB::table('cumplimiento_estados_patrimoniales')->orderByDesc('anio')->get()]);
    }

    public function guardarEstadoPatrimonial(Request $request): JsonResponse
    {
        $data = $request->validate([
            'empleado_id' => 'nullable|integer',
            'nombre_completo' => 'required|string|max:180',
            'dpi' => 'nullable|string|max:30',
            'puesto' => 'nullable|string|max:120',
            'anio' => 'required|integer|min:2020|max:2100',
            'activos_totales' => 'required|numeric|min:0',
            'pasivos_totales' => 'required|numeric|min:0',
            'ingresos_anuales' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string',
        ]);

        $patrimonio = round((float) $data['activos_totales'] - (float) $data['pasivos_totales'], 2);
        $id = DB::table('cumplimiento_estados_patrimoniales')->insertGetId([
            'empleado_id' => $data['empleado_id'] ?? null,
            'user_id' => Auth::id(),
            'nombre_completo' => $data['nombre_completo'],
            'dpi' => $data['dpi'] ?? null,
            'puesto' => $data['puesto'] ?? null,
            'anio' => $data['anio'],
            'activos_totales' => round((float) $data['activos_totales'], 2),
            'pasivos_totales' => round((float) $data['pasivos_totales'], 2),
            'patrimonio_neto' => $patrimonio,
            'ingresos_anuales' => round((float) $data['ingresos_anuales'], 2),
            'observaciones' => $data['observaciones'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'patrimonio_neto' => $patrimonio, 'message' => 'Estado patrimonial registrado.'], 201);
    }
}
