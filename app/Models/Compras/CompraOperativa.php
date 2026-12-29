<?php

namespace App\Models\Compras;

use App\Models\Contabilidad\CtbDiario;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CompraOperativa extends Model
{
    use SoftDeletes;

    protected $table = 'compras_operativas';

    protected $fillable = [
        'proveedor_id',
        'sucursal_id',
        'serie',
        'numero_factura',
        'uuid_dte',
        'fecha_factura',
        'fecha_vencimiento',
        'condicion_pago',
        'clasificacion',
        'forma_pago',
        'cuenta_bancaria_id',
        'banco_movimiento_id',
        'caja_movimiento_id',
        'base_imponible',
        'iva',
        'exento',
        'total',
        'saldo_pendiente',
        'estado',
        'xml_raw',
        'diario_id',
        'diario_anulacion_id',
        'motivo_anulacion',
        'anulado_por',
        'anulado_en',
        'usuario_id',
    ];

    protected $casts = [
        'fecha_factura' => 'date:Y-m-d',
        'fecha_vencimiento' => 'date:Y-m-d',
        'base_imponible' => 'decimal:2',
        'iva' => 'decimal:2',
        'exento' => 'decimal:2',
        'total' => 'decimal:2',
        'saldo_pendiente' => 'decimal:2',
        'anulado_en' => 'datetime',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(CompraOperativaDetalle::class, 'compra_operativa_id');
    }

    public function abonos(): HasMany
    {
        return $this->hasMany(CxpAbono::class, 'compra_operativa_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function diarioAnulacion(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_anulacion_id');
    }
}
