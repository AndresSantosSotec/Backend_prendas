<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomCalendarioPago extends Model
{
    protected $table = 'nom_calendario_pagos';

    protected $fillable = [
        'anio', 'mes', 'frecuencia_pago_id', 'tipo_pago',
        'fecha_programada', 'fecha_corte', 'estado', 'periodo_id',
        'observaciones', 'usuario_id',
    ];

    protected $casts = [
        'fecha_programada' => 'date:Y-m-d',
        'fecha_corte' => 'date:Y-m-d',
    ];

    public function frecuenciaPago(): BelongsTo
    {
        return $this->belongsTo(NomFrecuenciaPago::class, 'frecuencia_pago_id');
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NomPeriodo::class, 'periodo_id');
    }
}
