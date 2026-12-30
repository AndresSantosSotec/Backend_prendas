<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\Pagos\FifoIdempotenteAllocator;
use App\Domain\Creditos\Motor\Pagos\ValidadorAntiSobrepago;
use App\Domain\Creditos\Motor\Reestructuracion\RestructureStrategy;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MotorCreditosFase4Test extends TestCase
{
    public function test_caso_15_waterfall_fifo_idempotente_y_puntualidad(): void
    {
        $alloc = new FifoIdempotenteAllocator();

        // Waterfall: OTROS -> MORA -> INT_PENDIENTE -> INTERES -> CAPITAL
        $dist = $alloc->distribuirMontoGlobal(
            Decimal::of('100.00'),
            [
                'OTROS' => Decimal::of('10.00'),
                'MORA' => Decimal::of('20.00'),
                'INT_PENDIENTE' => Decimal::of('15.00'),
                'INTERES' => Decimal::of('30.00'),
                'CAPITAL' => Decimal::of('200.00'),
            ],
        );
        $this->assertSame('10.00', $dist['asignado']['OTROS']->toString(2));
        $this->assertSame('20.00', $dist['asignado']['MORA']->toString(2));
        $this->assertSame('15.00', $dist['asignado']['INT_PENDIENTE']->toString(2));
        $this->assertSame('30.00', $dist['asignado']['INTERES']->toString(2));
        $this->assertSame('25.00', $dist['asignado']['CAPITAL']->toString(2));
        $this->assertSame('0.00', $dist['excedente']->toString(2));

        // FIFO idempotente: 2 corridas idénticas
        $pactadas = [
            new CuotaPlan(1, 1, CarbonImmutable::parse('2026-02-01'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::zero()),
            new CuotaPlan(2, 2, CarbonImmutable::parse('2026-03-01'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::zero()),
            new CuotaPlan(3, 3, CarbonImmutable::parse('2026-04-01'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), Decimal::zero()),
        ];

        $corte = CarbonImmutable::parse('2026-03-10');
        $fechaPago = CarbonImmutable::parse('2026-01-30'); // antes de vencimiento cuota 1

        $corrida1 = $alloc->reconstruirPlanDesdeTotales($pactadas, Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), $corte, $fechaPago);
        $corrida2 = $alloc->reconstruirPlanDesdeTotales($pactadas, Decimal::of('100'), Decimal::of('20'), Decimal::of('5'), $corte, $fechaPago);

        // Cuota 1 pagada puntual (1), cuota 2 pendiente vencida -> impuntual (0), cuota 3 no vencida (2)
        $this->assertSame('PAGADA', $corrida1['cuotas'][0]->estado);
        $this->assertSame(FifoIdempotenteAllocator::PUNTUALIDAD_PUNTUAL, $corrida1['cuotas'][0]->puntualidad);
        $this->assertSame('PENDIENTE', $corrida1['cuotas'][1]->estado);
        $this->assertSame(FifoIdempotenteAllocator::PUNTUALIDAD_IMPUNTUAL, $corrida1['cuotas'][1]->puntualidad);
        $this->assertSame('PENDIENTE', $corrida1['cuotas'][2]->estado);
        $this->assertSame(FifoIdempotenteAllocator::PUNTUALIDAD_PENDIENTE_NO_VENCIDA, $corrida1['cuotas'][2]->puntualidad);

        // Idempotencia exacta
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame($corrida1['cuotas'][$i]->capital_pendiente->toString(2), $corrida2['cuotas'][$i]->capital_pendiente->toString(2));
            $this->assertSame($corrida1['cuotas'][$i]->estado, $corrida2['cuotas'][$i]->estado);
            $this->assertSame($corrida1['cuotas'][$i]->puntualidad, $corrida2['cuotas'][$i]->puntualidad);
        }
    }

    public function test_caso_16_proteccion_estados_legales(): void
    {
        $alloc = new FifoIdempotenteAllocator();

        foreach (['rematado', 'en_remate', 'adjudicado', 'judicial', 'pagado', 'liquidado', 'cancelado', 'incobrable'] as $estado) {
            $this->assertFalse($alloc->puedeTransicionarEstado($estado, 'en_mora'), "Estado {$estado} no debe cambiar a en_mora");
            $this->assertFalse($alloc->puedeTransicionarEstado($estado, 'vigente'), "Estado {$estado} no debe cambiar a vigente");
        }

        $this->assertTrue($alloc->puedeTransicionarEstado('vigente', 'en_mora'));
        $this->assertTrue($alloc->puedeTransicionarEstado('vencido', 'en_mora'));
    }

    public function test_caso_17_anti_sobrepago_y_condonacion_mora(): void
    {
        $val = new ValidadorAntiSobrepago();

        // Sobrepago de capital e interés bloqueado
        $sobrepago = $val->validar(
            Decimal::of('150.00'), Decimal::of('60.00'), Decimal::zero(), Decimal::zero(),
            Decimal::of('100.00'), Decimal::of('50.00'), Decimal::zero(), Decimal::zero(),
            modoEstricto: true,
        );
        $this->assertFalse($sobrepago['valido']);
        $this->assertCount(2, $sobrepago['errores']);

        // Condonación sin autorización -> rechazada
        $sinAuth = $val->validar(
            Decimal::of('50.00'), Decimal::of('20.00'), Decimal::of('5.00'), Decimal::zero(),
            Decimal::of('100.00'), Decimal::of('50.00'), Decimal::of('25.00'), Decimal::zero(),
            modoEstricto: true, autorizaCondonacionMora: false,
        );
        $this->assertFalse($sinAuth['valido']);
        $this->assertFalse($sinAuth['requiere_log_condonacion']);

        // Condonación con autorización -> válida + payload exacto para mora_condonacion_logs
        $conAuth = $val->validar(
            Decimal::of('50.00'), Decimal::of('20.00'), Decimal::of('5.00'), Decimal::zero(),
            Decimal::of('100.00'), Decimal::of('50.00'), Decimal::of('25.00'), Decimal::zero(),
            modoEstricto: true, autorizaCondonacionMora: true,
        );
        $this->assertTrue($conAuth['valido']);
        $this->assertTrue($conAuth['requiere_log_condonacion']);
        $this->assertSame('25.00', $conAuth['condonacion_payload']['mora_original']);
        $this->assertSame('5.00', $conAuth['condonacion_payload']['mora_cobrada']);
        $this->assertSame('20.00', $conAuth['condonacion_payload']['monto_condonado']);
    }

    public function test_caso_18_reestructuracion_modos_fecha_base_corte_y_iva_112(): void
    {
        $strategy = new RestructureStrategy();
        $cal = CalendarioConfig::vacio();

        $cuotas = [
            new CuotaPlan(10, 1, CarbonImmutable::parse('2026-02-01'), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::zero(), Decimal::zero(), Decimal::zero(), Decimal::zero(), 'PAGADA'),
            new CuotaPlan(25, 2, CarbonImmutable::parse('2026-03-01'), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::zero(), Decimal::zero(), Decimal::zero(), Decimal::zero(), 'PAGADA'),
            new CuotaPlan(30, 3, CarbonImmutable::parse('2026-04-01'), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::zero(), 'PENDIENTE'),
            new CuotaPlan(31, 4, CarbonImmutable::parse('2026-05-01'), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::of('250'), Decimal::of('10'), Decimal::zero(), Decimal::zero(), 'PENDIENTE'),
        ];

        $base = $strategy->resolverFechaBaseCorte($cuotas, CarbonImmutable::parse('2026-01-01'));
        $this->assertTrue($base['gano_cuota_previa_por_id']);
        $this->assertSame(25, $base['cuota_previa_id']);
        $this->assertSame('2026-03-01', $base['fecha_base']->toDateString());

        $state = new CreditoState(
            capital_desembolsado: Decimal::of('1000.00'),
            capital_pagado: Decimal::of('500.00'),
            saldo_capital: Decimal::of('500.00'),
            valor_avaluo_total: Decimal::of('1500.00'),
            tasa_interes: Decimal::of('12.00'),
            fecha_desembolso: CarbonImmutable::parse('2026-01-01'),
            fecha_primer_pago: CarbonImmutable::parse('2026-02-01'),
            fecha_vencimiento: CarbonImmutable::parse('2026-05-01'),
            fecha_ultimo_pago: CarbonImmutable::parse('2026-03-01'),
            cuota_original: Decimal::of('260.00'),
            interes_pendiente: Decimal::zero(),
            fecha_venc_int_pendiente: null,
            fecha_corte_interes: null,
            mora_acumulada_historica: Decimal::zero(),
        );

        // Modo 1 (mantener cuota original) + IVA 1.12 opcional
        $cfgM1 = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FRANC',
            'periodicidad' => '1M',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 360,
            'tipo_reestructuracion' => 1,
            'desglosar_iva_112' => true,
        ]);
        $r1 = $strategy->reestructurar($cfgM1, $state, $cuotas, CarbonImmutable::parse('2026-03-15'), $cal);
        $this->assertCount(4, $r1['snapshot_previo']);
        $this->assertNotEmpty($r1['desglose_iva']);
        foreach ($r1['desglose_iva'] as $iva) {
            $suma = Decimal::of($iva['base_sin_iva'])->add($iva['iva'])->toString(2);
            $this->assertSame($iva['total_interes'], $suma);
        }

        // Modo 2 (recalcular cuota sobre plazo)
        $cfgM2 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'FRANC', 'periodicidad' => '1M', 'tipo_tasa' => 'ANUAL', 'tipo_reestructuracion' => 2]);
        $r2 = $strategy->reestructurar($cfgM2, $state, $cuotas, CarbonImmutable::parse('2026-03-15'), $cal, nuevoPlazoCuotas: 4);
        // 2 pagadas + 4 nuevas = 6
        $this->assertCount(6, $r2['cuotas_nuevas']);
        $this->assertEmpty($r2['desglose_iva']);

        // Modo 3 (CUOTA_ACORDADA)
        $cfgM3 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'FRANC', 'periodicidad' => '1M', 'tipo_tasa' => 'ANUAL', 'dias_calculo' => 360, 'tipo_reestructuracion' => 3]);
        $r3 = $strategy->reestructurar($cfgM3, $state, $cuotas, CarbonImmutable::parse('2026-03-15'), $cal, cuotaAcordada: Decimal::of('180.00'));
        $this->assertGreaterThan(2, count($r3['cuotas_nuevas']));

        // Modo 4 (refrendo desde fechaCorte)
        $cfgM4 = ProductoConfig::fromArray(['motor_version' => 'universal_v1', 'tipo_amortizacion' => 'FRANC', 'periodicidad' => '1M', 'tipo_tasa' => 'ANUAL', 'tipo_reestructuracion' => 4]);
        $r4 = $strategy->reestructurar($cfgM4, $state, $cuotas, CarbonImmutable::parse('2026-03-15'), $cal, nuevoPlazoCuotas: 2);
        $this->assertSame('2026-03-15', $r4['fecha_base_corte']->toDateString());
        $this->assertCount(4, $r4['cuotas_nuevas']);
    }

    public function test_caso_18_guarda_anti_bucle_rechaza_cuota_insuficiente(): void
    {
        $strategy = new RestructureStrategy();
        $cfg = ProductoConfig::fromArray([
            'motor_version' => 'universal_v1',
            'tipo_amortizacion' => 'FRANC',
            'periodicidad' => '1M',
            'tipo_tasa' => 'ANUAL',
            'dias_calculo' => 360,
            'tipo_reestructuracion' => 3,
        ]);
        $state = new CreditoState(
            capital_desembolsado: Decimal::of('10000.00'),
            capital_pagado: Decimal::zero(),
            saldo_capital: Decimal::of('10000.00'),
            valor_avaluo_total: Decimal::of('15000.00'),
            tasa_interes: Decimal::of('36.00'), // 300.00/mes de interés
            fecha_desembolso: CarbonImmutable::parse('2026-01-01'),
            fecha_primer_pago: CarbonImmutable::parse('2026-02-01'),
            fecha_vencimiento: CarbonImmutable::parse('2026-06-01'),
            fecha_ultimo_pago: null,
            cuota_original: Decimal::of('1000.00'),
            interes_pendiente: Decimal::zero(),
            fecha_venc_int_pendiente: null,
            fecha_corte_interes: null,
            mora_acumulada_historica: Decimal::zero(),
        );

        $this->expectException(InvalidArgumentException::class);
        $strategy->reestructurar($cfg, $state, [], CarbonImmutable::parse('2026-02-01'), CalendarioConfig::vacio(), cuotaAcordada: Decimal::of('200.00'));
    }
}
