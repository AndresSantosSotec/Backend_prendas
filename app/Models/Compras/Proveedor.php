<?php

namespace App\Models\Compras;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Proveedor extends Model
{
    protected $table = 'proveedores';

    protected $fillable = [
        'nit',
        'razon_social',
        'nombre_comercial',
        'regimen_fiscal',
        'telefono',
        'direccion',
        'email',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function comprasOperativas(): HasMany
    {
        return $this->hasMany(CompraOperativa::class, 'proveedor_id');
    }

    public function retenciones(): HasMany
    {
        return $this->hasMany(RetencionFiscal::class, 'proveedor_id');
    }
}
