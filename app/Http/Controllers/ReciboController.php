<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Recibo;
use App\Models\Cliente;
use App\Models\CajaAperturaCierre;
use App\Models\CreditoMovimiento;
use App\Models\Refrendo;
use App\Models\VentaCreditoMovimiento;
use App\Models\VentaPago;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Barryvdh\DomPDF\Facade\Pdf;

class ReciboController extends Controller
{
    /**
     * Obtener lista de recibos con filtros
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $query = Recibo::with(['cliente', 'usuario', 'sucursal']);

        if (!$user->hasPermission('recibos', 'ver')) {
            return response()->json(['error' => 'No tienes permisos para ver recibos'], 403);
        }

        // Filtros por permisos
        if (!in_array($user->rol, ['superadmin', 'administrador'])) {
            $query->where('sucursal_id', $user->sucursal_id);
        }

        // Filtros adicionales
        if ($request->tipo) {
            $query->where('tipo', $request->tipo);
        }

        if ($request->cliente_id) {
            $query->where('cliente_id', $request->cliente_id);
        }

        if ($request->fecha_inicio) {
            $query->whereDate('fecha', '>=', $request->fecha_inicio);
        }

        if ($request->fecha_fin) {
            $query->whereDate('fecha', '<=', $request->fecha_fin);
        }

        if ($request->estado) {
            $query->where('estado', $request->estado);
        }

        if ($request->sucursal_id) {
            $query->where('sucursal_id', $request->sucursal_id);
        }

        $recibos = $query->orderBy('created_at', 'desc')->paginate(50);

        return response()->json($recibos);
    }

    /**
     * Listado unificado de recibos generados por pagos en todas sus formas y fuentes:
     * - credito_movimientos (pagos, abonos, liquidaciones, intereses, renovaciones, refrendos, desembolsos, etc.)
     * - refrendos
     * - venta_credito_movimientos (cuotas y enganches de ventas a crédito)
     * - venta_pagos (pagos de ventas de contado / apartados / enganches)
     * GET /api/v1/recibos/pagos
     */
    public function recibosPagos(Request $request)
    {
        $user = Auth::user();
        $rol = strtolower((string) ($user?->rol ?? $user?->role ?? ''));
        $permitido = in_array($rol, ['superadmin', 'administrador', 'cajero', 'contador'], true)
            || ($user && ($user->hasPermission('recibos', 'ver') || $user->hasPermission('creditos', 'ver')));

        if (!$permitido) {
            return response()->json(['error' => 'No tienes permisos para ver recibos de pagos'], 403);
        }

        $isAdmin = in_array($rol, ['superadmin', 'administrador'], true);
        $sucursalFiltro = null;
        if (!$isAdmin) {
            $sucursalFiltro = $user?->sucursal_id ? (int) $user->sucursal_id : null;
        } elseif ($request->filled('sucursal_id') && $request->sucursal_id !== 'todas') {
            $sucursalFiltro = (int) $request->sucursal_id;
        }

        $fechaInicio = $request->filled('fecha_inicio') ? (string) $request->fecha_inicio : null;
        $fechaFin = $request->filled('fecha_fin') ? (string) $request->fecha_fin : null;
        $estadoFiltro = $request->filled('estado') && $request->estado !== 'todos' ? strtolower((string) $request->estado) : null;
        $tipoFiltro = $request->filled('tipo_movimiento') && $request->tipo_movimiento !== 'todos' ? strtolower((string) $request->tipo_movimiento) : null;
        $origenFiltro = $request->filled('origen') && $request->origen !== 'todos' ? strtolower((string) $request->origen) : null;
        $formaPagoFiltro = $request->filled('forma_pago') && $request->forma_pago !== 'todas' && $request->forma_pago !== 'todos'
            ? $this->normalizarFormaPago((string) $request->forma_pago)
            : null;
        $buscar = $request->filled('buscar') ? trim((string) $request->buscar) : '';
        $buscarLower = mb_strtolower($buscar);

        $unificado = collect();

        // 1. Movimientos de créditos prendarios (todas las formas de pago y tipos que generan recibo)
        if ((!$origenFiltro || $origenFiltro === 'credito_movimiento') && Schema::hasTable('credito_movimientos')) {
            $qMov = CreditoMovimiento::with([
                'creditoPrendario.cliente:id,nombres,apellidos,dpi,nit',
                'usuario:id,name,email',
                'sucursal:id,nombre',
            ])
                ->whereNotIn('tipo_movimiento', ['reversion', 'cargo_mora', 'cargo_administracion']);

            if ($sucursalFiltro) {
                $qMov->where('sucursal_id', $sucursalFiltro);
            }
            if ($fechaInicio) {
                $qMov->whereDate('fecha_movimiento', '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $qMov->whereDate('fecha_movimiento', '<=', $fechaFin);
            }

            foreach ($qMov->get() as $m) {
                $cred = $m->creditoPrendario;
                $cli = $cred?->cliente;
                $esDesembolso = strtolower((string) $m->tipo_movimiento) === 'desembolso';
                $pdfUrl = $esDesembolso
                    ? "/creditos-prendarios/{$m->credito_prendario_id}/recibo/pdf"
                    : "/creditos-prendarios/{$m->credito_prendario_id}/movimientos/{$m->id}/recibo";
                $formaPago = $this->normalizarFormaPago((string) ($m->forma_pago ?? 'efectivo'));
                $estado = strtolower((string) ($m->estado ?? 'activo'));
                $fechaSort = $m->fecha_movimiento ? $m->fecha_movimiento->format('Y-m-d') : ($m->created_at ? $m->created_at->format('Y-m-d') : '');
                $fechaIso = $m->fecha_registro
                    ? $m->fecha_registro->toISOString()
                    : ($m->fecha_movimiento ? $m->fecha_movimiento->toISOString() : null);

                $unificado->push([
                    'uid' => "cm-{$m->id}",
                    'id' => $m->id,
                    'origen' => 'credito_movimiento',
                    'credito_prendario_id' => $m->credito_prendario_id,
                    'venta_id' => null,
                    'cuota_id' => $m->cuota_id,
                    'numero_credito' => (string) ($cred?->numero_credito ?? '—'),
                    'numero_movimiento' => (string) $m->numero_movimiento,
                    'numero_recibo' => (string) ($m->numero_recibo ?: $m->numero_movimiento),
                    'tipo_movimiento' => (string) $m->tipo_movimiento,
                    'fecha_movimiento' => $fechaIso,
                    'fecha_sort' => $fechaSort . ' ' . ($m->created_at ? $m->created_at->format('H:i:s') : '00:00:00'),
                    'monto_total' => round((float) $m->monto_total, 2),
                    'capital' => round((float) $m->capital, 2),
                    'interes' => round((float) $m->interes, 2),
                    'mora' => round((float) $m->mora, 2),
                    'otros_cargos' => round((float) $m->otros_cargos, 2),
                    'forma_pago' => $formaPago,
                    'estado' => $estado,
                    'concepto' => $m->concepto,
                    'observaciones' => $m->observaciones,
                    'pdf_url' => $pdfUrl,
                    'pos_pdf_url' => null,
                    'puede_anular' => $estado === 'activo',
                    'cliente' => $cli ? [
                        'id' => $cli->id,
                        'nombre_completo' => trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')),
                        'dpi' => (string) ($cli->dpi ?? ''),
                    ] : null,
                    'usuario' => $m->usuario ? [
                        'id' => $m->usuario->id,
                        'name' => $m->usuario->name,
                    ] : null,
                    'sucursal' => $m->sucursal ? [
                        'id' => $m->sucursal->id,
                        'nombre' => $m->sucursal->nombre,
                    ] : null,
                ]);
            }
        }

        // 2. Refrendos
        if ((!$origenFiltro || $origenFiltro === 'refrendo') && Schema::hasTable('refrendos')) {
            $qRef = Refrendo::with([
                'credito.cliente:id,nombres,apellidos,dpi,nit',
                'usuario:id,name,email',
                'sucursal:id,nombre',
            ]);

            if ($sucursalFiltro) {
                $qRef->where('sucursal_id', $sucursalFiltro);
            }
            if ($fechaInicio) {
                $qRef->whereDate('fecha_refrendo', '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $qRef->whereDate('fecha_refrendo', '<=', $fechaFin);
            }

            foreach ($qRef->get() as $r) {
                $cred = $r->credito;
                $cli = $cred?->cliente;
                $numRecibo = "REF-{$r->credito_id}-{$r->numero_refrendo}";
                $fechaRef = $r->fecha_refrendo;
                $fechaSort = $fechaRef ? $fechaRef->format('Y-m-d H:i:s') : ($r->created_at ? $r->created_at->format('Y-m-d H:i:s') : '');

                $unificado->push([
                    'uid' => "ref-{$r->id}",
                    'id' => $r->id,
                    'origen' => 'refrendo',
                    'credito_prendario_id' => $r->credito_id,
                    'venta_id' => null,
                    'cuota_id' => null,
                    'numero_credito' => (string) ($cred?->numero_credito ?? '—'),
                    'numero_movimiento' => $numRecibo,
                    'numero_recibo' => $numRecibo,
                    'tipo_movimiento' => 'refrendo_' . strtolower((string) ($r->tipo_refrendo ?? 'parcial')),
                    'fecha_movimiento' => $fechaRef ? $fechaRef->toISOString() : null,
                    'fecha_sort' => $fechaSort,
                    'monto_total' => round((float) $r->monto_total_pagado, 2),
                    'capital' => round((float) $r->monto_capital_pagado, 2),
                    'interes' => round((float) $r->monto_interes_adeudado, 2),
                    'mora' => round((float) $r->monto_mora_adeudado, 2),
                    'otros_cargos' => 0.0,
                    'forma_pago' => 'efectivo',
                    'estado' => 'activo',
                    'concepto' => $r->tipo_refrendo_descripcion,
                    'observaciones' => $r->observaciones,
                    'pdf_url' => "/creditos-prendarios/{$r->credito_id}/recibo/pdf",
                    'pos_pdf_url' => null,
                    'puede_anular' => false,
                    'cliente' => $cli ? [
                        'id' => $cli->id,
                        'nombre_completo' => trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')),
                        'dpi' => (string) ($cli->dpi ?? ''),
                    ] : null,
                    'usuario' => $r->usuario ? [
                        'id' => $r->usuario->id,
                        'name' => $r->usuario->name,
                    ] : null,
                    'sucursal' => $r->sucursal ? [
                        'id' => $r->sucursal->id,
                        'nombre' => $r->sucursal->nombre,
                    ] : null,
                ]);
            }
        }

        // 3. Movimientos de créditos de ventas (venta_credito_movimientos)
        if ((!$origenFiltro || $origenFiltro === 'venta_credito') && Schema::hasTable('venta_credito_movimientos')) {
            $qVcm = VentaCreditoMovimiento::with([
                'ventaCredito.venta:id,codigo_venta,numero_documento',
                'ventaCredito.cliente:id,nombres,apellidos,dpi,nit',
                'usuario:id,name,email',
                'sucursal:id,nombre',
            ])
                ->whereNotIn('tipo_movimiento', ['reversion', 'cargo_mora']);

            if ($sucursalFiltro) {
                $qVcm->where('sucursal_id', $sucursalFiltro);
            }
            if ($fechaInicio) {
                $qVcm->whereDate('fecha_movimiento', '>=', $fechaInicio);
            }
            if ($fechaFin) {
                $qVcm->whereDate('fecha_movimiento', '<=', $fechaFin);
            }

            foreach ($qVcm->get() as $vm) {
                $vc = $vm->ventaCredito;
                $venta = $vc?->venta;
                $cli = $vc?->cliente;
                $pdfUrl = $vm->cuota_id
                    ? "/ventas/cuotas/{$vm->cuota_id}/recibo"
                    : ($venta ? "/ventas/{$venta->id}/pdf" : null);
                $formaPago = $this->normalizarFormaPago((string) ($vm->forma_pago ?? 'efectivo'));
                $estado = strtolower((string) ($vm->estado ?? 'activo'));
                $fechaSort = $vm->fecha_movimiento ? $vm->fecha_movimiento->format('Y-m-d') : ($vm->created_at ? $vm->created_at->format('Y-m-d') : '');
                $fechaIso = $vm->fecha_registro
                    ? $vm->fecha_registro->toISOString()
                    : ($vm->fecha_movimiento ? $vm->fecha_movimiento->toISOString() : null);

                $unificado->push([
                    'uid' => "vcm-{$vm->id}",
                    'id' => $vm->id,
                    'origen' => 'venta_credito',
                    'credito_prendario_id' => 0,
                    'venta_id' => $venta?->id,
                    'cuota_id' => $vm->cuota_id,
                    'numero_credito' => (string) ($vc?->numero_credito ?? $venta?->codigo_venta ?? '—'),
                    'numero_movimiento' => (string) $vm->numero_movimiento,
                    'numero_recibo' => (string) ($vm->numero_recibo ?: $vm->numero_movimiento),
                    'tipo_movimiento' => (string) $vm->tipo_movimiento,
                    'fecha_movimiento' => $fechaIso,
                    'fecha_sort' => $fechaSort . ' ' . ($vm->created_at ? $vm->created_at->format('H:i:s') : '00:00:00'),
                    'monto_total' => round((float) $vm->monto_total, 2),
                    'capital' => round((float) $vm->capital, 2),
                    'interes' => round((float) $vm->interes, 2),
                    'mora' => round((float) $vm->mora, 2),
                    'otros_cargos' => round((float) $vm->otros_cargos, 2),
                    'forma_pago' => $formaPago,
                    'estado' => $estado,
                    'concepto' => $vm->concepto ?: 'Pago crédito de venta',
                    'observaciones' => $vm->observaciones,
                    'pdf_url' => $pdfUrl,
                    'pos_pdf_url' => $venta ? "/ventas/{$venta->id}/recibo-pos" : null,
                    'puede_anular' => false,
                    'cliente' => $cli ? [
                        'id' => $cli->id,
                        'nombre_completo' => trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')),
                        'dpi' => (string) ($cli->dpi ?? ''),
                    ] : null,
                    'usuario' => $vm->usuario ? [
                        'id' => $vm->usuario->id,
                        'name' => $vm->usuario->name,
                    ] : null,
                    'sucursal' => $vm->sucursal ? [
                        'id' => $vm->sucursal->id,
                        'nombre' => $vm->sucursal->nombre,
                    ] : null,
                ]);
            }
        }

        // 4. Pagos de ventas (contado, apartados, enganches)
        if ((!$origenFiltro || $origenFiltro === 'venta_pago') && Schema::hasTable('venta_pagos') && Schema::hasTable('ventas')) {
            $qVp = VentaPago::with([
                'venta.vendedor:id,name,email',
                'venta.sucursal:id,nombre',
                'venta.cliente:id,nombres,apellidos,dpi,nit',
                'metodoPago:id,nombre',
            ])->whereHas('venta', function ($qv) use ($sucursalFiltro, $fechaInicio, $fechaFin) {
                if ($sucursalFiltro) {
                    $qv->where('sucursal_id', $sucursalFiltro);
                }
                if ($fechaInicio) {
                    $qv->whereDate('fecha_venta', '>=', $fechaInicio);
                }
                if ($fechaFin) {
                    $qv->whereDate('fecha_venta', '<=', $fechaFin);
                }
            });

            foreach ($qVp->get() as $vp) {
                $venta = $vp->venta;
                if (!$venta) {
                    continue;
                }
                $cli = $venta->cliente;
                $tipoVenta = strtolower((string) ($venta->tipo_venta ?? 'contado'));
                $tipoMov = match ($tipoVenta) {
                    'apartado' => 'venta_apartado',
                    'credito', 'plan_pagos' => 'venta_credito',
                    default => 'venta_contado',
                };
                $estadoVenta = strtolower((string) ($venta->estado ?? ''));
                $estado = in_array($estadoVenta, ['cancelada', 'anulada'], true) ? 'anulado' : 'activo';
                $formaPago = $this->normalizarFormaPago((string) ($vp->metodoPago?->nombre ?? $venta->metodo_pago ?? 'efectivo'));
                $docRef = $venta->numero_documento ?: ($venta->codigo_venta ?: "VTA-{$venta->id}");
                $fechaVenta = $venta->fecha_venta ?? $vp->created_at;
                $fechaSort = $fechaVenta ? $fechaVenta->format('Y-m-d H:i:s') : '';
                $nombreCliente = $cli
                    ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? ''))
                    : (string) ($venta->cliente_nombre ?? 'Consumidor Final');

                $unificado->push([
                    'uid' => "vp-{$vp->id}",
                    'id' => $vp->id,
                    'origen' => 'venta_pago',
                    'credito_prendario_id' => 0,
                    'venta_id' => $venta->id,
                    'cuota_id' => null,
                    'numero_credito' => (string) ($venta->codigo_venta ?? $docRef),
                    'numero_movimiento' => "VP-{$vp->id}",
                    'numero_recibo' => (string) $docRef,
                    'tipo_movimiento' => $tipoMov,
                    'fecha_movimiento' => $fechaVenta ? $fechaVenta->toISOString() : null,
                    'fecha_sort' => $fechaSort,
                    'monto_total' => round((float) $vp->monto, 2),
                    'capital' => round((float) $vp->monto, 2),
                    'interes' => 0.0,
                    'mora' => 0.0,
                    'otros_cargos' => 0.0,
                    'forma_pago' => $formaPago,
                    'estado' => $estado,
                    'concepto' => $vp->referencia ? "Ref: {$vp->referencia}" : "Pago venta ({$tipoVenta})",
                    'observaciones' => $vp->observaciones,
                    'pdf_url' => "/ventas/{$venta->id}/pdf",
                    'pos_pdf_url' => "/ventas/{$venta->id}/recibo-pos",
                    'puede_anular' => false,
                    'cliente' => [
                        'id' => $cli?->id ?? 0,
                        'nombre_completo' => $nombreCliente ?: 'Consumidor Final',
                        'dpi' => (string) ($cli?->dpi ?? $venta->cliente_nit ?? ''),
                    ],
                    'usuario' => $venta->vendedor ? [
                        'id' => $venta->vendedor->id,
                        'name' => $venta->vendedor->name,
                    ] : null,
                    'sucursal' => $venta->sucursal ? [
                        'id' => $venta->sucursal->id,
                        'nombre' => $venta->sucursal->nombre,
                    ] : null,
                ]);
            }
        }

        // Aplicar filtros comunes en memoria
        $filtrados = $unificado->filter(function (array $item) use ($estadoFiltro, $tipoFiltro, $formaPagoFiltro, $buscarLower) {
            if ($estadoFiltro) {
                if ($estadoFiltro === 'anulado') {
                    if (!in_array($item['estado'], ['anulado', 'reversado'], true)) {
                        return false;
                    }
                } elseif ($item['estado'] !== $estadoFiltro) {
                    return false;
                }
            }

            if ($tipoFiltro) {
                $itemTipo = strtolower((string) $item['tipo_movimiento']);
                if ($tipoFiltro === 'refrendo') {
                    if ($itemTipo !== 'refrendo' && !str_starts_with($itemTipo, 'refrendo_')) {
                        return false;
                    }
                } elseif ($itemTipo !== $tipoFiltro) {
                    return false;
                }
            }

            if ($formaPagoFiltro && $item['forma_pago'] !== $formaPagoFiltro) {
                return false;
            }

            if ($buscarLower !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $item['numero_recibo'] ?? '',
                    $item['numero_movimiento'] ?? '',
                    $item['numero_credito'] ?? '',
                    $item['concepto'] ?? '',
                    $item['cliente']['nombre_completo'] ?? '',
                    $item['cliente']['dpi'] ?? '',
                    $item['usuario']['name'] ?? '',
                ]));
                if (!str_contains($haystack, $buscarLower)) {
                    return false;
                }
            }

