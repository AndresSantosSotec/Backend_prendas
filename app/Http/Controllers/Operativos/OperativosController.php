<?php

namespace App\Http\Controllers\Operativos;

use App\Http\Controllers\BaseReporteController;
use App\Http\Requests\Operativos\ActualizarEstadoTicketRequest;
use App\Http\Requests\Operativos\GuardarBiometriaRequest;
use App\Http\Requests\Operativos\GuardarMetaMensualRequest;
use App\Http\Requests\Operativos\GuardarTicketRequest;
use App\Http\Requests\Operativos\ReestructurarPlanRequest;
use App\Services\NotificacionService;
use App\Services\Operativos\BiometriaService;
use App\Services\Operativos\DesembolsoMixtoService;
use App\Services\Operativos\MetasKpiService;
use App\Services\Operativos\ReestructuracionPlanService;
use App\Services\Operativos\TicketInternoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

class OperativosController extends BaseReporteController
{
    public function __construct(
        private readonly DesembolsoMixtoService $desembolsoMixtoService,
        private readonly ReestructuracionPlanService $reestructuracionService,
        private readonly NotificacionService $notificacionService,
        private readonly MetasKpiService $metasService,
        private readonly TicketInternoService $ticketService,
        private readonly BiometriaService $biometriaService
    ) {
    }

    // ==================== 6.1 MEDIOS DE DESEMBOLSO ====================

