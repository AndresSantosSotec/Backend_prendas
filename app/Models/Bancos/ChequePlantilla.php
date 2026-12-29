<?php

namespace App\Models\Bancos;

use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\TbBanco;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChequePlantilla extends Model
{
    protected $table = 'cheque_plantillas';

    protected $fillable = [
        'organizacion_code',
        'sucursal_id',
        'banco_id',
        'cuenta_bancaria_id',
        'nombre',
        'modo',
        'config_mm',
        'html_template',
        'activo',
    ];

    protected $casts = [
        'config_mm' => 'array',
        'activo' => 'boolean',
    ];

    public function banco(): BelongsTo
    {
        return $this->belongsTo(TbBanco::class, 'banco_id');
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CtbBanco::class, 'cuenta_bancaria_id');
    }
}
