<?php

namespace App\Models\Nominas;

use App\Models\Contabilidad\CtbDiario;
use App\Models\Sucursal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomPoliza extends Model
{
    protected $table = 'nom_polizas';

    protected $fillable = [
        'codigo', 'periodo_id', 'anio', 'mes', 'tipo_poliza_nomina', 'subtipo_prestacion',
        'departamento_id', 'sucursal_id', 'fecha_poliza', 'glosa',
        'total_debe', 'total_haber', 'estado', 'diario_id', 'diario_reverso_id',
        'detalle_json', 'resumen_igss_json', 'usuario_id',
        'contabilizado_por', 'contabilizado_en', 'anulado_por', 'anulado_en', 'motivo_anulacion',
    ];

    protected $casts = [
        'fecha_poliza' => 'date:Y-m-d',
        'total_debe' => 'decimal:2',
        'total_haber' => 'decimal:2',
        'contabilizado_en' => 'datetime',
        'anulado_en' => 'datetime',
    ];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(NomPeriodo::class, 'periodo_id');
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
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
}
