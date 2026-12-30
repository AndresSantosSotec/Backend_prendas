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
 * Adapter que preserva el esquema escalonado semanal de DigiPrenda (PrendaFlex / Crediprendas):
 * - Dentro de 4 bloques (28 días por defecto): bloques cerrados de $diasBloque días (1, 2, 3 o 4).
 * - Pasados los 4 bloques: interés diario a tasa_semanal / $diasBloque sobre el total de días.
 */
final class EscalonadaBloquesAdapter implements AmortizationStrategyInterface
{
    public function __construct(
        private readonly CalculadorFechas $calculadorFechas = new CalculadorFechas(),
    ) {
    }

    /**
     * Helper puro reutilizable por Eje 2 (Fase 3) para liquidación/pago por días transcurridos.
     *
     * @return array{bloques: int, dias_vencidos: int, tasa_bloque_decimal: Decimal, interes: Decimal}
     */
    public function calcularInteresPorDias(
        Decimal $capitalPendiente,
        Decimal $tasaSemanalPct,
        int $diasTranscurridos,
        int $diasBloque = 7,
        int $maxBloquesCiclo = 4,
    ): array {
        $dias = max(1, $diasTranscurridos);
        $bloque = max(1, $diasBloque);
        $limiteCiclo = $bloque * max(1, $maxBloquesCiclo);
        $capital = $capitalPendiente->max(Decimal::zero());
        $tasaBloqueDecimal = $tasaSemanalPct->div('100');

        if ($dias <= $limiteCiclo) {
            $bloques = (int) min($maxBloquesCiclo, max(1, (int) ceil($dias / $bloque)));
            $interes = $capital->mul($tasaBloqueDecimal)->mul(Decimal::of($bloques))->round(2);
            $diasVencidos = 0;
        } else {
            $bloques = (int) ceil($dias / $bloque);
            $interes = $capital
                ->mul($tasaBloqueDecimal->div(Decimal::of($bloque)))
                ->mul(Decimal::of($dias))
                ->round(2);
            $diasVencidos = $dias - $limiteCiclo;
        }

        return [
            'bloques' => $bloques,
            'dias_vencidos' => $diasVencidos,
            'tasa_bloque_decimal' => $tasaBloqueDecimal,
            'interes' => $interes,
        ];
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
        $tasaBloquePct = match (strtoupper($config->tipo_tasa)) {
            'MENSUAL' => $tasaInteres->div('4'),
            'ANUAL' => $tasaInteres->div('52'),
            default => $tasaInteres,
        };

        $acumulado = Decimal::zero();
        $cuotasBase = [];
        $fechaPrevia = $fechaDesembolso;
        $diasBloque = max(1, $config->dias_bloque_escalonado);

        for ($i = 0; $i < $numCuotas; $i++) {
            $capital = ($i === $numCuotas - 1)
                ? $montoRounded->sub($acumulado)->round(2)
                : $capitalConstante;
            $acumulado = $acumulado->add($capital)->round(2);

            $dias = AmortizationSupport::diasRealesEntre($fechaPrevia, $fechas[$i]['ajustada'], $diasBloque);
            $calc = $this->calcularInteresPorDias($montoRounded, $tasaBloquePct, $dias, $diasBloque);

            $cuotasBase[$i] = [
                'capital' => $capital,
                'interes' => $calc['interes'],
            ];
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
