<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditoAtributo extends Model
{
    protected $table = 'credito_atributos';

    public $timestamps = false;

    public const CLAVE_INT_PENDIENTE = 'INT_PENDIENTE';
    public const CLAVE_FECHA_VENC_INT_PENDIENTE = 'FECHA_VENCIMIENTO_INT_PENDIENTE';
    public const CLAVE_FECHA_CORTE_INTERES = 'FECHA_CORTE_INTERES';
    public const CLAVE_CUOTA_ACORDADA = 'CUOTA_ACORDADA';
    public const CLAVE_SALDO_MORA = 'SALDO_MORA';

    protected $fillable = [
        'credito_id',
        'clave',
        'valor',
        'updated_at',
    ];

    protected $casts = [
        'credito_id' => 'integer',
        'updated_at' => 'datetime',
    ];

    public function credito(): BelongsTo
    {
        return $this->belongsTo(CreditoPrendario::class, 'credito_id');
    }

    public static function obtener(int $creditoId, string $clave): ?string
    {
        $valor = static::where('credito_id', $creditoId)
            ->where('clave', $clave)
            ->value('valor');

        return $valor !== null ? (string) $valor : null;
    }

    public static function establecer(int $creditoId, string $clave, ?string $valor): void
    {
        static::updateOrCreate(
            ['credito_id' => $creditoId, 'clave' => $clave],
            ['valor' => $valor, 'updated_at' => now()]
        );
    }

    public static function eliminar(int $creditoId, string $clave): void
    {
        static::where('credito_id', $creditoId)
            ->where('clave', $clave)
            ->delete();
    }
}
