<?php

namespace Tests\Feature;

use App\Models\ActivosFijos\AfBandejaPendiente;
use App\Models\ActivosFijos\AfCategoria;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\ActivosFijos\ActivoFijoService;
use Database\Seeders\PlanCuentasSeeder;
use Database\Seeders\TipoPolizaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivosFijosCiTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $suc1;
    private Sucursal $suc2;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->suc1 = Sucursal::create([
            'codigo' => 'SUC-AF1',
            'nombre' => 'Central AF',
            'direccion' => 'Zona 1',
            'telefono' => '11111111',
            'activa' => true,
        ]);

        $this->suc2 = Sucursal::create([
            'codigo' => 'SUC-AF2',
            'nombre' => 'Agencia 2 AF',
            'direccion' => 'Zona 2',
            'telefono' => '22222222',
            'activa' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin AF',
            'username' => 'admin_af',
            'email' => 'admin.af@example.com',
            'password' => bcrypt('password'),
            'rol' => 'administrador',
            'activo' => true,
            'sucursal_id' => $this->suc1->id,
        ]);

        $this->seed(TipoPolizaSeeder::class);
        $this->seed(PlanCuentasSeeder::class);
    }

    public function test_bandeja_antiduplicado_movimientos_depreciacion_y_baja(): void
    {
        $this->actingAs($this->admin);
        $service = app(ActivoFijoService::class);

        $cat = AfCategoria::create([
            'nombre' => 'Equipo de Cómputo CI',
            'prefijo' => 'AF-CMP',
            'porcentaje_depreciacion_anual' => 33.33,
            'activo' => true,
        ]);

        // 1. Verificar índice anti-duplicados uk_af_bandeja_origen
        AfBandejaPendiente::create([
            'origen_modulo' => 'BANCOS',
            'origen_id' => 99,
            'origen_linea_id' => 1,
            'descripcion' => 'Laptop Dell',
            'costo_adquisicion' => 5000.00,
            'fecha_adquisicion' => '2026-01-01',
            'estado' => 'PENDIENTE',
        ]);

        $duplicadoFallo = false;
        try {
            AfBandejaPendiente::create([
                'origen_modulo' => 'BANCOS',
                'origen_id' => 99,
                'origen_linea_id' => 1,
                'descripcion' => 'Laptop Dell dup',
                'costo_adquisicion' => 5000.00,
                'fecha_adquisicion' => '2026-01-01',
                'estado' => 'PENDIENTE',
            ]);
        } catch (QueryException $e) {
            $duplicadoFallo = true;
        }
        $this->assertTrue($duplicadoFallo, 'El índice único uk_af_bandeja_origen debe rechazar duplicados.');

        // 2. Alta de activo y movimientos (traslado, mejora, baja)
        $activo = $service->crearActivo([
            'af_categoria_id' => $cat->id,
            'sucursal_id' => $this->suc1->id,
            'nombre' => 'Servidor de Agencia',
            'fecha_adquisicion' => '2026-01-01',
            'costo_adquisicion' => 10000.00,
            'valor_residual' => 1000.00,
        ], null, $this->suc1->id);

        $this->assertEquals('ACTIVO', $activo->estado);

        $service->registrarMovimiento($activo->id, [
            'tipo' => 'traslado_sucursal',
            'fecha' => '2026-02-01',
            'sucursal_destino_id' => $this->suc2->id,
            'observaciones' => 'Traslado operativo',
        ], $this->admin->id);

        $this->assertEquals($this->suc2->id, $activo->fresh()->sucursal_id);

        $service->registrarMovimiento($activo->id, [
            'tipo' => 'mejora',
            'fecha' => '2026-02-15',
            'monto' => 2000.00,
            'observaciones' => 'Expansión RAM',
        ], $this->admin->id);

        $this->assertEquals(12000.00, (float) $activo->fresh()->costo_adquisicion);

        // 3. Depreciación mensual y protección anti-duplicado (activo, anio, mes)
        $dep1 = $service->ejecutarDepreciacion(2026, 3, 'mensual', false, $this->admin->id);
        $this->assertGreaterThan(0, $dep1['total_depreciacion'] ?? 0);

        $dep2 = $service->ejecutarDepreciacion(2026, 3, 'mensual', false, $this->admin->id);
        $this->assertEquals(0, (float) ($dep2['total_depreciacion'] ?? 0));

        // 4. Baja del activo
        $service->registrarMovimiento($activo->id, [
            'tipo' => 'baja',
            'fecha' => '2026-04-01',
            'valor_venta' => 8000.00,
            'observaciones' => 'Venta de equipo',
        ], $this->admin->id);

        $this->assertEquals('BAJA', $activo->fresh()->estado);
    }
}
