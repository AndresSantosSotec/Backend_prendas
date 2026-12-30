<?php

namespace Tests\Feature;

use App\Models\PwaInvitacion;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PwaInvitacionTest extends TestCase
{
    use RefreshDatabase;

    private function crearSuperAdmin(): User
    {
        $sucursal = Sucursal::create([
            'codigo' => 'SUC-PWA',
            'nombre' => 'Sucursal PWA',
            'direccion' => 'Zona 1',
            'telefono' => '22224444',
            'activa' => true,
        ]);

        return User::create([
            'name' => 'Admin PWA',
            'username' => 'admin_pwa_test',
            'email' => 'admin_pwa@test.local',
            'password' => bcrypt('Secret123!'),
            'rol' => 'superadmin',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);
    }

    public function test_ciclo_completo_enlace_pwa_hash_consumo_y_revocacion(): void
    {
        $admin = $this->crearSuperAdmin();
        Sanctum::actingAs($admin);

        // Política inicial en false
        $this->getJson('/api/v1/pwa/politica')
            ->assertOk()
            ->assertJsonPath('data.solo_app_instalada', false);

        // Crear enlace con máximo 2 usos
        $createRes = $this->postJson('/api/v1/seguridad/pwa-invitaciones', [
            'etiqueta' => 'Caja Sucursal 1',
            'max_usos' => 2,
            'horas_vigencia' => 24,
        ])->assertStatus(201);

        $token = $createRes->json('data.token');
        $invId = $createRes->json('data.id');
        $this->assertNotEmpty($token);
        $this->assertSame("/?instalar=1&token={$token}", $createRes->json('data.ruta_relativa'));

        // En BD se guarda únicamente SHA-256 (nunca el token en texto plano)
        $dbRow = PwaInvitacion::findOrFail($invId);
        $this->assertSame(hash('sha256', $token), $dbRow->token_hash);
        $this->assertNotSame($token, $dbRow->token_hash);

        // Validar público
        $this->getJson("/api/v1/pwa/invitaciones/{$token}/validar")
            ->assertOk()
            ->assertJsonPath('data.valida', true)
            ->assertJsonPath('data.usos_restantes', 2);

        // Token inexistente -> 404
        $this->getJson('/api/v1/pwa/invitaciones/token-inexistente-123/validar')
            ->assertStatus(404);

        // Consumir 2 veces hasta agotar
        $this->postJson("/api/v1/pwa/invitaciones/{$token}/consumir")
            ->assertOk()
            ->assertJsonPath('data.usos_restantes', 1);
        $this->postJson("/api/v1/pwa/invitaciones/{$token}/consumir")
            ->assertOk()
            ->assertJsonPath('data.usos_restantes', 0);

        // Tercer intento -> 410 Gone
        $this->getJson("/api/v1/pwa/invitaciones/{$token}/validar")
            ->assertStatus(410);

        // Crear segundo enlace y revocarlo
        $create2 = $this->postJson('/api/v1/seguridad/pwa-invitaciones', [
            'etiqueta' => 'Temporal',
            'max_usos' => 5,
            'horas_vigencia' => 12,
        ])->assertStatus(201);

        $token2 = $create2->json('data.token');
        $invId2 = $create2->json('data.id');

        $this->postJson("/api/v1/seguridad/pwa-invitaciones/{$invId2}/revocar")->assertOk();
        $this->getJson("/api/v1/pwa/invitaciones/{$token2}/validar")->assertStatus(410);

        // Activar política Solo App instalada vía POST (compatible con LiteSpeed/WAF)
        $this->postJson('/api/v1/seguridad/pwa-politica', [
            'solo_app_instalada' => true,
        ])->assertOk()->assertJsonPath('data.solo_app_instalada', true);

        $this->getJson('/api/v1/pwa/politica')
            ->assertOk()
            ->assertJsonPath('data.solo_app_instalada', true);
    }
}
