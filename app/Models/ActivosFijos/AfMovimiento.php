<?php

namespace App\Models\ActivosFijos;

use App\Models\Contabilidad\CtbDiario;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfMovimiento extends Model
{
    protected $table = 'af_movimientos';

    protected $fillable = [
        'activo_fijo_id',
        'tipo',
        'fecha',
        'valor_anterior',
        'valor_nuevo',
        'sucursal_destino_id',
        'monto',
        'observaciones',
        'diario_id',
        'usuario_id',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'monto' => 'decimal:2',
    ];

    public function activo(): BelongsTo
    {
        return $this->belongsTo(AfActivo::class, 'activo_fijo_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
