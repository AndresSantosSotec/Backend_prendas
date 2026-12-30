<?php

namespace App\Console\Commands;

use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\Security\UsuarioPermisoOverride;
use App\Models\User;
use App\Security\PermissionRegistry;
use App\Services\Security\SegregacionFuncionesService;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Verificador integral anti-fallos del sistema de permisos, rutas y segregación de funciones.
 */
class PermisosVerificarCommand extends Command
{
    protected $signature = 'permisos:verificar
                            {--strict-routes : Tratar rutas autenticadas sin middleware permiso/modulo/superadmin como errores}
                            {--strict-segregacion : Tratar conflictos de segregación de funciones (SoD) como errores}
                            {--json : Emitir salida estructurada en JSON}';

    protected $description = 'Verifica rutas API, claves huérfanas, niveles inválidos, usuarios/roles y segregación de funciones';

    /**
     * Rutas API públicas explícitamente permitidas sin auth:sanctum.
     */
    private const PUBLIC_ROUTE_WHITELIST = [
        'api/health',
        'api/ping',
        'api/version',
        'api/v1/auth/login',
        'api/v1/pwa/politica',
        'api/v1/pwa/invitaciones/{token}/validar',
        'api/v1/pwa/invitaciones/{token}/consumir',
        'api/v1/sistema/estado-publico',
    ];

    /**
     * Rutas API autenticadas de auto-servicio que no requieren permiso:* / modulo:* / superadmin.
     */
    private const AUTH_SELF_WHITELIST = [
        'api/v1/auth/me',
        'api/v1/auth/permisos-efectivos',
        'api/v1/auth/logout',
        'api/v1/auth/logout-all',
        'api/v1/auth/change-password',
        'api/v1/auth/refresh-token',
        'api/v1/auth/cambiar-sucursal',
        'api/v1/modulos-activos',
        'api/v1/sucursales/activas',
    ];

    /**
     * Prefijos utilitarios autenticados disponibles para cualquier usuario de la instancia.
     */
    private const AUTH_SELF_PREFIXES = [
        'api/v1/notificaciones',
        'api/v1/contabilidad/notificaciones',
        'api/v1/biometria',
        'api/v1/geonames',
        'api/v1/imagenes',
        'api/v1/chatbot',
        'api/v1/codigos-prereservados',
        'api/v1/denominaciones',
    ];

    /**
     * Roles globales excluidos del reporte de conflictos de segregación de funciones.
     */
    private const ROLES_GLOBALES_SOD = ['superadmin', 'administrador'];

