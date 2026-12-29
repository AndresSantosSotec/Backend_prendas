<?php

namespace App\Models\Cumplimiento;

use App\Models\Cliente;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CumplimientoRts extends Model
{
    protected $table = 'cumplimiento_rts';

    protected $fillable = [
        'numero_expediente',
        'cliente_id',
        'sucursal_id',
        'fecha_deteccion',
        'monto_sospechoso',
        'modalidad',
        'forma_pago',
        'descripcion_hechos',
        'analisis_oficial',
        'estado',
        'oficial_id',
        'resuelto_por',
        'resuelto_en',
        'observacion_cierre',
        'numero_reporte_ive',
    ];

    protected $casts = [
        'fecha_deteccion' => 'date',
        'resuelto_en' => 'datetime',
        'monto_sospechoso' => 'decimal:2',
    ];

    public function cliente()
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function oficial()
    {
        return $this->belongsTo(User::class, 'oficial_id');
    }

    public function resueltoPor()
    {
        return $this->belongsTo(User::class, 'resuelto_por');
    }

    public function evidencias()
    {
        return $this->hasMany(CumplimientoRtsEvidencia::class, 'rts_id')->orderByDesc('created_at');
    }
}
