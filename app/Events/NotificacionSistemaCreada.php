<?php

namespace App\Events;

use App\Models\Operativos\NotificacionSistema;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificacionSistemaCreada implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public NotificacionSistema $notificacion)
    {
    }

    public function broadcastOn(): array
    {
        $channels = [];

        if ($this->notificacion->sucursal_id) {
            $channels[] = new PrivateChannel("notificaciones.sucursal.{$this->notificacion->sucursal_id}");
        }

        if ($this->notificacion->user_id) {
            $channels[] = new PrivateChannel("notificaciones.usuario.{$this->notificacion->user_id}");
        }

        if (empty($channels)) {
            $channels[] = new PrivateChannel('notificaciones.global');
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'notificacion.creada';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->notificacion->id,
            'tipo' => $this->notificacion->tipo,
            'titulo' => $this->notificacion->titulo,
            'mensaje' => $this->notificacion->mensaje,
            'modulo' => $this->notificacion->modulo,
            'url_modulo' => $this->notificacion->url_modulo,
            'referencia_id' => $this->notificacion->referencia_id,
            'prioridad' => $this->notificacion->prioridad,
            'sucursal_id' => $this->notificacion->sucursal_id,
            'leida' => (bool) $this->notificacion->leida,
            'created_at' => $this->notificacion->created_at?->toISOString(),
        ];
    }
}
