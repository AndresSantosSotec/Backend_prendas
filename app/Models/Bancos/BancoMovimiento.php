<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbFuenteFondo;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BancoMovimiento extends Model
{
    use SoftDeletes;

    protected $table = 'banco_movimientos';

    protected $fillable = [
        'cuenta_bancaria_id',
        'sucursal_id',
        'credito_prendario_id',
        'desembolso_medio_id',
        'cheque_reemplazado_id',
        'tipo',
        'numero_documento',
        'fecha',
        'fecha_contable',
        'fecha_bancaria',
        'beneficiario',
        'destino',
        'proveedor_id',
        'concepto',
        'cantidad_letras',
        'negociable',
        'monto',
        'estado',
        'emitido',
        'impreso_en',
        'impreso_por',
        'conciliado',
        'conciliacion_id',
        'diario_id',
        'diario_anulacion_id',
        'cuenta_destino_id',
        'origen_fondos',
        'fuente_fondo_id',
        'caja_movimiento_id',
        'boveda_movimiento_id',
        'idempotency_key',
        'motivo_anulacion',
        'usuario_id',
        'usuario_asignado_id',
        'tipo_asignacion',
        'entregado_por',
        'entregado_en',
        'anulado_por',
        'anulado_en',
        'deleted_by',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'fecha_contable' => 'date:Y-m-d',
        'fecha_bancaria' => 'date:Y-m-d',
        'negociable' => 'boolean',
        'conciliado' => 'boolean',
        'emitido' => 'integer',
        'monto' => 'decimal:2',
        'impreso_en' => 'datetime',
        'entregado_en' => 'datetime',
        'anulado_en' => 'datetime',
    ];

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }

    public function creditoPrendario(): BelongsTo
    {
        return $this->belongsTo(\App\Models\CreditoPrendario::class, 'credito_prendario_id');
    }

    public function desembolsoMedio(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Operativos\CreditoDesembolsoMedio::class, 'desembolso_medio_id');
    }

    public function chequeReemplazado(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cheque_reemplazado_id');
    }

    public function cuentaDestino(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_destino_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(BancoMovimientoDetalle::class, 'banco_movimiento_id');
    }

    public function adicionales(): HasMany
    {
        return $this->hasMany(BancoChequeAdicional::class, 'banco_movimiento_id');
    }

    public function fuenteFondo(): BelongsTo
    {
        return $this->belongsTo(CtbFuenteFondo::class, 'fuente_fondo_id');
    }

    public function usuarioAsignado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_asignado_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function diarioAnulacion(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_anulacion_id');
    }

    public function conciliacion(): BelongsTo
    {
        return $this->belongsTo(BancoConciliacion::class, 'conciliacion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function entregador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }
}
