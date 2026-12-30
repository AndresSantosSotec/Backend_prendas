<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BitacoraPlanPago extends Model
{
    protected $table = 'bitacora_plan_pagos';

    public $timestamps = false;

    protected $fillable = [
        'credito_id',
        'evento',
        'pago_id',
        'usuario_id',
        'motivo',
        'snapshot_cuotas_json',
        'created_at',
    ];

    protected $casts = [
        'credito_id' => 'integer',
        'pago_id' => 'integer',
        'usuario_id' => 'integer',
        'snapshot_cuotas_json' => 'array',
        'created_at' => 'datetime',
    ];

    public function credito(): BelongsTo
    {
        return $this->belongsTo(CreditoPrendario::class, 'credito_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
