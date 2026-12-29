<?php

namespace App\Models\Contabilidad;

use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtbMes extends Model
{
    protected $table = 'ctb_meses';

    protected $fillable = [
        'anio',
        'mes',
        'sucursal_id',
        'estado',
        'cerrado_por',
        'cerrado_en',
        'reabierto_por',
        'reabierto_en',
        'motivo_reapertura',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'cerrado_en' => 'datetime',
        'reabierto_en' => 'datetime',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function usuarioCerro(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function usuarioReabrio(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reabierto_por');
    }
}
