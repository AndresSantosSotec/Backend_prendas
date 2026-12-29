<?php

namespace App\Services\Operativos;

use App\Models\Operativos\TicketComentario;
use App\Models\Operativos\TicketInterno;
use App\Services\AuditoriaService;
use App\Services\NotificacionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class TicketInternoService
{
    private const TRANSICIONES = [
        'ABIERTO' => ['EN_PROCESO', 'RESUELTO', 'CERRADO'],
        'EN_PROCESO' => ['RESUELTO', 'CERRADO', 'ABIERTO'],
        'RESUELTO' => ['CERRADO', 'EN_PROCESO'],
        'CERRADO' => ['EN_PROCESO'],
    ];

    public function __construct(private readonly NotificacionService $notificacionService)
    {
    }

    public function listar(array $filtros = [])
    {
        return TicketInterno::with(['sucursal:id,nombre', 'creador:id,name', 'asignado:id,name'])
            ->withCount('comentarios')
            ->when(!empty($filtros['estado']) && $filtros['estado'] !== 'TODOS', fn ($q) => $q->where('estado', strtoupper($filtros['estado'])))
            ->when(!empty($filtros['prioridad']) && $filtros['prioridad'] !== 'TODAS', fn ($q) => $q->where('prioridad', strtoupper($filtros['prioridad'])))
            ->when(!empty($filtros['sucursal_id']), fn ($q) => $q->where('sucursal_id', (int) $filtros['sucursal_id']))
            ->when(!empty($filtros['asignado_a']), fn ($q) => $q->where('asignado_a', (int) $filtros['asignado_a']))
            ->when(!empty($filtros['busqueda']), function ($q) use ($filtros) {
                $b = trim((string) $filtros['busqueda']);
                $q->where(fn ($s) => $s->where('codigo', 'like', "%{$b}%")->orWhere('asunto', 'like', "%{$b}%"));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
    }

    public function detalle(int $id): TicketInterno
    {
        return TicketInterno::with([
            'sucursal:id,nombre',
            'creador:id,name,email',
            'asignado:id,name,email',
            'comentarios.usuario:id,name',
        ])->findOrFail($id);
    }

    public function crear(array $data, ?int $userId = null): TicketInterno
    {
        $userId = $userId ?? Auth::id() ?? 1;
        $seq = TicketInterno::count() + 1;
        $codigo = 'TKT-' . now()->format('Ymd') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (TicketInterno::where('codigo', $codigo)->exists()) {
            $seq++;
            $codigo = 'TKT-' . now()->format('Ymd') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $ticket = TicketInterno::create([
            'codigo' => $codigo,
            'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
            'creado_por' => $userId,
            'asignado_a' => !empty($data['asignado_a']) ? (int) $data['asignado_a'] : null,
            'categoria' => strtoupper(trim((string) ($data['categoria'] ?? 'SOPORTE'))),
            'prioridad' => strtoupper(trim((string) ($data['prioridad'] ?? 'MEDIA'))),
            'estado' => 'ABIERTO',
            'asunto' => trim((string) $data['asunto']),
            'descripcion' => trim((string) $data['descripcion']),
        ]);

        AuditoriaService::log(
            modulo: 'tickets',
            accion: 'crear',
            tabla: 'tickets_internos',
            registroId: (string) $ticket->id,
            datosNuevos: $ticket->toArray(),
            descripcion: "Ticket interno {$ticket->codigo} creado: {$ticket->asunto}"
        );

        try {
            $this->notificacionService->notificar([
                'user_id' => $ticket->asignado_a,
                'rol_destino' => $ticket->asignado_a ? null : 'administrador',
                'sucursal_id' => $ticket->sucursal_id,
                'tipo' => 'TICKET',
                'titulo' => "Nuevo ticket {$ticket->codigo} ({$ticket->prioridad})",
                'mensaje' => $ticket->asunto,
                'modulo' => 'tickets',
                'referencia_id' => $ticket->id,
                'prioridad' => $ticket->prioridad === 'URGENTE' ? 'alta' : 'normal',
            ]);
        } catch (\Throwable) {
        }

        return $ticket->load(['sucursal:id,nombre', 'creador:id,name', 'asignado:id,name']);
    }

    public function asignar(int $id, ?int $asignadoA): TicketInterno
    {
        $ticket = TicketInterno::findOrFail($id);
        $anteriores = $ticket->toArray();
        $ticket->asignado_a = $asignadoA;
        if ($asignadoA && $ticket->estado === 'ABIERTO') {
            $ticket->estado = 'EN_PROCESO';
        }
        $ticket->save();

        AuditoriaService::log(
            modulo: 'tickets',
            accion: 'asignar',
            tabla: 'tickets_internos',
            registroId: (string) $ticket->id,
            datosAnteriores: $anteriores,
            datosNuevos: $ticket->toArray(),
            descripcion: "Ticket {$ticket->codigo} asignado"
        );

        if ($asignadoA) {
            try {
                $this->notificacionService->notificar([
                    'user_id' => $asignadoA,
                    'sucursal_id' => $ticket->sucursal_id,
                    'tipo' => 'TICKET',
                    'titulo' => "Ticket asignado: {$ticket->codigo}",
                    'mensaje' => $ticket->asunto,
                    'modulo' => 'tickets',
                    'referencia_id' => $ticket->id,
                    'prioridad' => 'normal',
                ]);
            } catch (\Throwable) {
            }
        }

        return $this->detalle($ticket->id);
    }

    public function cambiarEstado(int $id, string $nuevoEstado, ?string $resolucion = null): TicketInterno
    {
        $ticket = TicketInterno::findOrFail($id);
        $nuevo = strtoupper(trim($nuevoEstado));
        $actual = $ticket->estado;

        if ($nuevo !== $actual) {
            $permitidos = self::TRANSICIONES[$actual] ?? [];
            if (!in_array($nuevo, $permitidos, true)) {
                throw new InvalidArgumentException("No se puede pasar el ticket de {$actual} a {$nuevo}.");
            }
        }

        $anteriores = $ticket->toArray();
        $ticket->estado = $nuevo;
        if ($resolucion !== null && trim($resolucion) !== '') {
            $ticket->resolucion = trim($resolucion);
        }
        if ($nuevo === 'CERRADO') {
            $ticket->cerrado_en = now();
        } elseif ($nuevo === 'EN_PROCESO' && $actual === 'CERRADO') {
            $ticket->cerrado_en = null;
        }
        $ticket->save();

        AuditoriaService::log(
            modulo: 'tickets',
            accion: 'cambiar_estado',
            tabla: 'tickets_internos',
            registroId: (string) $ticket->id,
            datosAnteriores: $anteriores,
            datosNuevos: $ticket->toArray(),
            descripcion: "Ticket {$ticket->codigo}: {$actual} -> {$nuevo}"
        );

        try {
            $this->notificacionService->notificar([
                'user_id' => $ticket->creado_por,
                'sucursal_id' => $ticket->sucursal_id,
                'tipo' => 'TICKET',
                'titulo' => "Ticket {$ticket->codigo} -> {$nuevo}",
                'mensaje' => $resolucion ? mb_substr($resolucion, 0, 140) : $ticket->asunto,
                'modulo' => 'tickets',
                'referencia_id' => $ticket->id,
                'prioridad' => 'normal',
            ]);
        } catch (\Throwable) {
        }

        return $this->detalle($ticket->id);
    }

    public function agregarComentario(
        int $ticketId,
        string $mensaje,
        ?UploadedFile $adjunto = null,
        bool $esInterno = false,
        ?int $userId = null
    ): TicketComentario {
        $ticket = TicketInterno::findOrFail($ticketId);
        $userId = $userId ?? Auth::id() ?? 1;

        $adjuntoPath = null;
        if ($adjunto) {
            $adjuntoPath = $adjunto->store('tickets', 'public');
        }

        $comentario = TicketComentario::create([
            'ticket_id' => $ticket->id,
            'user_id' => $userId,
            'mensaje' => trim($mensaje),
            'adjunto_path' => $adjuntoPath,
            'es_interno' => $esInterno,
        ]);

        if ($ticket->estado === 'ABIERTO' && $userId !== $ticket->creado_por) {
            $ticket->estado = 'EN_PROCESO';
            $ticket->save();
        }

        try {
            $destinatario = $userId === $ticket->creado_por ? $ticket->asignado_a : $ticket->creado_por;
            $this->notificacionService->notificar([
                'user_id' => $destinatario,
                'rol_destino' => $destinatario ? null : 'administrador',
                'sucursal_id' => $ticket->sucursal_id,
                'tipo' => 'TICKET',
                'titulo' => "Nuevo comentario en {$ticket->codigo}",
                'mensaje' => mb_substr(trim($mensaje), 0, 140),
                'modulo' => 'tickets',
                'referencia_id' => $ticket->id,
                'prioridad' => 'normal',
            ]);
        } catch (\Throwable) {
        }

        return $comentario->load('usuario:id,name');
    }
}
