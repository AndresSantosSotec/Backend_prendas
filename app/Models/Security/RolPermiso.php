<?php

namespace App\Models\Security;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RolPermiso extends Model
{
    protected $table = 'rol_permisos';

    protected $fillable = [
        'role_id',
        'permiso_key',
        'nivel',
    ];

    protected $casts = [
        'role_id' => 'integer',
        'nivel' => 'integer',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}
