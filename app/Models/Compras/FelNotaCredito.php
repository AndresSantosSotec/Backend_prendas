<?php

namespace App\Models\Compras;

use App\Models\Contabilidad\CtbDiario;
use App\Models\Venta;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FelNotaCredito extends Model
{
    protected $table = 'fel_notas_credito';

    protected $fillable = [
        'venta_id',
        'uuid_original',
        'uuid_ncre',
        'serie_ncre',
        'numero_ncre',
        'fecha_emision',
        'fecha_certificacion',
        'monto',
        'motivo',
        'xml_certificado',
        'pdf_path',
        'diario_id',
        'error_certificacion',
        'estado',
        'usuario_id',
    ];

    protected $casts = [
        'fecha_emision' => 'date:Y-m-d',
        'fecha_certificacion' => 'datetime',
        'monto' => 'decimal:2',
    ];

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class, 'venta_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }
}
