<?php

namespace App\Http\Middleware;

use App\Models\Security\Role;
use App\Services\Security\PermissionResolverService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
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

        $resolver = app(PermissionResolverService::class);
        $usarNuevoMotor = $resolver->tablasDisponibles() && Schema::hasTable('roles') && Role::query()->exists();

        if ($usarNuevoMotor) {
            // Forma 3: permiso:clave.canonica[,nivel_minimo]
            if (str_contains($modulo, '.')) {
                $minLevel = ($accion !== null && is_numeric($accion)) ? max(1, (int) $accion) : 1;
                $permitido = $resolver->can($user, $modulo, null, $minLevel);
            } elseif ($accion !== null && $accion !== '') {
                // Forma 2: permiso:modulo,accion
                $permitido = $resolver->can($user, $modulo, $accion, 1);
            } else {
                // Forma 1: permiso:modulo (GET/HEAD = lectura, resto = cualquier acción != ver)
                $esLectura = in_array($request->method(), ['GET', 'HEAD'], true);
                if ($esLectura) {
                    $permitido = $resolver->hasModuleAccess($user, $modulo);
                } else {
                    $efectivos = $resolver->resolverParaUsuario($user);
                    $permitido = false;
                    foreach ($efectivos['permisos'] as $key => $entry) {
                        if ($entry['modulo_key'] !== $modulo || !$entry['allowed']) {
                            continue;
                        }
                        if ($key !== "{$modulo}.ver" && $key !== "{$modulo}.usar") {
                            $permitido = true;
                            break;
                        }
                    }
                }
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

        // Fallback compatible con entornos sin permisos:sync (p. ej. tests RefreshDatabase sin seed)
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
