<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Amortizacion;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;

/**
 * Caso #5 — Redondeo comercial de cuota sin descuadrar capital.
 * Orden estricto de absorción del ajuste: gastos -> interes -> NUNCA capital.
 */
final class RedondeoComercialCuota
{
    /**
     * @return array{capital: Decimal, interes: Decimal, gastos: Decimal, cuota: Decimal}
     */
    public function aplicar(
        Decimal $capital,
        Decimal $interes,
        Decimal $gastos,
        Decimal $precision,
        string $modo = Decimal::ROUND_HALF_UP,
    ): array {
        $capital = $capital->round(2);
        $interes = $interes->round(2);
        $gastos = $gastos->round(2);

        $cuotaSinRedondeo = $capital->add($interes)->add($gastos)->round(2);

        if ($precision->lte(Decimal::of('0.01'))) {
            return [
                'capital' => $capital,
                'interes' => $interes,
                'gastos' => $gastos,
                'cuota' => $cuotaSinRedondeo,
            ];
        }

        $cuotaRedondeada = $cuotaSinRedondeo->roundToStep($precision, $modo)->round(2);
        $ajuste = $cuotaRedondeada->sub($cuotaSinRedondeo)->round(2);

        if ($ajuste->isZero()) {
            return [
                'capital' => $capital,
                'interes' => $interes,
                'gastos' => $gastos,
                'cuota' => $cuotaRedondeada,
            ];
        }

        if ($gastos->isPositive() && $gastos->add($ajuste)->gte(Decimal::zero())) {
            $gastos = $gastos->add($ajuste)->round(2);
        } elseif ($interes->add($ajuste)->gte(Decimal::zero())) {
            $interes = $interes->add($ajuste)->round(2);
        } else {
            // Caso extremo (ajuste negativo mayor al interés): absorber lo máximo posible en interés
            // y el remanente en gastos; NUNCA alterar capital.
            $restante = $ajuste->add($interes)->round(2);
            $interes = Decimal::zero();
            $gastos = $gastos->add($restante)->max(Decimal::zero())->round(2);
        }

        return [
            'capital' => $capital,
            'interes' => $interes,
            'gastos' => $gastos,
            'cuota' => $capital->add($interes)->add($gastos)->round(2),
        ];
    }
}
