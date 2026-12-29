<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware para filtrar automáticamente por sucursal
 * - El superadmin puede cambiar de sucursal y ver todas
 * - Usuarios con sucursal_id = null pueden ver todo (sin restricción)
 * - Usuarios normales solo ven datos de su sucursal asignada
 */
class SucursalScope
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return $next($request);
        }

        $rolesGlobales = ['superadmin', 'administrador', 'admin', 'gerente', 'auditor', 'contador'];
        $rol = strtolower((string) ($user->rol ?? $user->role ?? ''));

        // Roles con visibilidad global pueden cambiar de sucursal o ver todas
        if (in_array($rol, $rolesGlobales, true)) {
            $sucursalActiva = $request->header('X-Sucursal-Activa') ?? $user->sucursal_id;

            if ($sucursalActiva) {
                $this->applySucursalScope($sucursalActiva, $user);
            }
        } else {
            // Política fail-closed: un usuario operativo sin sucursal asignada NO recibe acceso global
            if ($user->sucursal_id) {
                $this->applySucursalScope($user->sucursal_id, $user);
            } else {
                request()->merge(['_sucursal_scope' => -1]);
                $user->_sucursal_activa = -1;
                Log::warning('Usuario operativo sin sucursal_id restringido (fail-closed)', [
                    'user_id' => $user->id,
                    'user_rol' => $user->rol,
                ]);
            }
        }

        return $next($request);
    }

    /**
     * Aplicar scope de sucursal a los modelos
     */
    protected function applySucursalScope($sucursalId, $user): void
    {
        // Inyectar sucursal_id en el request para usarlo en los controladores
        request()->merge(['_sucursal_scope' => $sucursalId]);

        // Guardar en el usuario actual para acceso rápido
        $user->_sucursal_activa = $sucursalId;

        Log::debug('Scope de sucursal aplicado', [
            'user_id' => $user->id,
            'user_rol' => $user->rol,
            'sucursal_id' => $sucursalId
        ]);
    }
}
