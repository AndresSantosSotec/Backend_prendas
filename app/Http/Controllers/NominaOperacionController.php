<?php

namespace App\Http\Controllers;

use App\Models\Nominas\NomPago;
use App\Models\Nominas\NomReciboFirmado;
use App\Models\Nominas\NomVacacion;
use App\Services\Nominas\NominaOperacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class NominaOperacionController extends Controller
{
    public function __construct(
        private readonly NominaOperacionService $operacionService
    ) {
    }

    // ==================== CALENDARIO ====================

    public function listarCalendario(Request $request): JsonResponse
    {
        $anio = $request->filled('anio') ? (int) $request->input('anio') : null;
        $mes = $request->filled('mes') ? (int) $request->input('mes') : null;
        return response()->json(['success' => true, 'data' => $this->operacionService->listarCalendario($anio, $mes)]);
    }

    public function guardarCalendario(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'frecuencia_pago_id' => 'nullable|integer|exists:nom_frecuencias_pago,id',
            'tipo_pago' => 'required|string|max:30',
            'fecha_programada' => 'required|date',
            'fecha_corte' => 'nullable|date',
            'estado' => 'nullable|in:PROGRAMADO,EN_PROCESO,PAGADO,CANCELADO',
            'periodo_id' => 'nullable|integer|exists:nom_periodos,id',
            'observaciones' => 'nullable|string|max:255',
        ]);
        return response()->json(['success' => true, 'data' => $this->operacionService->guardarCalendario($d, null, Auth::id())], 201);
    }

    public function actualizarCalendario(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'frecuencia_pago_id' => 'nullable|integer|exists:nom_frecuencias_pago,id',
            'tipo_pago' => 'required|string|max:30',
            'fecha_programada' => 'required|date',
            'fecha_corte' => 'nullable|date',
            'estado' => 'nullable|in:PROGRAMADO,EN_PROCESO,PAGADO,CANCELADO',
            'periodo_id' => 'nullable|integer|exists:nom_periodos,id',
            'observaciones' => 'nullable|string|max:255',
        ]);
        return response()->json(['success' => true, 'data' => $this->operacionService->guardarCalendario($d, $id, Auth::id())]);
    }

    public function eliminarCalendario(int $id): JsonResponse
    {
        $this->operacionService->eliminarCalendario($id);
        return response()->json(['success' => true, 'message' => 'Evento de calendario eliminado.']);
    }

    public function generarCalendarioAnual(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'frecuencia_pago_id' => 'nullable|integer|exists:nom_frecuencias_pago,id',
        ]);
        $res = $this->operacionService->generarCalendarioAnual(
            (int) $d['anio'],
            isset($d['frecuencia_pago_id']) ? (int) $d['frecuencia_pago_id'] : null,
            Auth::id()
        );
        return response()->json(['success' => true, 'data' => $res, 'message' => "Calendario {$d['anio']} generado."], 201);
    }

    // ==================== INGRESOS VARIABLES ====================

    public function listarIngresosVariables(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->operacionService->listarIngresosVariables($request->only(['anio', 'mes', 'empleado_id'])),
        ]);
    }

    public function guardarIngresoVariable(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'concepto_ingreso_id' => 'required|integer|exists:nom_conceptos_ingreso,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'fecha' => 'nullable|date',
            'monto' => 'required|numeric|min:0.01',
            'observaciones' => 'nullable|string|max:255',
        ]);
        return response()->json(['success' => true, 'data' => $this->operacionService->guardarIngresoVariable($d, null, Auth::id())], 201);
    }

    public function actualizarIngresoVariable(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'concepto_ingreso_id' => 'sometimes|integer|exists:nom_conceptos_ingreso,id',
            'anio' => 'sometimes|integer|min:2020|max:2100',
            'mes' => 'sometimes|integer|min:1|max:12',
            'fecha' => 'nullable|date',
            'monto' => 'sometimes|numeric|min:0.01',
            'observaciones' => 'nullable|string|max:255',
            'estado' => 'sometimes|in:ACTIVO,ANULADO',
        ]);
        try {
            return response()->json(['success' => true, 'data' => $this->operacionService->guardarIngresoVariable($d, $id, Auth::id())]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarIngresoVariable(int $id): JsonResponse
    {
        try {
            $this->operacionService->eliminarIngresoVariable($id);
            return response()->json(['success' => true, 'message' => 'Ingreso variable eliminado.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== PAGOS INDIVIDUALES / MASIVOS ====================

    public function listarPagos(Request $request): JsonResponse
    {
        $items = NomPago::with(['empleado:id,codigo_empleado,nombres,apellidos', 'departamento:id,codigo,nombre', 'descuentos'])
            ->when($request->filled('anio'), fn ($q) => $q->where('anio', (int) $request->input('anio')))
            ->when($request->filled('mes'), fn ($q) => $q->where('mes', (int) $request->input('mes')))
            ->when($request->filled('tipo_pago'), fn ($q) => $q->where('tipo_pago', strtoupper((string) $request->input('tipo_pago'))))
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', strtoupper((string) $request->input('estado'))))
            ->when($request->filled('empleado_id'), fn ($q) => $q->where('empleado_id', (int) $request->input('empleado_id')))
            ->orderByDesc('id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function verPago(int $id): JsonResponse
    {
        $pago = NomPago::with(['empleado.departamento', 'descuentos', 'poliza'])->findOrFail($id);
        return response()->json(['success' => true, 'data' => $pago]);
    }

    public function previsualizarPagos(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'tipo_pago' => 'required|in:ANTICIPO,MENSUAL,QUINCENAL,CATORCENAL,SEMANAL,AGUINALDO,BONO14,VACACIONES',
            'fecha_pago' => 'nullable|date',
            'empleado_id' => 'nullable|integer|exists:nom_empleados,id',
            'empleado_ids' => 'nullable|array',
            'empleado_ids.*' => 'integer|exists:nom_empleados,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
            'modalidad_aguinaldo' => 'nullable|in:100,50_50,50_50_TRAMO1,50_50_TRAMO2',
            'monto_override' => 'nullable|numeric|min:0',
            'motivo_override' => 'nullable|string|max:255',
            'guardar_borrador' => 'nullable|boolean',
        ]);
        try {
            $res = $this->operacionService->previsualizarPagos($d, Auth::id());
            return response()->json(['success' => true, 'data' => $res]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function aplicarPagos(Request $request): JsonResponse
    {
        $d = $request->validate([
            'pago_ids' => 'required|array|min:1',
            'pago_ids.*' => 'integer|exists:nom_pagos,id',
        ]);
        try {
            $items = $this->operacionService->aplicarPagos($d['pago_ids'], Auth::id());
            return response()->json(['success' => true, 'data' => $items, 'message' => count($items) . ' pago(s) aplicado(s) correctamente.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    public function anularPago(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motivo' => 'required|string|min:3|max:255']);
        try {
            $pago = $this->operacionService->anularPago($id, $d['motivo'], Auth::id());
            return response()->json(['success' => true, 'data' => $pago, 'message' => "Pago {$pago->correlativo} anulado."]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    // ==================== VACACIONES ====================

    public function listarVacaciones(Request $request): JsonResponse
    {
        $items = NomVacacion::with('empleado:id,codigo_empleado,nombres,apellidos')
            ->when($request->filled('empleado_id'), fn ($q) => $q->where('empleado_id', (int) $request->input('empleado_id')))
            ->orderByDesc('id')
            ->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function resumenVacaciones(Request $request, int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->operacionService->resumenVacacionesEmpleado($id, $request->input('fecha_corte')),
        ]);
    }

    public function registrarVacaciones(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'modalidad' => 'required|in:GOZADAS,PAGADAS',
            'dias_solicitados' => 'required|numeric|gt:0|max:60',
            'ciclo_inicio' => 'nullable|date',
            'ciclo_fin' => 'nullable|date',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'permitir_adelanto' => 'nullable|boolean',
            'observaciones' => 'nullable|string|max:255',
        ]);
        try {
            $vac = $this->operacionService->registrarVacaciones($d, Auth::id());
            return response()->json(['success' => true, 'data' => $vac, 'message' => 'Vacaciones registradas.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function anularVacaciones(int $id): JsonResponse
    {
        $vac = $this->operacionService->anularVacaciones($id, Auth::id());
        return response()->json(['success' => true, 'data' => $vac, 'message' => 'Vacaciones anuladas.']);
    }

    // ==================== FINIQUITO INTEGRAL ====================

    public function simularFiniquito(Request $request): JsonResponse
    {
        $d = $this->validarFiniquito($request);
        try {
            return response()->json(['success' => true, 'data' => $this->operacionService->simularFiniquito($d)]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function aplicarFiniquito(Request $request): JsonResponse
    {
        $d = $this->validarFiniquito($request);
        try {
            $res = $this->operacionService->aplicarFiniquito($d, Auth::id());
            return response()->json(['success' => true, 'data' => $res, 'message' => 'Finiquito aplicado correctamente.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    // ==================== PRENÓMINA, PENDIENTES, AJUSTE ISR, RECIBOS FIRMADOS ====================

    public function prenomina(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'tipo_pago' => 'nullable|in:ANTICIPO,MENSUAL,QUINCENAL,CATORCENAL,SEMANAL',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
        ]);
        $res = $this->operacionService->obtenerPrenomina(
            (int) $d['anio'],
            (int) $d['mes'],
            (string) ($d['tipo_pago'] ?? 'MENSUAL'),
            isset($d['sucursal_id']) ? (int) $d['sucursal_id'] : null,
            isset($d['departamento_id']) ? (int) $d['departamento_id'] : null
        );
        return response()->json(['success' => true, 'data' => $res]);
    }

    public function pendientesMes(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
        ]);
        $res = $this->operacionService->obtenerPendientesMes(
            (int) $d['anio'],
            (int) $d['mes'],
            isset($d['sucursal_id']) ? (int) $d['sucursal_id'] : null,
            isset($d['departamento_id']) ? (int) $d['departamento_id'] : null
        );
        return response()->json(['success' => true, 'data' => $res]);
    }

    public function encolarAjusteIsr(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'credito_iva_anual' => 'required|numeric|min:0',
            'renta_bruta_anual' => 'nullable|numeric|min:0',
            'igss_laboral_anual' => 'nullable|numeric|min:0',
            'isr_retenido_acumulado' => 'nullable|numeric|min:0',
            'observaciones' => 'nullable|string|max:255',
        ]);
        $res = $this->operacionService->encolarAjusteIsr($d, Auth::id());
        return response()->json(['success' => true, 'data' => $res, 'message' => 'Ajuste anual ISR encolado.']);
    }

    public function listarRecibosFirmados(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->operacionService->listarRecibosFirmados($request->only(['anio', 'mes', 'empleado_id'])),
        ]);
    }

    public function subirReciboFirmado(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'pago_id' => 'nullable|integer|exists:nom_pagos,id',
            'planilla_detalle_id' => 'nullable|integer|exists:nom_planilla_detalles,id',
            'observaciones' => 'nullable|string|max:255',
            'archivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $row = $this->operacionService->subirReciboFirmado($d, $request->file('archivo'), Auth::id());
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Recibo firmado cargado.'], 201);
    }

    public function descargarReciboFirmado(int $id)
    {
        $row = NomReciboFirmado::findOrFail($id);
        if (!$row->archivo_path || !Storage::disk('local')->exists($row->archivo_path)) {
            return response()->json(['success' => false, 'message' => 'El archivo del recibo no existe en el almacenamiento.'], 404);
        }
        return Storage::disk('local')->download($row->archivo_path, $row->archivo_nombre);
    }

    public function eliminarReciboFirmado(int $id): JsonResponse
    {
        $this->operacionService->eliminarReciboFirmado($id);
        return response()->json(['success' => true, 'message' => 'Recibo firmado eliminado.']);
    }

    private function validarFiniquito(Request $request): array
    {
        return $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'fecha_baja' => 'nullable|date',
            'motivo_baja' => 'nullable|string|max:255',
            'despido_injustificado' => 'nullable|boolean',
            'base_indemnizacion_tipo' => 'nullable|in:CON_PRESTACIONES,SOLO_SUELDO',
            'salario_promedio' => 'nullable|numeric|min:0',
            'dias_antiguedad_total' => 'nullable|integer|min:0',
            'dias_salario_pendiente' => 'nullable|numeric|min:0|max:31',
            'dias_aguinaldo' => 'nullable|integer|min:0|max:366',
            'aguinaldo_ya_pagado' => 'nullable|numeric|min:0',
            'dias_bono14' => 'nullable|integer|min:0|max:366',
            'dias_vacaciones' => 'nullable|numeric|min:0|max:120',
            'pagar_preaviso' => 'nullable|boolean',
            'descontar_preaviso' => 'nullable|boolean',
            'saldo_prestamos' => 'nullable|numeric|min:0',
            'otros_descuentos' => 'nullable|numeric|min:0',
            'cerrar_contrato' => 'nullable|boolean',
            'observaciones' => 'nullable|string|max:255',
        ]);
    }

    private function formatoError(RuntimeException $e): array
    {
        $cerrado = str_contains(strtoupper($e->getMessage()), 'CERRADO');
        return [
            'success' => false,
            'code' => $cerrado ? 'PERIODO_CONTABLE_CERRADO' : 'ERROR_NOMINA',
            'message' => $e->getMessage(),
        ];
    }
}
