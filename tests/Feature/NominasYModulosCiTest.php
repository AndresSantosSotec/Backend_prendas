<?php

namespace Tests\Feature;

use App\Models\Bancos\BancoMovimiento;
use App\Models\Bancos\ChequePlantilla;
use App\Models\Cliente;
use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\TbBanco;
use App\Models\CreditoPrendario;
use App\Models\Moneda;
use App\Models\SistemaModulo;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Bancos\BancoOperacionService;
use App\Services\Bancos\ChequePlantillaService;
use App\Services\Nominas\NominaMotorLegalService;
use Database\Seeders\PlanCuentasSeeder;
use Database\Seeders\TipoPolizaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NominasYModulosCiTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $sucursal;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sucursal = Sucursal::create([
            'codigo' => 'SUC-CI',
            'nombre' => 'Central CI',
            'direccion' => 'Zona 1',
            'telefono' => '12345678',
            'activa' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin CI',
            'username' => 'admin_ci',
            'email' => 'admin.ci@example.com',
            'password' => bcrypt('password'),
            'rol' => 'superadmin',
            'activo' => true,
            'sucursal_id' => $this->sucursal->id,
        ]);

        $this->seed(TipoPolizaSeeder::class);
        $this->seed(PlanCuentasSeeder::class);
    }

    public function test_motor_legal_gt_y_bloqueo_modulo_desactivado(): void
    {
        $motor = new NominaMotorLegalService();

        $this->assertEquals(8, $motor->horasPorJornada('DIURNO'));
        $this->assertEquals(7, $motor->horasPorJornada('MIXTO'));
        $this->assertEquals(6, $motor->horasPorJornada('NOCTURNO'));
        $this->assertGreaterThan(0, $motor->calcularHorasExtra(4000, 4, 'DIURNO'));

        $vac = $motor->calcularVacaciones(4000, 15);
        $this->assertGreaterThan(0, $vac['monto'] ?? ($vac['total'] ?? 0));

        // Desactivar módulo nóminas -> API debe responder 403 MODULO_DESACTIVADO
        SistemaModulo::where('modulo_key', 'nominas')->update(['activo' => false]);
        SistemaModulo::limpiarCache();

        $res = $this->actingAs($this->admin)->getJson('/api/v1/contabilidad/nominas/empleados');
        $res->assertStatus(403)
            ->assertJsonPath('code', 'MODULO_DESACTIVADO');

        // Reactivar módulo y verificar acceso 200
        SistemaModulo::where('modulo_key', 'nominas')->update(['activo' => true]);
        SistemaModulo::limpiarCache();

        $resOk = $this->actingAs($this->admin)->getJson('/api/v1/contabilidad/nominas/empleados');
        $resOk->assertStatus(200);
    }

    public function test_cheque_plantilla_jerarquia_y_reposicion_sin_anular_credito(): void
    {
        $this->actingAs($this->admin);

        $banco = TbBanco::create(['nombre' => 'Banrural Test', 'abreviatura' => 'BR', 'activo' => true]);
        $moneda = Moneda::firstOrCreate(
            ['codigo' => 'GTQ'],
            [
                'nombre' => 'Quetzal',
                'simbolo' => 'Q',
                'tipo_cambio' => 1.0000,
                'es_moneda_base' => true,
                'activa' => true,
            ]
        );
        $ctaContable = CtbNomenclatura::where('acepta_movimientos', true)->firstOrFail();

        $cuenta = CtbBanco::create([
            'banco_id' => $banco->id,
            'moneda_id' => $moneda->id,
            'nombre_banco' => 'Banrural Test',
            'numero_cuenta' => '3000111222',
            'tipo_cuenta' => 'monetario',
            'cuenta_contable_id' => $ctaContable->id,
            'sucursal_id' => $this->sucursal->id,
            'saldo_inicial' => 10000,
            'saldo_actual' => 10000,
            'correlativo_cheque_actual' => 101,
            'estado' => 'activa',
        ]);

        $plantillaSvc = app(ChequePlantillaService::class);
        $pBanco = $plantillaSvc->guardar(['nombre' => 'Por Banco', 'modo' => 'COORDENADAS', 'banco_id' => $banco->id]);
        $pCuenta = $plantillaSvc->guardar(['nombre' => 'Por Cuenta', 'modo' => 'COORDENADAS', 'banco_id' => $banco->id, 'cuenta_bancaria_id' => $cuenta->id]);

        $this->assertEquals($pCuenta->id, $plantillaSvc->resolverParaCheque($cuenta->id, $banco->id, $this->sucursal->id, 'COORDENADAS')->id);
        $this->assertEquals($pBanco->id, $plantillaSvc->resolverParaCheque(99999, $banco->id, $this->sucursal->id, 'COORDENADAS')->id);

        $cliente = Cliente::create([
            'nombres' => 'Ana',
            'apellidos' => 'Lopez',
            'dpi' => '9988776655443',
            'telefono' => '55551111',
            'direccion' => 'Zona 1',
            'estado' => 'activo',
            'fecha_nacimiento' => '1992-01-01',
            'genero' => 'femenino',
            'nit' => 'CF',
            'estado_civil' => 'soltero',
            'profesion' => 'Comerciante',
            'municipio' => 'Guatemala',
            'tipo_cliente' => 'regular',
        ]);

        $credito = CreditoPrendario::create([
            'numero_credito' => 'CP-REP-01',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $this->sucursal->id,
            'estado' => 'vigente',
            'fecha_solicitud' => now()->toDateString(),
            'fecha_aprobacion' => now()->toDateString(),
            'fecha_desembolso' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'monto_solicitado' => 1500,
            'monto_aprobado' => 1500,
            'monto_desembolsado' => 1500,
            'capital_pendiente' => 1500,
            'tasa_interes' => 10,
            'tipo_interes' => 'mensual',
            'plazo_dias' => 30,
            'numero_cuotas' => 1,
            'monto_cuota' => 1650,
        ]);

        $chequeOrig = BancoMovimiento::create([
            'cuenta_bancaria_id' => $cuenta->id,
            'sucursal_id' => $this->sucursal->id,
            'tipo' => 'CHEQUE',
            'numero_documento' => '100',
            'fecha' => now()->toDateString(),
            'fecha_contable' => now()->toDateString(),
            'beneficiario' => 'Ana Lopez',
            'concepto' => 'Desembolso crédito CP-REP-01',
            'monto' => 1500.00,
            'estado' => 'EMITIDO',
            'emitido' => 1,
            'conciliado' => false,
            'credito_prendario_id' => $credito->id,
            'usuario_id' => $this->admin->id,
        ]);

        $res = app(BancoOperacionService::class)->reponerChequeDanado($chequeOrig->id, 'Hoja manchada', '101', $this->admin->id);

        $this->assertEquals('ANULADO', $res['cheque_anulado']->estado);
        $this->assertEquals(2, (int) $res['cheque_anulado']->emitido);
        $this->assertEquals('101', $res['cheque_nuevo']->numero_documento);
        $this->assertEquals($chequeOrig->id, (int) $res['cheque_nuevo']->cheque_reemplazado_id);
        $this->assertEquals('vigente', $credito->fresh()->estado);
    }
}
