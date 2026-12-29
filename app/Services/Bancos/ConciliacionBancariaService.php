<?php

namespace App\Services\Bancos;

class ConciliacionBancariaService
{
    /**
     * Fórmula exacta de Conciliación Bancaria:
     * SaldoConciliadoBanco = SaldoBanco + DepositosEnTransito - ChequesEnCirculacion + Ajustes
     * Diferencia = SaldoLibros - SaldoConciliadoBanco
     */
    public function calcularCuadre(
        float $saldoLibros,
        float $saldoBanco,
        float $depositosEnTransito,
        float $chequesEnCirculacion,
        float $ajustes = 0.0
    ): array {
        $saldoBancoAjustado = round(
            $saldoBanco + $depositosEnTransito - $chequesEnCirculacion + $ajustes,
            2
        );
        $diferencia = round($saldoLibros - $saldoBancoAjustado, 2);

        return [
            'saldo_libros' => round($saldoLibros, 2),
            'saldo_banco' => round($saldoBanco, 2),
            'depositos_transito' => round($depositosEnTransito, 2),
            'cheques_circulacion' => round($chequesEnCirculacion, 2),
            'ajustes' => round($ajustes, 2),
            'saldo_banco_ajustado' => $saldoBancoAjustado,
            'diferencia' => $diferencia,
            'cuadra' => abs($diferencia) < 0.009,
        ];
    }

    /**
     * Clasifica un movimiento bancario en una de las 7 categorías exactas de conciliación:
     * cheque, deposito, nota_credito, transferencia_ingreso, nota_debito, transferencia_egreso, cheque_anterior.
     */
    public function clasificarMovimiento(
        string $tipoPolizaCodigo,
        ?string $codAux,
        float $debe,
        float $haber,
        string $fechaDoc,
        string $fechaInicio
    ): string {
        if ($fechaDoc < $fechaInicio) {
            return 'cheque_anterior';
        }

        $codigo = strtoupper(trim($tipoPolizaCodigo));
        $aux = strtoupper(trim((string) $codAux));

        if ($debe > 0) {
            return match ($codigo) {
                'DP' => 'deposito',
                'NC' => 'nota_credito',
                default => 'transferencia_ingreso',
            };
        }

        if ($haber > 0) {
            if ($codigo === 'PC' || $aux === 'CHEQUES') {
                return 'cheque';
            }
            if ($codigo === 'ND') {
                return 'nota_debito';
            }
            return 'transferencia_egreso';
        }

        return 'transferencia_egreso';
    }

    /**
     * Calcula el resumen completo de Conciliación Bancaria por rango (Fase 4).
     *
     * totalIngresos = totalDepositos + totalNotasCredito + totalOtrosIngresos
     * totalEgresos = totalCheques + totalNotasDebito + totalOtrosEgresos
     * saldoLibrosFinal = saldoLibrosInicial + totalIngresos - totalEgresos
     * saldoConciliado = saldoBanco + totalDepositosTransito - totalChequesTransito + ajustes
     * diferencia = round(saldoConciliado - saldoLibrosFinal, 2)
     */
    public function calcularResumenConciliacion(
        float $saldoLibrosInicial,
        float $totalDepositos,
        float $totalNotasCredito,
        float $totalOtrosIngresos,
        float $totalCheques,
        float $totalNotasDebito,
        float $totalOtrosEgresos,
        float $saldoBanco,
        float $totalDepositosTransito,
        float $totalChequesTransito,
        float $ajustes = 0.0
    ): array {
        $totalIngresos = round($totalDepositos + $totalNotasCredito + $totalOtrosIngresos, 2);
        $totalEgresos = round($totalCheques + $totalNotasDebito + $totalOtrosEgresos, 2);
        $saldoLibrosFinal = round($saldoLibrosInicial + $totalIngresos - $totalEgresos, 2);
        $saldoConciliado = round($saldoBanco + $totalDepositosTransito - $totalChequesTransito + $ajustes, 2);
        $diferencia = round($saldoConciliado - $saldoLibrosFinal, 2);

        return [
            'saldo_libros_inicial' => round($saldoLibrosInicial, 2),
            'total_depositos' => round($totalDepositos, 2),
            'total_notas_credito' => round($totalNotasCredito, 2),
            'total_otros_ingresos' => round($totalOtrosIngresos, 2),
            'total_ingresos' => $totalIngresos,
            'total_cheques' => round($totalCheques, 2),
            'total_notas_debito' => round($totalNotasDebito, 2),
            'total_otros_egresos' => round($totalOtrosEgresos, 2),
            'total_egresos' => $totalEgresos,
            'saldo_libros_final' => $saldoLibrosFinal,
            'saldo_libros' => $saldoLibrosFinal,
            'saldo_banco' => round($saldoBanco, 2),
            'total_depositos_transito' => round($totalDepositosTransito, 2),
            'depositos_transito' => round($totalDepositosTransito, 2),
            'total_cheques_transito' => round($totalChequesTransito, 2),
            'cheques_circulacion' => round($totalChequesTransito, 2),
            'ajustes' => round($ajustes, 2),
            'saldo_conciliado' => $saldoConciliado,
            'saldo_banco_ajustado' => $saldoConciliado,
            'diferencia' => $diferencia,
            'cuadra' => abs($diferencia) < 0.009,
        ];
    }
}
