<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Mora;

use App\Domain\Creditos\Motor\Amortizacion\AmortizationSupport;
use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\DTOs\ResultadoMora;
use App\Domain\Creditos\Motor\Mora\Strategies\MoraCuotaMasInteresStrategy;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use Carbon\CarbonImmutable;

/**
 * Eje 3 — Motor puro de Mora Avanzada alineado exactamente a la tabla MS Plus (Casos #11–#14):
 * - tipo_mora = 0: sin mora.
 * - tipo_mora = 1 (variantes 1..9):
 *     1 = por cuota (capital + interés)
 *     2 = por capital de cuota
 *     3 = por saldo de capital (solo 1ra cuota más antigua vencida con capital > 0)
 *     4 = por monto desembolsado (solo 1ra cuota más antigua vencida con capital > 0)
 *     5 = sobre total capital en mora (1ra cuota más antigua: suma capital cuotas fuera de gracia)
 *     6 = por interés de cuota
 *     7 = días desde último pago (> 30 + gracia, base saldo_capital)
 *     8 = capital en mora + interés real (/365) con $fechaCorte determinístico
 *     9 = capital vencido por cuota + INT_PENDIENTE en 1ra cuota (o cuota ancla)
 * - tipo_mora = 2: monto fijo floor(dias_mora / frecuencia_dias) por cada cuota vencida.
 * - tipo_mora = 3: monto fijo floor(dias_mora / frecuencia_dias) solo en la cuota más atrasada.
 * - En ESCALONADA_BLOQUES siempre retorna 0.00 para evitar doble cobro de mora.
 */
final class CalculadoraMoraEngine
{
    public function __construct(
        private readonly CalculadorFechas $calculadorFechas = new CalculadorFechas(),
        private readonly MoraCuotaMasInteresStrategy $tipo8Strategy = new MoraCuotaMasInteresStrategy(),
    ) {
    }

