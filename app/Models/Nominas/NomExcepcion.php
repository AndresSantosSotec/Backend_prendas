<?php

namespace App\Models\Nominas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomExcepcion extends Model
{
    protected $table = 'nom_excepciones';

    protected $fillable = [
        'empleado_id', 'anio', 'mes', 'tipo', 'valor_texto',
        'valor_numerico', 'motivo', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'valor_numerico' => 'decimal:4',
        'activo' => 'boolean',
    ];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }
}
