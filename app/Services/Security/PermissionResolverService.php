<?php

namespace App\Services\Security;

use App\Models\Security\PermisoDato;
use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\Security\UsuarioPermisoOverride;
use App\Models\SistemaModulo;
use App\Models\User;
use App\Security\PermissionRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Motor determinístico único de las 4 capas de permisos:
 * Acceso Efectivo = ModuloActivo(sistema_modulos)
 *                 ∩ (Permisos del Rol ± Overrides del Usuario [DENY vence])
 *                 ∩ DataPermissionScope (Capa 4, opt-in)
 */
class PermissionResolverService
{
    public const VERSION_CACHE_KEY = 'perm:instancia:version';
    private const CACHE_TTL_SECONDS = 300;

    /**
     * Versión global de caché para invalidar sin depender de Cache::tags().
     */
    public function cacheVersion(): int
    {
        return (int) Cache::get(self::VERSION_CACHE_KEY, 1);
    }

    public function userCacheKey(int $userId): string
    {
        return "perm:instancia:v{$this->cacheVersion()}:user:{$userId}";
    }

    public function invalidarUsuario(int $userId): void
    {
        Cache::forget($this->userCacheKey($userId));
    }

    public function invalidarRol(int $roleId): void
    {
        if (!Schema::hasTable('roles') || !Schema::hasTable('users')) {
            $this->invalidarTodos();
            return;
        }

        $role = Role::find($roleId);
        $userIds = User::query()
            ->where('role_id', $roleId)
            ->when($role !== null, fn ($q) => $q->orWhere('rol', $role->slug))
            ->pluck('id');

        foreach ($userIds as $uid) {
            $this->invalidarUsuario((int) $uid);
        }
    }

    public function invalidarTodos(bool $limpiarModulos = true): void
    {
        $next = $this->cacheVersion() + 1;
        Cache::forever(self::VERSION_CACHE_KEY, $next);

        if ($limpiarModulos) {
            Cache::forget(SistemaModulo::CACHE_KEY);
        }
    }

    /**
     * Indica si las nuevas tablas de permisos existen en la conexión actual.
     */
    public function tablasDisponibles(): bool
    {
        return Schema::hasTable('roles')
            && Schema::hasTable('rol_permisos')
            && Schema::hasTable('usuario_permisos_override')
            && Schema::hasTable('permisos_datos');
    }

