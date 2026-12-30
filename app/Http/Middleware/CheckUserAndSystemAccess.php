<?php

namespace App\Http\Middleware;

use App\Services\Security\ControlAccesoSistemaService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware global de control de acceso temporal y suspensión por falta de pago.
 * Nunca bloquea al rol `superadmin`.
 */
class CheckUserAndSystemAccess
{
    public function __construct(
        private readonly ControlAccesoSistemaService $control,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        // SuperAdmin siempre conserva acceso total para administrar/reactivar
        if (($user->rol ?? null) === 'superadmin') {
            return $next($request);
        }

        if ($this->control->procesarExpiracionUsuario($user)) {
            return response()->json([
                'success' => false,
                'code' => 'USER_EXPIRED',
                'message' => 'Tu acceso temporal de prueba ha expirado. Contacta al administrador.',
            ], 403);
        }

        $suspension = $this->control->estadoSuspension();
        if ($suspension['suspendido']) {
            return response()->json([
                'success' => false,
                'code' => 'SYSTEM_SUSPENDED',
                'message' => $suspension['motivo'],
                'contacto' => $suspension['contacto'],
                'vence_el' => $suspension['vence_el'],
            ], 402);
        }

        return $next($request);
    }
}
