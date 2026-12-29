<?php

namespace App\Models\Bancos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BancoCatalogoCheque extends Model
{
    protected $table = 'banco_catalogo_cheques';

    protected $fillable = [
        'nombre',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function adicionales(): HasMany
    {
        return $this->hasMany(BancoChequeAdicional::class, 'catalogo_id');
    }
}
