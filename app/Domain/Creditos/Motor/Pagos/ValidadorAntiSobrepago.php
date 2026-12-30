<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Pagos;

use App\Domain\Creditos\Motor\ValueObjects\Decimal;

/**
 * Caso #17 — Validaciones anti-sobrepago por concepto + payload de auditoría
 * para condonación de mora (`mora_condonacion_logs`).
 */
final class ValidadorAntiSobrepago
{
    /**
     * @return array{
     *     valido: bool,
     *     errores: string[],
     *     requiere_log_condonacion: bool,
     *     condonacion_payload: ?array{mora_original: string, mora_cobrada: string, monto_condonado: string}
     * }
     */
    public function validar(
        Decimal $capitalPago,
        Decimal $interesPago,
        Decimal $moraPago,
        Decimal $otrosPago,
        Decimal $saldoCapital,
        Decimal $interesExigible,
        Decimal $moraExigible,
        Decimal $otrosExigibles,
        bool $modoEstricto = true,
        bool $autorizaCondonacionMora = false,
    ): array {
        $errores = [];
        $requiereLog = false;
        $payload = null;

        if ($capitalPago->isNegative() || $interesPago->isNegative() || $moraPago->isNegative() || $otrosPago->isNegative()) {
            $errores[] = 'Ningún componente del pago puede ser negativo.';
        }

        $totalPago = $capitalPago->add($interesPago)->add($moraPago)->add($otrosPago)->round(2);
        if (!$totalPago->isPositive()) {
            $errores[] = 'El monto total del pago debe ser mayor a 0.00.';
        }

        if ($capitalPago->gt($saldoCapital->max(Decimal::zero())->round(2))) {
            $errores[] = sprintf(
                'Sobrepago de capital no permitido: se intenta abonar %s sobre saldo %s.',
                $capitalPago->toString(2),
                $saldoCapital->max(Decimal::zero())->toString(2),
            );
        }

        if ($modoEstricto) {
            $intMax = $interesExigible->max(Decimal::zero())->round(2);
            if ($interesPago->gt($intMax)) {
                $errores[] = sprintf(
                    'Sobrepago de interés no permitido en modo estricto: pago %s > exigible %s.',
                    $interesPago->toString(2),
                    $intMax->toString(2),
                );
            }

            $otrosMax = $otrosExigibles->max(Decimal::zero())->round(2);
            if ($otrosPago->gt($otrosMax)) {
                $errores[] = sprintf(
                    'Sobrepago de otros cargos no permitido en modo estricto: pago %s > exigible %s.',
                    $otrosPago->toString(2),
                    $otrosMax->toString(2),
                );
            }
        }

        $moraMax = $moraExigible->max(Decimal::zero())->round(2);
        if ($moraMax->isPositive() && $moraPago->round(2)->lt($moraMax)) {
            if (!$autorizaCondonacionMora) {
                $errores[] = sprintf(
                    'La condonación parcial o total de mora (cobrado %s de %s) requiere autorización expresa.',
                    $moraPago->toString(2),
                    $moraMax->toString(2),
                );
            } else {
                $requiereLog = true;
                $payload = [
                    'mora_original' => $moraMax->toString(2),
                    'mora_cobrada' => $moraPago->toString(2),
                    'monto_condonado' => $moraMax->sub($moraPago)->round(2)->toString(2),
                ];
            }
        }

        return [
            'valido' => empty($errores),
            'errores' => $errores,
            'requiere_log_condonacion' => $requiereLog,
            'condonacion_payload' => $payload,
        ];
    }
}
