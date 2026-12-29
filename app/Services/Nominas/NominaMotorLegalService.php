<?php

namespace App\Services\Nominas;

use Carbon\Carbon;

/**
 * Motor puro de cálculo legal laboral para Guatemala (sin Eloquent ni DB).
 * Cubre Código de Trabajo (Arts. 82, 83, 116-121, 130-134), Decreto 76-78 (Aguinaldo),
 * Decreto 42-92 (Bono 14), Decreto 37-2001 (Bonificación Incentivo), IGSS e ISR.
 */
class NominaMotorLegalService
{
    public const BONIFICACION_INCENTIVO_GT = 250.00;
    public const DEDUCCION_PERSONAL_ISR = 48000.00;
    public const LIMITE_TRAMO_ISR = 300000.00;
    public const TASA_PRIMER_TRAMO_ISR = 5.00;
    public const TASA_SEGUNDO_TRAMO_ISR = 7.00;
    public const TOPE_PLANILLA_IVA = 12000.00;

    private readonly CotizacionIgssNominaService $igssService;

    public function __construct(?CotizacionIgssNominaService $igssService = null)
    {
        $this->igssService = $igssService ?? new CotizacionIgssNominaService();
    }

    // ==================== 1. JORNADAS Y HORAS EXTRA (Arts. 116–121) ====================

    public function horasPorJornada(string $jornada): int
    {
        return match (strtoupper(trim($jornada))) {
            'MIXTO', 'VESPERTINO' => 7,
            'NOCTURNO' => 6,
            default => 8, // DIURNO
        };
    }

    public function valorHoraOrdinaria(float $salarioBaseMensual, string $jornada = 'DIURNO'): float
    {
        if ($salarioBaseMensual <= 0) {
            return 0.0000;
        }
        $horasDia = $this->horasPorJornada($jornada);
        return round(($salarioBaseMensual / 30) / $horasDia, 4);
    }

    public function valorHoraExtra(float $salarioBaseMensual, string $jornada = 'DIURNO'): float
    {
        if ($salarioBaseMensual <= 0) {
            return 0.0000;
        }
        $horasDia = $this->horasPorJornada($jornada);
        return round((($salarioBaseMensual / 30) / $horasDia) * 1.5, 4);
    }

    public function calcularHorasExtra(float $salarioBaseMensual, float $horasExtra, string $jornada = 'DIURNO'): float
    {
        if ($horasExtra <= 0 || $salarioBaseMensual <= 0) {
            return 0.00;
        }
        return round($this->valorHoraExtra($salarioBaseMensual, $jornada) * $horasExtra, 2);
    }

    // ==================== 2. HELPERS DE PERÍODO Y PROMEDIO ====================

    public function pagosPorAnio(string $tipoFrecuencia, ?float $pagosMes = null): float
    {
        $tipo = strtoupper(trim($tipoFrecuencia));
        return match ($tipo) {
            'MENSUAL' => 12.0,
            'QUINCENAL' => 24.0,
            'CATORCENAL' => 26.0,
            'SEMANAL' => 52.0,
            default => ($pagosMes !== null && $pagosMes > 0) ? round($pagosMes * 12, 2) : 12.0,
        };
    }

    public function factorPeriodo(string $tipoFrecuencia, ?float $pagosMes = null): float
    {
        $ppa = $this->pagosPorAnio($tipoFrecuencia, $pagosMes);
        return $ppa > 0 ? round(12.0 / $ppa, 6) : 1.0;
    }

    public function sueldoTrasAusencias(
        float $salarioBase,
        float $bonificacionBase,
        float $diasSinGoce,
        float $diasMes = 30.0
    ): array {
        $base = max(1.0, $diasMes);
        $ausencias = min($base, max(0.0, $diasSinGoce));
        $laborados = round(max(0.0, $base - $ausencias), 2);
        $factor = $laborados / $base;

        return [
            'dias_laborados' => $laborados,
            'dias_ausencia' => round($ausencias, 2),
            'factor' => round($factor, 6),
            'salario_ordinario' => round($salarioBase * $factor, 2),
            'bonificacion_incentivo' => round($bonificacionBase * $factor, 2),
        ];
    }

    public function sueldoProporcionalDias(float $salarioMensual, float $dias, float $baseDias = 30.0): float
    {
        return round(($salarioMensual / max(1.0, $baseDias)) * max(0.0, $dias), 2);
    }