    /**
     * Resuelve y cachea la estructura completa de permisos efectivos del usuario.
     */
    public function resolverParaUsuario(User $user): array
    {
        $cacheKey = $this->userCacheKey((int) $user->id);

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($user) {
            return $this->construirMapaEfectivo($user);
        });
    }

    private function construirMapaEfectivo(User $user): array
    {
        $catalogo = PermissionRegistry::catalogo();
        $modulosActivos = SistemaModulo::mapaActivos();
        $slugNormalizado = PermissionRegistry::normalizarRolSlug($user->rol);

        $role = null;
        $rolPermisos = [];
        $overrides = [];
        $alcanceDatos = [];

        if ($this->tablasDisponibles()) {
            if (!empty($user->role_id)) {
                $role = Role::find($user->role_id);
            }
            if (!$role) {
                $role = Role::where('slug', $slugNormalizado)->first();
            }

            if ($role) {
                $rolPermisos = RolPermiso::query()
                    ->where('role_id', $role->id)
                    ->pluck('nivel', 'permiso_key')
                    ->map(fn ($v) => (int) $v)
                    ->all();
            }

            $overrideRows = UsuarioPermisoOverride::query()
                ->where('user_id', $user->id)
                ->get(['permiso_key', 'modo', 'nivel']);

            foreach ($overrideRows as $row) {
                $overrides[PermissionRegistry::normalizarClave($row->permiso_key)] = [
                    'modo' => strtoupper((string) $row->modo),
                    'nivel' => $row->nivel !== null ? (int) $row->nivel : null,
                ];
            }

            $datoRows = PermisoDato::query()
                ->where('user_id', $user->id)
                ->get(['tipo_permiso', 'recurso_id']);

            foreach ($datoRows as $d) {
                $alcanceDatos[$d->tipo_permiso][] = (string) $d->recurso_id;
            }
        }

        // Fallback legacy de user_permissions (compatible con RefreshDatabase y transición)
        $legacyMap = $this->cargarLegacyUserPermissions($user);
        $usarFallbackRolVacio = empty($rolPermisos);
        $esSuperAdmin = $slugNormalizado === 'superadmin';
        $esAdmin = in_array($slugNormalizado, ['superadmin', 'administrador'], true);

        $permisosEfectivos = [];

        foreach ($catalogo as $key => $def) {
            $moduloKey = (string) $def['modulo_key'];
            $moduloActivo = SistemaModulo::estaActivo($moduloKey);

            // Capa 1: si el módulo está desactivado o vencido, bloquea SIEMPRE
            if (!$moduloActivo) {
                $permisosEfectivos[$key] = [
                    'allowed' => false,
                    'level' => 0,
                    'source' => 'modulo_desactivado',
                    'modulo_key' => $moduloKey,
                ];
                continue;
            }

            // Capa 2 + 3: evaluar primero rol / fallback legacy
            $allowed = false;
            $level = 0;
            $source = 'none';
            $esOptIn = (bool) ($def['es_opt_in'] ?? false);

            if (!$usarFallbackRolVacio) {
                if (isset($rolPermisos[$key]) && $rolPermisos[$key] > 0) {
                    $allowed = true;
                    $level = $rolPermisos[$key];
                    $source = 'role';
                } elseif ($esOptIn && isset($legacyMap[$key])) {
                    $allowed = true;
                    $level = $legacyMap[$key];
                    $source = 'legacy';
                }
            } else {
                // Sin filas en rol_permisos (entorno sin permisos:sync): respetar comportamiento legacy exacto
                if ($esAdmin && !$esOptIn && ($esSuperAdmin || $moduloKey !== 'auditoria')) {
                    $allowed = true;
                    $level = (int) max($def['niveles_validos'] ?? [1]);
                    $source = 'role';
                } elseif (isset($legacyMap[$key])) {
                    $allowed = true;
                    $level = $legacyMap[$key];
                    $source = 'legacy';
                }
            }

            // Overrides puntuales del usuario (DENY vence siempre)
            if (isset($overrides[$key])) {
                $ovr = $overrides[$key];
                if ($ovr['modo'] === UsuarioPermisoOverride::MODO_DENY) {
                    $allowed = false;
                    $level = 0;
                    $source = 'override_deny';
                } elseif ($ovr['modo'] === UsuarioPermisoOverride::MODO_ALLOW) {
                    $allowed = true;
                    $defaultNivel = (int) max($def['niveles_validos'] ?? [1]);
                    $level = ($ovr['nivel'] !== null && $ovr['nivel'] > 0) ? $ovr['nivel'] : ($defaultNivel > 0 ? 1 : 1);
                    if (!in_array($level, $def['niveles_validos'] ?? [1], true)) {
                        $level = (int) ($def['niveles_validos'][0] ?? 1);
                    }
                    $source = 'override_allow';
                }
            }

            $permisosEfectivos[$key] = [
                'allowed' => $allowed,
                'level' => $allowed ? $level : 0,
                'source' => $source,
                'modulo_key' => $moduloKey,
            ];
        }

        // Asegurar que ningún módulo protegido quede fuera de modulos_activos
        foreach (SistemaModulo::MODULOS_PROTEGIDOS as $modProt) {
            $modulosActivos[$modProt] = true;
        }

        return [
            'role' => [
                'id' => $role?->id,
                'slug' => $role?->slug ?? $slugNormalizado,
                'nombre' => $role?->nombre ?? (PermissionRegistry::rolesSistema()[$slugNormalizado]['nombre'] ?? ucfirst($slugNormalizado)),
            ],
            'modulos_activos' => $modulosActivos,
            'permisos' => $permisosEfectivos,
            'alcance_datos' => $alcanceDatos,
        ];
    }

    /**
     * Carga y normaliza los permisos legacy en user_permissions.
     *
     * @return array<string, int>
     */
    private function cargarLegacyUserPermissions(User $user): array
    {
        if (!Schema::hasTable('user_permissions') || !Schema::hasTable('permissions')) {
            return [];
        }

        $rows = DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('user_permissions.user_id', $user->id)
            ->get(['permissions.modulo', 'permissions.accion']);

        $map = [];
        foreach ($rows as $row) {
            $rawKey = strtolower("{$row->modulo}.{$row->accion}");
            $canonical = PermissionRegistry::normalizarClave($rawKey);
            $nivel = PermissionRegistry::ALIAS_LEVELS[$rawKey] ?? 1;
            $map[$canonical] = max($map[$canonical] ?? 0, $nivel);
        }

        return $map;
    }

    public function can(User $user, string $moduloOrKey, ?string $accion = null, int $minLevel = 1): bool
    {
        $key = PermissionRegistry::normalizarClave($moduloOrKey, $accion);
        $efectivos = $this->resolverParaUsuario($user);

        $entry = $efectivos['permisos'][$key] ?? null;
        if ($entry !== null) {
            return (bool) $entry['allowed'] && (int) $entry['level'] >= $minLevel;
        }

        // Clave no registrada aún en PermissionRegistry: verificar fallback legacy
        $legacy = $this->cargarLegacyUserPermissions($user);
        if (isset($legacy[$key]) && $legacy[$key] >= $minLevel) {
            $modulo = explode('.', $key)[0] ?? '';
            return SistemaModulo::estaActivo($modulo);
        }

        return false;
    }

    public function level(User $user, string $moduloOrKey, ?string $accion = null): int
    {
        $key = PermissionRegistry::normalizarClave($moduloOrKey, $accion);
        $efectivos = $this->resolverParaUsuario($user);
        $entry = $efectivos['permisos'][$key] ?? null;

        if ($entry !== null) {
            return $entry['allowed'] ? (int) $entry['level'] : 0;
        }

        return 0;
    }

    public function hasModuleAccess(User $user, string $modulo): bool
    {
        if (!SistemaModulo::estaActivo($modulo)) {
            return false;
        }

        $efectivos = $this->resolverParaUsuario($user);
        foreach ($efectivos['permisos'] as $entry) {
            if ($entry['modulo_key'] === $modulo && $entry['allowed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asigna un único nivel activo por (role_id, permiso_key) — Single-Level Enforcement.
     * Nivel 0 revoca el permiso del rol.
     */
    public function setRolPermiso(int $roleId, string $key, int $nivel): ?RolPermiso
    {
        $canonical = PermissionRegistry::normalizarClave($key);
        $def = PermissionRegistry::obtener($canonical);
        if (!$def) {
            throw new InvalidArgumentException("La clave de permiso '{$key}' no existe en PermissionRegistry.");
        }

        if ($nivel === 0) {
            RolPermiso::where('role_id', $roleId)->where('permiso_key', $canonical)->delete();
            $this->invalidarRol($roleId);
            return null;
        }

        if (!in_array($nivel, $def['niveles_validos'], true)) {
            $validos = implode(', ', $def['niveles_validos']);
            throw new InvalidArgumentException("Nivel {$nivel} inválido para '{$canonical}'. Válidos: [{$validos}].");
        }

        $registro = RolPermiso::updateOrCreate(
            ['role_id' => $roleId, 'permiso_key' => $canonical],
            ['nivel' => $nivel]
        );

        $this->invalidarRol($roleId);
        return $registro;
    }

    /**
     * Establece un override ALLOW/DENY puntual por usuario (Single-Level Enforcement).
     */
    public function setUsuarioOverride(
        int $userId,
        string $key,
        string $modo,
        ?int $nivel = null,
        ?string $motivo = null,
        ?int $autorizadoPor = null
    ): UsuarioPermisoOverride {
        $canonical = PermissionRegistry::normalizarClave($key);
        $def = PermissionRegistry::obtener($canonical);
        if (!$def) {
            throw new InvalidArgumentException("La clave de permiso '{$key}' no existe en PermissionRegistry.");
        }

        $modoUpper = strtoupper(trim($modo));
        if (!in_array($modoUpper, [UsuarioPermisoOverride::MODO_ALLOW, UsuarioPermisoOverride::MODO_DENY], true)) {
            throw new InvalidArgumentException("Modo inválido '{$modo}'. Use ALLOW o DENY.");
        }

        $nivelFinal = null;
        if ($modoUpper === UsuarioPermisoOverride::MODO_ALLOW) {
            $nivelFinal = $nivel ?? (int) ($def['niveles_validos'][0] ?? 1);
            if (!in_array($nivelFinal, $def['niveles_validos'], true)) {
                $validos = implode(', ', $def['niveles_validos']);
                throw new InvalidArgumentException("Nivel {$nivelFinal} inválido para '{$canonical}'. Válidos: [{$validos}].");
            }
        }

        $ovr = UsuarioPermisoOverride::updateOrCreate(
            ['user_id' => $userId, 'permiso_key' => $canonical],
            [
                'modo' => $modoUpper,
                'nivel' => $nivelFinal,
                'motivo' => $motivo !== null ? mb_substr(trim($motivo), 0, 255) : null,
                'autorizado_por' => $autorizadoPor,
            ]
        );

        $this->invalidarUsuario($userId);
        return $ovr;
    }

    public function eliminarUsuarioOverride(int $userId, string $key): void
    {
        $canonical = PermissionRegistry::normalizarClave($key);
        UsuarioPermisoOverride::where('user_id', $userId)
            ->where('permiso_key', $canonical)
            ->delete();

        $this->invalidarUsuario($userId);
    }

    /**
     * Formatea permisos efectivos al formato legacy [{ modulo, acciones[] }] para compatibilidad.
     */
    public function formatearLegacy(User $user): array
    {
        $efectivos = $this->resolverParaUsuario($user);
        $porModulo = [];

        foreach ($efectivos['permisos'] as $key => $entry) {
            if (!$entry['allowed']) {
                continue;
            }
            $modulo = $entry['modulo_key'];
            $accion = str_starts_with($key, $modulo . '.')
                ? substr($key, strlen($modulo) + 1)
                : $key;

            $porModulo[$modulo][] = $accion;

            // Exponer aliases legacy con niveles para bancos (compatibilidad UI actual)
            if ($key === 'bancos.asignar_usuarios') {
                if ($entry['level'] >= 1) {
                    $porModulo['bancos'][] = 'asignar_usuarios_agencia';
                }
                if ($entry['level'] >= 2) {
                    $porModulo['bancos'][] = 'asignar_usuarios_general';
                }
            }
            if ($key === 'bancos.asignar_transferencias') {
                if ($entry['level'] >= 1) {
                    $porModulo['bancos'][] = 'asignar_transferencias_agencia';
                }
                if ($entry['level'] >= 2) {
                    $porModulo['bancos'][] = 'asignar_transferencias_general';
                }
            }
            if ($key === 'bancos.cheques.reimprimir') {
                $porModulo['bancos'][] = 'reimprimir_cheque';
            }
            if ($key === 'bancos.cheques.anular') {
                $porModulo['bancos'][] = 'anular_cheque';
            }
            if ($key === 'creditos.modificar_interes') {
                $porModulo['creditos'][] = 'editar_tasa_interes';
            }
            if ($key === 'activos.ejecutar_depreciacion') {
                $porModulo['activos_fijos'][] = 'depreciar';
            }
            if ($key === 'activos.baja_activo') {
                $porModulo['activos_fijos'][] = 'baja';
            }
        }

        $resultado = [];
        foreach ($porModulo as $modulo => $acciones) {
            $resultado[] = [
                'modulo' => $modulo,
                'acciones' => array_values(array_unique($acciones)),
            ];
        }

        return $resultado;
    }
}
