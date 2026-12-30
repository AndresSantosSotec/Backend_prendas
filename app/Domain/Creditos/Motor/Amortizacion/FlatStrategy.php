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
 * Amortización Flat (1D/7D/14D/15D/28D/1M...) con:
 * - peripagcap (amortizar capital cada k cuotas)
 * - afecta_interes (si true y peripagcap > 1, recalcula interés sobre saldo remanente)
 * - Caso #6: primera cuota semanal con dias_corridos = true && dias_dif > 7 suma interés de (dias_dif - 7) días.
 */
final class FlatStrategy implements AmortizationStrategyInterface
{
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

        $diasNominal = AmortizationSupport::diasPorPeriodicidad($config->periodicidad);
        $tasaAnual = AmortizationSupport::resolverTasaAnualDecimal(
            $tasaInteres,
            $config->tipo_tasa,
            $config->periodicidad,
            $config->dias_calculo,
            $numCuotas,
        );
        $tasaDiaria = $tasaAnual->div(Decimal::of($config->dias_calculo));
        $montoRounded = $monto->round(2);

        $peripagcap = max(1, $config->peripagcap);
        $cuotasConAmortizacion = [];
        for ($i = 0; $i < $numCuotas; $i++) {
            $nro = $i + 1;
            if ($nro % $peripagcap === 0 || $i === $numCuotas - 1) {
                $cuotasConAmortizacion[] = $i;
            }
        }

        $numPagosCapital = max(1, count($cuotasConAmortizacion));
        $capitalPorBloque = $montoRounded->div(Decimal::of($numPagosCapital))->round(2);
        $saldo = $montoRounded;
        $capitalAsignado = Decimal::zero();
        $cuotasBase = [];

        $diasPrimeraCuota = (int) $fechaDesembolso->startOfDay()->diffInDays($fechas[0]['ajustada']->startOfDay(), false);
        $indiceAmort = 0;

        for ($i = 0; $i < $numCuotas; $i++) {
            $esCuotaCapital = in_array($i, $cuotasConAmortizacion, true);
            if ($esCuotaCapital) {
                $indiceAmort++;
                $capital = ($indiceAmort === $numPagosCapital)
                    ? $montoRounded->sub($capitalAsignado)->round(2)
                    : $capitalPorBloque;
                $capitalAsignado = $capitalAsignado->add($capital)->round(2);
            } else {
                $capital = Decimal::zero();
            }

            $baseInteres = ($config->afecta_interes && $peripagcap > 1) ? $saldo : $montoRounded;
            $interesPeriodo = $baseInteres->mul($tasaDiaria)->mul(Decimal::of($diasNominal))->round(2);

            if ($i === 0 && $config->dias_corridos) {
                if (strtoupper($config->periodicidad) === '7D' && $diasPrimeraCuota > 7) {
                    // Caso #6: suma los (dias_dif - 7) días excedentes exactos a la cuota 1
                    $diasExcedentes = $diasPrimeraCuota - 7;
                    $interesExtra = $baseInteres->mul($tasaDiaria)->mul(Decimal::of($diasExcedentes));
                    $interes = $interesPeriodo->add($interesExtra)->round(2);
                } elseif (strtoupper($config->periodicidad) !== '7D' && $diasPrimeraCuota > 0) {
                    $interes = $baseInteres->mul($tasaDiaria)->mul(Decimal::of($diasPrimeraCuota))->round(2);
                } else {
                    $interes = $interesPeriodo;
                }
            } else {
                $interes = $interesPeriodo;
            }

            $cuotasBase[$i] = [
                'capital' => $capital,
                'interes' => $interes,
            ];

            $saldo = $saldo->sub($capital)->round(2);
        }

        return AmortizationSupport::construirCuotasConGastosYRedondeo(
            $config,
            $fechas,
            $cuotasBase,
            $montoRounded,
            $fechaDesembolso,
            $valorAvaluo,
        );
    }
}
