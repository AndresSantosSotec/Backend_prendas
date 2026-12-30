<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarioLaboral extends Model
{
    protected $table = 'calendario_laboral';

    protected $fillable = [
        'sucursal_id',
        'dia_semana',
        'es_laboral',
        'cuenta_para_mora',
        'dia_ajuste',
    ];

    protected $casts = [
        'sucursal_id' => 'integer',
        'dia_semana' => 'integer',
        'es_laboral' => 'boolean',
        'cuenta_para_mora' => 'boolean',
        'dia_ajuste' => 'integer',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    /**
     * Obtiene el mapa de días (1=Lun..7=Dom) para una sucursal,
     * fusionando configuración global (sucursal_id IS NULL) con override específico.
     *
     * @return array<int, array{es_laboral: bool, cuenta_para_mora: bool, dia_ajuste: ?int}>
     */
    public static function obtenerMapaParaSucursal(?int $sucursalId): array
    {
        $mapa = [];

        $globales = static::whereNull('sucursal_id')
            ->orderBy('dia_semana')
            ->get();

        foreach ($globales as $row) {
            $mapa[(int) $row->dia_semana] = [
                'es_laboral' => (bool) $row->es_laboral,
                'cuenta_para_mora' => (bool) $row->cuenta_para_mora,
                'dia_ajuste' => $row->dia_ajuste !== null ? (int) $row->dia_ajuste : null,
            ];
        }

        if ($sucursalId !== null) {
            $locales = static::where('sucursal_id', $sucursalId)
                ->orderBy('dia_semana')
                ->get();

            foreach ($locales as $row) {
                $mapa[(int) $row->dia_semana] = [
                    'es_laboral' => (bool) $row->es_laboral,
                    'cuenta_para_mora' => (bool) $row->cuenta_para_mora,
                    'dia_ajuste' => $row->dia_ajuste !== null ? (int) $row->dia_ajuste : null,
                ];
            }
        }

        return $mapa;
    }
}
