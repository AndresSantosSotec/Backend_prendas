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
 * Amortización Alemana (capital constante + interés decreciente sobre saldo con días reales).
 */
final class GermaStrategy implements AmortizationStrategyInterface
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

        $tasaAnual = AmortizationSupport::resolverTasaAnualDecimal(
            $tasaInteres,
            $config->tipo_tasa,
            $config->periodicidad,
            $config->dias_calculo,
            $numCuotas,
        );
        $tasaDiaria = $tasaAnual->div(Decimal::of($config->dias_calculo));
        $fallbackDias = AmortizationSupport::diasPorPeriodicidad($config->periodicidad);

        $montoRounded = $monto->round(2);
        $capitalConstante = $montoRounded->div(Decimal::of($numCuotas))->round(2);
        $saldo = $montoRounded;
        $fechaPrevia = $fechaDesembolso;
        $cuotasBase = [];

        for ($i = 0; $i < $numCuotas; $i++) {
            $diasReales = AmortizationSupport::diasRealesEntre($fechaPrevia, $fechas[$i]['ajustada'], $fallbackDias);
            $interes = $saldo->mul($tasaDiaria)->mul(Decimal::of($diasReales))->round(2);
            $capital = ($i === $numCuotas - 1) ? $saldo : $capitalConstante;

            $cuotasBase[$i] = [
                'capital' => $capital,
                'interes' => $interes,
            ];

            $saldo = $saldo->sub($capital)->round(2);
            $fechaPrevia = $fechas[$i]['ajustada'];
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
