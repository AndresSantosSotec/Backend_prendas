<?php

namespace App\Services\Contabilidad;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PeriodoContableService
{
    /**
     * Verifica si el mes contable de una fecha está explícitamente CERRADO.
     * Regla no intrusiva: si la tabla aún no existe o el mes no ha sido cerrado
     * explícitamente en `ctb_meses`, se considera ABIERTO para nunca bloquear operación previa.
     */
    public function estaCerrado(Carbon|string $fecha, ?int $sucursalId = null): bool
    {
        try {
            if (!Schema::hasTable('ctb_meses')) {
                return false;
            }
            $dt = $fecha instanceof Carbon ? $fecha : Carbon::parse($fecha);
            $anio = (int) $dt->year;
            $mes = (int) $dt->month;

            return DB::table('ctb_meses')
                ->where('anio', $anio)
                ->where('mes', $mes)
                ->where('estado', 'CERRADO')
                ->where(function ($q) use ($sucursalId) {
                    $q->whereNull('sucursal_id');
                    if ($sucursalId) {
                        $q->orWhere('sucursal_id', $sucursalId);
                    }
                })
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Lanza excepción clara si el período contable está cerrado.
     */
    public function asegurarPeriodoAbierto(Carbon|string $fecha, ?int $sucursalId = null): void
    {
        if ($this->estaCerrado($fecha, $sucursalId)) {
            $dt = $fecha instanceof Carbon ? $fecha : Carbon::parse($fecha);
            $etiqueta = str_pad((string) $dt->month, 2, '0', STR_PAD_LEFT) . '/' . $dt->year;
            throw new \RuntimeException(
                "El período contable {$etiqueta} se encuentra CERRADO. Solicita a Contabilidad reabrir el mes en Contabilidad → Cierres de Mes antes de registrar o anular operaciones."
            );
        }
    }
}
