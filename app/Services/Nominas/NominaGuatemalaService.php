<?php

namespace App\Services\Nominas;

class NominaGuatemalaService
{
    public const BONIFICACION_INCENTIVO_GT = 250.00;
    public const DEDUCCION_PERSONAL_ISR_ANUAL = 48000.00;
    public const LIMITE_TRAMO_5_ISR = 300000.00;

    /**
     * Horas diarias legales por jornada (Arts. 116-117 Código de Trabajo GT)
     */
    public function horasPorJornada(string $jornada): int
    {
        return match (strtoupper($jornada)) {
            'MIXTO' => 7,
            'NOCTURNO' => 6,
            default => 8, // DIURNO
        };
    }

    /**
     * Cálculo de horas extra al 1.5x (Art. 121 Código de Trabajo)
     */
    public function calcularHorasExtra(float $salarioBaseMensual, float $horasExtra, string $jornada = 'DIURNO'): float
    {
        if ($horasExtra <= 0 || $salarioBaseMensual <= 0) {
            return 0.00;
        }
        $horasDia = $this->horasPorJornada($jornada);
        $valorHoraOrdinaria = ($salarioBaseMensual / 30) / $horasDia;
        return round($valorHoraOrdinaria * 1.5 * $horasExtra, 2);
    }

    /**
     * Cálculo de IGSS laboral, patronal, IRTRA, INTECAP y Complemento IGSS por base mínima.
     */
    public function calcularIgssYAportes(
        float $salarioAfectoIgss,
        string $regimen = 'GENERAL',
        float $baseMinimaIgss = 0.0
    ): array {
        $reg = strtoupper($regimen);
        if ($reg === 'EXENTO') {
            return [
                'igss_laboral' => 0.00,
                'igss_patronal' => 0.00,
                'irtra' => 0.00,
                'intecap' => 0.00,
                'complemento_igss' => 0.00,
            ];
        }

        $tasaLab = $reg === 'SOLO_EMA' ? 0.0300 : 0.0483;
        $tasaPat = $reg === 'SOLO_EMA' ? 0.0667 : 0.1067;

        $igssLaboral = round($salarioAfectoIgss * $tasaLab, 2);
        $igssPatronal = round($salarioAfectoIgss * $tasaPat, 2);
        $irtra = round($salarioAfectoIgss * 0.01, 2);
        $intecap = round($salarioAfectoIgss * 0.01, 2);

        // Complemento IGSS si el salario devengado es menor a la base mínima vigente
        $complemento = 0.00;
        if ($baseMinimaIgss > 0 && $salarioAfectoIgss < $baseMinimaIgss) {
            $diferenciaBase = $baseMinimaIgss - $salarioAfectoIgss;
            $complemento = round($diferenciaBase * ($tasaLab + $tasaPat), 2);
        }

        return [
            'igss_laboral' => $igssLaboral,
            'igss_patronal' => $igssPatronal,
            'irtra' => $irtra,
            'intecap' => $intecap,
            'complemento_igss' => $complemento,
        ];
    }

    /**
     * ISR mensual proyectado (5% hasta Q300,000 renta imponible anual, 7% excedente;
     * deducción personal Q48,000 + IGSS laboral anual + crédito Planilla IVA).
     */
    public function calcularIsrMensual(
        float $salarioOrdinarioMensual,
        float $bonificacionIncentivoMensual = self::BONIFICACION_INCENTIVO_GT,
        float $igssLaboralMensual = 0.0,
        float $creditoPlanillaIvaAnual = 0.0
    ): float {
        $rentaBrutaAnual = ($salarioOrdinarioMensual + $bonificacionIncentivoMensual) * 12;
        $deducciones = self::DEDUCCION_PERSONAL_ISR_ANUAL + ($igssLaboralMensual * 12);
        $rentaImponible = max(0.0, $rentaBrutaAnual - $deducciones);

        if ($rentaImponible <= 0) {
            return 0.00;
        }

        if ($rentaImponible <= self::LIMITE_TRAMO_5_ISR) {
            $isrAnual = $rentaImponible * 0.05;
        } else {
            $isrAnual = (self::LIMITE_TRAMO_5_ISR * 0.05) + (($rentaImponible - self::LIMITE_TRAMO_5_ISR) * 0.07);
        }

        $isrAnualNeto = max(0.0, $isrAnual - $creditoPlanillaIvaAnual);
        return round($isrAnualNeto / 12, 2);
    }

