<?php

namespace App\Models\Security;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PermisoDato extends Model
{
    public const TIPO_CATEGORIA_PRENDA = 'categoria_prenda';
    public const TIPO_PLAN_INTERES = 'plan_interes';
    public const TIPO_SUCURSAL = 'sucursal';
    public const TIPO_CUENTA_BANCARIA = 'cuenta_bancaria';
    public const TIPO_ASESOR_VALUADOR = 'asesor_valuador';

    public const TIPOS_VALIDOS = [
        self::TIPO_CATEGORIA_PRENDA,
        self::TIPO_PLAN_INTERES,
        self::TIPO_SUCURSAL,
        self::TIPO_CUENTA_BANCARIA,
        self::TIPO_ASESOR_VALUADOR,
    ];

    protected $table = 'permisos_datos';

    protected $fillable = [
        'user_id',
        'tipo_permiso',
        'recurso_id',
        'created_by',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
