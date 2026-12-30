<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * Snapshot inmutable del estado financiero del crédito para cálculos puros.
 */
final class CreditoState
{
    public function __construct(
        public readonly Decimal $capital_desembolsado,
        public readonly Decimal $capital_pagado,
        public readonly Decimal $saldo_capital,
        public readonly Decimal $valor_avaluo_total,
        public readonly Decimal $tasa_interes,
        public readonly CarbonImmutable $fecha_desembolso,
        public readonly ?CarbonImmutable $fecha_primer_pago,
        public readonly CarbonImmutable $fecha_vencimiento,
        public readonly ?CarbonImmutable $fecha_ultimo_pago,
        public readonly Decimal $cuota_original,
        public readonly Decimal $interes_pendiente,
        public readonly ?CarbonImmutable $fecha_venc_int_pendiente,
        public readonly ?CarbonImmutable $fecha_corte_interes,
        public readonly Decimal $mora_acumulada_historica,
    ) {
    }
}
