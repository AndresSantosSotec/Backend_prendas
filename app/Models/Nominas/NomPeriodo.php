<?php

namespace App\Models\Nominas;

use App\Models\Contabilidad\CtbDiario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class NomPeriodo extends Model
{
    use SoftDeletes;

    protected $table = 'nom_periodos';

    protected $fillable = [
        'anio', 'mes', 'tipo', 'frecuencia_pago_id', 'sucursal_id',
        'fecha_inicio', 'fecha_fin', 'estado',
        'modalidad_aguinaldo', 'provisiones_registradas',
        'diario_id', 'diario_provision_id',
        'cerrado_por', 'cerrado_en', 'reabierto_por', 'reabierto_en',
        'motivo_reapertura', 'firmantes_json',
    ];

    protected $casts = [
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'provisiones_registradas' => 'boolean',
        'cerrado_en' => 'datetime',
        'reabierto_en' => 'datetime',
    ];

    public function detalles(): HasMany
    {
        return $this->hasMany(NomPlanillaDetalle::class, 'periodo_id');
    }

    public function diario(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_id');
    }

    public function diarioProvision(): BelongsTo
    {
        return $this->belongsTo(CtbDiario::class, 'diario_provision_id');
    }
}
