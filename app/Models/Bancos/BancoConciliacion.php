<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbBanco;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BancoConciliacion extends Model
{
    protected $table = 'banco_conciliaciones';

    protected $fillable = [
        'cuenta_bancaria_id',
        'anio',
        'mes',
        'fecha_corte',
        'fecha_inicio',
        'fecha_fin',
        'saldo_libros_inicial',
        'saldo_libros_final',
        'saldo_libros',
        'saldo_banco',
        'depositos_transito',
        'cheques_circulacion',
        'ajustes',
        'diferencia',
        'estado',
        'observaciones',
        'usuario_id',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'fecha_corte' => 'date:Y-m-d',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'saldo_libros_inicial' => 'decimal:2',
        'saldo_libros_final' => 'decimal:2',
        'saldo_libros' => 'decimal:2',
        'saldo_banco' => 'decimal:2',
        'depositos_transito' => 'decimal:2',
        'cheques_circulacion' => 'decimal:2',
        'ajustes' => 'decimal:2',
        'diferencia' => 'decimal:2',
    ];

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(BancoMovimiento::class, 'conciliacion_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(BancoConciliacionDetalle::class, 'conciliacion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
