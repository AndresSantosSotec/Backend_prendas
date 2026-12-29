<?php

namespace App\Models\ActivosFijos;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfDepreciacion extends Model
{
    protected $table = 'af_depreciaciones';

    protected $fillable = [
        'activo_fijo_id',
        'anio',
        'mes',
        'bloque',
        'dias_periodo',
        'dias_anio',
        'base_depreciable',
        'monto_depreciacion',
        'depreciacion_acumulada',
        'valor_en_libros',
        'diario_id',
        'usuario_id',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'dias_periodo' => 'integer',
        'dias_anio' => 'integer',
        'base_depreciable' => 'decimal:2',
        'monto_depreciacion' => 'decimal:2',
        'depreciacion_acumulada' => 'decimal:2',
        'valor_en_libros' => 'decimal:2',
    ];

    public function activo(): BelongsTo
    {
        return $this->belongsTo(AfActivo::class, 'activo_fijo_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