    /**
     * @param DatosCuotaMoraDTO[] $cuotasMora
     */
    public function calcular(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotasMora,
        CarbonImmutable $fechaCorte,
        CalendarioConfig $calendario,
    ): ResultadoMora {
        // Blindaje PrendaFlex: el recargo post-28 es interés diario, nunca mora duplicada.
        if (strtoupper($config->tipo_amortizacion) === 'ESCALONADA_BLOQUES' || $config->tipo_mora === 0) {
            return new ResultadoMora(Decimal::zero(), [], false);
        }

        $valorMora = Decimal::of($config->valor_mora);
        if (!$valorMora->isPositive()) {
            return new ResultadoMora(Decimal::zero(), [], false);
        }

        $cuotas = array_values($cuotasMora);

        // Ordenar cronológicamente (más antigua primero) para reglas ancladas a la 1ra cuota vencida
        usort($cuotas, static fn (DatosCuotaMoraDTO $a, DatosCuotaMoraDTO $b): int =>
            $a->fecha_vencimiento->getTimestamp() <=> $b->fecha_vencimiento->getTimestamp()
        );

        // Caso #13 — Cuota ancla fantasma cuando solo hay INT_PENDIENTE vencido (Tipo 9)
        if ($config->tipo_mora === 1 && $config->tipo_calculo_mora === 9) {
            $cuotas = $this->inyectarCuotaAnclaTipo9SiAplica($config, $state, $cuotas, $fechaCorte, $calendario);
        }

        if (empty($cuotas) && !($config->tipo_mora === 1 && $config->tipo_calculo_mora === 7)) {
            return new ResultadoMora(Decimal::zero(), [], false);
        }

        $detalles = [];
        $moraTotal = Decimal::zero();

        if ($config->tipo_mora === 1) {
            $tasaAnual = $valorMora->div('100');
            $diasCalculo = max(1, $config->dias_calculo);
            $tasaDiaria = $tasaAnual->div(Decimal::of($diasCalculo));
            $variante = $config->tipo_calculo_mora;

            if ($variante === 7) {
                $fechaBase = ($state->fecha_ultimo_pago ?? $state->fecha_desembolso)->startOfDay();
                $dias = max(0, (int) $fechaBase->diffInDays($fechaCorte->startOfDay(), false));
                if ($dias > ($config->dias_gracia + 30)) {
                    $diasMora = $dias - 30 - ($config->mora_corre_durante_gracia ? 0 : $config->dias_gracia);
                    $mora = $state->saldo_capital
                        ->max(Decimal::zero())
                        ->mul($tasaDiaria)
                        ->mul(Decimal::of(max(0, $diasMora)))
                        ->round(2);
                    $detalles[] = [
                        'nro_cuota' => $cuotas[0]->nro_cuota ?? 0,
                        'dias_atraso' => $dias,
                        'dias_mora_aplicables' => max(0, $diasMora),
                        'mora' => $mora,
                    ];
                    $moraTotal = $mora;
                }
            } elseif (in_array($variante, [3, 4], true)) {
                $primeraConCapital = $this->primeraCuotaFueraDeGracia($cuotas, $config, requiereCapital: true);
                if ($primeraConCapital !== null) {
                    $diasAplicables = $primeraConCapital->getDiasMoraAplicables(
                        $config->dias_gracia,
                        $config->mora_corre_durante_gracia,
                    );
                    $base = $variante === 3
                        ? $state->saldo_capital->max(Decimal::zero())
                        : $state->capital_desembolsado->max(Decimal::zero());
                    $mora = $base->mul($tasaDiaria)->mul(Decimal::of($diasAplicables))->round(2);
                    $detalles[] = [
                        'nro_cuota' => $primeraConCapital->nro_cuota,
                        'dias_atraso' => $primeraConCapital->dias_atraso,
                        'dias_mora_aplicables' => $diasAplicables,
                        'mora' => $mora,
                    ];
                    $moraTotal = $mora;
                }
            } elseif (in_array($variante, [5, 8], true)) {
                $primera = $this->primeraCuotaFueraDeGracia($cuotas, $config, requiereCapital: false);
                if ($primera !== null) {
                    $totalCapitalEnMora = Decimal::zero();
                    foreach ($cuotas as $c) {
                        $dApp = $c->getDiasMoraAplicables($config->dias_gracia, $config->mora_corre_durante_gracia);
                        if ($dApp > 0) {
                            $totalCapitalEnMora = $totalCapitalEnMora->add($c->capital_pendiente->max(Decimal::zero()))->round(2);
                        }
                    }

                    $diasAplicables = $primera->getDiasMoraAplicables(
                        $config->dias_gracia,
                        $config->mora_corre_durante_gracia,
                    );

                    if ($variante === 5) {
                        $mora = $totalCapitalEnMora->mul($tasaDiaria)->mul(Decimal::of($diasAplicables))->round(2);
                    } else {
                        $fechaBasePago = ($state->fecha_ultimo_pago ?? $state->fecha_desembolso)->startOfDay();
                        $diasDesdePago = max(0, (int) $fechaBasePago->diffInDays($fechaCorte->startOfDay(), false));
                        $tasaIntAnual = AmortizationSupport::resolverTasaAnualDecimal(
                            $state->tasa_interes,
                            $config->tipo_tasa,
                            $config->periodicidad,
                            $diasCalculo,
                            1,
                        );
                        $mora = $this->tipo8Strategy->calcular(
                            $totalCapitalEnMora,
                            $state->saldo_capital->max(Decimal::zero()),
                            $tasaIntAnual,
                            $diasDesdePago,
                            $tasaAnual,
                            $diasAplicables,
                            $diasCalculo,
                            $fechaCorte,
                        );
                    }

                    $detalles[] = [
                        'nro_cuota' => $primera->nro_cuota,
                        'dias_atraso' => $primera->dias_atraso,
                        'dias_mora_aplicables' => $diasAplicables,
                        'mora' => $mora,
                    ];
                    $moraTotal = $mora;
                }
            } else {
                // Variantes 1, 2, 6 y 9
                $intPendAplicado = false;
                $diasAtrasoIntPend = 0;
                if (
                    $variante === 9
                    && $state->interes_pendiente->isPositive()
                    && $state->fecha_venc_int_pendiente !== null
                    && $fechaCorte->startOfDay()->greaterThan($state->fecha_venc_int_pendiente->startOfDay())
                ) {
                    $diasAtrasoIntPend = $this->calculadorFechas->calcularDiasAtrasoMora(
                        $state->fecha_venc_int_pendiente,
                        $fechaCorte,
                        $state->fecha_vencimiento,
                        $calendario,
                        $config->mora_solo_habiles_vigente,
                    );
                }

                foreach ($cuotas as $cuota) {
                    $diasAplicables = $cuota->getDiasMoraAplicables(
                        $config->dias_gracia,
                        $config->mora_corre_durante_gracia,
                    );
                    if ($diasAplicables <= 0 && !($variante === 9 && $cuota->es_cuota_ancla)) {
                        continue;
                    }

                    $mora = match ($variante) {
                        1 => $cuota->capital_pendiente->max(Decimal::zero())
                            ->add($cuota->interes_pendiente->max(Decimal::zero()))
                            ->mul($tasaDiaria)->mul(Decimal::of($diasAplicables))->round(2),
                        2 => $cuota->capital_pendiente->max(Decimal::zero())
                            ->mul($tasaDiaria)->mul(Decimal::of($diasAplicables))->round(2),
                        6 => $cuota->interes_pendiente->max(Decimal::zero())
                            ->mul($tasaDiaria)->mul(Decimal::of($diasAplicables))->round(2),
                        9 => $cuota->capital_pendiente->max(Decimal::zero())
                            ->mul($tasaDiaria)->mul(Decimal::of(max(0, $diasAplicables)))->round(2),
                        default => Decimal::zero(),
                    };

                    if ($variante === 9 && !$intPendAplicado && $state->interes_pendiente->isPositive() && $diasAtrasoIntPend > 0) {
                        $moraIntPend = $state->interes_pendiente
                            ->mul($tasaDiaria)
                            ->mul(Decimal::of($diasAtrasoIntPend))
                            ->round(2);
                        $mora = $mora->add($moraIntPend)->round(2);
                        $intPendAplicado = true;
                    }

                    $detalles[] = [
                        'nro_cuota' => $cuota->nro_cuota,
                        'dias_atraso' => $cuota->dias_atraso,
                        'dias_mora_aplicables' => max(0, $diasAplicables),
                        'mora' => $mora,
                    ];
                    $moraTotal = $moraTotal->add($mora)->round(2);
                }
            }
        } elseif ($config->tipo_mora === 2) {
            $frecuencia = max(1, $config->frecuencia_dias_mora);
            foreach ($cuotas as $cuota) {
                $diasAplicables = $cuota->getDiasMoraAplicables(
                    $config->dias_gracia,
                    $config->mora_corre_durante_gracia,
                );
                if ($diasAplicables <= 0) {
                    continue;
                }
                $bloques = (int) floor($diasAplicables / $frecuencia);
                if ($bloques <= 0) {
                    continue;
                }
                $mora = $valorMora->mul(Decimal::of($bloques))->round(2);
                $detalles[] = [
                    'nro_cuota' => $cuota->nro_cuota,
                    'dias_atraso' => $cuota->dias_atraso,
                    'dias_mora_aplicables' => $diasAplicables,
                    'mora' => $mora,
                ];
                $moraTotal = $moraTotal->add($mora)->round(2);
            }
        } elseif ($config->tipo_mora === 3) {
            $frecuencia = max(1, $config->frecuencia_dias_mora);
            $cuotaMasAtrasada = $this->encontrarCuotaMasAtrasada($cuotas, $config);
            if ($cuotaMasAtrasada !== null) {
                $diasAplicables = $cuotaMasAtrasada->getDiasMoraAplicables(
                    $config->dias_gracia,
                    $config->mora_corre_durante_gracia,
                );
                $bloques = (int) floor($diasAplicables / $frecuencia);
                if ($bloques > 0) {
                    $mora = $valorMora->mul(Decimal::of($bloques))->round(2);
                    $detalles[] = [
                        'nro_cuota' => $cuotaMasAtrasada->nro_cuota,
                        'dias_atraso' => $cuotaMasAtrasada->dias_atraso,
                        'dias_mora_aplicables' => $diasAplicables,
                        'mora' => $mora,
                    ];
                    $moraTotal = $mora;
                }
            }
        }

        // Aplicar topes opcionales descontando mora acumulada histórica
        [$moraCapada, $topeAplicado] = $this->aplicarTopes($config, $state, $moraTotal);

        return new ResultadoMora($moraCapada, $detalles, $topeAplicado);
    }

