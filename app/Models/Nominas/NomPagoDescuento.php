<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPagoDescuento extends Model
{
    protected $table = 'nom_pago_descuentos';

    protected $fillable = [
        'pago_id', 'tipo', 'referencia_id', 'concepto',
        'monto_solicitado', 'monto_aplicado', 'prioridad',
    ];

    protected $casts = [
        'monto_solicitado' => 'decimal:2',
        'monto_aplicado' => 'decimal:2',
        'prioridad' => 'integer',
    ];

    public function pago(): BelongsTo
    {
        return $this->belongsTo(NomPago::class, 'pago_id');
    }
}
