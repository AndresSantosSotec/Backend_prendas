<?php

namespace App\Models\Contabilidad;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CtbPlantillaPoliza extends Model
{
    protected $table = 'ctb_plantillas_poliza';

    protected $fillable = [
        'nombre',
        'descripcion',
        'tipo_poliza_id',
        'fuente_fondo_id',
        'activo',
        'creado_por',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function detalles(): HasMany
    {
        return $this->hasMany(CtbPlantillaPolizaDetalle::class, 'plantilla_id');
    }

    public function tipoPoliza(): BelongsTo
    {
        return $this->belongsTo(CtbTipoPoliza::class, 'tipo_poliza_id');
    }

    public function fuenteFondo(): BelongsTo
    {
        return $this->belongsTo(CtbFuenteFondo::class, 'fuente_fondo_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }
}
