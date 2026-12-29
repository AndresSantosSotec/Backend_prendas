<?php

namespace App\Models\Operativos;

use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class TicketInterno extends Model
{
    protected $table = 'tickets_internos';

    protected $fillable = [
        'codigo',
        'sucursal_id',
        'creado_por',
        'asignado_a',
        'categoria',
        'prioridad',
        'estado',
        'asunto',
        'descripcion',
        'resolucion',
        'cerrado_en',
    ];

    protected $casts = [
        'cerrado_en' => 'datetime',
    ];

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function creador()
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function asignado()
    {
        return $this->belongsTo(User::class, 'asignado_a');
    }

    public function comentarios()
    {
        return $this->hasMany(TicketComentario::class, 'ticket_id')->orderBy('created_at', 'asc');
    }
}
