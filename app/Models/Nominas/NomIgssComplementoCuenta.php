<?php

namespace App\Models\Nominas;

use App\Models\Contabilidad\CtbNomenclatura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NomIgssComplementoCuenta extends Model
{
    protected $table = 'nom_igss_complemento_cuenta';

    protected $fillable = [
        'departamento_id', 'vigente_desde', 'cuenta_gasto_id', 'activo', 'usuario_id',
    ];

    protected $casts = [
        'vigente_desde' => 'date:Y-m-d',
        'activo' => 'boolean',
    ];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(NomDepartamento::class, 'departamento_id');
    }

    public function cuentaGasto(): BelongsTo
    {
        return $this->belongsTo(CtbNomenclatura::class, 'cuenta_gasto_id');
    }
}
