<?php

namespace App\Services\Nominas;

/**
 * Servicio puro de dominio (sin Eloquent ni DB) para cálculo de IGSS, IRTRA,
 * INTECAP y Complemento IGSS por base mínima (Guatemala).
 */
class CotizacionIgssNominaService
{
    public function calcular(float $baseIgss, array $tasas = [], array $flags = []): array
    {
        $regimen = strtoupper(trim((string) ($tasas['regimen'] ?? 'GENERAL')));
        $base = round(max(0.0, $baseIgss), 2);
        $baseMinima = round(max(0.0, (float) ($tasas['base_minima'] ?? 0.0)), 2);

        $tieneIgss = array_key_exists('tiene_igss', $flags) ? (bool) $flags['tiene_igss'] : true;
        $tieneIrtra = array_key_exists('tiene_irtra', $flags) ? (bool) $flags['tiene_irtra'] : true;
        $tieneIntecap = array_key_exists('tiene_intecap', $flags) ? (bool) $flags['tiene_intecap'] : true;

        if ($regimen === 'EXENTO' || $base <= 0.0) {
            return [
                'regimen' => $regimen,
                'base_afecta' => $base,
                'base_minima' => $baseMinima,
                'diferencia_base_minima' => 0.00,
                'aplica_complemento' => false,
                'igss_laboral' => 0.00,
                'igss_patronal' => 0.00,
                'irtra' => 0.00,
                'intecap' => 0.00,
                'complemento_igss' => 0.00,
                'total_patronal' => 0.00,
                'total_igss_pagar' => 0.00,
            ];
        }

        $defaults = $regimen === 'SOLO_EMA'
            ? ['laboral' => 3.00, 'patronal' => 6.67, 'irtra' => 1.00, 'intecap' => 1.00, 'complemento' => 9.67]
            : ['laboral' => 4.83, 'patronal' => 10.67, 'irtra' => 1.00, 'intecap' => 1.00, 'complemento' => 15.50];

        $tasaLab = (float) ($tasas['tasa_laboral'] ?? $defaults['laboral']);
        $tasaPat = (float) ($tasas['tasa_patronal'] ?? $defaults['patronal']);
        $tasaIrtra = (float) ($tasas['tasa_irtra'] ?? $defaults['irtra']);
        $tasaIntecap = (float) ($tasas['tasa_intecap'] ?? $defaults['intecap']);
        $tasaComplemento = (float) ($tasas['tasa_complemento'] ?? $defaults['complemento']);

        $igssLaboral = $tieneIgss ? round($base * ($tasaLab / 100), 2) : 0.00;
        $igssPatronal = $tieneIgss ? round($base * ($tasaPat / 100), 2) : 0.00;
        $irtra = $tieneIrtra ? round($base * ($tasaIrtra / 100), 2) : 0.00;
        $intecap = $tieneIntecap ? round($base * ($tasaIntecap / 100), 2) : 0.00;

        $diferencia = 0.00;
        $complemento = 0.00;
        $aplicaComplemento = false;

        if ($tieneIgss && $baseMinima > 0.0 && $base < $baseMinima) {
            $diferencia = round($baseMinima - $base, 2);
            $complemento = round($diferencia * ($tasaComplemento / 100), 2);
            $aplicaComplemento = true;
        }

        $totalPatronal = round($igssPatronal + $irtra + $intecap + $complemento, 2);
        $totalIgssPagar = round($igssLaboral + $totalPatronal, 2);

        return [
            'regimen' => $regimen,
            'base_afecta' => $base,
            'base_minima' => $baseMinima,
            'diferencia_base_minima' => $diferencia,
            'aplica_complemento' => $aplicaComplemento,
            'igss_laboral' => $igssLaboral,
            'igss_patronal' => $igssPatronal,
            'irtra' => $irtra,
            'intecap' => $intecap,
            'complemento_igss' => $complemento,
            'total_patronal' => $totalPatronal,
            'total_igss_pagar' => $totalIgssPagar,
        ];
    }
}
