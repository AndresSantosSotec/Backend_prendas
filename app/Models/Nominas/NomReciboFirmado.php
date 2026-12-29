<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomReciboFirmado extends Model
{
    protected $table = 'nom_recibos_firmados';

    protected $fillable = [
        'pago_id', 'planilla_detalle_id', 'empleado_id', 'anio', 'mes',
        'archivo_path', 'archivo_nombre', 'mime_type', 'tamano_bytes',
        'observaciones', 'usuario_id',
    ];

    protected $casts = [
        'tamano_bytes' => 'integer',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(NomPago::class, 'pago_id');
    }
}
