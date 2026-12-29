<?php

namespace App\Models\Compras;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetencionFiscal extends Model
{
    protected $table = 'retenciones_fiscales';

    protected $fillable = [
        'tipo',
        'sentido',
        'proveedor_id',
        'compra_operativa_id',
        'sucursal_id',
        'numero_constancia',
        'fecha',
        'base',
        'porcentaje',
        'monto',
        'observaciones',
        'diario_id',
        'usuario_id',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'base' => 'decimal:2',
        'porcentaje' => 'decimal:2',
        'monto' => 'decimal:2',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function compraOperativa(): BelongsTo
    {
        return $this->belongsTo(CompraOperativa::class, 'compra_operativa_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
