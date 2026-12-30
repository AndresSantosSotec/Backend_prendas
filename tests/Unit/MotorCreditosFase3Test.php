<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\Interes\InterestAccrualStrategy;
use App\Domain\Creditos\Motor\Mora\CalculadoraMoraEngine;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class MotorCreditosFase3Test extends TestCase
{
    private function estadoBase(
        string $saldoCapital = '3650.00',
        string $tasaInteres = '36.50',
        string $intPendiente = '0.00',
        ?string $fechaVencIntPend = null,
        ?string $fechaCorteInt = null,
        string $moraHistorica = '0.00',
    ): CreditoState {
        return new CreditoState(
            capital_desembolsado: Decimal::of('3650.00'),
            capital_pagado: Decimal::of('3650.00')->sub($saldoCapital),
            saldo_capital: Decimal::of($saldoCapital),
            valor_avaluo_total: Decimal::of('5000.00'),
            tasa_interes: Decimal::of($tasaInteres),
            fecha_desembolso: CarbonImmutable::parse('2026-01-01'),
            fecha_primer_pago: CarbonImmutable::parse('2026-02-01'),
            fecha_vencimiento: CarbonImmutable::parse('2026-06-01'),
            fecha_ultimo_pago: CarbonImmutable::parse('2026-01-01'),
            cuota_original: Decimal::of('700.00'),
            interes_pendiente: Decimal::of($intPendiente),
            fecha_venc_int_pendiente: $fechaVencIntPend ? CarbonImmutable::parse($fechaVencIntPend) : null,
            fecha_corte_interes: $fechaCorteInt ? CarbonImmutable::parse($fechaCorteInt) : null,
            mora_acumulada_historica: Decimal::of($moraHistorica),
        );
    }

    public function test_caso_8_gracia_sobre_interes_tiempo_real_sin_regalar_dias(): void
    {
        $strategy = new InterestAccrualStrategy();
        $config = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 365,
            'modo_devengo_interes' => InterestAccrualStrategy::MODO_TIEMPO_REAL_DIARIO,
            'dias_gracia' => 5,
            'gracia_aplica_a_interes' => true,
        ]);

        // Saldo 3650 * 36.5% / 365 = Q3.65/día
        $state = $this->estadoBase(fechaCorteInt: '2026-01-10');

        // Día 5 (en gracia): 0.00 y NO limpia FECHA_CORTE_INTERES
        $enGracia = $strategy->calcularAlCorte($config, $state, [], CarbonImmutable::parse('2026-01-15'));
        $this->assertTrue($enGracia['en_gracia']);
        $this->assertFalse($enGracia['limpiar_fecha_corte_interes']);
        $this->assertSame('0.00', $enGracia['interes_devengado']->toString(2));

        // Día 6 (fuera de gracia): cobra los 6 días completos (6 * 3.65 = 21.90) y limpia FECHA_CORTE_INTERES
        $fueraGracia = $strategy->calcularAlCorte($config, $state, [], CarbonImmutable::parse('2026-01-16'));
        $this->assertFalse($fueraGracia['en_gracia']);
        $this->assertTrue($fueraGracia['limpiar_fecha_corte_interes']);
        $this->assertSame(6, $fueraGracia['dias_transcurridos']);
        $this->assertSame('21.90', $fueraGracia['interes_devengado']->toString(2));
    }

    public function test_caso_9_int_pendiente_limpieza_y_checkdate(): void
    {
        $strategy = new InterestAccrualStrategy();

        $this->assertNull($strategy->validarFechaYmd('2026-02-30'));
        $this->assertNull($strategy->validarFechaYmd('invalida'));
        $this->assertSame('2026-02-28', $strategy->validarFechaYmd('2026-02-28')?->toDateString());

        // Pago parcial deja resto y conserva fecha de vencimiento
        $parcial = $strategy->actualizarRestoInteres(
            Decimal::of('100.00'),
            Decimal::of('40.00'),
            CarbonImmutable::parse('2026-03-01'),
        );
        $this->assertSame('60.00', $parcial['nuevo_int_pendiente']->toString(2));
        $this->assertSame('2026-03-01', $parcial['nueva_fecha_venc_int_pendiente']?->toDateString());

        // Pago total limpia resto y fecha
        $total = $strategy->actualizarRestoInteres(
            Decimal::of('60.00'),
            Decimal::of('60.00'),
            CarbonImmutable::parse('2026-03-10'),
            CarbonImmutable::parse('2026-03-01'),
        );
        $this->assertSame('0.00', $total['nuevo_int_pendiente']->toString(2));
        $this->assertNull($total['nueva_fecha_venc_int_pendiente']);
    }

    public function test_caso_10_liquidacion_anticipada_ajusta_interes_futuro_y_snapshot(): void
    {
        $strategy = new InterestAccrualStrategy();
        $cuotas = [
            new CuotaPlan(1, 1, CarbonImmutable::parse('2026-02-01'), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::zero(), 'PENDIENTE'),
            new CuotaPlan(2, 2, CarbonImmutable::parse('2026-03-01'), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::zero(), 'PENDIENTE'),
            new CuotaPlan(3, 3, CarbonImmutable::parse('2026-04-01'), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::of('500'), Decimal::of('100'), Decimal::zero(), Decimal::zero(), 'PENDIENTE'),
        ];

        $res = $strategy->calcularAjusteLiquidacionAnticipada(
            $cuotas,
            Decimal::of('120.00'),
            CarbonImmutable::parse('2026-02-10'),
        );

        $this->assertCount(3, $res['snapshot_previo']);
        $this->assertSame('100.00', $res['snapshot_previo'][2]['interes_pendiente']);
        $this->assertSame('100.00', $res['cuotas_ajustadas'][0]->interes_pendiente->toString(2));
        $this->assertSame('20.00', $res['cuotas_ajustadas'][1]->interes_pendiente->toString(2));
        $this->assertSame('0.00', $res['cuotas_ajustadas'][2]->interes_pendiente->toString(2));
        $this->assertSame('180.00', $res['interes_condonado_futuro']->toString(2));
    }

    public function test_minimo_garantizado_y_bloques_escalonados(): void
    {
        $strategy = new InterestAccrualStrategy();

        $cfgMin = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 365,
            'modo_devengo_interes' => InterestAccrualStrategy::MODO_MINIMO_GARANTIZADO,
            'dias_interes_minimo' => 15,
        ]);
        $state = $this->estadoBase();
        // Solo 4 días transcurridos -> cobra mínimo 15 días * 3.65 = 54.75
        $resMin = $strategy->calcularAlCorte($cfgMin, $state, [], CarbonImmutable::parse('2026-01-05'));
        $this->assertSame(15, $resMin['dias_transcurridos']);
        $this->assertSame('54.75', $resMin['interes_devengado']->toString(2));

        $cfgBloques = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_tasa' => 'SOBRE_PLAZO',
            'modo_devengo_interes' => InterestAccrualStrategy::MODO_BLOQUES_ESCALONADOS,
            'dias_bloque_escalonado' => 7,
        ]);
        $stateBloques = $this->estadoBase(saldoCapital: '1000.00', tasaInteres: '2.80');
        $resBloq = $strategy->calcularAlCorte($cfgBloques, $stateBloques, [], CarbonImmutable::parse('2026-01-11'));
        // 10 días -> 2 bloques * 28.00 = 56.00
        $this->assertSame('56.00', $resBloq['interes_devengado']->toString(2));
    }

    public function test_caso_11_y_12_variantes_mora_tipo_8_deterministico_topes_y_blindaje_escalonado(): void
    {
        $engine = new CalculadoraMoraEngine();
        $cal = CalendarioConfig::vacio();
        $state = $this->estadoBase(saldoCapital: '3650.00');

        // 10 días atraso: capital 1000, interés 200, gastos 50; tasa mora 36.5% anual / 365 = 0.001/día
        $cuotas = [
            new DatosCuotaMoraDTO(1, 1, CarbonImmutable::parse('2026-02-01'), 10, Decimal::of('1000.00'), Decimal::of('200.00'), Decimal::of('50.00')),
            new DatosCuotaMoraDTO(2, 2, CarbonImmutable::parse('2026-03-01'), 5, Decimal::of('1000.00'), Decimal::of('200.00'), Decimal::of('50.00')),
        ];

        $esperado = [
            1 => '18.00',  // (1200*10 + 1200*5)*0.001 (por cuota: cap+int)
            2 => '15.00',  // (1000*10 + 1000*5)*0.001 (por capital de cuota)
            3 => '36.50',  // saldo 3650 * 0.001 * 10 (1ra cuota más antigua)
            4 => '36.50',  // desembolsado 3650 * 0.001 * 10 (1ra cuota más antigua)
            5 => '20.00',  // (total cap en mora = 2000) * 0.001 * 10
            6 => '3.00',   // (200*10 + 200*5)*0.001 (por interés de cuota)
            7 => '40.15',  // 2026-01-01..2026-02-11 = 41 días -> (41-30=11)*3650*0.001
            8 => '21.50',  // cap_mora 2000 + int_real (3650*0.365/365*41 = 149.65) = 2149.65 * 0.001 * 10
            9 => '15.00',  // cap por cuota (sin INT_PENDIENTE): (1000*10 + 1000*5)*0.001
        ];

        foreach ($esperado as $variante => $montoEsperado) {
            $cfg = ProductoConfig::fromArray([
                'motor_version' => 'universal_v1',
                'tipo_tasa' => 'ANUAL',
                'tipo_mora' => 1,
                'tipo_calculo_mora' => $variante,
                'valor_mora' => '36.50',
                'dias_calculo' => 365,
            ]);
            $res = $engine->calcular($cfg, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal);
            $this->assertSame($montoEsperado, $res->mora_total->toString(2), "Falló variante Tipo 1.#{$variante}");
        }

        // Tipo 8 determinístico: dos fechaCorte distintas cambian exactamente según los días desde último pago
        $cfg8 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_tasa' => 'ANUAL', 'tipo_mora' => 1, 'tipo_calculo_mora' => 8, 'valor_mora' => '36.50', 'dias_calculo' => 365]);
        $r1 = $engine->calcular($cfg8, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal);
        $r2 = $engine->calcular($cfg8, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal);
        $rFuturo = $engine->calcular($cfg8, $state, $cuotas, CarbonImmutable::parse('2026-02-21'), $cal);
        $this->assertSame($r1->mora_total->toString(2), $r2->mora_total->toString(2));
        $this->assertTrue($rFuturo->mora_total->gt($r1->mora_total));

        // Tipo 2 (fijo floor por cuota) y Tipo 3 (fijo floor solo cuota más atrasada)
        $cfgT2 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_mora' => 2, 'valor_mora' => '25.00', 'frecuencia_dias_mora' => 6]);
        // floor(10/6)=1 -> 25.00; floor(5/6)=0 -> 0.00 => total 25.00
        $this->assertSame('25.00', $engine->calcular($cfgT2, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal)->mora_total->toString(2));

        $cfgT3 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_mora' => 3, 'valor_mora' => '25.00', 'frecuencia_dias_mora' => 5]);
        // floor(10/5)=2 -> 50.00
        $this->assertSame('50.00', $engine->calcular($cfgT3, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal)->mora_total->toString(2));

        // Doble gracia (Caso #11): dias_gracia = 4, atraso 10 y 5 sobre variante 2 (capital de cuota)
        $cfgGraciaTrue = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_mora' => 1, 'tipo_calculo_mora' => 2, 'valor_mora' => '36.50', 'dias_calculo' => 365, 'dias_gracia' => 4, 'mora_corre_durante_gracia' => true]);
        $this->assertSame('15.00', $engine->calcular($cfgGraciaTrue, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal)->mora_total->toString(2));

        $cfgGraciaFalse = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_mora' => 1, 'tipo_calculo_mora' => 2, 'valor_mora' => '36.50', 'dias_calculo' => 365, 'dias_gracia' => 4, 'mora_corre_durante_gracia' => false]);
        // (10-4=6 + 5-4=1) * 1000 * 0.001 = 7.00
        $this->assertSame('7.00', $engine->calcular($cfgGraciaFalse, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal)->mora_total->toString(2));

        // Topes opcionales: mora_maxima_monto = 10.00 con histórica 2.00 -> disponible 8.00
        $stateHist = $this->estadoBase(saldoCapital: '3650.00', moraHistorica: '2.00');
        $cfgTope = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_mora' => 1, 'tipo_calculo_mora' => 2, 'valor_mora' => '36.50', 'dias_calculo' => 365, 'mora_maxima_monto' => '10.00']);
        $resTope = $engine->calcular($cfgTope, $stateHist, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal);
        $this->assertTrue($resTope->tope_aplicado);
        $this->assertSame('8.00', $resTope->mora_total->toString(2));

        // Blindaje ESCALONADA_BLOQUES: siempre 0.00
        $cfgEsc = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'ESCALONADA_BLOQUES', 'tipo_mora' => 1, 'valor_mora' => '36.50']);
        $this->assertSame('0.00', $engine->calcular($cfgEsc, $state, $cuotas, CarbonImmutable::parse('2026-02-11'), $cal)->mora_total->toString(2));
    }

    public function test_casos_13_y_14_cuota_ancla_tipo_9_y_recalculo_post_pago(): void
    {
        $engine = new CalculadoraMoraEngine();
        $cfg = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_mora' => 1,
            'tipo_calculo_mora' => 9,
            'valor_mora' => '36.50',
            'dias_calculo' => 365,
        ]);

        // Sin cuotas vencidas, pero INT_PENDIENTE = 1000.00 vencido desde 2026-02-01 (10 días al 2026-02-11)
        $stateConResto = $this->estadoBase(intPendiente: '1000.00', fechaVencIntPend: '2026-02-01');
        $resAntes = $engine->calcular($cfg, $stateConResto, [], CarbonImmutable::parse('2026-02-11'), CalendarioConfig::vacio());
        $this->assertSame('10.00', $resAntes->mora_total->toString(2));

        // Caso #14: tras pagar todo el INT_PENDIENTE, recálculo post-pago deja mora en 0.00
        $statePagado = $this->estadoBase(intPendiente: '0.00', fechaVencIntPend: null);
        $resDespues = $engine->recalcularPostPagoTipo9($cfg, $statePagado, [], CarbonImmutable::parse('2026-02-11'), CalendarioConfig::vacio());
        $this->assertSame('0.00', $resDespues->mora_total->toString(2));
    }
}
