<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\DTOs;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use Carbon\CarbonImmutable;

final class DatosCuotaMoraDTO
{
    public function __construct(
        public readonly ?int $cuota_id,
        public readonly int $nro_cuota,
        public readonly CarbonImmutable $fecha_vencimiento,
        public readonly int $dias_atraso,
        public readonly Decimal $capital_pendiente,
        public readonly Decimal $interes_pendiente,
        public readonly Decimal $gastos_pendientes,
        public readonly bool $es_cuota_ancla = false,
    ) {
    }

    /**
     * Caso #11 — Doble semántica de días de gracia sobre mora:
     * - Si dias_atraso <= diasGracia: 0 días cobrables (aún dentro de gracia).
     * - Si dias_atraso > diasGracia y moraCorreDuranteGracia = true: cobra dias_atraso completos.
     * - Si dias_atraso > diasGracia y moraCorreDuranteGracia = false: cobra (dias_atraso - diasGracia).
     */
    public function getDiasMoraAplicables(int $diasGracia, bool $moraCorreDuranteGracia): int
    {
        if ($this->dias_atraso <= 0) {
            return 0;
        }

        if ($diasGracia <= 0) {
            return $this->dias_atraso;
        }

        if ($this->dias_atraso <= $diasGracia) {
            return 0;
        }

        return $moraCorreDuranteGracia
            ? $this->dias_atraso
            : ($this->dias_atraso - $diasGracia);
    }
}