    /**
     * Liquidación mensual consolidada con prioridad legal de descuentos:
     * 1) IGSS laboral, 2) ISR, 3) Anticipo quincenal, 4) Préstamos / Otros descuentos
     * Garantiza salario_neto >= 0.00 siempre.
     */
    public function calcularNominaMensual(array $params): array
    {
        $salarioOrd = round((float) ($params['salario_ordinario'] ?? 0), 2);
        $horasExtra = $this->calcularHorasExtra(
            $salarioOrd,
            (float) ($params['horas_extra'] ?? 0),
            (string) ($params['jornada'] ?? 'DIURNO')
        );
        $incentivo = round((float) ($params['bonificacion_incentivo'] ?? self::BONIFICACION_INCENTIVO_GT), 2);
        $otrosIngresos = round((float) ($params['otros_ingresos'] ?? 0), 2);

        $baseIgss = round($salarioOrd + $horasExtra + $otrosIngresos, 2); // Incentivo exento de IGSS
        $totalDevengado = round($baseIgss + $incentivo, 2);

        $aportes = $this->calcularIgssYAportes(
            $baseIgss,
            (string) ($params['regimen_igss'] ?? 'GENERAL'),
            (float) ($params['base_minima_igss'] ?? 0.0)
        );

        $isr = $this->calcularIsrMensual(
            $salarioOrd,
            $incentivo,
            $aportes['igss_laboral'],
            (float) ($params['credito_iva_anual'] ?? 0.0)
        );

        // Prioridad legal de descuentos para que salario_neto nunca sea negativo
        $disponible = $totalDevengado;

        $igssAplicado = round(min($disponible, $aportes['igss_laboral']), 2);
        $disponible = round($disponible - $igssAplicado, 2);

        $isrAplicado = round(min($disponible, $isr), 2);
        $disponible = round($disponible - $isrAplicado, 2);

        $anticipoSolicitado = round((float) ($params['anticipo_quincenal'] ?? 0), 2);
        $anticipoAplicado = round(min($disponible, $anticipoSolicitado), 2);
        $disponible = round($disponible - $anticipoAplicado, 2);

        $otrosDescSolicitado = round((float) ($params['otros_descuentos'] ?? 0), 2);
        $otrosDescAplicado = round(min($disponible, $otrosDescSolicitado), 2);
        $disponible = round($disponible - $otrosDescAplicado, 2);

        $totalDeducciones = round($igssAplicado + $isrAplicado + $anticipoAplicado + $otrosDescAplicado, 2);

        return [
            'salario_ordinario' => $salarioOrd,
            'horas_extra_monto' => $horasExtra,
            'bonificacion_incentivo' => $incentivo,
            'otros_ingresos' => $otrosIngresos,
            'total_devengado' => $totalDevengado,
            'igss_laboral' => $igssAplicado,
            'isr_mensual' => $isrAplicado,
            'anticipo_descontado' => $anticipoAplicado,
            'otros_descuentos' => $otrosDescAplicado,
            'total_deducciones' => $totalDeducciones,
            'salario_neto' => round($disponible, 2),
            'igss_patronal' => $aportes['igss_patronal'],
            'irtra' => $aportes['irtra'],
            'intecap' => $aportes['intecap'],
            'complemento_igss' => $aportes['complemento_igss'],
        ];
    }

    /**
     * Aguinaldo (Decreto 76-78): 100% o 50%/50% proporcional a días laborados en el año (365).
     */
    public function calcularAguinaldo(float $salarioPromedioOrdinario, int $diasLaborados = 365, bool $esMitad50 = false): float
    {
        $anual = ($salarioPromedioOrdinario / 365) * min(365, max(0, $diasLaborados));
        return round($esMitad50 ? ($anual / 2) : $anual, 2);
    }

    /**
     * Bono 14 (Decreto 42-92): proporcional a días laborados (1 jul – 30 jun).
     */
    public function calcularBono14(float $salarioPromedioOrdinario, int $diasLaborados = 365): float
    {
        return round(($salarioPromedioOrdinario / 365) * min(365, max(0, $diasLaborados)), 2);
    }

    /**
     * Finiquito / Liquidación laboral Guatemala (Art. 82 Indemnización solo en despido injustificado;
     * exento de IGSS sobre aguinaldo, bono 14, incentivo e indemnización).
     */
    public function calcularFiniquito(
        float $salarioPromedioMensual,
        int $diasAntiguedadTotal,
        int $diasAguinaldoPendiente,
        int $diasBono14Pendiente,
        int $diasVacacionesPendientes,
        bool $despidoInjustificado = true
    ): array {
        // Art. 82: base indemnización incluye 1/12 aguinaldo + 1/12 bono 14 (= salario * 14 / 12)
        $salarioBaseIndemnizacion = ($salarioPromedioMensual * 14) / 12;
        $indemnizacion = $despidoInjustificado
            ? round(($salarioBaseIndemnizacion / 365) * max(0, $diasAntiguedadTotal), 2)
            : 0.00;

        $aguinaldo = $this->calcularAguinaldo($salarioPromedioMensual, $diasAguinaldoPendiente, false);
        $bono14 = $this->calcularBono14($salarioPromedioMensual, $diasBono14Pendiente);
        $vacaciones = round(($salarioPromedioMensual / 30) * max(0, $diasVacacionesPendientes), 2);

        return [
            'indemnizacion' => $indemnizacion,
            'aguinaldo_proporcional' => $aguinaldo,
            'bono14_proporcional' => $bono14,
            'vacaciones_proporcionales' => $vacaciones,
            'total_finiquito' => round($indemnizacion + $aguinaldo + $bono14 + $vacaciones, 2),
        ];
    }
}
