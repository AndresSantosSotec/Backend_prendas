<?php

namespace App\Models\Compras;

use App\Models\Contabilidad\CtbNomenclatura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompraOperativaDetalle extends Model
{
    protected $table = 'compras_operativas_detalles';

    protected $fillable = [
        'compra_operativa_id',
        'descripcion',
        'tipo',
        'cantidad',
        'precio_unitario',
        'subtotal',
        'cuenta_contable_id',
        'es_depreciable',
        'af_categoria_id',
    ];

    protected $casts = [
        'cantidad' => 'decimal:2',
        'precio_unitario' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'es_depreciable' => 'boolean',
    ];

    public function compra(): BelongsTo
    {
        return $this->belongsTo(CompraOperativa::class, 'compra_operativa_id');
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_contable_id');
    }
}
