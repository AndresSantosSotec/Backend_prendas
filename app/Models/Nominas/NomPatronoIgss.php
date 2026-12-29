<?php

namespace App\Models\Nominas;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPatronoIgss extends Model
{
    protected $table = 'nom_patrono_igss';

    protected $fillable = [
        'sucursal_id', 'numero_patronal', 'razon_social', 'nit_patrono',
        'codigo_centro_trabajo', 'direccion', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }
}
