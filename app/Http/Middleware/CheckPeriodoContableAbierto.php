<?php

namespace App\Http\Middleware;

use App\Services\Contabilidad\PeriodoContableService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPeriodoContableAbierto
{
    public function __construct(private readonly PeriodoContableService $periodoService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $fecha = $request->input('fecha')
                ?? $request->input('fecha_documento')
                ?? $request->input('fecha_movimiento')
                ?? $request->input('fecha_apertura')
                ?? $request->input('fecha_venta')
                ?? now()->toDateString();

            $sucursalId = $request->filled('sucursal_id') && $request->input('sucursal_id') !== 'todas'
                ? (int) $request->input('sucursal_id')
                : null;

            if ($this->periodoService->estaCerrado($fecha, $sucursalId)) {
                return response()->json([
                    'success' => false,
                    'code' => 'PERIODO_CONTABLE_CERRADO',
                    'message' => 'El período contable de la fecha indicada está CERRADO. Reabre el mes en Contabilidad → Cierres de Mes para continuar.',
                ], 422);
            }
        }

        return $next($request);
    }
}
