<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use App\Models\CreditoPrendario;
use App\Models\PlanInteresCategoria;
use App\Services\Creditos\CreditEngineResolver;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MotorCreditosFase1Test extends TestCase
{
    public function test_decimal_aritmetica_exacta_y_sin_deriva_float(): void
    {
        $a = Decimal::of('0.1');
        $b = Decimal::of('0.2');
        $this->assertSame('0.30', $a->add($b)->toString(2));
        $this->assertSame('0.02', $a->mul($b)->toString(2));
        $this->assertSame('33.33', Decimal::of('100')->div('3')->toString(2));
        $this->assertSame('121.00', Decimal::of('1.1')->pow(2)->mul('100')->toString(2));
        $this->assertSame('127625.03', Decimal::of('127625.025')->toString(2));
    }

    public function test_decimal_half_up_vs_half_even_y_round_to_step(): void
    {
        $this->assertSame('2.35', Decimal::of('2.345')->round(2, Decimal::ROUND_HALF_UP)->toString(2));
        $this->assertSame('2.34', Decimal::of('2.345')->round(2, Decimal::ROUND_HALF_EVEN)->toString(2));
        $this->assertSame('2.36', Decimal::of('2.355')->round(2, Decimal::ROUND_HALF_EVEN)->toString(2));

        // Redondeo comercial a pasos (0.01, 0.10, 0.50, 1.00)
        $this->assertSame('123.46', Decimal::of('123.456')->roundToStep(Decimal::of('0.01'))->toString(2));
        $this->assertSame('123.50', Decimal::of('123.46')->roundToStep(Decimal::of('0.10'))->toString(2));
        $this->assertSame('123.50', Decimal::of('123.30')->roundToStep(Decimal::of('0.50'))->toString(2));
        $this->assertSame('124.00', Decimal::of('123.50')->roundToStep(Decimal::of('1.00'))->toString(2));
    }

    public function test_decimal_division_por_cero_lanza_excepcion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Decimal::of('100')->div('0');
    }

    public function test_caso_1_anclaje_fin_de_mes_y_anio_bisiesto(): void
    {
        $calc = new CalculadorFechas();
        $base = CarbonImmutable::parse('2026-01-31');

        $serie = $calc->generarSerieFechas($base, '1M', 5, CalendarioConfig::vacio(), anclarFinMes: true, ajustarInhabiles: false);

        $this->assertSame('2026-01-31', $serie[0]['ajustada']->toDateString());
        $this->assertSame('2026-02-28', $serie[1]['ajustada']->toDateString());
        $this->assertSame('2026-03-31', $serie[2]['ajustada']->toDateString());
        $this->assertSame('2026-04-30', $serie[3]['ajustada']->toDateString());
        $this->assertSame('2026-05-31', $serie[4]['ajustada']->toDateString());

        // Año bisiesto 2028
        $serieBisiesto = $calc->generarSerieFechas(
            CarbonImmutable::parse('2028-01-31'),
            '1M',
            3,
            CalendarioConfig::vacio(),
            anclarFinMes: true,
        );
        $this->assertSame('2028-01-31', $serieBisiesto[0]['ajustada']->toDateString());
        $this->assertSame('2028-02-29', $serieBisiesto[1]['ajustada']->toDateString());
        $this->assertSame('2028-03-31', $serieBisiesto[2]['ajustada']->toDateString());
    }

    public function test_caso_2_ajuste_inhabiles_y_feriados_sin_deriva_acumulada(): void
    {
        $calc = new CalculadorFechas();
        // Domingo (7) no laboral, se ajusta al lunes (1). Feriado lunes 2026-02-02 para probar consecutivos.
        $calendario = new CalendarioConfig(
            diasSemana: [
                7 => ['es_laboral' => false, 'cuenta_para_mora' => false, 'dia_ajuste' => 1],
            ],
            feriados: [
                ['fecha' => '2026-02-02', 'recurrente_anual' => false],
                ['fecha' => '2026-01-01', 'recurrente_anual' => true],
            ],
        );

        // 2026-02-01 es domingo; 2026-02-02 es feriado -> se ajusta al martes 2026-02-03,
        // pero la cuota 2 debe seguir anclada al 2026-03-01 (domingo -> 2026-03-02), NO desplazarse al 03!
        $serie = $calc->generarSerieFechas(
            CarbonImmutable::parse('2026-02-01'),
            '1M',
            3,
            $calendario,
            anclarFinMes: true,
            ajustarInhabiles: true,
        );

        $this->assertSame('2026-02-01', $serie[0]['teorica']->toDateString());
        $this->assertSame('2026-02-03', $serie[0]['ajustada']->toDateString());

        $this->assertSame('2026-03-01', $serie[1]['teorica']->toDateString());
        $this->assertSame('2026-03-02', $serie[1]['ajustada']->toDateString());

        $this->assertSame('2026-04-01', $serie[2]['teorica']->toDateString());
        $this->assertSame('2026-04-01', $serie[2]['ajustada']->toDateString());
    }

    public function test_caso_2_guarda_anti_bucle_cuando_todos_los_dias_son_inhabiles(): void
    {
        $calc = new CalculadorFechas();
        $todosInhabiles = [];
        for ($d = 1; $d <= 7; $d++) {
            $todosInhabiles[$d] = ['es_laboral' => false, 'cuenta_para_mora' => false, 'dia_ajuste' => null];
        }
        $calendario = new CalendarioConfig($todosInhabiles, []);

        $ajustada = $calc->ajustarDiaInhabil(CarbonImmutable::parse('2026-05-01'), $calendario);
        // Termina por guarda anti-bucle en <= 31 días
        $this->assertSame('2026-06-01', $ajustada->toDateString());
    }

    public function test_caso_3_mora_solo_habiles_vigente_y_corrido_post_vencimiento_final(): void
    {
        $calc = new CalculadorFechas();
        // Sábado y domingo no cuentan para mora, más feriado lunes 2026-05-04
        $calendario = new CalendarioConfig(
            diasSemana: [
                6 => ['es_laboral' => false, 'cuenta_para_mora' => false, 'dia_ajuste' => null],
                7 => ['es_laboral' => false, 'cuenta_para_mora' => false, 'dia_ajuste' => null],
            ],
            feriados: [
                ['fecha' => '2026-05-04', 'recurrente_anual' => false],
            ],
        );

        $vencCuota = CarbonImmutable::parse('2026-05-01'); // viernes
        $vencCredito = CarbonImmutable::parse('2026-07-01');

        // Corte martes 2026-05-05 (<= vencCredito): sáb 2, dom 3, lun 4(feriado) NO cuentan -> solo 1 día (mar 5)
        $diasVigente = $calc->calcularDiasAtrasoMora(
            $vencCuota,
            CarbonImmutable::parse('2026-05-05'),
            $vencCredito,
            $calendario,
            soloHabilesMientrasVigente: true,
        );
        $this->assertSame(1, $diasVigente);

        // Corte jueves 2026-07-02 (> vencCredito): cambia automático a calendario corrido -> 62 días exactos
        $diasPostVencimiento = $calc->calcularDiasAtrasoMora(
            $vencCuota,
            CarbonImmutable::parse('2026-07-02'),
            $vencCredito,
            $calendario,
            soloHabilesMientrasVigente: true,
        );
        $this->assertSame(62, $diasPostVencimiento);

        // Corte antes o igual al vencimiento de cuota -> 0
        $this->assertSame(0, $calc->calcularDiasAtrasoMora(
            $vencCuota,
            $vencCuota,
            $vencCredito,
            $calendario,
            soloHabilesMientrasVigente: true,
        ));
    }

    public function test_caso_11_doble_semantica_dias_gracia_en_dto(): void
    {
        $cuotaEnGracia = new DatosCuotaMoraDTO(1, 1, CarbonImmutable::parse('2026-05-01'), 5, Decimal::of('100'), Decimal::zero(), Decimal::zero());
        $this->assertSame(0, $cuotaEnGracia->getDiasMoraAplicables(5, true));
        $this->assertSame(0, $cuotaEnGracia->getDiasMoraAplicables(5, false));

        $cuotaFueraGracia = new DatosCuotaMoraDTO(1, 1, CarbonImmutable::parse('2026-05-01'), 8, Decimal::of('100'), Decimal::zero(), Decimal::zero());
        $this->assertSame(8, $cuotaFueraGracia->getDiasMoraAplicables(5, true));
        $this->assertSame(3, $cuotaFueraGracia->getDiasMoraAplicables(5, false));
    }

    public function test_credit_engine_resolver_mantiene_clasico_e_inmutabilidad_snapshot(): void
    {
        $resolver = new CreditEngineResolver();

        // Plan clásico sin reglas_motor_json
        $planClasico = new PlanInteresCategoria();
        $planClasico->reglas_motor_json = null;
        $this->assertNull($resolver->construirSnapshotParaDesembolso($planClasico));

        $creditoClasico = new CreditoPrendario();
        $creditoClasico->reglas_calculo_json = null;
        $this->assertFalse($resolver->usaMotorUniversal($creditoClasico));
        $this->assertSame(ProductoConfig::MOTOR_CLASICO, $resolver->resolverConfig($creditoClasico)->motor_version);

        // Plan universal_v1
        $planUniversal = new PlanInteresCategoria();
        $planUniversal->reglas_motor_json = [
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FRANC',
            'periodicidad' => '1M',
            'dias_calculo' => 360,
            'anclar_fin_mes' => true,
        ];

        $snapshot = $resolver->construirSnapshotParaDesembolso($planUniversal);
        $this->assertNotNull($snapshot);
        $this->assertSame(ProductoConfig::SCHEMA_VERSION, $snapshot['schema_version']);
        $this->assertSame('universal_v1', $snapshot['motor_version']);
        $this->assertSame('FRANC', $snapshot['tipo_amortizacion']);

        // Congelar en el crédito y luego modificar el plan: el snapshot del crédito NO cambia
        $creditoUniversal = new CreditoPrendario();
        $creditoUniversal->reglas_calculo_json = $snapshot;

        $planUniversal->reglas_motor_json = [
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'GERMA',
            'dias_calculo' => 365,
        ];

        $this->assertTrue($resolver->usaMotorUniversal($creditoUniversal));
        $this->assertSame('FRANC', $resolver->resolverConfig($creditoUniversal)->tipo_amortizacion);
        $this->assertSame(360, $resolver->resolverConfig($creditoUniversal)->dias_calculo);
    }
}
