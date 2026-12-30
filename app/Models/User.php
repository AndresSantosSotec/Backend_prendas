<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\HasApiTokens;
use App\Models\CajaAperturaCierre;
use App\Traits\Auditable;

/**
 * @method bool hasPermission(string $modulo, string $accion)
 * @method bool hasRole(array|string $roles)
 * @method bool hasModuleAccess(string $modulo)
 * @property string $rol
 * @property int|null $sucursal_id
 */
class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens, Auditable;

    protected string $auditoriaModulo = 'usuarios';
    protected array $auditoriaIgnorar = ['password', 'remember_token', 'api_token', 'updated_at'];
    public static bool $auditarDeshabilitado = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'foto_url',
        'password',
        'rol',
        'role_id',
        'activo',
        'sucursal_id', // Added this line
        'failed_login_attempts',
        'last_failed_login_at',
        'locked_until',
        'last_login_ip',
        'last_login_at',
        'password_changed_at',
        'force_password_change',
        'es_temporal',
        'expira_en',
        'auto_eliminar_al_expirar',
        'motivo_temporal',
        'expirado_en',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'failed_login_attempts' => 'integer',
            'last_failed_login_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'force_password_change' => 'boolean',
            'es_temporal' => 'boolean',
            'expira_en' => 'datetime',
            'auto_eliminar_al_expirar' => 'boolean',
            'expirado_en' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            static $tieneCamposTemp = null;
            if ($tieneCamposTemp === null) {
                $tieneCamposTemp = Schema::hasColumn('users', 'es_temporal');
            }
            if (!$tieneCamposTemp) {
                unset(
                    $user->es_temporal,
                    $user->expira_en,
                    $user->auto_eliminar_al_expirar,
                    $user->motivo_temporal,
                    $user->expirado_en
                );
            }
        });
    }

    public function estaExpirado(): bool
    {
        if (!$this->es_temporal || $this->expira_en === null) {
            return false;
        }

        return $this->expira_en->isPast();
    }

    /**
     * Los permisos del usuario
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'user_permissions');
    }

    /**
     * Verificar si el usuario tiene un permiso específico (compatible legacy + 4 capas).
     */
    public function hasPermission(string $modulo, string $accion): bool
    {
        $resolver = app(\App\Services\Security\PermissionResolverService::class);
        if ($resolver->tablasDisponibles()) {
            return $resolver->can($this, $modulo, $accion);
        }

        // Fallback si las tablas nuevas aún no han sido migradas
        if (in_array($this->rol, ['superadmin', 'administrador'])) {
            return true;
        }

        return $this->permissions()
            ->where('modulo', $modulo)
            ->where('accion', $accion)
            ->exists();
    }

    public function canKey(string $key, int $minLevel = 1): bool
    {
        return app(\App\Services\Security\PermissionResolverService::class)->can($this, $key, null, $minLevel);
    }

    public function permissionLevel(string $key): int
    {
        return app(\App\Services\Security\PermissionResolverService::class)->level($this, $key);
    }

    /**
     * Verificar si el usuario tiene acceso a un módulo (cualquier acción)
     */
    public function hasModuleAccess(string $modulo): bool
    {
        $resolver = app(\App\Services\Security\PermissionResolverService::class);
        if ($resolver->tablasDisponibles()) {
            return $resolver->hasModuleAccess($this, $modulo);
        }

        if (in_array($this->rol, ['superadmin', 'administrador'])) {
            return true;
        }

        return $this->permissions()
            ->where('modulo', $modulo)
            ->exists();
    }

    /**
     * Obtener todos los permisos del usuario formateados
     */
    public function getFormattedPermissions(): array
    {
        if (in_array($this->rol, ['superadmin', 'administrador'])) {
            $optInAsignados = $this->permissions()
                ->get()
                ->groupBy('modulo')
                ->map(fn ($items) => $items->pluck('accion')->toArray())
                ->toArray();

            $permisos = [];
            foreach (Permission::$permisosPorModulo as $modulo => $acciones) {
                $optInModulo = Permission::$permisosOptIn[$modulo] ?? [];
                $asignadosModulo = $optInAsignados[$modulo] ?? [];

                $accionesEfectivas = array_values(array_filter(
                    $acciones,
                    fn ($accion) => !in_array($accion, $optInModulo, true) || in_array($accion, $asignadosModulo, true)
                ));

                $permisos[] = [
                    'modulo' => $modulo,
                    'acciones' => $accionesEfectivas,
                ];
            }

            return $permisos;
        }

        $permisos = $this->permissions()->get()->groupBy('modulo');
        $resultado = [];

        foreach ($permisos as $modulo => $permisosModulo) {
            $resultado[] = [
                'modulo' => $modulo,
                'acciones' => $permisosModulo->pluck('accion')->toArray(),
            ];
        }

        return $resultado;
    }

    /**
     * Sincronizar permisos del usuario
     */
    public function syncPermissions(array $permisos): void
    {
        Permission::ensureDefinitionsInDatabase();

        $permissionIds = [];

        foreach ($permisos as $key => $permiso) {
            if (is_array($permiso) && isset($permiso['modulo'])) {
                $modulo = $permiso['modulo'];
                $acciones = $permiso['acciones'] ?? [];
            } elseif (is_string($key) && is_array($permiso)) {
                $modulo = $key;
                $acciones = $permiso;
            } else {
                continue;
            }

            foreach ($acciones as $accion) {
                $permission = Permission::where('modulo', $modulo)
                    ->where('accion', $accion)
                    ->first();

                if ($permission) {
                    $permissionIds[] = $permission->id;
                }
            }
        }

        $this->permissions()->sync($permissionIds);
        app(\App\Services\Security\PermissionResolverService::class)->invalidarUsuario((int) $this->id);
    }

    /**
     * Asignar permisos por defecto según el rol
     */
    public function assignDefaultPermissions(): void
    {
        Permission::ensureDefinitionsInDatabase();

        $rol = $this->rol;
        $permisosRol = Permission::$permisosPorRol[$rol] ?? [];

        // Si es administrador/superadmin, asignar todos excepto los permisos especiales opt-in
        if ($permisosRol === '*') {
            $allPermissions = Permission::all()
                ->reject(fn (Permission $p) => in_array($p->accion, Permission::$permisosOptIn[$p->modulo] ?? [], true))
                ->pluck('id')
                ->toArray();
            $this->permissions()->sync($allPermissions);
            app(\App\Services\Security\PermissionResolverService::class)->invalidarUsuario((int) $this->id);
            return;
        }

        $permissionIds = [];
        foreach ($permisosRol as $modulo => $acciones) {
            foreach ($acciones as $accion) {
                $permission = Permission::where('modulo', $modulo)
                    ->where('accion', $accion)
                    ->first();

                if ($permission) {
                    $permissionIds[] = $permission->id;
                }
            }
        }

        $this->permissions()->sync($permissionIds);
        app(\App\Services\Security\PermissionResolverService::class)->invalidarUsuario((int) $this->id);
    }

    /**
     * Verificar si el usuario tiene uno de los roles especificados
     */
    public function hasRole(array|string $roles): bool
    {
        if (is_string($roles)) {
            $roles = [$roles];
        }

        // Normalizar roles a comparar
        $normalizedRoles = array_map(function ($role) {
            return match(strtolower($role)) {
                'admin' => 'administrador',
                'gerente', 'manager' => 'gerente',
                'cajero', 'cashier' => 'cajero',
                'vendedor', 'seller' => 'vendedor',
                'contador', 'accountant' => 'contador',
                default => strtolower($role)
            };
        }, $roles);

        // Normalizar también el rol actual del usuario
        $userRole = match(strtolower($this->rol ?? '')) {
            'admin' => 'administrador',
            'gerente', 'manager' => 'gerente',
            'cajero', 'cashier' => 'cajero',
            'vendedor', 'seller' => 'vendedor',
            'contador', 'accountant' => 'contador',
            default => strtolower($this->rol ?? '')
        };

        return in_array($userRole, $normalizedRoles);
    }

    /**
     * Sucursal a la que pertenece el usuario
     */
    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class);
    }

    /**
     * Cajas de apertura/cierre del usuario
     */
    public function cajasApertura()
    {
        return $this->hasMany(CajaAperturaCierre::class);
    }

    public function roleRecord()
    {
        return $this->belongsTo(\App\Models\Security\Role::class, 'role_id');
    }

    public function permissionOverrides()
    {
        return $this->hasMany(\App\Models\Security\UsuarioPermisoOverride::class, 'user_id');
    }

    public function dataPermissions()
    {
        return $this->hasMany(\App\Models\Security\PermisoDato::class, 'user_id');
    }
}