    public function listarMediosDesembolso(int $creditoId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->desembolsoMixtoService->listarMedios($creditoId),
        ]);
    }

    // ==================== 6.2 REESTRUCTURACIÓN MANUAL DE PLAN ====================

    public function reestructurarPlan(ReestructurarPlanRequest $request, int $creditoId): JsonResponse
    {
        try {
            $res = $this->reestructuracionService->reestructurar($creditoId, $request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'message' => 'Plan de pagos reestructurado exitosamente.',
                'data' => $res,
            ], 201);
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($e instanceof \PDOException) {
                throw $e;
            }
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function historialReestructuraciones(int $creditoId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->reestructuracionService->historial($creditoId),
        ]);
    }

    // ==================== 6.3 NOTIFICACIONES EN TIEMPO REAL ====================

    public function listarNotificaciones(Request $request): JsonResponse
    {
        $soloNoLeidas = $request->has('solo_no_leidas') ? $request->boolean('solo_no_leidas') : null;
        $limit = (int) ($request->input('limit') ?: 40);
        $res = $this->notificacionService->listarParaUsuario(Auth::user(), $soloNoLeidas, $limit);

        return response()->json(array_merge(['success' => true], $res));
    }

    public function marcarNotificacionLeida(int $id): JsonResponse
    {
        $ok = $this->notificacionService->marcarLeida($id, Auth::user());
        return response()->json(['success' => $ok], $ok ? 200 : 404);
    }

    public function marcarTodasNotificacionesLeidas(): JsonResponse
    {
        $count = $this->notificacionService->marcarTodasLeidas(Auth::user());
        return response()->json(['success' => true, 'marcadas' => $count]);
    }

    public function eliminarNotificacion(int $id): JsonResponse
    {
        $ok = $this->notificacionService->eliminarParaUsuario($id, Auth::user());
        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Notificación eliminada.' : 'Notificación no encontrada.',
        ], $ok ? 200 : 404);
    }

    public function eliminarNotificacionesBandeja(): JsonResponse
    {
        $count = $this->notificacionService->eliminarBandejaParaUsuario(Auth::user());
        return response()->json(['success' => true, 'eliminadas' => $count]);
    }

    // ==================== 6.4 KPIs Y METAS MENSUALES ====================

    public function listarMetas(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $mes = (int) ($request->input('mes') ?: now()->month);
        $sucursalId = $this->resolverSucursalPermitida($request);
        $userId = $request->filled('user_id') ? (int) $request->input('user_id') : null;

        $resultado = $this->metasService->listarConAvance($anio, $mes, $sucursalId, $userId);
        return response()->json(array_merge(['success' => true], $resultado));
    }

    public function listarUsuariosMetas(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $usuarios = $this->metasService->listarUsuarios($sucursalId, Auth::user()?->rol);

        return response()->json([
            'success' => true,
            'data' => $usuarios,
        ]);
    }

    public function guardarMeta(GuardarMetaMensualRequest $request): JsonResponse
    {
        $meta = $this->metasService->guardar($request->validated(), Auth::id());
        return response()->json([
            'success' => true,
            'message' => 'Meta mensual guardada correctamente.',
            'data' => $meta,
        ], 201);
    }

    public function actualizarMeta(GuardarMetaMensualRequest $request, int $id): JsonResponse
    {
        $meta = $this->metasService->actualizar($id, $request->validated());
        return response()->json([
            'success' => true,
            'message' => 'Meta mensual actualizada correctamente.',
            'data' => $meta,
        ]);
    }

    public function eliminarMeta(int $id): JsonResponse
    {
        $this->metasService->eliminar($id);
        return response()->json([
            'success' => true,
            'message' => 'Meta mensual eliminada.',
        ]);
    }

    public function reporteMetas(Request $request, string $formato)
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $mes = (int) ($request->input('mes') ?: now()->month);
        $sucursalId = $this->resolverSucursalPermitida($request);
        $userId = $request->filled('user_id') ? (int) $request->input('user_id') : null;

        $resultado = $this->metasService->listarConAvance($anio, $mes, $sucursalId, $userId);
        $ctx = $this->obtenerContextoInstitucional($sucursalId);

        if ($formato === 'pdf') {
            $pdf = Pdf::loadView('reportes.operativos.metas-mensuales', [
                'resultado' => $resultado,
                'anio' => $anio,
                'mes' => $mes,
                'ctx' => $ctx,
            ])->setPaper('A4', 'landscape');

            $fileName = "metas_kpi_{$anio}_" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT) . '.pdf';
            return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
        }

        $headers = [
            'Sucursal',
            'Ejecutivo / Valuador',
            'Meta Colocación',
            'Real Colocación',
            '% Colocación',
            'Meta Refrendos',
            'Real Refrendos',
            '% Refrendos',
            'Meta Recuperación',
            'Real Recuperación',
            '% Recuperación',
            'Meta Ventas',
            'Real Ventas',
            '% Ventas',
            '% Global',
            'Semáforo',
        ];

        $rows = [];
        foreach ($resultado['data'] as $f) {
            $rows[] = [
                $f['sucursal_nombre'],
                $f['usuario_nombre'],
                $f['meta_colocacion'],
                $f['real_colocacion'],
                $f['pct_colocacion'] / 100,
                $f['meta_refrendos'],
                $f['real_refrendos'],
                $f['pct_refrendos'] / 100,
                $f['meta_recuperacion'],
                $f['real_recuperacion'],
                $f['pct_recuperacion'] / 100,
                $f['meta_ventas'],
                $f['real_ventas'],
                $f['pct_ventas'] / 100,
                $f['pct_global'] / 100,
                $f['semaforo'],
            ];
        }

        $t = $resultado['totales'];
        $summaryRows = [[
            'TOTAL PERÍODO',
            '',
            $t['meta_colocacion'],
            $t['real_colocacion'],
            $t['pct_colocacion'] / 100,
            $t['meta_refrendos'],
            $t['real_refrendos'],
            $t['pct_refrendos'] / 100,
            $t['meta_recuperacion'],
            $t['real_recuperacion'],
            $t['pct_recuperacion'] / 100,
            $t['meta_ventas'],
            $t['real_ventas'],
            $t['pct_ventas'] / 100,
            $t['pct_global'] / 100,
            $t['semaforo'],
        ]];

        return $this->descargarExcelInstitucional(
            request: $request,
            sheetTitle: 'KPIs y Metas',
            titulo: 'KPIs y Metas Mensuales',
            subtitulo: "Período {$mes}/{$anio}",
            kpis: [
                'Colocación Real' => 'Q ' . number_format($t['real_colocacion'], 2),
                'Refrendos Real' => 'Q ' . number_format($t['real_refrendos'], 2),
                'Recuperación Real' => 'Q ' . number_format($t['real_recuperacion'], 2),
                'Ventas Real' => 'Q ' . number_format($t['real_ventas'], 2),
                'Avance Global' => number_format($t['pct_global'], 1) . '%',
            ],
            headers: $headers,
            rows: $rows,
            summaryRows: $summaryRows,
            fileName: "metas_kpi_{$anio}_" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT) . '.xlsx',
            moneyCols: [2, 3, 5, 6, 8, 9, 11, 12],
            percentCols: [4, 7, 10, 13, 14],
            textCols: [0, 1, 15]
        );
    }

    // ==================== 6.5 TICKETS INTERNOS ====================

    public function listarTickets(Request $request): JsonResponse
    {
        $items = $this->ticketService->listar($request->only(['estado', 'prioridad', 'sucursal_id', 'asignado_a', 'busqueda']));
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function verTicket(int $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->ticketService->detalle($id)]);
    }

    public function crearTicket(GuardarTicketRequest $request): JsonResponse
    {
        $ticket = $this->ticketService->crear($request->validated(), Auth::id());
        return response()->json([
            'success' => true,
            'id' => $ticket->id,
            'codigo' => $ticket->codigo,
            'message' => 'Ticket interno creado.',
            'data' => $ticket,
        ], 201);
    }

    public function asignarTicket(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['asignado_a' => 'nullable|integer|exists:users,id']);
        $ticket = $this->ticketService->asignar($id, $data['asignado_a'] ?? null);
        return response()->json(['success' => true, 'message' => 'Ticket asignado.', 'data' => $ticket]);
    }

    public function cambiarEstadoTicket(ActualizarEstadoTicketRequest $request, int $id): JsonResponse
    {
        try {
            $data = $request->validated();
            $ticket = $this->ticketService->cambiarEstado($id, $data['estado'], $data['resolucion'] ?? null);
            return response()->json(['success' => true, 'message' => 'Estado actualizado.', 'data' => $ticket]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function agregarComentarioTicket(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'mensaje' => 'required|string|min:1|max:3000',
            'es_interno' => 'nullable|boolean',
            'adjunto' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,pdf,doc,docx,xlsx,txt',
        ]);

        $comentario = $this->ticketService->agregarComentario(
            ticketId: $id,
            mensaje: $data['mensaje'],
            adjunto: $request->file('adjunto'),
            esInterno: (bool) ($data['es_interno'] ?? false),
            userId: Auth::id()
        );

        return response()->json(['success' => true, 'message' => 'Comentario agregado.', 'data' => $comentario], 201);
    }

    // ==================== 6.6 BIOMETRÍA OPCIONAL ====================

    public function estadoBiometria(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->biometriaService->estado()]);
    }

    public function configurarBiometria(Request $request): JsonResponse
    {
        $user = Auth::user();
        $rol = strtolower((string) ($user?->rol ?? $user?->role ?? ''));
        if (!in_array($rol, ['superadmin', 'administrador'], true)) {
            return response()->json(['success' => false, 'message' => 'No tienes permisos para configurar la biometría.'], 403);
        }

        $data = $request->validate([
            'habilitada' => 'required|boolean',
            'umbral_alto_valor' => 'nullable|numeric|min:0',
            'lector_url' => 'nullable|string|max:255',
        ]);

        $estado = $this->biometriaService->configurar(
            (bool) $data['habilitada'],
            isset($data['umbral_alto_valor']) ? (float) $data['umbral_alto_valor'] : null,
            $data['lector_url'] ?? null
        );

        return response()->json(['success' => true, 'message' => 'Configuración biométrica guardada.', 'data' => $estado]);
    }

    public function listarBiometriasCliente(int $clienteId): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->biometriaService->listarPorCliente($clienteId)]);
    }

    public function enrolarBiometria(GuardarBiometriaRequest $request): JsonResponse
    {
        try {
            $bio = $this->biometriaService->enrolar($request->validated(), Auth::id());
            return response()->json(['success' => true, 'message' => 'Huella enrolada correctamente.', 'data' => $bio], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function verificarBiometria(GuardarBiometriaRequest $request): JsonResponse
    {
        try {
            $res = $this->biometriaService->verificar($request->validated(), Auth::id());
            return response()->json(array_merge(['success' => true], $res));
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
