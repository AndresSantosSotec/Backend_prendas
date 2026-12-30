<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Interes;

use App\Domain\Creditos\Motor\Amortizacion\AmortizationSupport;
use App\Domain\Creditos\Motor\Amortizacion\EscalonadaBloquesAdapter;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Eje 2 — Estrategia pura de devengo de interés (Casos #8, #9 y #10).
 * Cero Eloquent, cero SQL, cero float binario, determinístico con CarbonImmutable $fechaCorte.
 */
final class InterestAccrualStrategy
{
    public const MODO_SEGUN_PLAN = 'SEGUN_PLAN';
    public const MODO_TIEMPO_REAL_DIARIO = 'TIEMPO_REAL_DIARIO';
    public const MODO_BLOQUES_ESCALONADOS = 'BLOQUES_ESCALONADOS';
    public const MODO_MINIMO_GARANTIZADO = 'MINIMO_GARANTIZADO';

    /**
     * @param CuotaPlan[] $cuotas
     * @return array{
     *     interes_devengado: Decimal,
     *     dias_transcurridos: int,
     *     en_gracia: bool,
     *     limpiar_fecha_corte_interes: bool,
     *     fecha_base_usada: CarbonImmutable,
     *     modo: string
     * }
     */
    public function calcularAlCorte(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotas,
        CarbonImmutable $fechaCorte,
    ): array {
        $modo = strtoupper(trim($config->modo_devengo_interes));
        $fechaBase = $state->fecha_corte_interes ?? $state->fecha_ultimo_pago ?? $state->fecha_desembolso;
        $dias = max(0, (int) $fechaBase->startOfDay()->diffInDays($fechaCorte->startOfDay(), false));

        return match ($modo) {
            self::MODO_SEGUN_PLAN => $this->calcularSegunPlan($state, $cuotas, $fechaBase, $dias, $fechaCorte),
            self::MODO_TIEMPO_REAL_DIARIO => $this->calcularTiempoRealDiario($config, $state, $fechaBase, $dias, false),
            self::MODO_MINIMO_GARANTIZADO => $this->calcularTiempoRealDiario($config, $state, $fechaBase, $dias, true),
            self::MODO_BLOQUES_ESCALONADOS => $this->calcularBloquesEscalonados($config, $state, $fechaBase, $dias),
            default => throw new InvalidArgumentException("Modo de devengo de interés no soportado: {$modo}"),
        };
    }

    /**
     * Caso #9 — Validación estricta de fecha Y-m-d con checkdate (rechaza ej. '2026-02-30').
     */
    public function validarFechaYmd(?string $fecha): ?CarbonImmutable
    {
        if ($fecha === null) {
            return null;
        }

        $trimmed = trim($fecha);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m)) {
            return null;
        }

        $anio = (int) $m[1];
        $mes = (int) $m[2];
        $dia = (int) $m[3];

        if (!checkdate($mes, $dia, $anio)) {
            return null;
        }

        return CarbonImmutable::createFromDate($anio, $mes, $dia)->startOfDay();
    }

    /**
     * Caso #9 — Actualiza resto de interés devengado no cubierto (INT_PENDIENTE).
     * Si llega a <= 0.00, limpia automáticamente FECHA_VENCIMIENTO_INT_PENDIENTE.
     *
     * @return array{nuevo_int_pendiente: Decimal, nueva_fecha_venc_int_pendiente: ?CarbonImmutable}
     */
    public function actualizarRestoInteres(
        Decimal $interesExigible,
        Decimal $interesPagado,
        CarbonImmutable $fechaCorte,
        ?CarbonImmutable $fechaVencActual = null,
    ): array {
        $nuevoResto = $interesExigible->sub($interesPagado)->round(2);
        if ($nuevoResto->lte(Decimal::zero())) {
            return [
                'nuevo_int_pendiente' => Decimal::zero(),
                'nueva_fecha_venc_int_pendiente' => null,
            ];
        }

        return [
            'nuevo_int_pendiente' => $nuevoResto,
            'nueva_fecha_venc_int_pendiente' => $fechaVencActual ?? $fechaCorte->startOfDay(),
        ];
    }

    /**
     * Caso #10 — Liquidación anticipada total con ajuste de interés futuro al devengado al día.
     * Devuelve snapshot_previo íntegro para bitacora_plan_pagos.
     *
     * @param CuotaPlan[] $cuotas
     * @return array{
     *     snapshot_previo: array<int, array<string, mixed>>,
     *     cuotas_ajustadas: CuotaPlan[],
     *     interes_condonado_futuro: Decimal
     * }
     */
    public function calcularAjusteLiquidacionAnticipada(
        array $cuotas,
        Decimal $interesDevengadoAlDia,
        CarbonImmutable $fechaCorte,
    ): array {
        $snapshotPrevio = [];
        $interesRestantePorAsignar = $interesDevengadoAlDia->max(Decimal::zero())->round(2);
        $interesOriginalPendiente = Decimal::zero();
        $cuotasAjustadas = [];

        foreach ($cuotas as $cuota) {
            $snapshotPrevio[] = [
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

            if (strtoupper($cuota->estado) === 'PAGADA') {
                $cuotasAjustadas[] = $cuota;
                continue;
            }

            $interesOriginalPendiente = $interesOriginalPendiente->add($cuota->interes_pendiente)->round(2);
            $interesYaPagado = $cuota->interes_pactado->sub($cuota->interes_pendiente)->max(Decimal::zero())->round(2);

            if ($cuota->fecha_vencimiento->startOfDay()->lessThanOrEqualTo($fechaCorte->startOfDay())) {
                $nuevoInteresPend = $cuota->interes_pendiente->min($interesRestantePorAsignar)->round(2);
            } else {
                $nuevoInteresPend = $cuota->interes_pendiente->min($interesRestantePorAsignar)->round(2);
            }

            $interesRestantePorAsignar = $interesRestantePorAsignar->sub($nuevoInteresPend)->max(Decimal::zero())->round(2);
            $nuevoInteresPactado = $interesYaPagado->add($nuevoInteresPend)->round(2);

            $cuotasAjustadas[] = new CuotaPlan(
                id: $cuota->id,
                nro_cuota: $cuota->nro_cuota,
                fecha_vencimiento: $cuota->fecha_vencimiento,
                capital_pactado: $cuota->capital_pactado,
                interes_pactado: $nuevoInteresPactado,
                gastos_pactados: $cuota->gastos_pactados,
                capital_pendiente: $cuota->capital_pendiente,
                interes_pendiente: $nuevoInteresPend,
                gastos_pendientes: $cuota->gastos_pendientes,
                mora_calculada: $cuota->mora_calculada,
                estado: $cuota->estado,
                fecha_teorica: $cuota->fecha_teorica,
                puntualidad: $cuota->puntualidad,
            );
        }

        $interesCondonado = $interesOriginalPendiente
            ->sub($interesDevengadoAlDia->max(Decimal::zero())->round(2))
            ->max(Decimal::zero())
            ->round(2);

        return [
            'snapshot_previo' => $snapshotPrevio,
            'cuotas_ajustadas' => $cuotasAjustadas,
            'interes_condonado_futuro' => $interesCondonado,
        ];
    }

    /**
     * @param CuotaPlan[] $cuotas
     * @return array{
     *     interes_devengado: Decimal,
     *     dias_transcurridos: int,
     *     en_gracia: bool,
     *     limpiar_fecha_corte_interes: bool,
     *     fecha_base_usada: CarbonImmutable,
     *     modo: string
     * }
     */
    private function calcularSegunPlan(
        CreditoState $state,
        array $cuotas,
        CarbonImmutable $fechaBase,
        int $dias,
        CarbonImmutable $fechaCorte,
    ): array {
        $corte = $fechaCorte->startOfDay();
        $sumaVencidas = Decimal::zero();
        $proximaPendiente = null;

        foreach ($cuotas as $cuota) {
            if (strtoupper($cuota->estado) === 'PAGADA' || !$cuota->interes_pendiente->isPositive()) {
                continue;
            }
            if ($cuota->fecha_vencimiento->startOfDay()->lessThanOrEqualTo($corte)) {
                $sumaVencidas = $sumaVencidas->add($cuota->interes_pendiente)->round(2);
            } elseif ($proximaPendiente === null) {
                $proximaPendiente = $cuota->interes_pendiente;
            }
        }

        $interesExigible = $sumaVencidas->isPositive()
            ? $sumaVencidas
            : ($proximaPendiente ?? Decimal::zero());

        return [
            'interes_devengado' => $interesExigible->add($state->interes_pendiente)->round(2),
            'dias_transcurridos' => $dias,
            'en_gracia' => false,
            'limpiar_fecha_corte_interes' => false,
            'fecha_base_usada' => $fechaBase,
            'modo' => self::MODO_SEGUN_PLAN,
        ];
    }

    /**
     * @return array{
     *     interes_devengado: Decimal,
     *     dias_transcurridos: int,
     *     en_gracia: bool,
     *     limpiar_fecha_corte_interes: bool,
     *     fecha_base_usada: CarbonImmutable,
     *     modo: string
     * }
     */
    private function calcularTiempoRealDiario(
        ProductoConfig $config,
        CreditoState $state,
        CarbonImmutable $fechaBase,
        int $dias,
        bool $aplicarMinimo,
    ): array {
        $modo = $aplicarMinimo ? self::MODO_MINIMO_GARANTIZADO : self::MODO_TIEMPO_REAL_DIARIO;

        // Caso #8 — Días de gracia sobre interés en tiempo real sin regalar días:
        // Dentro de gracia -> 0.00 y conserva FECHA_CORTE_INTERES.
        // Fuera de gracia -> cobra todos los días desde FECHA_CORTE_INTERES y la limpia.
        if (!$aplicarMinimo && $config->gracia_aplica_a_interes && $config->dias_gracia > 0) {
            if ($dias <= $config->dias_gracia) {
                return [
                    'interes_devengado' => Decimal::zero(),
                    'dias_transcurridos' => $dias,
                    'en_gracia' => true,
                    'limpiar_fecha_corte_interes' => false,
                    'fecha_base_usada' => $fechaBase,
                    'modo' => $modo,
                ];
            }
        }

        $diasEfectivos = $aplicarMinimo
            ? max($dias, max(0, $config->dias_interes_minimo))
            : $dias;

        $tasaAnual = AmortizationSupport::resolverTasaAnualDecimal(
            $state->tasa_interes,
            $config->tipo_tasa,
            $config->periodicidad,
            $config->dias_calculo,
            1,
        );

        $tasaDiaria = $tasaAnual->div(Decimal::of($config->dias_calculo));
        $interesNuevo = $state->saldo_capital
            ->max(Decimal::zero())
            ->mul($tasaDiaria)
            ->mul(Decimal::of($diasEfectivos))
            ->round(2);

        $limpiarCorte = $config->gracia_aplica_a_interes && $config->dias_gracia > 0 && $dias > $config->dias_gracia;

        return [
            'interes_devengado' => $interesNuevo->add($state->interes_pendiente)->round(2),
            'dias_transcurridos' => $diasEfectivos,
            'en_gracia' => false,
            'limpiar_fecha_corte_interes' => $limpiarCorte,
            'fecha_base_usada' => $fechaBase,
            'modo' => $modo,
        ];
    }

    /**
     * @return array{
     *     interes_devengado: Decimal,
     *     dias_transcurridos: int,
     *     en_gracia: bool,
     *     limpiar_fecha_corte_interes: bool,
     *     fecha_base_usada: CarbonImmutable,
     *     modo: string
     * }
     */
    private function calcularBloquesEscalonados(
        ProductoConfig $config,
        CreditoState $state,
        CarbonImmutable $fechaBase,
        int $dias,
    ): array {
        $adapter = new EscalonadaBloquesAdapter();
        $tasaBloquePct = match (strtoupper($config->tipo_tasa)) {
            'MENSUAL' => $state->tasa_interes->div('4'),
            'ANUAL' => $state->tasa_interes->div('52'),
            default => $state->tasa_interes,
        };

        $calc = $adapter->calcularInteresPorDias(
            $state->saldo_capital,
            $tasaBloquePct,
            max(1, $dias),
            max(1, $config->dias_bloque_escalonado),
        );

        return [
            'interes_devengado' => $calc['interes']->add($state->interes_pendiente)->round(2),
            'dias_transcurridos' => $dias,
            'en_gracia' => false,
            'limpiar_fecha_corte_interes' => false,
            'fecha_base_usada' => $fechaBase,
            'modo' => self::MODO_BLOQUES_ESCALONADOS,
        ];
    }
}
