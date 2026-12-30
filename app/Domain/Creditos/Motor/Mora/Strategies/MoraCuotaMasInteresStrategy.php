<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Mora\Strategies;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use Carbon\CarbonImmutable;

/**
 * Tipo 8 determinístico — Mora sobre (capital_en_mora + interés real /365) usando
 * explícitamente CarbonImmutable $fechaCorte (corrige bug no determinístico de new \DateTime() en MS Plus).
 */
final class MoraCuotaMasInteresStrategy
{
    public function calcular(
        Decimal $capitalEnMora,
        Decimal $saldoCapital,
        Decimal $tasaInteresAnualDecimal,
        int $diasDesdeUltimoPago,
        Decimal $tasaMoraAnualDecimal,
        int $diasMoraAplicables,
        int $diasCalculo,
        CarbonImmutable $fechaCorte,
    ): Decimal {
        // $fechaCorte se recibe explícitamente por contrato determinístico
        unset($fechaCorte);

        if ($diasMoraAplicables <= 0 || !$tasaMoraAnualDecimal->isPositive()) {
            return Decimal::zero();
        }

        // Interés real sobre divisor fijo 365 según especificación MS Plus Tipo 8
        $interesReal = Decimal::zero();
        if ($diasDesdeUltimoPago > 0 && $saldoCapital->isPositive() && $tasaInteresAnualDecimal->isPositive()) {
            $interesReal = $saldoCapital
                ->mul($tasaInteresAnualDecimal->div('365'))
                ->mul(Decimal::of($diasDesdeUltimoPago))
                ->round(2);
        }

        $base = $capitalEnMora->max(Decimal::zero())->add($interesReal);
        if (!$base->isPositive()) {
            return Decimal::zero();
        }

        $tasaMoraDiaria = $tasaMoraAnualDecimal->div(Decimal::of(max(1, $diasCalculo)));

        return $base->mul($tasaMoraDiaria)->mul(Decimal::of($diasMoraAplicables))->round(2);
    }
}