    /**
     * Caso #14 — Recálculo post-pago de mora en Tipo 9 tras actualizar INT_PENDIENTE.
     *
     * @param DatosCuotaMoraDTO[] $cuotasActualizadas
     */
    public function recalcularPostPagoTipo9(
        ProductoConfig $config,
        CreditoState $stateActualizado,
        array $cuotasActualizadas,
        CarbonImmutable $fechaCorte,
        CalendarioConfig $calendario,
    ): ResultadoMora {
        return $this->calcular($config, $stateActualizado, $cuotasActualizadas, $fechaCorte, $calendario);
    }

    /**
     * @param DatosCuotaMoraDTO[] $cuotas
     * @return DatosCuotaMoraDTO[]
     */
    private function inyectarCuotaAnclaTipo9SiAplica(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotas,
        CarbonImmutable $fechaCorte,
        CalendarioConfig $calendario,
    ): array {
        if (
            !$state->interes_pendiente->isPositive()
            || $state->fecha_venc_int_pendiente === null
            || !$fechaCorte->startOfDay()->greaterThan($state->fecha_venc_int_pendiente->startOfDay())
        ) {
            return $cuotas;
        }

        foreach ($cuotas as $cuota) {
            if ($cuota->es_cuota_ancla || $cuota->dias_atraso > 0) {
                return $cuotas;
            }
        }

        $diasAtraso = $this->calculadorFechas->calcularDiasAtrasoMora(
            $state->fecha_venc_int_pendiente,
            $fechaCorte,
            $state->fecha_vencimiento,
            $calendario,
            $config->mora_solo_habiles_vigente,
        );

        if ($diasAtraso <= 0) {
            return $cuotas;
        }

        $cuotas[] = new DatosCuotaMoraDTO(
            cuota_id: null,
            nro_cuota: 0,
            fecha_vencimiento: $state->fecha_venc_int_pendiente,
            dias_atraso: $diasAtraso,
            capital_pendiente: Decimal::zero(),
            interes_pendiente: $state->interes_pendiente,
            gastos_pendientes: Decimal::zero(),
            es_cuota_ancla: true,
        );

        return $cuotas;
    }

