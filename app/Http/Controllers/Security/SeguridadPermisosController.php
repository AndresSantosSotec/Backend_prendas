<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\Security\PermisoDato;
use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\Security\UsuarioPermisoOverride;
use App\Models\User;
use App\Security\PermissionRegistry;
use App\Services\AuditoriaService;
use App\Services\Security\DataPermissionScope;
use App\Services\Security\PermissionResolverService;
use App\Services\Security\SegregacionFuncionesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SeguridadPermisosController extends Controller
{
    public function __construct(
        private readonly PermissionResolverService $resolver,
        private readonly DataPermissionScope $dataScope,
        private readonly SegregacionFuncionesService $segregacion
    ) {
    }

    /**
     * GET /api/v1/auth/permisos-efectivos
     * Devuelve el mapa determinístico completo de 4 capas para el usuario autenticado.
     */
    public function misPermisosEfectivos(Request $request): JsonResponse
    {
        $user = $request->user();
        $efectivos = $this->resolver->resolverParaUsuario($user);

        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => $user->id,
                'rol' => $user->rol,
                'role' => $efectivos['role'],
                'modulos_activos' => $efectivos['modulos_activos'],
                'permisos' => $efectivos['permisos'],
                'permisos_legacy' => $this->resolver->formatearLegacy($user),
                'alcance_datos' => $efectivos['alcance_datos'],
                'conflictos_segregacion' => $this->segregacion->detectarConflictosUsuario($user),
            ],
        ]);
    }

    /**
     * GET /api/v1/seguridad/catalogo
     */
    public function catalogo(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'catalogo' => array_values(PermissionRegistry::catalogo()),
                'por_modulo' => PermissionRegistry::porModulo(),
                'especiales' => PermissionRegistry::especiales(),
                'roles_sistema' => array_values(PermissionRegistry::rolesSistema()),
                'tipos_datos' => PermissionRegistry::tiposPermisoDatos(),
            ],
        ]);
    }

    // ==================== PESTAÑA 1: ROLES Y PLANTILLAS ====================

    public function listarRoles(): JsonResponse
    {
        $roles = Role::with('permisos')
            ->withCount('users')
            ->orderByDesc('es_sistema')
            ->orderBy('nombre')
            ->get();

        $data = $roles->map(function (Role $role) {
            $permisosMap = [];
            $clavesActivas = [];
            foreach ($role->permisos as $rp) {
                $permisosMap[$rp->permiso_key] = (int) $rp->nivel;
                if ((int) $rp->nivel > 0) {
                    $clavesActivas[] = $rp->permiso_key;
                }
            }

            return [
                'id' => $role->id,
                'slug' => $role->slug,
                'nombre' => $role->nombre,
                'descripcion' => $role->descripcion,
                'es_sistema' => (bool) $role->es_sistema,
                'activo' => (bool) $role->activo,
                'users_count' => (int) $role->users_count,
                'permisos' => $permisosMap,
                'conflictos_segregacion' => $this->segregacion->detectarConflictosEnClaves($clavesActivas),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function crearRol(Request $request): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validate([
            'nombre' => 'required|string|max:100',
            'slug' => 'nullable|string|max:60',
            'descripcion' => 'nullable|string|max:255',
            'plantilla_slug' => 'nullable|string|max:60',
        ]);

        $slug = Str::slug($validated['slug'] ?? $validated['nombre'], '_');
        if ($slug === '' || Role::where('slug', $slug)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'El slug del rol está vacío o ya existe.',
            ], 422);
        }

        $role = DB::transaction(function () use ($validated, $slug, $actor) {
            $role = Role::create([
                'slug' => $slug,
                'nombre' => trim($validated['nombre']),
                'descripcion' => $validated['descripcion'] ?? null,
                'es_sistema' => false,
                'activo' => true,
            ]);

            if (!empty($validated['plantilla_slug'])) {
                $base = Role::where('slug', PermissionRegistry::normalizarRolSlug($validated['plantilla_slug']))->first();
                if ($base) {
                    foreach ($base->permisos as $rp) {
                        // Bloqueo anti-escalamiento: solo clonar permisos que el actor posee
                        if ($actor->rol !== 'superadmin' && !$this->resolver->can($actor, $rp->permiso_key, null, (int) $rp->nivel)) {
                            continue;
                        }
                        RolPermiso::create([
                            'role_id' => $role->id,
                            'permiso_key' => $rp->permiso_key,
                            'nivel' => (int) $rp->nivel,
                        ]);
                    }
                }
            }

            AuditoriaService::log(
                modulo: 'seguridad',
                accion: 'crear_rol',
                tabla: 'roles',
                registroId: (string) $role->id,
                datosNuevos: $role->load('permisos')->toArray(),
                descripcion: "Rol personalizado '{$role->nombre}' ({$role->slug}) creado"
            );

            return $role;
        });

        return response()->json([
            'success' => true,
            'message' => 'Rol creado correctamente.',
            'data' => $role->load('permisos'),
        ], 201);
    }

    public function actualizarRol(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = Role::with('permisos')->findOrFail($id);

        if ($role->slug === 'superadmin' && $actor->rol !== 'superadmin') {
            return response()->json([
                'success' => false,
                'message' => 'Solo un SuperAdmin puede modificar el rol superadmin.',
            ], 403);
        }

        $validated = $request->validate([
            'nombre' => 'sometimes|string|max:100',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'sometimes|boolean',
            'permisos' => 'sometimes|array',
            'permisos.*.key' => 'required|string|max:120',
            'permisos.*.nivel' => 'required|integer|min:0|max:3',
        ]);

        // Bloqueo anti-escalamiento: actor no-superadmin no puede otorgar permisos/niveles que no posee
        if ($actor->rol !== 'superadmin' && isset($validated['permisos'])) {
            foreach ($validated['permisos'] as $item) {
                $nivel = (int) $item['nivel'];
                if ($nivel > 0 && !$this->resolver->can($actor, $item['key'], null, $nivel)) {
                    return response()->json([
                        'success' => false,
                        'message' => "No puedes asignar el permiso '{$item['key']}' (nivel {$nivel}) porque supera tus propios privilegios.",
                    ], 403);
                }
            }
        }

        $antes = $role->toArray();

        try {
            DB::transaction(function () use ($role, $validated) {
                $role->fill(array_intersect_key($validated, array_flip(['nombre', 'descripcion', 'activo'])));
                $role->save();

                if (isset($validated['permisos'])) {
                    foreach ($validated['permisos'] as $item) {
                        $this->resolver->setRolPermiso($role->id, $item['key'], (int) $item['nivel']);
                    }
                }
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $this->resolver->invalidarRol($role->id);
        $role->refresh()->load('permisos');

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'actualizar_rol',
            tabla: 'roles',
            registroId: (string) $role->id,
            datosAnteriores: $antes,
            datosNuevos: $role->toArray(),
            descripcion: "Rol '{$role->nombre}' actualizado"
        );

        return response()->json([
            'success' => true,
            'message' => 'Rol actualizado correctamente.',
            'data' => [
                'role' => $role,
                'conflictos_segregacion' => $this->segregacion->detectarConflictosRol($role),
            ],
        ]);
    }

    public function restaurarPlantillaRol(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = Role::with('permisos')->findOrFail($id);

        if (!$role->es_sistema) {
            return response()->json([
                'success' => false,
                'message' => 'Solo los roles del sistema tienen plantilla recomendada.',
            ], 422);
        }

        if ($role->slug === 'superadmin' && $actor->rol !== 'superadmin') {
            return response()->json([
                'success' => false,
                'message' => 'Solo un SuperAdmin puede restaurar el rol superadmin.',
            ], 403);
        }

        $antes = $role->permisos->pluck('nivel', 'permiso_key')->all();

        DB::transaction(function () use ($role) {
            RolPermiso::where('role_id', $role->id)->delete();

            foreach (PermissionRegistry::catalogo() as $key => $def) {
                $defaultRoles = $def['default_roles'] ?? [];
                $nivel = null;

                if (isset($defaultRoles[$role->slug])) {
                    $nivel = (int) $defaultRoles[$role->slug];
                } elseif ($role->slug === 'superadmin' && !($def['es_opt_in'] ?? false)) {
                    $nivel = (int) max($def['niveles_validos'] ?? [1]);
                }

                if ($nivel !== null && $nivel > 0) {
                    RolPermiso::create([
                        'role_id' => $role->id,
                        'permiso_key' => $key,
                        'nivel' => $nivel,
                    ]);
                }
            }
        });

        $this->resolver->invalidarRol($role->id);
        $despues = RolPermiso::where('role_id', $role->id)->pluck('nivel', 'permiso_key')->all();

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'restaurar_plantilla_rol',
            tabla: 'roles',
            registroId: (string) $role->id,
            datosAnteriores: $antes,
            datosNuevos: $despues,
            descripcion: "Plantilla recomendada restaurada para rol '{$role->slug}'"
        );

        return response()->json([
            'success' => true,
            'message' => "Plantilla recomendada restaurada para '{$role->nombre}'.",
            'data' => [
                'permisos' => $despues,
                'conflictos_segregacion' => $this->segregacion->detectarConflictosRol($role),
            ],
        ]);
    }

    public function eliminarRol(int $id): JsonResponse
    {
        $role = Role::withCount('users')->findOrFail($id);

        if ($role->es_sistema) {
            return response()->json([
                'success' => false,
                'message' => 'No se pueden eliminar los roles del sistema.',
            ], 422);
        }

        if ($role->users_count > 0) {
            return response()->json([
                'success' => false,
                'message' => "No se puede eliminar: hay {$role->users_count} usuario(s) asignados a este rol.",
            ], 422);
        }

        $antes = $role->toArray();
        $role->delete();
        $this->resolver->invalidarTodos(false);

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'eliminar_rol',
            tabla: 'roles',
            registroId: (string) $id,
            datosAnteriores: $antes,
            descripcion: "Rol personalizado '{$antes['nombre']}' eliminado"
        );

        return response()->json(['success' => true, 'message' => 'Rol eliminado.']);
    }

    // ==================== PESTAÑAS 2 Y 3: USUARIOS, OVERRIDES Y NIVELES ====================

    public function listarUsuariosSeguridad(Request $request): JsonResponse
    {
        $actor = $request->user();
        $esGlobal = in_array($actor->rol, ['superadmin', 'administrador'], true);

        $usuarios = User::with(['roleRecord:id,slug,nombre', 'sucursal:id,codigo,nombre'])
            ->withCount(['permissionOverrides', 'dataPermissions'])
            ->when(!$esGlobal, fn ($q) => $q->where('sucursal_id', $actor->sucursal_id ?? -1))
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'rol' => $u->rol,
                'role_id' => $u->role_id,
                'role_nombre' => $u->roleRecord?->nombre ?? ucfirst((string) $u->rol),
                'sucursal_id' => $u->sucursal_id,
                'sucursal_nombre' => $u->sucursal?->nombre,
                'activo' => (bool) $u->activo,
                'overrides_count' => (int) $u->permission_overrides_count,
                'datos_count' => (int) $u->data_permissions_count,
            ]);

        return response()->json(['success' => true, 'data' => $usuarios]);
    }

    public function permisosEfectivosUsuario(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::findOrFail($id);

        if (!$this->puedeGestionarUsuario($actor, $user)) {
            return response()->json(['success' => false, 'message' => 'No tienes alcance para ver este usuario.'], 403);
        }

        $efectivos = $this->resolver->resolverParaUsuario($user);
        $overrides = UsuarioPermisoOverride::where('user_id', $user->id)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'usuario' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'rol' => $user->rol,
                    'role_id' => $user->role_id,
                ],
                'role' => $efectivos['role'],
                'modulos_activos' => $efectivos['modulos_activos'],
                'permisos' => $efectivos['permisos'],
                'overrides' => $overrides,
                'alcance_datos' => $efectivos['alcance_datos'],
                'conflictos_segregacion' => $this->segregacion->detectarConflictosUsuario($user),
            ],
        ]);
    }

    public function asignarRolUsuario(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::findOrFail($id);

        if (!$this->puedeGestionarUsuario($actor, $user)) {
            return response()->json(['success' => false, 'message' => 'No tienes alcance para modificar este usuario.'], 403);
        }

        if ((int) $actor->id === (int) $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'No puedes cambiar tu propio rol (bloqueo anti-escalamiento).',
            ], 403);
        }

        $validated = $request->validate([
            'role_id' => 'required|integer|exists:roles,id',
        ]);

        $nuevoRol = Role::findOrFail((int) $validated['role_id']);

        if ($nuevoRol->slug === 'superadmin' && $actor->rol !== 'superadmin') {
            return response()->json([
                'success' => false,
                'message' => 'Solo un SuperAdmin puede asignar el rol superadmin.',
            ], 403);
        }

        if ($user->rol === 'superadmin' && $nuevoRol->slug !== 'superadmin') {
            $otrosSuper = User::where('rol', 'superadmin')->where('activo', true)->where('id', '!=', $user->id)->count();
            if ($otrosSuper === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede degradar al último SuperAdmin activo del sistema.',
                ], 422);
            }
        }

        if ($user->rol === 'administrador' && !in_array($nuevoRol->slug, ['administrador', 'superadmin'], true)) {
            $otrosAdmin = User::whereIn('rol', ['administrador', 'superadmin'])->where('activo', true)->where('id', '!=', $user->id)->count();
            if ($otrosAdmin === 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede degradar al último Administrador activo del sistema.',
                ], 422);
            }
        }

        $antes = ['rol' => $user->rol, 'role_id' => $user->role_id];
        $user->rol = $nuevoRol->slug;
        $user->role_id = $nuevoRol->id;
        $user->save();

        $this->resolver->invalidarUsuario($user->id);

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'cambiar_rol',
            tabla: 'users',
            registroId: (string) $user->id,
            datosAnteriores: $antes,
            datosNuevos: ['rol' => $user->rol, 'role_id' => $user->role_id],
            descripcion: "Rol de {$user->username} cambiado a '{$nuevoRol->slug}'"
        );

        return response()->json([
            'success' => true,
            'message' => "Rol actualizado a '{$nuevoRol->nombre}'.",
            'data' => $this->resolver->resolverParaUsuario($user),
        ]);
    }

    public function guardarOverridesUsuario(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::findOrFail($id);

        if (!$this->puedeGestionarUsuario($actor, $user)) {
            return response()->json(['success' => false, 'message' => 'No tienes alcance para modificar este usuario.'], 403);
        }

        if ($user->rol === 'superadmin' && $actor->rol !== 'superadmin') {
            return response()->json([
                'success' => false,
                'message' => 'Solo un SuperAdmin puede modificar permisos de otro SuperAdmin.',
            ], 403);
        }

        $validated = $request->validate([
            'overrides' => 'required|array|min:1',
            'overrides.*.key' => 'required|string|max:120',
            'overrides.*.modo' => 'required|in:ALLOW,DENY,RESET',
            'overrides.*.nivel' => 'nullable|integer|min:1|max:3',
            'overrides.*.motivo' => 'nullable|string|max:255',
        ]);

        // Bloqueo anti-escalamiento
        foreach ($validated['overrides'] as $item) {
            if ($item['modo'] === 'ALLOW') {
                $nivel = (int) ($item['nivel'] ?? 1);
                if ((int) $actor->id === (int) $user->id && !$this->resolver->can($actor, $item['key'], null, $nivel)) {
                    return response()->json([
                        'success' => false,
                        'message' => "No puedes auto-concederte el permiso '{$item['key']}'.",
                    ], 403);
                }
                if ($actor->rol !== 'superadmin' && !$this->resolver->can($actor, $item['key'], null, $nivel)) {
                    return response()->json([
                        'success' => false,
                        'message' => "No puedes conceder '{$item['key']}' porque supera tus propios privilegios.",
                    ], 403);
                }
            }
        }

        $antes = UsuarioPermisoOverride::where('user_id', $user->id)->get()->toArray();

        try {
            DB::transaction(function () use ($validated, $user, $actor) {
                foreach ($validated['overrides'] as $item) {
                    if ($item['modo'] === 'RESET') {
                        $this->resolver->eliminarUsuarioOverride($user->id, $item['key']);
                    } else {
                        $this->resolver->setUsuarioOverride(
                            $user->id,
                            $item['key'],
                            $item['modo'],
                            $item['nivel'] ?? null,
                            $item['motivo'] ?? null,
                            $actor->id
                        );
                    }
                }
            });
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $despues = UsuarioPermisoOverride::where('user_id', $user->id)->get()->toArray();

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'actualizar_overrides',
            tabla: 'usuario_permisos_override',
            registroId: (string) $user->id,
            datosAnteriores: $antes,
            datosNuevos: $despues,
            descripcion: "Overrides de permisos actualizados para {$user->username}"
        );

        return response()->json([
            'success' => true,
            'message' => 'Excepciones de permisos guardadas correctamente.',
            'data' => [
                'overrides' => $despues,
                'permisos' => $this->resolver->resolverParaUsuario($user)['permisos'],
                'conflictos_segregacion' => $this->segregacion->detectarConflictosUsuario($user),
            ],
        ]);
    }

    // ==================== PESTAÑA 4: ACCESO A DATOS (CAPA 4) ====================

    public function recursosDatos(): JsonResponse
    {
        $categorias = Schema::hasTable('categorias_productos')
            ? DB::table('categorias_productos')->select('id', 'nombre')->orderBy('nombre')->get()
            : collect();

        $planes = Schema::hasTable('planes_interes_categoria')
            ? DB::table('planes_interes_categoria')->select('id', 'nombre')->orderBy('nombre')->get()
            : (Schema::hasTable('planes_interes') ? DB::table('planes_interes')->select('id', 'nombre')->orderBy('nombre')->get() : collect());

        $sucursales = Schema::hasTable('sucursales')
            ? DB::table('sucursales')->select('id', 'codigo', 'nombre')->orderBy('nombre')->get()
            : collect();

        $cuentasBancarias = Schema::hasTable('ctb_bancos')
            ? DB::table('ctb_bancos')->select('id', 'nombre_banco', 'numero_cuenta')->orderBy('nombre_banco')->get()
            : collect();

        $asesores = User::query()
            ->where('activo', true)
            ->select('id', 'name', 'username', 'rol', 'sucursal_id')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                PermisoDato::TIPO_CATEGORIA_PRENDA => $categorias->map(fn ($r) => ['id' => (string) $r->id, 'label' => $r->nombre]),
                PermisoDato::TIPO_PLAN_INTERES => $planes->map(fn ($r) => ['id' => (string) $r->id, 'label' => $r->nombre]),
                PermisoDato::TIPO_SUCURSAL => $sucursales->map(fn ($r) => ['id' => (string) $r->id, 'label' => "{$r->codigo} - {$r->nombre}"]),
                PermisoDato::TIPO_CUENTA_BANCARIA => $cuentasBancarias->map(fn ($r) => ['id' => (string) $r->id, 'label' => trim("{$r->nombre_banco} · {$r->numero_cuenta}")]),
                PermisoDato::TIPO_ASESOR_VALUADOR => $asesores->map(fn ($u) => ['id' => (string) $u->id, 'label' => "{$u->name} ({$u->rol})"]),
            ],
        ]);
    }

    public function obtenerDatosUsuario(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::findOrFail($id);

        if (!$this->puedeGestionarUsuario($actor, $user)) {
            return response()->json(['success' => false, 'message' => 'No tienes alcance para ver este usuario.'], 403);
        }

        $rows = PermisoDato::where('user_id', $user->id)->get()->groupBy('tipo_permiso');
        $mapa = [];
        foreach (PermisoDato::TIPOS_VALIDOS as $tipo) {
            $mapa[$tipo] = ($rows->get($tipo) ?? collect())->pluck('recurso_id')->map(fn ($v) => (string) $v)->values()->all();
        }

        return response()->json([
            'success' => true,
            'data' => $mapa,
        ]);
    }

    public function guardarDatosUsuario(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = User::findOrFail($id);

        if (!$this->puedeGestionarUsuario($actor, $user)) {
            return response()->json(['success' => false, 'message' => 'No tienes alcance para modificar este usuario.'], 403);
        }

        $validated = $request->validate([
            'tipo_permiso' => 'required|string|in:' . implode(',', PermisoDato::TIPOS_VALIDOS),
            'recurso_ids' => 'present|array',
        ]);

        $antes = PermisoDato::where('user_id', $user->id)
            ->where('tipo_permiso', $validated['tipo_permiso'])
            ->pluck('recurso_id')
            ->all();

        try {
            $despues = $this->dataScope->sincronizarDatosUsuario(
                $user->id,
                $validated['tipo_permiso'],
                $validated['recurso_ids'],
                $actor->id
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        AuditoriaService::log(
            modulo: 'seguridad',
            accion: 'actualizar_permisos_datos',
            tabla: 'permisos_datos',
            registroId: (string) $user->id,
            datosAnteriores: ['tipo_permiso' => $validated['tipo_permiso'], 'recurso_ids' => $antes],
            datosNuevos: ['tipo_permiso' => $validated['tipo_permiso'], 'recurso_ids' => $despues],
            descripcion: "Acceso a datos ({$validated['tipo_permiso']}) actualizado para {$user->username}"
        );

        return response()->json([
            'success' => true,
            'message' => 'Permisos de acceso a datos guardados correctamente.',
            'data' => [
                'tipo_permiso' => $validated['tipo_permiso'],
                'recurso_ids' => $despues,
            ],
        ]);
    }

    private function puedeGestionarUsuario(User $actor, User $objetivo): bool
    {
        if ($objetivo->rol === 'superadmin' && $actor->rol !== 'superadmin') {
            return false;
        }

        if (in_array($actor->rol, ['superadmin', 'administrador'], true)) {
            return true;
        }

        return $actor->sucursal_id !== null && (int) $actor->sucursal_id === (int) $objetivo->sucursal_id;
    }
}