    public function handle(SegregacionFuncionesService $sodService): int
    {
        $strictRoutes = (bool) $this->option('strict-routes');
        $strictSod = (bool) $this->option('strict-segregacion');
        $asJson = (bool) $this->option('json');

        $catalogo = PermissionRegistry::catalogo();
        $modulosValidos = [];
        foreach ($catalogo as $def) {
            $modulosValidos[$def['modulo_key']] = true;
        }

        $errores = [];
        $advertencias = [];
        $resumen = [
            'rutas_api_total' => 0,
            'rutas_publicas' => 0,
            'rutas_sin_auth' => 0,
            'rutas_sin_permiso' => 0,
            'claves_huerfanas_rutas' => 0,
            'claves_huerfanas_bd' => 0,
            'claves_huerfanas_codigo' => 0,
            'niveles_invalidos' => 0,
            'usuarios_sin_rol' => 0,
            'roles_sistema_vacios' => 0,
            'conflictos_sod' => 0,
        ];

        // 1. Verificación de rutas API y extracción de claves en middlewares permiso:*
        $this->verificarRutasApi($catalogo, $modulosValidos, $strictRoutes, $errores, $advertencias, $resumen);

        // 2. Claves huérfanas en BD (rol_permisos y usuario_permisos_override) y 3. Niveles inválidos
        $this->verificarTablasPermisos($catalogo, $errores, $resumen);

        // 2b. Escaneo estático de controladores y servicios
        $this->verificarReferenciasCodigo($catalogo, $errores, $resumen);

        // 4. Usuarios activos sin rol válido y roles de sistema activos sin permisos
        $this->verificarUsuariosYRoles($errores, $resumen);

        // 5. Conflictos de segregación de funciones (SoD) en roles activos no globales
        $this->verificarSegregacionFunciones($sodService, $strictSod, $errores, $advertencias, $resumen);

        $exitCode = count($errores) > 0 ? self::FAILURE : self::SUCCESS;

        if ($asJson) {
            $this->line(json_encode([
                'ok' => $exitCode === self::SUCCESS,
                'resumen' => $resumen,
                'errores_count' => count($errores),
                'advertencias_count' => count($advertencias),
                'errores' => $errores,
                'advertencias' => $advertencias,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $exitCode;
        }

        $this->info('🔍 Verificación integral del sistema de permisos (DigiPrenda)');
        $this->table(
            ['Verificación', 'Conteo'],
            [
                ['Rutas API analizadas', $resumen['rutas_api_total']],
                ['Rutas públicas (whitelist)', $resumen['rutas_publicas']],
                ['Rutas API sin auth:sanctum', $resumen['rutas_sin_auth']],
                ['Rutas autenticadas sin permiso/modulo/superadmin', $resumen['rutas_sin_permiso']],
                ['Claves huérfanas en rutas (permiso:*)', $resumen['claves_huerfanas_rutas']],
                ['Claves huérfanas en BD (rol/override)', $resumen['claves_huerfanas_bd']],
                ['Claves huérfanas en código (Controllers/Services)', $resumen['claves_huerfanas_codigo']],
                ['Niveles inválidos en BD', $resumen['niveles_invalidos']],
                ['Usuarios activos sin rol válido', $resumen['usuarios_sin_rol']],
                ['Roles de sistema sin permisos', $resumen['roles_sistema_vacios']],
                ['Conflictos de segregación (SoD)', $resumen['conflictos_sod']],
            ]
        );

        if (count($advertencias) > 0) {
            $this->warn('⚠ Advertencias (' . count($advertencias) . '):');
            $this->mostrarMuestra($advertencias, 'warn');
        }

        if (count($errores) > 0) {
            $this->error('❌ Errores (' . count($errores) . '):');
            $this->mostrarMuestra($errores, 'error');
            return self::FAILURE;
        }

        $this->info('✅ Verificación completada con 0 errores.');
        return self::SUCCESS;
    }

    private function esRutaAutoServicio(string $uri): bool
    {
        if (in_array($uri, self::AUTH_SELF_WHITELIST, true)) {
            return true;
        }

        foreach (self::AUTH_SELF_PREFIXES as $prefix) {
            if ($uri === $prefix || str_starts_with($uri, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $catalogo
     * @param array<string, bool> $modulosValidos
     * @param array<int, array<string, string>> $errores
     * @param array<int, array<string, string>> $advertencias
     * @param array<string, int> $resumen
     */
    private function verificarRutasApi(
        array $catalogo,
        array $modulosValidos,
        bool $strictRoutes,
        array &$errores,
        array &$advertencias,
        array &$resumen
    ): void {
        /** @var \Illuminate\Routing\Router $router */
        $router = app('router');
        $rutas = $router->getRoutes()->getRoutes();

        foreach ($rutas as $route) {
            /** @var Route $route */
            $uri = ltrim($route->uri(), '/');
            if (!str_starts_with($uri, 'api/')) {
                continue;
            }

            $resumen['rutas_api_total']++;
            $methods = implode('|', array_filter($route->methods(), fn (string $m) => $m !== 'HEAD'));
            $middlewares = $route->gatherMiddleware();

            if (in_array($uri, self::PUBLIC_ROUTE_WHITELIST, true)) {
                $resumen['rutas_publicas']++;
                continue;
            }

            $tieneAuth = false;
            $tieneProteccionAcceso = false;

            foreach ($middlewares as $mw) {
                if (!is_string($mw)) {
                    continue;
                }

                if ($mw === 'auth:sanctum' || str_contains($mw, 'Authenticate:sanctum')) {
                    $tieneAuth = true;
                }

                if (
                    str_starts_with($mw, 'permiso:')
                    || str_contains($mw, 'CheckModulePermission:')
                    || str_starts_with($mw, 'modulo:')
                    || str_contains($mw, 'CheckModuloActivo:')
                    || $mw === 'superadmin'
                    || str_contains($mw, 'EnsureSuperAdmin')
                ) {
                    $tieneProteccionAcceso = true;
                }

                $this->validarMiddlewarePermiso($mw, $methods, $uri, $catalogo, $modulosValidos, $errores, $resumen);
            }

            if (!$tieneAuth) {
                $resumen['rutas_sin_auth']++;
                $errores[] = [
                    'tipo' => 'ruta_sin_auth',
                    'ubicacion' => "{$methods} {$uri}",
                    'mensaje' => "Ruta API '{$methods} {$uri}' no está protegida por auth:sanctum ni está en whitelist pública.",
                ];
                continue;
            }

            if (!$tieneProteccionAcceso && !$this->esRutaAutoServicio($uri)) {
                $resumen['rutas_sin_permiso']++;
                $item = [
                    'tipo' => 'ruta_sin_permiso',
                    'ubicacion' => "{$methods} {$uri}",
                    'mensaje' => "Ruta autenticada '{$methods} {$uri}' no declara middleware permiso:*, modulo:* ni superadmin.",
                ];
                if ($strictRoutes) {
                    $errores[] = $item;
                } else {
                    $advertencias[] = $item;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $catalogo
     * @param array<string, bool> $modulosValidos
     * @param array<int, array<string, string>> $errores
     * @param array<string, int> $resumen
     */
    private function validarMiddlewarePermiso(
        string $mw,
        string $methods,
        string $uri,
        array $catalogo,
        array $modulosValidos,
        array &$errores,
        array &$resumen
    ): void {
        $params = null;
        if (str_starts_with($mw, 'permiso:')) {
            $params = substr($mw, strlen('permiso:'));
        } elseif (str_contains($mw, 'CheckModulePermission:')) {
            $pos = strpos($mw, 'CheckModulePermission:');
            $params = substr($mw, $pos + strlen('CheckModulePermission:'));
        }

        if ($params === null || $params === '') {
            return;
        }

        $partes = array_map('trim', explode(',', $params));
        $primero = $partes[0] ?? '';
        $segundo = $partes[1] ?? null;

        if ($primero === '') {
            return;
        }

        // Forma 3: permiso:clave.canonica[,nivel_minimo]
        if (str_contains($primero, '.')) {
            $canonical = PermissionRegistry::normalizarClave($primero);
            if (!isset($catalogo[$canonical])) {
                $resumen['claves_huerfanas_rutas']++;
                $errores[] = [
                    'tipo' => 'clave_huerfana_ruta',
                    'ubicacion' => "{$methods} {$uri}",
                    'mensaje' => "Middleware '{$mw}' referencia una clave inexistente en PermissionRegistry: '{$primero}' (normalizada: '{$canonical}').",
                ];
            }
            return;
        }

        // Forma 2: permiso:modulo,accion
        if ($segundo !== null && $segundo !== '') {
            $canonical = PermissionRegistry::normalizarClave($primero, $segundo);
            if (!isset($catalogo[$canonical])) {
                $resumen['claves_huerfanas_rutas']++;
                $errores[] = [
                    'tipo' => 'clave_huerfana_ruta',
                    'ubicacion' => "{$methods} {$uri}",
                    'mensaje' => "Middleware '{$mw}' referencia un par módulo/acción inexistente en PermissionRegistry: '{$primero}.{$segundo}' (normalizada: '{$canonical}').",
                ];
            }
            return;
        }

        // Forma 1: permiso:modulo
        $modLower = strtolower($primero);
        if (!isset($modulosValidos[$modLower])) {
            $resumen['claves_huerfanas_rutas']++;
            $errores[] = [
                'tipo' => 'clave_huerfana_ruta',
                'ubicacion' => "{$methods} {$uri}",
                'mensaje' => "Middleware '{$mw}' referencia un módulo inexistente en PermissionRegistry: '{$primero}'.",
            ];
        }
    }

    /**
     * @param array<string, mixed> $catalogo
     * @param array<int, array<string, string>> $errores
     * @param array<string, int> $resumen
     */
    private function verificarTablasPermisos(array $catalogo, array &$errores, array &$resumen): void
    {
        if (Schema::hasTable('rol_permisos')) {
            $rows = RolPermiso::query()->get(['id', 'role_id', 'permiso_key', 'nivel']);
            foreach ($rows as $row) {
                $canonical = PermissionRegistry::normalizarClave((string) $row->permiso_key);
                $def = $catalogo[$canonical] ?? null;

                if (!$def) {
                    $resumen['claves_huerfanas_bd']++;
                    $errores[] = [
                        'tipo' => 'clave_huerfana_rol_permisos',
                        'ubicacion' => "rol_permisos#{$row->id} (role_id={$row->role_id})",
                        'mensaje' => "Clave '{$row->permiso_key}' en rol_permisos no existe en PermissionRegistry.",
                    ];
                    continue;
                }

                $validos = $def['niveles_validos'] ?? [1];
                if (!in_array((int) $row->nivel, $validos, true)) {
                    $resumen['niveles_invalidos']++;
                    $errores[] = [
                        'tipo' => 'nivel_invalido_rol_permisos',
                        'ubicacion' => "rol_permisos#{$row->id} (role_id={$row->role_id})",
                        'mensaje' => "Nivel {$row->nivel} inválido para '{$row->permiso_key}'. Niveles válidos: [" . implode(', ', $validos) . '].',
                    ];
                }
            }
        }

        if (Schema::hasTable('usuario_permisos_override')) {
            $rows = UsuarioPermisoOverride::query()->get(['id', 'user_id', 'permiso_key', 'modo', 'nivel']);
            foreach ($rows as $row) {
                $canonical = PermissionRegistry::normalizarClave((string) $row->permiso_key);
                $def = $catalogo[$canonical] ?? null;

                if (!$def) {
                    $resumen['claves_huerfanas_bd']++;
                    $errores[] = [
                        'tipo' => 'clave_huerfana_override',
                        'ubicacion' => "usuario_permisos_override#{$row->id} (user_id={$row->user_id})",
                        'mensaje' => "Clave '{$row->permiso_key}' en usuario_permisos_override no existe en PermissionRegistry.",
                    ];
                    continue;
                }

                if ($row->modo === UsuarioPermisoOverride::MODO_ALLOW && $row->nivel !== null) {
                    $validos = $def['niveles_validos'] ?? [1];
                    if (!in_array((int) $row->nivel, $validos, true)) {
                        $resumen['niveles_invalidos']++;
                        $errores[] = [
                            'tipo' => 'nivel_invalido_override',
                            'ubicacion' => "usuario_permisos_override#{$row->id} (user_id={$row->user_id})",
                            'mensaje' => "Nivel {$row->nivel} inválido en override ALLOW para '{$row->permiso_key}'. Niveles válidos: [" . implode(', ', $validos) . '].',
                        ];
                    }
                }
            }
        }
    }

    /**
     * Escaneo estático de literales en app/Http/Controllers y app/Services.
     *
     * @param array<string, mixed> $catalogo
     * @param array<int, array<string, string>> $errores
     * @param array<string, int> $resumen
     */
    private function verificarReferenciasCodigo(array $catalogo, array &$errores, array &$resumen): void
    {
        $dirs = [
            app_path('Http/Controllers'),
            app_path('Services'),
        ];

        $baseLen = strlen(base_path()) + 1;

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            foreach (File::allFiles($dir) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $content = File::get($file->getPathname());
                $relPath = str_replace('\\', '/', substr($file->getPathname(), $baseLen));

                // ->hasPermission('modulo', 'accion')
                if (preg_match_all("/->\s*hasPermission\s*\(\s*['\"]([^'\"]+)['\"]\s*,\s*['\"]([^'\"]+)['\"]/", $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $m) {
                        $modulo = $m[1][0];
                        $accion = $m[2][0];
                        $linea = substr_count(substr($content, 0, $m[0][1]), "\n") + 1;
                        $canonical = PermissionRegistry::normalizarClave($modulo, $accion);

                        if (!isset($catalogo[$canonical])) {
                            $resumen['claves_huerfanas_codigo']++;
                            $errores[] = [
                                'tipo' => 'clave_huerfana_codigo',
                                'ubicacion' => "{$relPath}:{$linea}",
                                'mensaje' => "hasPermission('{$modulo}', '{$accion}') referencia una clave inexistente en PermissionRegistry (normalizada: '{$canonical}').",
                            ];
                        }
                    }
                }

                // ->canKey('clave') y ->permissionLevel('clave')
                if (preg_match_all("/->\s*(?:canKey|permissionLevel)\s*\(\s*['\"]([^'\"]+)['\"]\s*(?:,\s*['\"]([^'\"]+)['\"])?/", $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                    foreach ($matches as $m) {
                        $metodo = str_contains($m[0][0], 'permissionLevel') ? 'permissionLevel' : 'canKey';
                        $arg1 = $m[1][0];
                        $arg2 = isset($m[2]) && $m[2][0] !== '' ? $m[2][0] : null;
                        $linea = substr_count(substr($content, 0, $m[0][1]), "\n") + 1;
                        $canonical = PermissionRegistry::normalizarClave($arg1, $arg2);

                        if (!isset($catalogo[$canonical])) {
                            $resumen['claves_huerfanas_codigo']++;
                            $firma = $arg2 !== null ? "{$metodo}('{$arg1}', '{$arg2}')" : "{$metodo}('{$arg1}')";
                            $errores[] = [
                                'tipo' => 'clave_huerfana_codigo',
                                'ubicacion' => "{$relPath}:{$linea}",
                                'mensaje' => "{$firma} referencia una clave inexistente en PermissionRegistry (normalizada: '{$canonical}').",
                            ];
                        }
                    }
                }
            }
        }
    }

    /**
     * @param array<int, array<string, string>> $errores
     * @param array<string, int> $resumen
     */
    private function verificarUsuariosYRoles(array &$errores, array &$resumen): void
    {
        if (!Schema::hasTable('roles') || !Role::query()->exists()) {
            return;
        }

        $rolesActivos = Role::query()->where('activo', true)->pluck('id')->all();
        $rolesActivosSet = array_flip($rolesActivos);

        $usuariosActivos = User::query()
            ->where('activo', true)
            ->get(['id', 'email', 'rol', 'role_id']);

        foreach ($usuariosActivos as $user) {
            if ($user->role_id === null || !isset($rolesActivosSet[(int) $user->role_id])) {
                $resumen['usuarios_sin_rol']++;
                $errores[] = [
                    'tipo' => 'usuario_sin_rol',
                    'ubicacion' => "users#{$user->id} ({$user->email})",
                    'mensaje' => "Usuario activo sin role_id válido/activo (rol legacy='{$user->rol}', role_id=" . ($user->role_id ?? 'NULL') . ').',
                ];
            }
        }

        if (Schema::hasTable('rol_permisos')) {
            $rolesSistema = Role::query()
                ->where('es_sistema', true)
                ->where('activo', true)
                ->withCount('permisos')
                ->get(['id', 'slug', 'nombre']);

            foreach ($rolesSistema as $role) {
                if ((int) $role->permisos_count === 0) {
                    $resumen['roles_sistema_vacios']++;
                    $errores[] = [
                        'tipo' => 'rol_sistema_vacio',
                        'ubicacion' => "roles#{$role->id} ({$role->slug})",
                        'mensaje' => "El rol de sistema activo '{$role->nombre}' ({$role->slug}) no tiene permisos asignados en rol_permisos.",
                    ];
                }
            }
        }
    }

    /**
     * @param array<int, array<string, string>> $errores
     * @param array<int, array<string, string>> $advertencias
     * @param array<string, int> $resumen
     */
    private function verificarSegregacionFunciones(
        SegregacionFuncionesService $sodService,
        bool $strictSod,
        array &$errores,
        array &$advertencias,
        array &$resumen
    ): void {
        if (!Schema::hasTable('roles') || !Schema::hasTable('rol_permisos')) {
            return;
        }

        $roles = Role::query()
            ->where('activo', true)
            ->whereNotIn('slug', self::ROLES_GLOBALES_SOD)
            ->get();

        foreach ($roles as $role) {
            $conflictos = $sodService->detectarConflictosRol($role);
            foreach ($conflictos as $c) {
                $resumen['conflictos_sod']++;
                $item = [
                    'tipo' => 'conflicto_sod',
                    'ubicacion' => "rol:{$role->slug}",
                    'mensaje' => "Rol '{$role->nombre}' ({$role->slug}): {$c['mensaje']}",
                ];
                if ($strictSod) {
                    $errores[] = $item;
                } else {
                    $advertencias[] = $item;
                }
            }
        }
    }

    /**
     * @param array<int, array<string, string>> $items
     */
    private function mostrarMuestra(array $items, string $nivel): void
    {
        $max = 25;
        $muestra = array_slice($items, 0, $max);
        foreach ($muestra as $item) {
            $linea = "  - [{$item['tipo']}] {$item['ubicacion']}: {$item['mensaje']}";
            if ($nivel === 'error') {
                $this->error($linea);
            } else {
                $this->warn($linea);
            }
        }

        $restantes = count($items) - $max;
        if ($restantes > 0) {
            $this->line("  ... y {$restantes} elemento(s) más (usa --json para ver el detalle completo).");
        }
    }
}