            return true;
        })
            ->sortByDesc('fecha_sort')
            ->values();

        // Resumen global del conjunto filtrado
        $activos = $filtrados->where('estado', 'activo');
        $anulados = $filtrados->filter(fn ($i) => in_array($i['estado'], ['anulado', 'reversado'], true));
        $porFormaPago = [];
        foreach ($activos as $it) {
            $fp = $it['forma_pago'] ?: 'efectivo';
            $porFormaPago[$fp] = round(($porFormaPago[$fp] ?? 0) + (float) $it['monto_total'], 2);
        }

        // Paginación manual
        $perPage = min(200, max(1, (int) ($request->input('per_page') ?: 30)));
        $currentPage = max(1, (int) ($request->input('page') ?: 1));
        $total = $filtrados->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $items = $filtrados
            ->slice(($currentPage - 1) * $perPage, $perPage)
            ->map(function (array $row) {
                unset($row['fecha_sort']);
                return $row;
            })
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'resumen' => [
                'total_recibos' => $total,
                'total_activos' => $activos->count(),
                'total_anulados' => $anulados->count(),
                'monto_activo' => round((float) $activos->sum('monto_total'), 2),
                'monto_anulado' => round((float) $anulados->sum('monto_total'), 2),
                'por_forma_pago' => $porFormaPago,
            ],
            'meta' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'total' => $total,
                'per_page' => $perPage,
            ],
        ]);
    }

    /**
     * Normalizar etiqueta o código de forma de pago a clave estándar.
     */
    private function normalizarFormaPago(string $valor): string
    {
        $v = mb_strtolower(trim($valor));
        if ($v === '' || str_contains($v, 'efectivo') || $v === 'cash') {
            return 'efectivo';
        }
        if (str_contains($v, 'transfer')) {
            return 'transferencia';
        }
        if (str_contains($v, 'cheque')) {
            return 'cheque';
        }
        if (str_contains($v, 'debito') || str_contains($v, 'débito')) {
            return 'tarjeta_debito';
        }
        if (str_contains($v, 'credito') || str_contains($v, 'crédito')) {
            return 'tarjeta_credito';
        }
        if (str_contains($v, 'deposito') || str_contains($v, 'depósito')) {
            return 'deposito_bancario';
        }
        if (str_contains($v, 'mixto')) {
            return 'mixto';
        }
        if (str_contains($v, 'tarjeta')) {
            return 'tarjeta_debito';
        }
        return $v;
    }

    /**
     * Crear nuevo recibo individual
     */
    public function store(Request $request)
    {
        $request->validate([
            'tipo' => 'required|in:ingreso,egreso',
            'fecha' => 'required|date',
            'cliente_id' => 'nullable|exists:clientes,id',
            'monto' => 'required|numeric|min:0.01',
            'concepto' => 'required|string|max:500',
            'desglose_denominaciones' => 'nullable|array',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        $user = Auth::user();

        if (!$user->hasPermission('recibos', 'crear')) {
            return response()->json(['error' => 'No tienes permisos para crear recibos'], 403);
        }

        // Verificar caja abierta
        $cajaAbierta = CajaAperturaCierre::where('user_id', $user->id)
            ->where('estado', 'abierta')
            ->first();

        if (!$cajaAbierta) {
            return response()->json([
                'error' => 'Debes tener una caja abierta para emitir recibos'
            ], 400);
        }

        try {
            DB::beginTransaction();

            // Generar número de recibo
            $numeroRecibo = Recibo::generarNumeroRecibo($user->sucursal_id);

            $recibo = Recibo::create([
                'numero_recibo' => $numeroRecibo,
                'tipo' => $request->tipo,
                'fecha' => $request->fecha,
                'serie' => 'R',
                'cliente_id' => $request->cliente_id,
                'credito_id' => $request->credito_id,
                'caja_id' => $cajaAbierta->id,
                'monto' => $request->monto,
                'desglose_denominaciones' => $request->desglose_denominaciones,
                'concepto' => $request->concepto,
                'observaciones' => $request->observaciones,
                'user_id' => $user->id,
                'sucursal_id' => $user->sucursal_id,
                'estado' => 'emitido',
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Recibo emitido correctamente',
                'recibo' => $recibo->load(['cliente', 'usuario', 'sucursal']),
                'numero_recibo' => $numeroRecibo
            ], 201);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json(['error' => 'Error al crear recibo: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Ver detalle de recibo
     */
    public function show($id)
    {
        $user = Auth::user();
        $recibo = Recibo::with(['cliente', 'usuario', 'sucursal', 'caja', 'credito'])
            ->findOrFail($id);

        if (!$user->hasPermission('recibos', 'ver')) {
            return response()->json(['error' => 'No tienes permisos para ver recibos'], 403);
        }

        // Verificar permisos
        if (!in_array($user->rol, ['superadmin', 'administrador']) &&
            $recibo->sucursal_id != $user->sucursal_id) {
            return response()->json(['error' => 'No tienes permisos para ver este recibo'], 403);
        }

        return response()->json(['recibo' => $recibo]);
    }

    /**
     * Anular recibo
     */
    public function anular(Request $request, $id)
    {
        $request->validate([
            'motivo' => 'required|string|max:500'
        ]);

        /** @var User $user */
        $user = Auth::user();
        $recibo = Recibo::findOrFail($id);

        // Verificar permisos
        if (!$user->hasPermission('recibos', 'anular')) {
            return response()->json(['error' => 'No tienes permisos para anular recibos'], 403);
        }

        if (!$recibo->puedeAnular()) {
            return response()->json(['error' => 'Este recibo no puede ser anulado'], 400);
        }

        if ($recibo->anular($user, $request->motivo)) {
            return response()->json([
                'message' => 'Recibo anulado correctamente',
                'recibo' => $recibo->load(['cliente', 'usuario', 'sucursal'])
            ]);
        }

        return response()->json(['error' => 'No se pudo anular el recibo'], 400);
    }

    /**
     * Buscar cliente para recibo
     */
    public function buscarCliente(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasPermission('recibos', 'crear')) {
            return response()->json(['error' => 'No tienes permisos para crear recibos'], 403);
        }

        $request->validate([
            'query' => 'required|string|min:2'
        ]);

        $buscar = trim((string) $request->input('query'));

        $clientes = Cliente::where(function ($q) use ($buscar) {
            $q->where('nombres', 'LIKE', "%{$buscar}%")
              ->orWhere('apellidos', 'LIKE', "%{$buscar}%")
              ->orWhere('dpi', 'LIKE', "%{$buscar}%")
              ->orWhere('nit', 'LIKE', "%{$buscar}%")
              ->orWhere('telefono', 'LIKE', "%{$buscar}%");
        })
        ->where('estado', 'activo')
        ->limit(10)
        ->get(['id', 'nombres', 'apellidos', 'dpi', 'nit', 'telefono'])
        ->map(fn ($c) => [
            'id' => $c->id,
            'codigo' => (string) $c->id,
            'nombre' => $c->nombres,
            'apellidos' => $c->apellidos,
            'cui' => $c->dpi,
            'nit' => $c->nit,
            'telefono' => $c->telefono,
        ]);

        return response()->json(['clientes' => $clientes]);
    }

    /**
     * Generar PDF del recibo
     */
    public function generarPDF($id)
    {
        $user = Auth::user();
        $recibo = Recibo::with(['cliente', 'usuario', 'sucursal', 'caja'])
            ->findOrFail($id);

        if (!$user->hasPermission('recibos', 'imprimir')) {
            return response()->json(['error' => 'No tienes permisos para imprimir recibos'], 403);
        }

        // Verificar permisos
        if (!in_array($user->rol, ['superadmin', 'administrador']) &&
            $recibo->sucursal_id != $user->sucursal_id) {
            return response()->json(['error' => 'No tienes permisos para ver este recibo'], 403);
        }

        $variante = request()->query('variante');
        $formatId = request()->query('format_id') ? (int) request()->query('format_id') : null;

        $docService = app(\App\Documents\DocumentService::class);
        $result = $docService->generate(
            tipoDocumento: 'recibo_pago',
            businessData: ['recibo' => $recibo],
            formatId: $formatId,
            sucursalId: $recibo->sucursal_id,
            varianteOverride: $variante
        );

        return response($result->content, 200, [
            'Content-Type' => $result->mimeType,
            'Content-Disposition' => 'inline; filename="' . $result->filename . '"',
        ]);
    }

    /**
     * Reporte de recibos
     */
    public function reporte(Request $request)
    {
        $user = Auth::user();

        if (!$user->hasPermission('recibos', 'ver')) {
            return response()->json(['error' => 'No tienes permisos para ver reportes de recibos'], 403);
        }

        $request->validate([
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'required|date|after_or_equal:fecha_inicio',
        ]);

        $query = Recibo::with(['cliente', 'usuario', 'sucursal'])
            ->enRango($request->fecha_inicio, $request->fecha_fin)
            ->emitidos();

        // Filtrar por sucursal si no es admin
        if (!in_array($user->rol, ['superadmin', 'administrador'])) {
            $query->where('sucursal_id', $user->sucursal_id);
        } elseif ($request->sucursal_id) {
            $query->where('sucursal_id', $request->sucursal_id);
        }

        if ($request->tipo) {
            $query->where('tipo', $request->tipo);
        }

        $recibos = $query->orderBy('fecha', 'desc')->orderBy('numero_recibo', 'desc')->get();

        // Estadísticas
        $totales = [
            'total_recibos' => $recibos->count(),
            'total_ingresos' => $recibos->where('tipo', 'ingreso')->sum('monto'),
            'total_egresos' => $recibos->where('tipo', 'egreso')->sum('monto'),
            'balance' => $recibos->where('tipo', 'ingreso')->sum('monto') - $recibos->where('tipo', 'egreso')->sum('monto'),
        ];

        return response()->json([
            'recibos' => $recibos,
            'totales' => $totales,
            'periodo' => [
                'fecha_inicio' => $request->fecha_inicio,
                'fecha_fin' => $request->fecha_fin,
            ]
        ]);
    }

    /**
     * Obtener siguiente número de recibo (preview)
     */
    public function siguienteNumero()
    {
        $user = Auth::user();
        if (!$user->hasPermission('recibos', 'crear')) {
            return response()->json(['error' => 'No tienes permisos para crear recibos'], 403);
        }

        $numero = Recibo::generarNumeroRecibo($user->sucursal_id);

        return response()->json(['numero_recibo' => $numero]);
    }
}
