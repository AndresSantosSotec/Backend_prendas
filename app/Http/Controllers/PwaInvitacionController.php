<?php

namespace App\Http\Controllers;

use App\Models\ConfiguracionSistema;
use App\Models\PwaInvitacion;
use App\Services\AuditoriaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PwaInvitacionController extends Controller
{
    public function politica(): JsonResponse
    {
        $soloApp = Schema::hasTable('configuraciones_sistema')
            ? (bool) ConfiguracionSistema::obtener('pwa_solo_app_instalada', false)
            : false;

        return response()->json([
            'success' => true,
            'data' => [
                'solo_app_instalada' => $soloApp,
                'nombre_app' => 'DigiPrenda',
            ],
        ]);
    }

    public function validar(string $token): JsonResponse
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            return response()->json([
                'success' => false,
                'valida' => false,
                'message' => 'El portal de instalación aún no está disponible.',
            ], 503);
        }

        $tokenHash = hash('sha256', trim($token));
        $invitacion = PwaInvitacion::where('token_hash', $tokenHash)->first();

        if (!$invitacion) {
            return response()->json([
                'success' => false,
                'valida' => false,
                'message' => 'El enlace de instalación no es válido.',
            ], 404);
        }

        $motivo = $invitacion->motivoInvalidez();
        if ($motivo !== null) {
            return response()->json([
                'success' => false,
                'valida' => false,
                'message' => $motivo,
            ], 410);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'valida' => true,
                'etiqueta' => $invitacion->etiqueta,
                'expira_en' => $invitacion->expira_en?->toISOString(),
                'usos_restantes' => $invitacion->usosRestantes(),
            ],
        ]);
    }

    public function consumir(string $token): JsonResponse
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            return response()->json([
                'success' => false,
                'message' => 'El portal de instalación aún no está disponible.',
            ], 503);
        }

        $tokenHash = hash('sha256', trim($token));

        return DB::transaction(function () use ($tokenHash): JsonResponse {
            $invitacion = PwaInvitacion::where('token_hash', $tokenHash)->lockForUpdate()->first();

            if (!$invitacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'El enlace de instalación no es válido.',
                ], 404);
            }

            $motivo = $invitacion->motivoInvalidez();
            if ($motivo !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $motivo,
                ], 410);
            }

            $invitacion->usos_actuales = (int) $invitacion->usos_actuales + 1;
            $invitacion->ultimo_uso_en = now();
            $invitacion->save();

            return response()->json([
                'success' => true,
                'message' => 'Instalación registrada correctamente.',
                'data' => [
                    'usos_restantes' => $invitacion->usosRestantes(),
                ],
            ]);
        });
    }

    public function index(): JsonResponse
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            return response()->json([
                'success' => true,
                'data' => [
                    'solo_app_instalada' => false,
                    'invitaciones' => [],
                ],
            ]);
        }

        $soloApp = Schema::hasTable('configuraciones_sistema')
            ? (bool) ConfiguracionSistema::obtener('pwa_solo_app_instalada', false)
            : false;

        $items = PwaInvitacion::with(['sucursal:id,nombre', 'creador:id,name'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(static fn (PwaInvitacion $inv): array => [
                'id' => $inv->id,
                'token_preview' => $inv->token_preview,
                'etiqueta' => $inv->etiqueta,
                'sucursal' => $inv->sucursal?->nombre,
                'creado_por' => $inv->creador?->name,
                'max_usos' => (int) $inv->max_usos,
                'usos_actuales' => (int) $inv->usos_actuales,
                'usos_restantes' => $inv->usosRestantes(),
                'estado' => $inv->estadoCalculado(),
                'expira_en' => $inv->expira_en?->toISOString(),
                'revocado_en' => $inv->revocado_en?->toISOString(),
                'ultimo_uso_en' => $inv->ultimo_uso_en?->toISOString(),
                'created_at' => $inv->created_at?->toISOString(),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'solo_app_instalada' => $soloApp,
                'invitaciones' => $items,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            return response()->json([
                'success' => false,
                'message' => 'Ejecute php artisan migrate para habilitar enlaces PWA.',
            ], 503);
        }

        $validator = Validator::make($request->all(), [
            'etiqueta' => 'nullable|string|max:120',
            'max_usos' => 'required|integer|min:1|max:500',
            'horas_vigencia' => 'nullable|integer|min:1|max:720',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $tokenPlano = Str::random(40);
        $horas = $request->filled('horas_vigencia') ? (int) $request->input('horas_vigencia') : 24;

        $invitacion = PwaInvitacion::create([
            'token_hash' => hash('sha256', $tokenPlano),
            'token_preview' => substr($tokenPlano, 0, 6) . '...' . substr($tokenPlano, -4),
            'etiqueta' => $request->filled('etiqueta') ? trim((string) $request->input('etiqueta')) : null,
            'sucursal_id' => $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null,
            'creado_por' => Auth::id(),
            'max_usos' => (int) $request->input('max_usos', 1),
            'usos_actuales' => 0,
            'expira_en' => now()->addHours($horas),
        ]);

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'crear_invitacion_pwa',
            tabla: 'pwa_invitaciones',
            registroId: (string) $invitacion->id,
            datosNuevos: [
                'token_preview' => $invitacion->token_preview,
                'etiqueta' => $invitacion->etiqueta,
                'max_usos' => $invitacion->max_usos,
                'expira_en' => $invitacion->expira_en?->toISOString(),
            ],
            descripcion: 'Generación de enlace protegido de instalación PWA',
        );

        return response()->json([
            'success' => true,
            'message' => 'Enlace de instalación generado. Cópialo ahora, no volverá a mostrarse completo.',
            'data' => [
                'id' => $invitacion->id,
                'token' => $tokenPlano,
                'token_preview' => $invitacion->token_preview,
                'ruta_relativa' => "/?instalar=1&token={$tokenPlano}",
                'expira_en' => $invitacion->expira_en?->toISOString(),
                'max_usos' => $invitacion->max_usos,
                'etiqueta' => $invitacion->etiqueta,
            ],
        ], 201);
    }

    public function revocar(int $id): JsonResponse
    {
        if (!Schema::hasTable('pwa_invitaciones')) {
            return response()->json(['success' => false, 'message' => 'Tabla no disponible.'], 503);
        }

        $invitacion = PwaInvitacion::findOrFail($id);
        if ($invitacion->revocado_en === null) {
            $invitacion->revocado_en = now();
            $invitacion->save();

            AuditoriaService::log(
                modulo: 'seguridad',
                accion: 'revocar_invitacion_pwa',
                tabla: 'pwa_invitaciones',
                registroId: (string) $invitacion->id,
                descripcion: "Revocación de enlace PWA {$invitacion->token_preview}",
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Enlace revocado correctamente.',
        ]);
    }

    public function actualizarPolitica(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'solo_app_instalada' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $valor = (bool) $request->input('solo_app_instalada');
        ConfiguracionSistema::establecer('pwa_solo_app_instalada', $valor, 'boolean');

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'actualizar_politica_pwa',
            tabla: 'configuraciones_sistema',
            registroId: 'pwa_solo_app_instalada',
            datosNuevos: ['pwa_solo_app_instalada' => $valor],
            descripcion: 'Actualización de política Solo App instalada (PWA / Electron)',
        );

        return response()->json([
            'success' => true,
            'message' => $valor
                ? 'Acceso web restringido: los usuarios deberán abrir DigiPrenda desde la App instalada.'
                : 'Acceso web normal habilitado nuevamente.',
            'data' => [
                'solo_app_instalada' => $valor,
            ],
        ]);
    }
}
