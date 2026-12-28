<?php

namespace App\Services\Reportes;

use Carbon\Carbon;

class CalculoPrendarioReporteService
{
    public const SEMAFORO_VIGENTE = 'VIGENTE';
    public const SEMAFORO_EN_GRACIA = 'EN_GRACIA';
    public const SEMAFORO_LISTO_PARA_REMATE = 'LISTO_PARA_REMATE';

    /**
     * LTV (%) = (SaldoCapital / ValorAvaluo) * 100
     */
    public function calcularLTV(float $saldoCapital, float $valorAvaluo): float
    {
        if ($valorAvaluo <= 0) {
            return 0.00;
        }

        return round(($saldoCapital / $valorAvaluo) * 100, 2);
    }

    /**
     * Cobertura (%) = (ValorAvaluo / SaldoCapital) * 100
     */
    public function calcularCobertura(float $saldoCapital, float $valorAvaluo): float
    {
        if ($saldoCapital <= 0) {
            return 0.00;
        }

        return round(($valorAvaluo / $saldoCapital) * 100, 2);
    }

    /**
     * FechaLimiteRescate = FechaVencimiento + DiasGracia
     */
    public function calcularFechaLimiteRescate(Carbon|string $fechaVencimiento, int $diasGracia = 0): Carbon
    {
        $venc = $fechaVencimiento instanceof Carbon
            ? $fechaVencimiento->copy()->startOfDay()
            : Carbon::parse($fechaVencimiento)->startOfDay();

        return $venc->addDays(max(0, $diasGracia));
    }

    /**
     * Clasificación del semáforo prendario:
     * - VIGENTE: hoy <= FechaVencimiento
     * - EN_GRACIA: FechaVencimiento < hoy <= FechaLimiteRescate
     * - LISTO_PARA_REMATE: hoy > FechaLimiteRescate
     */
    public function clasificarSemaforo(
        Carbon|string $fechaVencimiento,
        int $diasGracia = 0,
        ?Carbon $hoy = null
    ): string {
        $fechaCorte = ($hoy ? $hoy->copy() : Carbon::now())->startOfDay();
        $venc = $fechaVencimiento instanceof Carbon
            ? $fechaVencimiento->copy()->startOfDay()
            : Carbon::parse($fechaVencimiento)->startOfDay();

        if ($fechaCorte->lte($venc)) {
            return self::SEMAFORO_VIGENTE;
        }

        $limiteRescate = $this->calcularFechaLimiteRescate($venc, $diasGracia);
        if ($fechaCorte->lte($limiteRescate)) {
            return self::SEMAFORO_EN_GRACIA;
        }

        return self::SEMAFORO_LISTO_PARA_REMATE;
    }

    /**
     * Liquidación exacta de Adjudicación / Remate y Venta de Prenda:
     * SaldoTotalAdeudado = SaldoCapital + Interes + Mora + Almacenaje + Seguro + GastosRemate
     * ResultadoRemate = PrecioVenta - SaldoTotalAdeudado
     */
    public function calcularLiquidacionRemate(
        float $precioVenta,
        float $saldoCapital,
        float $interesDevengado,
        float $mora,
        float $almacenaje = 0.0,
        float $seguro = 0.0,
        float $gastosRemate = 0.0,
        bool $demasiaParaCliente = false
    ): array {
        $saldoTotalAdeudado = round(
            $saldoCapital + $interesDevengado + $mora + $almacenaje + $seguro + $gastosRemate,
            2
        );
        $resultado = round($precioVenta - $saldoTotalAdeudado, 2);

        $utilidadEmpresa = 0.0;
        $perdida = 0.0;
        $demasiaCliente = 0.0;

        if ($resultado > 0) {
            if ($demasiaParaCliente) {
                $demasiaCliente = $resultado;
            } else {
                $utilidadEmpresa = $resultado;
            }
        } elseif ($resultado < 0) {
            $perdida = abs($resultado);
        }

        $clasificacion = match (true) {
            $resultado > 0 && $demasiaParaCliente => 'DEMASIA_CLIENTE',
            $resultado > 0 => 'UTILIDAD',
            $resultado < 0 => 'PERDIDA',
            default => 'EQUILIBRIO',
        };

        return [
            'saldo_total_adeudado' => $saldoTotalAdeudado,
            'precio_venta' => round($precioVenta, 2),
            'resultado_remate' => $resultado,
            'utilidad' => round($utilidadEmpresa, 2),
            'perdida' => round($perdida, 2),
            'demasia_cliente' => round($demasiaCliente, 2),
            'clasificacion' => $clasificacion,
        ];
    }

