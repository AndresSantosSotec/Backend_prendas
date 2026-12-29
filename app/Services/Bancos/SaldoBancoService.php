<?php

namespace App\Services\Bancos;

use App\Models\Contabilidad\CtbSaldoBanco;
use App\Support\Bancos\TiposPolizaBancaria;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Algoritmo compartido de Saldo Inicial bancario con 5 niveles de fallback
 * (paridad exacta con Microsystem Plus).
 *
 * Reutilizado por Conciliación Bancaria, Libro Bancos y Resumen de Saldos.
 */
class SaldoBancoService
{
    /**
     * Calcula el saldo inicial contable al inicio del rango [$fechaInicio, $fechaFin].
     *
     * Niveles de fallback en orden estricto:
     * 1. ctb_saldos_bancos del mes actual (si day > 1, suma movimientos netos del mes < fecha_inicio sin PA).
     * 2. Partida de apertura (PA) dentro del rango [fecha_inicio, fecha_fin].
     * 3. ctb_saldos_bancos de un mes anterior del mismo año + movimientos netos desde ese mes hasta < fecha_inicio (sin PA).
     * 4. Partida de apertura (PA) anterior del mismo año [YYYY-01-01, fecha_inicio) + movimientos netos desde esa fecha (sin PA).
     * 5. Fallback general del año: movimientos netos desde YYYY-01-01 hasta < fecha_inicio (incluyendo PA si existe).
     *
     * @return array{saldo_inicial: float, nivel_usado: int, detalle: string}
     */
    public function calcularSaldoInicial(
        int $cuentaContableId,
        int $cuentaBancoId,
        string $fechaInicio,
        string $fechaFin
    ): array {
        $inicio = Carbon::parse($fechaInicio);
        $fechaIniStr = $inicio->toDateString();
        $fechaFinStr = Carbon::parse($fechaFin)->toDateString();

        $anio = $inicio->year;
        $mes = $inicio->month;
        $dia = $inicio->day;
        $inicioAnio = sprintf('%04d-01-01', $anio);
        $inicioMes = sprintf('%04d-%02d-01', $anio, $mes);
        $idApertura = TiposPolizaBancaria::idApertura();

        // Nivel 1: ctb_saldos_bancos del mes actual
        $saldoMesActual = CtbSaldoBanco::where('cuenta_bancaria_id', $cuentaBancoId)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->first();

        if ($saldoMesActual) {
            $base = (float) $saldoMesActual->saldo_inicial;
            $delta = 0.0;
            if ($dia > 1) {
                $delta = $this->sumarMovimientosNetos($cuentaContableId, $inicioMes, $fechaIniStr, true);
            }

            return [
                'saldo_inicial' => round($base + $delta, 2),
                'nivel_usado' => 1,
                'detalle' => $dia > 1
                    ? sprintf('Saldo inicial mensual (%02d/%04d) + movimientos netos previos al %s', $mes, $anio, $fechaIniStr)
                    : sprintf('Saldo inicial mensual registrado (%02d/%04d)', $mes, $anio),
            ];
        }

        // Nivel 2: Partida de apertura (PA) dentro del rango [fecha_inicio, fecha_fin]
        if ($idApertura) {
            $rowPaRango = DB::table('ctb_movimientos')
                ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
                ->where('ctb_movimientos.cuenta_contable_id', $cuentaContableId)
                ->where('ctb_diario.tipo_poliza_id', $idApertura)
                ->whereNull('ctb_diario.deleted_at')
                ->where('ctb_diario.estado', '!=', 'anulado')
                ->whereDate('ctb_diario.fecha_documento', '>=', $fechaIniStr)
                ->whereDate('ctb_diario.fecha_documento', '<=', $fechaFinStr)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(ctb_movimientos.debe), 0) as d, COALESCE(SUM(ctb_movimientos.haber), 0) as h')
                ->first();

            if ($rowPaRango && (int) $rowPaRango->cnt > 0) {
                return [
                    'saldo_inicial' => round((float) $rowPaRango->d - (float) $rowPaRango->h, 2),
                    'nivel_usado' => 2,
                    'detalle' => sprintf('Partida de apertura (PA) en el rango [%s, %s]', $fechaIniStr, $fechaFinStr),
                ];
            }
        }

        // Nivel 3: ctb_saldos_bancos de un mes anterior del mismo año + movimientos netos hasta < fecha_inicio
        $saldoMesAnterior = CtbSaldoBanco::where('cuenta_bancaria_id', $cuentaBancoId)
            ->where('anio', $anio)
            ->where('mes', '<', $mes)
            ->orderByDesc('mes')
            ->first();

