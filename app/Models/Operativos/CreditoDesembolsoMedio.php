<?php

namespace App\Models\Operativos;

use App\Models\Bancos\BancoMovimiento;
use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\CreditoPrendario;
use App\Models\MovimientoCaja;
use Illuminate\Database\Eloquent\Model;

class CreditoDesembolsoMedio extends Model
{
    protected $table = 'credito_desembolso_medios';

    protected $fillable = [
        'credito_prendario_id',
        'sucursal_id',
        'medio',
        'monto',
        'banco_id',
        'cuenta_bancaria_id',
        'referencia',
        'beneficiario',
        'fecha_transferencia',
        'cuenta_destino_cliente',
        'banco_movimiento_id',
        'caja_movimiento_id',
        'diario_id',
        'idempotency_key',
    ];

    protected $casts = [
        'monto' => 'decimal:2',
        'fecha_transferencia' => 'date:Y-m-d',
    ];

    public function credito()
    {
        return $this->belongsTo(CreditoPrendario::class, 'credito_prendario_id');
    }

    public function cuentaBancaria()
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }

    public function bancoMovimiento()
    {
        return $this->belongsTo(BancoMovimiento::class, 'banco_movimiento_id');
    }

    public function cajaMovimiento()
    {
        return $this->belongsTo(MovimientoCaja::class, 'caja_movimiento_id');
    }

    public function diario()
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
