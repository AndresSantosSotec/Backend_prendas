<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Feriado extends Model
{
    protected $table = 'feriados';

    protected $fillable = [
        'sucursal_id',
        'fecha',
        'descripcion',
        'recurrente_anual',
        'activo',
    ];

    protected $casts = [
        'sucursal_id' => 'integer',
        'fecha' => 'date',
        'recurrente_anual' => 'boolean',
        'activo' => 'boolean',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    /**
     * Obtiene feriados activos aplicables a una sucursal (globales + específicos).
     */
    public static function activosParaSucursal(?int $sucursalId): Collection
    {
        return static::where('activo', true)
            ->where(function ($query) use ($sucursalId) {
                $query->whereNull('sucursal_id');
                if ($sucursalId !== null) {
                    $query->orWhere('sucursal_id', $sucursalId);
                }
            })
            ->orderBy('fecha')
            ->get();
    }
}
