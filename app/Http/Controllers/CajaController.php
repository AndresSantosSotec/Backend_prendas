<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CajaAperturaCierre;
use App\Models\MovimientoCaja;
use App\Models\BovedaMovimiento;
use App\Http\Requests\CloseCashRegisterRequest;
use App\Http\Resources\CashRegisterClosureResource;
use App\Models\Boveda;
use App\Models\ConfiguracionSistema;
use App\Services\CashRegisterClosureService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class CajaController extends Controller
{
    protected CashRegisterClosureService $closureService;

    public function __construct(CashRegisterClosureService $closureService)
    {
        $this->closureService = $closureService;
    }
    /**
     * Obtener historial de aperturas y cierres (para el mes actual o filtro)
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('caja', 'ver_movimientos')) {
            return response()->json(['error' => 'No tienes permiso para ver movimientos de caja.'], 403);
        }

        $query = CajaAperturaCierre::with('user', 'sucursal')
            ->orderBy('fecha_apertura', 'desc');

        // Si no es admin, solo ver las propias? O depediendo de permisos.
        // Por ahora filtro por usuario si no se especifica lo contrario o si es un rol bajo
        // (Asumimos lógica simplificada, ajustar según RBAC real)
        if ($request->has('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // Filtro por mes actual por defecto si no hay fechas
        if (!$request->has('fecha_inicio')) {
            $query->whereMonth('fecha_apertura', Carbon::now()->month)
                  ->whereYear('fecha_apertura', Carbon::now()->year);
        }

        $cajas = $query->paginate(10);
        return response()->json($cajas);
    }

    /**
     * Verificar estado de caja del usuario actual
     * IMPORTANTE: Busca cualquier caja abierta, no solo la del día actual
     */
    public function checkEstado(Request $request)
    {
        $user = Auth::user();
        if (!$user) return response()->json(['error' => 'No autenticado'], 401);

        // Buscar CUALQUIER caja abierta del usuario (sin importar la fecha)
        $cajaAbierta = CajaAperturaCierre::where('user_id', $user->id)
            ->where('estado', 'abierta')
            ->with(['sucursal', 'user'])
            ->orderBy('fecha_apertura', 'desc')
            ->first();

        if ($cajaAbierta) {
            // Calcular movimientos actuales para devolver "total esperado"
            $totalMovimientos = MovimientoCaja::where('caja_id', $cajaAbierta->id)
                ->where('estado', 'aplicado')
                ->selectRaw("SUM(CASE WHEN tipo IN ('incremento', 'ingreso_pago') THEN monto ELSE -monto END) as total")
                ->value('total');

            $totalEsperado = $cajaAbierta->saldo_inicial + ($totalMovimientos ?? 0);
            $cajaAbierta->total_esperado_sistema = $totalEsperado;

            // Verificar si la caja es de un día anterior (pendiente de cierre)
            $esDeOtroDia = !Carbon::parse($cajaAbierta->fecha_apertura)->isToday();

            return response()->json([
                'estado'                         => 'abierta',
                'caja'                           => $cajaAbierta,
                'requiere_cierre'                => $esDeOtroDia,
                'cash_vault_integration_enabled' => ConfiguracionSistema::integracionCajaBovedaActiva(),
                'mensaje'                        => $esDeOtroDia
                    ? 'Tienes una caja pendiente de cierre del ' . Carbon::parse($cajaAbierta->fecha_apertura)->format('d/m/Y')
                    : null,
            ]);
        }

        return response()->json([
            'estado'                         => 'cerrada',
            'cash_vault_integration_enabled' => ConfiguracionSistema::integracionCajaBovedaActiva(),
            'mensaje'                        => 'No hay caja abierta. Puedes aperturar una nueva caja.',
        ]);
    }

    /**
     * Obtener TODAS las cajas abiertas (Solo admin/superadmin)
     * Permite al admin ver y gestionar cajas de otros usuarios
     * GET /cajas/todas-abiertas
     */
    public function todasAbiertas(Request $request)
    {
        $user = Auth::user();
        if (!$user) return response()->json(['error' => 'No autenticado'], 401);

        if (!$user->hasPermission('caja', 'gestionar_cajas')) {
            return response()->json(['error' => 'No tienes permiso para ver las cajas de otros usuarios.'], 403);
        }

        $cajas = CajaAperturaCierre::where('estado', 'abierta')
            ->with(['sucursal', 'user'])
            ->orderBy('fecha_apertura', 'desc')
            ->get();

        // Calcular total esperado para cada caja
        $cajas->each(function ($caja) {
            $totalMovimientos = MovimientoCaja::where('caja_id', $caja->id)
                ->where('estado', 'aplicado')
                ->selectRaw("SUM(CASE WHEN tipo IN ('incremento', 'ingreso_pago') THEN monto ELSE -monto END) as total")
                ->value('total');

            $caja->total_esperado_sistema = $caja->saldo_inicial + ($totalMovimientos ?? 0);
            $caja->es_de_otro_dia = !Carbon::parse($caja->fecha_apertura)->isToday();
        });

        return response()->json([
            'success' => true,
            'data' => $cajas,
            'total' => $cajas->count()
        ]);
    }

    /**
     * Ver detalle de una caja específica (admin puede ver cualquiera)
     * GET /cajas/{id}/detalle
     */
    public function detalleCaja(Request $request, $id)
    {
        $user = Auth::user();
        if (!$user) return response()->json(['error' => 'No autenticado'], 401);

        $caja = CajaAperturaCierre::with(['sucursal', 'user'])->findOrFail($id);

        // Solo el dueño o admin/superadmin pueden ver
        if ((int)$caja->user_id !== (int)$user->id && !$user->hasPermission('caja', 'gestionar_cajas')) {
            return response()->json(['error' => 'No tienes permiso para ver esta caja.'], 403);
        }

        // Calcular total esperado
        $totalMovimientos = MovimientoCaja::where('caja_id', $caja->id)
            ->where('estado', 'aplicado')
            ->selectRaw("SUM(CASE WHEN tipo IN ('incremento', 'ingreso_pago') THEN monto ELSE -monto END) as total")
            ->value('total');

        $caja->total_esperado_sistema = $caja->saldo_inicial + ($totalMovimientos ?? 0);
        $caja->es_de_otro_dia = !Carbon::parse($caja->fecha_apertura)->isToday();

        // Obtener movimientos
        $movimientos = MovimientoCaja::where('caja_id', $caja->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'caja' => $caja,
            'movimientos' => $movimientos,
            'es_propia' => (int)$caja->user_id === (int)$user->id,
        ]);
    }

    /**
     * Abrir caja
     * NO se puede abrir si hay una caja abierta pendiente (aunque sea de otro día)
     * En modo integrado: se requiere bóveda origen y se descuenta el saldo inicial de ella.
     */
    public function abrir(Request $request)
    {
        $integracionActiva = ConfiguracionSistema::integracionCajaBovedaActiva();

        // Reglas de validación dinámicas según modo
        $rules = [
            'saldo_inicial'  => 'required|numeric|min:0',
            'fecha_apertura' => 'required|date',
        ];

        // Si la integración está activa, boveda_origen_id es obligatoria
        if ($integracionActiva) {
            $rules['boveda_origen_id'] = 'required|integer|exists:bovedas,id';
        }

        $request->validate($rules);

        $user = Auth::user();

        // LOG: contexto de la solicitud para facilitar debugging
        Log::info('Intento de apertura de caja', [
            'user_id'            => $user->id,
            'user_email'         => $user->email,
            'user_rol'           => $user->rol,
            'fecha_solicitada'   => $request->fecha_apertura,
            'saldo_inicial'      => $request->saldo_inicial,
            'boveda_origen_id'   => $request->boveda_origen_id,
            'integracion_activa' => $integracionActiva,
            'permisos_caja'      => $user->permissions()->where('modulo', 'caja')->pluck('accion')->toArray(),
        ]);

        if (!$user->hasPermission('caja', 'abrir')) {
            Log::warning('Apertura de caja rechazada: sin permiso caja.abrir', [
                'user_id'  => $user->id,
                'user_rol' => $user->rol,
                'permisos' => $user->permissions()->where('modulo', 'caja')->pluck('accion')->toArray(),
            ]);
            return response()->json(['error' => 'No tienes permiso para abrir caja.'], 403);
        }

        $fecha = $request->fecha_apertura ?? Carbon::now()->toDateString();
        $fechaCarbon = Carbon::parse($fecha)->startOfDay();

        // Validar permiso especial (estrictamente opt-in por user_permissions) si intenta aperturar con fecha distinta a hoy
        if (!$fechaCarbon->isToday()) {
            $puedeEditarFecha = $user->permissions()
                ->where('modulo', 'caja')
                ->where('accion', 'editar_fecha_apertura')
                ->exists();

            if (!$puedeEditarFecha) {
                return response()->json([
                    'error' => 'No tienes permiso para abrir caja con una fecha distinta a la actual.',
                ], 403);
            }

            if ($fechaCarbon->isFuture()) {
                return response()->json([
                    'error' => 'No se puede aperturar caja con una fecha futura.',
                ], 422);
            }
        }

        // PRIMERO: Verificar si hay alguna caja abierta pendiente (de cualquier fecha)
        $cajaPendiente = CajaAperturaCierre::where('user_id', $user->id)
            ->where('estado', 'abierta')
            ->first();

        if ($cajaPendiente) {
            // Si la caja pendiente es de hoy, retornarla para continuar
            if (Carbon::parse($cajaPendiente->fecha_apertura)->isToday()) {
                $totalMovimientos = MovimientoCaja::where('caja_id', $cajaPendiente->id)
                    ->where('estado', 'aplicado')
                    ->selectRaw("SUM(CASE WHEN tipo IN ('incremento', 'ingreso_pago') THEN monto ELSE -monto END) as total")
                    ->value('total');

                $cajaPendiente->total_esperado_sistema = $cajaPendiente->saldo_inicial + ($totalMovimientos ?? 0);
                $cajaPendiente->load(['sucursal', 'user']);

                return response()->json([
                    'message'    => 'Ya tienes una caja abierta para hoy. Continuando con la caja existente.',
                    'caja'       => $cajaPendiente,
                    'ya_existia' => true,
                ]);
            }

            // Si es de otro día, NO permitir apertura hasta cerrar
            Log::warning('Apertura de caja rechazada: caja pendiente de cierre de otro día', [
                'user_id'           => $user->id,
                'user_rol'          => $user->rol,
                'caja_pendiente_id' => $cajaPendiente->id,
                'fecha_pendiente'   => $cajaPendiente->fecha_apertura,
            ]);
            return response()->json([
                'error'          => 'No puedes abrir una nueva caja. Tienes una caja pendiente de cierre del ' .
                    Carbon::parse($cajaPendiente->fecha_apertura)->format('d/m/Y') .
                    '. Debes cerrarla primero.',
                'caja_pendiente' => true,
                'caja'           => $cajaPendiente,
            ], 400);
        }

        // ── MODO INTEGRADO: validar y debitar bóveda ──────────────────────────
        if ($integracionActiva) {
            $boveda = Boveda::activas()->findOrFail($request->boveda_origen_id);

            if (!$boveda->puedeRetirarMonto($request->saldo_inicial)) {
                return response()->json([
                    'error' => 'La bóveda seleccionada no tiene fondos suficientes. ' .
                        'Saldo disponible: ' . $boveda->saldo_actual,
                ], 422);
            }

            try {
                return DB::transaction(function () use ($user, $fecha, $request, $boveda) {
                    $sucursalApertura = $request->sucursal_id 
                        ?? $request->header('X-Sucursal-Activa') 
                        ?? $user->sucursal_id 
                        ?? ($boveda->sucursal_id ?? 1);

                    // 1. Crear apertura de caja
                    $caja = CajaAperturaCierre::create([
                        'user_id'          => $user->id,
                        'sucursal_id'      => $sucursalApertura,
                        'fecha_apertura'   => $fecha,
                        'hora_apertura'    => Carbon::now()->toTimeString(),
                        'saldo_inicial'    => $request->saldo_inicial,
                        'estado'           => 'abierta',
                        'boveda_origen_id' => $boveda->id,
                    ]);

                    // 2. Crear movimiento de salida en bóveda
                    $movBoveda = BovedaMovimiento::create([
                        'boveda_id'             => $boveda->id,
                        'usuario_id'            => $user->id,
                        'sucursal_id'           => $boveda->sucursal_id,
                        'tipo_movimiento'       => 'salida',
                        'monto'                 => $request->saldo_inicial,
                        'concepto'              => 'Apertura de caja #' . $caja->id . ' — saldo inicial',
                        'referencia'            => 'apertura_caja:' . $caja->id,
                        'estado'                => 'aprobado',
                        'aprobado_por'          => $user->id,
                        'fecha_aprobacion'      => now(),
                    ]);

                    // 3. Registrar ID del movimiento de bóveda en la caja
                    $caja->boveda_movimiento_apertura_id = $movBoveda->id;
                    $caja->save();

                    // 4. Actualizar saldo de bóveda
                    $boveda->actualizarSaldo();

                    $caja->load(['sucursal', 'user', 'bovedaOrigen']);
                    $caja->total_esperado_sistema = $caja->saldo_inicial;

                    return response()->json([
                        'message'          => 'Caja aperturada correctamente. Saldo debitado de bóveda.',
                        'caja'             => $caja,
                        'boveda_movimiento' => $movBoveda,
                    ]);
                });
            } catch (\Exception $e) {
                Log::error('Error en apertura de caja integrada: ' . $e->getMessage());
                return response()->json(['error' => 'Error al aperturar la caja: ' . $e->getMessage()], 500);
            }
        }

        // ── MODO DESCONECTADO: apertura normal ────────────────────────────────
        // Nota: se permite abrir nueva caja aunque ya se haya cerrado una el mismo día.
        $sucursalAperturaDesc = $request->sucursal_id 
            ?? $request->header('X-Sucursal-Activa') 
            ?? $user->sucursal_id 
            ?? 1;

        $caja = new CajaAperturaCierre();
        $caja->user_id      = $user->id;
        $caja->sucursal_id  = $sucursalAperturaDesc;
        $caja->fecha_apertura = $fecha;
        $caja->hora_apertura  = Carbon::now()->toTimeString();
        $caja->saldo_inicial  = $request->saldo_inicial;
        $caja->estado         = 'abierta';
        $caja->save();

        $caja->load(['sucursal', 'user']);
        $caja->total_esperado_sistema = $caja->saldo_inicial;

        return response()->json(['message' => 'Caja aperturada correctamente', 'caja' => $caja]);
    }

    /**
     * Cerrar caja (transfiere a la bóveda seleccionada o automáticamente si solo hay una)
     */
    public function cerrar(Request $request, $id)
    {
        $request->validate([
            'saldo_final_real' => 'required|numeric|min:0',
            'detalles_arqueo' => 'nullable|json',
            'boveda_destino_id' => 'nullable|integer|exists:bovedas,id',
        ]);

        $caja = CajaAperturaCierre::findOrFail($id);
        $user = Auth::user();

        // Verificar propiedad o rol administrador/superadmin
        if (!$user->hasPermission('caja', 'cerrar')) {
            return response()->json(['error' => 'No tienes permiso para cerrar caja.'], 403);
        }

        if ((int)$caja->user_id !== (int)$user->id && !$user->hasPermission('caja', 'gestionar_cajas')) {
            return response()->json(['error' => 'No tienes permiso para cerrar esta caja.'], 403);
        }

        if ($caja->estado === 'cerrada') {
            return response()->json(['error' => 'La caja ya está cerrada.'], 400);
        }

        // Determinar bóveda destino
        $boveda = null;
        if ($request->boveda_destino_id) {
            // El usuario eligió explícitamente una bóveda
            $boveda = Boveda::activas()->find($request->boveda_destino_id);
        }

        if (!$boveda) {
            // Auto-seleccionar bóveda destino:
            // 1. Intentar con la sucursal de la caja o del usuario
            $sucursalId = $caja->sucursal_id 
                ?: $request->header('X-Sucursal-Activa') 
                ?: $user->sucursal_id;

            if ($sucursalId) {
                $bovedasDisponibles = Boveda::activas()->deSucursal($sucursalId)->get();
                if ($bovedasDisponibles->isNotEmpty()) {
                    // Priorizar tipo 'principal', luego 'general', o la primera disponible
                    $boveda = $bovedasDisponibles->firstWhere('tipo', 'principal')
                        ?? $bovedasDisponibles->firstWhere('tipo', 'general')
                        ?? $bovedasDisponibles->first();
                }
            }

            // 2. Si no se encontró bóveda por sucursal (ej: usuario admin sin sucursal fija asignada),
            // buscar entre todas las bóvedas activas del sistema (priorizando 'principal' o 'general')
            if (!$boveda) {
                $boveda = Boveda::activas()->principales()->first()
                    ?? Boveda::activas()->generales()->first()
                    ?? Boveda::activas()->first();
            }
        }

        // Si la caja no tenía sucursal_id pero se asignó a una bóveda, vincularla
        if (!$caja->sucursal_id && $boveda) {
            $caja->sucursal_id = $boveda->sucursal_id;
            $caja->save();
        }

        $desglose = null;
        if ($request->detalles_arqueo) {
            $decoded = json_decode($request->detalles_arqueo, true);
            $desglose = is_array($decoded) ? $decoded : null;
        }

        // Usar el servicio de cierre que ya maneja la transferencia a bóveda
        [$cajaCerrada, $movimientoBoveda] = $this->closureService->closeAndTransferToVault($caja, [
            'monto_total_efectivo' => $request->saldo_final_real,
            'desglose_denominaciones' => $desglose,
            'enviar_a_boveda' => $boveda !== null && (float)$request->saldo_final_real > 0,
            'boveda_destino_id' => $boveda?->id,
            'cajero_id' => $caja->user_id,
            'observaciones' => null,
        ]);

        $mensaje = 'Caja cerrada correctamente';
        if ($movimientoBoveda) {
            $mensaje .= '. Saldo transferido a bóveda automáticamente (' . ($boveda?->nombre ?? 'Bóveda') . ').';
        }

        return response()->json([
            'message' => $mensaje,
            'caja' => $cajaCerrada,
            'boveda_movimiento' => $movimientoBoveda,
        ]);
    }

    /**
     * Cerrar caja con opción de transferir el saldo final a una bóveda destino.
     *
     * Endpoint REST nuevo orientado a React:
     *  POST /api/v1/cash-registers/{id}/close
     */
    public function closeWithVault(CloseCashRegisterRequest $request, $id)
    {
        $caja = CajaAperturaCierre::findOrFail($id);
        $user = Auth::user();

        // Reutilizar la misma regla de permisos que el cierre clásico:
        // solo el dueño de la caja o un admin/superadmin pueden cerrarla
        if (!$user->hasPermission('caja', 'cerrar')) {
            return response()->json(['error' => 'No tienes permiso para cerrar caja.'], 403);
        }

        if ((int)$caja->user_id !== (int)$user->id && !$user->hasPermission('caja', 'gestionar_cajas')) {
            return response()->json(['error' => 'No tienes permiso para cerrar esta caja.'], 403);
        }

        if ($caja->estado === 'cerrada') {
            return response()->json(['error' => 'La caja ya está cerrada.'], 400);
        }

        // Ejecutar lógica de cierre + (opcional) transferencia a bóveda en una transacción
        [$cajaCerrada, $movimientoBoveda] = $this->closureService->closeAndTransferToVault($caja, [
            'monto_total_efectivo' => $request->input('monto_total_efectivo'),
            'desglose_denominaciones' => $request->input('desglose_denominaciones', []),
            'enviar_a_boveda' => $request->boolean('enviar_a_boveda') && (float)$request->input('monto_total_efectivo') > 0,
            'boveda_destino_id' => $request->input('boveda_destino_id'),
            'cajero_id' => $request->input('cajero_id') ?? $caja->user_id,
            'observaciones' => $request->input('observaciones'),
        ]);

        // Respuesta normalizada vía Resource para que el frontend tenga estructura estable
        return new CashRegisterClosureResource([
            'caja' => $cajaCerrada,
            'boveda_movimiento' => $movimientoBoveda,
        ]);
    }

    /**
     * Registrar movimiento manual (Incremento/Decremento)
     *
     * En modo integrado:
     *  - Incremento: crea un movimiento en bóveda tipo egreso con estado 'pendiente_aprobacion'.
     *  - Decremento: crea un movimiento en bóveda tipo ingreso con estado 'pendiente_aprobacion'.
     *  El movimiento en caja queda en estado 'pendiente_boveda' hasta que un administrador de bóveda lo aprueba.
     *
     * En modo desconectado (actual):
     *  - Comportamiento idéntico al original: movimiento de caja en estado 'aplicado'.
     */
    public function registrarMovimiento(Request $request)
    {
        try {
            $integracionActiva = ConfiguracionSistema::integracionCajaBovedaActiva();

            $rules = [
                'caja_id'          => 'required|exists:caja_apertura_cierres,id',
                'tipo'             => 'required|in:incremento,decremento',
                'monto'            => 'required|numeric|min:0.01',
                'concepto'         => 'required|string',
                'detalles'         => 'nullable|json',
                'fecha_movimiento' => 'nullable|date',
            ];

            // Si la integración está activa, boveda_id es obligatoria
            if ($integracionActiva) {
                $rules['boveda_id'] = 'required|integer|exists:bovedas,id';
            }

            $request->validate($rules);

            // Verificar que la caja esté abierta
            $caja = CajaAperturaCierre::find($request->caja_id);
            if (!$caja) {
                return response()->json(['error' => 'Caja no encontrada'], 404);
            }

            if ($caja->estado !== 'abierta') {
                return response()->json(['error' => 'La caja está cerrada. No se pueden registrar movimientos.'], 400);
            }

            // Admin/superadmin pueden registrar movimientos en cualquier caja abierta
            $user = Auth::user();
            if (!$user->hasPermission('caja', 'ver_movimientos')) {
                return response()->json(['error' => 'No tienes permiso para registrar movimientos en caja.'], 403);
            }

            if ((int)$caja->user_id !== (int)$user->id) {
                if (!$user->hasPermission('caja', 'gestionar_cajas')) {
                    return response()->json(['error' => 'No tienes permiso para registrar movimientos en esta caja.'], 403);
                }
            }

            // Validar fecha personalizada del movimiento (mismo permiso especial opt-in caja.editar_fecha_apertura)
            $fechaMovimientoTs = null;
            if ($request->filled('fecha_movimiento')) {
                $fechaMovCarbon = Carbon::parse($request->fecha_movimiento)->startOfDay();
                if (!$fechaMovCarbon->isToday()) {
                    $puedeEditarFecha = $user->permissions()
                        ->where('modulo', 'caja')
                        ->where('accion', 'editar_fecha_apertura')
                        ->exists();

                    if (!$puedeEditarFecha) {
                        return response()->json([
                            'error' => 'No tienes permiso para registrar movimientos con una fecha distinta a la actual.',
                        ], 403);
                    }

                    if ($fechaMovCarbon->isFuture()) {
                        return response()->json([
                            'error' => 'No se puede registrar un movimiento con una fecha futura.',
                        ], 422);
                    }

                    $fechaMovimientoTs = $fechaMovCarbon->copy()->setTimeFrom(Carbon::now());
                }
            }

            // ── MODO INTEGRADO ─────────────────────────────────────────────────────
            if ($integracionActiva) {
                $boveda = Boveda::activas()->findOrFail($request->boveda_id);

                return DB::transaction(function () use ($user, $request, $caja, $boveda, $fechaMovimientoTs) {
                    if ($request->tipo === 'incremento') {
                        // Verificar que la bóveda tenga saldo suficiente
                        if (!$boveda->puedeRetirarMonto($request->monto)) {
                            return response()->json([
                                'error' => 'La bóveda origen no cuenta con saldo suficiente para este incremento.',
                            ], 422);
                        }

                        // Verificar si la bóveda requiere aprobación
                        $requiereAprobacion = ($boveda->requiere_aprobacion && !$user->hasPermission('boveda', 'aprobar'));
                        $estadoBoveda = $requiereAprobacion ? 'pendiente' : 'aprobado';
                        $estadoCaja = $requiereAprobacion ? 'pendiente' : 'aplicado';

                        // 1. Crear movimiento de caja
                        $movCaja = MovimientoCaja::create([
                            'caja_id'      => $caja->id,
                            'tipo'         => 'incremento',
                            'monto'        => $request->monto,
                            'concepto'     => $request->concepto,
                            'detalles_movimiento' => $request->detalles,
                            'user_id'      => $user->id,
                            'estado'       => $estadoCaja,
                            'boveda_id'    => $boveda->id,
                            'estado_boveda' => $requiereAprobacion ? 'pendiente_aprobacion' : 'aprobado',
                            'fecha_aprobacion_boveda' => $requiereAprobacion ? null : now(),
                            'aprobado_por_id' => $requiereAprobacion ? null : $user->id,
                        ]);

                        // 2. Crear movimiento de bóveda (salida)
                        $movBoveda = BovedaMovimiento::create([
                            'boveda_id'       => $boveda->id,
                            'usuario_id'      => $user->id,
                            'sucursal_id'     => $boveda->sucursal_id,
                            'tipo_movimiento' => 'salida',
                            'monto'           => $request->monto,
                            'concepto'        => 'Incremento de caja #' . $caja->id . ' — ' . $request->concepto,
                            'referencia'      => 'incremento_caja:' . $movCaja->id,
                            'estado'          => $estadoBoveda,
                            'aprobado_por'    => $requiereAprobacion ? null : $user->id,
                            'fecha_aprobacion' => $requiereAprobacion ? null : now(),
                        ]);

                        // 3. Enlazar movimiento de bóveda al movimiento de caja
                        $movCaja->boveda_movimiento_id = $movBoveda->id;
                        if ($fechaMovimientoTs) {
                            $movCaja->created_at = $fechaMovimientoTs;
                            $movBoveda->created_at = $fechaMovimientoTs;
                            $movBoveda->save();
                        }
                        $movCaja->save();

                        // 4. Si se aplicó de inmediato, actualizar saldo de la bóveda
                        if (!$requiereAprobacion) {
                            $boveda->actualizarSaldo();
                        }

                        $movCaja->load('user', 'boveda');

                        return response()->json([
                            'message'             => $requiereAprobacion
                                ? 'Solicitud de incremento enviada. Pendiente de aprobación del encargado de bóveda.'
                                : 'Incremento registrado y aplicado correctamente a la caja.',
                            'movimiento'          => $movCaja,
                            'boveda_movimiento'   => $movBoveda,
                            'requiere_aprobacion' => $requiereAprobacion,
                        ], 201);

                    } else {
                        // Decremento: caja → bóveda (se aplica inmediatamente)
                        // Verificar que la bóveda puede recibir el monto
                        if (!$boveda->puedeRecibirMonto($request->monto)) {
                            return response()->json([
                                'error' => 'La bóveda destino no puede recibir ese monto (supera saldo máximo permitido).',
                            ], 422);
                        }

                        // 1. Crear movimiento de caja aplicado
                        $movCaja = MovimientoCaja::create([
                            'caja_id'      => $caja->id,
                            'tipo'         => 'decremento',
                            'monto'        => $request->monto,
                            'concepto'     => $request->concepto,
                            'detalles_movimiento' => $request->detalles,
                            'user_id'      => $user->id,
                            'estado'       => 'aplicado',
                            'boveda_id'    => $boveda->id,
                            'estado_boveda' => 'aprobado',
                            'fecha_aprobacion_boveda' => now(),
                            'aprobado_por_id' => $user->id,
                        ]);

                        // 2. Crear movimiento de bóveda aprobado (entrada desde caja)
                        $movBoveda = BovedaMovimiento::create([
                            'boveda_id'       => $boveda->id,
                            'usuario_id'      => $user->id,
                            'sucursal_id'     => $boveda->sucursal_id,
                            'tipo_movimiento' => 'entrada',
                            'monto'           => $request->monto,
                            'concepto'        => 'Decremento de caja #' . $caja->id . ' — ' . $request->concepto,
                            'referencia'      => 'decremento_caja:' . $movCaja->id,
                            'estado'          => 'aprobado',
                            'aprobado_por'    => $user->id,
                            'fecha_aprobacion' => now(),
                        ]);

                        // 3. Enlazar y actualizar saldo de bóveda
                        $movCaja->boveda_movimiento_id = $movBoveda->id;
                        if ($fechaMovimientoTs) {
                            $movCaja->created_at = $fechaMovimientoTs;
                            $movBoveda->created_at = $fechaMovimientoTs;
                            $movBoveda->save();
                        }
                        $movCaja->save();
                        $boveda->actualizarSaldo();

                        $movCaja->load('user', 'boveda');

                        return response()->json([
                            'message'           => 'Decremento registrado. Fondos transferidos a bóveda.',
                            'movimiento'        => $movCaja,
                            'boveda_movimiento' => $movBoveda,
                        ]);
                    }
                });
            }

            // ── MODO DESCONECTADO: movimiento simple ───────────────────────────────
            $movimiento = new MovimientoCaja();
            $movimiento->caja_id             = $request->caja_id;
            $movimiento->tipo                = $request->tipo;
            $movimiento->monto               = $request->monto;
            $movimiento->concepto            = $request->concepto;
            $movimiento->detalles_movimiento = $request->detalles;
            $movimiento->user_id             = Auth::id();
            $movimiento->estado              = 'aplicado';
            if ($fechaMovimientoTs) {
                $movimiento->created_at = $fechaMovimientoTs;
            }
            $movimiento->save();

            $movimiento->load('user');

            return response()->json([
                'message'    => 'Movimiento registrado correctamente',
                'movimiento' => $movimiento,
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'error'  => 'Error de validación',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::error('Error registrando movimiento de caja: ' . $e->getMessage());
            return response()->json([
                'error' => 'Error interno al registrar el movimiento',
            ], 500);
        }
    }

    /**
     * Obtener movimientos de una caja
     * Admin/superadmin pueden ver movimientos de cualquier caja
     */
    public function getMovimientos($id)
    {
        $user = Auth::user();
        $caja = CajaAperturaCierre::findOrFail($id);

        // Solo el dueño o admin/superadmin pueden ver los movimientos
        if ((int)$caja->user_id !== (int)$user->id && !$user->hasPermission('caja', 'gestionar_cajas')) {
            return response()->json(['error' => 'No tienes permiso para ver estos movimientos.'], 403);
        }

       $movimientos = MovimientoCaja::where('caja_id', $id)
           ->with('user')
           ->orderBy('created_at', 'desc')
           ->get();

       return response()->json($movimientos);
    }

    /**
     * Anular un movimiento de caja (Solo administradores o con permiso gestionar_cajas)
     */
    public function anularMovimiento(Request $request, $id)
    {
        $user = Auth::user();

        if (!in_array($user->rol, ['superadmin', 'administrador']) && !$user->hasPermission('caja', 'gestionar_cajas') && !$user->hasPermission('caja', 'anular_movimiento')) {
            return response()->json(['error' => 'No tienes permiso para anular movimientos de caja.'], 403);
        }

        $request->validate([
            'motivo' => 'required|string|max:500',
        ]);

        $movimiento = MovimientoCaja::with(['caja', 'bovedaMovimiento'])->findOrFail($id);

        if ($movimiento->estaAnulado()) {
            return response()->json(['error' => 'El movimiento ya se encuentra anulado.'], 400);
        }

        $caja = $movimiento->caja;
        if (!$caja || $caja->estado !== 'abierta') {
            return response()->json(['error' => 'Solo se pueden anular movimientos de una caja que se encuentre abierta.'], 400);
        }

        if ($movimiento->tipo === 'ingreso_pago') {
            return response()->json([
                'error' => 'Los cobros o pagos de cuotas deben anularse desde el módulo de Créditos > Historial de Pagos para recalcular correctamente los saldos de intereses y mora.'
            ], 422);
        }

        // Si es un egreso por desembolso de crédito, permitir anular el crédito y restituir el efectivo a caja
        if ($movimiento->tipo === 'egreso_desembolso') {
            $numeroCredito = $movimiento->detalles_movimiento['numero_credito'] ?? null;
            if (!$numeroCredito && preg_match('/#([A-Za-z0-9]+)/', $movimiento->concepto, $m)) {
                $numeroCredito = $m[1];
            }

            $credito = $numeroCredito ? \App\Models\CreditoPrendario::where('numero_credito', $numeroCredito)->first() : null;

            if ($credito && $credito->estado !== \App\Enums\EstadoCredito::ANULADO->value) {
                // Verificar que no tenga pagos registrados
                $tienePagos = $credito->movimientos()
                    ->where('tipo_movimiento', '!=', 'desembolso')
                    ->where('estado', 'activo')
                    ->exists();

                if ($tienePagos) {
                    return response()->json([
                        'error' => "El crédito #{$credito->numero_credito} tiene abonos o pagos activos. Debe anular primero los pagos desde Créditos antes de anular el desembolso."
                    ], 422);
                }

                return DB::transaction(function () use ($movimiento, $credito, $caja, $user, $request) {
                    $motivo = $request->motivo;

                    // 1. Anular crédito prendario
                    $credito->fecha_cancelacion = now();
                    $credito->loadMissing(['movimientos', 'planPagos', 'prendas']);

                    foreach ($credito->movimientos as $mov) {
                        if ($mov->estado === 'activo') {
                            $mov->update([
                                'estado' => 'anulado',
                                'reversado_por' => $user->id,
                                'fecha_reversion' => now(),
                                'motivo_reversion' => "Anulación de desembolso desde Caja #{$caja->id}: {$motivo}",
                            ]);
                        }
                    }

                    foreach ($credito->planPagos as $cuota) {
                        if (in_array($cuota->estado, ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])) {
                            $cuota->update([
                                'estado' => 'cancelada',
                                'observaciones' => "Crédito anulado desde Caja #{$caja->id}",
                            ]);
                        }
                    }

                    foreach ($credito->prendas as $prenda) {
                        if (!in_array($prenda->estado, [\App\Enums\EstadoPrenda::RECUPERADA->value, \App\Enums\EstadoPrenda::VENDIDA->value, \App\Enums\EstadoPrenda::DEVUELTA->value])) {
                            $prenda->update([
                                'estado' => \App\Enums\EstadoPrenda::DEVUELTA->value,
                                'fecha_recuperacion' => now(),
                                'observaciones' => "Crédito anulado desde Caja #{$caja->id}",
                            ]);
                        }
                        $prenda->delete();
                    }

                    try {
                        $diarios = \App\Models\Contabilidad\CtbDiario::where('credito_prendario_id', $credito->id)
                            ->where('estado', '!=', 'anulado')
                            ->get();
                        $ctbService = app(\App\Services\ContabilidadAutomaticaService::class);
                        foreach ($diarios as $diario) {
                            $ctbService->anularAsiento($diario->id, "Anulación desde Caja #{$caja->id}: {$motivo}", $user->id);
                        }
                    } catch (\Throwable $ce) {
                        Log::warning('Error al anular asientos en anulación de crédito desde caja: ' . $ce->getMessage());
                    }

                    $credito->estado = \App\Enums\EstadoCredito::ANULADO->value;
                    $credito->save();
                    $credito->recalcularSaldosDesdeKardex();

                    // 2. Anular el movimiento de caja
                    $movimiento->marcarAnulado([
                        'observaciones_boveda' => "Crédito #{$credito->numero_credito} anulado desde Caja por {$user->name}: {$motivo}",
                    ]);

                    \App\Models\AuditoriaCredito::registrar(
                        $credito->id,
                        'anulado_desde_caja',
                        'estado',
                        'vigente',
                        'anulado',
                        "Crédito y desembolso anulados desde Caja #{$caja->id} por {$user->name}. Motivo: {$motivo}",
                        $user->id
                    );

                    Log::info("Crédito #{$credito->numero_credito} y desembolso anulados desde Caja #{$caja->id} por usuario #{$user->id}");

                    return response()->json([
                        'message' => "Crédito #{$credito->numero_credito} y su desembolso fueron anulados correctamente. El efectivo fue restituido a la caja.",
                        'movimiento' => $movimiento,
                    ]);
                });
            }
        }

        return DB::transaction(function () use ($movimiento, $caja, $user, $request) {
            // Si tiene movimiento de bóveda enlazado, anularlo y recalcular saldo de bóveda
            if ($movimiento->boveda_movimiento_id && $movimiento->bovedaMovimiento) {
                $bovMov = $movimiento->bovedaMovimiento;
                $estadoAnteriorBoveda = $bovMov->estado;
                $bovMov->marcarAnulado();

                if ($estadoAnteriorBoveda === 'aprobado' && $bovMov->boveda) {
                    $bovMov->boveda->actualizarSaldo();
                }
            }

            $movimiento->marcarAnulado([
                'observaciones_boveda' => 'Anulado por ' . $user->name . ': ' . $request->motivo,
            ]);

            Log::info("Movimiento de caja #{$movimiento->id} anulado por usuario #{$user->id}: {$request->motivo}");

            return response()->json([
                'message' => 'Movimiento de caja anulado correctamente',
                'movimiento' => $movimiento,
            ]);
        });
    }
}