    public function diasLibroSalarios(
        string $fechaIngreso,
        string $periodoInicio,
        string $periodoFin,
        float $diasSinGoce = 0.0,
        ?string $fechaBaja = null
    ): int {
        $pIni = Carbon::parse($periodoInicio)->startOfDay();
        $pFin = Carbon::parse($periodoFin)->startOfDay();
        $ingreso = Carbon::parse($fechaIngreso)->startOfDay();
        $baja = $fechaBaja ? Carbon::parse($fechaBaja)->startOfDay() : null;

        if ($ingreso->gt($pFin) || ($baja && $baja->lt($pIni))) {
            return 0;
        }

        $inicioEfectivo = $ingreso->gt($pIni) ? $ingreso : $pIni;
        $finEfectivo = ($baja && $baja->lt($pFin)) ? $baja : $pFin;

        if ($inicioEfectivo->equalTo($pIni) && $finEfectivo->equalTo($pFin)) {
            $diasBase = 30;
        } else {
            $diasBase = min(30, $inicioEfectivo->diffInDays($finEfectivo) + 1);
        }

        return (int) max(0, min(30, round($diasBase - max(0.0, $diasSinGoce))));
    }

    /**
     * Promedio salarial ponderado por días usando tramos de historial salarial.
     *
     * @param array<int, array{fecha_vigencia: string, salario: float}> $tramosHistorial
     */
    public function promedioSalarial(
        array $tramosHistorial,
        string $fechaInicioVentana,
        string $fechaFinVentana,
        float $salarioFallback = 0.0
    ): float {
        $winIni = Carbon::parse($fechaInicioVentana)->startOfDay();
        $winFin = Carbon::parse($fechaFinVentana)->startOfDay();
        if ($winFin->lt($winIni)) {
            return round(max(0.0, $salarioFallback), 2);
        }

        if (empty($tramosHistorial)) {
            return round(max(0.0, $salarioFallback), 2);
        }

        $tramos = array_map(function ($t) {
            return [
                'fecha' => Carbon::parse($t['fecha_vigencia'])->startOfDay(),
                'salario' => round(max(0.0, (float) ($t['salario'] ?? 0)), 2),
            ];
        }, $tramosHistorial);

        usort($tramos, fn ($a, $b) => $a['fecha']->timestamp <=> $b['fecha']->timestamp);

        $totalDias = 0;
        $sumaPonderada = 0.0;
        $count = count($tramos);

        for ($i = 0; $i < $count; $i++) {
            $inicioTramo = $tramos[$i]['fecha'];
            $finTramo = ($i + 1 < $count)
                ? $tramos[$i + 1]['fecha']->copy()->subDay()
                : $winFin->copy();

            if ($finTramo->lt($winIni) || $inicioTramo->gt($winFin)) {
                continue;
            }

            $effIni = $inicioTramo->gt($winIni) ? $inicioTramo : $winIni;
            $effFin = $finTramo->lt($winFin) ? $finTramo : $winFin;

            if ($effFin->gte($effIni)) {
                $dias = $effIni->diffInDays($effFin) + 1;
                $totalDias += $dias;
                $sumaPonderada += $dias * $tramos[$i]['salario'];
            }
        }

        if ($totalDias <= 0) {
            return round(max(0.0, $salarioFallback), 2);
        }

        return round($sumaPonderada / $totalDias, 2);
    }

    // ==================== 3. ISR EXACTA, MARGINAL Y AJUSTE ANUAL ====================

    public function isrAnual(float $rentaBrutaAnual, float $igssLaboralAnual, array $paramIsr = []): float
    {
        $deduccionPersonal = (float) ($paramIsr['deduccion_personal'] ?? self::DEDUCCION_PERSONAL_ISR);
        $limite = (float) ($paramIsr['limite_primer_tramo'] ?? self::LIMITE_TRAMO_ISR);
        $tasa1 = (float) ($paramIsr['tasa_primer_tramo'] ?? self::TASA_PRIMER_TRAMO_ISR) / 100;
        $tasa2 = (float) ($paramIsr['tasa_segundo_tramo'] ?? self::TASA_SEGUNDO_TRAMO_ISR) / 100;

        $rentaImponible = max(0.0, $rentaBrutaAnual - $deduccionPersonal - max(0.0, $igssLaboralAnual));
        if ($rentaImponible <= 0.0) {
            return 0.00;
        }

        if ($rentaImponible <= $limite) {
            return round($rentaImponible * $tasa1, 2);
        }

        return round(($limite * $tasa1) + (($rentaImponible - $limite) * $tasa2), 2);
    }

