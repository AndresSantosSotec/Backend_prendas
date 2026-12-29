<?php

namespace App\Models\ActivosFijos;

use App\Models\Contabilidad\CtbNomenclatura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AfCategoria extends Model
{
    protected $table = 'af_categorias';

    protected $fillable = [
        'nombre',
        'prefijo',
        'porcentaje_depreciacion_anual',
        'cuenta_activo_id',
        'cuenta_gasto_dep_id',
        'cuenta_dep_acumulada_id',
        'activo',
    ];

    protected $casts = [
        'porcentaje_depreciacion_anual' => 'decimal:2',
        'activo' => 'boolean',
    ];

    public function cuentaActivo(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_activo_id');
    }

    public function cuentaGastoDep(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_gasto_dep_id');
    }

    public function cuentaDepAcumulada(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_dep_acumulada_id');
    }

    public function activos(): HasMany
    {
        return $this->hasMany(AfActivo::class, 'af_categoria_id');
    }
}
