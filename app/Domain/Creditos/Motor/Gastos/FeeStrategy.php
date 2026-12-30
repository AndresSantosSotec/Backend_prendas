<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Gastos;

use App\Domain\Creditos\Motor\DTOs\GastoConfig;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use InvalidArgumentException;

/**
 * Eje 4 — Estrategia pura de gastos con distribución parcial (distribucion = N)
 * y las 6 bases de cálculo (incluyendo VALOR_AVALUO) — Caso #7.
 * Cero Eloquent, cero SQL, cero float binario.
 */
final class FeeStrategy
{
    public const BASE_CAPITAL_CUOTA = 'CAPITAL_CUOTA';
    public const BASE_INTERES_CUOTA = 'INTERES_CUOTA';
    public const BASE_CAPITAL_MAS_INTERES = 'CAPITAL_MAS_INTERES';
    public const BASE_MONTO_ANUALIZADO = 'MONTO_ANUALIZADO';
    public const BASE_MONTO_DIVIDIDO = 'MONTO_DIVIDIDO';
    public const BASE_VALOR_AVALUO = 'VALOR_AVALUO';

    /**
     * @param GastoConfig[] $gastos
     * @param array<int, array{capital: Decimal, interes: Decimal}> $cuotasBase
     * @return array<int, array{total: Decimal, detalle: array<int, array{nombre: string, monto: Decimal}>}>
     */
    public function calcularPorCuota(
        array $gastos,
        array $cuotasBase,
        Decimal $monto,
        Decimal $valorAvaluo,
        int $plazoDiasTotal,
        int $diasCalculo,
    ): array {
        $totalCuotas = count($cuotasBase);
        $resultados = [];
        for ($i = 0; $i < $totalCuotas; $i++) {
            $resultados[$i] = [
                'total' => Decimal::zero(),
                'detalle' => [],
            ];
        }

        if ($totalCuotas === 0 || empty($gastos)) {
            return $resultados;
        }

        $cien = Decimal::of('100');
        $diasBase = Decimal::of(max(1, $diasCalculo));
        $plazoDias = Decimal::of(max(0, $plazoDiasTotal));

        foreach ($gastos as $gasto) {
            if (!$gasto->en_cuota) {
                continue;
            }

            $n = min($totalCuotas, max(1, $gasto->distribucion_cuotas ?? $totalCuotas));
            $base = strtoupper(trim($gasto->base_calculo));
            $tipoCobro = strtoupper(trim($gasto->tipo_cobro));
            $esFijo = $tipoCobro === 'FIJO';

            if (in_array($base, [self::BASE_CAPITAL_CUOTA, self::BASE_INTERES_CUOTA, self::BASE_CAPITAL_MAS_INTERES], true)) {
                for ($i = 0; $i < $n; $i++) {
                    $capitalCuota = $cuotasBase[$i]['capital'];
                    $interesCuota = $cuotasBase[$i]['interes'];

                    $cargo = match ($base) {
                        self::BASE_CAPITAL_CUOTA => $esFijo
                            ? $gasto->valor->round(2)
                            : $capitalCuota->mul($gasto->valor)->div($cien)->round(2),
                        self::BASE_INTERES_CUOTA => $esFijo
                            ? $gasto->valor->round(2)
                            : $interesCuota->mul($gasto->valor)->div($cien)->round(2),
                        self::BASE_CAPITAL_MAS_INTERES => $esFijo
                            ? $gasto->valor->round(2)
                            : $capitalCuota->add($interesCuota)->mul($gasto->valor)->div($cien)->round(2),
                    };

                    if ($cargo->isPositive()) {
                        $resultados[$i]['total'] = $resultados[$i]['total']->add($cargo)->round(2);
                        $resultados[$i]['detalle'][] = [
                            'nombre' => $gasto->nombre,
                            'monto' => $cargo,
                        ];
                    }
                }
                continue;
            }

            $totalGasto = match ($base) {
                self::BASE_MONTO_ANUALIZADO => $esFijo
                    ? $gasto->valor->round(2)
                    : $monto->mul($gasto->valor)->div($cien)->mul($plazoDias)->div($diasBase)->round(2),
                self::BASE_MONTO_DIVIDIDO => $esFijo
                    ? $gasto->valor->round(2)
                    : $monto->mul($gasto->valor)->div($cien)->round(2),
                self::BASE_VALOR_AVALUO => $esFijo
                    ? $gasto->valor->round(2)
                    : $valorAvaluo->mul($gasto->valor)->div($cien)->round(2),
                default => throw new InvalidArgumentException("Base de cálculo de gasto no soportada: {$base}"),
            };

            if (!$totalGasto->isPositive()) {
                continue;
            }

            $cuotaGastoBase = $totalGasto->div($n)->round(2);
            $acumulado = Decimal::zero();

            for ($i = 0; $i < $n; $i++) {
                $cargo = ($i === $n - 1)
                    ? $totalGasto->sub($acumulado)->round(2)
                    : $cuotaGastoBase;
                $acumulado = $acumulado->add($cargo)->round(2);

                if ($cargo->isPositive()) {
                    $resultados[$i]['total'] = $resultados[$i]['total']->add($cargo)->round(2);
                    $resultados[$i]['detalle'][] = [
                        'nombre' => $gasto->nombre,
                        'monto' => $cargo,
                    ];
                }
            }
        }

        return $resultados;
    }
}
