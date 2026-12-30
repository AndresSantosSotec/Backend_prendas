<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PwaInvitacion extends Model
{
    protected $table = 'pwa_invitaciones';

    protected $fillable = [
        'token_hash',
        'token_preview',
        'etiqueta',
        'sucursal_id',
        'creado_por',
        'max_usos',
        'usos_actuales',
        'expira_en',
        'revocado_en',
        'ultimo_uso_en',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'sucursal_id' => 'integer',
        'creado_por' => 'integer',
        'max_usos' => 'integer',
        'usos_actuales' => 'integer',
        'expira_en' => 'datetime',
        'revocado_en' => 'datetime',
        'ultimo_uso_en' => 'datetime',
    ];

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function usosRestantes(): int
    {
        return max(0, (int) $this->max_usos - (int) $this->usos_actuales);
    }

    public function motivoInvalidez(): ?string
    {
        if ($this->revocado_en !== null) {
            return 'Este enlace de instalación fue revocado.';
        }

        if ($this->expira_en !== null && $this->expira_en->isPast()) {
            return 'Este enlace de instalación ha expirado.';
        }

        if ($this->usos_actuales >= $this->max_usos) {
            return 'Este enlace ya alcanzó el límite máximo de instalaciones.';
        }

        return null;
    }

    public function esValida(): bool
    {
        return $this->motivoInvalidez() === null;
    }

    public function estadoCalculado(): string
    {
        if ($this->revocado_en !== null) {
            return 'revocada';
        }
        if ($this->expira_en !== null && $this->expira_en->isPast()) {
            return 'expirada';
        }
        if ($this->usos_actuales >= $this->max_usos) {
            return 'agotada';
        }
        return 'activa';
    }
}
