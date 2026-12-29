<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckModulePermission
{
    private const ROLES_GLOBALES = ['superadmin', 'administrador', 'admin'];

    private const MODULOS_CONTADOR = [
        'contabilidad',
        'bancos',
        'proveedores',
        'compras_operativas',
        'activos_fijos',
        'nominas',
        'cumplimiento',
    ];

    public function handle(Request $request, Closure $next, string $modulo, ?string $accion = null): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'No autenticado.'], 401);
        }

        $rol = strtolower((string) ($user->rol ?? $user->role ?? ''));

        if (in_array($rol, self::ROLES_GLOBALES, true)) {
            return $next($request);
        }

        if ($rol === 'contador' && in_array($modulo, self::MODULOS_CONTADOR, true)) {
            return $next($request);
        }

        if ($accion !== null && $accion !== '') {
            $permitido = $user->hasPermission($modulo, $accion);
        } else {
            $esLectura = in_array($request->method(), ['GET', 'HEAD'], true);
            $permitido = $esLectura
                ? $user->permissions()->where('modulo', $modulo)->exists()
                : $user->permissions()->where('modulo', $modulo)->where('accion', '!=', 'ver')->exists();
        }

        if (!$permitido) {
            return response()->json([
                'success' => false,
                'code' => 'PERMISO_DENEGADO',
                'modulo' => $modulo,
                'message' => "No tienes permiso para acceder al módulo '{$modulo}'.",
            ], 403);
        }

        return $next($request);
    }
}
