<?php

namespace App\Services\Reportes\Buro;

use Carbon\Carbon;

class BuroCalculoService
{
    public function capitalPagado(float $sumaCapital): float
    {
        return round(max(0, $sumaCapital), 2);
    }

    public function saldo(float $montoDesembolsado, float $capitalPagado): float
    {
        return round(max(0, $montoDesembolsado - $capitalPagado), 2);
    }

    public function cuotaMes(array $cuotas): float
    {
        if ($cuotas === []) {
            return 0.0;
        }

        usort($cuotas, function ($a, $b) {
            return strcmp((string) $b['fecha_vencimiento'], (string) $a['fecha_vencimiento']);
        });

        $ultima = $cuotas[0];

        return round(
            (float) ($ultima['capital'] ?? 0)
            + (float) ($ultima['interes'] ?? 0)
            + (float) ($ultima['otros'] ?? 0),
            2
        );
    }

    public function capitalVencidoAcumulado(array $cuotas, string $fechaFin): float
    {
        $total = 0.0;
        foreach ($cuotas as $cuota) {
            if ((string) $cuota['fecha_vencimiento'] <= $fechaFin) {
                $total += (float) ($cuota['capital'] ?? 0);
            }
        }

        return round($total, 2);
    }

    public function saldoVencido(float $saldo, float $capitalVencido, float $capitalPagado): float
    {
        if ($saldo <= 0) {
            return 0.0;
        }

        return round(max(0, $capitalVencido - $capitalPagado), 2);
    }

    /**
     * Primera cuota vencida cuyo capital acumulado supera el capital pagado.
     *
     * @param  array<int, array{fecha_vencimiento:string, capital:float}>  $cuotas
     */
    public function diasAtraso(array $cuotas, float $capitalPagado, string $fechaFin, bool $cancelado): int
    {
        if ($cancelado) {
            return 0;
        }

        $vencidas = array_values(array_filter(
            $cuotas,
            fn ($cuota) => (string) $cuota['fecha_vencimiento'] <= $fechaFin
        ));

        usort($vencidas, function ($a, $b) {
            return strcmp((string) $a['fecha_vencimiento'], (string) $b['fecha_vencimiento']);
        });

        $acumulado = 0.0;
        foreach ($vencidas as $cuota) {
            $acumulado += (float) ($cuota['capital'] ?? 0);
            if ($acumulado > $capitalPagado + 0.00001) {
                $dias = Carbon::parse($cuota['fecha_vencimiento'])->diffInDays(Carbon::parse($fechaFin), false);

                return max(0, (int) $dias);
            }
        }

        return 0;
    }

    public function esVigente(float $saldo, ?string $fechaDesembolso, string $fechaFin): bool
    {
        return $saldo > 0 && $fechaDesembolso !== null && $fechaDesembolso <= $fechaFin;
    }

    public function esCanceladoDelPeriodo(float $saldo, ?string $fechaOperacion, string $fechaInicio, string $fechaFin, bool $historico = false): bool
    {
        if ($saldo > 0 || $fechaOperacion === null) {
            return false;
        }

        if ($historico) {
            return $fechaOperacion <= $fechaFin;
        }

        return $fechaOperacion >= $fechaInicio && $fechaOperacion <= $fechaFin;
    }
}
