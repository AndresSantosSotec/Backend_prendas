<?php

namespace App\Models\Nominas;

use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NomDepartamento extends Model
{
    protected $table = 'nom_departamentos';
    protected $fillable = ['codigo', 'nombre', 'sucursal_id', 'descripcion', 'activo'];
    protected $casts = ['activo' => 'boolean'];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function empleados(): HasMany
    {
        return $this->hasMany(NomEmpleado::class, 'departamento_id');
    }
}
