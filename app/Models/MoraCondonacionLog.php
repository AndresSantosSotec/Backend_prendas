<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoraCondonacionLog extends Model
{
    protected $table = 'mora_condonacion_logs';

    public $timestamps = false;

    protected $fillable = [
        'credito_id',
        'pago_id',
        'nro_cuota',
        'mora_original',
        'mora_cobrada',
        'tipo_autorizacion',
        'autorizado_por',
        'motivo',
        'created_at',
    ];

    protected $casts = [
        'credito_id' => 'integer',
        'pago_id' => 'integer',
        'nro_cuota' => 'integer',
        'mora_original' => 'decimal:2',
        'mora_cobrada' => 'decimal:2',
        'autorizado_por' => 'integer',
        'created_at' => 'datetime',
    ];

    public function credito(): BelongsTo
    {
        return $this->belongsTo(CreditoPrendario::class, 'credito_id');
    }

    public function autorizadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }
}