    public function retencionIsrPeriodo(
        float $salarioOrdinarioMensual,
        float $bonificacionIncentivoMensual,
        float $igssOrdinarioMensual,
        float $ingresosVariablesAfectosIsr = 0.0,
        float $igssVariables = 0.0,
        array $paramIsr = [],
        bool $incluirIncentivo = true,
        float $creditoPlanillaIvaAnual = 0.0,
        float $pagosPorAnio = 12.0
    ): array {
        $topeIva = (float) ($paramIsr['tope_planilla_iva'] ?? self::TOPE_PLANILLA_IVA);
        $creditoIvaCap = min($topeIva, max(0.0, $creditoPlanillaIvaAnual));

        $baseMensual = $salarioOrdinarioMensual + ($incluirIncentivo ? $bonificacionIncentivoMensual : 0.0);
        $rentaOrdAnual = round($baseMensual * 12, 2);
        $igssOrdAnual = round($igssOrdinarioMensual * 12, 2);

        $isrOrdAnual = $this->isrAnual($rentaOrdAnual, $igssOrdAnual, $paramIsr);
        $isrOrdAnualNeto = max(0.0, round($isrOrdAnual - $creditoIvaCap, 2));

        $ppa = max(1.0, $pagosPorAnio);
        $isrOrdinarioPeriodo = round($isrOrdAnualNeto / $ppa, 2);

        $vars = max(0.0, $ingresosVariablesAfectosIsr);
        $igssVars = max(0.0, $igssVariables);
        $isrMarginal = 0.00;
        if ($vars > 0.0) {
            $isrConVars = $this->isrAnual($rentaOrdAnual + $vars, $igssOrdAnual + $igssVars, $paramIsr);
            $isrMarginal = round(max(0.0, $isrConVars - $isrOrdAnual), 2);
        }

        return [
            'renta_ordinaria_anual' => $rentaOrdAnual,
            'igss_ordinario_anual' => $igssOrdAnual,
            'credito_iva_aplicado' => round($creditoIvaCap, 2),
            'isr_anual_ordinario' => $isrOrdAnual,
            'isr_ordinario_periodo' => $isrOrdinarioPeriodo,
            'isr_marginal_variables' => $isrMarginal,
            'isr_total_periodo' => round($isrOrdinarioPeriodo + $isrMarginal, 2),
        ];
    }

    public function ajusteAnualIsr(
        float $rentaBrutaRealAnual,
        float $igssLaboralRealAnual,
        float $isrRetenidoAcumulado,
        float $planillaIvaPresentada = 0.0,
        array $paramIsr = []
    ): array {
        $topeIva = (float) ($paramIsr['tope_planilla_iva'] ?? self::TOPE_PLANILLA_IVA);
        $isrDeterminado = $this->isrAnual($rentaBrutaRealAnual, $igssLaboralRealAnual, $paramIsr);
        $creditoIvaAplicado = round(min($topeIva, max(0.0, $planillaIvaPresentada), $isrDeterminado), 2);
        $isrNetoAnual = round(max(0.0, $isrDeterminado - $creditoIvaAplicado), 2);
        $retenido = round(max(0.0, $isrRetenidoAcumulado), 2);
        $diferencia = round($isrNetoAnual - $retenido, 2);

        return [
            'isr_determinado' => $isrDeterminado,
            'credito_iva_aplicado' => $creditoIvaAplicado,
            'isr_neto_anual' => $isrNetoAnual,
            'isr_retenido_acumulado' => $retenido,
            'diferencia' => $diferencia,
            'retener_adicional' => $diferencia > 0 ? $diferencia : 0.00,
            'devolver_empleado' => $diferencia < 0 ? round(abs($diferencia), 2) : 0.00,
        ];
    }

    // ==================== 4. PRIORIDAD LEGAL DE DESCUENTOS (5 NIVELES) ====================

