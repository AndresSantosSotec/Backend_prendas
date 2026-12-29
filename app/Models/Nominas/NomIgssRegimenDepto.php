<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomIgssRegimenDepto extends Model
{
    protected $table = 'nom_igss_regimen_depto';

    protected $fillable = [
        'departamento_id', 'vigente_desde', 'regimen', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'vigente_desde' => 'date:Y-m-d',
        'activo' => 'boolean',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }
}
