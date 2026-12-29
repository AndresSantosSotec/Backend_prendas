<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbNomenclatura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BancoMovimientoDetalle extends Model
{
    protected $table = 'banco_movimiento_detalles';

    protected $fillable = [
        'banco_movimiento_id',
        'cuenta_contable_id',
        'descripcion',
        'debe',
        'haber',
        'es_depreciable',
        'af_categoria_id',
    ];

    protected $casts = [
        'debe' => 'decimal:2',
        'haber' => 'decimal:2',
        'es_depreciable' => 'boolean',
    ];

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(BancoMovimiento::class, 'banco_movimiento_id');
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_contable_id');
    }
}
