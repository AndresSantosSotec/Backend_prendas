<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;

class NomPrestamoAbono extends Model
{
    protected $table = 'nom_prestamo_abonos';
    protected $fillable = ['prestamo_id', 'periodo_id', 'fecha', 'monto', 'saldo_posterior'];
    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'monto' => 'decimal:2',
        'saldo_posterior' => 'decimal:2',
    ];
}