    public function aplicarDescuentosConPrioridad(float $totalDevengado, array $deducciones): array
    {
        $disponible = round(max(0.0, $totalDevengado), 2);
        $orden = [
            ['prioridad' => 1, 'tipo' => 'IGSS', 'clave' => 'igss_laboral'],
            ['prioridad' => 2, 'tipo' => 'ISR', 'clave' => 'isr_retenido'],
            ['prioridad' => 3, 'tipo' => 'JUDICIAL', 'clave' => 'embargos_judiciales'],
            ['prioridad' => 4, 'tipo' => 'ANTICIPO', 'clave' => 'anticipo_quincenal'],
            ['prioridad' => 5, 'tipo' => 'PRESTAMO', 'clave' => 'prestamos'],
            ['prioridad' => 5, 'tipo' => 'OTRO', 'clave' => 'otros_descuentos'],
        ];

        $aplicados = [];
        $pendientes = [];
        $detalle = [];
        $totalDeducciones = 0.00;

        foreach ($orden as $item) {
            $clave = $item['clave'];
            $solicitado = round(max(0.0, (float) ($deducciones[$clave] ?? 0.0)), 2);
            $aplicado = round(min($disponible, $solicitado), 2);
            $pendiente = round(max(0.0, $solicitado - $aplicado), 2);

            $disponible = round(max(0.0, $disponible - $aplicado), 2);
            $totalDeducciones = round($totalDeducciones + $aplicado, 2);

            $aplicados[$clave] = $aplicado;
            $pendientes[$clave] = $pendiente;

            if ($solicitado > 0.0) {
                $detalle[] = [
                    'prioridad' => $item['prioridad'],
                    'tipo' => $item['tipo'],
                    'clave' => $clave,
                    'monto_solicitado' => $solicitado,
                    'monto_aplicado' => $aplicado,
                    'monto_pendiente' => $pendiente,
                ];
            }
        }

        return [
            'igss_laboral' => $aplicados['igss_laboral'],
            'isr_retenido' => $aplicados['isr_retenido'],
            'embargos_judiciales' => $aplicados['embargos_judiciales'],
            'anticipo_descontado' => $aplicados['anticipo_quincenal'],
            'prestamos_descontados' => $aplicados['prestamos'],
            'otros_descuentos' => $aplicados['otros_descuentos'],
            'total_deducciones' => $totalDeducciones,
            'salario_neto' => round($disponible, 2),
            'pendientes' => $pendientes,
            'detalle_descuentos' => $detalle,
        ];
    }

    // ==================== 5. ANTICIPO QUINCENAL Y PAGO INTEGRAL ====================

    public function calcularAnticipoQuincenal(
        float $salarioBase,
        string $modo = 'HEREDA',
        float $valor = 0.0,
        float $porcentajeGlobal = 40.0
    ): float {
        $base = max(0.0, $salarioBase);
        return match (strtoupper(trim($modo))) {
            'NINGUNO' => 0.00,
            'MONTO' => round(max(0.0, min($base, $valor)), 2),
            'PORCENTAJE' => round($base * (max(0.0, min(100.0, $valor)) / 100), 2),
            default => round($base * (max(0.0, min(100.0, $porcentajeGlobal)) / 100), 2),
        };
    }

