<?php

namespace App\Services;

use App\Models\ConfiguracionSistema;
use App\Models\CreditoPrendario;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPlanPago;
use App\Models\PlanInteresCategoria;
use App\Models\ParametrizacionMora;
use App\Services\MoraService;
use App\Models\IdempotencyKey;
use App\Services\CajaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PagoService
{
    /**
     * ============================================================================
     * CÁLCULO DE DEUDA AL DÍA
     * ============================================================================
     *
     * LÓGICA DE MORA:
     * - La mora se genera cuando: fecha_actual > fecha_vencimiento + días_gracia
     * - Cálculo mora %: Capital activo * (TasaMora% diaria) * DíasMora
     *   (config mora_porcentaje_es_diario; default true = no divide entre 30)
     * - Los días de mora = max(0, días desde vencimiento - días de gracia)
     *
     * LÓGICA DE INTERÉS:
     * - El interés se calcula por periodo completo (mes/quincena/semana iniciada = cobrada)
     * - Interés = Capital * TasaInterés% * NúmeroPeriodos
     *
     * @param CreditoPrendario $credito
     * @param Carbon|null $fechaCalculo
     * @return array
     */
    public function calcularDeudaAlDia(CreditoPrendario $credito, ?Carbon $fechaCalculo = null, ?float $descuentoPorcentajeManual = null): array
    {
        $fechaCalculo = $fechaCalculo ?? Carbon::now();
        $fechaBase = $credito->fecha_ultimo_pago ?? $credito->fecha_desembolso;

        if (!$fechaBase && $this->debeUsarInteresEscalonadoSemanal($credito) && $credito->fecha_vencimiento) {
            // Créditos migrados sin fecha_desembolso: deducir inicio de ciclo como fecha_vencimiento - plazo_dias (28 días)
            $plazoCiclo = ((int) ($credito->plazo_dias ?? 28)) > 0 ? (int) $credito->plazo_dias : 28;
            $fechaBase = Carbon::parse($credito->fecha_vencimiento)->subDays($plazoCiclo);
        }

        if (!$fechaBase) {
            $fechaBase = $credito->fecha_solicitud ?? Carbon::now();
        }

        $fechaCalculoDay = $fechaCalculo->copy()->startOfDay();
        $fechaBaseDay = Carbon::parse($fechaBase)->startOfDay();
        $diasTranscurridos = (int) max(1, abs($fechaCalculoDay->diffInDays($fechaBaseDay)));

        // Si existe plan de pagos, usar saldos pendientes reales para mantener coherencia
        // entre el detalle del crédito y el modal de registro de pago.
        $cuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        if ($cuotasPendientes->isNotEmpty()) {
            $capitalPendiente = 0.0;
            $interesTotal = 0.0;
            $moraTotal = 0.0;
            $otrosTotal = 0.0;
            $diasMora = 0;
            $diasGracia = max(0, (int) ($credito->dias_gracia ?? 0));
            $paramMora = ParametrizacionMora::obtenerConfiguracion($credito->sucursal_id);
            $moraService = app(MoraService::class);

            foreach ($cuotasPendientes as $cuota) {
                $capitalPendienteCuota = (float) ($cuota->capital_pendiente ?? max(0, ((float) $cuota->capital_proyectado - (float) ($cuota->capital_pagado ?? 0))));
                $interesPendienteCuota = (float) ($cuota->interes_pendiente ?? max(0, ((float) $cuota->interes_proyectado - (float) ($cuota->interes_pagado ?? 0))));
                $moraPendienteCuota = (float) ($cuota->mora_pendiente ?? max(0, ((float) ($cuota->mora_proyectada ?? 0) - (float) ($cuota->mora_pagada ?? 0))));
                $otrosPendienteCuota = (float) ($cuota->otros_cargos_pendientes ?? max(0, ((float) ($cuota->otros_cargos_proyectados ?? 0) - (float) ($cuota->otros_cargos_pagados ?? 0))));

                $capitalPendiente += max(0, $capitalPendienteCuota);
                $interesTotal += max(0, $interesPendienteCuota);
                $moraTotal += max(0, $moraPendienteCuota);
                $otrosTotal += max(0, $otrosPendienteCuota);

                $diasMoraCuota = (int) ($cuota->dias_mora ?? 0);
                if ($diasMoraCuota <= 0 && $cuota->fecha_vencimiento && $fechaCalculo->gt($cuota->fecha_vencimiento)) {
                    $diasMoraCuota = $moraService->calcularDiasLaboralesMora(
                        $cuota->fecha_vencimiento,
                        $fechaCalculo,
                        $diasGracia,
                        $paramMora
                    );
                }
                $diasMora = max($diasMora, $diasMoraCuota);
            }

            // Si el plan de pagos tiene cuotas de solo interés (ej: refrendo o gracia) donde capital es 0,
            // asegurar que la liquidación total tome el capital pendiente real del crédito
            if ($capitalPendiente <= 0 && (float) $credito->capital_pendiente > 0) {
                $capitalPendiente = (float) $credito->capital_pendiente;
            }

            $periodosCobrar = $this->calcularPeriodos($diasTranscurridos, $credito->tipo_interes);
            $primeraCuota = $cuotasPendientes->first();

            $cuotaCapital = round((float) ($primeraCuota->capital_pendiente ?? 0), 2);
            // Si el crédito tiene 1 sola cuota pendiente y su capital estaba en 0 pero el crédito tiene capital pendiente real:
            if ($cuotaCapital <= 0 && $cuotasPendientes->count() === 1 && (float) $credito->capital_pendiente > 0) {
                $cuotaCapital = (float) $credito->capital_pendiente;
            }

            $cuotaInteres = round((float) ($primeraCuota->interes_pendiente ?? 0), 2);
            $cuotaMora = round((float) ($primeraCuota->mora_pendiente ?? 0), 2);
            $cuotaGastos = round((float) ($primeraCuota->otros_cargos_pendientes ?? 0), 2);

            $interesPorPeriodo = $cuotaInteres;
            if ($interesPorPeriodo <= 0) {
                $tasaPorPeriodo = $this->calcularTasaPorPeriodo(
                    (float) $credito->tasa_interes,
                    (string) $credito->tipo_interes,
                    $credito->plan_interes_id,
                    $credito
                );
                $interesPorPeriodo = max(0, round($capitalPendiente * $tasaPorPeriodo, 2));
                if ($cuotaInteres <= 0) {
                    $cuotaInteres = $interesPorPeriodo;
                }
            }

            // Regla de interés escalonado semanal (Crediprendas / config credito_interes_escalonado_semanal):
            // - Días 1-28: bloques de 7 días (1, 2, 3 o 4 semanas), sin mora.
            // - Días > 28 (vencido): 4 semanas + días adicionales a tasa diaria (tasa_semanal / 7), sin doble mora de cuota #1.
            $interesDiarioHabilitado = false;
            $diasEfectivos = $diasTranscurridos;

            if ($this->debeUsarInteresEscalonadoSemanal($credito)) {
                $calculoSemanal = $this->calcularInteresEscalonadoSemanal($credito, $capitalPendiente, $diasTranscurridos);
                $interesTotal = $calculoSemanal['interes'];
                $interesPorPeriodo = $calculoSemanal['interes'];
                $cuotaInteres = $calculoSemanal['interes'];
                $periodosCobrar = $calculoSemanal['semanas'];
                $diasMora = $calculoSemanal['dias_vencidos'];
                $moraTotal = 0.0;
                $cuotaMora = 0.0;
            } else {
                // Interés diario solo si aplica. Con tasa por período directa (PrendaMás quincenal)
                // o créditos semanal/quincenal: respetar el interés del plan (ej. Q68.76),
                // NO recalcular por días (eso daba Q50.42 y rompía el ticket).
                $interesDiarioHabilitado = $this->debeUsarInteresDiarioProrrateado($credito);
                $diasMinimos = (int) ConfiguracionSistema::obtener('credito_interes_diario_dias_minimos', 1);
                $diasEfectivos = (int) max($diasMinimos, $diasTranscurridos);

                if ($interesDiarioHabilitado) {
                    $tasaDiaria = (($credito->tasa_interes / 100) / 30);
                    $interesDiarioDevengado = round($capitalPendiente * $tasaDiaria * $diasEfectivos, 2);
                    $interesTotal = $interesDiarioDevengado;
                    $interesPorPeriodo = $interesDiarioDevengado;
                    $cuotaInteres = $interesDiarioDevengado;
                } else {
                    // Mantener interés del plan / período pactado
                    $interesTotal = round($interesTotal > 0 ? $interesTotal : $cuotaInteres, 2);
                    $interesPorPeriodo = round($interesPorPeriodo, 2);
                    $cuotaInteres = round($cuotaInteres, 2);
                }
            }

            // === DESCUENTO EN INTERESES (MANUAL EN PAGO O PROMOCIONAL / PACTADO) ===
            if ($descuentoPorcentajeManual !== null && $descuentoPorcentajeManual >= 0) {
                $montoDescManual = round($interesTotal * ($descuentoPorcentajeManual / 100), 2);
                $promoInfo = [
                    'aplicada' => $descuentoPorcentajeManual > 0,
                    'dia_semana' => '',
                    'dia_semana_en' => '',
                    'porcentaje_descuento' => $descuentoPorcentajeManual,
                    'monto_descuento' => $montoDescManual,
                    'interes_original' => round($interesTotal, 2),
                    'interes_con_descuento' => max(0, round($interesTotal - $montoDescManual, 2)),
                    'descripcion' => 'Descuento aplicado en el momento del pago',
                ];
            } else {
                $promoInfo = $this->calcularDescuentoPromocional($interesTotal, $fechaCalculo, $credito);
            }
            $descuentoInteres = $promoInfo['monto_descuento'];
            $interesTotalConDescuento = max(0, round($interesTotal - $descuentoInteres, 2));

            // Descuento promocional aplicado a la cuota actual
            $descuentoCuotaInteres = 0.0;
            if ($promoInfo['aplicada'] && $promoInfo['porcentaje_descuento'] > 0 && $cuotaInteres > 0) {
                $descuentoCuotaInteres = round($cuotaInteres * ($promoInfo['porcentaje_descuento'] / 100), 2);
            }
            $cuotaInteresConDescuento = max(0, round($cuotaInteres - $descuentoCuotaInteres, 2));
            $montoCuotaActual = round($cuotaCapital + $cuotaInteresConDescuento + $cuotaMora + $cuotaGastos, 2);

            $minimoRenovacion = $moraTotal + $interesPorPeriodo + $otrosTotal;
            $totalPagar = $capitalPendiente + $interesTotalConDescuento + $moraTotal + $otrosTotal;
            $totalRecalculado = round($capitalPendiente + $interesTotalConDescuento + $moraTotal + $otrosTotal, 2);
            $totalParaLiquidar = round($totalPagar, 2);
            $diferenciaTotal = round($totalParaLiquidar - $totalRecalculado, 2);

            $simulacionesProximas = $this->calcularSimulacionesProximas($credito, $capitalPendiente, $moraTotal, $otrosTotal, $fechaBase);

            $debugCuotas = $cuotasPendientes->map(function ($cuota) {
                return [
                    'numero_cuota' => (int) $cuota->numero_cuota,
                    'estado' => (string) $cuota->estado,
                    'fecha_vencimiento' => $cuota->fecha_vencimiento?->format('Y-m-d'),
                    'capital_pendiente' => round((float) ($cuota->capital_pendiente ?? 0), 2),
                    'interes_pendiente' => round((float) ($cuota->interes_pendiente ?? 0), 2),
                    'mora_pendiente' => round((float) ($cuota->mora_pendiente ?? 0), 2),
                    'otros_pendiente' => round((float) ($cuota->otros_cargos_pendientes ?? 0), 2),
                    'monto_pendiente' => round((float) ($cuota->monto_pendiente ?? 0), 2),
                ];
            })->values()->all();

            return [
                'fecha_calculo' => $fechaCalculo->format('Y-m-d'),
                'dias_transcurridos' => $diasTranscurridos,
                'periodos_cobrados' => $periodosCobrar,
                'tipo_periodo' => $credito->tipo_interes,
                'capital_pendiente' => round($capitalPendiente, 2),
                'interes_acumulado' => round($interesTotalConDescuento, 2),
                'interes_original' => round($interesTotal, 2),
                'interes_periodo_actual' => round($interesPorPeriodo, 2),
                'mora_acumulada' => round($moraTotal, 2),
                'otros_acumulados' => round($otrosTotal, 2),
                'dias_mora' => $diasMora,
                'total_para_liquidar' => $totalParaLiquidar,
                'minimo_renovacion' => round($minimoRenovacion, 2),
                'interes_por_periodo' => round($interesPorPeriodo, 2),
                'monto_cuota_actual' => round($montoCuotaActual, 2),
                'cuota_capital' => $cuotaCapital,
                'cuota_interes' => $cuotaInteresConDescuento,
                'cuota_interes_original' => $cuotaInteres,
                'descuento_cuota_interes' => $descuentoCuotaInteres,
                'cuota_mora' => $cuotaMora,
                'cuota_gastos' => $cuotaGastos,
                'cuota_numero' => $primeraCuota?->numero_cuota,
                'fecha_vencimiento' => $credito->fecha_vencimiento?->format('Y-m-d'),
                'en_mora' => ($diasMora > 0) || ($moraTotal > 0),
                'interes_diario_habilitado' => $interesDiarioHabilitado,
                'dias_efectivos_calculo' => $diasEfectivos,
                'descuento_promocional' => $descuentoInteres,
                'descuento_interes' => $descuentoInteres,
                'porcentaje_descuento_interes' => (float) ($promoInfo['porcentaje_descuento'] ?? 0),
                'es_dia_promocion' => (bool) ($promoInfo['aplicada'] ?? false),
                'descripcion_promocion' => $promoInfo['descripcion'] ?? '',
                'promocion_interes' => $promoInfo,
                'simulaciones_proximas' => $simulacionesProximas,
                'debug_calculo' => [
                    'usa_plan_pagos' => true,
                    'fecha_base' => $fechaBase?->format('Y-m-d'),
                    'dias_transcurridos' => $diasTranscurridos,
                    'interes_diario_habilitado' => $interesDiarioHabilitado,
                    'descuento_promocional' => $descuentoInteres,
                    'cuotas_pendientes_count' => $cuotasPendientes->count(),
                    'capital_total' => round($capitalPendiente, 2),
                    'interes_total' => round($interesTotalConDescuento, 2),
                    'interes_bruto' => round($interesTotal, 2),
                    'mora_total' => round($moraTotal, 2),
                    'otros_total' => round($otrosTotal, 2),
                    'total_para_liquidar' => $totalParaLiquidar,
                    'total_recalculado' => $totalRecalculado,
                    'diferencia_total' => $diferenciaTotal,
                    'incluye_otros' => true,
                    'cuotas' => $debugCuotas,
                ],
                'opciones_adelanto' => $this->calcularOpcionesRenovacion($credito, $interesPorPeriodo, $minimoRenovacion),
                'opciones_cuotas_adelanto' => $this->calcularOpcionesCuotasAdelanto($credito),
            ];
        }

        // ============== CÁLCULO DE INTERÉS ==============
        $tasaInteres = $credito->tasa_interes / 100;
        $periodosCobrar = $this->calcularPeriodos($diasTranscurridos, $credito->tipo_interes);

        // Interés Devengado = Capital * Tasa * Periodos
        $interesDevengado = $credito->capital_pendiente * $tasaInteres * $periodosCobrar;

        // ============== CÁLCULO DE MORA ==============
        $moraDevengada = 0;
        $diasMora = 0;

        if ($credito->fecha_vencimiento && $fechaCalculo->gt($credito->fecha_vencimiento)) {
            $diasGracia = max(0, (int) ($credito->dias_gracia ?? 0));

            // Usar parametrización de mora para días laborales
            $paramMora = ParametrizacionMora::obtenerConfiguracion($credito->sucursal_id);
            $moraService = app(MoraService::class);
            $diasMora = $moraService->calcularDiasLaboralesMora(
                $credito->fecha_vencimiento,
                $fechaCalculo,
                $diasGracia,
                $paramMora
            );

            if ($diasMora > 0) {
                $moraConfig = $this->resolverConfiguracionMora($credito);
                $tipoMora = $moraConfig['tipo_mora'];
                $tasaMoraCredito = $moraConfig['tasa_mora'];
                $moraMontoFijo = $moraConfig['mora_monto_fijo'];

                if ($tipoMora === 'monto_fijo' && $moraMontoFijo > 0) {
                    $moraDevengada = $moraMontoFijo * $diasMora;
                } elseif ($tipoMora === 'porcentaje' && $tasaMoraCredito > 0) {
                    $baseCapital = $moraService->resolverCapitalActivoParaMora($credito);
                    $moraDevengada = $baseCapital * $moraService->tasaMoraDiariaDecimal($tasaMoraCredito) * $diasMora;
                }
            }
        }

        // ============== TOTALES ==============
        $interesDiarioHabilitado = $this->debeUsarInteresDiarioProrrateado($credito);
        $diasMinimos = (int) ConfiguracionSistema::obtener('credito_interes_diario_dias_minimos', 1);
        $diasEfectivos = (int) max($diasMinimos, $diasTranscurridos);
        $interesDevengado = 0.0;

        if ($this->debeUsarInteresEscalonadoSemanal($credito)) {
            $calculoSemanal = $this->calcularInteresEscalonadoSemanal($credito, (float) $credito->capital_pendiente, $diasTranscurridos);
            $interesDevengado = $calculoSemanal['interes'];
            $periodosCobrar = $calculoSemanal['semanas'];
            $diasMora = $calculoSemanal['dias_vencidos'];
            $moraDevengada = 0.0;
        } elseif ($interesDiarioHabilitado) {
            $tasaDiaria = (($credito->tasa_interes / 100) / 30);
            $interesDevengado = round((float) $credito->capital_pendiente * $tasaDiaria * $diasEfectivos, 2);
        } else {
            $tasaPorPeriodoFallback = $this->calcularTasaPorPeriodo(
                (float) $credito->tasa_interes,
                (string) $credito->tipo_interes,
                $credito->plan_interes_id,
                $credito
            );
            $interesDevengado = round((float) $credito->capital_pendiente * $tasaPorPeriodoFallback * max(1, $periodosCobrar), 2);
        }

        // Sumar intereses/mora históricos no pagados
        $interesHistorico = max(0, ($credito->interes_generado ?? 0) - ($credito->interes_pagado ?? 0));
        $moraHistorica = max(0, ($credito->mora_generada ?? 0) - ($credito->mora_pagada ?? 0));

        $interesTotal = $interesHistorico + $interesDevengado;
        $moraTotal = $moraHistorica + $moraDevengada;

        // === DESCUENTO PROMOCIONAL EN INTERESES (LUNES / MARTES / PARAMETRIZABLE) ===
        $promoInfo = $this->calcularDescuentoPromocional($interesTotal, $fechaCalculo, $credito);
        $descuentoInteres = $promoInfo['monto_descuento'];
        $interesTotalConDescuento = max(0, round($interesTotal - $descuentoInteres, 2));

        $otrosTotal = max(0, (float) ($credito->otros_cargos_pendientes ?? 0));
        $totalPagar = $credito->capital_pendiente + $interesTotalConDescuento + $moraTotal + $otrosTotal;
        $totalRecalculado = round((float) $credito->capital_pendiente + $interesTotalConDescuento + $moraTotal + $otrosTotal, 2);
        $totalParaLiquidar = round($totalPagar, 2);
        $diferenciaTotal = round($totalParaLiquidar - $totalRecalculado, 2);

        // Interés por un periodo (para cálculo de adelantos y renovación)
        if ($this->debeUsarInteresEscalonadoSemanal($credito)) {
            $interesPorPeriodo = $interesDevengado;
        } else {
            // Usar tasa convertida al período correcto (mensual, semanal, etc., respetando Prendamás)
            $tasaPorPeriodo = $this->calcularTasaPorPeriodo($credito->tasa_interes, $credito->tipo_interes, $credito->plan_interes_id, $credito);
            $interesPorPeriodo = $credito->capital_pendiente * $tasaPorPeriodo;
        }

        // Renovación = pagar interés de nuevos períodos + mora + otros acumulados
        $minimoRenovacion = $moraTotal + $interesPorPeriodo + $otrosTotal;

        // Primera cuota no pagada (para tipo CUOTA)
        $primeraCuota = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->first();

        $montoCuotaActual = 0;
        $cuotaCapital = 0;
        $cuotaInteres = 0;
        $cuotaMora = 0;
        $cuotaGastos = 0;
        if ($primeraCuota) {
            $cuotaCapital = round((float) $primeraCuota->capital_pendiente, 2);
            $cuotaInteres = round((float) $primeraCuota->interes_pendiente, 2);
            $cuotaMora = round((float) $primeraCuota->mora_pendiente, 2);
            $cuotaGastos = round((float) ($primeraCuota->otros_cargos_pendientes ?? 0), 2);
            $montoCuotaActual = round($cuotaCapital + $cuotaInteres + $cuotaMora + $cuotaGastos, 2);
        }

        return [
            'fecha_calculo' => $fechaCalculo->format('Y-m-d'),
            'dias_transcurridos' => $diasTranscurridos,
            'periodos_cobrados' => $periodosCobrar,
            'tipo_periodo' => $credito->tipo_interes,
            'capital_pendiente' => round($credito->capital_pendiente, 2),
            'interes_acumulado' => round($interesTotalConDescuento, 2),
            'interes_original' => round($interesTotal, 2),
            'interes_periodo_actual' => round($interesDevengado, 2),
            'mora_acumulada' => round($moraTotal, 2),
            'otros_acumulados' => round($otrosTotal, 2),
            'dias_mora' => $diasMora,
            'total_para_liquidar' => $totalParaLiquidar,
            'minimo_renovacion' => round($minimoRenovacion, 2),
            'interes_por_periodo' => round($interesPorPeriodo, 2),
            'monto_cuota_actual' => round($montoCuotaActual, 2),
            'cuota_capital' => $cuotaCapital,
            'cuota_interes' => $cuotaInteres,
            'cuota_mora' => $cuotaMora,
            'cuota_gastos' => $cuotaGastos,
            'cuota_numero' => $primeraCuota?->numero_cuota,
            'fecha_vencimiento' => $credito->fecha_vencimiento?->format('Y-m-d'),
            'en_mora' => $diasMora > 0,
            'interes_diario_habilitado' => $interesDiarioHabilitado,
            'dias_efectivos_calculo' => $diasEfectivos,
            'descuento_promocional' => $descuentoInteres,
            'descuento_interes' => $descuentoInteres,
            'porcentaje_descuento_interes' => (float) ($promoInfo['porcentaje_descuento'] ?? 0),
            'es_dia_promocion' => (bool) ($promoInfo['aplicada'] ?? false),
            'descripcion_promocion' => $promoInfo['descripcion'] ?? '',
            'promocion_interes' => $promoInfo,
            'simulaciones_proximas' => $this->calcularSimulacionesProximas($credito, (float) $credito->capital_pendiente, $moraTotal, $otrosTotal, $fechaBase),
            'debug_calculo' => [
                'usa_plan_pagos' => false,
                'fecha_base' => $fechaBase?->format('Y-m-d'),
                'dias_transcurridos' => $diasTranscurridos,
                'interes_diario_habilitado' => $interesDiarioHabilitado,
                'descuento_promocional' => $descuentoInteres,
                'tasa_mensual' => round((float) $credito->tasa_interes, 4),
                'tipo_interes' => (string) $credito->tipo_interes,
                'periodos_cobrados' => $periodosCobrar,
                'capital_total' => round((float) $credito->capital_pendiente, 2),
                'interes_total' => round($interesTotalConDescuento, 2),
                'interes_bruto' => round($interesTotal, 2),
                'mora_total' => round($moraTotal, 2),
                'otros_total' => round($otrosTotal, 2),
                'total_para_liquidar' => $totalParaLiquidar,
                'total_recalculado' => $totalRecalculado,
                'diferencia_total' => $diferenciaTotal,
                'incluye_otros' => true,
            ],
            // Opciones para renovación (pagos de interés adelantado)
            'opciones_adelanto' => $this->calcularOpcionesRenovacion($credito, $interesPorPeriodo, $minimoRenovacion),
            // Opciones para adelanto de cuotas completas
            'opciones_cuotas_adelanto' => $this->calcularOpcionesCuotasAdelanto($credito),
        ];
    }

    /**
     * Proyecciones de liquidación para días futuros (retirado a solicitud del cliente)
     */
    public function calcularSimulacionesProximas(CreditoPrendario $credito, float $capitalPendiente, float $moraTotal, float $otrosTotal, ?Carbon $fechaBase = null): array
    {
        return [];
    }

    /**
     * Evalúa y calcula descuentos promocionales parametrizables sobre intereses (siempre que estén configurados o pactados en el crédito)
     */
    public function calcularDescuentoPromocional(float $interesBase, Carbon $fechaCalculo, ?CreditoPrendario $credito = null): array
    {
        $diaSemanaIngles = strtolower($fechaCalculo->englishDayOfWeek);
        $diasMap = [
            'monday' => 'lunes',
            'tuesday' => 'martes',
            'wednesday' => 'miercoles',
            'thursday' => 'jueves',
            'friday' => 'viernes',
            'saturday' => 'sabado',
            'sunday' => 'domingo',
        ];
        $diaSemanaEspanol = $diasMap[$diaSemanaIngles] ?? $diaSemanaIngles;

        // Promo por día (lunes/martes) deshabilitada: no aplica nunca.
        // Solo se respeta descuento pactado en el crédito (si existe).
        $pctCredito = $credito ? (float) ($credito->porcentaje_descuento_interes ?? $credito->descuento_interes_porcentaje ?? 0) : 0;
        if ($pctCredito > 0 && $interesBase > 0) {
            $montoDescuento = round($interesBase * ($pctCredito / 100), 2);
            return [
                'aplicada' => true,
                'dia_semana' => $diaSemanaEspanol,
                'dia_semana_en' => $diaSemanaIngles,
                'porcentaje_descuento' => $pctCredito,
                'monto_descuento' => $montoDescuento,
                'interes_original' => round($interesBase, 2),
                'interes_con_descuento' => max(0, round($interesBase - $montoDescuento, 2)),
                'descripcion' => $credito->descuento_interes_motivo ?? 'Descuento pactado en crédito',
            ];
        }

        return [
            'aplicada' => false,
            'dia_semana' => $diaSemanaEspanol,
            'dia_semana_en' => $diaSemanaIngles,
            'porcentaje_descuento' => 0,
            'monto_descuento' => 0,
            'interes_original' => round($interesBase, 2),
            'interes_con_descuento' => round($interesBase, 2),
            'descripcion' => '',
        ];
    }

    /**
     * Calcula los periodos a cobrar según el tipo de interés
     */
    private function calcularPeriodos(int $dias, string $tipoInteres): int
    {
        return match ($tipoInteres) {
            'semanal' => max(1, ceil($dias / 7)),
            'quincenal' => max(1, ceil($dias / 15)),
            'diario' => $dias,
            default => max(1, ceil($dias / 30)), // mensual por defecto
        };
    }

    /**
     * Regla de interés escalonado semanal (exclusiva para Crediprendas o tenants que activen
     * 'credito_interes_escalonado_semanal' en configuraciones_sistema):
     * - Días 1-7: 1 semana, 8-14: 2 semanas, 15-21: 3 semanas, 22-28+: 4 semanas completas.
     */
    public function debeUsarInteresEscalonadoSemanal(?CreditoPrendario $credito = null): bool
    {
        try {
            $configVal = ConfiguracionSistema::obtener('credito_interes_escalonado_semanal', null);
            if ($configVal !== null) {
                return filter_var($configVal, FILTER_VALIDATE_BOOLEAN);
            }
        } catch (\Throwable) {}

        return \App\Http\Controllers\CreditoPrendarioController::esOrganizacionCrediprendas();
    }

    /**
     * Calcula el interés escalonado por semana (estilo PrendaFlex / Crediprendas):
     * - Dentro de los 28 días: bloques cerrados de 7 días (1, 2, 3 o 4 semanas).
     * - Pasados los 28 días: 4 semanas completas + días adicionales a tasa diaria (tasa_semanal / 7).
     * Soporta tanto créditos con tasa semanal directa (ej. 2.80%, 3.92%) como migrados con tasa de 28 días/mensual (ej. 11.20% / 4).
     */
    private function calcularInteresEscalonadoSemanal(CreditoPrendario $credito, float $capitalPendiente, int $diasTranscurridos): array
    {
        $dias = max(1, $diasTranscurridos);
        $tasa = (float) ($credito->tasa_interes ?? 0);
        $tipo = strtolower((string) ($credito->tipo_interes ?? 'mensual'));

        // Si el crédito se guardó como semanal (ej. 2.80%, 3.92%, 3.36%), esa ya es la tasa de 1 semana.
        // Si se guardó como mensual o cada_28_dias (ej. 11.20%, 15.68%, 13.44%), se divide entre 4 semanas.
        $tasaSemanalDecimal = match ($tipo) {
            'semanal' => $tasa / 100,
            'quincenal', 'catorcenal' => ($tasa / 100) / 2,
            default => ($tasa / 100) / 4,
        };

        if ($dias <= 28) {
            $semanas = (int) min(4, max(1, ceil($dias / 7)));
            $interes = round(max(0, $capitalPendiente) * $tasaSemanalDecimal * $semanas, 2);
            $diasVencidos = 0;
        } else {
            // Pasado el día 28: 4 semanas (28 días) + días adicionales a tasa diaria (tasa_semanal / 7)
            $semanas = (int) ceil($dias / 7);
            $interes = round(max(0, $capitalPendiente) * ($tasaSemanalDecimal / 7) * $dias, 2);
            $diasVencidos = $dias - 28;
        }

        return [
            'semanas' => $semanas,
            'dias_vencidos' => $diasVencidos,
            'tasa_semanal_decimal' => $tasaSemanalDecimal,
            'interes' => $interes,
        ];
    }

    /**
     * Si debe prorratear interés por día (capital × tasa/30 × días).
     * NO aplica cuando:
     * - modo mensual
     * - tasa por período directa (PrendaMás: 7.64% quincenal = Q68.76, no Q50.42)
     * - tipo semanal/quincenal/catorcenal/28 días (interés pactado por período del plan)
     */
    private function debeUsarInteresDiarioProrrateado(?CreditoPrendario $credito = null): bool
    {
        $modoCalculo = (string) ConfiguracionSistema::obtener('credito_modo_calculo_interes', '');
        if ($modoCalculo === 'mensual') {
            return false;
        }

        $tasaDirecta = filter_var(
            ConfiguracionSistema::obtener('credito_tasa_por_periodo_directa', false),
            FILTER_VALIDATE_BOOLEAN
        );
        if ($tasaDirecta) {
            return false;
        }

        $tipo = strtolower((string) ($credito?->tipo_interes ?? ''));
        if (in_array($tipo, ['quincenal', 'semanal', 'catorcenal', 'cada_28_dias'], true)) {
            return false;
        }

        $habilitado = ConfiguracionSistema::obtener('credito_interes_diario_habilitado', true);
        return filter_var($habilitado, FILTER_VALIDATE_BOOLEAN) || $modoCalculo === 'diario' || $modoCalculo === '';
    }

    /**
     * Convierte la tasa anual a tasa por período
     */
    private function calcularTasaPorPeriodo(float $tasaMensual, string $tipoInteres, $planIdOObjeto = null, ?CreditoPrendario $credito = null): float
    {
        // Si el tenant o el plan tiene configurado el cálculo directo por período:
        if (\App\Http\Controllers\CreditoPrendarioController::debeAplicarTasaDirectaPorPeriodo($planIdOObjeto ?? $credito)) {
            return $tasaMensual / 100;
        }

        switch ($tipoInteres) {
            case 'diario':
                return ($tasaMensual / 30) / 100;
            case 'semanal':
                return ($tasaMensual / 4) / 100;
            case 'catorcenal':
                return ($tasaMensual / 2.14) / 100;
            case 'quincenal':
                return ($tasaMensual / 2) / 100;
            case 'cada_28_dias':
                return ($tasaMensual * (28 / 30)) / 100;
            case 'mensual':
            default:
                return $tasaMensual / 100;
        }
    }

    /**
     * Obtiene la configuracion de mora efectiva del credito, con fallback al plan.
     */
    private function resolverConfiguracionMora(CreditoPrendario $credito): array
    {
        $tipoMora = (string) ($credito->tipo_mora ?? '');
        $tasaMora = (float) ($credito->tasa_mora ?? 0);
        $moraMontoFijo = (float) ($credito->mora_monto_fijo ?? 0);
        $plan = null;

        if ($credito->plan_interes_id) {
            $plan = PlanInteresCategoria::find($credito->plan_interes_id);
        }

        if ($tipoMora === '' && $plan) {
            $tipoMora = (string) ($plan->tipo_mora ?? '');
        }

        if ($tipoMora === '') {
            $tipoMora = 'porcentaje';
        }

        if ($tipoMora === 'monto_fijo') {
            if ($moraMontoFijo <= 0 && $plan && (float) ($plan->mora_monto_fijo ?? 0) > 0) {
                $moraMontoFijo = (float) $plan->mora_monto_fijo;
            }
        } else {
            if ($tasaMora <= 0 && $plan && (float) ($plan->tasa_moratorios ?? 0) > 0) {
                $tasaMora = (float) $plan->tasa_moratorios;
            }

            if ($tasaMora <= 0 && $plan && (string) ($plan->tipo_mora ?? '') === 'monto_fijo' && (float) ($plan->mora_monto_fijo ?? 0) > 0) {
                $tipoMora = 'monto_fijo';
                $moraMontoFijo = (float) $plan->mora_monto_fijo;
            }
        }

        return [
            'tipo_mora' => $tipoMora,
            'tasa_mora' => $tasaMora,
            'mora_monto_fijo' => $moraMontoFijo,
        ];
    }

    /**
     * Calcula opciones de renovación (pago de interés para 1, 2, 3 periodos)
     */
    private function calcularOpcionesRenovacion(CreditoPrendario $credito, float $interesPorPeriodo, float $minimoActual): array
    {
        $opciones = [];

        for ($i = 1; $i <= 3; $i++) {
            $opciones[] = [
                'periodos' => $i,
                'descripcion' => $i === 1 ? '1 periodo' : "$i periodos",
                'monto_interes' => round($interesPorPeriodo * $i, 2),
                'monto_total' => round($minimoActual + ($interesPorPeriodo * ($i - 1)), 2),
            ];
        }

        return $opciones;
    }

    /**
     * Calcula opciones de adelanto de cuotas completas (1, 2, 3, 4, 5 cuotas)
     */
    private function calcularOpcionesCuotasAdelanto(CreditoPrendario $credito): array
    {
        // 1. Encontrar la última cuota pagada completamente
        $ultimaCuotaPagada = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('estado', 'pagada')
            ->orderBy('numero_cuota', 'desc')
            ->first();

        $numeroCuotaInicio = $ultimaCuotaPagada ? $ultimaCuotaPagada->numero_cuota : 0;

        // 2. Obtener cuotas pendientes DESPUÉS de la última pagada (incluye parciales)
        $cuotas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('numero_cuota', '>', $numeroCuotaInicio)
            ->whereIn('estado', ['pendiente', 'pagada_parcial'])
            ->where(function($q) {
                $q->where('monto_pendiente', '>', 0.01)
                  ->orWhereNull('monto_pendiente');
            })
            ->orderBy('numero_cuota', 'asc')
            ->limit(5) // Máximo 5 cuotas adelantadas
            ->get();

        $opciones = [];
        $acumulado = 0;
        $capitalAcumulado = 0;

        foreach ($cuotas as $index => $cuota) {
            // Usar montos pendientes para cuotas parciales
            $capitalCuota = $cuota->capital_pendiente ?? $cuota->capital_proyectado;
            $interesCuota = $cuota->interes_pendiente ?? $cuota->interes_proyectado;
            $moraCuota = $cuota->mora_pendiente ?? $cuota->mora_proyectada ?? 0;
            $otrosCuota = $cuota->otros_cargos_pendientes ?? $cuota->otros_cargos_proyectados ?? 0;

            $totalCuota = $capitalCuota + $interesCuota + $moraCuota + $otrosCuota;
            $acumulado += $totalCuota;
            $capitalAcumulado += $capitalCuota;

            $opciones[] = [
                'cuotas' => $index + 1,
                'descripcion' => ($index + 1) === 1 ? 'Cuota #' . $cuota->numero_cuota : 'Cuotas #' . ($cuotas->first()->numero_cuota) . ' a #' . $cuota->numero_cuota,
                'monto_total' => round($acumulado, 2),
                'capital_total' => round($capitalAcumulado, 2)
            ];
        }

        return $opciones;
    }

    /**
     * ============================================================================
     * EJECUTAR PAGO
     * ============================================================================
     * Tipos de pago soportados:
     * - CUOTA: Paga una cuota completa programada
     * - RENOVACION: Paga intereses y mora, extiende plazo, corre fechas, agrega cuotas
     * - ADELANTO: Paga cuotas futuras completas (reduce saldo)
     * - PARCIAL: Abono libre con prelación (mora → interés → capital)
     * - LIQUIDACION: Paga todo y cierra el crédito
     * - LIBRE: el cajero define montos exactos de mora / interés / otros / capital
     */
    public function ejecutarPago(array $data)
    {
        // 🔒 REQUERIR CAJA ABIERTA — no se pueden registrar pagos sin caja
        if (!CajaService::tieneCajaAbierta()) {
            throw new \Exception('Debe tener una caja abierta para registrar pagos. Vaya a Caja → Aperturar Caja.');
        }

        return DB::transaction(function () use ($data) {
            // Verificar idempotencia
            if (isset($data['idempotency_key'])) {
                $existe = IdempotencyKey::where('key_hash', $data['idempotency_key'])->first();
                if ($existe) {
                    throw new \Exception("Esta operación ya fue procesada.");
                }
                IdempotencyKey::create([
                    'key_hash' => $data['idempotency_key'],
                    'payload' => json_encode($data),
                    'operacion' => 'pago'
                ]);
            }

            $credito = CreditoPrendario::lockForUpdate()->find($data['credito_id']);

            if (!$credito) {
                throw new \Exception("Crédito no encontrado");
            }

            // Recalcular mora en cuotas vencidas antes de cualquier tipo de pago
            app(MoraService::class)->recalcularMoraCredito($credito);
            $credito->refresh();

            if (in_array($credito->estado, ['liquidado', 'anulado', 'vendido', 'pagado'])) {
                throw new \Exception("El crédito no está en un estado válido para recibir pagos.");
            }

            $tipo = $data['tipo'];
            $monto = (float) $data['monto'];

            $movimiento = match ($tipo) {
                'CUOTA' => $this->procesarPagoCuotaCompleta($credito, $monto, $data),
                'RENOVACION' => $this->procesarRenovacion($credito, $monto, $data, $data['periodos'] ?? 1),
                'ADELANTO' => $this->procesarAdelanto($credito, $monto, $data, $data['cuotas'] ?? 1),
                'PARCIAL' => $this->procesarPagoParcial($credito, $monto, $data),
                'LIQUIDACION' => $this->procesarLiquidacion($credito, $monto, $data),
                'LIBRE' => $this->procesarPagoLibre($credito, $monto, $data),
                default => throw new \Exception("Tipo de pago no válido: $tipo"),
            };

            // Seguro explícito: correr fecha de vencimiento (+1 período) en el plan de pagos si fue solicitado
            if (!empty($data['correr_fecha_periodo']) && $tipo !== 'LIQUIDACION') {
                $this->correrFechaPlanPagos($credito, $movimiento, 1);
            }

            return $movimiento;
        });
    }

    /**
     * ============================================================================
     * PAGO CUOTA COMPLETA
     * ============================================================================
     * - Paga una cuota programada completa (capital + interés + mora + otros)
     * - Marca la cuota como PAGADA
     * - Reduce el saldo del crédito (por el capital pagado)
     * - NO modifica el número de cuotas ni fechas
     */
    private function procesarPagoCuotaCompleta(CreditoPrendario $credito, float $monto, array $data)
    {
        // 1. Buscar primera cuota pendiente (incluye vencidas, en mora y parciales)
        $cuota = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->first();

        if (!$cuota) {
            throw new \Exception("No hay cuotas pendientes para pagar");
        }

        // 2. Parámetros de descuento opcional en el pago
        $pctDescuentoManual = isset($data['porcentaje_descuento']) && $data['porcentaje_descuento'] !== '' ? (float) $data['porcentaje_descuento'] : null;
        $montoDescuentoManual = isset($data['monto_descuento']) && $data['monto_descuento'] !== '' ? (float) $data['monto_descuento'] : 0.0;
        $descuentoMotivo = $data['descuento_motivo'] ?? 'Descuento aplicado en pago';
        $recalcularPlan = !empty($data['recalcular_plan_pagos']);

        // Calcular total de la cuota (con posible descuento enviado en la transacción)
        $calculo = $this->calcularDeudaAlDia($credito, null, $pctDescuentoManual);
        $totalCuota = (float) ($calculo['monto_cuota_actual'] ?? (($cuota->capital_pendiente ?? $cuota->capital_proyectado) +
                      ($cuota->interes_pendiente ?? $cuota->interes_proyectado) +
                      ($cuota->mora_pendiente ?? $cuota->mora_proyectada ?? 0) +
                      ($cuota->otros_cargos_pendientes ?? $cuota->otros_cargos_proyectados ?? 0)));

        if ($montoDescuentoManual > 0 && ($pctDescuentoManual === null || $pctDescuentoManual <= 0)) {
            $totalCuota = max(0, round($totalCuota - $montoDescuentoManual, 2));
        }

        // 3. Validar monto suficiente
        if ($monto < ($totalCuota - 0.10)) {
            throw new \Exception("Monto insuficiente. Total cuota con descuento: Q" . number_format($totalCuota, 2));
        }

        // 4. Registrar movimiento
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $capitalAPagar = (float) ($cuota->capital_pendiente ?? $cuota->capital_proyectado ?? 0);
        $cuotasPendientesCount = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->count();
        if ($capitalAPagar <= 0 && $cuotasPendientesCount === 1 && (float) $credito->capital_pendiente > 0) {
            $capitalAPagar = (float) $credito->capital_pendiente;
        }

        $interesAPagar = (float) ($calculo['cuota_interes'] ?? ($cuota->interes_pendiente ?? $cuota->interes_proyectado ?? 0));
        if ($montoDescuentoManual > 0 && ($pctDescuentoManual === null || $pctDescuentoManual <= 0)) {
            $interesAPagar = max(0, round($interesAPagar - $montoDescuentoManual, 2));
        }
        $moraAPagar = (float) ($cuota->mora_pendiente ?? $cuota->mora_proyectada ?? 0);
        $otrosAPagar = (float) ($cuota->otros_cargos_pendientes ?? $cuota->otros_cargos_proyectados ?? 0);

        $textoDesc = '';
        if ($pctDescuentoManual !== null && $pctDescuentoManual > 0) {
            $textoDesc = " [Desc. Interés: {$pctDescuentoManual}% - {$descuentoMotivo}]";
        } elseif ($montoDescuentoManual > 0) {
            $textoDesc = " [Desc. Interés: Q" . number_format($montoDescuentoManual, 2) . " - {$descuentoMotivo}]";
        }
        $obsMovimiento = "PAGO CUOTA #{$cuota->numero_cuota}" . $textoDesc . (!empty($data['observaciones']) ? ' - ' . $data['observaciones'] : '');

        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'pago',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => $capitalAPagar,
            'interes' => $interesAPagar,
            'mora' => $moraAPagar,
            'otros_cargos' => $otrosAPagar,
            'saldo_capital' => $credito->capital_pendiente - $capitalAPagar,
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => $obsMovimiento,
            'estado' => 'activo'
        ]);

        // Si se solicitó recalcular el plan de pagos y se indicó un porcentaje de descuento:
        if ($recalcularPlan && $pctDescuentoManual !== null && $pctDescuentoManual > 0) {
            $this->recalcularPlanPagosConDescuento($credito, $pctDescuentoManual, $descuentoMotivo);
        }

        // 5. Marcar cuota como pagada
        $fechaPago = Carbon::now()->startOfDay();
        $fechaVencimientoCuota = $cuota->fecha_vencimiento
            ? Carbon::parse($cuota->fecha_vencimiento)->startOfDay()
            : null;

        $cuota->estado = 'pagada';
        $cuota->fecha_pago = now();
        $cuota->capital_pagado = ($cuota->capital_pagado ?? 0) + $capitalAPagar;
        $cuota->interes_pagado = ($cuota->interes_pagado ?? 0) + $interesAPagar;
        $cuota->mora_pagada = ($cuota->mora_pagada ?? 0) + $moraAPagar;
        $cuota->otros_cargos_pagados = ($cuota->otros_cargos_pagados ?? 0) + $otrosAPagar;
        $cuota->monto_total_pagado = ($cuota->monto_total_pagado ?? 0) + $totalCuota;
        $cuota->capital_pendiente = 0;
        $cuota->interes_pendiente = 0;
        $cuota->mora_pendiente = 0;
        $cuota->otros_cargos_pendientes = 0;
        $cuota->monto_pendiente = 0;
        $cuota->save();

        // 5b. Si el switch global está ON y se pagó fuera de gracia: mora ya cobrada + recalcular plan
        if ($fechaVencimientoCuota) {
            $this->recalcularFechasPlanTrasPagoFueraDeGracia(
                $credito,
                $fechaVencimientoCuota,
                $fechaPago
            );
        }

        // 6. Actualizar crédito
        $credito->capital_pendiente -= $capitalAPagar;
        $credito->capital_pagado += $capitalAPagar;
        $credito->interes_pagado += $interesAPagar;
        $credito->mora_pagada += $moraAPagar;
        $credito->fecha_ultimo_pago = now();

        // Si fue la última cuota, marcar como pagado
        // Solo considerar cuotas que aún requieren pago (no renovadas ni pagadas)
        $cuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->count();

        if ($cuotasPendientes == 0) {
            $credito->estado = 'pagado';
            $credito->fecha_cancelacion = now();
            $credito->prendas()->update(['estado' => 'recuperada']);
        }

        $credito->save();

        // 7. Registrar en caja
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'PAGO_CUOTA',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * ============================================================================
     * RENOVACIÓN (CORREGIDA)
     * ============================================================================
     * - Paga intereses + mora para extender el plazo
     * - NO reduce el saldo (capital NO se paga)
     * - Corre todas las fechas del plan +N períodos hacia adelante
     * - Agrega N cuotas nuevas al final del plan
     */
    private function procesarRenovacion(CreditoPrendario $credito, float $monto, array $data, int $periodosRenovar = 1)
    {
        $pctDescuentoManual = isset($data['porcentaje_descuento']) && $data['porcentaje_descuento'] !== '' ? (float) $data['porcentaje_descuento'] : null;
        $montoDescuentoManual = isset($data['monto_descuento']) && $data['monto_descuento'] !== '' ? (float) $data['monto_descuento'] : 0.0;
        $descuentoMotivo = $data['descuento_motivo'] ?? 'Descuento aplicado en renovación';
        $recalcularPlan = !empty($data['recalcular_plan_pagos']);

        $calculo = $this->calcularDeudaAlDia($credito, null, $pctDescuentoManual);

        // Calcular monto necesario para N períodos
        $interesPorPeriodo = (float) $calculo['interes_por_periodo'];
        if ($montoDescuentoManual > 0 && ($pctDescuentoManual === null || $pctDescuentoManual <= 0)) {
            $interesPorPeriodo = max(0, round($interesPorPeriodo - ($montoDescuentoManual / max(1, $periodosRenovar)), 2));
        }
        $moraAPagar = (float) $calculo['mora_acumulada'];
        $otrosAPagar = (float) $calculo['otros_acumulados'];
        $interesAPagar = $interesPorPeriodo * $periodosRenovar;
        $minimoNecesario = $moraAPagar + $interesAPagar + $otrosAPagar;

        if ($monto < ($minimoNecesario - 0.10)) {
            throw new \Exception("Monto insuficiente. Necesario para {$periodosRenovar} período(s) con descuento: Q" . number_format($minimoNecesario, 2));
        }

        // Obtener la última cuota para calcular nueva fecha de vencimiento
        $ultimaCuotaExistente = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'desc')
            ->first();

        if (!$ultimaCuotaExistente) {
            throw new \Exception("No se encontró ninguna cuota en el plan de pagos");
        }

        $diasPorPeriodo = match($credito->tipo_interes) {
            'diario' => 1,
            'semanal' => 7,
            'catorcenal' => 14,
            'quincenal' => 15,
            'cada_28_dias' => 28,
            'mensual' => 30,
            default => 30
        };

        $fechaPagoHoy = now()->startOfDay();
        $fechaUltima = Carbon::parse($ultimaCuotaExistente->fecha_vencimiento)->startOfDay();
        if ($this->debeUsarInteresEscalonadoSemanal($credito)) {
            // En Crediprendas: al refrendar en cualquier semana (1..4) o vencido, el nuevo plazo siempre corre +28 días desde la fecha de pago
            $diasPorPeriodo = 28;
            $fechaBaseNuevasCuotas = $fechaPagoHoy->copy();
        } else {
            $fechaBaseNuevasCuotas = $fechaUltima->lt($fechaPagoHoy) ? $fechaPagoHoy->copy() : $fechaUltima;
        }
        $fechaVencimientoNueva = $fechaBaseNuevasCuotas->copy()->addDays($diasPorPeriodo * $periodosRenovar);
        $fechaVenceFormateada = $fechaVencimientoNueva->format('d/m/Y');

        $textoDesc = '';
        if ($pctDescuentoManual !== null && $pctDescuentoManual > 0) {
            $textoDesc = " [Desc. Interés: {$pctDescuentoManual}% - {$descuentoMotivo}]";
        } elseif ($montoDescuentoManual > 0) {
            $textoDesc = " [Desc. Interés: Q" . number_format($montoDescuentoManual, 2) . " - {$descuentoMotivo}]";
        }
        $obsRenovacion = "RENOVACIÓN {$periodosRenovar} período(s) (Vence: {$fechaVenceFormateada})" . $textoDesc . (!empty($data['observaciones']) ? ' - ' . $data['observaciones'] : '');

        // 1. Registrar Movimiento
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'renovacion',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => 0, // NO SE PAGA CAPITAL
            'interes' => $monto - $moraAPagar - $otrosAPagar,
            'mora' => $moraAPagar,
            'otros_cargos' => $otrosAPagar,
            'saldo_capital' => $credito->capital_pendiente, // SALDO NO CAMBIA
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => $obsRenovacion,
            'estado' => 'activo'
        ]);

        if ($recalcularPlan && $pctDescuentoManual !== null && $pctDescuentoManual > 0) {
            $this->recalcularPlanPagosConDescuento($credito, $pctDescuentoManual, $descuentoMotivo);
        }

        // 2. Actualizar contadores del crédito (pero NO el saldo de capital)
        $credito->interes_pagado = (float)$credito->interes_pagado + ($interesPorPeriodo * $periodosRenovar);
        $credito->mora_pagada = (float)$credito->mora_pagada + $moraAPagar;
        $credito->interes_generado = (float)$credito->interes_generado + ($interesPorPeriodo * $periodosRenovar);
        $credito->mora_generada = (float)$credito->mora_generada + $moraAPagar;
        $credito->fecha_ultimo_pago = now();
        $credito->dias_mora = 0;

        // 3. Calcular días por período según tipo de interés
        // Esto se usa para calcular las fechas de las nuevas cuotas

        $diasPorPeriodo = match($credito->tipo_interes) {
            'diario' => 1,
            'semanal' => 7,
            'catorcenal' => 14,
            'quincenal' => 15,
            'cada_28_dias' => 28,
            'mensual' => 30,
            default => 30
        };

        // 4. MARCAR cuotas pendientes como RENOVADAS y limpiar mora/otros cargos de todas
        $todasLasCuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        $renovadasCount = 0;
        foreach ($todasLasCuotasPendientes as $cuota) {
            $esRenovada = $renovadasCount < $periodosRenovar;

            // Todos los pagos de mora y otros acumulados se aplican a todas las cuotas
            $cuota->mora_pagada = (float) ($cuota->mora_pagada ?? 0) + (float) ($cuota->mora_pendiente ?? 0);
            $cuota->mora_pendiente = 0;

            $cuota->otros_cargos_pagados = (float) ($cuota->otros_cargos_pagados ?? 0) + (float) ($cuota->otros_cargos_pendientes ?? 0);
            $cuota->otros_cargos_pendientes = 0;

            if ($esRenovada) {
                // Para las primeras N cuotas, se pagan sus intereses y se marcan como renovadas
                $cuota->estado = 'renovada';
                $cuota->capital_pendiente = 0;
                $cuota->interes_pagado = (float) ($cuota->interes_pagado ?? 0) + (float) ($cuota->interes_pendiente ?? 0);
                $cuota->interes_pendiente = 0;
                $cuota->monto_pendiente = 0;
                $cuota->fecha_pago = now();

                if ($cuota->tipo_modificacion === 'original') {
                    $cuota->tipo_modificacion = 'refinanciamiento';
                    $cuota->motivo_modificacion = "Renovada el " . now()->format('d/m/Y');
                } else {
                    $cuota->motivo_modificacion .= " | Renovada el " . now()->format('d/m/Y');
                }

                $cuota->fecha_modificacion = now();
                $cuota->modificado_por = Auth::id() ?? 1;
                $renovadasCount++;
            } else {
                // Para las demás cuotas pendientes, recalculamos el monto pendiente
                $cuota->monto_pendiente = max(0, (float) ($cuota->capital_pendiente ?? 0) + (float) ($cuota->interes_pendiente ?? 0));
            }
            $cuota->save();
        }

        // 5. CREAR NUEVAS CUOTAS: Agregar N cuotas al final
        $numeroBase = $ultimaCuotaExistente->numero_cuota;
        $interesProyectado = $this->calcularInteresProyectado($credito);

        // Obtener el valor original de otros cargos de la primera cuota para replicarlo
        $primerCuotaPlan = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'asc')
            ->first();
        $gastoPorCuota = 0.0;
        if ($primerCuotaPlan) {
            $gastoPorCuota = (float) $primerCuotaPlan->otros_cargos_proyectados;
            if ($gastoPorCuota <= 0) {
                $gastoPorCuota = (float) $primerCuotaPlan->otros_cargos_pendientes;
            }
        }

        // Contar cuotas pendientes para redistribuir capital
        $cuotasPendientesCount = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'pagada_parcial'])
            ->count();

        // Capital por cuota = Capital pendiente / (Cuotas pendientes + Nuevas cuotas)
        $totalCuotasFuturas = $cuotasPendientesCount + $periodosRenovar;
        $capitalPorCuota = $totalCuotasFuturas > 0
            ? round($credito->capital_pendiente / $totalCuotasFuturas, 2)
            : $credito->capital_pendiente;

        for ($i = 1; $i <= $periodosRenovar; $i++) {
            $numeroNuevaCuota = $numeroBase + $i;
            $fechaVencimiento = $fechaBaseNuevasCuotas->copy()->addDays($diasPorPeriodo * $i);

            CreditoPlanPago::create([
                'credito_prendario_id' => $credito->id,
                'numero_cuota' => $numeroNuevaCuota,
                'fecha_vencimiento' => $fechaVencimiento,
                'estado' => 'pendiente',
                'capital_proyectado' => $capitalPorCuota,
                'interes_proyectado' => $interesProyectado,
                'mora_proyectada' => 0,
                'otros_cargos_proyectados' => $gastoPorCuota,
                'monto_cuota_proyectado' => $capitalPorCuota + $interesProyectado + $gastoPorCuota,
                'capital_pendiente' => $capitalPorCuota,
                'interes_pendiente' => $interesProyectado,
                'mora_pendiente' => 0,
                'otros_cargos_pendientes' => $gastoPorCuota,
                'monto_pendiente' => $capitalPorCuota + $interesProyectado + $gastoPorCuota,
                'saldo_capital_credito' => $credito->capital_pendiente,
                'tipo_modificacion' => 'refinanciamiento',
                'motivo_modificacion' => "Renovación #{$i} - {$periodosRenovar} período(s) - " . now()->format('d/m/Y')
            ]);
        }

        // Actualizar el capital de las cuotas que quedaron pendientes
        if ($cuotasPendientesCount > 0) {
            $cuotasRestantes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                ->whereIn('estado', ['pendiente', 'pagada_parcial'])
                ->get();
            foreach ($cuotasRestantes as $cuotaRestante) {
                $cuotaRestante->capital_proyectado = $capitalPorCuota;
                $cuotaRestante->capital_pendiente = $capitalPorCuota;
                $cuotaRestante->monto_cuota_proyectado = $capitalPorCuota + (float) $cuotaRestante->interes_proyectado;
                $cuotaRestante->monto_pendiente = $capitalPorCuota + (float) $cuotaRestante->interes_pendiente;
                $cuotaRestante->save();
            }
        }

        // 6. Actualizar fecha de vencimiento del crédito y número de cuotas
        // La nueva fecha de vencimiento es la de la última cuota creada
        $ultimaCuotaCreada = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'desc')
            ->first();

        if ($ultimaCuotaCreada) {
            $credito->fecha_vencimiento = $ultimaCuotaCreada->fecha_vencimiento;
        }
        $credito->numero_cuotas = (int)$credito->numero_cuotas + $periodosRenovar;
        $credito->estado = 'vigente';
        $credito->save();

        // 7. Registrar ingreso en caja
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'RENOVACION',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * ============================================================================
     * ADELANTO (NUEVO)
     * ============================================================================
     * - Paga cuotas completas de períodos futuros
     * - SÍ reduce el saldo (se paga capital)
     * - Marca esas cuotas como PAGADAS
     * - NO agrega cuotas nuevas ni corre fechas
     */
    private function procesarAdelanto(CreditoPrendario $credito, float $monto, array $data, int $cuotasAdelantar = 1)
    {
        // 1. Encontrar la última cuota pagada completamente para empezar después de ella
        $ultimaCuotaPagada = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('estado', 'pagada')
            ->orderBy('numero_cuota', 'desc')
            ->first();

        $numeroCuotaInicio = $ultimaCuotaPagada ? $ultimaCuotaPagada->numero_cuota : 0;

        // 2. Obtener cuotas pendientes DESPUÉS de la última pagada
        $cuotas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('numero_cuota', '>', $numeroCuotaInicio)
            ->whereIn('estado', ['pendiente', 'pagada_parcial'])
            ->where(function($q) {
                $q->where('monto_pendiente', '>', 0.01)
                  ->orWhereNull('monto_pendiente');
            })
            ->orderBy('numero_cuota', 'asc')
            ->limit($cuotasAdelantar)
            ->get();

        if ($cuotas->count() < $cuotasAdelantar) {
            $numeroCuotas = $cuotas->pluck('numero_cuota')->join(', ') ?: 'ninguna';
            throw new \Exception("No hay suficientes cuotas pendientes para adelantar después de la cuota #{$numeroCuotaInicio}. Disponibles: " . $cuotas->count() . " (Cuotas: {$numeroCuotas})");
        }

        // 2. Calcular total necesario (usar montos pendientes para cuotas parciales)
        $totalNecesario = $cuotas->sum(function($c) {
            return ($c->capital_pendiente ?? $c->capital_proyectado)
                 + ($c->interes_pendiente ?? $c->interes_proyectado)
                 + ($c->mora_pendiente ?? $c->mora_proyectada ?? 0)
                 + ($c->otros_cargos_pendientes ?? $c->otros_cargos_proyectados ?? 0);
        });

        if ($monto < ($totalNecesario - 0.10)) {
            throw new \Exception("Monto insuficiente. Necesario para {$cuotasAdelantar} cuota(s): Q" . number_format($totalNecesario, 2));
        }

        $capitalTotal = 0;
        $interesTotal = 0;
        $moraTotal = 0;
        $otrosTotal = 0;
        $cuotasProcesadas = [];

        // 3. Marcar cuotas como pagadas
        foreach ($cuotas as $cuota) {
            // Calcular montos a pagar (lo que falta)
            $capitalAPagar = $cuota->capital_pendiente ?? $cuota->capital_proyectado;
            $interesAPagar = $cuota->interes_pendiente ?? $cuota->interes_proyectado;
            $moraAPagar = $cuota->mora_pendiente ?? $cuota->mora_proyectada ?? 0;
            $otrosAPagar = $cuota->otros_cargos_pendientes ?? $cuota->otros_cargos_proyectados ?? 0;

            // Actualizar campos
            $cuota->estado = 'pagada';
            $cuota->fecha_pago = now();
            $cuota->capital_pagado = ($cuota->capital_pagado ?? 0) + $capitalAPagar;
            $cuota->interes_pagado = ($cuota->interes_pagado ?? 0) + $interesAPagar;
            $cuota->mora_pagada = ($cuota->mora_pagada ?? 0) + $moraAPagar;
            $cuota->otros_cargos_pagados = ($cuota->otros_cargos_pagados ?? 0) + $otrosAPagar;
            $cuota->monto_total_pagado = ($cuota->monto_total_pagado ?? 0) + $capitalAPagar + $interesAPagar + $moraAPagar + $otrosAPagar;
            $cuota->capital_pendiente = 0;
            $cuota->interes_pendiente = 0;
            $cuota->mora_pendiente = 0;
            $cuota->otros_cargos_pendientes = 0;
            $cuota->monto_pendiente = 0;
            $cuota->observaciones = ($cuota->observaciones ?? '') . " | Adelanto de {$cuotasAdelantar} cuota(s) - " . now()->format('Y-m-d H:i:s');

            // Guardar
            if (!$cuota->save()) {
                throw new \Exception("Error al guardar cuota #{$cuota->numero_cuota}");
            }

            $cuotasProcesadas[] = $cuota->numero_cuota;

            $capitalTotal += $capitalAPagar;
            $interesTotal += $interesAPagar;
            $capitalTotal += $capitalAPagar;
            $interesTotal += $interesAPagar;
            $moraTotal += $moraAPagar;
            $otrosTotal += $otrosAPagar;
        }

        // Verificar que se procesaron todas las cuotas solicitadas
        if (count($cuotasProcesadas) !== $cuotasAdelantar) {
            throw new \Exception("Error: Solo se procesaron " . count($cuotasProcesadas) . " de {$cuotasAdelantar} cuotas solicitadas");
        }

        // 4. Registrar movimiento
        $cuotasString = implode(', ', $cuotasProcesadas);
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'pago_adelantado',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => $capitalTotal,
            'interes' => $interesTotal,
            'mora' => $moraTotal,
            'otros_cargos' => $otrosTotal,
            'saldo_capital' => $credito->capital_pendiente - $capitalTotal,
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => "ADELANTO {$cuotasAdelantar} cuota(s) - Cuotas procesadas: {$cuotasString} - " . ($data['observaciones'] ?? ''),
            'estado' => 'activo'
        ]);

        // 5. Actualizar crédito
        $credito->capital_pendiente -= $capitalTotal;
        $credito->capital_pagado += $capitalTotal;
        $credito->interes_pagado += $interesTotal;
        $credito->mora_pagada += $moraTotal;
        $credito->fecha_ultimo_pago = now();

        // Si no quedan cuotas pendientes, marcar como pagado
        $pendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->count();

        if ($pendientes == 0) {
            $credito->estado = 'pagado';
            $credito->fecha_cancelacion = now();
            $credito->prendas()->update(['estado' => 'recuperada']);
        }

        $credito->save();

        // 6. Registrar en caja
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'ADELANTO',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * Actualiza el plan de pagos al renovar (MÉTODO OBSOLETO - Ya no se usa)
     * @deprecated Reemplazado por lógica directa en procesarRenovacion()
     */
    private function actualizarPlanPagosPorRenovacion(CreditoPrendario $credito, array $calculo, Carbon $nuevoVencimiento)
    {
        // Buscar cuota actual (primera pendiente)
        $cuotaActual = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('estado', '!=', 'pagada')
            ->orderBy('numero_cuota', 'asc')
            ->first();

        $numeroNuevaCuota = 1;

        if ($cuotaActual) {
            // Marcar cuota actual como pagada (solo intereses y mora)
            $cuotaActual->estado = 'pagada';
            $cuotaActual->interes_pagado = (float)($cuotaActual->interes_pagado ?? 0) + (float)$calculo['interes_acumulado'];
            $cuotaActual->mora_pagada = (float)($cuotaActual->mora_pagada ?? 0) + (float)$calculo['mora_acumulada'];
            $cuotaActual->fecha_pago = now();
            $cuotaActual->interes_pendiente = 0;
            $cuotaActual->mora_pendiente = 0;
            // NO se paga capital, solo se marca como pagada por los intereses
            $cuotaActual->observaciones = ($cuotaActual->observaciones ?? '') . " | Renovado (pago de intereses) el " . now()->format('d/m/Y');
            $cuotaActual->save();

            $numeroNuevaCuota = $cuotaActual->numero_cuota + 1;
        } else {
            $max = CreditoPlanPago::where('credito_prendario_id', $credito->id)->max('numero_cuota');
            $numeroNuevaCuota = ($max ?? 0) + 1;
        }

        // Calcular interés proyectado para el nuevo periodo
        $interesProyectadoNuevo = $this->calcularInteresProyectado($credito);

        // Buscar si ya existe una cuota con el siguiente número
        $cuotaSiguiente = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('numero_cuota', $numeroNuevaCuota)
            ->first();

        if ($cuotaSiguiente) {
            // Si ya existe, actualizar la cuota existente
            $cuotaSiguiente->fecha_vencimiento = $nuevoVencimiento;
            $cuotaSiguiente->estado = 'pendiente';
            $cuotaSiguiente->capital_proyectado = $credito->capital_pendiente;
            $cuotaSiguiente->interes_proyectado = $interesProyectadoNuevo;
            $cuotaSiguiente->mora_proyectada = 0;
            $cuotaSiguiente->monto_cuota_proyectado = $credito->capital_pendiente + $interesProyectadoNuevo;
            $cuotaSiguiente->capital_pendiente = $credito->capital_pendiente;
            $cuotaSiguiente->interes_pendiente = $interesProyectadoNuevo;
            $cuotaSiguiente->monto_pendiente = $credito->capital_pendiente + $interesProyectadoNuevo;
            $cuotaSiguiente->saldo_capital_credito = $credito->capital_pendiente;
            $cuotaSiguiente->tipo_modificacion = 'refinanciamiento';
            $cuotaSiguiente->motivo_modificacion = 'Renovación de plazo - Actualización de cuota existente';
            $cuotaSiguiente->save();
        } else {
            // Si no existe, crear nueva cuota
            CreditoPlanPago::create([
                'credito_prendario_id' => $credito->id,
                'numero_cuota' => $numeroNuevaCuota,
                'fecha_vencimiento' => $nuevoVencimiento,
                'estado' => 'pendiente',
                'capital_proyectado' => $credito->capital_pendiente,
                'interes_proyectado' => $interesProyectadoNuevo,
                'mora_proyectada' => 0,
                'monto_cuota_proyectado' => $credito->capital_pendiente + $interesProyectadoNuevo,
                'capital_pendiente' => $credito->capital_pendiente,
                'interes_pendiente' => $interesProyectadoNuevo,
                'monto_pendiente' => $credito->capital_pendiente + $interesProyectadoNuevo,
                'saldo_capital_credito' => $credito->capital_pendiente,
                'tipo_modificacion' => 'refinanciamiento',
                'motivo_modificacion' => 'Renovación de plazo'
            ]);
        }
    }

    /**
     * Calcula el interés proyectado según el tipo de interés y plazo
     */
    private function calcularInteresProyectado(CreditoPrendario $credito): float
    {
        $capital = $credito->capital_pendiente;
        $tasaDecimal = $credito->tasa_interes / 100;
        $plazo = $credito->plazo_dias;

        return match ($credito->tipo_interes) {
            'diario' => $capital * $tasaDecimal * $plazo,
            'semanal' => $capital * $tasaDecimal * ceil($plazo / 7),
            'quincenal' => $capital * $tasaDecimal * ceil($plazo / 15),
            default => $capital * $tasaDecimal * ceil($plazo / 30), // mensual
        };
    }

    /**
     * Si la config global está activa y el pago ocurrió fuera de los días de gracia,
     * recalcula las fechas de las cuotas pendientes desde la fecha de pago.
     * La mora ya se cobra en el mismo pago; este método solo mueve el calendario.
     */
    private function recalcularFechasPlanTrasPagoFueraDeGracia(
        CreditoPrendario $credito,
        Carbon $fechaVencimientoCuota,
        Carbon $fechaPago
    ): void {
        if (!filter_var(ConfiguracionSistema::obtener('correr_fechas_plan_por_gracia', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $diasGracia = (int) ($credito->dias_gracia ?? 0);
        $limiteGracia = $fechaVencimientoCuota->copy()->addDays($diasGracia);

        // Dentro de gracia (o a tiempo): no mover fechas
        if ($fechaPago->lte($limiteGracia)) {
            return;
        }

        $diasPorPeriodo = match ((string) $credito->tipo_interes) {
            'diario' => 1,
            'semanal' => 7,
            'catorcenal' => 14,
            'quincenal' => 15,
            'cada_28_dias' => 28,
            'mensual' => 30,
            default => 30,
        };

        $pendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        if ($pendientes->isEmpty()) {
            return;
        }

        $fechaBase = $fechaPago->copy()->startOfDay();
        $ultimaFecha = null;

        foreach ($pendientes as $index => $cuotaPendiente) {
            $nuevaFecha = $fechaBase->copy()->addDays($diasPorPeriodo * ($index + 1));
            $cuotaPendiente->fecha_vencimiento = $nuevaFecha;
            $cuotaPendiente->estado = 'pendiente';
            $cuotaPendiente->dias_mora = 0;
            $nota = 'Fechas recalculadas por pago fuera de gracia el ' . $fechaPago->format('d/m/Y');
            $cuotaPendiente->observaciones = trim(($cuotaPendiente->observaciones ?? '') . ' | ' . $nota, ' |');
            $cuotaPendiente->tipo_modificacion = $cuotaPendiente->tipo_modificacion ?: 'reprogramacion';
            $cuotaPendiente->motivo_modificacion = $nota;
            $cuotaPendiente->save();
            $ultimaFecha = $nuevaFecha;
        }

        if ($ultimaFecha) {
            $credito->fecha_vencimiento = $ultimaFecha;
            $credito->dias_mora = 0;
            $credito->save();
        }

        Log::info('Plan de pagos recalculado por pago fuera de gracia', [
            'credito_id' => $credito->id,
            'numero_credito' => $credito->numero_credito,
            'fecha_pago' => $fechaPago->format('Y-m-d'),
            'fecha_vencimiento_original' => $fechaVencimientoCuota->format('Y-m-d'),
            'dias_gracia' => $diasGracia,
            'cuotas_reprogramadas' => $pendientes->count(),
        ]);
    }

    /**
     * ============================================================================
     * PAGO DE INTERESES ADELANTADOS
     * ============================================================================
     * Permite pagar intereses del periodo actual + periodos adelantados
     * sin necesidad de renovar (el capital sigue igual)
     */
    private function procesarPagoInteresAdelantado(CreditoPrendario $credito, float $monto, array $data, int $periodos)
    {
        $calculo = $this->calcularDeudaAlDia($credito);

        // El monto mínimo es el interés actual + mora
        $montoMinimo = $calculo['minimo_renovacion'];

        if ($monto < ($montoMinimo - 0.10)) {
            throw new \Exception("El monto es insuficiente. Mínimo para 1 periodo: Q" . number_format($montoMinimo, 2));
        }

        // Calcular cuánto interés estamos pagando
        $interesPorPeriodo = $calculo['interes_por_periodo'];
        $totalInteresesPagados = $calculo['interes_acumulado'] + ($interesPorPeriodo * max(0, $periodos - 1));

        // Registrar Movimiento
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'pago_interes',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => 0,
            'interes' => min($monto - $calculo['mora_acumulada'], $totalInteresesPagados),
            'mora' => $calculo['mora_acumulada'],
            'otros_cargos' => 0,
            'saldo_capital' => $credito->capital_pendiente,
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => "PAGO INTERESES ({$periodos} periodo(s)) - " . ($data['observaciones'] ?? ''),
            'estado' => 'activo'
        ]);

        // Actualizar Crédito
        $credito->interes_pagado = (float)$credito->interes_pagado + (float)$calculo['interes_acumulado'];
        $credito->mora_pagada = (float)$credito->mora_pagada + (float)$calculo['mora_acumulada'];
        $credito->interes_generado = (float)$credito->interes_generado + (float)$calculo['interes_acumulado'];
        $credito->mora_generada = (float)$credito->mora_generada + (float)$calculo['mora_acumulada'];
        $credito->fecha_ultimo_pago = now();
        $credito->dias_mora = 0;

        // Extender fecha de vencimiento según periodos pagados
        $diasExtension = $this->calcularDiasExtension($credito->tipo_interes, $credito->plazo_dias) * $periodos;
        $credito->fecha_vencimiento = now()->addDays($diasExtension);
        $credito->estado = 'vigente';
        $credito->save();

        // ========================================
        // REGISTRAR INGRESO A CAJA
        // ========================================
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'INTERES_ADELANTADO',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * Calcula días de extensión según tipo de interés
     */
    private function calcularDiasExtension(string $tipoInteres, int $plazoDias): int
    {
        return match ($tipoInteres) {
            'diario' => 1,
            'semanal' => 7,
            'quincenal' => 15,
            default => $plazoDias, // mensual usa el plazo definido
        };
    }

    /**
     * ============================================================================
     * PAGO PARCIAL (ABONO) - MEJORADO
     * ============================================================================
     * Aplica prelación: 1. Mora, 2. Interés, 3. Capital
     * Distribuye el pago entre TODAS las cuotas vencidas si hay varias
     */
    private function procesarPagoParcial(CreditoPrendario $credito, float $monto, array $data)
    {
        // 1. Obtener todas las cuotas con montos pendientes (excluir pagadas y renovadas)
        $cuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        if ($cuotasPendientes->isEmpty()) {
            throw new \Exception("No hay cuotas pendientes para aplicar el abono");
        }

        // 2. Calcular deuda total por concepto (prelación)
        $moraTotalPendiente = 0;
        $interesTotalPendiente = 0;
        $otrosTotalPendiente = 0;
        $capitalTotalPendiente = 0;

        foreach ($cuotasPendientes as $cuota) {
            // Recalcular mora en memoria si está vencida (por si no se persigió antes)
            if ($cuota->fecha_vencimiento && now()->gt($cuota->fecha_vencimiento)) {
                $diasMora = (int) abs(now()->diffInDays($cuota->fecha_vencimiento));
                $diasGracia = 0; // Sin días de gracia en prendario
                $diasMoraEfectivos = max(0, $diasMora - $diasGracia);
                if ($diasMoraEfectivos > 0) {
                    $moraSvc = app(MoraService::class);
                    $moraCfg = $this->resolverConfiguracionMora($credito);
                    $cuota->mora_proyectada = $moraSvc->calcularMoraCuota(
                        $credito,
                        $cuota,
                        $diasMoraEfectivos,
                        (string) ($moraCfg['tipo_mora'] ?? 'porcentaje'),
                        (float) ($moraCfg['tasa_mora'] ?? 0),
                        (float) ($moraCfg['mora_monto_fijo'] ?? 0)
                    );
                }
            }

            $moraTotalPendiente += max(0, ($cuota->mora_proyectada ?? 0) - ($cuota->mora_pagada ?? 0));
            $interesTotalPendiente += max(0, $cuota->interes_proyectado - ($cuota->interes_pagado ?? 0));
            $otrosTotalPendiente += max(0, ($cuota->otros_cargos_pendientes ?? max(0, ($cuota->otros_cargos_proyectados ?? 0) - ($cuota->otros_cargos_pagados ?? 0))));
            $capitalTotalPendiente += max(0, $cuota->capital_proyectado - ($cuota->capital_pagado ?? 0));
        }

        // 3. Aplicar prelación al monto del abono (Mora -> Interés -> Otros Cargos -> Capital)
        $pagoMora = min($monto, $moraTotalPendiente);
        $remanente = $monto - $pagoMora;

        $pagoInteres = min($remanente, $interesTotalPendiente);
        $remanente = $remanente - $pagoInteres;

        $pagoOtros = min($remanente, $otrosTotalPendiente);
        $remanente = $remanente - $pagoOtros;

        $pagoCapital = min($remanente, $capitalTotalPendiente);

        // 4. Registrar Movimiento
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'pago_parcial',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => $pagoCapital,
            'interes' => $pagoInteres,
            'mora' => $pagoMora,
            'otros_cargos' => $pagoOtros,
            'saldo_capital' => $credito->capital_pendiente - $pagoCapital,
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => "ABONO - Mora: Q" . number_format($pagoMora, 2) .
                             ", Interés: Q" . number_format($pagoInteres, 2) .
                             ", Otros: Q" . number_format($pagoOtros, 2) .
                             ", Capital: Q" . number_format($pagoCapital, 2) .
                             " - " . ($data['observaciones'] ?? ''),
            'estado' => 'activo'
        ]);

        // 5. Actualizar Crédito
        $credito->capital_pendiente = max(0, (float)$credito->capital_pendiente - (float)$pagoCapital);
        $credito->capital_pagado = (float)$credito->capital_pagado + (float)$pagoCapital;
        $credito->interes_pagado = (float)$credito->interes_pagado + (float)$pagoInteres;
        $credito->mora_pagada = (float)$credito->mora_pagada + (float)$pagoMora;
        $credito->fecha_ultimo_pago = now();

        // Si cubrió toda la mora, resetear días mora
        if ($pagoMora >= $moraTotalPendiente - 0.10) {
            $credito->dias_mora = 0;
        }

        $credito->save();

        // 6. Distribuir el pago entre las cuotas (prelación por cuota)
        $this->distribuirAbonoPrelacion($cuotasPendientes, $pagoMora, $pagoInteres, $pagoOtros, $pagoCapital, $credito);

        // 6.5 IMPORTANTE: Si se pagó capital, recalcular cuotas futuras o liquidar si llegó a 0
        if ((float) $credito->capital_pendiente <= 0.01 && (float) $pagoCapital > 0) {
            $credito->capital_pendiente = 0;
            $credito->estado = 'pagado';
            $credito->dias_mora = 0;
            $credito->fecha_cancelacion = now();
            $credito->save();
            $credito->prendas()->where('estado', 'en_custodia')->update([
                'estado' => 'recuperada',
                'fecha_recuperacion' => now()->toDateString(),
            ]);
            $this->liquidarPlanPagos($credito);
        } elseif ($pagoCapital > 0.10) {
            $this->recalcularCuotasFuturas($credito);
        }

        // 7. Registrar en caja
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'PARCIAL',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * Pago libre: el cajero elige exactamente cuánto aplica a mora / interés / otros / capital.
     * Sin capital + interés/mora: por defecto extiende 1 período (como renovación / "otro mes").
     */
    private function procesarPagoLibre(CreditoPrendario $credito, float $monto, array $data)
    {
        $pagoMora = round((float) ($data['monto_mora'] ?? 0), 2);
        $pagoInteres = round((float) ($data['monto_interes'] ?? 0), 2);
        $pagoOtros = round((float) ($data['monto_otros'] ?? 0), 2);
        $pagoCapital = round((float) ($data['monto_capital'] ?? 0), 2);

        if ($pagoMora < 0 || $pagoInteres < 0 || $pagoOtros < 0 || $pagoCapital < 0) {
            throw new \Exception('Los montos del pago libre no pueden ser negativos');
        }

        $sumaComponentes = round($pagoMora + $pagoInteres + $pagoOtros + $pagoCapital, 2);

        // Compatibilidad: clientes viejos mandan solo monto+tipo LIBRE sin desglose → prelación
        if ($sumaComponentes <= 0 && $monto > 0.01) {
            return $this->procesarPagoParcial($credito, $monto, $data);
        }

        if ($sumaComponentes <= 0) {
            throw new \Exception('Debe indicar al menos un monto a pagar (mora, interés, otros o capital)');
        }

        // Si mandan monto total distinto, prevalece la suma de componentes
        if (abs($sumaComponentes - $monto) > 0.01) {
            $monto = $sumaComponentes;
        }

        $cuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        if ($cuotasPendientes->isEmpty()) {
            throw new \Exception('No hay cuotas pendientes para aplicar el pago libre');
        }

        $moraTotalPendiente = 0;
        $interesTotalPendiente = 0;
        $otrosTotalPendiente = 0;
        $capitalTotalPendiente = 0;

        foreach ($cuotasPendientes as $cuota) {
            $moraTotalPendiente += max(0, ($cuota->mora_proyectada ?? 0) - ($cuota->mora_pagada ?? 0));
            $interesTotalPendiente += max(0, $cuota->interes_proyectado - ($cuota->interes_pagado ?? 0));
            $otrosTotalPendiente += max(0, ($cuota->otros_cargos_pendientes ?? max(0, ($cuota->otros_cargos_proyectados ?? 0) - ($cuota->otros_cargos_pagados ?? 0))));
            $capitalTotalPendiente += max(0, $cuota->capital_proyectado - ($cuota->capital_pagado ?? 0));
        }

        if ($pagoMora > $moraTotalPendiente + 0.01) {
            throw new \Exception('El monto de mora excede lo pendiente (Q' . number_format($moraTotalPendiente, 2) . ')');
        }
        if ($pagoInteres > $interesTotalPendiente + 0.01) {
            throw new \Exception('El monto de interés excede lo pendiente (Q' . number_format($interesTotalPendiente, 2) . ')');
        }
        if ($pagoOtros > $otrosTotalPendiente + 0.01) {
            throw new \Exception('El monto de otros cargos excede lo pendiente (Q' . number_format($otrosTotalPendiente, 2) . ')');
        }
        if ($pagoCapital > $capitalTotalPendiente + 0.01) {
            throw new \Exception('El monto de capital excede lo pendiente (Q' . number_format($capitalTotalPendiente, 2) . ')');
        }

        // Sin capital: por defecto se comporta como renovación (extiende 1 período)
        $extenderPlazo = array_key_exists('extender_plazo', $data)
            ? filter_var($data['extender_plazo'], FILTER_VALIDATE_BOOLEAN)
            : ($pagoCapital <= 0.01 && ($pagoInteres > 0.01 || $pagoMora > 0.01));

        if ($pagoCapital > 0.01) {
            $extenderPlazo = false;
        }

        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $obsExt = $extenderPlazo ? ' [EXTIENDE 1 PERÍODO]' : '';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => $extenderPlazo ? 'renovacion' : 'pago_parcial',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => $pagoCapital,
            'interes' => $pagoInteres,
            'mora' => $pagoMora,
            'otros_cargos' => $pagoOtros,
            'saldo_capital' => max(0, (float) $credito->capital_pendiente - $pagoCapital),
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => 'PAGO LIBRE - Mora: Q' . number_format($pagoMora, 2) .
                ', Interés: Q' . number_format($pagoInteres, 2) .
                ', Otros: Q' . number_format($pagoOtros, 2) .
                ', Capital: Q' . number_format($pagoCapital, 2) .
                $obsExt .
                ' - ' . ($data['observaciones'] ?? ''),
            'estado' => 'activo',
        ]);

        $credito->capital_pendiente = max(0, (float) $credito->capital_pendiente - (float) $pagoCapital);
        $credito->capital_pagado = (float) $credito->capital_pagado + (float) $pagoCapital;
        $credito->interes_pagado = (float) $credito->interes_pagado + (float) $pagoInteres;
        $credito->mora_pagada = (float) $credito->mora_pagada + (float) $pagoMora;
        $credito->fecha_ultimo_pago = now();
        if ($pagoMora >= $moraTotalPendiente - 0.10 || $extenderPlazo) {
            $credito->dias_mora = 0;
        }
        $credito->save();

        $this->distribuirAbonoPrelacion($cuotasPendientes, $pagoMora, $pagoInteres, $pagoOtros, $pagoCapital, $credito);

        if ((float) $credito->capital_pendiente <= 0.01 && (float) $pagoCapital > 0) {
            $credito->capital_pendiente = 0;
            $credito->estado = 'pagado';
            $credito->dias_mora = 0;
            $credito->fecha_cancelacion = now();
            $credito->save();
            $credito->prendas()->where('estado', 'en_custodia')->update([
                'estado' => 'recuperada',
                'fecha_recuperacion' => now()->toDateString(),
            ]);
            $this->liquidarPlanPagos($credito);
        } elseif ($extenderPlazo) {
            $this->extenderPlazoPeriodos($credito, 1, 'Pago libre (interés/mora) — extensión 1 período');
        } elseif ($pagoCapital > 0.10) {
            // Solo en LIBRE: capital abonado → recalcular interés de cuotas abiertas sobre saldo nuevo
            $this->recalcularCuotasFuturas($credito, true);
        }

        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            $extenderPlazo ? 'RENOVACION' : 'LIBRE',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * Extiende el plan N períodos: marca cuotas con interés cubierto como renovadas,
     * crea cuotas nuevas y mueve la fecha de vencimiento del crédito.
     */
    private function extenderPlazoPeriodos(CreditoPrendario $credito, int $periodosRenovar = 1, string $motivo = 'Extensión de plazo'): void
    {
        if ($periodosRenovar < 1) {
            return;
        }

        $ultimaCuotaExistente = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'desc')
            ->first();

        if (!$ultimaCuotaExistente) {
            throw new \Exception('No se encontró ninguna cuota en el plan de pagos');
        }

        $diasPorPeriodo = match ($credito->tipo_interes) {
            'diario' => 1,
            'semanal' => 7,
            'catorcenal' => 14,
            'quincenal' => 15,
            'cada_28_dias' => 28,
            'mensual' => 30,
            default => 30,
        };

        $fechaPagoHoy = now()->startOfDay();
        $fechaUltima = Carbon::parse($ultimaCuotaExistente->fecha_vencimiento)->startOfDay();
        $fechaBaseNuevasCuotas = $fechaUltima->lt($fechaPagoHoy) ? $fechaPagoHoy->copy() : $fechaUltima;

        $todasLasCuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        $renovadasCount = 0;
        foreach ($todasLasCuotasPendientes as $cuota) {
            $interesPendiente = max(0, (float) $cuota->interes_proyectado - (float) ($cuota->interes_pagado ?? 0));
            $puedeRenovar = $interesPendiente <= 0.01 && $renovadasCount < $periodosRenovar;

            if ($puedeRenovar) {
                $cuota->estado = 'renovada';
                $cuota->capital_pendiente = 0;
                $cuota->interes_pendiente = 0;
                $cuota->mora_pendiente = 0;
                $cuota->otros_cargos_pendientes = 0;
                $cuota->monto_pendiente = 0;
                $cuota->fecha_pago = now();
                $cuota->dias_mora = 0;
                if ($cuota->tipo_modificacion === 'original') {
                    $cuota->tipo_modificacion = 'refinanciamiento';
                    $cuota->motivo_modificacion = $motivo . ' — ' . now()->format('d/m/Y');
                } else {
                    $cuota->motivo_modificacion = trim(($cuota->motivo_modificacion ?? '') . ' | ' . $motivo . ' — ' . now()->format('d/m/Y'));
                }
                $cuota->fecha_modificacion = now();
                $cuota->modificado_por = Auth::id() ?? 1;
                $renovadasCount++;
            } else {
                $cuota->monto_pendiente = max(
                    0,
                    (float) ($cuota->capital_pendiente ?? 0)
                    + (float) ($cuota->interes_pendiente ?? 0)
                    + (float) ($cuota->mora_pendiente ?? 0)
                    + (float) ($cuota->otros_cargos_pendientes ?? 0)
                );
            }
            $cuota->save();
        }

        // Si no se pudo marcar renovada (interés no cubierto completo), igual crea período nuevo
        $periodosACrear = max($periodosRenovar, 1);

        $numeroBase = (int) $ultimaCuotaExistente->numero_cuota;
        $interesProyectado = $this->calcularInteresProyectado($credito);

        $primerCuotaPlan = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'asc')
            ->first();
        $gastoPorCuota = 0.0;
        if ($primerCuotaPlan) {
            $gastoPorCuota = (float) $primerCuotaPlan->otros_cargos_proyectados;
            if ($gastoPorCuota <= 0) {
                $gastoPorCuota = (float) $primerCuotaPlan->otros_cargos_pendientes;
            }
        }

        $cuotasPendientesCount = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])
            ->count();

        $totalCuotasFuturas = $cuotasPendientesCount + $periodosACrear;
        $capitalPorCuota = $totalCuotasFuturas > 0
            ? round((float) $credito->capital_pendiente / $totalCuotasFuturas, 2)
            : (float) $credito->capital_pendiente;

        for ($i = 1; $i <= $periodosACrear; $i++) {
            $numeroNuevaCuota = $numeroBase + $i;
            $fechaVencimiento = $fechaBaseNuevasCuotas->copy()->addDays($diasPorPeriodo * $i);

            CreditoPlanPago::create([
                'credito_prendario_id' => $credito->id,
                'numero_cuota' => $numeroNuevaCuota,
                'fecha_vencimiento' => $fechaVencimiento,
                'estado' => 'pendiente',
                'capital_proyectado' => $capitalPorCuota,
                'interes_proyectado' => $interesProyectado,
                'mora_proyectada' => 0,
                'otros_cargos_proyectados' => $gastoPorCuota,
                'monto_cuota_proyectado' => $capitalPorCuota + $interesProyectado + $gastoPorCuota,
                'capital_pendiente' => $capitalPorCuota,
                'interes_pendiente' => $interesProyectado,
                'mora_pendiente' => 0,
                'otros_cargos_pendientes' => $gastoPorCuota,
                'monto_pendiente' => $capitalPorCuota + $interesProyectado + $gastoPorCuota,
                'saldo_capital_credito' => $credito->capital_pendiente,
                'tipo_modificacion' => 'refinanciamiento',
                'motivo_modificacion' => "{$motivo} #{$i} — " . now()->format('d/m/Y'),
            ]);
        }

        if ($cuotasPendientesCount > 0) {
            $cuotasRestantes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                ->whereIn('estado', ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])
                ->where('numero_cuota', '<=', $numeroBase)
                ->get();
            foreach ($cuotasRestantes as $cuotaRestante) {
                // Solo reasignar capital a las que aún cargan capital pendiente > 0 o no fueron renovadas
                if ((float) ($cuotaRestante->capital_pendiente ?? 0) <= 0.01 && (float) ($cuotaRestante->interes_pendiente ?? 0) <= 0.01) {
                    continue;
                }
                $cuotaRestante->capital_proyectado = $capitalPorCuota;
                $cuotaRestante->capital_pendiente = $capitalPorCuota;
                $cuotaRestante->monto_cuota_proyectado = $capitalPorCuota
                    + (float) $cuotaRestante->interes_proyectado
                    + (float) ($cuotaRestante->otros_cargos_proyectados ?? 0);
                $cuotaRestante->monto_pendiente = $capitalPorCuota
                    + (float) ($cuotaRestante->interes_pendiente ?? 0)
                    + (float) ($cuotaRestante->mora_pendiente ?? 0)
                    + (float) ($cuotaRestante->otros_cargos_pendientes ?? 0);
                $cuotaRestante->save();
            }
        }

        $ultimaCuotaCreada = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->orderBy('numero_cuota', 'desc')
            ->first();

        if ($ultimaCuotaCreada) {
            $credito->fecha_vencimiento = $ultimaCuotaCreada->fecha_vencimiento;
        }
        $credito->numero_cuotas = (int) $credito->numero_cuotas + $periodosACrear;
        $credito->estado = 'vigente';
        $credito->dias_mora = 0;
        $credito->save();
    }

    /**
     * Corre la fecha de vencimiento (+N períodos) de todas las cuotas pendientes/abiertas del plan
     * y actualiza el vencimiento general del crédito (sin crear cuotas duplicadas).
     */
    private function correrFechaPlanPagos(CreditoPrendario $credito, CreditoMovimiento $movimiento, int $periodos = 1): void
    {
        $credito->refresh();
        if (in_array($credito->estado, ['pagado', 'liquidado', 'anulado', 'vendido'], true) || (float) $credito->capital_pendiente <= 0.01) {
            return;
        }

        $diasPorPeriodo = match ($credito->tipo_interes) {
            'diario' => 1,
            'semanal' => 7,
            'catorcenal' => 14,
            'quincenal' => 15,
            'cada_28_dias' => 28,
            'mensual' => 30,
            default => 30,
        };
        $diasCorrer = $diasPorPeriodo * max(1, $periodos);

        $cuotasAbiertas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        $hoy = now()->startOfDay();
        $ultimaFecha = null;
        $indice = 0;

        foreach ($cuotasAbiertas as $cuota) {
            $indice++;
            $fechaActual = $cuota->fecha_vencimiento ? Carbon::parse($cuota->fecha_vencimiento)->startOfDay() : $hoy->copy();

            // Si la cuota ya estaba vencida (< hoy), correr desde la fecha pagada ese día (hoy + N*período)
            // Si aún estaba vigente (>= hoy), respetar sus días restantes + período
            $fechaDesdeHoy = $hoy->copy()->addDays($diasCorrer * $indice);
            $fechaDesdeCuota = $fechaActual->copy()->addDays($diasCorrer);
            $nuevaFecha = $fechaActual->lt($hoy) ? $fechaDesdeHoy : ($fechaDesdeCuota->gt($fechaDesdeHoy) ? $fechaDesdeCuota : $fechaDesdeHoy);

            $cuota->fecha_vencimiento = $nuevaFecha;
            $cuota->dias_mora = 0;

            if ($nuevaFecha->gte($hoy)) {
                $cuota->estado = ((float) ($cuota->monto_total_pagado ?? 0) > 0.01) ? 'pagada_parcial' : 'pendiente';
            }

            if ($cuota->tipo_modificacion === 'original') {
                $cuota->tipo_modificacion = 'reestructuracion';
                $cuota->motivo_modificacion = "Fecha corrida +{$diasCorrer} días al pagar — " . now()->format('d/m/Y');
            } else {
                $cuota->motivo_modificacion = trim(($cuota->motivo_modificacion ?? '') . " | Fecha corrida +{$diasCorrer} días — " . now()->format('d/m/Y'));
            }
            $cuota->fecha_modificacion = now();
            $cuota->modificado_por = Auth::id() ?? 1;
            $cuota->save();

            $ultimaFecha = $nuevaFecha;
        }

        if ($ultimaFecha) {
            $credito->fecha_vencimiento = $ultimaFecha;
        } elseif ($credito->fecha_vencimiento) {
            $fechaVencActual = Carbon::parse($credito->fecha_vencimiento)->startOfDay();
            $baseVenc = $fechaVencActual->lt($hoy) ? $hoy->copy() : $fechaVencActual;
            $credito->fecha_vencimiento = $baseVenc->addDays($diasCorrer);
        }

        $credito->dias_mora = 0;
        $credito->estado = 'vigente';
        $credito->save();

        $obsActual = (string) ($movimiento->observaciones ?? '');
        if (!str_contains($obsActual, 'CORRE FECHA')) {
            $movimiento->observaciones = trim($obsActual . " [CORRE FECHA +{$diasCorrer}d]");
            $movimiento->save();
        }
    }

    /**
     * Distribuye el abono entre cuotas aplicando prelación
     * Primero cubre toda la mora de todas las cuotas,
     * luego todo el interés, luego otros cargos y finalmente el capital
     */
    private function distribuirAbonoPrelacion($cuotas, float $pagoMora, float $pagoInteres, float $pagoOtros, float $pagoCapital, CreditoPrendario $credito)
    {
        $moraRestante = $pagoMora;
        $interesRestante = $pagoInteres;
        $otrosRestante = $pagoOtros;
        $capitalRestante = $pagoCapital;

        foreach ($cuotas as $cuota) {
            // 1. Aplicar MORA
            $moraPendiente = max(0, ($cuota->mora_proyectada ?? 0) - ($cuota->mora_pagada ?? 0));
            $moraAAplicar = min($moraRestante, $moraPendiente);

            if ($moraAAplicar > 0) {
                $cuota->mora_pagada = (float)($cuota->mora_pagada ?? 0) + $moraAAplicar;
                $cuota->mora_pendiente = max(0, ($cuota->mora_proyectada ?? 0) - $cuota->mora_pagada);
                $moraRestante -= $moraAAplicar;
            }

            // 2. Aplicar INTERÉS
            $interesPendiente = max(0, $cuota->interes_proyectado - ($cuota->interes_pagado ?? 0));
            $interesAAplicar = min($interesRestante, $interesPendiente);

            if ($interesAAplicar > 0) {
                $cuota->interes_pagado = (float)($cuota->interes_pagado ?? 0) + $interesAAplicar;
                $cuota->interes_pendiente = max(0, $cuota->interes_proyectado - $cuota->interes_pagado);
                $interesRestante -= $interesAAplicar;
            }

            // 3. Aplicar OTROS CARGOS (Manejo de cuenta / Gastos)
            $otrosPendiente = max(0, ($cuota->otros_cargos_pendientes ?? max(0, ($cuota->otros_cargos_proyectados ?? 0) - ($cuota->otros_cargos_pagados ?? 0))));
            $otrosAAplicar = min($otrosRestante, $otrosPendiente);

            if ($otrosAAplicar > 0) {
                $cuota->otros_cargos_pagados = (float)($cuota->otros_cargos_pagados ?? 0) + $otrosAAplicar;
                $cuota->otros_cargos_pendientes = max(0, ($cuota->otros_cargos_proyectados ?? 0) - $cuota->otros_cargos_pagados);
                $otrosRestante -= $otrosAAplicar;
            }

            // 4. Aplicar CAPITAL
            $capitalPendiente = max(0, $cuota->capital_proyectado - ($cuota->capital_pagado ?? 0));
            $capitalAAplicar = min($capitalRestante, $capitalPendiente);

            if ($capitalAAplicar > 0) {
                $cuota->capital_pagado = (float)($cuota->capital_pagado ?? 0) + $capitalAAplicar;
                $cuota->capital_pendiente = max(0, $cuota->capital_proyectado - $cuota->capital_pagado);
                $capitalRestante -= $capitalAAplicar;
            }

            // 5. Actualizar totales y estado (incluyendo OTROS CARGOS)
            $cuota->monto_total_pagado = ($cuota->capital_pagado ?? 0) +
                                         ($cuota->interes_pagado ?? 0) +
                                         ($cuota->mora_pagada ?? 0) +
                                         ($cuota->otros_cargos_pagados ?? 0);

            $cuota->monto_pendiente = ($cuota->capital_pendiente ?? 0) +
                                     ($cuota->interes_pendiente ?? 0) +
                                     ($cuota->mora_pendiente ?? 0) +
                                     ($cuota->otros_cargos_pendientes ?? 0);

            $cuota->saldo_capital_credito = $credito->capital_pendiente;

            // Determinar estado
            if ($cuota->monto_pendiente <= 0.10) {
                $cuota->estado = 'pagada';
                $cuota->fecha_pago = now();
            } elseif ($cuota->monto_total_pagado > 0.10) {
                $cuota->estado = 'pagada_parcial';
            }

            $cuota->save();

            // Si ya no queda nada por aplicar, salir del loop
            if ($moraRestante <= 0.01 && $interesRestante <= 0.01 && $otrosRestante <= 0.01 && $capitalRestante <= 0.01) {
                break;
            }
        }
    }

    /**
     * Recalcula las cuotas abiertas con el nuevo capital pendiente del crédito.
     * Si $recalcularInteres=true (pago LIBRE con capital), también recalcula
     * el interés proyectado sobre el saldo: capital_pendiente × tasa del período.
     * La mora ya generada de la cuota actual se respeta; no se inventa mora nueva.
     */
    private function recalcularCuotasFuturas(CreditoPrendario $credito, bool $recalcularInteres = false)
    {
        $cuotasFuturas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        $nuevoInteres = null;
        if ($recalcularInteres) {
            $tasaPorPeriodo = $this->calcularTasaPorPeriodo(
                (float) $credito->tasa_interes,
                (string) $credito->tipo_interes,
                $credito->plan_interes_id,
                $credito
            );
            $nuevoInteres = round((float) $credito->capital_pendiente * $tasaPorPeriodo, 2);
        }

        foreach ($cuotasFuturas as $cuota) {
            // Actualizar capital sin restar dos veces capital_pagado (credito->capital_pendiente ya descuenta lo pagado)
            $capitalPagadoCuota = (float) ($cuota->capital_pagado ?? 0);
            $cuota->capital_proyectado = round((float) $credito->capital_pendiente + $capitalPagadoCuota, 2);
            $cuota->capital_pendiente = max(0, round((float) $credito->capital_pendiente, 2));

            if ($recalcularInteres && $nuevoInteres !== null) {
                $interesPagado = (float) ($cuota->interes_pagado ?? 0);
                $cuota->interes_proyectado = $nuevoInteres;
                $cuota->interes_pendiente = max(0, round($nuevoInteres - $interesPagado, 2));
                // Mora: se mantiene la ya proyectada/pagada; no se recalcula aquí
            }

            // Recalcular monto total de la cuota
            $cuota->monto_cuota_proyectado = (float) $cuota->capital_proyectado +
                                            (float) $cuota->interes_proyectado +
                                            (float) ($cuota->mora_proyectada ?? 0) +
                                            (float) ($cuota->otros_cargos_proyectados ?? 0);

            // Recalcular monto pendiente
            $cuota->monto_pendiente = (float) $cuota->capital_pendiente +
                                     (float) $cuota->interes_pendiente +
                                     (float) ($cuota->mora_pendiente ?? 0) +
                                     (float) ($cuota->otros_cargos_pendientes ?? 0);

            // Actualizar saldo de capital del crédito en esta cuota
            $cuota->saldo_capital_credito = $credito->capital_pendiente;

            $cuota->save();
        }
    }

    /**
     * Recalcula las cuotas futuras de un crédito cuando se pacta o modifica un descuento en intereses
     *
     * @param CreditoPrendario $credito
     * @param float $nuevoPorcentajeDescuento (0 a 100)
     * @param string|null $motivo
     * @return void
     */
    public function recalcularPlanPagosConDescuento(CreditoPrendario $credito, float $nuevoPorcentajeDescuento, ?string $motivo = null): void
    {
        $nuevoPorcentajeDescuento = max(0, min(100, $nuevoPorcentajeDescuento));

        // Actualizar crédito
        $credito->porcentaje_descuento_interes = $nuevoPorcentajeDescuento;
        if (!empty($motivo)) {
            $credito->descuento_interes_motivo = $motivo;
        }
        $credito->save();

        // Obtener cuotas pendientes/futuras (no pagadas completamente)
        $cuotasPendientes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->whereIn('estado', ['pendiente', 'renovada', 'vencida', 'en_mora'])
            ->orderBy('numero_cuota', 'asc')
            ->get();

        if ($cuotasPendientes->isEmpty()) {
            return;
        }

        $tasaBase = (float) $credito->tasa_interes;
        $tasaPeriodo = $this->calcularTasaPorPeriodo(
            $tasaBase,
            (string) $credito->tipo_interes,
            $credito->plan_interes_id,
            $credito
        );

        foreach ($cuotasPendientes as $cuota) {
            $capitalProyectado = (float) ($cuota->capital_proyectado ?? $cuota->capital_pendiente ?? 0);

            // Calcular interés base de la cuota según su capital proyectado o referencia
            $interesBase = round($capitalProyectado * $tasaPeriodo, 2);
            if ($interesBase <= 0 && (float) $cuota->interes_proyectado > 0) {
                $capitalReferencia = (float) $credito->capital_pendiente > 0 ? (float) $credito->capital_pendiente : (float) $credito->monto_prestamo;
                $interesBase = round($capitalReferencia * $tasaPeriodo, 2);
            }

            $interesConDescuento = $nuevoPorcentajeDescuento > 0 
                ? max(0, round($interesBase * (1 - ($nuevoPorcentajeDescuento / 100)), 2))
                : $interesBase;

            $cuota->interes_proyectado = $interesConDescuento;
            $cuota->interes_pendiente = max(0, round($interesConDescuento - (float) ($cuota->interes_pagado ?? 0), 2));

            $cuota->monto_cuota_proyectado = round(
                $cuota->capital_proyectado + 
                $interesConDescuento + 
                (float) ($cuota->mora_proyectada ?? 0) + 
                (float) ($cuota->otros_cargos_proyectados ?? 0), 
                2
            );

            $cuota->monto_pendiente = round(
                (float) ($cuota->capital_pendiente ?? $cuota->capital_proyectado) + 
                $cuota->interes_pendiente + 
                (float) ($cuota->mora_pendiente ?? 0) + 
                (float) ($cuota->otros_cargos_pendientes ?? 0), 
                2
            );

            $cuota->save();
        }

        // Actualizar monto de cuota en el crédito
        $primeraPendiente = $cuotasPendientes->first();
        if ($primeraPendiente && (float) $primeraPendiente->monto_cuota_proyectado > 0) {
            $credito->updateQuietly(['monto_cuota' => $primeraPendiente->monto_cuota_proyectado]);
        }
    }

    /**
     * ============================================================================
     * LIQUIDACIÓN
     * ============================================================================
     * Paga todo: Capital + Interés + Mora y cierra el crédito
     */
    private function procesarLiquidacion(CreditoPrendario $credito, float $monto, array $data)
    {
        $pctDescuentoManual = isset($data['porcentaje_descuento']) && $data['porcentaje_descuento'] !== '' ? (float) $data['porcentaje_descuento'] : null;
        $montoDescuentoManual = isset($data['monto_descuento']) && $data['monto_descuento'] !== '' ? (float) $data['monto_descuento'] : 0.0;
        $descuentoMotivo = $data['descuento_motivo'] ?? 'Descuento aplicado en liquidación';

        $calculo = $this->calcularDeudaAlDia($credito, null, $pctDescuentoManual);
        $totalDeuda = (float) $calculo['total_para_liquidar'];

        if ($montoDescuentoManual > 0 && ($pctDescuentoManual === null || $pctDescuentoManual <= 0)) {
            $totalDeuda = max(0, round($totalDeuda - $montoDescuentoManual, 2));
        }

        if ($monto < ($totalDeuda - 0.10)) {
            throw new \Exception("Monto insuficiente para liquidar. Total requerido con descuento: Q" . number_format($totalDeuda, 2));
        }

        $pagoCapital = $calculo['capital_pendiente'];
        $pagoInteres = $calculo['interes_acumulado'];
        if ($montoDescuentoManual > 0 && ($pctDescuentoManual === null || $pctDescuentoManual <= 0)) {
            $pagoInteres = max(0, round($pagoInteres - $montoDescuentoManual, 2));
        }
        $pagoMora = $calculo['mora_acumulada'];
        $pagoOtros = $calculo['otros_acumulados'] ?? 0;

        $textoDesc = '';
        if ($pctDescuentoManual !== null && $pctDescuentoManual > 0) {
            $textoDesc = " [Desc. Liquidación: {$pctDescuentoManual}% - {$descuentoMotivo}]";
        } elseif ($montoDescuentoManual > 0) {
            $textoDesc = " [Desc. Liquidación: Q" . number_format($montoDescuentoManual, 2) . " - {$descuentoMotivo}]";
        }
        $obsLiquidacion = "LIQUIDACIÓN TOTAL" . $textoDesc . (!empty($data['observaciones']) ? ' - ' . $data['observaciones'] : '');

        // Registrar Movimiento
        $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
        $movimiento = CreditoMovimiento::create([
            'credito_prendario_id' => $credito->id,
            'tipo_movimiento' => 'pago_total',
            'fecha_movimiento' => now(),
            'fecha_registro' => now(),
            'monto_total' => $monto,
            'capital' => $pagoCapital,
            'interes' => $pagoInteres,
            'mora' => $pagoMora,
            'otros_cargos' => $pagoOtros,
            'saldo_capital' => 0,
            'usuario_id' => Auth::id() ?? 1,
            'sucursal_id' => $credito->sucursal_id,
            'numero_movimiento' => Str::upper(Str::random(10)),
            'forma_pago' => $formaPago,
            'observaciones' => $obsLiquidacion,
            'estado' => 'activo'
        ]);

        // Actualizar Crédito
        $credito->capital_pendiente = 0;
        $credito->capital_pagado = (float)$credito->capital_pagado + (float)$pagoCapital;
        $credito->interes_pagado = (float)$credito->interes_pagado + (float)$pagoInteres;
        $credito->mora_pagada = (float)$credito->mora_pagada + (float)$pagoMora;
        $credito->interes_generado = (float)$credito->interes_generado + (float)$calculo['interes_acumulado'];
        $credito->mora_generada = (float)$credito->mora_generada + (float)$calculo['mora_acumulada'];
        $credito->fecha_ultimo_pago = now();
        $credito->fecha_cancelacion = now();
        $credito->estado = 'pagado';
        $credito->save();

        // Liberar Prendas
        $credito->prendas()->update(['estado' => 'recuperada']);

        // Marcar todas las cuotas pendientes como pagadas
        $this->liquidarPlanPagos($credito);

        // ========================================
        // REGISTRAR INGRESO A CAJA
        // ========================================
        $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
        CajaService::registrarPagoCredito(
            $monto,
            $credito->numero_credito,
            'LIQUIDACION',
            $movimiento->numero_movimiento,
            $clienteNombre
        );

        return $movimiento;
    }

    /**
     * Aplica el monto pagado a las cuotas del plan de pagos.
     */
    private function actualizarPlanPagos(CreditoPrendario $credito, float $montoPagado)
    {
        $cuota = CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('estado', '!=', 'pagada')
            ->orderBy('numero_cuota', 'asc')
            ->first();

        if ($cuota) {
            // Actualizar saldo de capital del crédito
            $cuota->saldo_capital_credito = $credito->capital_pendiente;

            // Calcular capital amortizado (diferencia entre proyectado y pendiente actual)
            $capitalAmortizado = max(0, $cuota->capital_proyectado - $credito->capital_pendiente);

            if ($capitalAmortizado > ($cuota->capital_pagado ?? 0)) {
                $cuota->capital_pagado = $capitalAmortizado;
                $cuota->capital_pendiente = max(0, $cuota->capital_proyectado - $capitalAmortizado);
            }

            // Determinar estado de la cuota
            if ($credito->capital_pendiente <= 0.10) {
                $cuota->estado = 'pagada';
                $cuota->fecha_pago = now();
                $cuota->capital_pendiente = 0;
            } elseif ($cuota->capital_pagado > 0.10) {
                $cuota->estado = 'pagada_parcial';
            } else {
                $cuota->estado = 'pendiente';
            }

            $cuota->save();
        }
    }

    /**
     * Marca todas las cuotas pendientes como pagadas (liquidación)
     */
    private function liquidarPlanPagos(CreditoPrendario $credito)
    {
        CreditoPlanPago::where('credito_prendario_id', $credito->id)
            ->where('estado', '!=', 'pagada')
            ->update([
                'estado' => 'pagada',
                'monto_pendiente' => 0,
                'capital_pendiente' => 0,
                'interes_pendiente' => 0,
                'mora_pendiente' => 0,
                'otros_cargos_pendientes' => 0,
                'saldo_capital_credito' => 0
            ]);
    }

    /**
     * ============================================================================
     * REACTIVACIÓN
     * ============================================================================
     * Reactiva un crédito liquidado para un nuevo ciclo
     */
    public function reactivar(CreditoPrendario $credito, array $data)
    {
        return DB::transaction(function () use ($credito, $data) {
            if ($credito->estado !== 'pagado' && $credito->estado !== 'liquidado') {
                throw new \Exception("Solo se pueden reactivar créditos pagados o liquidados.");
            }

            $monto = $credito->monto_aprobado;

            // Registrar Movimiento de Desembolso
            $formaPago = $data['forma_pago'] ?? $data['metodo_pago'] ?? 'efectivo';
            $movimiento = CreditoMovimiento::create([
                'credito_prendario_id' => $credito->id,
                'tipo_movimiento' => 'desembolso',
                'fecha_movimiento' => now(),
                'fecha_registro' => now(),
                'monto_total' => $monto,
                'capital' => $monto,
                'interes' => 0,
                'mora' => 0,
                'otros_cargos' => 0,
                'saldo_capital' => $monto,
                'usuario_id' => Auth::id() ?? 1,
                'sucursal_id' => $credito->sucursal_id,
                'numero_movimiento' => Str::upper(Str::random(10)),
                'forma_pago' => $formaPago,
                'observaciones' => "REACTIVACIÓN / REEMPEÑO - " . ($data['observaciones'] ?? ''),
                'estado' => 'activo'
            ]);

            // Actualizar Crédito
            $credito->capital_pendiente = $monto;
            $credito->interes_pendiente = 0;
            $credito->mora_pendiente = 0;
            $credito->fecha_desembolso = now();
            $credito->fecha_vencimiento = now()->addDays($credito->plazo_dias);
            $credito->fecha_ultimo_pago = null;
            $credito->fecha_cancelacion = null;
            $credito->estado = 'vigente';
            $credito->save();

            // Actualizar Prendas
            $credito->prendas()->update(['estado' => 'en_custodia']);

            // Generar Nueva Cuota
            $maxCuota = CreditoPlanPago::where('credito_prendario_id', $credito->id)->max('numero_cuota');
            $nuevoNumero = ($maxCuota ?? 0) + 1;

            $interesProyectado = $this->calcularInteresProyectado($credito);

            CreditoPlanPago::create([
                'credito_prendario_id' => $credito->id,
                'numero_cuota' => $nuevoNumero,
                'fecha_vencimiento' => $credito->fecha_vencimiento,
                'estado' => 'pendiente',
                'capital_proyectado' => $monto,
                'interes_proyectado' => $interesProyectado,
                'mora_proyectada' => 0,
                'monto_cuota_proyectado' => $monto + $interesProyectado,
                'capital_pendiente' => $monto,
                'interes_pendiente' => $interesProyectado,
                'monto_pendiente' => $monto + $interesProyectado,
                'saldo_capital_credito' => $monto,
                'tipo_modificacion' => 'reestructuracion',
                'motivo_modificacion' => 'Reactivación de crédito'
            ]);

            // ========================================
            // REGISTRAR DESEMBOLSO EN CAJA (EGRESO)
            // ========================================
            $clienteNombre = $credito->cliente ? ($credito->cliente->nombres . ' ' . $credito->cliente->apellidos) : null;
            $formaDesembolso = $data['forma_desembolso'] ?? 'efectivo';

            if ($formaDesembolso === 'efectivo') {
                // 🔒 REQUERIR CAJA ABIERTA para desembolso en efectivo (reactivación)
                if (!CajaService::tieneCajaAbierta()) {
                    throw new \Exception('Debe tener una caja abierta para realizar desembolsos en efectivo. Vaya a Caja → Aperturar Caja.');
                }
                CajaService::registrarDesembolso(
                    $monto,
                    $credito->numero_credito,
                    $clienteNombre,
                    $formaDesembolso
                );
            }

            return $movimiento;
        });
    }
}
