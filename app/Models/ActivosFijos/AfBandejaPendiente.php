<?php

namespace App\Models\ActivosFijos;

use App\Models\Compras\Proveedor;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfBandejaPendiente extends Model
{
    protected $table = 'af_bandeja_pendientes';

    protected $fillable = [
        'origen_modulo',
        'origen_id',
        'origen_linea_id',
        'fecha_adquisicion',
        'descripcion',
        'costo_adquisicion',
        'af_categoria_id',
        'proveedor_id',
        'sucursal_id',
        'estado',
        'activo_fijo_id',
        'motivo_descarte',
        'descartado_por',
        'descartado_en',
    ];

    protected $casts = [
        'fecha_adquisicion' => 'date:Y-m-d',
        'costo_adquisicion' => 'decimal:2',
        'descartado_en' => 'datetime',
    ];

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(AfCategoria::class, 'af_categoria_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function activoFijo(): BelongsTo
    {
        return $this->belongsTo(AfActivo::class, 'activo_fijo_id');
    }
}