    public function calcularPagoPeriodo(array $params): array
    {
        $salarioBase = round(max(0.0, (float) ($params['salario_base'] ?? 0)), 2);
        $bonifBase = round(max(0.0, (float) ($params['bonificacion_incentivo'] ?? self::BONIFICACION_INCENTIVO_GT)), 2);
        $diasSinGoce = max(0.0, (float) ($params['dias_sin_goce'] ?? 0));
        $aus = $this->sueldoTrasAusencias($salarioBase, $bonifBase, $diasSinGoce);

        $horasExtra = $this->calcularHorasExtra(
            $salarioBase,
            (float) ($params['horas_extra'] ?? 0),
            (string) ($params['jornada'] ?? 'DIURNO')
        );
        $comisiones = round(max(0.0, (float) ($params['comisiones'] ?? 0)), 2);
        $otrosIngresos = round(max(0.0, (float) ($params['otros_ingresos'] ?? 0)), 2);
        $ingresosVariablesExentosIgss = round(max(0.0, (float) ($params['otros_ingresos_exentos_igss'] ?? 0)), 2);

        $baseIgssOrd = $aus['salario_ordinario'];
        $baseIgssVar = round($horasExtra + $comisiones + $otrosIngresos, 2);
        $baseIgssTotal = round($baseIgssOrd + $baseIgssVar, 2);

        $totalDevengado = round($baseIgssTotal + $ingresosVariablesExentosIgss + $aus['bonificacion_incentivo'], 2);

        $tasasIgss = $params['tasas_igss'] ?? ['regimen' => (string) ($params['regimen_igss'] ?? 'GENERAL')];
        $flags = $params['flags'] ?? [];

        $cotOrd = $this->igssService->calcular($baseIgssOrd, $tasasIgss, $flags);
        $cotTotal = $this->igssService->calcular($baseIgssTotal, $tasasIgss, $flags);
        $igssVariables = round(max(0.0, $cotTotal['igss_laboral'] - $cotOrd['igss_laboral']), 2);

        $isrRes = $this->retencionIsrPeriodo(
            $aus['salario_ordinario'],
            $aus['bonificacion_incentivo'],
            $cotOrd['igss_laboral'],
            round($horasExtra + $comisiones + $otrosIngresos, 2),
            $igssVariables,
            $params['param_isr'] ?? [],
            (bool) ($params['incluir_incentivo_isr'] ?? true),
            (float) ($params['credito_iva_anual'] ?? 0.0),
            (float) ($params['pagos_por_anio'] ?? 12.0)
        );

        $desc = $this->aplicarDescuentosConPrioridad($totalDevengado, [
            'igss_laboral' => $cotTotal['igss_laboral'],
            'isr_retenido' => $isrRes['isr_total_periodo'],
            'embargos_judiciales' => (float) ($params['embargos_judiciales'] ?? 0),
            'anticipo_quincenal' => (float) ($params['anticipo_quincenal'] ?? 0),
            'prestamos' => (float) ($params['prestamos'] ?? 0),
            'otros_descuentos' => (float) ($params['otros_descuentos'] ?? 0),
        ]);

        return array_merge([
            'dias_laborados' => $aus['dias_laborados'],
            'salario_ordinario' => $aus['salario_ordinario'],
            'horas_extra_monto' => $horasExtra,
            'bonificacion_incentivo' => $aus['bonificacion_incentivo'],
            'comisiones' => $comisiones,
            'otros_ingresos' => round($otrosIngresos + $ingresosVariablesExentosIgss, 2),
            'total_devengado' => $totalDevengado,
            'igss_patronal' => $cotTotal['igss_patronal'],
            'irtra' => $cotTotal['irtra'],
            'intecap' => $cotTotal['intecap'],
            'complemento_igss' => $cotTotal['complemento_igss'],
            'isr_detalle' => $isrRes,
            'igss_detalle' => $cotTotal,
        ], $desc);
    }

    // ==================== 6. AGUINALDO, BONO 14 Y VACACIONES ====================

    public function calcularAguinaldo(
        float $salarioPromedio,
        int $diasLaborados = 365,
        string $modalidad = '100',
        float $yaPagado = 0.0,
        bool $tieneAguinaldo = true
    ): array {
        if (!$tieneAguinaldo || $salarioPromedio <= 0 || $diasLaborados <= 0) {
            return [
                'modalidad' => strtoupper($modalidad),
                'dias_laborados' => max(0, $diasLaborados),
                'total_anual' => 0.00,
                'ya_pagado' => round(max(0.0, $yaPagado), 2),
                'monto_pago' => 0.00,
                'saldo_pendiente' => 0.00,
            ];
        }

        $dias = min(365, max(0, $diasLaborados));
        $totalAnual = round(($salarioPromedio / 365) * $dias, 2);
        $pagado = round(max(0.0, $yaPagado), 2);
        $mod = strtoupper(trim($modalidad));

        $montoPago = match ($mod) {
            '50_50', '50', '50_50_TRAMO1' => round(min(max(0.0, $totalAnual - $pagado), $totalAnual / 2), 2),
            '50_50_TRAMO2' => round(max(0.0, $totalAnual - $pagado), 2),
            default => round(max(0.0, $totalAnual - $pagado), 2),
        };

        $saldoPendiente = round(max(0.0, $totalAnual - $pagado - $montoPago), 2);

        return [
            'modalidad' => $mod,
            'dias_laborados' => $dias,
            'total_anual' => $totalAnual,
            'ya_pagado' => $pagado,
            'monto_pago' => $montoPago,
            'saldo_pendiente' => $saldoPendiente,
        ];
    }

