<?php

namespace App\Http\Controllers;

use App\Http\Requests\ActivosFijos\EjecutarDepreciacionRequest;
use App\Http\Requests\ActivosFijos\GuardarActivoFijoRequest;
use App\Http\Requests\ActivosFijos\GuardarCategoriaAfRequest;
use App\Http\Requests\ActivosFijos\RegistrarMovimientoAfRequest;
use App\Models\ActivosFijos\AfActivo;
use App\Models\ActivosFijos\AfMovimiento;
use App\Models\TbDoc;
use App\Services\ActivosFijos\ActivoFijoService;
use App\Services\ActivosFijos\DepreciacionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class ActivoFijoController extends BaseReporteController
{
    public function __construct(
        private readonly ActivoFijoService $afService,
        private readonly DepreciacionService $depService
    ) {
    }

    // ==================== CATEGORÍAS FISCALES GT ====================

    public function listarCategorias(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->afService->listarCategorias($request->boolean('todas')),
        ]);
    }

    public function guardarCategoria(GuardarCategoriaAfRequest $request): JsonResponse
    {
        try {
            $cat = $this->afService->guardarCategoria($request->validated());
            return response()->json(['success' => true, 'data' => $cat, 'message' => 'Categoría fiscal registrada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarCategoria(GuardarCategoriaAfRequest $request, int $id): JsonResponse
    {
        try {
            $cat = $this->afService->actualizarCategoria($id, $request->validated());
            return response()->json(['success' => true, 'data' => $cat, 'message' => 'Categoría fiscal actualizada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== BANDEJA DE BIENES DEPRECIABLES PENDIENTES ====================

    public function listarBandejaPendientes(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $items = $this->afService->listarBandejaPendientes($sucursalId);

        return response()->json([
            'success' => true,
            'data' => $items,
            'total_pendientes' => $items->count(),
        ]);
    }

    public function descartarPendiente(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['motivo' => 'required|string|min:4|max:255']);
        try {
            $item = $this->afService->descartarPendiente($id, $data['motivo'], Auth::id());
            return response()->json(['success' => true, 'data' => $item, 'message' => 'Registro descartado de la bandeja.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== MAESTRO DE ACTIVOS FIJOS ====================

    public function listarActivos(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $estado = $request->input('estado');

        $items = AfActivo::query()
            ->join('af_categorias', 'af_categorias.id', '=', 'af_activos.af_categoria_id')
            ->leftJoin('sucursales', 'sucursales.id', '=', 'af_activos.sucursal_id')
            ->leftJoin('proveedores', 'proveedores.id', '=', 'af_activos.proveedor_id')
            ->select(
                'af_activos.*',
                'af_categorias.nombre as categoria_nombre',
                'af_categorias.porcentaje_depreciacion_anual',
                'sucursales.nombre as sucursal_nombre',
                'proveedores.razon_social as proveedor_nombre'
            )
            ->when($sucursalId, fn ($q) => $q->where('af_activos.sucursal_id', $sucursalId))
            ->when($estado && $estado !== 'todos', fn ($q) => $q->where('af_activos.estado', $estado))
            ->orderByDesc('af_activos.id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarActivo(GuardarActivoFijoRequest $request): JsonResponse
    {
        try {
            $sucursalId = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
            $activo = $this->afService->crearActivo($request->validated(), $request->file('foto'), $sucursalId);

            return response()->json([
                'success' => true,
                'id' => $activo->id,
                'codigo_inventario' => $activo->codigo_inventario,
                'data' => $activo,
                'message' => 'Activo fijo registrado correctamente.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarActivo(GuardarActivoFijoRequest $request, int $id): JsonResponse
    {
        try {
            $activo = $this->afService->actualizarActivo($id, $request->validated(), $request->file('foto'));
            return response()->json([
                'success' => true,
                'data' => $activo,
                'message' => 'Activo fijo actualizado.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function plantillaExcel(Request $request)
    {
        $headers = ['categoria', 'nombre', 'descripcion', 'marca', 'modelo', 'serie', 'ubicacion', 'responsable', 'fecha_adquisicion', 'costo_adquisicion', 'valor_residual'];
        $rows = [
            ['AF-COM', 'Laptop Gerencia', 'Equipo portátil', 'Dell', 'Latitude 5440', 'SN-001', 'Oficina Central', 'Juan Pérez', now()->toDateString(), 8500.00, 500.00],
        ];

        return $this->descargarExcelInstitucional(
            $request,
            'Plantilla AF',
            'PLANTILLA DE CARGA MASIVA DE ACTIVOS FIJOS',
            'Use prefijo de categoría (AF-EDI, AF-MOB, AF-MAQ, AF-HER, AF-COM, AF-TER) y fecha YYYY-MM-DD',
            [],
            $headers,
            $rows,
            [],
            'plantilla-activos-fijos.xlsx',
            moneyCols: [9, 10],
            percentCols: [],
            textCols: [0, 5, 8]
        );
    }

    public function importarExcel(Request $request): JsonResponse
    {
        $request->validate(['archivo' => 'required|file|max:5120']);
        try {
            $sucursalId = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
            $res = $this->afService->importarExcel($request->file('archivo'), $sucursalId);

            return response()->json([
                'success' => true,
                'data' => $res,
                'message' => "Se importaron {$res['creados']} activo(s) fijo(s).",
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== 6 MOVIMIENTOS DE CICLO DE VIDA ====================

    public function listarMovimientos(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $items = AfMovimiento::query()
            ->join('af_activos', 'af_activos.id', '=', 'af_movimientos.activo_fijo_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'af_movimientos.diario_id')
            ->select(
                'af_movimientos.*',
                'af_activos.codigo_inventario',
                'af_activos.nombre as activo_nombre',
                'ctb_diario.numero_comprobante as poliza_numero'
            )
            ->when($sucursalId, fn ($q) => $q->where('af_activos.sucursal_id', $sucursalId))
            ->orderByDesc('af_movimientos.fecha')
            ->orderByDesc('af_movimientos.id')
            ->limit(250)
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarMovimiento(RegistrarMovimientoAfRequest $request, int $id): JsonResponse
    {
        try {
            $mov = $this->afService->registrarMovimiento($id, $request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'data' => $mov,
                'message' => 'Movimiento de activo fijo registrado y contabilizado.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    // ==================== DEPRECIACIÓN POR BLOQUES & PROYECCIÓN 50 AÑOS ====================

    public function ejecutarDepreciacion(EjecutarDepreciacionRequest $request): JsonResponse
    {
        try {
            $d = $request->validated();
            $res = $this->afService->ejecutarDepreciacion(
                (int) $d['anio'],
                (int) $d['mes'],
                $d['bloque'] ?? 'mensual',
                (bool) ($d['solo_vista_previa'] ?? false),
                Auth::id()
            );

            return response()->json(array_merge(['success' => true], $res));
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function proyeccion50(int $id): JsonResponse
    {
        $activo = AfActivo::with('categoria')->findOrFail($id);
        $anios = $this->depService->proyectar50Anios(
            (float) $activo->costo_adquisicion,
            (float) $activo->valor_residual,
            (float) ($activo->categoria?->porcentaje_depreciacion_anual ?? 0),
            (float) $activo->depreciacion_acumulada,
            $activo->fecha_adquisicion,
            now()->year
        );

        return response()->json([
            'success' => true,
            'activo' => [
                'id' => $activo->id,
                'codigo_inventario' => $activo->codigo_inventario,
                'nombre' => $activo->nombre,
                'costo_adquisicion' => (float) $activo->costo_adquisicion,
                'valor_residual' => (float) $activo->valor_residual,
                'porcentaje_anual' => (float) ($activo->categoria?->porcentaje_depreciacion_anual ?? 0),
            ],
            'data' => $anios,
        ]);
    }

    // ==================== 14° REPORTE: TARJETA DE RESPONSABILIDAD PDF (tb_docs) ====================

    public function tarjetaResponsabilidadPdf(Request $request, int $id)
    {
        $activo = AfActivo::with(['categoria', 'proveedor', 'sucursal'])->findOrFail($id);
        $ctx = $this->obtenerContextoInstitucional($activo->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('tarjeta_responsabilidad_af', $activo->sucursal_id);

        $fotoDataUri = null;
        if ($activo->foto_path && Storage::disk('public')->exists($activo->foto_path)) {
            $bytes = Storage::disk('public')->get($activo->foto_path);
            $ext = strtolower(pathinfo($activo->foto_path, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'jpg', 'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                default => 'image/png',
            };
            $fotoDataUri = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }

        $pdf = Pdf::loadView('reportes.activos-fijos.tarjeta-responsabilidad', [
            'activo' => $activo,
            'ctx' => $ctx,
            'doc' => $doc,
            'fotoDataUri' => $fotoDataUri,
        ])->setPaper('A4', 'portrait');

        $fileName = "tarjeta-af-{$activo->codigo_inventario}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    private function formatoErrorPeriodo(RuntimeException $e): array
    {
        $esCerrado = str_contains(strtoupper($e->getMessage()), 'CERRADO');
        return [
            'success' => false,
            'code' => $esCerrado ? 'PERIODO_CONTABLE_CERRADO' : 'ERROR_ACTIVOS_FIJOS',
            'message' => $e->getMessage(),
        ];
    }
}
