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
 * Adapter que preserva la tasa directa por período de DigiPrenda (sin prorrateo diario).
 * Ejemplo: monto 1000, tasa 15% directa, 3 cuotas -> interés 150.00 en cada cuota.
 */
final class DirectaPeriodoAdapter implements AmortizationStrategyInterface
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

        $montoRounded = $monto->round(2);
        $capitalConstante = $montoRounded->div(Decimal::of($numCuotas))->round(2);
        $interesPorPeriodo = $montoRounded->mul($tasaInteres)->div('100')->round(2);

        $acumulado = Decimal::zero();
        $cuotasBase = [];

        for ($i = 0; $i < $numCuotas; $i++) {
            $capital = ($i === $numCuotas - 1)
                ? $montoRounded->sub($acumulado)->round(2)
                : $capitalConstante;
            $acumulado = $acumulado->add($capital)->round(2);

            $cuotasBase[$i] = [
                'capital' => $capital,
                'interes' => $interesPorPeriodo,
            ];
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
