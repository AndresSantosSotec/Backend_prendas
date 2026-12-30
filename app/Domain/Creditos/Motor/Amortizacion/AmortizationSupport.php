<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Amortizacion;

use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\Gastos\FeeStrategy;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Utilidades puras compartidas por las estrategias de amortización del Eje 1.
 */
final class AmortizationSupport
{
    public static function diasPorPeriodicidad(string $periodicidad): int
    {
        return match (strtoupper(trim($periodicidad))) {
            '1D' => 1,
            '7D' => 7,
            '14D' => 14,
            '15D' => 15,
            '28D' => 28,
            '1M' => 30,
            '2M' => 60,
            '3M' => 90,
            '6M' => 180,
            default => throw new InvalidArgumentException("Periodicidad no soportada: {$periodicidad}"),
        };
    }

    public static function pagosPorAnio(string $periodicidad, int $diasCalculo): Decimal
    {
        return match (strtoupper(trim($periodicidad))) {
            '1M' => Decimal::of(12),
            '2M' => Decimal::of(6),
            '3M' => Decimal::of(4),
            '6M' => Decimal::of(2),
            '15D' => Decimal::of(24),
            '14D' => Decimal::of($diasCalculo)->div(14),
            '28D' => Decimal::of($diasCalculo)->div(28),
            '7D' => Decimal::of($diasCalculo)->div(7),
            '1D' => Decimal::of($diasCalculo),
            default => throw new InvalidArgumentException("Periodicidad no soportada: {$periodicidad}"),
        };
    }

    /**
     * Convierte la tasa del producto (en %) a tasa anual decimal (ej. 12% anual -> 0.12).
     */
    public static function resolverTasaAnualDecimal(
        Decimal $tasaInteres,
        string $tipoTasa,
        string $periodicidad,
        int $diasCalculo,
        int $numCuotas,
    ): Decimal {
        $tasaDecimal = $tasaInteres->div('100');

        return match (strtoupper(trim($tipoTasa))) {
            'ANUAL' => $tasaDecimal,
            'MENSUAL' => $tasaDecimal->mul('12'),
            'SOBRE_PLAZO' => $tasaDecimal
                ->mul(Decimal::of($diasCalculo))
                ->div(Decimal::of(max(1, self::diasPorPeriodicidad($periodicidad) * max(1, $numCuotas)))),
            default => throw new InvalidArgumentException("Tipo de tasa no soportado: {$tipoTasa}"),
        };
    }

    /**
     * Calcula los días reales entre dos fechas; si es 0 (mismo día), devuelve mínimo 1 o los días nominales.
     */
    public static function diasRealesEntre(CarbonImmutable $desde, CarbonImmutable $hasta, int $fallbackDias = 1): int
    {
        $dias = (int) $desde->startOfDay()->diffInDays($hasta->startOfDay(), false);
        return $dias > 0 ? $dias : max(1, $fallbackDias);
    }

    /**
     * Aplica FeeStrategy (Eje 4) y RedondeoComercialCuota (Caso #5) y construye CuotaPlan[].
     *
     * @param array<int, array{teorica: CarbonImmutable, ajustada: CarbonImmutable}> $fechas
     * @param array<int, array{capital: Decimal, interes: Decimal}> $cuotasBase
     * @return CuotaPlan[]
     */
    public static function construirCuotasConGastosYRedondeo(
        ProductoConfig $config,
        array $fechas,
        array $cuotasBase,
        Decimal $monto,
        CarbonImmutable $fechaDesembolso,
        ?Decimal $valorAvaluo,
    ): array {
        $totalCuotas = count($cuotasBase);
        if ($totalCuotas === 0) {
            return [];
        }

        $ultimaFecha = $fechas[$totalCuotas - 1]['ajustada'];
        $plazoDiasTotal = max(
            self::diasPorPeriodicidad($config->periodicidad) * $totalCuotas,
            (int) $fechaDesembolso->startOfDay()->diffInDays($ultimaFecha->startOfDay(), false),
        );

        $feeStrategy = new FeeStrategy();
        $gastosPorCuota = $feeStrategy->calcularPorCuota(
            $config->gastos,
            $cuotasBase,
            $monto,
            $valorAvaluo ?? Decimal::zero(),
            $plazoDiasTotal,
            $config->dias_calculo,
        );

        $redondeador = new RedondeoComercialCuota();
        $precision = Decimal::of($config->precision_redondeo_cuota);

        $resultado = [];
        for ($i = 0; $i < $totalCuotas; $i++) {
            $ajustado = $redondeador->aplicar(
                $cuotasBase[$i]['capital'],
                $cuotasBase[$i]['interes'],
                $gastosPorCuota[$i]['total'],
                $precision,
                $config->modo_redondeo,
            );

            $resultado[] = new CuotaPlan(
                id: null,
                nro_cuota: $i + 1,
                fecha_vencimiento: $fechas[$i]['ajustada'],
                capital_pactado: $ajustado['capital'],
                interes_pactado: $ajustado['interes'],
                gastos_pactados: $ajustado['gastos'],
                capital_pendiente: $ajustado['capital'],
                interes_pendiente: $ajustado['interes'],
                gastos_pendientes: $ajustado['gastos'],
                mora_calculada: Decimal::zero(),
                estado: 'PENDIENTE',
                fecha_teorica: $fechas[$i]['teorica'],
                puntualidad: 2,
            );
        }

        return $resultado;
    }
}
