<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPlanPago;
use App\Models\CreditoPrendario;
use App\Models\Prenda;
use App\Models\CategoriaProducto;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BuroCreditoReporteTest extends TestCase
{
    use RefreshDatabase;

    public function test_crediref_y_transunion_generan_archivos_del_corte(): void
    {
        $sucursal = Sucursal::create([
            'codigo' => 'SUC-01',
            'nombre' => 'Sucursal Centro',
            'direccion' => 'Zona 1',
            'telefono' => '11111111',
            'activa' => true,
            'departamento' => 'Guatemala',
            'municipio' => 'Guatemala',
        ]);

        $user = User::create([
            'name' => 'Admin Buro',
            'username' => 'admin_buro',
            'email' => 'admin.buro@example.com',
            'password' => bcrypt('password'),
            'rol' => 'administrador',
            'activo' => true,
            'sucursal_id' => $sucursal->id,
        ]);
        Sanctum::actingAs($user);

        DB::table('tb_infoinstituciones_buro')->where('id_buro', 1)->update(['codigo' => '1234']);

        $cliente = Cliente::create([
            'nombres' => 'Ana Lucia',
            'apellidos' => 'Morales Diaz',
            'dpi' => '2500123450101',
            'nit' => '87654321',
            'telefono' => '55551234',
            'direccion' => 'Zona 10',
            'estado' => 'activo',
            'fecha_nacimiento' => '1992-03-10',
            'genero' => 'femenino',
            'estado_civil' => 'soltero',
            'municipio' => 'Guatemala',
            'tipo_cliente' => 'regular',
        ]);

        $categoria = CategoriaProducto::create([
            'codigo' => 'JOY',
            'nombre' => 'Joyeria',
            'activa' => true,
        ]);

        $vigente = CreditoPrendario::create([
            'numero_credito' => 'CP-BURO-1',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $sucursal->id,
            'estado' => 'vigente',
            'fecha_solicitud' => '2026-11-01',
            'fecha_desembolso' => '2026-11-01',
            'fecha_vencimiento' => '2026-12-01',
            'monto_solicitado' => 1000,
            'monto_aprobado' => 1000,
            'monto_desembolsado' => 1000,
            'capital_pendiente' => 600,
            'capital_pagado' => 400,
            'tasa_interes' => 10,
            'tipo_interes' => 'mensual',
            'plazo_dias' => 60,
            'numero_cuotas' => 2,
            'monto_cuota' => 550,
        ]);

        CreditoPlanPago::create([
            'credito_prendario_id' => $vigente->id,
            'numero_cuota' => 1,
            'fecha_vencimiento' => '2026-11-15',
            'estado' => 'pagada',
            'capital_proyectado' => 400,
            'interes_proyectado' => 50,
            'monto_cuota_proyectado' => 450,
            'capital_pagado' => 400,
            'monto_total_pagado' => 450,
            'capital_pendiente' => 0,
            'monto_pendiente' => 0,
        ]);
        CreditoPlanPago::create([
            'credito_prendario_id' => $vigente->id,
            'numero_cuota' => 2,
            'fecha_vencimiento' => '2026-12-15',
            'estado' => 'pendiente',
            'capital_proyectado' => 600,
            'interes_proyectado' => 50,
            'monto_cuota_proyectado' => 650,
            'capital_pagado' => 0,
            'monto_total_pagado' => 0,
            'capital_pendiente' => 600,
            'monto_pendiente' => 650,
        ]);
        CreditoMovimiento::create([
            'credito_prendario_id' => $vigente->id,
            'usuario_id' => $user->id,
            'sucursal_id' => $sucursal->id,
            'numero_movimiento' => 'MOV-BURO-1',
            'tipo_movimiento' => 'pago',
            'fecha_movimiento' => '2026-11-15',
            'fecha_registro' => '2026-11-15 10:00:00',
            'monto_total' => 450,
            'capital' => 400,
            'interes' => 50,
            'mora' => 0,
            'otros_cargos' => 0,
            'saldo_capital' => 600,
            'estado' => 'activo',
            'forma_pago' => 'efectivo',
        ]);
        Prenda::create([
            'credito_prendario_id' => $vigente->id,
            'categoria_producto_id' => $categoria->id,
            'codigo_prenda' => 'PRN-BURO-1',
            'descripcion' => 'Cadena de oro',
            'valor_tasacion' => 1500,
            'valor_prestamo' => 1000,
            'estado' => 'en_custodia',
            'condicion' => 'buena',
            'fecha_ingreso' => '2026-11-01',
        ]);

        $crediref = $this->postJson('/api/v1/reportes/cumplimiento/buro/crediref', [
            'mes' => 12,
            'anio' => 2026,
        ]);
        $crediref->assertOk()->assertJsonPath('status', 1)->assertJsonPath('namefile', 'reporte_2026-12-01CRD');
        $txt = base64_decode(explode(',', $crediref->json('data'), 2)[1]);
        $lineas = array_values(array_filter(explode("\n", trim($txt))));
        $this->assertSame(14, strlen($lineas[0]));
        $this->assertSame('A', $lineas[0][0]);
        $this->assertSame(131, strlen($lineas[1]));
        $this->assertSame('B', $lineas[1][0]);
        $this->assertSame(255, strlen($lineas[2]));
        $this->assertSame('C', $lineas[2][0]);

        $tu = $this->postJson('/api/v1/reportes/cumplimiento/buro/transunion', [
            'fecha_fin' => '2026-12-31',
            'tipo' => 'txt',
            'estado' => 'vigentes',
        ]);
        $tu->assertOk()->assertJsonPath('tipo', 'txt');
        $plano = base64_decode(explode(',', $tu->json('data'), 2)[1]);
        $filas = array_values(array_filter(explode("\r\n", trim($plano))));
        $this->assertCount(49, explode('|', $filas[0]));
        $this->assertCount(49, explode('|', $filas[1]));
        $this->assertSame('CRD', explode('|', $filas[1])[0]);
        $this->assertSame('VIG', explode('|', $filas[1])[35]);
    }
}
