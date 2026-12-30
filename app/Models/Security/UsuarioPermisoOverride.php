<?php

namespace App\Models\Security;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UsuarioPermisoOverride extends Model
{
    public const MODO_ALLOW = 'ALLOW';
    public const MODO_DENY = 'DENY';

    protected $table = 'usuario_permisos_override';

    protected $fillable = [
        'user_id',
        'permiso_key',
        'modo',
        'nivel',
        'motivo',
        'autorizado_por',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'nivel' => 'integer',
        'autorizado_por' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }
}
