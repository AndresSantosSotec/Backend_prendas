<?php

namespace App\Http\Controllers;

use App\Models\ConfiguracionSistema;
use App\Models\Security\Role;
use App\Models\User;
use App\Security\PermissionRegistry;
use App\Services\AuditoriaService;
use App\Services\Security\ControlAccesoSistemaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ControlSistemaController extends Controller
{
    public function __construct(
        private readonly ControlAccesoSistemaService $control,
    ) {
    }

    /**
     * Endpoint público ligero (solo devuelve estado de suspensión/vencimiento, cero datos sensibles).
     */
    public function estadoPublico(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->control->estadoSuspension(),
        ]);
    }

    /**
     * Vista consolidada exclusiva para SuperAdmin: suspensión + usuarios temporales.
     */
    public function index(): JsonResponse
    {
        $temporales = [];
        if (Schema::hasColumn('users', 'es_temporal')) {
            $temporales = User::where('es_temporal', true)
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(static function (User $u): array {
                    $expirado = $u->estaExpirado();
                    $estado = $expirado ? 'expirado' : ($u->activo ? 'activo' : 'inactivo');
                    $minutosRestantes = null;
                    if (!$expirado && $u->expira_en !== null) {
                        $minutosRestantes = max(0, (int) now()->diffInMinutes($u->expira_en, false));
                    }

                    return [
                        'id' => $u->id,
                        'name' => $u->name,
                        'username' => $u->username,
                        'email' => $u->email,
                        'rol' => $u->rol,
                        'sucursal_id' => $u->sucursal_id,
                        'activo' => (bool) $u->activo,
                        'estado' => $estado,
                        'expira_en' => $u->expira_en?->toISOString(),
                        'expirado_en' => $u->expirado_en?->toISOString(),
                        'minutos_restantes' => $minutosRestantes,
                        'auto_eliminar_al_expirar' => (bool) $u->auto_eliminar_al_expirar,
                        'motivo_temporal' => $u->motivo_temporal,
                        'created_at' => $u->created_at?->toISOString(),
                    ];
                })
                ->values()
                ->all();
        }

        $rolesDisponibles = [];
        if (Schema::hasTable('roles')) {
            $query = Role::where('slug', '!=', 'superadmin');
            if (Schema::hasColumn('roles', 'activo')) {
                $query->where('activo', true);
            }
            $rolesDisponibles = $query
                ->orderBy('nombre')
                ->get(['slug', 'nombre'])
                ->map(static fn (Role $r): array => [
                    'slug' => $r->slug,
                    'nombre' => $r->nombre,
                ])
                ->values()
                ->all();
        }

        if ($rolesDisponibles === []) {
            foreach (PermissionRegistry::rolesSistema() as $slug => $def) {
                if ($slug === 'superadmin') {
                    continue;
                }
                $rolesDisponibles[] = [
                    'slug' => $slug,
                    'nombre' => $def['nombre'],
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'suspension' => $this->control->estadoSuspension(),
                'usuarios_temporales' => $temporales,
                'roles_disponibles' => $rolesDisponibles,
            ],
        ]);
    }

    /**
     * Actualiza la suspensión manual y/o fecha de vencimiento automático por falta de pago.
     */
    public function actualizarSuspension(Request $request): JsonResponse
    {
        $input = $request->all();
        if (isset($input['vence_el']) && trim((string) $input['vence_el']) === '') {
            $input['vence_el'] = null;
        }

        $validator = Validator::make($input, [
            'suspendido' => 'required|boolean',
            'vence_el' => 'nullable|date_format:Y-m-d',
            'motivo' => 'nullable|string|max:300',
            'contacto' => 'nullable|string|max:80',
            'revocar_sesiones' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $suspendido = (bool) ($input['suspendido'] ?? false);
        $venceEl = trim((string) ($input['vence_el'] ?? ''));
        $motivo = trim((string) ($input['motivo'] ?? ControlAccesoSistemaService::DEFAULT_MOTIVO));
        $contacto = trim((string) ($input['contacto'] ?? ''));

        ConfiguracionSistema::establecer('sistema_suspendido', $suspendido, 'boolean');
        ConfiguracionSistema::establecer('sistema_vence_el', $venceEl, 'string');
        ConfiguracionSistema::establecer('sistema_suspension_motivo', $motivo !== '' ? $motivo : ControlAccesoSistemaService::DEFAULT_MOTIVO, 'string');
        ConfiguracionSistema::establecer('sistema_suspension_contacto', $contacto, 'string');

        $revocados = 0;
        if ($suspendido && (bool) $request->input('revocar_sesiones', true)) {
            $usersNoAdmin = User::where('rol', '!=', 'superadmin')->get();
            foreach ($usersNoAdmin as $u) {
                $revocados += $u->tokens()->delete();
            }
        }

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: $suspendido ? 'suspender_sistema' : 'actualizar_vigencia_sistema',
            tabla: 'configuraciones_sistema',
            registroId: 'sistema_suspendido',
            datosNuevos: [
                'sistema_suspendido' => $suspendido,
                'sistema_vence_el' => $venceEl ?: null,
                'tokens_revocados' => $revocados,
            ],
            descripcion: $suspendido
                ? 'Suspensión manual del sistema activada por SuperAdmin'
                : 'Actualización de vigencia/reactivación del sistema por SuperAdmin',
        );

        return response()->json([
            'success' => true,
            'message' => $suspendido
                ? "Sistema suspendido inmediatamente ({$revocados} sesiones revocadas)."
                : 'Estado y vigencia del sistema actualizados.',
            'data' => $this->control->estadoSuspension(),
        ]);
    }

    /**
     * Crea un usuario temporal/demo con expiración automática.
     */
    public function crearUsuarioTemporal(Request $request): JsonResponse
    {
        if (!Schema::hasColumn('users', 'es_temporal')) {
            return response()->json([
                'success' => false,
                'message' => 'Ejecute php artisan migrate para habilitar usuarios temporales.',
            ], 503);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'username' => 'nullable|string|max:60|unique:users,username',
            'email' => 'nullable|email|max:120|unique:users,email',
            'password' => 'nullable|string|min:6|max:60',
            'rol' => 'required|string|max:50|not_in:superadmin',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'horas_vigencia' => 'nullable|integer|min:1|max:720',
            'expira_en' => 'nullable|date|after:now',
            'auto_eliminar_al_expirar' => 'boolean',
            'motivo_temporal' => 'nullable|string|max:180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $username = $request->filled('username')
            ? Str::slug((string) $request->input('username'), '_')
            : 'demo_' . strtolower(Str::random(6));

        while (User::where('username', $username)->exists()) {
            $username = 'demo_' . strtolower(Str::random(6));
        }

        $email = $request->filled('email')
            ? (string) $request->input('email')
            : "{$username}@demo.digiprenda.local";

        $passwordPlano = $request->filled('password')
            ? (string) $request->input('password')
            : Str::random(10);

        $expiraEn = $request->filled('expira_en')
            ? Carbon::parse((string) $request->input('expira_en'))
            : now()->addHours((int) ($request->input('horas_vigencia') ?: 24));

        $rolSlug = PermissionRegistry::normalizarRolSlug((string) $request->input('rol'));
        if ($rolSlug === 'superadmin') {
            return response()->json([
                'success' => false,
                'message' => 'No se permite crear usuarios temporales con rol superadmin.',
                'errors' => ['rol' => ['Rol no permitido para usuarios temporales.']],
            ], 422);
        }
        $roleModel = Schema::hasTable('roles') ? Role::where('slug', $rolSlug)->first() : null;

        $user = User::create([
            'name' => trim((string) $request->input('name')),
            'username' => $username,
            'email' => $email,
            'password' => Hash::make($passwordPlano),
            'rol' => $rolSlug,
            'role_id' => $roleModel?->id,
            'sucursal_id' => $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null,
            'activo' => true,
            'es_temporal' => true,
            'expira_en' => $expiraEn,
            'auto_eliminar_al_expirar' => (bool) $request->input('auto_eliminar_al_expirar', true),
            'motivo_temporal' => $request->filled('motivo_temporal') ? trim((string) $request->input('motivo_temporal')) : 'Acceso de prueba temporal',
        ]);

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'crear_usuario_temporal',
            tabla: 'users',
            registroId: (string) $user->id,
            datosNuevos: [
                'username' => $user->username,
                'rol' => $user->rol,
                'expira_en' => $user->expira_en?->toISOString(),
                'motivo_temporal' => $user->motivo_temporal,
            ],
            descripcion: "Creación de usuario temporal/demo '{$user->username}'",
        );

        return response()->json([
            'success' => true,
            'message' => 'Usuario temporal creado. Copia sus credenciales ahora.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'password' => $passwordPlano,
                'rol' => $user->rol,
                'expira_en' => $user->expira_en?->toISOString(),
                'motivo_temporal' => $user->motivo_temporal,
            ],
        ], 201);
    }

    /**
     * Extiende la vigencia de un usuario temporal y reactiva su acceso.
     */
    public function extenderUsuarioTemporal(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'horas' => 'nullable|integer|min:1|max:720',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Horas inválidas.'], 422);
        }

        $user = User::where('es_temporal', true)->findOrFail($id);
        $horas = (int) ($request->input('horas') ?: 24);
        $base = ($user->expira_en !== null && $user->expira_en->isFuture()) ? $user->expira_en : now();
        $nuevaFecha = $base->copy()->addHours($horas);

        $user->expira_en = $nuevaFecha;
        $user->expirado_en = null;
        $user->activo = true;
        $user->save();

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'extender_usuario_temporal',
            tabla: 'users',
            registroId: (string) $user->id,
            datosNuevos: ['expira_en' => $nuevaFecha->toISOString(), 'horas' => $horas],
            descripcion: "Extensión de +{$horas}h al usuario temporal '{$user->username}'",
        );

        return response()->json([
            'success' => true,
            'message' => "Vigencia extendida +{$horas}h correctamente.",
            'data' => ['expira_en' => $nuevaFecha->toISOString()],
        ]);
    }

    /**
     * Desactiva inmediatamente un usuario temporal y revoca sus tokens activos.
     */
    public function desactivarUsuarioTemporal(int $id): JsonResponse
    {
        $user = User::where('es_temporal', true)->findOrFail($id);
        $user->tokens()->delete();
        $user->activo = false;
        $user->expirado_en = now();
        $user->expira_en = now();
        $user->save();

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'desactivar_usuario_temporal',
            tabla: 'users',
            registroId: (string) $user->id,
            descripcion: "Desactivación manual inmediata del usuario temporal '{$user->username}'",
        );

        return response()->json([
            'success' => true,
            'message' => 'Usuario temporal desactivado y sesiones cerradas.',
        ]);
    }
}