    public function calcularBono14(
        float $salarioPromedio,
        int $diasLaborados = 365,
        bool $tieneBono14 = true
    ): float {
        if (!$tieneBono14 || $salarioPromedio <= 0 || $diasLaborados <= 0) {
            return 0.00;
        }
        $dias = min(365, max(0, $diasLaborados));
        return round(($salarioPromedio / 365) * $dias, 2);
    }

    public function calcularVacaciones(
        float $salarioPromedio,
        float $diasDerecho = 15.0,
        float $diasTomados = 0.0,
        ?int $diasServicioCiclo = null,
        bool $esProporcionalLiquidacion = false,
        bool $tieneVacaciones = true
    ): array {
        if (!$tieneVacaciones || $salarioPromedio <= 0) {
            return [
                'dias_ganados' => 0.0,
                'dias_tomados' => round(max(0.0, $diasTomados), 2),
                'dias_pendientes' => 0.0,
                'valor_dia' => 0.00,
                'monto' => 0.00,
            ];
        }

        $diasGanados = ($esProporcionalLiquidacion && $diasServicioCiclo !== null)
            ? round(($diasDerecho / 365) * min(365, max(0, $diasServicioCiclo)), 2)
            : round(max(0.0, $diasDerecho), 2);

        $tomados = round(max(0.0, $diasTomados), 2);
        $pendientes = round(max(0.0, $diasGanados - $tomados), 2);
        $valorDia = round($salarioPromedio / 30, 4);

        return [
            'dias_ganados' => $diasGanados,
            'dias_tomados' => $tomados,
            'dias_pendientes' => $pendientes,
            'valor_dia' => $valorDia,
            'monto' => round($pendientes * $valorDia, 2),
        ];
    }

    // ==================== 7. PREAVISO (Art. 83) Y FINIQUITO INTEGRAL (Art. 82) ====================

    public function diasPreavisoArt83(int $diasAntiguedad): int
    {
        return match (true) {
            $diasAntiguedad < 60 => 0,     // < 2 meses
            $diasAntiguedad < 180 => 7,    // 2 a < 6 meses
            $diasAntiguedad < 365 => 10,   // 6 a < 12 meses
            $diasAntiguedad < 1825 => 14,  // 1 a < 5 años
            default => 30,                 // >= 5 años
        };
    }

    public function calcularPreaviso(float $salarioMensual, int $diasAntiguedad): array
    {
        $dias = $this->diasPreavisoArt83(max(0, $diasAntiguedad));
        $monto = $dias > 0 ? round(($salarioMensual / 30) * $dias, 2) : 0.00;

        return [
            'dias_preaviso' => $dias,
            'monto' => $monto,
        ];
    }

