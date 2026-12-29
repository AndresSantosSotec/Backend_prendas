<?php

namespace App\Models\Nominas;

use App\Models\Contabilidad\CtbNomenclatura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomRepartoContable extends Model
{
    protected $table = 'nom_reparto_contable';

    protected $fillable = [
        'departamento_id', 'actividad_costo_id', 'concepto', 'cuenta_contable_id',
        'porcentaje', 'vigente_desde', 'vigente_hasta', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'porcentaje' => 'decimal:4',
        'vigente_desde' => 'date:Y-m-d',
        'vigente_hasta' => 'date:Y-m-d',
        'activo' => 'boolean',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }

    public function actividadCosto(): BelongsTo
    {
        return $this->belongsTo(NomActividadCosto::class, 'actividad_costo_id');
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_contable_id');
    }
}
