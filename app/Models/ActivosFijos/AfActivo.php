<?php

namespace App\Models\ActivosFijos;

use App\Models\Compras\Proveedor;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AfActivo extends Model
{
    use SoftDeletes;

    protected $table = 'af_activos';

    protected $fillable = [
        'codigo_inventario',
        'af_categoria_id',
        'sucursal_id',
        'proveedor_id',
        'nombre',
        'descripcion',
        'marca',
        'modelo',
        'serie',
        'ubicacion',
        'responsable_nombre',
        'responsable_user_id',
        'fecha_adquisicion',
        'costo_adquisicion',
        'valor_residual',
        'depreciacion_acumulada',
        'valor_en_libros',
        'estado',
        'fecha_baja',
        'motivo_baja',
        'valor_venta_baja',
        'foto_path',
    ];

    protected $casts = [
        'fecha_adquisicion' => 'date:Y-m-d',
        'fecha_baja' => 'date:Y-m-d',
        'costo_adquisicion' => 'decimal:2',
        'valor_residual' => 'decimal:2',
        'depreciacion_acumulada' => 'decimal:2',
        'valor_en_libros' => 'decimal:2',
        'valor_venta_baja' => 'decimal:2',
    ];

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(AfCategoria::class, 'af_categoria_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function responsableUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_user_id');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(AfMovimiento::class, 'activo_fijo_id');
    }

    public function depreciaciones(): HasMany
    {
        return $this->hasMany(AfDepreciacion::class, 'activo_fijo_id');
    }
}
