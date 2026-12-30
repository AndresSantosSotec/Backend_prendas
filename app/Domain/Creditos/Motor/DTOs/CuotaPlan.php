<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\DTOs;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use Carbon\CarbonImmutable;

final class CuotaPlan
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $nro_cuota,
        public readonly CarbonImmutable $fecha_vencimiento,
        public readonly Decimal $capital_pactado,
        public readonly Decimal $interes_pactado,
        public readonly Decimal $gastos_pactados,
        public readonly Decimal $capital_pendiente,
        public readonly Decimal $interes_pendiente,
        public readonly Decimal $gastos_pendientes,
        public readonly Decimal $mora_calculada,
        public readonly string $estado = 'PENDIENTE',
        public readonly ?CarbonImmutable $fecha_teorica = null,
        public readonly ?int $puntualidad = null,
    ) {
    }
}
