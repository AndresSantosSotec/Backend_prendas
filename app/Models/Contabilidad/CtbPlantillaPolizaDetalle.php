<?php

namespace App\Models\Contabilidad;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtbPlantillaPolizaDetalle extends Model
{
    protected $table = 'ctb_plantillas_poliza_detalles';

    protected $fillable = [
        'plantilla_id',
        'cuenta_contable_id',
        'naturaleza',
        'porcentaje',
        'concepto_linea',
    ];

    protected $casts = [
        'porcentaje' => 'decimal:2',
    ];

    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(CtbPlantillaPoliza::class, 'plantilla_id');
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_contable_id');
    }
}
