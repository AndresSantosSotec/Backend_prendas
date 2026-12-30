<?php

namespace App\Console\Commands;

use App\Models\Security\PermisoCatalogo;
use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\Security\UsuarioPermisoOverride;
use App\Models\User;
use App\Security\PermissionRegistry;
use App\Services\Security\PermissionResolverService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PermisosSyncCommand extends Command
{
    protected $signature = 'permisos:sync
                            {--backfill : Migrar roles y permisos legacy de user_permissions a roles/overrides}
                            {--force-roles : Restaurar las plantillas base en los roles del sistema}';

    protected $description = 'Sincroniza de forma idempotente PermissionRegistry hacia permisos_catalogo, roles y rol_permisos';

    public function handle(PermissionResolverService $resolver): int
    {
        if (!$resolver->tablasDisponibles() || !Schema::hasTable('permisos_catalogo')) {
            $this->error('Las tablas de permisos integrales aún no existen. Ejecuta primero: php artisan migrate');
            return self::FAILURE;
        }

        $catalogo = PermissionRegistry::catalogo();
        $rolesDef = PermissionRegistry::rolesSistema();
        $forceRoles = (bool) $this->option('force-roles');
        $doBackfill = (bool) $this->option('backfill');

        $clavesExistentes = PermisoCatalogo::query()->pluck('key')->all();
        $clavesExistentesSet = array_flip($clavesExistentes);
        $clavesNuevas = [];

        DB::transaction(function () use ($catalogo, $rolesDef, $clavesExistentesSet, &$clavesNuevas, $forceRoles) {
            $ahora = now();

            // 1. Upsert del catálogo canónico
            foreach ($catalogo as $key => $def) {
                if (!isset($clavesExistentesSet[$key])) {
                    $clavesNuevas[] = $key;
                }

                PermisoCatalogo::updateOrCreate(
                    ['key' => $key],
                    [
                        'modulo_key' => $def['modulo_key'],
                        'grupo' => $def['grupo'] ?? null,
                        'tipo' => $def['tipo'],
                        'label' => $def['label'],
                        'descripcion' => $def['descripcion'] ?? null,
                        'niveles_validos' => $def['niveles_validos'],
                        'descripciones_niveles' => $def['descripciones_niveles'] ?? [],
                        'default_roles' => $def['default_roles'] ?? [],
                        'conflictos_segregacion' => $def['conflictos_segregacion'] ?? [],
                        'es_opt_in' => (bool) ($def['es_opt_in'] ?? false),
                        'sincronizado_en' => $ahora,
                        'orden' => (int) ($def['orden'] ?? 0),
                    ]
                );
            }

            // 2. Crear / actualizar los roles del sistema
            $rolesModel = [];
            foreach ($rolesDef as $slug => $rDef) {
                $existing = Role::where('slug', $slug)->first();
                $recienCreado = $existing === null;

                $role = Role::updateOrCreate(
                    ['slug' => $slug],
                    [
                        'nombre' => $rDef['nombre'],
                        'descripcion' => $rDef['descripcion'],
                        'es_sistema' => true,
                        'activo' => true,
                    ]
                );
                $rolesModel[$slug] = ['model' => $role, 'isNew' => $recienCreado];
            }

            // 3. Asignar automáticamente claves nuevas (o todas si el rol es nuevo o --force-roles)
            foreach ($rolesModel as $slug => $info) {
                /** @var Role $role */
                $role = $info['model'];
                $sincronizarTodo = $info['isNew'] || $forceRoles;

                if ($forceRoles) {
                    RolPermiso::where('role_id', $role->id)->delete();
                }

                $keysAAplicar = $sincronizarTodo ? array_keys($catalogo) : $clavesNuevas;
                foreach ($keysAAplicar as $key) {
                    $def = $catalogo[$key] ?? null;
                    if (!$def) {
                        continue;
                    }

                    $defaultRoles = $def['default_roles'] ?? [];
                    $nivel = null;

                    if (isset($defaultRoles[$slug])) {
                        $nivel = (int) $defaultRoles[$slug];
                    } elseif ($slug === 'superadmin' && !($def['es_opt_in'] ?? false)) {
                        $nivel = (int) max($def['niveles_validos'] ?? [1]);
                    }

                    if ($nivel === null || $nivel <= 0) {
                        continue;
                    }

                    // No sobrescribir permisos ya existentes salvo con --force-roles
                    if (!$forceRoles) {
                        $yaExiste = RolPermiso::where('role_id', $role->id)
                            ->where('permiso_key', $key)
                            ->exists();
                        if ($yaExiste) {
                            continue;
                        }
                    }

                    RolPermiso::updateOrCreate(
                        ['role_id' => $role->id, 'permiso_key' => $key],
                        ['nivel' => $nivel]
                    );
                }
            }
        });

        $usuariosBackfill = 0;
        $overridesCreados = 0;

        if ($doBackfill) {
            [$usuariosBackfill, $overridesCreados] = $this->ejecutarBackfill($catalogo);
        }

        $resolver->invalidarTodos();

        $this->info('✅ Sincronización de permisos completada.');
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Claves en catálogo (total)', count($catalogo)],
                ['Claves nuevas sincronizadas', count($clavesNuevas)],
                ['Roles del sistema', count($rolesDef)],
                ['Usuarios actualizados (backfill role_id)', $usuariosBackfill],
                ['Overrides creados (backfill)', $overridesCreados],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * Backfill NO destructivo: asigna role_id y migra diferencias legacy a usuario_permisos_override.
     *
     * @return array{0:int,1:int}
     */
    private function ejecutarBackfill(array $catalogo): array
    {
        $rolesPorSlug = Role::query()->get()->keyBy('slug');
        $usuarios = User::query()->get();
        $actualizados = 0;
        $overrides = 0;

        $tieneLegacy = Schema::hasTable('user_permissions') && Schema::hasTable('permissions');

        foreach ($usuarios as $user) {
            $slug = PermissionRegistry::normalizarRolSlug($user->rol);
            $role = $rolesPorSlug->get($slug);

            if (!$role) {
                $this->warn("Usuario #{$user->id} ({$user->email}) tiene rol desconocido '{$user->rol}'.");
                continue;
            }

            if ((int) $user->role_id !== (int) $role->id) {
                $user->role_id = $role->id;
                $user->save();
                $actualizados++;
            }

            if (!$tieneLegacy) {
                continue;
            }

            $legacyRows = DB::table('user_permissions')
                ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
                ->where('user_permissions.user_id', $user->id)
                ->get(['permissions.modulo', 'permissions.accion']);

            if ($legacyRows->isEmpty()) {
                continue;
            }

            $legacyMap = [];
            foreach ($legacyRows as $row) {
                $rawKey = strtolower("{$row->modulo}.{$row->accion}");
                $canonical = PermissionRegistry::normalizarClave($rawKey);
                if (!isset($catalogo[$canonical])) {
                    continue;
                }
                $nivel = PermissionRegistry::ALIAS_LEVELS[$rawKey] ?? 1;
                $legacyMap[$canonical] = max($legacyMap[$canonical] ?? 0, $nivel);
            }

            $rolMap = RolPermiso::query()
                ->where('role_id', $role->id)
                ->pluck('nivel', 'permiso_key')
                ->map(fn ($v) => (int) $v)
                ->all();

            // 1. Permisos extra o opt-in presentes en user_permissions -> override ALLOW
            foreach ($legacyMap as $key => $nivel) {
                $nivelRol = $rolMap[$key] ?? 0;
                if ($nivelRol >= $nivel) {
                    continue;
                }

                $existeOvr = UsuarioPermisoOverride::where('user_id', $user->id)
                    ->where('permiso_key', $key)
                    ->exists();
                if ($existeOvr) {
                    continue;
                }

                $validos = $catalogo[$key]['niveles_validos'] ?? [1];
                $nivelFinal = in_array($nivel, $validos, true) ? $nivel : (int) ($validos[0] ?? 1);

                UsuarioPermisoOverride::create([
                    'user_id' => $user->id,
                    'permiso_key' => $key,
                    'modo' => UsuarioPermisoOverride::MODO_ALLOW,
                    'nivel' => $nivelFinal,
                    'motivo' => 'Migrado automáticamente desde user_permissions',
                ]);
                $overrides++;
            }

            // 2. Para roles no-admin: si tenían user_permissions explícitos y faltaba algún permiso base del rol, preservar restricción con DENY
            if (!in_array($slug, ['superadmin', 'administrador'], true)) {
                foreach ($rolMap as $key => $nivelRol) {
                    if (isset($legacyMap[$key])) {
                        continue;
                    }
                    // No bloquear claves nuevas de nivel/módulo que no existían en la tabla legacy permissions
                    $existeOvr = UsuarioPermisoOverride::where('user_id', $user->id)
                        ->where('permiso_key', $key)
                        ->exists();
                    if ($existeOvr) {
                        continue;
                    }

                    $modulo = explode('.', $key)[0] ?? '';
                    $accion = str_starts_with($key, $modulo . '.') ? substr($key, strlen($modulo) + 1) : '';
                    $existiaEnLegacy = DB::table('permissions')
                        ->where('modulo', $modulo)
                        ->where('accion', $accion)
                        ->exists();

                    if ($existiaEnLegacy) {
                        UsuarioPermisoOverride::create([
                            'user_id' => $user->id,
                            'permiso_key' => $key,
                            'modo' => UsuarioPermisoOverride::MODO_DENY,
                            'nivel' => null,
                            'motivo' => 'Migrado automáticamente desde user_permissions (ausente en perfil legacy)',
                        ]);
                        $overrides++;
                    }
                }
            }
        }

        return [$actualizados, $overrides];
    }
}
