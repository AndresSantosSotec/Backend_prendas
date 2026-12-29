<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OtroGastoTipo;
use App\Models\OtroGastoMovimiento;
use App\Models\CajaAperturaCierre;
use App\Models\MovimientoCaja;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class OtrosGastosController extends Controller
{
    // =========================================================
    //  CATÁLOGO DE TIPOS
    // =========================================================

    /** GET /otros-gastos/tipos */
    public function indexTipos(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'ver')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $query = OtroGastoTipo::query();

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }
        if ($request->filled('buscar')) {
            $query->where(function ($q) use ($request) {
                $q->where('nombre', 'like', '%' . $request->buscar . '%')
                  ->orWhere('grupo', 'like', '%' . $request->buscar . '%')
                  ->orWhere('nomenclatura', 'like', '%' . $request->buscar . '%');
            });
        }
        if ($request->boolean('activos', true)) {
            $query->where('activo', true);
        }
        if ($request->boolean('all', false)) {
            return response()->json(['success' => true, 'data' => $query->orderBy('nombre')->get()]);
        }

        $perPage = (int) $request->get('per_page', 15);
        $data = $query->orderBy('nombre')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => $data->items(),
            'meta'    => [
                'current_page' => $data->currentPage(),
                'last_page'    => $data->lastPage(),
                'total'        => $data->total(),
                'per_page'     => $data->perPage(),
            ],
        ]);
    }

    /** POST /otros-gastos/tipos */
    public function storeTipo(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'crear')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $validated = $request->validate([
            'nombre'      => 'required|string|max:150',
            'tipo'        => 'required|in:ingreso,egreso',
            'grupo'       => 'nullable|string|max:100',
            'nomenclatura'=> 'nullable|string|max:100',
            'tipo_linea'  => 'nullable|in:bien,servicio',
            'descripcion' => 'nullable|string',
            'activo'      => 'boolean',
        ]);

        $tipo = OtroGastoTipo::create($validated);

        return response()->json(['success' => true, 'data' => $tipo, 'message' => 'Tipo creado correctamente'], 201);
    }

    /** PUT /otros-gastos/tipos/{id} */
    public function updateTipo(Request $request, $id)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'editar')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $tipo = OtroGastoTipo::findOrFail($id);

        $validated = $request->validate([
            'nombre'      => 'required|string|max:150',
            'tipo'        => 'required|in:ingreso,egreso',
            'grupo'       => 'nullable|string|max:100',
            'nomenclatura'=> 'nullable|string|max:100',
            'tipo_linea'  => 'nullable|in:bien,servicio',
            'descripcion' => 'nullable|string',
            'activo'      => 'boolean',
        ]);

        $tipo->update($validated);

        return response()->json(['success' => true, 'data' => $tipo, 'message' => 'Tipo actualizado correctamente']);
    }

    /** DELETE /otros-gastos/tipos/{id} */
    public function destroyTipo($id)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'eliminar')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $tipo = OtroGastoTipo::findOrFail($id);

        // Soft-delete usando activo flag (tienen SoftDeletes también)
        $tipo->update(['activo' => false]);
        $tipo->delete();

        return response()->json(['success' => true, 'message' => 'Tipo eliminado correctamente']);
    }

    // =========================================================
    //  MOVIMIENTOS (registrar ingresos / egresos)
    // =========================================================

    /** GET /otros-gastos/movimientos */
    public function indexMovimientos(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'ver')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }
        $canSeeAll = in_array($user->rol, ['superadmin', 'administrador']);

        $query = OtroGastoMovimiento::with(['tipo_gasto', 'user:id,name,email', 'sucursal:id,nombre'])
            ->where('estado', '!=', 'anulado');

        // Filtros
        if (!$canSeeAll) {
            $query->where('user_id', $user->id);
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }
        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha', '>=', $request->fecha_inicio);
        }
        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha', '<=', $request->fecha_fin);
        }
        if ($request->filled('mes') && $request->filled('anio')) {
            $query->whereMonth('fecha', $request->mes)->whereYear('fecha', $request->anio);
        }
        if ($request->filled('otro_gasto_tipo_id')) {
            $query->where('otro_gasto_tipo_id', $request->otro_gasto_tipo_id);
        }
        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->buscar);
            $query->where(function ($q) use ($buscar) {
                $q->where('concepto', 'LIKE', "%{$buscar}%")
                    ->orWhere('numero_recibo', 'LIKE', "%{$buscar}%")
                    ->orWhereHas('user', fn ($qu) => $qu->where('name', 'LIKE', "%{$buscar}%"))
                    ->orWhereHas('tipo_gasto', fn ($qt) => $qt->where('nombre', 'LIKE', "%{$buscar}%"));
            });
        }

        if ($request->boolean('all', false)) {
            return response()->json(['success' => true, 'data' => $query->orderBy('fecha', 'desc')->get()]);
        }

        $perPage = (int) $request->get('per_page', 20);
        $data = $query->orderBy('fecha', 'desc')->orderBy('id', 'desc')->paginate($perPage);

        // Resumen totales
        $totales = OtroGastoMovimiento::where('estado', 'aplicado')
            ->when(!$canSeeAll, fn($q) => $q->where('user_id', $user->id))
            ->when($request->filled('mes') && $request->filled('anio'), fn($q) =>
                $q->whereMonth('fecha', $request->mes)->whereYear('fecha', $request->anio))
            ->selectRaw("
                SUM(CASE WHEN tipo = 'ingreso' THEN monto ELSE 0 END) as total_ingresos,
                SUM(CASE WHEN tipo = 'egreso'  THEN monto ELSE 0 END) as total_egresos,
                COUNT(*) as total_registros
            ")
            ->first();

        return response()->json([
            'success' => true,
            'data'    => $data->items(),
            'meta'    => [
                'current_page'   => $data->currentPage(),
                'last_page'      => $data->lastPage(),
                'total'          => $data->total(),
                'per_page'       => $data->perPage(),
            ],
            'totales' => $totales,
        ]);
    }

    /** POST /otros-gastos/movimientos */
    public function storeMovimiento(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'crear')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $validated = $request->validate([
            'otro_gasto_tipo_id' => 'required|exists:otro_gasto_tipos,id',
            'monto'              => 'required|numeric|min:0.01',
            'concepto'           => 'required|string|max:255',
            'descripcion'        => 'nullable|string',
            'fecha'              => 'nullable|date',
            'numero_recibo'      => 'nullable|string|max:80',
            'forma_pago'         => 'nullable|in:efectivo,transferencia,cheque,otro',
            'es_depreciable'     => 'nullable|boolean',
            'af_categoria_id'    => 'nullable|integer|exists:af_categorias,id',
            'proveedor_id'       => 'nullable|integer|exists:proveedores,id',
        ]);

        $tipo   = OtroGastoTipo::findOrFail($validated['otro_gasto_tipo_id']);
        $fecha  = Carbon::parse($validated['fecha'] ?? now())->toDateString();

        DB::beginTransaction();
        try {
            // Buscar caja abierta del usuario para registrar el movimiento en ella
            $cajaAbierta = CajaAperturaCierre::where('user_id', $user->id)
                ->where('estado', 'abierta')
                ->first();

            $movimientoCajaId = null;

            if ($cajaAbierta) {
                // Crear movimiento en caja (incremento si es ingreso, decremento si es egreso)
                $mov = MovimientoCaja::create([
                    'caja_id'             => $cajaAbierta->id,
                    'tipo'                => $tipo->tipo === 'ingreso' ? 'incremento' : 'decremento',
                    'monto'               => $validated['monto'],
                    'concepto'            => 'Otro gasto: ' . ($validated['concepto'] ?: $tipo->nombre),
                    'detalles_movimiento' => json_encode([
                        'origen'          => 'otros_gastos',
                        'tipo_gasto'      => $tipo->nombre,
                        'forma_pago'      => $validated['forma_pago'] ?? 'efectivo',
                        'numero_recibo'   => $validated['numero_recibo'] ?? null,
                    ]),
                    'user_id'             => $user->id,
                    'estado'              => 'aplicado',
                ]);
                $movimientoCajaId = $mov->id;
            }

            // Obtener sucursal activa del usuario (desde el request o del perfil del usuario)
            $sucursalId = $request->header('X-Sucursal-Id') ?? ($user->sucursal_id ?? null);

            $registro = OtroGastoMovimiento::create([
                'user_id'            => $user->id,
                'sucursal_id'        => $sucursalId,
                'otro_gasto_tipo_id' => $tipo->id,
                'caja_id'            => $cajaAbierta?->id,
                'movimiento_caja_id' => $movimientoCajaId,
                'fecha'              => $fecha,
                'tipo'               => $tipo->tipo,
                'monto'              => $validated['monto'],
                'concepto'           => $validated['concepto'],
                'descripcion'        => $validated['descripcion'] ?? null,
                'numero_recibo'      => $validated['numero_recibo'] ?? null,
                'forma_pago'         => $validated['forma_pago'] ?? 'efectivo',
                'estado'             => 'aplicado',
                'es_depreciable'     => (bool) ($validated['es_depreciable'] ?? false),
                'af_categoria_id'    => $validated['af_categoria_id'] ?? null,
                'proveedor_id'       => $validated['proveedor_id'] ?? null,
            ]);

            // Puente automático hacia Bandeja de Activos Fijos Pendientes
            if (!empty($validated['es_depreciable']) && $tipo->tipo === 'egreso' && \Illuminate\Support\Facades\Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')->insertOrIgnore([
                    'origen_modulo'     => 'OTROS_GASTOS',
                    'origen_id'         => $registro->id,
                    'origen_linea_id'   => 0,
                    'fecha_adquisicion' => $fecha,
                    'descripcion'       => $registro->concepto,
                    'costo_adquisicion' => round((float) $registro->monto, 2),
                    'af_categoria_id'   => $validated['af_categoria_id'] ?? null,
                    'proveedor_id'      => $validated['proveedor_id'] ?? null,
                    'sucursal_id'       => $sucursalId,
                    'estado'            => 'PENDIENTE',
                    'created_at'        => now(),
                    'updated_at'        => now(),
                ]);
            }

            // Registrar asiento contable automático
            try {
                $contabilidadService = app(\App\Services\ContabilidadAutomaticaService::class);
                $tipoOp = $tipo->tipo === 'ingreso' ? 'otro_ingreso' : 'otro_gasto';
                $contabilidadService->registrarAsiento($tipoOp, [
                    'sucursal_id' => $sucursalId,
                    'usuario_id' => $user->id,
                    'caja_id' => $cajaAbierta?->id,
                    'otro_gasto_id' => $registro->id,
                    'monto' => $registro->monto,
                    'concepto' => $registro->concepto,
                    'numero_documento' => $registro->numero_recibo ?? ('OG-' . $registro->id),
                    'glosa' => ($tipo->tipo === 'ingreso' ? 'Ingreso: ' : 'Gasto: ') . $registro->concepto,
                    'fecha_documento' => $registro->fecha,
                    'forma_pago' => $registro->forma_pago ?? 'efectivo',
                ]);
            } catch (\Exception $contError) {
                Log::warning('Error al registrar asiento contable para otro gasto: ' . $contError->getMessage());
            }

            DB::commit();

            $registro->load(['tipo_gasto', 'user']);

            return response()->json([
                'success'        => true,
                'data'           => $registro,
                'aplico_en_caja' => $cajaAbierta !== null,
                'message'        => $cajaAbierta
                    ? 'Movimiento registrado y aplicado a la caja abierta'
                    : 'Movimiento registrado (sin caja abierta, no se aplicó a caja)',
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error registrando otro gasto: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al registrar el movimiento'], 500);
        }
    }

    /** POST /otros-gastos/movimientos/{id}/anular */
    public function anularMovimiento(Request $request, $id)
    {
        $request->validate(['motivo' => 'required|string|max:255']);

        $registro = OtroGastoMovimiento::findOrFail($id);
        $user     = Auth::user();

        // Solo el dueño o admin/superadmin
        if (!$user->hasPermission('otros_gastos', 'anular')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        if ($registro->user_id !== $user->id && !in_array($user->rol, ['superadmin', 'administrador'])) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        if ($registro->estado === 'anulado') {
            return response()->json(['success' => false, 'message' => 'El movimiento ya está anulado'], 400);
        }

        DB::beginTransaction();
        try {
            $registro->update([
                'estado'          => 'anulado',
                'anulado_motivo'  => $request->motivo,
            ]);

            if (\Illuminate\Support\Facades\Schema::hasTable('af_bandeja_pendientes')) {
                DB::table('af_bandeja_pendientes')
                    ->where('origen_modulo', 'OTROS_GASTOS')
                    ->where('origen_id', $registro->id)
                    ->where('estado', 'PENDIENTE')
                    ->update([
                        'estado'          => 'DESCARTADO',
                        'motivo_descarte' => 'Gasto origen anulado: ' . $request->motivo,
                        'descartado_por'  => $user->id,
                        'descartado_en'   => now(),
                        'updated_at'      => now(),
                    ]);
            }

            // Anular el movimiento de caja correspondiente si existe
            if ($registro->movimiento_caja_id) {
                $movCaja = MovimientoCaja::find($registro->movimiento_caja_id);
                if ($movCaja) {
                    // Crear movimiento inverso para revertir el efecto
                    MovimientoCaja::create([
                        'caja_id'             => $movCaja->caja_id,
                        'tipo'                => $movCaja->tipo === 'incremento' ? 'decremento' : 'incremento',
                        'monto'               => $movCaja->monto,
                        'concepto'            => 'ANULACIÓN - ' . $movCaja->concepto,
                        'detalles_movimiento' => json_encode(['origen' => 'anulacion_otro_gasto', 'motivo' => $request->motivo]),
                        'user_id'             => $user->id,
                        'estado'              => 'aplicado',
                    ]);
                }
            }

            DB::commit();
            return response()->json(['success' => true, 'message' => 'Movimiento anulado correctamente']);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error anulando otro gasto: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al anular'], 500);
        }
    }

    /** GET /otros-gastos/resumen-mes */
    public function resumenMes(Request $request)
    {
        $user   = Auth::user();
        if (!$user->hasPermission('otros_gastos', 'ver')) {
            return response()->json(['success' => false, 'message' => 'Sin permisos'], 403);
        }

        $mes    = (int) $request->get('mes', now()->month);
        $anio   = (int) $request->get('anio', now()->year);
        $canSeeAll = in_array($user->rol, ['superadmin', 'administrador']);

        $query = OtroGastoMovimiento::where('estado', 'aplicado')
            ->whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio)
            ->when(!$canSeeAll, fn($q) => $q->where('user_id', $user->id));

        $totales = $query->clone()->selectRaw("
            SUM(CASE WHEN tipo = 'ingreso' THEN monto ELSE 0 END) as total_ingresos,
            SUM(CASE WHEN tipo = 'egreso'  THEN monto ELSE 0 END) as total_egresos,
            COUNT(*) as total_movimientos
        ")->first();

        $porTipo = $query->clone()
            ->join('otro_gasto_tipos', 'otro_gasto_tipos.id', '=', 'otro_gasto_movimientos.otro_gasto_tipo_id')
            ->selectRaw("otro_gasto_tipos.nombre, otro_gasto_tipos.tipo, SUM(monto) as subtotal, COUNT(*) as cantidad")
            ->groupBy('otro_gasto_tipos.id', 'otro_gasto_tipos.nombre', 'otro_gasto_tipos.tipo')
            ->orderBy('subtotal', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'mes'     => $mes,
            'anio'    => $anio,
            'totales' => $totales,
            'por_tipo'=> $porTipo,
        ]);
    }
}
