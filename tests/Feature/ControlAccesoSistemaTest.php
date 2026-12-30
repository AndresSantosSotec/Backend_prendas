<?php

namespace Tests\Feature;

use App\Models\ConfiguracionSistema;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ControlAccesoSistemaTest extends TestCase
{
    use RefreshDatabase;

    private function crearSucursal(): Sucursal
    {
        return Sucursal::create([
            'codigo' => 'SUC-CTRL',
            'nombre' => 'Sucursal Control',
            'direccion' => 'Zona 1',
            'telefono' => '22225555',
            'activa' => true,
        ]);
    }

    private function crearSuperAdmin(Sucursal $sucursal): User
    {
        return User::create([
            'name' => 'Super Admin Control',
            'username' => 'super_ctrl_test',
            'email' => 'super_ctrl@test.local',
            'password' => bcrypt('Secret123!'),
            'rol' => 'superadmin',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);
    }

    public function test_usuario_temporal_expira_en_login_y_en_token_activo_y_se_puede_extender(): void
    {
        $sucursal = $this->crearSucursal();
        $super = $this->crearSuperAdmin($sucursal);
        Sanctum::actingAs($super);

        // Crear usuario temporal (no puede ser superadmin)
        $this->postJson('/api/v1/seguridad/usuarios-temporales', [
            'name' => 'Hack',
            'rol' => 'superadmin',
            'horas_vigencia' => 24,
        ])->assertStatus(422);

        $createRes = $this->postJson('/api/v1/seguridad/usuarios-temporales', [
            'name' => 'Demo Cliente',
            'rol' => 'cajero',
            'sucursal_id' => $sucursal->id,
            'horas_vigencia' => 2,
            'auto_eliminar_al_expirar' => false,
            'motivo_temporal' => 'Prueba 2h',
        ])->assertStatus(201);

        $tempId = $createRes->json('data.id');
        $username = $createRes->json('data.username');
        $password = $createRes->json('data.password');

        // Login exitoso antes de expirar
        $loginOk = $this->postJson('/api/v1/auth/login', [
            'username' => $username,
            'password' => $password,
        ])->assertOk();
        $tokenDemo = $loginOk->json('data.token');
        $this->assertNotEmpty($tokenDemo);

        // Simular expiración en BD
        $tempUser = User::findOrFail($tempId);
        $tempUser->expira_en = now()->subMinute();
        $tempUser->save();

        // Con token ya emitido -> limpiar guard cacheado por Sanctum::actingAs y probar Bearer real
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$tokenDemo}")
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403)
            ->assertJsonPath('code', 'USER_EXPIRED');

        $this->assertFalse($tempUser->fresh()->activo);

        // Nuevo login también bloqueado con 403 USER_EXPIRED
        $this->app['auth']->forgetGuards();
        $this->withHeaders([])->postJson('/api/v1/auth/login', [
            'username' => $username,
            'password' => $password,
        ])->assertStatus(403)->assertJsonPath('code', 'USER_EXPIRED');

        // SuperAdmin extiende +24h y se reactiva
        Sanctum::actingAs($super);
        $this->postJson("/api/v1/seguridad/usuarios-temporales/{$tempId}/extender", ['horas' => 24])
            ->assertOk();
        $this->assertTrue($tempUser->fresh()->activo);

        // Login funciona de nuevo
        $this->postJson('/api/v1/auth/login', [
            'username' => $username,
            'password' => $password,
        ])->assertOk();

        // Desactivar inmediato
        Sanctum::actingAs($super);
        $this->postJson("/api/v1/seguridad/usuarios-temporales/{$tempId}/desactivar")->assertOk();
        $this->assertFalse($tempUser->fresh()->activo);

        // Crear usuario temporal usando alias legacy ('valuador') -> debe normalizarse a 'tasador'
        $aliasRole = \App\Models\Security\Role::firstOrCreate(
            ['slug' => 'tasador'],
            ['nombre' => 'Valuador / Tasador', 'descripcion' => 'Test', 'es_sistema' => true]
        );
        $aliasRes = $this->postJson('/api/v1/seguridad/usuarios-temporales', [
            'name' => 'Demo Valuador Alias',
            'rol' => 'valuador',
            'sucursal_id' => $sucursal->id,
            'horas_vigencia' => 2,
        ])->assertStatus(201);
        $this->assertSame('tasador', $aliasRes->json('data.rol'));
        $aliasUser = User::findOrFail($aliasRes->json('data.id'));
        $this->assertSame('tasador', $aliasUser->rol);
        $this->assertSame($aliasRole->id, $aliasUser->role_id);
    }

    public function test_suspension_por_falta_de_pago_bloquea_normales_pero_permite_superadmin(): void
    {
        $sucursal = $this->crearSucursal();
        $super = $this->crearSuperAdmin($sucursal);

        $cajero = User::create([
            'name' => 'Cajero Normal',
            'username' => 'cajero_ctrl_test',
            'email' => 'cajero_ctrl@test.local',
            'password' => bcrypt('Secret123!'),
            'rol' => 'cajero',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        // Un no-superadmin NO puede suspender el sistema
        Sanctum::actingAs($cajero);
        $this->putJson('/api/v1/seguridad/control-sistema/suspension', [
            'suspendido' => true,
        ])->assertStatus(403);

        // SuperAdmin suspende manualmente
        Sanctum::actingAs($super);
        $this->putJson('/api/v1/seguridad/control-sistema/suspension', [
            'suspendido' => true,
            'motivo' => 'Saldo pendiente mensual',
            'contacto' => '50255551234',
        ])->assertOk();

        // Estado público refleja suspensión
        $this->getJson('/api/v1/sistema/estado-publico')
            ->assertOk()
            ->assertJsonPath('data.suspendido', true)
            ->assertJsonPath('data.contacto', '50255551234');

        // Cajero recibe 402 SYSTEM_SUSPENDED en login y con sesión
        $this->postJson('/api/v1/auth/login', [
            'username' => 'cajero_ctrl_test',
            'password' => 'Secret123!',
        ])->assertStatus(402)->assertJsonPath('code', 'SYSTEM_SUSPENDED');

        Sanctum::actingAs($cajero);
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(402)
            ->assertJsonPath('code', 'SYSTEM_SUSPENDED');

        // SuperAdmin sigue teniendo acceso total para reactivar y recibe roles_disponibles sin superadmin
        Sanctum::actingAs($super);
        $panelRes = $this->getJson('/api/v1/seguridad/control-sistema')->assertOk();
        $slugsDisponibles = collect($panelRes->json('data.roles_disponibles'))->pluck('slug')->all();
        $this->assertNotEmpty($slugsDisponibles);
        $this->assertNotContains('superadmin', $slugsDisponibles);

        // Reactivar vía POST con vence_el vacío ('') y luego probar corte automático por fecha vencida
        $this->postJson('/api/v1/seguridad/control-sistema/suspension', [
            'suspendido' => false,
            'vence_el' => '',
        ])->assertOk()->assertJsonPath('data.suspendido', false);

        // Corte automático por fecha vencida (sistema_vence_el)
        $this->postJson('/api/v1/seguridad/control-sistema/suspension', [
            'suspendido' => false,
            'vence_el' => now()->subDay()->toDateString(),
        ])->assertOk();

        $this->getJson('/api/v1/sistema/estado-publico')
            ->assertOk()
            ->assertJsonPath('data.suspendido', true)
            ->assertJsonPath('data.por_vencimiento', true);

        // Reactivar quitando fecha vencida
        ConfiguracionSistema::establecer('sistema_vence_el', '', 'string');
        $this->getJson('/api/v1/sistema/estado-publico')
            ->assertOk()
            ->assertJsonPath('data.suspendido', false);
    }

    public function test_listado_y_toggle_modulos_sistema_no_colisiona_con_auditoria_show(): void
    {
        $sucursal = $this->crearSucursal();
        $super = $this->crearSuperAdmin($sucursal);
        Sanctum::actingAs($super);

        $listRes = $this->getJson('/api/v1/auditoria/modulos-sistema')->assertOk();
        $keys = collect($listRes->json('data'))->pluck('modulo_key')->all();
        $this->assertNotEmpty($keys);
        $this->assertContains('bancos', $keys);

        $this->postJson('/api/v1/auditoria/modulos-sistema/bancos', [
            'activo' => false,
        ])->assertOk()->assertJsonPath('data.activo', false);

        $this->postJson('/api/v1/auditoria/modulos-sistema/bancos', [
            'activo' => true,
        ])->assertOk()->assertJsonPath('data.activo', true);
    }
}
