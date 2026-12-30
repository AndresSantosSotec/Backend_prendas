<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\DTOs;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;

final class ResultadoMora
{
    /**
     * @param array<int, array{nro_cuota: int, dias_atraso: int, dias_mora_aplicables: int, mora: Decimal}> $detallePorCuota
     */
    public function __construct(
        public readonly Decimal $mora_total,
        public readonly array $detallePorCuota = [],
        public readonly bool $tope_aplicado = false,
    ) {
    }
}