    /**
     * Saldo corrido de Libro Bancos:
     * SaldoActual = SaldoAnterior + Depositos_NC - Cheques_ND
     *
     * @param float $saldoInicial
     * @param array<int, array{deposito?: float|int, retiro?: float|int}> $movimientos
     * @return array<int, array<string, mixed>>
     */
    public function calcularSaldoCorridoBancos(float $saldoInicial, array $movimientos): array
    {
        $saldo = round($saldoInicial, 2);
        $resultado = [];

        foreach ($movimientos as $mov) {
            $deposito = round((float) ($mov['deposito'] ?? 0), 2);
            $retiro = round((float) ($mov['retiro'] ?? 0), 2);
            $saldo = round($saldo + $deposito - $retiro, 2);

            $mov['deposito'] = $deposito;
            $mov['retiro'] = $retiro;
            $mov['saldo_corrido'] = $saldo;
            $resultado[] = $mov;
        }

        return $resultado;
    }

    /**
     * Saldo corrido de Kardex de Crédito:
     * SaldoCapitalActual = SaldoCapitalAnterior + Desembolso - AbonoCapital
     *
     * @param float $saldoInicial
     * @param array<int, array{desembolso?: float|int, abono_capital?: float|int}> $movimientos
     * @return array<int, array<string, mixed>>
     */
    public function calcularSaldoCorridoKardex(float $saldoInicial, array $movimientos): array
    {
        $saldo = round($saldoInicial, 2);
        $resultado = [];

        foreach ($movimientos as $mov) {
            $desembolso = round((float) ($mov['desembolso'] ?? 0), 2);
            $abonoCapital = round((float) ($mov['abono_capital'] ?? 0), 2);
            $saldo = round(max(0, $saldo + $desembolso - $abonoCapital), 2);

            $mov['desembolso'] = $desembolso;
            $mov['abono_capital'] = $abonoCapital;
            $mov['saldo_capital'] = $saldo;
            $resultado[] = $mov;
        }

        return $resultado;
    }

    /**
     * Verifica y agrupa ingresos diarios por modalidad y forma de pago,
     * excluyendo recibos anulados/reversados.
     *
     * @param array<int, array<string, mixed>> $recibos
     */
    public function desglosarIngresosDiarios(array $recibos): array
    {
        $porFormaPago = [];
        $porModalidad = [];
        $totales = [
            'cantidad' => 0,
            'capital' => 0.0,
            'interes' => 0.0,
            'mora' => 0.0,
            'almacenaje' => 0.0,
            'seguro' => 0.0,
            'otros' => 0.0,
            'total' => 0.0,
        ];

        foreach ($recibos as $r) {
            $estado = strtolower((string) ($r['estado'] ?? 'activo'));
            if (in_array($estado, ['anulado', 'reversado', 'cancelado'], true)) {
                continue;
            }

            $capital = round((float) ($r['capital'] ?? 0), 2);
            $interes = round((float) ($r['interes'] ?? 0), 2);
            $mora = round((float) ($r['mora'] ?? 0), 2);
            $almacenaje = round((float) ($r['almacenaje'] ?? 0), 2);
            $seguro = round((float) ($r['seguro'] ?? 0), 2);
            $otros = round((float) ($r['otros'] ?? 0), 2);
            $total = round($capital + $interes + $mora + $almacenaje + $seguro + $otros, 2);

            $totales['cantidad']++;
            $totales['capital'] = round($totales['capital'] + $capital, 2);
            $totales['interes'] = round($totales['interes'] + $interes, 2);
            $totales['mora'] = round($totales['mora'] + $mora, 2);
            $totales['almacenaje'] = round($totales['almacenaje'] + $almacenaje, 2);
            $totales['seguro'] = round($totales['seguro'] + $seguro, 2);
            $totales['otros'] = round($totales['otros'] + $otros, 2);
            $totales['total'] = round($totales['total'] + $total, 2);

            $fp = strtolower((string) ($r['forma_pago'] ?? 'efectivo'));
            if (!isset($porFormaPago[$fp])) {
                $porFormaPago[$fp] = ['cantidad' => 0, 'total' => 0.0];
            }
            $porFormaPago[$fp]['cantidad']++;
            $porFormaPago[$fp]['total'] = round($porFormaPago[$fp]['total'] + $total, 2);

            $mod = (string) ($r['modalidad'] ?? 'Abono');
            if (!isset($porModalidad[$mod])) {
                $porModalidad[$mod] = ['cantidad' => 0, 'total' => 0.0];
            }
            $porModalidad[$mod]['cantidad']++;
            $porModalidad[$mod]['total'] = round($porModalidad[$mod]['total'] + $total, 2);
        }

        return [
            'totales' => $totales,
            'por_forma_pago' => $porFormaPago,
            'por_modalidad' => $porModalidad,
        ];
    }
}
