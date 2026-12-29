<?php

namespace App\Http\Controllers;

use App\Http\Requests\Compras\AbonarCxPRequest;
use App\Http\Requests\Compras\AnularCompraOperativaRequest;
use App\Http\Requests\Compras\AnularDteFelRequest;
use App\Http\Requests\Compras\EmitirNotaCreditoFelRequest;
use App\Http\Requests\Compras\GuardarProveedorRequest;
use App\Http\Requests\Compras\ImportarXmlCompraRequest;
use App\Http\Requests\Compras\RegistrarCompraOperativaRequest;
use App\Http\Requests\Compras\RegistrarRetencionRequest;
use App\Models\Compras\CompraOperativa;
use App\Models\Compras\FelNotaCredito;
use App\Models\Compras\RetencionFiscal;
use App\Models\TbDoc;
use App\Models\Venta;
use App\Services\Compras\ComprasOperativasService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class ComprasOperativasController extends BaseReporteController
{
    public function __construct(
        private readonly ComprasOperativasService $comprasService
    ) {
    }

    // ==================== 1. PROVEEDORES AUTÓNOMOS ====================

    public function listarProveedores(Request $request): JsonResponse
    {
        $buscar = (string) $request->input('buscar', '');
        $soloActivos = $request->has('activos') ? $request->boolean('activos') : null;

        return response()->json([
            'success' => true,
            'data' => $this->comprasService->listarProveedores($buscar, $soloActivos),
        ]);
    }

    public function guardarProveedor(GuardarProveedorRequest $request): JsonResponse
    {
        $proveedor = $this->comprasService->guardarProveedor($request->validated());

        return response()->json([
            'success' => true,
            'id' => $proveedor->id,
            'data' => $proveedor,
            'message' => 'Proveedor registrado correctamente.',
        ], 201);
    }

    public function actualizarProveedor(GuardarProveedorRequest $request, int $id): JsonResponse
    {
        $proveedor = $this->comprasService->actualizarProveedor($id, $request->validated());

        return response()->json([
            'success' => true,
            'data' => $proveedor,
            'message' => 'Proveedor actualizado correctamente.',
        ]);
    }

    public function toggleProveedor(int $id): JsonResponse
    {
        $proveedor = $this->comprasService->toggleProveedor($id);

        return response()->json([
            'success' => true,
            'data' => $proveedor,
            'message' => $proveedor->activo ? 'Proveedor activado.' : 'Proveedor desactivado.',
        ]);
    }

    // ==================== 2. COMPRAS OPERATIVAS & XML ====================

    public function listarComprasOperativas(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $estado = $request->input('estado');

        $items = CompraOperativa::query()
            ->join('proveedores', 'proveedores.id', '=', 'compras_operativas.proveedor_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'compras_operativas.diario_id')
            ->select(
                'compras_operativas.*',
                'proveedores.nit as proveedor_nit',
                'proveedores.razon_social as proveedor_nombre',
                'ctb_diario.numero_comprobante as poliza_numero'
            )
            ->when($sucursalId, fn ($q) => $q->where('compras_operativas.sucursal_id', $sucursalId))
            ->when($estado && $estado !== 'todos', fn ($q) => $q->where('compras_operativas.estado', $estado))
            ->with('detalles')
            ->orderByDesc('compras_operativas.fecha_factura')
            ->orderByDesc('compras_operativas.id')
            ->limit(250)
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function importarXml(ImportarXmlCompraRequest $request): JsonResponse
    {
        try {
            $xmlContent = $request->hasFile('xml_file')
                ? (string) file_get_contents($request->file('xml_file')->getRealPath())
                : (string) $request->input('xml_content', '');

            $datos = $this->comprasService->parsearXmlFel($xmlContent);

            return response()->json([
                'success' => true,
                'data' => $datos,
                'message' => 'XML FEL procesado correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function registrarCompraOperativa(RegistrarCompraOperativaRequest $request): JsonResponse
    {
        try {
            $sucursalId = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
            $compra = $this->comprasService->registrarCompraOperativa($request->validated(), $sucursalId, Auth::id());

            return response()->json([
                'success' => true,
                'id' => $compra->id,
                'data' => $compra,
                'message' => 'Factura operativa registrada y contabilizada.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function anularCompraOperativa(AnularCompraOperativaRequest $request, int $id): JsonResponse
    {
        try {
            $compra = $this->comprasService->anularCompraOperativa($id, $request->validated('motivo'), Auth::id());

            return response()->json([
                'success' => true,
                'data' => $compra,
                'message' => 'Factura operativa anulada y póliza inversa generada.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    // ==================== 3. CUENTAS POR PAGAR (CxP) ====================

    public function abonarCxP(AbonarCxPRequest $request, int $id): JsonResponse
    {
        try {
            $abono = $this->comprasService->abonarCxP($id, $request->validated(), Auth::id());

            return response()->json([
                'success' => true,
                'id' => $abono->id,
                'data' => $abono,
                'message' => 'Abono a Cuenta por Pagar registrado y contabilizado.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function antiguedadCxP(Request $request, string $formato = 'json')
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $hoy = Carbon::now()->startOfDay();

        $rows = DB::table('compras_operativas')
            ->join('proveedores', 'proveedores.id', '=', 'compras_operativas.proveedor_id')
            ->select('compras_operativas.*', 'proveedores.nit', 'proveedores.razon_social')
            ->when($sucursalId, fn ($q) => $q->where('compras_operativas.sucursal_id', $sucursalId))
            ->whereIn('compras_operativas.estado', ['PENDIENTE', 'PARCIAL'])
            ->where('compras_operativas.saldo_pendiente', '>', 0)
            ->orderBy('compras_operativas.fecha_vencimiento')
            ->get();

        $items = $rows->map(function ($r) use ($hoy) {
            $venc = Carbon::parse($r->fecha_vencimiento ?? $r->fecha_factura)->startOfDay();
            $dias = $hoy->gt($venc) ? (int) $venc->diffInDays($hoy) : 0;
            $tramo = match (true) {
                $dias <= 30 => '0-30 días',
                $dias <= 60 => '31-60 días',
                $dias <= 90 => '61-90 días',
                default => '+90 días',
            };
            return [
                'id' => $r->id,
                'nit' => (string) $r->nit,
                'proveedor' => (string) $r->razon_social,
                'factura' => trim(($r->serie ? $r->serie . '-' : '') . $r->numero_factura),
                'fecha_factura' => Carbon::parse($r->fecha_factura)->format('d/m/Y'),
                'fecha_vencimiento' => $venc->format('d/m/Y'),
                'dias_atraso' => $dias,
                'tramo' => $tramo,
                'total' => round((float) $r->total, 2),
                'saldo_pendiente' => round((float) $r->saldo_pendiente, 2),
            ];
        })->values()->all();

        $totalPend = round(array_sum(array_column($items, 'saldo_pendiente')), 2);
        if ($formato === 'json') {
            return response()->json([
                'success' => true,
                'data' => $items,
                'estadisticas' => ['facturas' => count($items), 'saldo_total' => $totalPend],
            ]);
        }

        $headers = ['NIT', 'Proveedor', 'Factura', 'F. Emisión', 'Vencimiento', 'Días', 'Tramo', 'Total', 'Saldo Pendiente'];
        if ($formato === 'pdf') {
            $pdfRows = array_map(fn ($i) => [
                $i['nit'],
                $i['proveedor'],
                $i['factura'],
                $i['fecha_factura'],
                $i['fecha_vencimiento'],
                $i['dias_atraso'] . 'd',
                $i['tramo'],
                'Q ' . number_format($i['total'], 2),
                'Q ' . number_format($i['saldo_pendiente'], 2),
            ], $items);

            return $this->renderPdfInstitucional(
                $request,
                'Antigüedad de Saldos — Cuentas por Pagar (CxP)',
                'Corte al ' . now()->format('d/m/Y'),
                ['Facturas' => count($items), 'Total por Pagar' => 'Q ' . number_format($totalPend, 2)],
                $headers,
                $pdfRows,
                'antiguedad-cxp-' . now()->format('Y-m-d') . '.pdf',
                [5, 7, 8],
                ['TOTALES', count($items) . ' facturas', '', '', '', '', '', '', 'Q ' . number_format($totalPend, 2)]
            );
        }

        $xlsRows = array_map(fn ($i) => [
            $i['nit'],
            $i['proveedor'],
            $i['factura'],
            $i['fecha_factura'],
            $i['fecha_vencimiento'],
            (int) $i['dias_atraso'],
            $i['tramo'],
            (float) $i['total'],
            (float) $i['saldo_pendiente'],
        ], $items);

        return $this->descargarExcelInstitucional(
            $request,
            'Antigüedad CxP',
            'Antigüedad de Saldos — Cuentas por Pagar',
            'Corte al ' . now()->format('d/m/Y'),
            ['Total por Pagar' => $totalPend],
            $headers,
            $xlsRows,
            [['TOTALES', '', '', '', '', '', '', '', $totalPend]],
            'Antiguedad_CxP_' . now()->format('Y-m-d') . '.xlsx',
            [7, 8],
            [],
            [0, 2]
        );
    }

    // ==================== 4. FEL: VENTAS CERTIFICADAS, NCRE Y ANULACIÓN DTE ====================

    public function listarVentasCertificadas(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $ventas = Venta::query()
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->where(fn ($w) => $w->where('certificada', true)->orWhereNotNull('uuid_fel'))
            ->select(
                'id',
                'codigo_venta',
                'cliente_nombre',
                'cliente_nit',
                'serie_factura',
                'numero_factura',
                'uuid_fel',
                'total_final',
                'precio_final',
                'fecha_certificacion',
                'fecha_venta',
                'fel_anulada',
                'fel_motivo_anulacion',
                'fel_anulacion_pdf_path',
                'fel_anulado_en'
            )
            ->orderByDesc('id')
            ->limit(150)
            ->get();

        return response()->json(['success' => true, 'data' => $ventas]);
    }

    public function listarNotasCreditoFel(): JsonResponse
    {
        $items = FelNotaCredito::query()
            ->leftJoin('ventas', 'ventas.id', '=', 'fel_notas_credito.venta_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'fel_notas_credito.diario_id')
            ->select(
                'fel_notas_credito.*',
                'ventas.codigo_venta',
                'ventas.cliente_nombre',
                'ventas.cliente_nit',
                'ctb_diario.numero_comprobante as poliza_numero'
            )
            ->orderByDesc('fel_notas_credito.fecha_emision')
            ->orderByDesc('fel_notas_credito.id')
            ->limit(200)
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    private function authorizeFiscal(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'No autenticado.'], 401);
        }

        $rol = strtolower((string) ($user->rol ?? $user->role ?? ''));
        $rolesPermitidos = ['superadmin', 'administrador', 'admin', 'contador', 'gerente'];
        $permitido = in_array($rol, $rolesPermitidos, true)
            || ($user->hasPermission('compras_operativas', 'crear')
                || $user->hasPermission('ventas', 'anular')
                || $user->hasPermission('contabilidad', 'crear'));

        if (!$permitido) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para ejecutar operaciones fiscales FEL o retenciones.',
            ], 403);
        }

        return null;
    }

    public function registrarNotaCreditoFel(EmitirNotaCreditoFelRequest $request): JsonResponse
    {
        if ($denied = $this->authorizeFiscal($request)) {
            return $denied;
        }
        try {
            $ncre = $this->comprasService->emitirNotaCreditoFel($request->validated(), Auth::id());

            return response()->json([
                'success' => true,
                'id' => $ncre->id,
                'data' => $ncre,
                'message' => "Nota de Crédito FEL (NCRE) {$ncre->estado}.",
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function certificarNotaCreditoPorVenta(EmitirNotaCreditoFelRequest $request, int $ventaId): JsonResponse
    {
        if ($denied = $this->authorizeFiscal($request)) {
            return $denied;
        }
        try {
            $data = $request->validated();
            $data['venta_id'] = $ventaId;
            $data['certificar_ahora'] = true;
            $ncre = $this->comprasService->emitirNotaCreditoFel($data, Auth::id());

            return response()->json([
                'success' => true,
                'id' => $ncre->id,
                'data' => $ncre,
                'message' => "Nota de Crédito FEL (NCRE) {$ncre->estado}.",
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function notaCreditoPdf(Request $request, int $id)
    {
        $ncre = FelNotaCredito::with('venta')->findOrFail($id);
        $venta = $ncre->venta;

        if ($ncre->pdf_path && Storage::disk('public')->exists($ncre->pdf_path)) {
            $content = Storage::disk('public')->get($ncre->pdf_path);
            return response($content, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => ($request->boolean('inline') ? 'inline' : 'attachment') . '; filename="ncre-' . $ncre->id . '.pdf"',
            ]);
        }

        $ctx = $this->obtenerContextoInstitucional($venta?->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('nota_credito_fel', $venta?->sucursal_id);

        $pdf = Pdf::loadView('reportes.compras.nota-credito-fel', [
            'ncre' => $ncre,
            'venta' => $venta,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $fileName = 'nota-credito-' . ($ncre->numero_ncre ?: $ncre->id) . '.pdf';
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    public function anularDteFactura(AnularDteFelRequest $request, int $ventaId): JsonResponse
    {
        if ($denied = $this->authorizeFiscal($request)) {
            return $denied;
        }
        try {
            $venta = $this->comprasService->anularDteVenta($ventaId, $request->validated('motivo'), Auth::id());

            return response()->json([
                'success' => true,
                'data' => $venta,
                'message' => 'DTE anulado formalmente y evidencia XML/PDF registrada.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Error al anular DTE: ' . $e->getMessage()], 422);
        }
    }

    // ==================== 5. RETENCIONES FISCALES (ISR / IVA) ====================

    public function listarRetenciones(Request $request): JsonResponse
    {
        $tipo = $request->input('tipo');
        $items = $this->obtenerRetencionesQuery($request, $tipo)->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarRetencion(RegistrarRetencionRequest $request): JsonResponse
    {
        if ($denied = $this->authorizeFiscal($request)) {
            return $denied;
        }
        try {
            $sucursalId = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
            $ret = $this->comprasService->registrarRetencion($request->validated(), $sucursalId, Auth::id());

            return response()->json([
                'success' => true,
                'id' => $ret->id,
                'monto' => (float) $ret->monto,
                'data' => $ret,
                'message' => 'Retención fiscal registrada y contabilizada.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function exportarRetenciones(Request $request, string $formato)
    {
        $tipo = $request->input('tipo');
        $rows = $this->obtenerRetencionesQuery($request, $tipo)->get();
        $totalBase = round((float) $rows->sum('base'), 2);
        $totalMonto = round((float) $rows->sum('monto'), 2);

        $headers = ['Fecha', 'Tipo', 'Sentido', 'Constancia', 'NIT Proveedor', 'Proveedor', 'Base', '%', 'Monto Retenido'];
        if ($formato === 'pdf') {
            $pdfRows = $rows->map(fn ($r) => [
                Carbon::parse($r->fecha)->format('d/m/Y'),
                $r->tipo,
                $r->sentido,
                (string) $r->numero_constancia,
                (string) ($r->proveedor_nit ?? 'N/A'),
                (string) ($r->proveedor_nombre ?? 'N/A'),
                'Q ' . number_format((float) $r->base, 2),
                number_format((float) $r->porcentaje, 2) . '%',
                'Q ' . number_format((float) $r->monto, 2),
            ])->values()->all();

            return $this->renderPdfInstitucional(
                $request,
                'Reporte de Retenciones Fiscales (ISR / IVA)',
                'Generado el ' . now()->format('d/m/Y H:i'),
                [
                    'Constancias' => $rows->count(),
                    'Total Base' => 'Q ' . number_format($totalBase, 2),
                    'Total Retenido' => 'Q ' . number_format($totalMonto, 2),
                ],
                $headers,
                $pdfRows,
                'retenciones-fiscales-' . now()->format('Y-m-d') . '.pdf',
                [6, 7, 8],
                ['TOTALES', '', '', $rows->count() . ' reg.', '', '', 'Q ' . number_format($totalBase, 2), '', 'Q ' . number_format($totalMonto, 2)]
            );
        }

        $xlsRows = $rows->map(fn ($r) => [
            Carbon::parse($r->fecha)->format('d/m/Y'),
            $r->tipo,
            $r->sentido,
            (string) $r->numero_constancia,
            (string) ($r->proveedor_nit ?? ''),
            (string) ($r->proveedor_nombre ?? ''),
            round((float) $r->base, 2),
            round((float) $r->porcentaje, 2) / 100,
            round((float) $r->monto, 2),
        ])->values()->all();

        return $this->descargarExcelInstitucional(
            $request,
            'Retenciones',
            'Reporte de Retenciones Fiscales (ISR / IVA)',
            'Generado el ' . now()->format('d/m/Y'),
            ['Total Retenido' => $totalMonto],
            $headers,
            $xlsRows,
            [['TOTALES', '', '', '', '', '', $totalBase, '', $totalMonto]],
            'Retenciones_Fiscales_' . now()->format('Y-m-d') . '.xlsx',
            moneyCols: [6, 8],
            percentCols: [7],
            textCols: [3, 4]
        );
    }

    private function obtenerRetencionesQuery(Request $request, ?string $tipo)
    {
        $sucursalId = $this->resolverSucursalPermitida($request);

        return RetencionFiscal::query()
            ->leftJoin('proveedores', 'proveedores.id', '=', 'retenciones_fiscales.proveedor_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'retenciones_fiscales.diario_id')
            ->select(
                'retenciones_fiscales.*',
                'proveedores.nit as proveedor_nit',
                'proveedores.razon_social as proveedor_nombre',
                'ctb_diario.numero_comprobante as poliza_numero'
            )
            ->when($sucursalId, fn ($q) => $q->where('retenciones_fiscales.sucursal_id', $sucursalId))
            ->when($tipo && $tipo !== 'todos', fn ($q) => $q->where('retenciones_fiscales.tipo', $tipo))
            ->orderByDesc('retenciones_fiscales.fecha')
            ->orderByDesc('retenciones_fiscales.id')
            ->limit(300);
    }

    private function formatoErrorPeriodo(RuntimeException $e): array
    {
        $esCerrado = str_contains(strtoupper($e->getMessage()), 'CERRADO');
        return [
            'success' => false,
            'code' => $esCerrado ? 'PERIODO_CONTABLE_CERRADO' : 'ERROR_COMPRAS',
            'message' => $e->getMessage(),
        ];
    }
}
