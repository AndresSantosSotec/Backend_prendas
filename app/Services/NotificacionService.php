<?php

namespace App\Services;

use App\Events\NotificacionSistemaCreada;
use App\Models\Operativos\NotificacionSistema;
use App\Models\Operativos\NotificacionUsuarioEstado;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

class NotificacionService
{
    public function notificar(array $data): NotificacionSistema
    {
        $notificacion = NotificacionSistema::create([
            'user_id' => $data['user_id'] ?? null,
            'rol_destino' => $data['rol_destino'] ?? null,
            'sucursal_id' => $data['sucursal_id'] ?? null,
            'tipo' => strtoupper(trim((string) ($data['tipo'] ?? 'GENERAL'))),
            'titulo' => mb_substr((string) ($data['titulo'] ?? 'Notificación'), 0, 160),
            'mensaje' => (string) ($data['mensaje'] ?? ''),
            'modulo' => $data['modulo'] ?? null,
            'url_modulo' => $data['url_modulo'] ?? ($data['modulo'] ?? null),
            'referencia_id' => $data['referencia_id'] ?? null,
            'prioridad' => $data['prioridad'] ?? 'normal',
            'datos_extra' => $data['datos_extra'] ?? null,
            'leida' => false,
        ]);

        // Broadcasting opcional (Reverb/Pusher/Ably) — nunca bloquea ni falla en fallback por polling
        $driver = (string) config('broadcasting.default', 'null');
        if (in_array($driver, ['reverb', 'pusher', 'ably'], true)) {
            try {
                event(new NotificacionSistemaCreada($notificacion));
            } catch (\Throwable $e) {
                Log::warning('Broadcast de notificación omitido: ' . $e->getMessage());
            }
        }

        return $notificacion;
    }

    public function listarParaUsuario($user, ?bool $soloNoLeidas = null, int $limit = 40): array
    {
        // La bandeja de cada usuario muestra solo lo pendiente.
        // Las leídas o eliminadas quedan ocultas para ese usuario.
        $base = $this->consultaBandejaParaUsuario($user);

        $noLeidas = (clone $base)->count();
        $items = $base->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min(100, $limit)))->get();

        $items = $items->map(function (NotificacionSistema $item) {
            $item->leida = false;
            return $item;
        });

        return [
            'no_leidas' => $noLeidas,
            'data' => $items,
            'broadcast_driver' => in_array(config('broadcasting.default'), ['reverb', 'pusher', 'ably'], true)
                ? config('broadcasting.default')
                : 'polling',
        ];
    }

    public function marcarLeida(int $id, $user): bool
    {
        $notificacion = $this->buscarVisibleParaUsuario($id, $user);
        if (!$notificacion || !$user?->id) {
            return false;
        }

        $this->guardarEstadoUsuario((int) $user->id, $id, [
            'leida' => true,
            'leida_en' => now(),
        ]);

        return true;
    }

    public function marcarTodasLeidas($user): int
    {
        if (!$user?->id) {
            return 0;
        }

        $ids = $this->consultaBandejaParaUsuario($user)->pluck('id');
        $ahora = now();

        foreach ($ids as $id) {
            $this->guardarEstadoUsuario((int) $user->id, (int) $id, [
                'leida' => true,
                'leida_en' => $ahora,
            ]);
        }

        return $ids->count();
    }

    public function eliminarParaUsuario(int $id, $user): bool
    {
        $notificacion = $this->buscarVisibleParaUsuario($id, $user);
        if (!$notificacion || !$user?->id) {
            return false;
        }

        $this->guardarEstadoUsuario((int) $user->id, $id, [
            'leida' => true,
            'leida_en' => now(),
            'eliminada' => true,
            'eliminada_en' => now(),
        ]);

        return true;
    }

    public function eliminarBandejaParaUsuario($user): int
    {
        if (!$user?->id) {
            return 0;
        }

        $ids = $this->consultaBandejaParaUsuario($user)->pluck('id');
        $ahora = now();

        foreach ($ids as $id) {
            $this->guardarEstadoUsuario((int) $user->id, (int) $id, [
                'leida' => true,
                'leida_en' => $ahora,
                'eliminada' => true,
                'eliminada_en' => $ahora,
            ]);
        }

        return $ids->count();
    }

    private function consultaBandejaParaUsuario($user): Builder
    {
        $query = $this->consultaVisibleParaUsuario($user);
        $query->where('leida', false);

        $ocultos = $this->idsOcultasParaUsuario($user);
        if ($ocultos !== []) {
            $query->whereNotIn('id', $ocultos);
        }

        return $query;
    }

    private function consultaVisibleParaUsuario($user): Builder
    {
        $rol = strtolower((string) ($user?->rol ?? $user?->role ?? ''));
        $esSuperAdmin = $rol === 'superadmin';
        $sucursalId = $user?->sucursal_id ?? null;

        $base = NotificacionSistema::query()
            ->where(function ($q) use ($user, $rol) {
                $q->whereNull('user_id');
                if ($user?->id) {
                    $q->orWhere('user_id', $user->id);
                }
                if ($rol !== '') {
                    $q->orWhereRaw('LOWER(rol_destino) = ?', [$rol]);
                }
            });

        if (!$esSuperAdmin && $sucursalId) {
            $base->where(function ($q) use ($sucursalId) {
                $q->whereNull('sucursal_id')->orWhere('sucursal_id', $sucursalId);
            });
        }

        if ($rol !== '') {
            $base->where(function ($q) use ($user, $rol, $esSuperAdmin) {
                $q->whereNull('rol_destino');
                if ($esSuperAdmin) {
                    $q->orWhereNotNull('rol_destino');
                } else {
                    $q->orWhereRaw('LOWER(rol_destino) = ?', [$rol]);
                }
                if ($user?->id) {
                    $q->orWhere('user_id', $user->id);
                }
            });
        }

        return $base;
    }

    private function buscarVisibleParaUsuario(int $id, $user): ?NotificacionSistema
    {
        return $this->consultaVisibleParaUsuario($user)->where('id', $id)->first();
    }

    private function idsOcultasParaUsuario($user): array
    {
        if (!$user?->id) {
            return [];
        }

        return NotificacionUsuarioEstado::query()
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('leida', true)->orWhere('eliminada', true);
            })
            ->pluck('notificacion_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function guardarEstadoUsuario(int $userId, int $notificacionId, array $valores): void
    {
        $estado = NotificacionUsuarioEstado::firstOrNew([
            'notificacion_id' => $notificacionId,
            'user_id' => $userId,
        ]);

        foreach ($valores as $campo => $valor) {
            $estado->{$campo} = $valor;
        }

        $estado->save();
    }
}
