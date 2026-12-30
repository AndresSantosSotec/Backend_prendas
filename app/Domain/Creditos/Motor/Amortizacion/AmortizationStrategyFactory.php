<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Amortizacion;

use InvalidArgumentException;

final class AmortizationStrategyFactory
{
    public static function crear(string $tipoAmortizacion): AmortizationStrategyInterface
    {
        return match (strtoupper(trim($tipoAmortizacion))) {
            'FRANC' => new FrancConvergenteStrategy(),
            'GERMA' => new GermaStrategy(),
            'AMER' => new AmerStrategy(),
            'FLAT' => new FlatStrategy(),
            'DIRECTA_PERIODO' => new DirectaPeriodoAdapter(),
            'ESCALONADA_BLOQUES' => new EscalonadaBloquesAdapter(),
            default => throw new InvalidArgumentException("Tipo de amortización no soportado: {$tipoAmortizacion}"),
        };
    }
}
