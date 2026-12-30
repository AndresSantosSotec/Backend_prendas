<?php

namespace Tests\Feature;

use App\Jobs\RecalcularCarteraYMoraJob;
use App\Models\CategoriaProducto;
use App\Models\Cliente;
use App\Models\CreditoAtributo;
use App\Models\CreditoPlanPago;
use App\Models\CreditoPrendario;
use App\Models\PlanInteresCategoria;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Creditos\CreditEngineResolver;
use App\Services\MoraService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MotorCasosBordeTest extends TestCase
{
    use RefreshDatabase;

    private function crearContextoBase(): array
    {
        $sucursal = Sucursal::create([
            'codigo' => 'SUC-MOTOR',
            'nombre' => 'Sucursal Motor',
            'direccion' => 'Zona 1',
            'telefono' => '22223333',
            'activa' => true,
        ]);

        $cliente = Cliente::create([
            'nombres' => 'Ana',
            'apellidos' => 'Motor',
            'dpi' => '9876543210101',
            'telefono' => '55551234',
            'direccion' => 'Ciudad',
            'estado' => 'activo',
            'fecha_nacimiento' => '1992-05-10',
            'genero' => 'femenino',
            'nit' => 'CF',
            'estado_civil' => 'soltero',
            'profesion' => 'Comerciante',
            'municipio' => 'Guatemala',
            'tipo_cliente' => 'regular',
        ]);

        $categoria = CategoriaProducto::create([
            'codigo' => 'CAT-MOT',
            'nombre' => 'Categoría Motor',
            'activa' => true,
        ]);

        return [$sucursal, $cliente, $categoria];
    }

    public function test_snapshot_inmutable_en_bd_no_cambia_al_editar_plan_y_convive_con_clasico(): void
    {
        [$sucursal, $cliente, $categoria] = $this->crearContextoBase();
        $resolver = app(CreditEngineResolver::class);

        $planClasico = PlanInteresCategoria::create([
            'categoria_producto_id' => $categoria->id,
            'nombre' => 'Plan Clásico',
            'codigo' => 'PL-CLAS-1',
            'tipo_periodo' => 'mensual',
            'plazo_numero' => 1,
            'plazo_unidad' => 'meses',
            'plazo_dias_total' => 30,
            'tasa_interes' => 15,
            'tasa_almacenaje' => 0,
            'tasa_moratorios' => 0,
            'porcentaje_prestamo' => 70,
            'activo' => true,
            'es_default' => false,
            'orden' => 1,
            'reglas_motor_json' => null,
        ]);

        $planUniversal = PlanInteresCategoria::create([
            'categoria_producto_id' => $categoria->id,
            'nombre' => 'Plan Universal FRANC',
            'codigo' => 'PL-UNI-1',
            'tipo_periodo' => 'mensual',
            'plazo_numero' => 6,
            'plazo_unidad' => 'meses',
            'plazo_dias_total' => 180,
            'tasa_interes' => 24,
            'tasa_almacenaje' => 0,
            'tasa_moratorios' => 18,
            'porcentaje_prestamo' => 70,
            'activo' => true,
            'es_default' => false,
            'orden' => 2,
            'reglas_motor_json' => [
                'motor_version' => 'universal_v1',
                'tipo_amortizacion' => 'FRANC',
                'periodicidad' => '1M',
                'tipo_tasa' => 'ANUAL',
                'dias_calculo' => 360,
                'anclar_fin_mes' => true,
            ],
        ]);

        $this->assertNull($resolver->construirSnapshotParaDesembolso($planClasico));

        $creditoClasico = CreditoPrendario::create([
            'numero_credito' => 'CRED-CLAS-001',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $sucursal->id,
            'plan_interes_id' => $planClasico->id,
            'estado' => 'vigente',
            'fecha_solicitud' => '2026-01-01',
            'fecha_desembolso' => '2026-01-01',
            'fecha_vencimiento' => '2026-02-01',
            'monto_solicitado' => 1000,
            'monto_aprobado' => 1000,
            'monto_desembolsado' => 1000,
            'valor_tasacion' => 1500,
            'capital_pendiente' => 1000,
            'capital_pagado' => 0,
            'tasa_interes' => 15,
            'plazo_dias' => 30,
            'numero_cuotas' => 1,
            'monto_cuota' => 1150,
            'reglas_calculo_json' => null,
        ]);

        $snapshot = $resolver->construirSnapshotParaDesembolso($planUniversal);
        $this->assertNotNull($snapshot);

        $creditoUniversal = CreditoPrendario::create([
            'numero_credito' => 'CRED-UNI-001',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $sucursal->id,
            'plan_interes_id' => $planUniversal->id,
            'estado' => 'vigente',
            'fecha_solicitud' => '2026-01-01',
            'fecha_desembolso' => '2026-01-01',
            'fecha_vencimiento' => '2026-07-01',
            'monto_solicitado' => 10000,
            'monto_aprobado' => 10000,
            'monto_desembolsado' => 10000,
            'valor_tasacion' => 15000,
            'capital_pendiente' => 10000,
            'capital_pagado' => 0,
            'tasa_interes' => 24,
            'plazo_dias' => 180,
            'numero_cuotas' => 6,
            'monto_cuota' => 1785,
            'reglas_calculo_json' => $snapshot,
        ]);

        // Editar el plan en BD después del desembolso
        $planUniversal->update([
            'reglas_motor_json' => [
                'motor_version' => 'universal_v1',
                'tipo_amortizacion' => 'GERMA',
                'dias_calculo' => 365,
            ],
        ]);

        $this->assertFalse($resolver->usaMotorUniversal($creditoClasico->fresh()));
        $this->assertTrue($resolver->usaMotorUniversal($creditoUniversal->fresh()));
        $cfgCongelada = $resolver->resolverConfig($creditoUniversal->fresh());
        $this->assertSame('FRANC', $cfgCongelada->tipo_amortizacion);
        $this->assertSame(360, $cfgCongelada->dias_calculo);
    }

    public function test_endpoints_calendario_feriados_y_simulador_fecha_futura_deterministico(): void
    {
        [$sucursal] = $this->crearContextoBase();

        $user = User::create([
            'name' => 'Super Admin Motor',
            'username' => 'super_motor_test',
            'email' => 'super_motor@test.local',
            'password' => bcrypt('Secret123!'),
            'rol' => 'superadmin',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);
        Sanctum::actingAs($user);

        // Guardar domingo no laboral y no mora
        $this->putJson('/api/v1/motor-creditos/calendario-laboral', [
            'sucursal_id' => null,
            'dias' => [
                [
                    'dia_semana' => 7,
                    'es_laboral' => false,
                    'cuenta_para_mora' => false,
                    'dia_ajuste' => 1,
                ],
            ],
        ])->assertOk();

        // Crear feriado recurrente
        $crearRes = $this->postJson('/api/v1/motor-creditos/feriados', [
            'sucursal_id' => null,
            'fecha' => '2026-09-15',
            'descripcion' => 'Independencia de Guatemala',
            'recurrente_anual' => true,
        ])->assertStatus(201);

        $feriadoId = $crearRes->json('data.id');
        $this->assertNotNull($feriadoId);

        // Leer calendario
        $calRes = $this->getJson('/api/v1/motor-creditos/calendario')->assertOk();
        $domingo = collect($calRes->json('data.dias'))->firstWhere('dia_semana', 7);
        $this->assertFalse($domingo['es_laboral']);
        $this->assertFalse($domingo['cuenta_para_mora']);
        $this->assertSame(1, $domingo['dia_ajuste']);
        $this->assertCount(1, $calRes->json('data.feriados'));

        // Eliminar feriado
        $this->deleteJson("/api/v1/motor-creditos/feriados/{$feriadoId}")->assertOk();

        // Simulador determinístico a fecha futura (en gracia vs fuera de gracia)
        $payloadBase = [
            'monto' => 3650,
            'tasa_interes' => 36.5,
            'num_cuotas' => 3,
            'fecha_desembolso' => '2026-01-01',
            'fecha_primer_pago' => '2026-02-01',
            'reglas_motor_json' => [
                'motor_version' => 'universal_v1',
                'tipo_amortizacion' => 'FRANC',
                'periodicidad' => '1M',
                'tipo_tasa' => 'ANUAL',
                'dias_calculo' => 365,
                'modo_devengo_interes' => 'TIEMPO_REAL_DIARIO',
                'dias_gracia' => 5,
                'gracia_aplica_a_interes' => true,
            ],
        ];

        $enGracia = $this->postJson('/api/v1/motor-creditos/simular-fecha-corte', array_merge($payloadBase, [
            'fecha_corte_futura' => '2026-01-06',
        ]))->assertOk();
        $this->assertTrue($enGracia->json('data.resumen_corte.en_gracia'));
        $this->assertSame('0.00', $enGracia->json('data.resumen_corte.interes_devengado'));

        $fuera1 = $this->postJson('/api/v1/motor-creditos/simular-fecha-corte', array_merge($payloadBase, [
            'fecha_corte_futura' => '2026-01-07',
        ]))->assertOk();
        $fuera2 = $this->postJson('/api/v1/motor-creditos/simular-fecha-corte', array_merge($payloadBase, [
            'fecha_corte_futura' => '2026-01-07',
        ]))->assertOk();

        $this->assertFalse($fuera1->json('data.resumen_corte.en_gracia'));
        $this->assertSame('21.90', $fuera1->json('data.resumen_corte.interes_devengado'));
        $this->assertSame(
            $fuera1->json('data.resumen_corte.total_a_pagar'),
            $fuera2->json('data.resumen_corte.total_a_pagar'),
        );
    }

    public function test_recalcular_cartera_y_mora_job_protege_estados_legales_y_actualiza_universal(): void
    {
        [$sucursal, $cliente] = $this->crearContextoBase();

        $creditoRematado = CreditoPrendario::create([
            'numero_credito' => 'CRED-REM-001',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $sucursal->id,
            'estado' => 'rematado',
            'fecha_solicitud' => '2026-01-01',
            'fecha_desembolso' => '2026-01-01',
            'fecha_vencimiento' => '2026-02-01',
            'monto_solicitado' => 1000,
            'monto_aprobado' => 1000,
            'monto_desembolsado' => 1000,
            'valor_tasacion' => 1500,
            'capital_pendiente' => 1000,
            'capital_pagado' => 0,
            'mora_generada' => 0,
            'dias_mora' => 0,
            'tasa_interes' => 15,
            'plazo_dias' => 30,
            'numero_cuotas' => 1,
            'monto_cuota' => 1150,
            'reglas_calculo_json' => [
                'motor_version' => 'universal_v1',
                'tipo_amortizacion' => 'FRANC',
                'tipo_mora' => 1,
                'tipo_calculo_mora' => 1,
                'valor_mora' => '36.50',
                'dias_calculo' => 365,
            ],
        ]);

        $creditoVigente = CreditoPrendario::create([
            'numero_credito' => 'CRED-JOB-001',
            'cliente_id' => $cliente->id,
            'sucursal_id' => $sucursal->id,
            'estado' => 'vigente',
            'fecha_solicitud' => '2026-01-01',
            'fecha_desembolso' => '2026-01-01',
            'fecha_vencimiento' => '2026-06-01',
            'monto_solicitado' => 1000,
            'monto_aprobado' => 1000,
            'monto_desembolsado' => 1000,
            'valor_tasacion' => 1500,
            'capital_pendiente' => 1000,
            'capital_pagado' => 0,
            'mora_generada' => 0,
            'mora_pagada' => 0,
            'dias_mora' => 0,
            'tasa_interes' => 15,
            'plazo_dias' => 150,
            'numero_cuotas' => 1,
            'monto_cuota' => 1000,
            'reglas_calculo_json' => [
                'motor_version' => 'universal_v1',
                'tipo_amortizacion' => 'FRANC',
                'tipo_mora' => 1,
                'tipo_calculo_mora' => 1,
                'valor_mora' => '36.50',
                'dias_calculo' => 365,
            ],
        ]);

        CreditoPlanPago::create([
            'credito_prendario_id' => $creditoVigente->id,
            'numero_cuota' => 1,
            'fecha_vencimiento' => '2026-02-01',
            'estado' => 'pendiente',
            'capital_proyectado' => 1000,
            'interes_proyectado' => 0,
            'mora_proyectada' => 0,
            'otros_cargos_proyectados' => 0,
            'monto_cuota_proyectado' => 1000,
            'capital_pendiente' => 1000,
            'interes_pendiente' => 0,
            'mora_pendiente' => 0,
            'otros_cargos_pendientes' => 0,
            'monto_pendiente' => 1000,
            'saldo_capital_credito' => 1000,
            'dias_mora' => 0,
        ]);

        (new RecalcularCarteraYMoraJob('2026-02-11'))
            ->handle(app(MoraService::class), app(CreditEngineResolver::class));

        $rematadoFresh = $creditoRematado->fresh();
        $this->assertSame('rematado', $rematadoFresh->estado);
        $this->assertSame(0.0, (float) $rematadoFresh->mora_generada);
        $this->assertSame(0, (int) $rematadoFresh->dias_mora);

        $vigenteFresh = $creditoVigente->fresh();
        $this->assertSame('en_mora', $vigenteFresh->estado);
        $this->assertSame(10, (int) $vigenteFresh->dias_mora);
        // 1000 * 36.5% / 365 * 10 días = 10.00 exacto
        $this->assertSame(10.0, (float) $vigenteFresh->mora_generada);
        $this->assertSame('10.00', CreditoAtributo::obtener($vigenteFresh->id, CreditoAtributo::CLAVE_SALDO_MORA));
    }
}
