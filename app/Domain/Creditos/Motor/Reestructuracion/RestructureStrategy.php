<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Reestructuracion;

use App\Domain\Creditos\Motor\Amortizacion\AmortizationStrategyFactory;
use App\Domain\Creditos\Motor\Amortizacion\AmortizationSupport;
use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Eje 6 — Estrategia pura de reestructuración y refrendo (Caso #18).
 * Modos 0..4, fechaBaseCorte (`gano_cuota_previa_por_id`), guarda anti-bucle
 * (`cuotaObjetivo > interesPrimerPeriodo`, máx 600 cuotas), snapshot previo
 * y desglose informativo opcional de IVA 1.12.
 */
final class RestructureStrategy
{
    public const MAX_CUOTAS_GUARD = 600;
    private const DIVISOR_IVA = '1.12';

    public function __construct(
        private readonly CalculadorFechas $calculadorFechas = new CalculadorFechas(),
    ) {
    }

    /**
     * Determina la fecha base de corte priorizando la cuota PAGADA con mayor ID
     * (`gano_cuota_previa_por_id`), o $fechaDesembolso si no hay cuotas pagadas.
     *
     * @param CuotaPlan[] $cuotas
     * @return array{fecha_base: CarbonImmutable, cuota_previa_id: ?int, gano_cuota_previa_por_id: bool}
     */
    public function resolverFechaBaseCorte(array $cuotas, CarbonImmutable $fechaDesembolso): array
    {
        $pagadas = array_values(array_filter(
            $cuotas,
            static fn (CuotaPlan $c): bool => strtoupper($c->estado) === 'PAGADA',
        ));

        if (empty($pagadas)) {
            return [
                'fecha_base' => $fechaDesembolso,
                'cuota_previa_id' => null,
                'gano_cuota_previa_por_id' => false,
            ];
        }

        usort($pagadas, static function (CuotaPlan $a, CuotaPlan $b): int {
            $idA = $a->id ?? $a->nro_cuota;
            $idB = $b->id ?? $b->nro_cuota;
            return $idB <=> $idA;
        });

        $ultima = $pagadas[0];

        return [
            'fecha_base' => $ultima->fecha_vencimiento,
            'cuota_previa_id' => $ultima->id,
            'gano_cuota_previa_por_id' => true,
        ];
    }

    /**
     * @param CuotaPlan[] $cuotasActuales
     * @return array{
     *     modo: int,
     *     fecha_base_corte: CarbonImmutable,
     *     gano_cuota_previa_por_id: bool,
     *     snapshot_previo: array<int, array<string, mixed>>,
     *     cuotas_nuevas: CuotaPlan[],
     *     desglose_iva: array<int, array{nro_cuota: int, base_sin_iva: string, iva: string, total_interes: string}>
     * }
     */
    public function reestructurar(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotasActuales,
        CarbonImmutable $fechaCorte,
        CalendarioConfig $calendario,
        ?Decimal $cuotaAcordada = null,
        ?int $nuevoPlazoCuotas = null,
    ): array {
        $snapshotPrevio = $this->construirSnapshot($cuotasActuales);
        $base = $this->resolverFechaBaseCorte($cuotasActuales, $state->fecha_desembolso);
        $modo = $config->tipo_reestructuracion;

        $pagadas = [];
        $pendientes = [];
        $maxNroPagada = 0;

        foreach ($cuotasActuales as $cuota) {
            if (strtoupper($cuota->estado) === 'PAGADA') {
                $pagadas[] = $cuota;
                $maxNroPagada = max($maxNroPagada, $cuota->nro_cuota);
            } else {
                $pendientes[] = $cuota;
            }
        }

        if ($modo === 0) {
            return [
                'modo' => 0,
                'fecha_base_corte' => $base['fecha_base'],
                'gano_cuota_previa_por_id' => $base['gano_cuota_previa_por_id'],
                'snapshot_previo' => $snapshotPrevio,
                'cuotas_nuevas' => array_values($cuotasActuales),
                'desglose_iva' => $this->calcularDesgloseIva($cuotasActuales, $config->desglosar_iva_112),
            ];
        }

        $saldo = $state->saldo_capital->max(Decimal::zero())->round(2);
        if (!$saldo->isPositive()) {
            return [
                'modo' => $modo,
                'fecha_base_corte' => $base['fecha_base'],
                'gano_cuota_previa_por_id' => $base['gano_cuota_previa_por_id'],
                'snapshot_previo' => $snapshotPrevio,
                'cuotas_nuevas' => $pagadas,
                'desglose_iva' => $this->calcularDesgloseIva($pagadas, $config->desglosar_iva_112),
            ];
        }

        $generadas = match ($modo) {
            1 => $this->generarPorCuotaFija(
                $config,
                $state,
                $saldo,
                $state->cuota_original,
                $base['fecha_base'],
                $calendario,
                $maxNroPagada,
            ),
            2 => $this->generarPorPlazo(
                $config,
                $state,
                $saldo,
                max(1, $nuevoPlazoCuotas ?? count($pendientes)),
                $base['fecha_base'],
                $calendario,
                $maxNroPagada,
            ),
            3 => $this->generarPorCuotaFija(
                $config,
                $state,
                $saldo,
                $cuotaAcordada ?? throw new InvalidArgumentException('El modo 3 requiere CUOTA_ACORDADA explícita.'),
                $base['fecha_base'],
                $calendario,
                $maxNroPagada,
            ),
            4 => $this->generarPorPlazo(
                $config,
                $state,
                $saldo,
                max(1, $nuevoPlazoCuotas ?? max(1, count($pendientes))),
                $fechaCorte,
                $calendario,
                $maxNroPagada,
            ),
            default => throw new InvalidArgumentException("Modo de reestructuración no soportado: {$modo}"),
        };

        $finales = array_merge($pagadas, $generadas);

        return [
            'modo' => $modo,
            'fecha_base_corte' => $modo === 4 ? $fechaCorte : $base['fecha_base'],
            'gano_cuota_previa_por_id' => $base['gano_cuota_previa_por_id'],
            'snapshot_previo' => $snapshotPrevio,
            'cuotas_nuevas' => $finales,
            'desglose_iva' => $this->calcularDesgloseIva($finales, $config->desglosar_iva_112),
        ];
    }

    /**
     * Modos 1 y 3 — Recalcula plazo dado un monto objetivo de cuota con guarda anti-bucle.
     *
     * @return CuotaPlan[]
     */
    private function generarPorCuotaFija(
        ProductoConfig $config,
        CreditoState $state,
        Decimal $saldoInicial,
        Decimal $cuotaObjetivo,
        CarbonImmutable $fechaBase,
        CalendarioConfig $calendario,
        int $offsetNroCuota,
    ): array {
        $cuotaObj = $cuotaObjetivo->round(2);
        if (!$cuotaObj->isPositive()) {
            throw new InvalidArgumentException('La cuota objetivo debe ser mayor a 0.00.');
        }

        $diasNominal = AmortizationSupport::diasPorPeriodicidad($config->periodicidad);
        $tasaAnual = AmortizationSupport::resolverTasaAnualDecimal(
            $state->tasa_interes,
            $config->tipo_tasa,
            $config->periodicidad,
            $config->dias_calculo,
            1,
        );
        $tasaDiaria = $tasaAnual->div(Decimal::of($config->dias_calculo));

        // Guarda anti-bucle: la cuota debe superar estrictamente el interés del primer período
        $interesPrimerPeriodo = $saldoInicial->mul($tasaDiaria)->mul(Decimal::of($diasNominal))->round(2);
        if ($cuotaObj->lte($interesPrimerPeriodo)) {
            throw new InvalidArgumentException(sprintf(
                'Guarda anti-bucle: la cuota (%s) no cubre el interés del primer período (%s).',
                $cuotaObj->toString(2),
                $interesPrimerPeriodo->toString(2),
            ));
        }

        $primerPago = $this->calculadorFechas->generarSerieFechas(
            $fechaBase,
            $config->periodicidad,
            2,
            $calendario,
            $config->anclar_fin_mes,
            $config->ajustar_inhabiles,
        )[1]['ajustada'];

        $saldo = $saldoInicial;
        $fechaPrevia = $fechaBase;
        $cuotas = [];

        for ($i = 0; $i < self::MAX_CUOTAS_GUARD && $saldo->isPositive(); $i++) {
            $seriePaso = $this->calculadorFechas->generarSerieFechas(
                $primerPago,
                $config->periodicidad,
                $i + 1,
                $calendario,
                $config->anclar_fin_mes,
                $config->ajustar_inhabiles,
            );
            $fechaItem = $seriePaso[$i];
            $diasReales = AmortizationSupport::diasRealesEntre($fechaPrevia, $fechaItem['ajustada'], $diasNominal);
            $interes = $saldo->mul($tasaDiaria)->mul(Decimal::of($diasReales))->round(2);

            if ($cuotaObj->lte($interes)) {
                throw new InvalidArgumentException(
                    'Guarda anti-bucle: la cuota objetivo no alcanza para cubrir el interés del período con días reales.'
                );
            }

            $capital = $cuotaObj->sub($interes)->round(2);
            if ($capital->gte($saldo)) {
                $capital = $saldo;
            }

            $cuotas[] = new CuotaPlan(
                id: null,
                nro_cuota: $offsetNroCuota + $i + 1,
                fecha_vencimiento: $fechaItem['ajustada'],
                capital_pactado: $capital,
                interes_pactado: $interes,
                gastos_pactados: Decimal::zero(),
                capital_pendiente: $capital,
                interes_pendiente: $interes,
                gastos_pendientes: Decimal::zero(),
                mora_calculada: Decimal::zero(),
                estado: 'PENDIENTE',
                fecha_teorica: $fechaItem['teorica'],
                puntualidad: 2,
            );

            $saldo = $saldo->sub($capital)->round(2);
            $fechaPrevia = $fechaItem['ajustada'];
        }

        if ($saldo->isPositive()) {
            throw new InvalidArgumentException(sprintf(
                'Guarda anti-bucle: se superó el límite de %d cuotas sin liquidar el saldo.',
                self::MAX_CUOTAS_GUARD,
            ));
        }

        return $cuotas;
    }

    /**
     * Modos 2 y 4 — Genera nuevo plan usando la estrategia de amortización del producto.
     *
     * @return CuotaPlan[]
     */
    private function generarPorPlazo(
        ProductoConfig $config,
        CreditoState $state,
        Decimal $saldoInicial,
        int $numCuotas,
        CarbonImmutable $fechaBase,
        CalendarioConfig $calendario,
        int $offsetNroCuota,
    ): array {
        $plazo = min(self::MAX_CUOTAS_GUARD, max(1, $numCuotas));
        $primerPago = $this->calculadorFechas->generarSerieFechas(
            $fechaBase,
            $config->periodicidad,
            2,
            $calendario,
            $config->anclar_fin_mes,
            $config->ajustar_inhabiles,
        )[1]['ajustada'];

        $strategy = AmortizationStrategyFactory::crear($config->tipo_amortizacion);
        $plan = $strategy->generar(
            $config,
            $saldoInicial,
            $plazo,
            $fechaBase,
            $primerPago,
            $state->tasa_interes,
            $calendario,
            $state->valor_avaluo_total,
        );

        $renumeradas = [];
        foreach ($plan as $idx => $cuota) {
            $renumeradas[] = new CuotaPlan(
                id: null,
                nro_cuota: $offsetNroCuota + $idx + 1,
                fecha_vencimiento: $cuota->fecha_vencimiento,
                capital_pactado: $cuota->capital_pactado,
                interes_pactado: $cuota->interes_pactado,
                gastos_pactados: $cuota->gastos_pactados,
                capital_pendiente: $cuota->capital_pendiente,
                interes_pendiente: $cuota->interes_pendiente,
                gastos_pendientes: $cuota->gastos_pendientes,
                mora_calculada: Decimal::zero(),
                estado: 'PENDIENTE',
                fecha_teorica: $cuota->fecha_teorica,
                puntualidad: 2,
            );
        }

        return $renumeradas;
    }

    /**
     * @param CuotaPlan[] $cuotas
     * @return array<int, array<string, mixed>>
     */
    private function construirSnapshot(array $cuotas): array
    {
        $snapshot = [];
        foreach ($cuotas as $cuota) {
            $snapshot[] = [
                'id' => $cuota->id,
                'nro_cuota' => $cuota->nro_cuota,
                'fecha_vencimiento' => $cuota->fecha_vencimiento->toDateString(),
                'capital_pactado' => $cuota->capital_pactado->toString(2),
                'interes_pactado' => $cuota->interes_pactado->toString(2),
                'gastos_pactados' => $cuota->gastos_pactados->toString(2),
                'capital_pendiente' => $cuota->capital_pendiente->toString(2),
                'interes_pendiente' => $cuota->interes_pendiente->toString(2),
                'gastos_pendientes' => $cuota->gastos_pendientes->toString(2),
                'estado' => $cuota->estado,
            ];
        }

        return $snapshot;
    }

    /**
     * Desglose informativo opcional de IVA 1.12 garantizando base_sin_iva + iva === total_interes.
     *
     * @param CuotaPlan[] $cuotas
     * @return array<int, array{nro_cuota: int, base_sin_iva: string, iva: string, total_interes: string}>
     */
    private function calcularDesgloseIva(array $cuotas, bool $activo): array
    {
        if (!$activo) {
            return [];
        }

        $divisor = Decimal::of(self::DIVISOR_IVA);
        $desglose = [];

        foreach ($cuotas as $cuota) {
            $total = $cuota->interes_pactado->max(Decimal::zero())->round(2);
            $baseSinIva = $total->div($divisor)->round(2);
            $iva = $total->sub($baseSinIva)->round(2);

            $desglose[] = [
                'nro_cuota' => $cuota->nro_cuota,
                'base_sin_iva' => $baseSinIva->toString(2),
                'iva' => $iva->toString(2),
                'total_interes' => $total->toString(2),
            ];
        }

        return $desglose;
    }
}
