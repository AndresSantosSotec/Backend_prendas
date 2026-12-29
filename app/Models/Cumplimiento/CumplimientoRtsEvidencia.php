<?php

namespace App\Models\Cumplimiento;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class CumplimientoRtsEvidencia extends Model
{
    protected $table = 'cumplimiento_rts_evidencias';

    protected $fillable = [
        'rts_id',
        'nombre_archivo',
        'ruta',
        'mime',
        'tamano_bytes',
        'descripcion',
        'subido_por',
    ];

    public function rts()
    {
        return $this->belongsTo(CumplimientoRts::class, 'rts_id');
    }

    public function subidoPor()
    {
        return $this->belongsTo(User::class, 'subido_por');
    }
}
