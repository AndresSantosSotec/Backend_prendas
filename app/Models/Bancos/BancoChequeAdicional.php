<?php

namespace App\Models\Bancos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BancoChequeAdicional extends Model
{
    protected $table = 'banco_cheque_adicionales';

    protected $fillable = [
        'catalogo_id',
        'banco_movimiento_id',
        'valor',
    ];

    public function catalogo(): BelongsTo
    {
        return $this->belongsTo(BancoCatalogoCheque::class, 'catalogo_id');
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(BancoMovimiento::class, 'banco_movimiento_id');
    }
}
