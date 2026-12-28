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
}
