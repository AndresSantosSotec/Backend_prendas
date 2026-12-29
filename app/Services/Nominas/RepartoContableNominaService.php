<?php

namespace App\Services\Nominas;

/**
 * Servicio puro de dominio (sin Eloquent ni DB) para distribuir montos de gasto
 * por actividades de costo (4 decimales) y agrupar líneas contables por cuenta y lado.
 */
class RepartoContableNominaService
{
    public function distribuir(
        float $monto,
        array $lineasReparto,
        ?int $cuentaFallbackId = null,
        string $concepto = ''
    ): array {
        $montoOrigen = round(max(0.0, $monto), 2);

        if ($montoOrigen <= 0.0) {
            return [
                'concepto' => $concepto,
                'monto_origen' => 0.00,
                'monto_asignado' => 0.00,
                'monto_sin_asignar' => 0.00,
                'diferencia_centavos' => 0.00,
                'suma_porcentaje' => 0.0,
                'cerrado_al_cien' => false,
                'lineas' => [],
            ];
        }

        if (empty($lineasReparto)) {
            if ($cuentaFallbackId !== null && $cuentaFallbackId > 0) {
                return [
                    'concepto' => $concepto,
                    'monto_origen' => $montoOrigen,
                    'monto_asignado' => $montoOrigen,
                    'monto_sin_asignar' => 0.00,
                    'diferencia_centavos' => 0.00,
                    'suma_porcentaje' => 100.0,
                    'cerrado_al_cien' => true,
                    'lineas' => [[
                        'actividad_costo_id' => null,
                        'cuenta_contable_id' => $cuentaFallbackId,
                        'porcentaje' => 100.0,
                        'monto' => $montoOrigen,
                    ]],
                ];
            }

            return [
                'concepto' => $concepto,
                'monto_origen' => $montoOrigen,
                'monto_asignado' => 0.00,
                'monto_sin_asignar' => $montoOrigen,
                'diferencia_centavos' => 0.00,
                'suma_porcentaje' => 0.0,
                'cerrado_al_cien' => false,
                'lineas' => [],
            ];
        }

        $sumaPorcentaje = 0.0;
        $sumAsignado = 0.0;
        $lineas = [];
        $idxMayor = 0;
        $pctMayor = -1.0;

        foreach (array_values($lineasReparto) as $idx => $item) {
            $pct = round((float) ($item['porcentaje'] ?? 0), 4);
            $montoLinea = round($montoOrigen * ($pct / 100), 2);
            $sumaPorcentaje = round($sumaPorcentaje + $pct, 4);
            $sumAsignado = round($sumAsignado + $montoLinea, 2);

            if ($pct >= $pctMayor) {
                $pctMayor = $pct;
                $idxMayor = $idx;
            }

            $lineas[] = [
                'actividad_costo_id' => isset($item['actividad_costo_id']) ? (int) $item['actividad_costo_id'] : null,
                'cuenta_contable_id' => (int) ($item['cuenta_contable_id'] ?? 0),
                'porcentaje' => $pct,
                'monto' => $montoLinea,
            ];
        }

        $esCien = abs($sumaPorcentaje - 100.0) <= 0.0001;
        $diff = round($montoOrigen - $sumAsignado, 2);
        $diferenciaCentavos = 0.00;
        $montoSinAsignar = 0.00;

        // Cierre de centavos ESTRICTAMENTE solo cuando la suma de porcentajes es 100.0000%
        if ($esCien && abs($diff) > 0.0 && isset($lineas[$idxMayor])) {
            $lineas[$idxMayor]['monto'] = round($lineas[$idxMayor]['monto'] + $diff, 2);
            $diferenciaCentavos = $diff;
            $sumAsignado = $montoOrigen;
        } elseif (!$esCien) {
            $montoSinAsignar = round(max(0.0, $montoOrigen - $sumAsignado), 2);
        }

        return [
            'concepto' => $concepto,
            'monto_origen' => $montoOrigen,
            'monto_asignado' => round($sumAsignado, 2),
            'monto_sin_asignar' => $montoSinAsignar,
            'diferencia_centavos' => $diferenciaCentavos,
            'suma_porcentaje' => $sumaPorcentaje,
            'cerrado_al_cien' => $esCien,
            'lineas' => $lineas,
        ];
    }

    /**
     * Agrupa líneas contables manteniendo estrictamente separados DEBE y HABER
     * para la misma cuenta contable.
     */
    public function agruparPorCuentaYLado(array $lineasContables): array
    {
        $grupos = [];

        foreach ($lineasContables as $l) {
            $cuentaId = (int) ($l['cuenta_contable_id'] ?? 0);
            $debe = round(max(0.0, (float) ($l['debe'] ?? 0)), 2);
            $haber = round(max(0.0, (float) ($l['haber'] ?? 0)), 2);
            $detalle = trim((string) ($l['detalle'] ?? ''));

            if ($cuentaId <= 0 || ($debe <= 0.0 && $haber <= 0.0)) {
                continue;
            }

            if ($debe > 0.0) {
                $key = "{$cuentaId}:DEBE";
                if (!isset($grupos[$key])) {
                    $grupos[$key] = [
                        'cuenta_contable_id' => $cuentaId,
                        'lado' => 'DEBE',
                        'debe' => 0.00,
                        'haber' => 0.00,
                        'detalles' => [],
                    ];
                }
                $grupos[$key]['debe'] = round($grupos[$key]['debe'] + $debe, 2);
                if ($detalle !== '' && !in_array($detalle, $grupos[$key]['detalles'], true)) {
                    $grupos[$key]['detalles'][] = $detalle;
                }
            }

            if ($haber > 0.0) {
                $key = "{$cuentaId}:HABER";
                if (!isset($grupos[$key])) {
                    $grupos[$key] = [
                        'cuenta_contable_id' => $cuentaId,
                        'lado' => 'HABER',
                        'debe' => 0.00,
                        'haber' => 0.00,
                        'detalles' => [],
                    ];
                }
                $grupos[$key]['haber'] = round($grupos[$key]['haber'] + $haber, 2);
                if ($detalle !== '' && !in_array($detalle, $grupos[$key]['detalles'], true)) {
                    $grupos[$key]['detalles'][] = $detalle;
                }
            }
        }

        $resultado = [];
        $totalDebe = 0.00;
        $totalHaber = 0.00;

        foreach ($grupos as $g) {
            $textoDetalle = implode(' | ', $g['detalles']);
            if (mb_strlen($textoDetalle) > 255) {
                $textoDetalle = mb_substr($textoDetalle, 0, 252) . '...';
            }

            $totalDebe = round($totalDebe + $g['debe'], 2);
            $totalHaber = round($totalHaber + $g['haber'], 2);

            $resultado[] = [
                'cuenta_contable_id' => $g['cuenta_contable_id'],
                'debe' => $g['debe'],
                'haber' => $g['haber'],
                'detalle' => $textoDetalle,
            ];
        }

        return [
            'lineas' => $resultado,
            'total_debe' => $totalDebe,
            'total_haber' => $totalHaber,
            'cuadra' => abs($totalDebe - $totalHaber) <= 0.001,
        ];
    }
}
