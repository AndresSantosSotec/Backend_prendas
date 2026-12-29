<?php

namespace App\Models\Operativos;

use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class MetaMensual extends Model
{
    protected $table = 'metas_mensuales';

    protected $fillable = [
        'anio',
        'mes',
        'sucursal_id',
        'user_id',
        'meta_colocacion',
        'meta_refrendos',
        'meta_recuperacion',
        'meta_ventas',
        'notas',
        'creado_por',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'meta_colocacion' => 'decimal:2',
        'meta_refrendos' => 'decimal:2',
        'meta_recuperacion' => 'decimal:2',
        'meta_ventas' => 'decimal:2',
    ];

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creador()
    {
        return $this->belongsTo(User::class, 'creado_por');
    }
}
