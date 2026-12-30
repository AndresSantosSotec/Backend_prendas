<?php

namespace App\Services\Security;

use App\Models\ConfiguracionSistema;
use App\Models\User;
use App\Services\AuditoriaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ControlAccesoSistemaService
{
    public const DEFAULT_MOTIVO = 'El servicio se encuentra temporalmente suspendido por saldo pendiente. Contacta a soporte para reactivarlo.';

    /**
     * Evalúa el estado de suspensión manual o por vencimiento de fecha.
     *
     * @return array{
     *     suspendido: bool,
     *     manual: bool,
     *     por_vencimiento: bool,
     *     vence_el: ?string,
     *     dias_restantes: ?int,
     *     motivo: string,
     *     contacto: string
     * }
     */
    public function estadoSuspension(): array
    {
        if (!Schema::hasTable('configuraciones_sistema')) {
            return [
                'suspendido' => false,
                'manual' => false,
                'por_vencimiento' => false,
                'vence_el' => null,
                'dias_restantes' => null,
                'motivo' => self::DEFAULT_MOTIVO,
                'contacto' => '',
            ];
        }

        $manual = (bool) ConfiguracionSistema::obtener('sistema_suspendido', false);
        $venceRaw = trim((string) ConfiguracionSistema::obtener('sistema_vence_el', ''));
        $motivo = trim((string) ConfiguracionSistema::obtener('sistema_suspension_motivo', self::DEFAULT_MOTIVO));
        $contacto = trim((string) ConfiguracionSistema::obtener('sistema_suspension_contacto', ''));

        $venceEl = null;
        $porVencimiento = false;
        $diasRestantes = null;

        if ($venceRaw !== '') {
            try {
                $fecha = Carbon::parse($venceRaw)->endOfDay();
                $venceEl = $fecha->toDateString();
                $porVencimiento = $fecha->isPast();
                $diasRestantes = (int) now()->startOfDay()->diffInDays($fecha->copy()->startOfDay(), false);
            } catch (\Throwable) {
                $venceEl = null;
            }
        }

        return [
            'suspendido' => $manual || $porVencimiento,
            'manual' => $manual,
            'por_vencimiento' => $porVencimiento,
            'vence_el' => $venceEl,
            'dias_restantes' => $diasRestantes,
            'motivo' => $motivo !== '' ? $motivo : self::DEFAULT_MOTIVO,
            'contacto' => $contacto,
        ];
    }

    /**
     * Si el usuario temporal ya expiró, lo desactiva, revoca sus tokens Sanctum
     * y (si auto_eliminar_al_expirar está activo) invalida sus credenciales.
     */
    public function procesarExpiracionUsuario(User $user): bool
    {
        if (!$user->estaExpirado()) {
            return false;
        }

        $necesitaActualizar = $user->activo || $user->expirado_en === null;
        $user->tokens()->delete();

        if ($necesitaActualizar) {
            $user->activo = false;
            $user->expirado_en = $user->expirado_en ?? now();

            if ($user->auto_eliminar_al_expirar) {
                $user->password = Hash::make(Str::random(40));
            }

            $user->save();

            AuditoriaService::log(
                modulo: 'seguridad',
                accion: 'expirar_usuario_temporal',
                tabla: 'users',
                registroId: (string) $user->id,
                datosNuevos: [
                    'username' => $user->username,
                    'expira_en' => $user->expira_en?->toISOString(),
                    'credenciales_invalidadas' => (bool) $user->auto_eliminar_al_expirar,
                ],
                descripcion: "Expiración automática del usuario temporal '{$user->username}'",
            );
        }

        return true;
    }

    /**
     * Desactiva en lote todos los usuarios temporales ya vencidos.
     */
    public function expirarTodosLosVencidos(): int
    {
        if (!Schema::hasColumn('users', 'es_temporal') || !Schema::hasColumn('users', 'expira_en')) {
            return 0;
        }

        $vencidos = User::where('es_temporal', true)
            ->whereNotNull('expira_en')
            ->where('expira_en', '<=', now())
            ->where(function ($q) {
                $q->where('activo', true)->orWhereNull('expirado_en');
            })
            ->get();

        $procesados = 0;
        foreach ($vencidos as $user) {
            if ($this->procesarExpiracionUsuario($user)) {
                $procesados++;
            }
        }

        return $procesados;
    }
}
