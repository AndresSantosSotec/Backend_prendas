<?php

namespace App\Models\Contabilidad;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtbFuenteFondo extends Model
{
    protected $table = 'ctb_fuentes_fondos';

    protected $fillable = [
        'codigo',
        'nombre',
        'tipo',
        'descripcion',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function diarios(): HasMany
    {
        return $this->hasMany(CtbDiario::class, 'fuente_fondo_id');
    }
}
