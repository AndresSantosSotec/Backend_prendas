<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\Cumplimiento\CumplimientoRtsEvidencia;
use App\Models\TbDoc;
use App\Services\Cumplimiento\CumplimientoIveAmpliadoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class CumplimientoIveAmpliadoController extends BaseReporteController
{
    public function __construct(private readonly CumplimientoIveAmpliadoService $service)
    {
    }

    private function authorizeIve(Request $request, string $accion = 'ver'): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'No autenticado.'], 401);
        }

        $rol = strtolower((string) ($user->rol ?? $user->role ?? ''));
        $permitido = in_array($rol, ['superadmin', 'administrador', 'contador'], true)
            || $user->hasPermission('cumplimiento', $accion)
            || $user->hasPermission('cumplimiento', 'ver');

        if (!$permitido) {
            return response()->json([
                'error' => 'No autorizado',
                'message' => 'No tienes permisos para acceder al módulo de cumplimiento IVE / PLA.',
            ], 403);
        }

        return null;
    }

    // ==================== 7.1 EMPLEADOS / DIRECTIVOS Y ESTADO PATRIMONIAL ====================

    public function empleadosDirectivos(Request $request, string $formato = 'json')
    {
        if ($denied = $this->authorizeIve($request, $formato === 'json' ? 'ver' : 'exportar')) {
            return $denied;
        }

        $filtros = $request->only(['anio', 'solo_directivos', 'solo_pep', 'buscar']);
        $filtros['sucursal_id'] = $this->resolverSucursalPermitida($request);
        $res = $this->service->listarEmpleadosDirectivos($filtros);

        if ($formato === 'json') {
            return response()->json(array_merge(['success' => true], $res));
        }

        $headers = ['Código', 'Nombre Completo', 'DPI', 'NIT', 'IGSS', 'Puesto', 'Sucursal', 'Directivo', 'PEP', 'Salario Base', 'Patrimonio Neto'];
        $rows = array_map(fn ($f) => [
            $f['codigo_empleado'],
            $f['nombre_completo'],
            $f['dpi'],
            $f['nit'],
            $f['numero_igss'],
            $f['puesto'],
            $f['sucursal'],
            $f['es_directivo'] ? 'Sí' : 'No',
            $f['es_pep'] ? 'Sí' : 'No',
            $formato === 'pdf' ? 'Q ' . number_format($f['salario_base'], 2) : (float) $f['salario_base'],
            $f['patrimonio_neto'] !== null
                ? ($formato === 'pdf' ? 'Q ' . number_format($f['patrimonio_neto'], 2) : (float) $f['patrimonio_neto'])
                : ($formato === 'pdf' ? 'Pendiente' : ''),
        ], $res['data']);

        if ($formato === 'pdf') {
            return $this->renderPdfInstitucional(
                $request,
                'Reporte IVE de Empleados y Directivos',
                "Ejercicio Fiscal: {$res['anio']}",
                [
                    'Total' => $res['totales']['total'],
                    'Directivos' => $res['totales']['directivos'],
                    'PEP' => $res['totales']['pep'],
                    'Con Declaración' => $res['totales']['con_declaracion'],
                ],
                $headers,
                $rows,
                "ive-empleados-directivos-{$res['anio']}.pdf",
                [9, 10],
                [],
                'landscape',
                ['Oficial de Cumplimiento', 'Representante Legal']
            );
        }

        return $this->descargarExcelInstitucional(
            $request,
            'Empleados Directivos IVE',
            'Reporte IVE de Empleados y Directivos',
            "Ejercicio Fiscal: {$res['anio']}",
            ['Total' => $res['totales']['total'], 'Directivos' => $res['totales']['directivos']],
            $headers,
            $rows,
            [],
            "IVE_Empleados_Directivos_{$res['anio']}.xlsx",
            [9, 10],
            [],
            [0, 2, 3, 4]
        );
    }

    public function listarEstadosPatrimoniales(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeIve($request)) {
            return $denied;
        }
        $filtros = $request->only(['anio', 'empleado_id']);
        $filtros['sucursal_id'] = $this->resolverSucursalPermitida($request);
        return response()->json(['success' => true, 'data' => $this->service->listarEstadosPatrimoniales($filtros)]);
    }

    public function guardarEstadoPatrimonial(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'estado_patrimonial')) {
            return $denied;
        }

        $data = $request->validate([
            'empleado_id' => 'nullable|integer',
            'nombre_completo' => 'required|string|max:180',
            'dpi' => 'nullable|string|max:30',
            'puesto' => 'nullable|string|max:120',
            'es_directivo' => 'nullable|boolean',
            'es_pep' => 'nullable|boolean',
            'anio' => 'required|integer|min:2020|max:2100',
            'fecha_declaracion' => 'nullable|date',
            'activos_totales' => 'required|numeric|min:0',
            'pasivos_totales' => 'required|numeric|min:0',
            'ingresos_anuales' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string',
        ]);

        $registro = $this->service->guardarEstadoPatrimonial($data, Auth::id());
        return response()->json([
            'success' => true,
            'id' => $registro->id,
            'patrimonio_neto' => (float) $registro->patrimonio_neto,
            'message' => 'Estado patrimonial registrado.',
            'data' => $registro,
        ], 201);
    }

    public function estadoPatrimonialPdf(Request $request, int $id)
    {
        if ($denied = $this->authorizeIve($request, 'exportar')) {
            return $denied;
        }

        $registro = $this->service->obtenerEstadoPatrimonial($id);
        $ctx = $this->obtenerContextoInstitucional($registro->sucursal_id);
        $plantilla = TbDoc::obtenerPlantilla('estado_patrimonial_empleado', $registro->sucursal_id);

        $pdf = Pdf::loadView('reportes.cumplimiento.estado-patrimonial', [
            'registro' => $registro,
            'ctx' => $ctx,
            'plantilla' => $plantilla,
        ])->setPaper('A4', 'portrait');

        $fileName = "estado-patrimonial-{$registro->anio}-{$registro->id}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    // ==================== 7.2 PEP Y CPE ====================

    public function pepCpe(Request $request, string $formato = 'json')
    {
        if ($denied = $this->authorizeIve($request, $formato === 'json' ? 'ver' : 'exportar')) {
            return $denied;
        }

        $res = $this->service->listarPepCpe($request->only(['tipo', 'buscar']));

        if ($formato === 'json') {
            return response()->json(array_merge(['success' => true], $res));
        }

        $headers = ['Nombre Completo', 'DPI', 'NIT', 'Clasificación', 'Cargo / Función', 'Entidad / Vínculo PEP', 'Origen Riqueza', 'Sucursal', 'No. Créditos', 'Monto Acumulado'];
        $rows = array_map(fn ($f) => [
            $f['nombre_completo'],
            $f['dpi'],
            $f['nit'],
            $f['clasificacion'],
            $f['cargo_pep_cpe'],
            trim(implode(' | ', array_filter([$f['entidad_pep'] ?? '', $f['vinculos_pep'] ?? '']))),
            $f['origen_riqueza'] ?? '',
            $f['sucursal'],
            $f['total_creditos'],
            $formato === 'pdf' ? 'Q ' . number_format($f['monto_acumulado'], 2) : (float) $f['monto_acumulado'],
        ], $res['data']);

        if ($formato === 'pdf') {
            return $this->renderPdfInstitucional(
                $request,
                'Reporte IVE de Clientes PEP, CPE y Vinculados',
                'Personas Expuestas Políticamente, Contratistas del Estado y Vínculos PEP',
                [
                    'Total' => $res['totales']['total'],
                    'PEP' => $res['totales']['pep'],
                    'CPE' => $res['totales']['cpe'],
                    'Vinculados PEP' => $res['totales']['vinculados_pep'] ?? 0,
                    'Monto Acumulado' => 'Q ' . number_format($res['totales']['monto_total'], 2),
                ],
                $headers,
                $rows,
                'ive-pep-cpe-' . now()->format('Y-m-d') . '.pdf',
                [8, 9],
                [],
                'landscape',
                ['Oficial de Cumplimiento']
            );
        }

        return $this->descargarExcelInstitucional(
            $request,
            'PEP y CPE IVE',
            'Reporte IVE de Clientes PEP, CPE y Vinculados',
            'Corte al ' . now()->format('d/m/Y'),
            [
                'Total' => $res['totales']['total'],
                'PEP' => $res['totales']['pep'],
                'CPE' => $res['totales']['cpe'],
                'Vinculados PEP' => $res['totales']['vinculados_pep'] ?? 0,
            ],
            $headers,
            $rows,
            [],
            'IVE_PEP_CPE_' . now()->format('Y-m-d') . '.xlsx',
            [9],
            [],
            [1, 2]
        );
    }

    /**
     * Genera la Ficha FEIC del cliente en PDF desde Cumplimiento IVE.
     * GET /api/v1/cumplimiento/clientes/{id}/feic/pdf
     */
    public function feicClientePdf(Request $request, int $id)
    {
        if ($denied = $this->authorizeIve($request, 'ver')) {
            return $denied;
        }

        $relations = ['referencias', 'sucursalRelacion'];
        if (Schema::hasTable('cli_pep')) {
            $relations[] = 'pep';
        }
        if (Schema::hasTable('cli_complementos_pep')) {
            $relations[] = 'complementosPep';
        }

        $cliente = Cliente::with($relations)
            ->where('eliminado', false)
            ->findOrFail($id);

        $credito = $cliente->creditosPrendarios()
            ->with('prendas')
            ->orderByDesc('fecha_solicitud')
            ->first();

        $pdf = Pdf::loadView('pdf.FEIC.feic', [
            'cliente' => $cliente,
            'credito' => $credito,
            'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
        ])->setPaper('letter', 'portrait');

        $fileName = 'FEIC_Cliente_' . ($cliente->codigo_cliente ?? $cliente->id) . '_' . now()->format('Ymd') . '.pdf';
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    // ==================== 7.3 EXPEDIENTE RTS ====================

    public function listarRts(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }
        $filtros = $request->only(['estado']);
        $filtros['sucursal_id'] = $this->resolverSucursalPermitida($request);
        return response()->json(['success' => true, 'data' => $this->service->listarRts($filtros)]);
    }

    public function crearRts(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }

        $data = $request->validate([
            'cliente_id' => 'nullable|integer',
            'fecha_deteccion' => 'required|date',
            'monto_sospechoso' => 'required|numeric|min:0',
            'modalidad' => 'nullable|string|max:80',
            'forma_pago' => 'nullable|string|max:60',
            'descripcion_hechos' => 'required|string|min:10',
            'analisis_oficial' => 'nullable|string',
        ]);

        $rts = $this->service->crearRts($data, Auth::id());
        return response()->json([
            'success' => true,
            'id' => $rts->id,
            'numero_expediente' => $rts->numero_expediente,
            'message' => 'Expediente RTS creado.',
            'data' => $rts,
        ], 201);
    }

    public function verRts(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }
        return response()->json(['success' => true, 'data' => $this->service->detalleRts($id)]);
    }

    public function adjuntarEvidenciaRts(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }

        $data = $request->validate([
            'archivo' => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt',
            'descripcion' => 'nullable|string|max:255',
        ]);

        $evidencia = $this->service->adjuntarEvidencia($id, $request->file('archivo'), $data['descripcion'] ?? null, Auth::id());
        return response()->json([
            'success' => true,
            'message' => 'Evidencia adjuntada correctamente.',
            'data' => $evidencia,
        ], 201);
    }

    public function descargarEvidenciaRts(Request $request, int $id, int $evidenciaId)
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }

        $evidencia = CumplimientoRtsEvidencia::where('rts_id', $id)->findOrFail($evidenciaId);
        $disk = Storage::disk('local')->exists($evidencia->ruta)
            ? 'local'
            : (Storage::disk('public')->exists($evidencia->ruta) ? 'public' : null);

        if ($disk === null) {
            return response()->json(['success' => false, 'message' => 'Archivo de evidencia no encontrado.'], 404);
        }

        return Storage::disk($disk)->download($evidencia->ruta, $evidencia->nombre_archivo);
    }

    public function cambiarEstadoRts(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->authorizeIve($request, 'rts')) {
            return $denied;
        }

        $data = $request->validate([
            'estado' => 'required|in:EN_ANALISIS,REPORTADO_IVE,DESCARTADO',
            'analisis_oficial' => 'nullable|string',
            'observacion_cierre' => 'nullable|string',
            'numero_reporte_ive' => 'nullable|string|max:80',
        ]);

        try {
            $rts = $this->service->cambiarEstadoRts(
                $id,
                $data['estado'],
                $data['analisis_oficial'] ?? null,
                $data['observacion_cierre'] ?? null,
                $data['numero_reporte_ive'] ?? null,
                Auth::id()
            );
            return response()->json(['success' => true, 'message' => 'Estado del expediente RTS actualizado.', 'data' => $rts]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function expedienteRtsPdf(Request $request, int $id)
    {
        if ($denied = $this->authorizeIve($request, 'exportar')) {
            return $denied;
        }

        $rts = $this->service->detalleRts($id);
        $ctx = $this->obtenerContextoInstitucional($rts->sucursal_id);
        $plantilla = TbDoc::obtenerPlantilla('expediente_rts', $rts->sucursal_id);

        $pdf = Pdf::loadView('reportes.cumplimiento.expediente-rts', [
            'rts' => $rts,
            'ctx' => $ctx,
            'plantilla' => $plantilla,
        ])->setPaper('A4', 'portrait');

        $fileName = "expediente-{$rts->numero_expediente}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    public function exportarRtsExcel(Request $request)
    {
        if ($denied = $this->authorizeIve($request, 'exportar')) {
            return $denied;
        }

        $filtros = $request->only(['estado']);
        $filtros['sucursal_id'] = $this->resolverSucursalPermitida($request);
        $items = $this->service->listarRts($filtros);

        $headers = ['No. Expediente', 'Fecha Detección', 'Cliente', 'DPI', 'Modalidad', 'Forma Pago', 'Monto Sospechoso', 'Estado', 'No. Reporte IVE', 'Evidencias'];
        $rows = $items->map(fn ($r) => [
            (string) $r->numero_expediente,
            $r->fecha_deteccion ? $r->fecha_deteccion->format('d/m/Y') : '',
            $r->cliente ? trim(($r->cliente->nombres ?? '') . ' ' . ($r->cliente->apellidos ?? '')) : 'No especificado',
            (string) ($r->cliente?->dpi ?? ''),
            (string) ($r->modalidad ?? ''),
            (string) ($r->forma_pago ?? ''),
            (float) $r->monto_sospechoso,
            (string) $r->estado,
            (string) ($r->numero_reporte_ive ?? ''),
            (int) ($r->evidencias_count ?? 0),
        ])->values()->all();

        return $this->descargarExcelInstitucional(
            $request,
            'Expedientes RTS',
            'Expedientes de Transacciones Sospechosas (RTS)',
            'Corte al ' . now()->format('d/m/Y'),
            ['Expedientes' => count($rows), 'Monto Total' => 'Q ' . number_format((float) $items->sum('monto_sospechoso'), 2)],
            $headers,
            $rows,
            [],
            'Expedientes_RTS_' . now()->format('Y-m-d') . '.xlsx',
            [6],
            [],
            [0, 3, 8]
        );
    }

    // ==================== 7.4 MONITOREO TRANSACCIONAL REFINADO ====================

    public function monitoreoRefinado(Request $request, string $formato = 'json')
    {
        if ($denied = $this->authorizeIve($request, $formato === 'json' ? 'ver' : 'exportar')) {
            return $denied;
        }

        $filtros = $request->only(['fecha_inicio', 'fecha_fin', 'modalidad', 'forma_pago', 'tipo_cliente', 'monto_minimo', 'buscar']);
        $filtros['sucursal_id'] = $this->resolverSucursalPermitida($request);
        $res = $this->service->monitoreoTransaccionalRefinado($filtros);

        if ($formato === 'json') {
            return response()->json(array_merge(['success' => true], $res));
        }

        $headers = ['Fecha', 'Referencia', 'Modalidad', 'Forma Pago', 'Tipo Cliente', 'Cliente', 'DPI', 'Monto', 'Sucursal', 'Usuario'];
        $rows = array_map(fn ($i) => [
            $i['fecha'],
            $i['referencia'],
            $i['modalidad'],
            $i['forma_pago'],
            $i['tipo_cliente'],
            $i['cliente'],
            $i['dpi'],
            $formato === 'pdf' ? 'Q ' . number_format($i['monto'], 2) : (float) $i['monto'],
            $i['sucursal'],
            $i['usuario'],
        ], $res['data']);

        if ($formato === 'pdf') {
            return $this->renderPdfInstitucional(
                $request,
                'Monitoreo Transaccional Refinado (IVE / PLA)',
                "Período: {$res['periodo']['fecha_inicio']} al {$res['periodo']['fecha_fin']}",
                [
                    'Operaciones' => $res['totales']['operaciones'],
                    'Monto Total' => 'Q ' . number_format($res['totales']['monto_total'], 2),
                ],
                $headers,
                $rows,
                "monitoreo-refinado-{$res['periodo']['fecha_inicio']}-al-{$res['periodo']['fecha_fin']}.pdf",
                [7],
                ['TOTAL', $res['totales']['operaciones'] . ' ops', '', '', '', '', '', 'Q ' . number_format($res['totales']['monto_total'], 2), '', ''],
                'landscape',
                ['Oficial de Cumplimiento']
            );
        }

        return $this->descargarExcelInstitucional(
            $request,
            'Monitoreo Refinado',
            'Monitoreo Transaccional Refinado (IVE / PLA)',
            "Período: {$res['periodo']['fecha_inicio']} al {$res['periodo']['fecha_fin']}",
            ['Operaciones' => $res['totales']['operaciones'], 'Monto Total' => 'Q ' . number_format($res['totales']['monto_total'], 2)],
            $headers,
            $rows,
            [['TOTAL', $res['totales']['operaciones'] . ' ops', '', '', '', '', '', (float) $res['totales']['monto_total'], '', '']],
            "Monitoreo_Refinado_{$res['periodo']['fecha_inicio']}_al_{$res['periodo']['fecha_fin']}.xlsx",
            [7],
            [],
            [1, 6]
        );
    }
}
