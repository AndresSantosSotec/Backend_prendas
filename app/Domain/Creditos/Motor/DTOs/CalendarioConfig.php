<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\DTOs;

use Carbon\CarbonImmutable;

/**
 * Configuración pura de calendario laboral y feriados (sin Eloquent ni BD).
 * Días de semana siguen convención ISO-8601: 1=Lunes .. 7=Domingo.
 */
final class CalendarioConfig
{
    /** @var array<string, bool> Fechas exactas Y-m-d */
    private readonly array $feriadosExactos;

    /** @var array<string, bool> Fechas recurrentes m-d */
    private readonly array $feriadosRecurrentes;

    /**
     * @param array<int, array{es_laboral: bool, cuenta_para_mora: bool, dia_ajuste: ?int}> $diasSemana
     * @param array<int, array{fecha: CarbonImmutable|string, recurrente_anual?: bool}> $feriados
     */
    public function __construct(
        private readonly array $diasSemana = [],
        array $feriados = [],
    ) {
        $exactos = [];
        $recurrentes = [];

        foreach ($feriados as $feriado) {
            if ($feriado instanceof CarbonImmutable) {
                $exactos[$feriado->format('Y-m-d')] = true;
                continue;
            }

            $fecha = $feriado['fecha'] instanceof CarbonImmutable
                ? $feriado['fecha']
                : CarbonImmutable::parse((string) $feriado['fecha']);

            if (!empty($feriado['recurrente_anual'])) {
                $recurrentes[$fecha->format('m-d')] = true;
            } else {
                $exactos[$fecha->format('Y-m-d')] = true;
            }
        }

        $this->feriadosExactos = $exactos;
        $this->feriadosRecurrentes = $recurrentes;
    }

    public static function vacio(): self
    {
        return new self([], []);
    }

    public function estaVacio(): bool
    {
        return empty($this->diasSemana) && empty($this->feriadosExactos) && empty($this->feriadosRecurrentes);
    }

    public function esLaboral(int $diaSemana): bool
    {
        return $this->diasSemana[$diaSemana]['es_laboral'] ?? true;
    }

    public function cuentaParaMora(int $diaSemana): bool
    {
        return $this->diasSemana[$diaSemana]['cuenta_para_mora'] ?? true;
    }

    public function diaAjuste(int $diaSemana): ?int
    {
        $valor = $this->diasSemana[$diaSemana]['dia_ajuste'] ?? null;
        if ($valor === null || $valor < 1 || $valor > 7) {
            return null;
        }
        return $valor;
    }

    public function esFeriado(CarbonImmutable $fecha): bool
    {
        if (isset($this->feriadosExactos[$fecha->format('Y-m-d')])) {
            return true;
        }

        return isset($this->feriadosRecurrentes[$fecha->format('m-d')]);
    }
}
