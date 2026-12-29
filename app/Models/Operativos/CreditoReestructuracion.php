<?php

namespace App\Models\Operativos;

use App\Models\CreditoPrendario;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CreditoReestructuracion extends Model
{
    protected $table = 'credito_reestructuraciones';

    protected $fillable = [
        'credito_prendario_id',
        'sucursal_id',
        'fecha',
        'motivo',
        'plan_anterior_json',
        'plan_nuevo_json',
        'capital_reestructurado',
        'tasa_interes_nueva',
        'numero_cuotas_nuevas',
        'tipo_interes_nuevo',
        'fecha_primer_pago_nueva',
        'aprobado_por',
        'diario_id',
    ];

    protected $casts = [
        'fecha' => 'date',
        'fecha_primer_pago_nueva' => 'date',
        'plan_anterior_json' => 'array',
        'plan_nuevo_json' => 'array',
        'capital_reestructurado' => 'decimal:2',
        'tasa_interes_nueva' => 'decimal:2',
        'numero_cuotas_nuevas' => 'integer',
    ];

    public function credito()
    {
        return $this->belongsTo(CreditoPrendario::class, 'credito_prendario_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function aprobador()
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }
}
