<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Pagos;

use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use Carbon\CarbonImmutable;

/**
 * Eje 5 — Imputación FIFO idempotente por totales acumulados + Waterfall configurable
 * + marca de puntualidad (1/0/2) + protección estricta de estados legales (Casos #15 y #16).
 */
final class FifoIdempotenteAllocator
{
    public const PUNTUALIDAD_IMPUNTUAL = 0;
    public const PUNTUALIDAD_PUNTUAL = 1;
    public const PUNTUALIDAD_PENDIENTE_NO_VENCIDA = 2;

    /** @var string[] */
    public const ESTADOS_PROTEGIDOS = [
        'pagado',
        'cancelado',
        'incobrable',
        'liquidado',
        'rematado',
        'en_remate',
        'adjudicado',
        'judicial',
    ];

    /**
     * Distribuye un monto global según la prelación Waterfall configurada.
     *
     * @param array<string, Decimal> $saldosExigibles
     * @param string[] $prelacion
     * @return array{asignado: array<string, Decimal>, excedente: Decimal}
     */
    public function distribuirMontoGlobal(
        Decimal $montoPago,
        array $saldosExigibles,
        array $prelacion = ['OTROS', 'MORA', 'INT_PENDIENTE', 'INTERES', 'CAPITAL'],
    ): array {
        $restante = $montoPago->max(Decimal::zero())->round(2);
        $asignado = [];

        foreach ($prelacion as $conceptoRaw) {
            $concepto = strtoupper(trim($conceptoRaw));
            $saldo = ($saldosExigibles[$concepto] ?? Decimal::zero())->max(Decimal::zero())->round(2);

            if ($restante->isZero() || $saldo->isZero()) {
                $asignado[$concepto] = Decimal::zero();
                continue;
            }

            $abono = $restante->min($saldo)->round(2);
            $asignado[$concepto] = $abono;
            $restante = $restante->sub($abono)->round(2);
        }

        return [
            'asignado' => $asignado,
            'excedente' => $restante,
        ];
    }

    /**
     * Caso #15 — Reconstrucción FIFO 100% idempotente desde totales acumulados pagados.
     * Ejecutar N veces con los mismos totales produce exactamente el mismo plan y puntualidad.
     *
     * @param CuotaPlan[] $cuotasPactadas
     * @return array{
     *     cuotas: CuotaPlan[],
     *     excedentes: array{capital: Decimal, interes: Decimal, gastos: Decimal}
     * }
     */
    public function reconstruirPlanDesdeTotales(
        array $cuotasPactadas,
        Decimal $totalCapitalPagado,
        Decimal $totalInteresPagado,
        Decimal $totalGastosPagados,
        CarbonImmutable $fechaCorte,
        ?CarbonImmutable $fechaUltimoPago = null,
    ): array {
        $ordenadas = array_values($cuotasPactadas);
        usort($ordenadas, static fn (CuotaPlan $a, CuotaPlan $b): int => $a->nro_cuota <=> $b->nro_cuota);

        $capDisp = $totalCapitalPagado->max(Decimal::zero())->round(2);
        $intDisp = $totalInteresPagado->max(Decimal::zero())->round(2);
        $gasDisp = $totalGastosPagados->max(Decimal::zero())->round(2);

        $corte = $fechaCorte->startOfDay();
        $fechaPagoRef = ($fechaUltimoPago ?? $fechaCorte)->startOfDay();

        $resultado = [];
        foreach ($ordenadas as $cuota) {
            $gasAplicado = $gasDisp->min($cuota->gastos_pactados)->round(2);
            $gasDisp = $gasDisp->sub($gasAplicado)->round(2);
            $gasPend = $cuota->gastos_pactados->sub($gasAplicado)->max(Decimal::zero())->round(2);

            $intAplicado = $intDisp->min($cuota->interes_pactado)->round(2);
            $intDisp = $intDisp->sub($intAplicado)->round(2);
            $intPend = $cuota->interes_pactado->sub($intAplicado)->max(Decimal::zero())->round(2);

            $capAplicado = $capDisp->min($cuota->capital_pactado)->round(2);
            $capDisp = $capDisp->sub($capAplicado)->round(2);
            $capPend = $cuota->capital_pactado->sub($capAplicado)->max(Decimal::zero())->round(2);

            $totalPend = $capPend->add($intPend)->add($gasPend)->round(2);
            $pagada = $totalPend->isZero();
            $venc = $cuota->fecha_vencimiento->startOfDay();

            if ($pagada) {
                $estado = 'PAGADA';
                $puntualidad = $fechaPagoRef->lessThanOrEqualTo($venc)
                    ? self::PUNTUALIDAD_PUNTUAL
                    : self::PUNTUALIDAD_IMPUNTUAL;
            } else {
                $estado = 'PENDIENTE';
                $puntualidad = $corte->greaterThan($venc)
                    ? self::PUNTUALIDAD_IMPUNTUAL
                    : self::PUNTUALIDAD_PENDIENTE_NO_VENCIDA;
            }

            $resultado[] = new CuotaPlan(
                id: $cuota->id,
                nro_cuota: $cuota->nro_cuota,
                fecha_vencimiento: $cuota->fecha_vencimiento,
                capital_pactado: $cuota->capital_pactado,
                interes_pactado: $cuota->interes_pactado,
                gastos_pactados: $cuota->gastos_pactados,
                capital_pendiente: $capPend,
                interes_pendiente: $intPend,
                gastos_pendientes: $gasPend,
                mora_calculada: $pagada ? Decimal::zero() : $cuota->mora_calculada,
                estado: $estado,
                fecha_teorica: $cuota->fecha_teorica,
                puntualidad: $puntualidad,
            );
        }

        return [
            'cuotas' => $resultado,
            'excedentes' => [
                'capital' => $capDisp,
                'interes' => $intDisp,
                'gastos' => $gasDisp,
            ],
        ];
    }

    /**
     * Caso #16 — Protección de estados legales / remate / finales.
     */
    public function puedeTransicionarEstado(string $estadoActual, string $estadoDestino): bool
    {
        $actual = strtolower(trim($estadoActual));
        $destino = strtolower(trim($estadoDestino));

        if ($actual === $destino) {
            return true;
        }

        return !in_array($actual, self::ESTADOS_PROTEGIDOS, true);
    }
}
