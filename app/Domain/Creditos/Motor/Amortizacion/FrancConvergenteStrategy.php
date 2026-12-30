<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Amortizacion;

use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Caso #4 — Amortización Francesa (cuota nivelada sobre saldos) con convergencia iterativa
 * sobre días reales variables (refixedCuotas <= 2000 iteraciones) y cierre exacto a 0.00.
 */
final class FrancConvergenteStrategy implements AmortizationStrategyInterface
{
    private const MAX_ITERACIONES = 2000;
    private const TOLERANCIA = '0.005';

    public function __construct(
        private readonly CalculadorFechas $calculadorFechas = new CalculadorFechas(),
    ) {
    }

    public function generar(
        ProductoConfig $config,
        Decimal $monto,
        int $numCuotas,
        CarbonImmutable $fechaDesembolso,
        CarbonImmutable $fechaPrimerPago,
        Decimal $tasaInteres,
        CalendarioConfig $calendario,
        ?Decimal $valorAvaluo = null,
    ): array {
        if ($numCuotas < 1) {
            throw new InvalidArgumentException('El número de cuotas debe ser al menos 1.');
        }

        $fechas = $this->calculadorFechas->generarSerieFechas(
            $fechaPrimerPago,
            $config->periodicidad,
            $numCuotas,
            $calendario,
            $config->anclar_fin_mes,
            $config->ajustar_inhabiles,
        );

        $diasPorPeriodo = [];
        $fechaPrevia = $fechaDesembolso;
        $fallbackDias = AmortizationSupport::diasPorPeriodicidad($config->periodicidad);
        foreach ($fechas as $item) {
            $diasPorPeriodo[] = AmortizationSupport::diasRealesEntre($fechaPrevia, $item['ajustada'], $fallbackDias);
            $fechaPrevia = $item['ajustada'];
        }

        $tasaAnual = AmortizationSupport::resolverTasaAnualDecimal(
            $tasaInteres,
            $config->tipo_tasa,
            $config->periodicidad,
            $config->dias_calculo,
            $numCuotas,
        );

        $pagosAnio = AmortizationSupport::pagosPorAnio($config->periodicidad, $config->dias_calculo);
        $rPeriodo = $tasaAnual->div($pagosAnio);
        $diasBase = Decimal::of($config->dias_calculo);
        $tasaDiaria = $tasaAnual->div($diasBase);
        $nDecimal = Decimal::of($numCuotas);

        // Cuota semilla PMT clásica
        if ($rPeriodo->isZero()) {
            $cuota = $monto->div($nDecimal)->round(2);
        } else {
            $unoMasR = Decimal::one()->add($rPeriodo);
            $factor = Decimal::one()->sub($unoMasR->pow(-$numCuotas));
            $cuota = $monto->mul($rPeriodo)->div($factor)->round(2);
        }

        $tolerancia = Decimal::of(self::TOLERANCIA);
        $cuotasBase = [];

        for ($iter = 0; $iter < self::MAX_ITERACIONES; $iter++) {
            $saldo = $monto->round(2);
            $cuotasBase = [];

            for ($i = 0; $i < $numCuotas; $i++) {
                $interes = $saldo->mul($tasaDiaria)->mul(Decimal::of($diasPorPeriodo[$i]))->round(2);
                $capital = $cuota->sub($interes)->round(2)->max(Decimal::zero());

                $cuotasBase[$i] = [
                    'capital' => $capital,
                    'interes' => $interes,
                ];
                $saldo = $saldo->sub($capital)->round(2);
            }

            if ($saldo->abs()->lte($tolerancia)) {
                break;
            }

            // Ajuste convergente idéntico a MS Plus refixedcuotas:
            // cuota = (cuota + (cuota + saldo_final / n)) / 2
            $ajuste = $saldo->div($nDecimal);
            $nuevaCuota = $cuota->add($cuota->add($ajuste))->div('2');
            if ($nuevaCuota->eq($cuota)) {
                break;
            }
            $cuota = $nuevaCuota;
        }

        // Cierre exacto a 0.00 absorbiendo cualquier residuo de capital en la última cuota
        $capitalAcumulado = Decimal::zero();
        for ($i = 0; $i < $numCuotas - 1; $i++) {
            $capitalAcumulado = $capitalAcumulado->add($cuotasBase[$i]['capital'])->round(2);
        }

        $saldoPrevioUltima = $monto->round(2)->sub($capitalAcumulado)->round(2);
        if ($saldoPrevioUltima->isNegative()) {
            // Si las cuotas anteriores excedieron ligeramente el monto, ajustar hacia atrás sin dejar capital negativo
            $exceso = $saldoPrevioUltima->abs();
            $cuotasBase[$numCuotas - 1]['capital'] = Decimal::zero();
            for ($i = $numCuotas - 2; $i >= 0 && $exceso->isPositive(); $i--) {
                $descuento = $cuotasBase[$i]['capital']->min($exceso)->round(2);
                $cuotasBase[$i]['capital'] = $cuotasBase[$i]['capital']->sub($descuento)->round(2);
                $exceso = $exceso->sub($descuento)->round(2);
            }
        } else {
            $cuotasBase[$numCuotas - 1]['capital'] = $saldoPrevioUltima;
            $cuotasBase[$numCuotas - 1]['interes'] = $saldoPrevioUltima
                ->mul($tasaDiaria)
                ->mul(Decimal::of($diasPorPeriodo[$numCuotas - 1]))
                ->round(2);
        }

        return AmortizationSupport::construirCuotasConGastosYRedondeo(
            $config,
            $fechas,
            $cuotasBase,
            $monto->round(2),
            $fechaDesembolso,
            $valorAvaluo,
        );
    }
}
