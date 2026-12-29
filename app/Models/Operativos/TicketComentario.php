<?php

namespace App\Models\Operativos;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class TicketComentario extends Model
{
    protected $table = 'ticket_comentarios';

    protected $fillable = [
        'ticket_id',
        'user_id',
        'mensaje',
        'adjunto_path',
        'es_interno',
    ];

    protected $casts = [
        'es_interno' => 'boolean',
    ];

    public function ticket()
    {
        return $this->belongsTo(TicketInterno::class, 'ticket_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
