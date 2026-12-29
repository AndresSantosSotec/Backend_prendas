<?php

namespace App\Models\Operativos;

use App\Models\Cliente;
use Illuminate\Database\Eloquent\Model;

class ClienteBiometria extends Model
{
    protected $table = 'cliente_biometrias';

    protected $fillable = [
        'cliente_id',
        'dedo',
        'template_hash',
        'template_cifrado',
        'algoritmo',
        'dispositivo',
        'registrado_por',
        'activo',
        'ultima_verificacion_en',
    ];

    protected $hidden = [
        'template_cifrado',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'ultima_verificacion_en' => 'datetime',
    ];

    public function cliente()
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }
}
