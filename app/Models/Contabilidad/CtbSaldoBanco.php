<?php

namespace App\Models\Contabilidad;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtbSaldoBanco extends Model
{
    protected $table = 'ctb_saldos_bancos';

    protected $fillable = [
        'cuenta_bancaria_id',
        'anio',
        'mes',
        'saldo_inicial',
        'updated_by',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'saldo_inicial' => 'decimal:2',
    ];

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }

    public function actualizadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
