<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Creditos\Motor\Amortizacion\AmortizationStrategyFactory;
use App\Domain\Creditos\Motor\Amortizacion\EscalonadaBloquesAdapter;
use App\Domain\Creditos\Motor\Amortizacion\RedondeoComercialCuota;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\DTOs\GastoConfig;
use App\Domain\Creditos\Motor\Gastos\FeeStrategy;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class MotorCreditosFase2Test extends TestCase
{
    /**
     * @param CuotaPlan[] $cuotas
     */
    private function sumarCapital(array $cuotas): string
    {
        $total = Decimal::zero();
        foreach ($cuotas as $cuota) {
            $total = $total->add($cuota->capital_pactado);
        }
        return $total->toString(2);
    }

    public function test_caso_4_franc_convergente_con_dias_reales_y_anclaje_fin_mes(): void
    {
        $config = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FRANC',
            'periodicidad' => '1M',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 365,
            'anclar_fin_mes' => true,
        ]);

        $strategy = AmortizationStrategyFactory::crear('FRANC');
        $cuotas = $strategy->generar(
            $config,
            Decimal::of('10000.00'),
            6,
            CarbonImmutable::parse('2025-12-31'),
            CarbonImmutable::parse('2026-01-31'),
            Decimal::of('24.00'),
            CalendarioConfig::vacio(),
        );

        $this->assertCount(6, $cuotas);
        $this->assertSame('10000.00', $this->sumarCapital($cuotas));

        // Fechas ancladas fin de mes (Caso #1 + Caso #4)
        $this->assertSame('2026-01-31', $cuotas[0]->fecha_vencimiento->toDateString());
        $this->assertSame('2026-02-28', $cuotas[1]->fecha_vencimiento->toDateString());
        $this->assertSame('2026-03-31', $cuotas[2]->fecha_vencimiento->toDateString());
        $this->assertSame('2026-04-30', $cuotas[3]->fecha_vencimiento->toDateString());
        $this->assertSame('2026-05-31', $cuotas[4]->fecha_vencimiento->toDateString());
        $this->assertSame('2026-06-30', $cuotas[5]->fecha_vencimiento->toDateString());

        // Cuotas 1..5 niveladas (capital + interés prácticamente idénticos)
        $totales = array_map(
            static fn (CuotaPlan $c): string => $c->capital_pactado->add($c->interes_pactado)->toString(2),
            array_slice($cuotas, 0, 5),
        );
        $this->assertCount(1, array_unique($totales), 'Las cuotas 1..5 deben estar niveladas.');

        // Interés decrece conforme baja el saldo
        $this->assertTrue($cuotas[0]->interes_pactado->gt($cuotas[5]->interes_pactado));
    }

    public function test_caso_4_franc_tasa_cero_no_divide_por_cero(): void
    {
        $config = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FRANC',
            'periodicidad' => '1M',
            'tipo_tasa' => 'ANUAL',
        ]);

        $cuotas = AmortizationStrategyFactory::crear('FRANC')->generar(
            $config,
            Decimal::of('1000.00'),
            3,
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-02-01'),
            Decimal::of('0'),
            CalendarioConfig::vacio(),
        );

        $this->assertSame('1000.00', $this->sumarCapital($cuotas));
        $this->assertSame('333.33', $cuotas[0]->capital_pactado->toString(2));
        $this->assertSame('333.34', $cuotas[2]->capital_pactado->toString(2));
        $this->assertSame('0.00', $cuotas[0]->interes_pactado->toString(2));
    }

    public function test_caso_5_redondeo_comercial_nunca_toca_capital(): void
    {
        $red = new RedondeoComercialCuota();

        // Con gastos: 123.43 redondeado a Q1.00 = 123.00 (ajuste -0.43 absorbido en gastos)
        $conGastosDown = $red->aplicar(
            Decimal::of('100.00'),
            Decimal::of('20.00'),
            Decimal::of('3.43'),
            Decimal::of('1.00'),
        );
        $this->assertSame('100.00', $conGastosDown['capital']->toString(2));
        $this->assertSame('20.00', $conGastosDown['interes']->toString(2));
        $this->assertSame('3.00', $conGastosDown['gastos']->toString(2));
        $this->assertSame('123.00', $conGastosDown['cuota']->toString(2));

        // Con gastos: 123.57 redondeado a Q1.00 = 124.00 (ajuste +0.43 absorbido en gastos)
        $conGastos = $red->aplicar(
            Decimal::of('100.00'),
            Decimal::of('20.00'),
            Decimal::of('3.57'),
            Decimal::of('1.00'),
        );
        $this->assertSame('100.00', $conGastos['capital']->toString(2));
        $this->assertSame('20.00', $conGastos['interes']->toString(2));
        $this->assertSame('4.00', $conGastos['gastos']->toString(2));
        $this->assertSame('124.00', $conGastos['cuota']->toString(2));

        // Sin gastos: redondeo a Q0.50 se absorbe en interés
        $sinGastos = $red->aplicar(
            Decimal::of('100.00'),
            Decimal::of('20.17'),
            Decimal::zero(),
            Decimal::of('0.50'),
        );
        $this->assertSame('100.00', $sinGastos['capital']->toString(2));
        $this->assertSame('20.00', $sinGastos['interes']->toString(2));
        $this->assertSame('0.00', $sinGastos['gastos']->toString(2));
        $this->assertSame('120.00', $sinGastos['cuota']->toString(2));

        // Redondeo a Q0.10
        $decima = $red->aplicar(
            Decimal::of('100.00'),
            Decimal::of('20.14'),
            Decimal::zero(),
            Decimal::of('0.10'),
        );
        $this->assertSame('100.00', $decima['capital']->toString(2));
        $this->assertSame('20.10', $decima['interes']->toString(2));
        $this->assertSame('120.10', $decima['cuota']->toString(2));
    }

    public function test_caso_6_flat_semanal_dias_corridos_cuota_1_y_peripagcap(): void
    {
        // Desembolso miércoles 2026-01-07, primer pago viernes 2026-01-16 (9 días -> +2 días excedentes)
        // Monto 3650, tasa 36.5% anual, base 365 => tasa diaria exacta = 0.001 => Q3.65/día
        // Cuota 1 (9 días) = 25.55 + 7.30 = 32.85; Cuotas 2..4 (7 días) = 25.55
        $config = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FLAT',
            'periodicidad' => '7D',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 365,
            'dias_corridos' => true,
            'peripagcap' => 1,
            'afecta_interes' => false,
        ]);

        $cuotas = AmortizationStrategyFactory::crear('FLAT')->generar(
            $config,
            Decimal::of('3650.00'),
            4,
            CarbonImmutable::parse('2026-01-07'),
            CarbonImmutable::parse('2026-01-16'),
            Decimal::of('36.50'),
            CalendarioConfig::vacio(),
        );

        $this->assertSame('3650.00', $this->sumarCapital($cuotas));
        $this->assertSame('32.85', $cuotas[0]->interes_pactado->toString(2));
        $this->assertSame('25.55', $cuotas[1]->interes_pactado->toString(2));
        $this->assertSame('25.55', $cuotas[2]->interes_pactado->toString(2));
        $this->assertSame('25.55', $cuotas[3]->interes_pactado->toString(2));

        // peripagcap = 2 con afecta_interes = true vs false
        $configConAfecta = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FLAT',
            'periodicidad' => '1M',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 360,
            'peripagcap' => 2,
            'afecta_interes' => true,
        ]);
        $cuotasAfecta = AmortizationStrategyFactory::crear('FLAT')->generar(
            $configConAfecta,
            Decimal::of('1000.00'),
            4,
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-02-01'),
            Decimal::of('12.00'),
            CalendarioConfig::vacio(),
        );

        $this->assertSame('1000.00', $this->sumarCapital($cuotasAfecta));
        $this->assertSame('0.00', $cuotasAfecta[0]->capital_pactado->toString(2));
        $this->assertSame('500.00', $cuotasAfecta[1]->capital_pactado->toString(2));
        $this->assertSame('0.00', $cuotasAfecta[2]->capital_pactado->toString(2));
        $this->assertSame('500.00', $cuotasAfecta[3]->capital_pactado->toString(2));
        $this->assertSame('10.00', $cuotasAfecta[0]->interes_pactado->toString(2));
        $this->assertSame('5.00', $cuotasAfecta[2]->interes_pactado->toString(2));
    }

    public function test_caso_7_fee_strategy_distribucion_parcial_y_6_bases(): void
    {
        $fee = new FeeStrategy();
        $cuotasBase = [];
        for ($i = 0; $i < 6; $i++) {
            $cuotasBase[] = [
                'capital' => Decimal::of('200.00'),
                'interes' => Decimal::of('50.00'),
            ];
        }

        // distribucion_cuotas = 3 en plan de 6 cuotas con VALOR_AVALUO (5% de 2000 = 100.00 -> 33.33, 33.33, 33.34, 0, 0, 0)
        $resAvaluo = $fee->calcularPorCuota(
            [GastoConfig::fromArray([
                'nombre' => 'Almacenaje',
                'tipo_cobro' => 'PORCENTAJE',
                'base_calculo' => FeeStrategy::BASE_VALOR_AVALUO,
                'valor' => '5',
                'distribucion_cuotas' => 3,
            ])],
            $cuotasBase,
            Decimal::of('1200.00'),
            Decimal::of('2000.00'),
            180,
            360,
        );
        $this->assertSame('33.33', $resAvaluo[0]['total']->toString(2));
        $this->assertSame('33.33', $resAvaluo[1]['total']->toString(2));
        $this->assertSame('33.34', $resAvaluo[2]['total']->toString(2));
        $this->assertSame('0.00', $resAvaluo[3]['total']->toString(2));
        $this->assertSame('0.00', $resAvaluo[5]['total']->toString(2));

        // Las otras 5 bases exactas al centavo
        $resCap = $fee->calcularPorCuota(
            [GastoConfig::fromArray(['nombre' => 'Seguro', 'tipo_cobro' => 'PORCENTAJE', 'base_calculo' => FeeStrategy::BASE_CAPITAL_CUOTA, 'valor' => '2'])],
            $cuotasBase, Decimal::of('1200.00'), Decimal::of('2000.00'), 180, 360,
        );
        $this->assertSame('4.00', $resCap[0]['total']->toString(2));

        $resInt = $fee->calcularPorCuota(
            [GastoConfig::fromArray(['nombre' => 'IVA Int', 'tipo_cobro' => 'PORCENTAJE', 'base_calculo' => FeeStrategy::BASE_INTERES_CUOTA, 'valor' => '12'])],
            $cuotasBase, Decimal::of('1200.00'), Decimal::of('2000.00'), 180, 360,
        );
        $this->assertSame('6.00', $resInt[0]['total']->toString(2));

        $resCapInt = $fee->calcularPorCuota(
            [GastoConfig::fromArray(['nombre' => 'Comisión', 'tipo_cobro' => 'PORCENTAJE', 'base_calculo' => FeeStrategy::BASE_CAPITAL_MAS_INTERES, 'valor' => '10'])],
            $cuotasBase, Decimal::of('1200.00'), Decimal::of('2000.00'), 180, 360,
        );
        $this->assertSame('25.00', $resCapInt[0]['total']->toString(2));

        // MONTO_ANUALIZADO: 1200 * 6% * (180/360) = 36.00 / 6 cuotas = 6.00
        $resAnual = $fee->calcularPorCuota(
            [GastoConfig::fromArray(['nombre' => 'Seguro Anual', 'tipo_cobro' => 'PORCENTAJE', 'base_calculo' => FeeStrategy::BASE_MONTO_ANUALIZADO, 'valor' => '6'])],
            $cuotasBase, Decimal::of('1200.00'), Decimal::of('2000.00'), 180, 360,
        );
        $this->assertSame('6.00', $resAnual[0]['total']->toString(2));
        $this->assertSame('6.00', $resAnual[5]['total']->toString(2));

        // MONTO_DIVIDIDO: 1200 * 1% = 12.00 / 6 = 2.00
        $resDiv = $fee->calcularPorCuota(
            [GastoConfig::fromArray(['nombre' => 'Papelería', 'tipo_cobro' => 'PORCENTAJE', 'base_calculo' => FeeStrategy::BASE_MONTO_DIVIDIDO, 'valor' => '1'])],
            $cuotasBase, Decimal::of('1200.00'), Decimal::of('2000.00'), 180, 360,
        );
        $this->assertSame('2.00', $resDiv[0]['total']->toString(2));
    }

    public function test_germa_amer_directa_y_escalonada_bloques(): void
    {
        $cal = CalendarioConfig::vacio();

        // GERMA: capital constante, interés decreciente
        $cfgGerma = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'GERMA', 'periodicidad' => '1M', 'tipo_tasa' => 'ANUAL', 'dias_calculo' => 360]);
        $germa = AmortizationStrategyFactory::crear('GERMA')->generar(
            $cfgGerma, Decimal::of('1000.00'), 4, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'), Decimal::of('12.00'), $cal,
        );
        $this->assertSame('1000.00', $this->sumarCapital($germa));
        $this->assertSame('250.00', $germa[0]->capital_pactado->toString(2));
        $this->assertTrue($germa[0]->interes_pactado->gt($germa[3]->interes_pactado));

        // AMER (Bullet): capital solo al final
        $cfgAmer = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'AMER', 'periodicidad' => '1M', 'tipo_tasa' => 'ANUAL', 'dias_calculo' => 360]);
        $amer = AmortizationStrategyFactory::crear('AMER')->generar(
            $cfgAmer, Decimal::of('1000.00'), 3, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'), Decimal::of('12.00'), $cal,
        );
        $this->assertSame('0.00', $amer[0]->capital_pactado->toString(2));
        $this->assertSame('0.00', $amer[1]->capital_pactado->toString(2));
        $this->assertSame('1000.00', $amer[2]->capital_pactado->toString(2));
        $this->assertSame('1000.00', $this->sumarCapital($amer));

        // DIRECTA_PERIODO: preserva 15% directo por cuota
        $cfgDir = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'DIRECTA_PERIODO', 'periodicidad' => '1M', 'tipo_tasa' => 'MENSUAL']);
        $dir = AmortizationStrategyFactory::crear('DIRECTA_PERIODO')->generar(
            $cfgDir, Decimal::of('1000.00'), 3, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-02-01'), Decimal::of('15.00'), $cal,
        );
        $this->assertSame('1000.00', $this->sumarCapital($dir));
        $this->assertSame('150.00', $dir[0]->interes_pactado->toString(2));
        $this->assertSame('150.00', $dir[2]->interes_pactado->toString(2));

        // ESCALONADA_BLOQUES: día 5 = 1 bloque, día 15 = 3 bloques, día 31 = diario post-28
        $esc = new EscalonadaBloquesAdapter();
        $d5 = $esc->calcularInteresPorDias(Decimal::of('1000.00'), Decimal::of('2.80'), 5);
        $this->assertSame(1, $d5['bloques']);
        $this->assertSame(0, $d5['dias_vencidos']);
        $this->assertSame('28.00', $d5['interes']->toString(2));

        $d15 = $esc->calcularInteresPorDias(Decimal::of('1000.00'), Decimal::of('2.80'), 15);
        $this->assertSame(3, $d15['bloques']);
        $this->assertSame('84.00', $d15['interes']->toString(2));

        $d31 = $esc->calcularInteresPorDias(Decimal::of('1000.00'), Decimal::of('2.80'), 31);
        $this->assertSame(5, $d31['bloques']);
        $this->assertSame(3, $d31['dias_vencidos']);
        $this->assertSame('124.00', $d31['interes']->toString(2));
    }
}
