<?php

namespace Tests\Feature;

use App\Models\Security\PermisoCatalogo;
use App\Models\Security\Role;
use App\Models\Security\RolPermiso;
use App\Models\Security\UsuarioPermisoOverride;
use App\Models\SistemaModulo;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Security\DataPermissionScope;
use App\Services\Security\PermissionResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SistemaPermisosIntegralTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucA;
    private Sucursal $sucB;
    private User $superadmin;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        DataPermissionScope::limpiarCacheRequest();
        SistemaModulo::limpiarCache();

        $this->sucA = Sucursal::create([
            'codigo' => 'SUC-A',
            'nombre' => 'Sucursal A',
            'direccion' => 'Zona 1',
            'telefono' => '11111111',
            'activa' => true,
        ]);

        $this->sucB = Sucursal::create([
            'codigo' => 'SUC-B',
            'nombre' => 'Sucursal B',
            'direccion' => 'Zona 10',
            'telefono' => '22222222',
            'activa' => true,
        ]);

        $this->artisan('permisos:sync')->assertExitCode(0);

        $roleSuper = Role::where('slug', 'superadmin')->firstOrFail();
        $roleAdmin = Role::where('slug', 'administrador')->firstOrFail();

        $this->superadmin = User::create([
            'name' => 'Super Admin',
            'username' => 'superadmin_test',
            'email' => 'superadmin.test@example.com',
            'password' => bcrypt('password'),
            'rol' => 'superadmin',
            'role_id' => $roleSuper->id,
            'activo' => true,
            'sucursal_id' => $this->sucA->id,
        ]);

        $this->admin = User::create([
            'name' => 'Admin Test',
            'username' => 'admin_test',
            'email' => 'admin.test@example.com',
            'password' => bcrypt('password'),
            'rol' => 'administrador',
            'role_id' => $roleAdmin->id,
            'activo' => true,
            'sucursal_id' => $this->sucA->id,
        ]);
    }

    private function crearUsuarioConRol(string $slug, Sucursal $sucursal, string $suffix): User
    {
        $role = Role::where('slug', $slug)->firstOrFail();

        return User::create([
            'name' => "Usuario {$slug} {$suffix}",
            'username' => "usr_{$slug}_{$suffix}",
            'email' => "{$slug}.{$suffix}@example.com",
            'password' => bcrypt('password'),
            'rol' => $slug,
            'role_id' => $role->id,
            'activo' => true,
            'sucursal_id' => $sucursal->id,
        ]);
    }

    public function test_1_permisos_sync_es_idempotente_y_preserva_overrides_manuales(): void
    {
        $catalogoInicial = PermisoCatalogo::count();
        $rolPermisosInicial = RolPermiso::count();

        $this->assertGreaterThan(0, $catalogoInicial);
        $this->assertGreaterThan(0, $rolPermisosInicial);

        $this->artisan('permisos:sync')->assertExitCode(0);

        $this->assertSame($catalogoInicial, PermisoCatalogo::count());
        $this->assertSame($rolPermisosInicial, RolPermiso::count());

        $cajero = $this->crearUsuarioConRol('cajero', $this->sucA, 'sync');
        UsuarioPermisoOverride::create([
            'user_id' => $cajero->id,
            'permiso_key' => 'cobros.realizar',
            'modo' => UsuarioPermisoOverride::MODO_DENY,
            'nivel' => null,
            'motivo' => 'Override manual de prueba',
            'autorizado_por' => $this->superadmin->id,
        ]);

        $this->artisan('permisos:sync')->assertExitCode(0);

        $this->assertDatabaseHas('usuario_permisos_override', [
            'user_id' => $cajero->id,
            'permiso_key' => 'cobros.realizar',
            'modo' => 'DENY',
            'motivo' => 'Override manual de prueba',
        ]);
    }

    public function test_2_permisos_verificar_pasa_con_cero_errores(): void
    {
        $this->artisan('permisos:verificar')->assertExitCode(0);
    }

    public function test_3_herencia_automatica_por_rol_sin_user_permissions_legacy(): void
    {
        $cajero = $this->crearUsuarioConRol('cajero', $this->sucA, 'herencia');

        $this->assertSame(0, $cajero->permissions()->count());
        $this->assertTrue($cajero->canKey('cobros.realizar'));
        $this->assertTrue($cajero->hasPermission('caja', 'abrir'));
        $this->assertFalse($cajero->canKey('auditoria.ver'));
        $this->assertFalse($cajero->canKey('seguridad.ver'));
    }

    public function test_4_precedencia_deny_vence_al_rol_y_modulo_desactivado_vence_a_allow(): void
    {
        $resolver = app(PermissionResolverService::class);
        $cajero = $this->crearUsuarioConRol('cajero', $this->sucA, 'precedencia');

        $this->assertTrue($cajero->canKey('cobros.realizar'));

        $resolver->setUsuarioOverride(
            $cajero->id,
            'cobros.realizar',
            UsuarioPermisoOverride::MODO_DENY,
            null,
            'Restricción temporal',
            $this->superadmin->id
        );
        $this->assertFalse($cajero->fresh()->canKey('cobros.realizar'));

        // Otorgar ALLOW explícito sobre un módulo que luego se desactiva
        $resolver->setUsuarioOverride(
            $cajero->id,
            'nominas.empleados',
            UsuarioPermisoOverride::MODO_ALLOW,
            1,
            'Excepción de prueba',
            $this->superadmin->id
        );

        SistemaModulo::updateOrCreate(
            ['modulo_key' => 'nominas'],
            ['nombre' => 'Nóminas', 'grupo' => 'Finanzas', 'activo' => false]
        );
        SistemaModulo::limpiarCache();

        $this->assertFalse($cajero->fresh()->canKey('nominas.empleados'));

        $this->actingAs($cajero)
            ->getJson('/api/v1/contabilidad/nominas/empleados')
            ->assertStatus(403)
            ->assertJsonPath('code', 'MODULO_DESACTIVADO');
    }

    public function test_5_single_level_enforcement_reemplaza_nivel_y_rechaza_invalido(): void
    {
        $resolver = app(PermissionResolverService::class);
        $roleSup = Role::where('slug', 'supervisor')->firstOrFail();
        $supervisor = $this->crearUsuarioConRol('supervisor', $this->sucA, 'niveles');

        $resolver->setRolPermiso($roleSup->id, 'bancos.asignar_usuarios', 1);
        $this->assertSame(1, $supervisor->fresh()->permissionLevel('bancos.asignar_usuarios'));

        $resolver->setRolPermiso($roleSup->id, 'bancos.asignar_usuarios', 2);
        $filas = RolPermiso::where('role_id', $roleSup->id)
            ->where('permiso_key', 'bancos.asignar_usuarios')
            ->get();

        $this->assertCount(1, $filas);
        $this->assertSame(2, (int) $filas->first()->nivel);
        $this->assertSame(2, $supervisor->fresh()->permissionLevel('bancos.asignar_usuarios'));

        $this->expectException(InvalidArgumentException::class);
        $resolver->setRolPermiso($roleSup->id, 'bancos.asignar_usuarios', 3);
    }

    public function test_6_data_permission_scope_opt_in_y_asesor_valuador(): void
    {
        $scope = app(DataPermissionScope::class);
        $cajero = $this->crearUsuarioConRol('cajero', $this->sucA, 'datos1');
        $otroAsesor = $this->crearUsuarioConRol('tasador', $this->sucA, 'datos2');

        // Opt-in: sin registros -> sin restricción
        $this->assertNull($scope->recursosPermitidos($cajero, 'sucursal'));
        $this->assertCount(2, $scope->aplicar(Sucursal::query(), $cajero, 'sucursal', 'id')->get());

        // Con restricción a sucA -> solo sucA
        $scope->sincronizarDatosUsuario($cajero->id, 'sucursal', [$this->sucA->id], $this->superadmin->id);
        $filtradas = $scope->aplicar(Sucursal::query(), $cajero, 'sucursal', 'id')->pluck('id')->all();
        $this->assertSame([$this->sucA->id], $filtradas);

        // En asesor_valuador siempre incluye al propio usuario
        $scope->sincronizarDatosUsuario($cajero->id, 'asesor_valuador', [$otroAsesor->id], $this->superadmin->id);
        $asesores = $scope->recursosPermitidos($cajero, 'asesor_valuador');
        $this->assertContains((string) $cajero->id, $asesores);
        $this->assertContains((string) $otroAsesor->id, $asesores);

        // Rechaza auto-asignación redundante vía API
        $this->actingAs($this->superadmin)
            ->putJson("/api/v1/seguridad/usuarios/{$cajero->id}/datos", [
                'tipo_permiso' => 'asesor_valuador',
                'recurso_ids' => [(string) $cajero->id],
            ])
            ->assertStatus(422);
    }

    public function test_7_seguridad_solo_superadmin_por_defecto_aislamiento_sucursal_y_antiescalamiento(): void
    {
        $resolver = app(PermissionResolverService::class);
        $roleSuper = Role::where('slug', 'superadmin')->firstOrFail();

        // Administrador sin delegación no accede a seguridad ni módulos del sistema
        $this->actingAs($this->admin)
            ->getJson('/api/v1/seguridad/roles')
            ->assertStatus(403);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/auditoria/modulos-sistema')
            ->assertStatus(403);

        // Superadmin delega seguridad.ver y seguridad.gestionar_usuarios a supervisor de sucA
        $supervisor = $this->crearUsuarioConRol('supervisor', $this->sucA, 'delegado');
        $cajeroA = $this->crearUsuarioConRol('cajero', $this->sucA, 'suca');
        $cajeroB = $this->crearUsuarioConRol('cajero', $this->sucB, 'sucb');

        $resolver->setUsuarioOverride($supervisor->id, 'seguridad.ver', 'ALLOW', 1, 'Delegación ver', $this->superadmin->id);
        $resolver->setUsuarioOverride($supervisor->id, 'seguridad.gestionar_usuarios', 'ALLOW', 1, 'Delegación usuarios', $this->superadmin->id);

        // Puede ver usuario de su misma sucursal (sucA)
        $this->actingAs($supervisor)
            ->getJson("/api/v1/seguridad/usuarios/{$cajeroA->id}/permisos-efectivos")
            ->assertStatus(200);

        // Anti-IDOR por sucursal: bloqueado para usuario de sucB
        $this->actingAs($supervisor)
            ->getJson("/api/v1/seguridad/usuarios/{$cajeroB->id}/permisos-efectivos")
            ->assertStatus(403);

        // Anti-escalamiento: no puede cambiar su propio rol
        $this->actingAs($supervisor)
            ->putJson("/api/v1/seguridad/usuarios/{$supervisor->id}/rol", [
                'role_id' => $roleSuper->id,
            ])
            ->assertStatus(403);

        // Anti-escalamiento: no puede auto-concederse un permiso que no posee
        $this->actingAs($supervisor)
            ->putJson("/api/v1/seguridad/usuarios/{$supervisor->id}/overrides", [
                'overrides' => [
                    ['key' => 'auditoria.ver', 'modo' => 'ALLOW', 'nivel' => 1],
                ],
            ])
            ->assertStatus(403);

        // No puede tocar al superadmin
        $this->actingAs($supervisor)
            ->getJson("/api/v1/seguridad/usuarios/{$this->superadmin->id}/permisos-efectivos")
            ->assertStatus(403);

        // No se puede eliminar un rol del sistema
        $this->actingAs($this->superadmin)
            ->deleteJson("/api/v1/seguridad/roles/{$roleSuper->id}")
            ->assertStatus(422);

        // No se puede degradar al único superadmin activo
        $this->actingAs($this->superadmin)
            ->putJson("/api/v1/seguridad/usuarios/{$this->superadmin->id}/rol", [
                'role_id' => Role::where('slug', 'administrador')->firstOrFail()->id,
            ])
            ->assertStatus(403);
    }

    public function test_8_invalidacion_inmediata_cache_en_permisos_efectivos(): void
    {
        $roleCajero = Role::where('slug', 'cajero')->firstOrFail();
        $cajero = $this->crearUsuarioConRol('cajero', $this->sucA, 'cache');

        $resAntes = $this->actingAs($cajero)
            ->getJson('/api/v1/auth/permisos-efectivos')
            ->assertStatus(200);
        $this->assertFalse($resAntes->json('data.permisos')['reportes.generar']['allowed'] ?? null);

        $this->actingAs($this->superadmin)
            ->putJson("/api/v1/seguridad/roles/{$roleCajero->id}", [
                'permisos' => [
                    ['key' => 'reportes.generar', 'nivel' => 1],
                ],
            ])
            ->assertStatus(200);

        $resDespues = $this->actingAs($cajero)
            ->getJson('/api/v1/auth/permisos-efectivos')
            ->assertStatus(200);
        $this->assertTrue($resDespues->json('data.permisos')['reportes.generar']['allowed'] ?? null);
    }

    public function test_9_caja_editar_fecha_apertura_opt_in(): void
    {
        $this->assertFalse($this->superadmin->canKey('caja.editar_fecha_apertura'));
        $this->assertFalse($this->admin->canKey('caja.editar_fecha_apertura'));

        app(PermissionResolverService::class)->setUsuarioOverride(
            $this->admin->id,
            'caja.editar_fecha_apertura',
            UsuarioPermisoOverride::MODO_ALLOW,
            1,
            'Autorización opt-in',
            $this->superadmin->id
        );

        $this->assertTrue($this->admin->fresh()->canKey('caja.editar_fecha_apertura'));
    }
}
