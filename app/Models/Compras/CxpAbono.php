<?php

namespace App\Models\Compras;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CxpAbono extends Model
{
    protected $table = 'cxp_abonos';

    protected $fillable = [
        'compra_operativa_id',
        'fecha',
        'forma_pago',
        'cuenta_bancaria_id',
        'banco_movimiento_id',
        'caja_movimiento_id',
        'referencia',
        'monto',
        'diario_id',
        'usuario_id',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'monto' => 'decimal:2',
    ];

    public function compra(): BelongsTo
    {
        return $this->belongsTo(CompraOperativa::class, 'compra_operativa_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
