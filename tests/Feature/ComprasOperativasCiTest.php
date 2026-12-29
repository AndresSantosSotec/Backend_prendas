<?php

namespace Tests\Feature;

use App\Models\ActivosFijos\AfBandejaPendiente;
use App\Models\Compras\Proveedor;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Compras\ComprasOperativasService;
use Database\Seeders\PlanCuentasSeeder;
use Database\Seeders\TipoPolizaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ComprasOperativasCiTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sucursal = Sucursal::create([
            'codigo' => 'SUC-M4',
            'nombre' => 'Sucursal M4',
            'direccion' => 'Zona 1',
            'telefono' => '12345678',
            'activa' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin M4',
            'username' => 'admin_m4',
            'email' => 'admin.m4@example.com',
            'password' => bcrypt('password'),
            'rol' => 'administrador',
            'activo' => true,
            'sucursal_id' => $this->sucursal->id,
        ]);

        $this->seed(TipoPolizaSeeder::class);
        $this->seed(PlanCuentasSeeder::class);
    }

    public function test_xml_fel_bloquea_xxe_doctype_y_entity(): void
    {
        $service = app(ComprasOperativasService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->parsearXmlFel('<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>');
    }

    public function test_compra_operativa_depreciable_alimenta_bandeja_cxp_y_retencion(): void
    {
        $this->actingAs($this->admin);
        $service = app(ComprasOperativasService::class);

        $proveedor = Proveedor::create([
            'nit' => '12345678',
            'razon_social' => 'Proveedor Equipos SA',
            'nombre_comercial' => 'Equipos SA',
            'regimen_fiscal' => 'General IVA',
            'activo' => true,
        ]);

        $compra = $service->registrarCompraOperativa([
            'proveedor_id' => $proveedor->id,
            'serie' => 'A',
            'numero_factura' => '1001',
            'fecha_factura' => now()->toDateString(),
            'condicion_pago' => 'CREDITO',
            'clasificacion' => 'BIEN',
            'detalles' => [
                [
                    'descripcion' => 'Báscula electrónica de precisión',
                    'tipo' => 'BIEN',
                    'cantidad' => 1,
                    'precio_unitario' => 1120.00,
                    'es_depreciable' => true,
                ],
            ],
        ], $this->sucursal->id, $this->admin->id);

        $this->assertEquals('PENDIENTE', $compra->estado);
        $this->assertEquals(1120.00, (float) $compra->total);
        $this->assertEquals(1, AfBandejaPendiente::where('origen_modulo', 'COMPRAS_OPERATIVAS')->where('origen_id', $compra->id)->count());

        $abono = $service->abonarCxP($compra->id, [
            'fecha' => now()->toDateString(),
            'monto' => 500.00,
            'forma_pago' => 'efectivo',
            'referencia' => 'AB-01',
            'idempotency_key' => 'cxp-abono-test-001',
        ], $this->admin->id);

        $this->assertEquals(500.00, (float) $abono->monto);
        $this->assertEquals('PARCIAL', $compra->fresh()->estado);
        $this->assertEquals(620.00, (float) $compra->fresh()->saldo_pendiente);

        // Reintento con la misma idempotency_key: debe retornar el mismo abono sin doble descuento
        $abonoDup = $service->abonarCxP($compra->id, [
            'fecha' => now()->toDateString(),
            'monto' => 500.00,
            'forma_pago' => 'efectivo',
            'referencia' => 'AB-01',
            'idempotency_key' => 'cxp-abono-test-001',
        ], $this->admin->id);

        $this->assertEquals($abono->id, $abonoDup->id);
        $this->assertEquals(620.00, (float) $compra->fresh()->saldo_pendiente);

        $ret = $service->registrarRetencion([
            'tipo' => 'ISR',
            'sentido' => 'PRACTICADA',
            'numero_constancia' => 'RET-001',
            'fecha' => now()->toDateString(),
            'proveedor_id' => $proveedor->id,
            'compra_operativa_id' => $compra->id,
            'base' => 1000.00,
            'porcentaje' => 5.00,
        ], $this->sucursal->id, $this->admin->id);

        $this->assertEquals(50.00, (float) $ret->monto);
    }

    public function test_cajero_sin_permiso_recibe_403_en_compras_operativas(): void
    {
        $cajero = User::create([
            'name' => 'Cajero M4',
            'username' => 'cajero_m4',
            'email' => 'cajero.m4@example.com',
            'password' => bcrypt('password'),
            'rol' => 'cajero',
            'activo' => true,
            'sucursal_id' => $this->sucursal->id,
        ]);

        $res = $this->actingAs($cajero)->getJson('/api/v1/contabilidad/compras-operativas');
        $res->assertStatus(403)
            ->assertJsonPath('code', 'PERMISO_DENEGADO');
    }
}
