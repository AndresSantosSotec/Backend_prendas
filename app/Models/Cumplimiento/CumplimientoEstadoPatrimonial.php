<?php

namespace App\Models\Cumplimiento;

use App\Models\Nominas\NomEmpleado;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CumplimientoEstadoPatrimonial extends Model
{
    protected $table = 'cumplimiento_estados_patrimoniales';

    protected $fillable = [
        'empleado_id',
        'user_id',
        'sucursal_id',
        'nombre_completo',
        'dpi',
        'puesto',
        'es_directivo',
        'es_pep',
        'anio',
        'fecha_declaracion',
        'activos_totales',
        'pasivos_totales',
        'patrimonio_neto',
        'ingresos_anuales',
        'detalle_activos_json',
        'detalle_pasivos_json',
        'observaciones',
    ];

    protected $casts = [
        'es_directivo' => 'boolean',
        'es_pep' => 'boolean',
        'anio' => 'integer',
        'fecha_declaracion' => 'date',
        'activos_totales' => 'decimal:2',
        'pasivos_totales' => 'decimal:2',
        'patrimonio_neto' => 'decimal:2',
        'ingresos_anuales' => 'decimal:2',
        'detalle_activos_json' => 'array',
        'detalle_pasivos_json' => 'array',
    ];

    public function empleado()
    {
        return $this->belongsTo(NomEmpleado::class, 'empleado_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