        if ($saldoMesAnterior) {
            $desdeAnterior = sprintf('%04d-%02d-01', $anio, (int) $saldoMesAnterior->mes);
            $delta = $this->sumarMovimientosNetos($cuentaContableId, $desdeAnterior, $fechaIniStr, true);

            return [
                'saldo_inicial' => round((float) $saldoMesAnterior->saldo_inicial + $delta, 2),
                'nivel_usado' => 3,
                'detalle' => sprintf(
                    'Saldo inicial mensual anterior (%02d/%04d) + movimientos netos hasta antes del %s',
                    (int) $saldoMesAnterior->mes,
                    $anio,
                    $fechaIniStr
                ),
            ];
        }

        // Nivel 4: Partida de apertura (PA) anterior del mismo año [YYYY-01-01, fecha_inicio)
        if ($idApertura) {
            $fechaPaRaw = DB::table('ctb_movimientos')
                ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
                ->where('ctb_movimientos.cuenta_contable_id', $cuentaContableId)
                ->where('ctb_diario.tipo_poliza_id', $idApertura)
                ->whereNull('ctb_diario.deleted_at')
                ->where('ctb_diario.estado', '!=', 'anulado')
                ->whereDate('ctb_diario.fecha_documento', '>=', $inicioAnio)
                ->whereDate('ctb_diario.fecha_documento', '<', $fechaIniStr)
                ->max('ctb_diario.fecha_documento');

            if ($fechaPaRaw) {
                $fechaPa = Carbon::parse($fechaPaRaw)->toDateString();

                $rowPa = DB::table('ctb_movimientos')
                    ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
                    ->where('ctb_movimientos.cuenta_contable_id', $cuentaContableId)
                    ->where('ctb_diario.tipo_poliza_id', $idApertura)
                    ->whereNull('ctb_diario.deleted_at')
                    ->where('ctb_diario.estado', '!=', 'anulado')
                    ->whereDate('ctb_diario.fecha_documento', '=', $fechaPa)
                    ->selectRaw('COALESCE(SUM(ctb_movimientos.debe), 0) as d, COALESCE(SUM(ctb_movimientos.haber), 0) as h')
                    ->first();

                $montoPa = (float) ($rowPa->d ?? 0) - (float) ($rowPa->h ?? 0);
                $delta = $this->sumarMovimientosNetos($cuentaContableId, $fechaPa, $fechaIniStr, true);

                return [
                    'saldo_inicial' => round($montoPa + $delta, 2),
                    'nivel_usado' => 4,
                    'detalle' => sprintf('Partida de apertura (PA) del %s + movimientos netos hasta antes del %s', $fechaPa, $fechaIniStr),
                ];
            }
        }

        // Nivel 5: Fallback general del año [YYYY-01-01, fecha_inicio)
        $saldoAcumulado = $this->sumarMovimientosNetos($cuentaContableId, $inicioAnio, $fechaIniStr, false);

        return [
            'saldo_inicial' => $saldoAcumulado,
            'nivel_usado' => 5,
            'detalle' => sprintf('Acumulado de movimientos del ejercicio desde %s hasta antes del %s', $inicioAnio, $fechaIniStr),
        ];
    }

    private function sumarMovimientosNetos(
        int $cuentaContableId,
        string $desdeInclusive,
        string $hastaExclusiva,
        bool $excluirApertura = true
    ): float {
        $query = DB::table('ctb_movimientos')
            ->join('ctb_diario', 'ctb_diario.id', '=', 'ctb_movimientos.diario_id')
            ->where('ctb_movimientos.cuenta_contable_id', $cuentaContableId)
            ->whereNull('ctb_diario.deleted_at')
            ->where('ctb_diario.estado', '!=', 'anulado')
            ->whereDate('ctb_diario.fecha_documento', '>=', $desdeInclusive)
            ->whereDate('ctb_diario.fecha_documento', '<', $hastaExclusiva);

        if ($excluirApertura) {
            $idApertura = TiposPolizaBancaria::idApertura();
            if ($idApertura) {
                $query->where('ctb_diario.tipo_poliza_id', '!=', $idApertura);
            }
        }

        $row = $query
            ->selectRaw('COALESCE(SUM(ctb_movimientos.debe), 0) as d, COALESCE(SUM(ctb_movimientos.haber), 0) as h')
            ->first();

        return round((float) ($row->d ?? 0) - (float) ($row->h ?? 0), 2);
    }
}
