<?php

namespace App\Services\ActivosFijos;

use Carbon\Carbon;

class DepreciacionService
{
    /**
     * Calcula la depreciación de un período exacto usando línea recta (Decreto 10-2012 Art. 27),
     * divisor dinámico 365 / 366 (años bisiestos), pro-rata y tope estricto contra valor residual.
     */
    public function calcularPeriodo(
        float $costoAdquisicion,
        float $valorResidual,
        float $porcentajeAnual,
        float $depreciacionAcumuladaPrevia,
        Carbon|string $fechaAdquisicion,
        int $anio,
        int $mes
    ): array {
        $baseDepreciable = round(max(0.0, $costoAdquisicion - $valorResidual), 2);
        $diasAnio = Carbon::create($anio, 1, 1)->isLeapYear() ? 366 : 365;

        // Terrenos u otros activos con tasa 0% no se deprecian
        if ($porcentajeAnual <= 0 || $baseDepreciable <= 0) {
            return [
                'base_depreciable' => $baseDepreciable,
                'dias_periodo' => 0,
                'dias_anio' => $diasAnio,
                'monto_depreciacion' => 0.00,
                'depreciacion_acumulada' => round($depreciacionAcumuladaPrevia, 2),
                'valor_en_libros' => round($costoAdquisicion - $depreciacionAcumuladaPrevia, 2),
            ];
        }

        $inicioMes = Carbon::create($anio, $mes, 1)->startOfDay();
        $finMes = $inicioMes->copy()->endOfMonth()->startOfDay();
        $fAdq = $fechaAdquisicion instanceof Carbon
            ? $fechaAdquisicion->copy()->startOfDay()
            : Carbon::parse($fechaAdquisicion)->startOfDay();

        if ($fAdq->gt($finMes)) {
            return [
                'base_depreciable' => $baseDepreciable,
                'dias_periodo' => 0,
                'dias_anio' => $diasAnio,
                'monto_depreciacion' => 0.00,
                'depreciacion_acumulada' => round($depreciacionAcumuladaPrevia, 2),
                'valor_en_libros' => round($costoAdquisicion - $depreciacionAcumuladaPrevia, 2),
            ];
        }

        // Pro-rata primer mes: días efectivos inclusive desde fecha de adquisición hasta fin de mes
        $fechaInicioEfectiva = $fAdq->gt($inicioMes) ? $fAdq : $inicioMes;
        $diasPeriodo = (int) $fechaInicioEfectiva->diffInDays($finMes) + 1;

        $depreciacionAnual = $baseDepreciable * ($porcentajeAnual / 100);
        $depreciacionTeorica = round(($depreciacionAnual / $diasAnio) * $diasPeriodo, 2);

        // Tope estricto: Dep. Acumulada <= Base Depreciable
        $pendienteDepreciar = round(max(0.0, $baseDepreciable - $depreciacionAcumuladaPrevia), 2);
        $montoDepreciacion = round(min($depreciacionTeorica, $pendienteDepreciar), 2);
        $nuevaAcumulada = round($depreciacionAcumuladaPrevia + $montoDepreciacion, 2);
        $valorLibros = round($costoAdquisicion - $nuevaAcumulada, 2);

        return [
            'base_depreciable' => $baseDepreciable,
            'dias_periodo' => $diasPeriodo,
            'dias_anio' => $diasAnio,
            'monto_depreciacion' => $montoDepreciacion,
            'depreciacion_acumulada' => $nuevaAcumulada,
            'valor_en_libros' => $valorLibros,
        ];
    }

    /**
     * Calcula utilidad o pérdida al dar de baja/vender un activo fijo.
     */
    public function calcularResultadoBaja(
        float $costoAdquisicion,
        float $depreciacionAcumulada,
        float $valorVenta = 0.0
    ): array {
        $valorLibros = round(max(0.0, $costoAdquisicion - $depreciacionAcumulada), 2);
        $resultado = round($valorVenta - $valorLibros, 2);

        return [
            'valor_en_libros' => $valorLibros,
            'valor_venta' => round($valorVenta, 2),
            'resultado' => $resultado,
            'tipo_resultado' => $resultado > 0 ? 'UTILIDAD' : ($resultado < 0 ? 'PERDIDA' : 'NEUTRO'),
        ];
    }

    /**
     * Retorna los meses incluidos en un bloque de depreciación.
     *
     * @return array<int, int>
     */
    public function mesesDelBloque(int $mes, string $bloque = 'mensual'): array
    {
        return match (strtolower($bloque)) {
            'trimestral' => range(((int) floor(($mes - 1) / 3) * 3) + 1, ((int) floor(($mes - 1) / 3) * 3) + 3),
            'semestral' => $mes <= 6 ? range(1, 6) : range(7, 12),
            'anual' => range(1, 12),
            default => [$mes],
        };
    }

    /**
     * Proyección anual de depreciación hasta 50 años (respetando bisiestos 365/366, pro-rata y tope residual).
     *
     * @return array<int, array<string, mixed>>
     */
    public function proyectar50Anios(
        float $costoAdquisicion,
        float $valorResidual,
        float $porcentajeAnual,
        float $depreciacionAcumuladaInicial,
        Carbon|string $fechaAdquisicion,
        int $anioInicio
    ): array {
        $baseDepreciable = round(max(0.0, $costoAdquisicion - $valorResidual), 2);
        $acumulada = round($depreciacionAcumuladaInicial, 2);
        $proyeccion = [];

        for ($i = 0; $i < 50; $i++) {
            $anio = $anioInicio + $i;
            $depAnual = 0.0;
            $diasAnio = Carbon::create($anio, 1, 1)->isLeapYear() ? 366 : 365;
            $diasEfectivos = 0;

            for ($m = 1; $m <= 12; $m++) {
                $calc = $this->calcularPeriodo(
                    $costoAdquisicion,
                    $valorResidual,
                    $porcentajeAnual,
                    $acumulada,
                    $fechaAdquisicion,
                    $anio,
                    $m
                );
                $depAnual = round($depAnual + $calc['monto_depreciacion'], 2);
                $diasEfectivos += $calc['dias_periodo'];
                $acumulada = $calc['depreciacion_acumulada'];
            }

            $valorLibros = round($costoAdquisicion - $acumulada, 2);
            $proyeccion[] = [
                'anio' => $anio,
                'dias_anio' => $diasAnio,
                'dias_efectivos' => $diasEfectivos,
                'depreciacion_anual' => $depAnual,
                'depreciacion_acumulada' => $acumulada,
                'valor_en_libros' => $valorLibros,
                'completado' => $baseDepreciable <= 0 || $acumulada >= $baseDepreciable,
            ];

            if ($baseDepreciable > 0 && $acumulada >= $baseDepreciable) {
                break;
            }
            if ($porcentajeAnual <= 0) {
                break;
            }
        }

        return $proyeccion;
    }
}
