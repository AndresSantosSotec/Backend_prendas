<?php

namespace App\Http\Controllers;

use App\Models\SistemaModulo;
use App\Services\AuditoriaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SistemaModuloController extends Controller
{
    public function activos(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => SistemaModulo::mapaActivos(),
        ]);
    }

    public function index(): JsonResponse
    {
        $modulos = SistemaModulo::query()
            ->orderBy('grupo')
            ->orderBy('nombre')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $modulos,
            'mapa' => SistemaModulo::mapaActivos(),
        ]);
    }

    public function actualizar(Request $request, string $moduloKey): JsonResponse
    {
        if (in_array($moduloKey, SistemaModulo::MODULOS_PROTEGIDOS, true)) {
            return response()->json([
                'success' => false,
                'message' => "El módulo '{$moduloKey}' es esencial del sistema y no puede desactivarse.",
            ], 422);
        }

        $data = $request->validate([
            'activo' => 'required|boolean',
            'vence_el' => 'nullable|date',
        ]);

        $modulo = SistemaModulo::where('modulo_key', $moduloKey)->firstOrFail();
        $anterior = $modulo->toArray();

        $modulo->activo = (bool) $data['activo'];
        if (array_key_exists('vence_el', $data)) {
            $modulo->vence_el = $data['vence_el'] ?: null;
        }
        $modulo->actualizado_por = Auth::id();
        $modulo->save();

        SistemaModulo::limpiarCache();

        AuditoriaService::log(
            modulo: 'auditoria',
            accion: 'configurar_modulo',
            tabla: 'sistema_modulos',
            registroId: (string) $modulo->id,
            datosAnteriores: $anterior,
            datosNuevos: $modulo->toArray(),
            descripcion: ($modulo->activo ? 'Módulo activado: ' : 'Módulo desactivado: ') . $modulo->nombre
        );

        return response()->json([
            'success' => true,
            'message' => $modulo->activo
                ? "Módulo '{$modulo->nombre}' activado."
                : "Módulo '{$modulo->nombre}' desactivado y ocultado.",
            'data' => $modulo,
            'mapa' => SistemaModulo::mapaActivos(),
        ]);
    }
}
