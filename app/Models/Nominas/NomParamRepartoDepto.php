<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomParamRepartoDepto extends Model
{
    protected $table = 'nom_param_reparto_depto';
    protected $fillable = [
        'vigencia_id', 'departamento_id', 'actividad', 'porcentaje',
        'cta_gasto_override_id', 'cta_isr_override_id',
    ];
    protected $casts = ['porcentaje' => 'decimal:2'];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }
}
