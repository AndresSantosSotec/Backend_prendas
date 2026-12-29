<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BancoConciliacionDetalle extends Model
{
    protected $table = 'banco_conciliacion_detalles';

    protected $fillable = [
        'conciliacion_id',
        'diario_id',
        'banco_movimiento_id',
        'en_transito',
    ];

    protected $casts = [
        'en_transito' => 'boolean',
    ];

    public function conciliacion(): BelongsTo
    {
        return $this->belongsTo(BancoConciliacion::class, 'conciliacion_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(BancoMovimiento::class, 'banco_movimiento_id');
    }
}
