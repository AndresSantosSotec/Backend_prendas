<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\Calendario;

use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Calculador puro de fechas y conteo de días de mora (Casos #1, #2 y #3).
 * Determinístico: recibe siempre CarbonImmutable explícito; cero now()/today()/new \DateTime().
 */
final class CalculadorFechas
{
    private const MAX_AJUSTE_ITERACIONES = 31;

    /**
     * Caso #1 — Anclaje exacto de fin de mes (equivalente a addMonths2 de MS Plus).
     * Ejemplo desde 2026-01-31: +1 -> 2026-02-28, +2 -> 2026-03-31, +3 -> 2026-04-30, +4 -> 2026-05-31.
     */
    public function addMonthsAnclado(CarbonImmutable $fechaBase, int $mesesAgregar): CarbonImmutable
    {
        if ($mesesAgregar === 0) {
            return $fechaBase;
        }

        $diaOriginal = (int) $fechaBase->day;
        $primerDiaDestino = $fechaBase
            ->startOfMonth()
            ->addMonthsNoOverflow($mesesAgregar);
        $diasEnMesDestino = (int) $primerDiaDestino->daysInMonth;
        $diaFinal = min($diaOriginal, $diasEnMesDestino);

        return $primerDiaDestino->addDays($diaFinal - 1);
    }

    public function esDiaInhabil(CarbonImmutable $fecha, CalendarioConfig $calendario): bool
    {
        if ($calendario->esFeriado($fecha)) {
            return true;
        }

        return !$calendario->esLaboral((int) $fecha->dayOfWeekIso);
    }

    /**
     * Caso #2 — Ajuste de día inhábil/feriado con guarda anti-bucle.
     * - Si el día de semana tiene dia_ajuste configurado: adelanta si distancia <= 3 días, retrocede si > 3.
     * - Luego verifica no caer en otro día inhábil o feriado consecutivo.
     */
    public function ajustarDiaInhabil(CarbonImmutable $fechaTeorica, CalendarioConfig $calendario): CarbonImmutable
    {
        if ($calendario->estaVacio() || !$this->esDiaInhabil($fechaTeorica, $calendario)) {
            return $fechaTeorica;
        }

        $actual = $fechaTeorica;
        $diaSemana = (int) $fechaTeorica->dayOfWeekIso;
        $diaAjuste = $calendario->diaAjuste($diaSemana);

        if ($diaAjuste !== null) {
            $diffAdelante = ($diaAjuste - $diaSemana + 7) % 7;
            if ($diffAdelante > 0 && $diffAdelante <= 3) {
                $actual = $fechaTeorica->addDays($diffAdelante);
            } elseif ($diffAdelante > 3) {
                $diffAtras = 7 - $diffAdelante;
                $actual = $fechaTeorica->subDays($diffAtras);
            }
        }

        $intentos = 0;
        while ($this->esDiaInhabil($actual, $calendario) && $intentos < self::MAX_AJUSTE_ITERACIONES) {
            $actual = $actual->addDay();
            $intentos++;
        }

        return $actual;
    }

    /**
     * Genera la serie de fechas manteniendo separadas la fecha teórica pura y la ajustada
     * para impedir deriva acumulada entre cuotas consecutivas (Casos #1 y #2).
     *
     * @return array<int, array{teorica: CarbonImmutable, ajustada: CarbonImmutable}>
     */
    public function generarSerieFechas(
        CarbonImmutable $fechaPrimerPago,
        string $periodicidad,
        int $numCuotas,
        CalendarioConfig $calendario,
        bool $anclarFinMes = true,
        bool $ajustarInhabiles = false,
    ): array {
        if ($numCuotas < 1) {
            return [];
        }

        $periodicidad = strtoupper(trim($periodicidad));
        $series = [];

        for ($i = 0; $i < $numCuotas; $i++) {
            $teorica = $this->avanzarPeriodo($fechaPrimerPago, $periodicidad, $i, $anclarFinMes);
            $ajustada = $ajustarInhabiles
                ? $this->ajustarDiaInhabil($teorica, $calendario)
                : $teorica;

            $series[] = [
                'teorica' => $teorica,
                'ajustada' => $ajustada,
            ];
        }

        return $series;
    }

    /**
     * Caso #3 — Conteo de días de atraso para mora con cambio automático pre vs post-vencimiento final:
     * - Si fechaCorte <= fechaVencimientoCuota => 0.
     * - Si fechaCorte > fechaVencimientoCredito o !$soloHabilesMientrasVigente => días calendario corridos.
     * - Si fechaCorte <= fechaVencimientoCredito y $soloHabilesMientrasVigente => solo días con
     *   cuenta_para_mora = true y que no sean feriados en el rango (fechaVencimientoCuota, fechaCorte].
     */
    public function calcularDiasAtrasoMora(
        CarbonImmutable $fechaVencimientoCuota,
        CarbonImmutable $fechaCorte,
        CarbonImmutable $fechaVencimientoCredito,
        CalendarioConfig $calendario,
        bool $soloHabilesMientrasVigente,
    ): int {
        $vencCuota = $fechaVencimientoCuota->startOfDay();
        $corte = $fechaCorte->startOfDay();
        $vencCredito = $fechaVencimientoCredito->startOfDay();

        if ($corte->lessThanOrEqualTo($vencCuota)) {
            return 0;
        }

        if (!$soloHabilesMientrasVigente || $corte->greaterThan($vencCredito) || $calendario->estaVacio()) {
            return (int) $vencCuota->diffInDays($corte);
        }

        $dias = 0;
        $cursor = $vencCuota->addDay();
        while ($cursor->lessThanOrEqualTo($corte)) {
            if ($calendario->cuentaParaMora((int) $cursor->dayOfWeekIso) && !$calendario->esFeriado($cursor)) {
                $dias++;
            }
            $cursor = $cursor->addDay();
        }

        return $dias;
    }

    private function avanzarPeriodo(
        CarbonImmutable $fechaBase,
        string $periodicidad,
        int $indice,
        bool $anclarFinMes,
    ): CarbonImmutable {
        if ($indice === 0) {
            return $fechaBase;
        }

        return match ($periodicidad) {
            '1D' => $fechaBase->addDays($indice),
            '7D' => $fechaBase->addDays(7 * $indice),
            '14D' => $fechaBase->addDays(14 * $indice),
            '15D' => $fechaBase->addDays(15 * $indice),
            '28D' => $fechaBase->addDays(28 * $indice),
            '1M' => $anclarFinMes ? $this->addMonthsAnclado($fechaBase, $indice) : $fechaBase->addMonthsNoOverflow($indice),
            '2M' => $anclarFinMes ? $this->addMonthsAnclado($fechaBase, 2 * $indice) : $fechaBase->addMonthsNoOverflow(2 * $indice),
            '3M' => $anclarFinMes ? $this->addMonthsAnclado($fechaBase, 3 * $indice) : $fechaBase->addMonthsNoOverflow(3 * $indice),
            '6M' => $anclarFinMes ? $this->addMonthsAnclado($fechaBase, 6 * $indice) : $fechaBase->addMonthsNoOverflow(6 * $indice),
            default => throw new InvalidArgumentException("Periodicidad no soportada: {$periodicidad}"),
        };
    }
}