    /**
     * @param DatosCuotaMoraDTO[] $cuotas
     */
    private function primeraCuotaFueraDeGracia(
        array $cuotas,
        ProductoConfig $config,
        bool $requiereCapital,
    ): ?DatosCuotaMoraDTO {
        foreach ($cuotas as $cuota) {
            if ($requiereCapital && !$cuota->capital_pendiente->isPositive()) {
                continue;
            }
            $diasAplicables = $cuota->getDiasMoraAplicables(
                $config->dias_gracia,
                $config->mora_corre_durante_gracia,
            );
            if ($diasAplicables > 0) {
                return $cuota;
            }
        }

        return null;
    }

    /**
     * @param DatosCuotaMoraDTO[] $cuotas
     */
    private function encontrarCuotaMasAtrasada(array $cuotas, ProductoConfig $config): ?DatosCuotaMoraDTO
    {
        $elegida = null;
        $maxDias = 0;

        foreach ($cuotas as $cuota) {
            $diasAplicables = $cuota->getDiasMoraAplicables(
                $config->dias_gracia,
                $config->mora_corre_durante_gracia,
            );
            if ($diasAplicables > $maxDias) {
                $maxDias = $diasAplicables;
                $elegida = $cuota;
            }
        }

        return $elegida;
    }

    /**
     * @return array{0: Decimal, 1: bool}
     */
    private function aplicarTopes(ProductoConfig $config, CreditoState $state, Decimal $moraTotal): array
    {
        $tope = null;

        if ($config->mora_maxima_pct !== null) {
            $topePct = $state->saldo_capital
                ->max(Decimal::zero())
                ->mul(Decimal::of($config->mora_maxima_pct))
                ->div('100')
                ->round(2);
            $tope = $tope === null ? $topePct : $tope->min($topePct);
        }

        if ($config->mora_maxima_monto !== null) {
            $topeMonto = Decimal::of($config->mora_maxima_monto)->round(2);
            $tope = $tope === null ? $topeMonto : $tope->min($topeMonto);
        }

        if ($tope === null) {
            return [$moraTotal->round(2), false];
        }

        $disponible = $tope->sub($state->mora_acumulada_historica)->max(Decimal::zero())->round(2);
        if ($moraTotal->gt($disponible)) {
            return [$disponible, true];
        }

        return [$moraTotal->round(2), false];
    }
}