    public function calcularFiniquitoIntegral(array $params): array
    {
        $salarioPromedio = round(max(0.0, (float) ($params['salario_promedio'] ?? 0)), 2);
        $diasAntiguedad = max(0, (int) ($params['dias_antiguedad_total'] ?? 0));
        $despidoInjust = (bool) ($params['despido_injustificado'] ?? false);
        $baseTipo = strtoupper((string) ($params['base_indemnizacion_tipo'] ?? 'CON_PRESTACIONES'));

        // Art. 82: CON_PRESTACIONES = salario * 14/12; SOLO_SUELDO = salario
        $baseIndemnizacion = $baseTipo === 'SOLO_SUELDO'
            ? $salarioPromedio
            : ($salarioPromedio * 14) / 12;

        $indemnizacion = $despidoInjust
            ? round(($baseIndemnizacion / 365) * $diasAntiguedad, 2)
            : 0.00;

        $diasSalPend = max(0.0, (float) ($params['dias_salario_pendiente'] ?? 0));
        $salarioPendiente = $this->sueldoProporcionalDias($salarioPromedio, $diasSalPend);

        $bonifMensual = (float) ($params['bonificacion_incentivo'] ?? self::BONIFICACION_INCENTIVO_GT);
        $incentivoProp = $diasSalPend > 0
            ? round(($bonifMensual / 30) * $diasSalPend, 2)
            : 0.00;

        $aguinaldoRes = $this->calcularAguinaldo(
            $salarioPromedio,
            max(0, (int) ($params['dias_aguinaldo'] ?? 0)),
            '100',
            (float) ($params['aguinaldo_ya_pagado'] ?? 0),
            (bool) ($params['tiene_aguinaldo'] ?? true)
        );
        $bono14 = $this->calcularBono14(
            $salarioPromedio,
            max(0, (int) ($params['dias_bono14'] ?? 0)),
            (bool) ($params['tiene_bono14'] ?? true)
        );

        $diasVac = max(0.0, (float) ($params['dias_vacaciones'] ?? 0));
        $vacaciones = (bool) ($params['tiene_vacaciones'] ?? true)
            ? round(($salarioPromedio / 30) * $diasVac, 2)
            : 0.00;

        $preavisoCalc = $this->calcularPreaviso($salarioPromedio, $diasAntiguedad);
        $preavisoIngreso = !empty($params['pagar_preaviso']) ? $preavisoCalc['monto'] : 0.00;
        $preavisoDescuento = !empty($params['descontar_preaviso']) ? $preavisoCalc['monto'] : 0.00;

        // IGSS selectivo: SOLO sobre salario pendiente + vacaciones + preaviso ingreso
        // NUNCA sobre aguinaldo, bono 14, bonificación incentivo ni indemnización
        $baseIgssSelectivo = round($salarioPendiente + $vacaciones + $preavisoIngreso, 2);
        $igssFin = $this->igssService->calcular(
            $baseIgssSelectivo,
            $params['tasas_igss'] ?? ['regimen' => (string) ($params['regimen_igss'] ?? 'GENERAL')],
            $params['flags'] ?? []
        );

        $saldoPrestamos = round(max(0.0, (float) ($params['saldo_prestamos'] ?? 0)), 2);
        $otrosDescuentos = round(max(0.0, (float) ($params['otros_descuentos'] ?? 0)), 2);

        $totalIngresos = round(
            $indemnizacion
            + $salarioPendiente
            + $incentivoProp
            + $aguinaldoRes['monto_pago']
            + $bono14
            + $vacaciones
            + $preavisoIngreso,
            2
        );

        $totalDeducciones = round(
            $igssFin['igss_laboral']
            + $preavisoDescuento
            + $saldoPrestamos
            + $otrosDescuentos,
            2
        );

        $netoAPagar = round(max(0.0, $totalIngresos - $totalDeducciones), 2);

        return [
            'base_indemnizacion_tipo' => $baseTipo,
            'indemnizacion' => $indemnizacion,
            'salario_pendiente' => $salarioPendiente,
            'incentivo_proporcional' => $incentivoProp,
            'aguinaldo_proporcional' => $aguinaldoRes['monto_pago'],
            'bono14_proporcional' => $bono14,
            'vacaciones_proporcionales' => $vacaciones,
            'dias_preaviso' => $preavisoCalc['dias_preaviso'],
            'preaviso_ingreso' => $preavisoIngreso,
            'preaviso_descuento' => $preavisoDescuento,
            'base_igss_selectivo' => $baseIgssSelectivo,
            'igss_finiquito' => $igssFin['igss_laboral'],
            'saldo_prestamos' => $saldoPrestamos,
            'otros_descuentos' => $otrosDescuentos,
            'total_ingresos' => $totalIngresos,
            'total_deducciones' => $totalDeducciones,
            'neto_a_pagar' => $netoAPagar,
        ];
    }

    // ==================== 8. PROVISIONES MENSUALES ====================

    public function calcularProvisionesMensuales(
        float $sueldoDevengadoReal,
        float $tasaIndemnizacion = 9.7222,
        array $flags = [],
        bool $incluirVacaciones = true
    ): array {
        $base = round(max(0.0, $sueldoDevengadoReal), 2);
        $tieneAgu = array_key_exists('tiene_aguinaldo', $flags) ? (bool) $flags['tiene_aguinaldo'] : true;
        $tieneB14 = array_key_exists('tiene_bono14', $flags) ? (bool) $flags['tiene_bono14'] : true;
        $tieneVac = array_key_exists('tiene_vacaciones', $flags) ? (bool) $flags['tiene_vacaciones'] : true;

        $agu = $tieneAgu ? round($base / 12, 2) : 0.00;
        $b14 = $tieneB14 ? round($base / 12, 2) : 0.00;
        $vac = ($incluirVacaciones && $tieneVac) ? round($base * (15 / 360), 2) : 0.00;
        $ind = round($base * ($tasaIndemnizacion / 100), 2);

        return [
            'prov_aguinaldo' => $agu,
            'prov_bono14' => $b14,
            'prov_vacaciones' => $vac,
            'prov_indemnizacion' => $ind,
            'total_provisiones' => round($agu + $b14 + $vac + $ind, 2),
        ];
    }
}
