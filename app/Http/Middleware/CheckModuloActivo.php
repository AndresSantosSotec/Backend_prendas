<?php

namespace App\Http\Middleware;

use App\Models\SistemaModulo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckModuloActivo
{
    public function handle(Request $request, Closure $next, string $moduloKey): Response
    {
        if (!SistemaModulo::estaActivo($moduloKey)) {
            return response()->json([
                'success' => false,
                'code' => 'MODULO_DESACTIVADO',
                'modulo' => $moduloKey,
                'message' => "El módulo '{$moduloKey}' se encuentra desactivado en esta instancia.",
            ], 403);
        }

        return $next($request);
    }
}
