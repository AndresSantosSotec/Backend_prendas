<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BancoChequeRecibido extends Model
{
    protected $table = 'banco_cheques_recibidos';

    protected $fillable = [
        'cuenta_bancaria_id',
        'cuenta_contrapartida_id',
        'sucursal_id',
        'numero_cheque',
        'banco_emisor',
        'librador',
        'fecha_recepcion',
        'fecha_deposito',
        'fecha_resolucion',
        'monto',
        'estado',
        'motivo_rechazo',
        'observacion',
        'diario_id',
        'diario_reverso_id',
        'usuario_id',
    ];

    protected $casts = [
        'fecha_recepcion' => 'date:Y-m-d',
        'fecha_deposito' => 'date:Y-m-d',
        'fecha_resolucion' => 'date:Y-m-d',
        'monto' => 'decimal:2',
    ];

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }

    public function cuentaContrapartida(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_contrapartida_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function diarioReverso(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_reverso_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
