<?php

namespace App\Http\Controllers;

use App\Http\Requests\Nominas\GuardarEmpleadoRequest;
use App\Http\Requests\Nominas\GuardarIncidenciaRequest;
use App\Http\Requests\Nominas\GuardarParamContableRequest;
use App\Http\Requests\Nominas\ProcesarPeriodoNominaRequest;
use App\Http\Requests\Nominas\RegistrarPrestacionRequest;
use App\Models\Nominas\NomConceptoIngreso;
use App\Models\Nominas\NomDepartamento;
use App\Models\Nominas\NomDescuentoRecurrente;
use App\Models\Nominas\NomEmpleado;
use App\Models\Nominas\NomExcepcion;
use App\Models\Nominas\NomFrecuenciaPago;
use App\Models\Nominas\NomIncidencia;
use App\Models\Nominas\NomParamContableVigencia;
use App\Models\Nominas\NomPatronoIgss;
use App\Models\Nominas\NomPeriodo;
use App\Models\Nominas\NomPlanillaGrupo;
use App\Models\Nominas\NomPlanillaIva;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomPrestamoInterno;
use App\Services\Nominas\NominaContabilidadService;
use App\Services\Nominas\NominaGestionService;
use App\Services\Nominas\NominaGuatemalaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

class NominaController extends BaseReporteController
{
    public function __construct(
        private readonly NominaGestionService $gestionService,
        private readonly NominaContabilidadService $contabService,
        private readonly NominaGuatemalaService $nominaService
    ) {
    }

    // ==================== CATÁLOGOS ====================

    public function listarDepartamentos(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => NomDepartamento::with('sucursal:id,codigo,nombre')->withCount('empleados')->orderBy('nombre')->get(),
        ]);
    }

    public function guardarDepartamento(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo' => 'required|string|max:30|unique:nom_departamentos,codigo',
            'nombre' => 'required|string|max:120',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomDepartamento::create([
            'codigo' => strtoupper(trim($d['codigo'])),
            'nombre' => trim($d['nombre']),
            'sucursal_id' => $d['sucursal_id'] ?? null,
            'descripcion' => $d['descripcion'] ?? null,
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
        ]);
        return response()->json(['success' => true, 'data' => $row->fresh('sucursal:id,codigo,nombre'), 'message' => 'Departamento creado.'], 201);
    }

    public function actualizarDepartamento(Request $request, int $id): JsonResponse
    {
        $dep = NomDepartamento::findOrFail($id);
        $d = $request->validate([
            'codigo' => 'sometimes|string|max:30|unique:nom_departamentos,codigo,' . $dep->id,
            'nombre' => 'sometimes|required|string|max:120',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        $payload = [];
        if (array_key_exists('codigo', $d)) $payload['codigo'] = strtoupper(trim($d['codigo']));
        if (array_key_exists('nombre', $d)) $payload['nombre'] = trim($d['nombre']);
        if (array_key_exists('sucursal_id', $d)) $payload['sucursal_id'] = $d['sucursal_id'];
        if (array_key_exists('descripcion', $d)) $payload['descripcion'] = $d['descripcion'];
        if (array_key_exists('activo', $d)) $payload['activo'] = (bool) $d['activo'];
        $dep->update($payload);
        return response()->json(['success' => true, 'data' => $dep->fresh('sucursal:id,codigo,nombre')]);
    }

    public function eliminarDepartamento(int $id): JsonResponse
    {
        $dep = NomDepartamento::findOrFail($id);
        if ($dep->empleados()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar el departamento porque tiene empleados asignados.',
            ], 422);
        }
        $dep->delete();
        return response()->json(['success' => true, 'message' => 'Departamento eliminado.']);
    }

    public function listarFrecuencias(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => NomFrecuenciaPago::withCount('empleados')->orderBy('dias_periodo')->get()]);
    }

    public function guardarFrecuencia(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo' => 'required|string|max:30|unique:nom_frecuencias_pago,codigo',
            'nombre' => 'required|string|max:100',
            'dias_periodo' => 'required|integer|min:1|max:31',
            'tipo' => 'nullable|in:MENSUAL,QUINCENAL,CATORCENAL,SEMANAL',
            'pagos_mes' => 'nullable|numeric|min:0.25|max:31',
            'porcentaje_anticipo_default' => 'nullable|numeric|min:0|max:100',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomFrecuenciaPago::create([
            'codigo' => strtoupper(trim($d['codigo'])),
            'nombre' => trim($d['nombre']),
            'dias_periodo' => (int) $d['dias_periodo'],
            'tipo' => strtoupper((string) ($d['tipo'] ?? 'MENSUAL')),
            'pagos_mes' => round((float) ($d['pagos_mes'] ?? (30 / max(1, (int) $d['dias_periodo']))), 2),
            'porcentaje_anticipo_default' => (float) ($d['porcentaje_anticipo_default'] ?? 40),
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
        ]);
        return response()->json(['success' => true, 'data' => $row], 201);
    }

    public function actualizarFrecuencia(Request $request, int $id): JsonResponse
    {
        $freq = NomFrecuenciaPago::findOrFail($id);
        $d = $request->validate([
            'codigo' => 'sometimes|string|max:30|unique:nom_frecuencias_pago,codigo,' . $freq->id,
            'nombre' => 'sometimes|required|string|max:100',
            'dias_periodo' => 'sometimes|integer|min:1|max:31',
            'tipo' => 'sometimes|in:MENSUAL,QUINCENAL,CATORCENAL,SEMANAL',
            'pagos_mes' => 'sometimes|numeric|min:0.25|max:31',
            'porcentaje_anticipo_default' => 'nullable|numeric|min:0|max:100',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('codigo', $d)) $d['codigo'] = strtoupper(trim($d['codigo']));
        if (array_key_exists('nombre', $d)) $d['nombre'] = trim($d['nombre']);
        if (array_key_exists('tipo', $d)) $d['tipo'] = strtoupper((string) $d['tipo']);
        if (array_key_exists('activo', $d)) $d['activo'] = (bool) $d['activo'];
        $freq->update($d);
        return response()->json(['success' => true, 'data' => $freq->fresh()]);
    }

    public function eliminarFrecuencia(int $id): JsonResponse
    {
        $freq = NomFrecuenciaPago::findOrFail($id);
        if ($freq->empleados()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede eliminar la frecuencia porque tiene empleados asignados.',
            ], 422);
        }
        $freq->delete();
        return response()->json(['success' => true, 'message' => 'Frecuencia eliminada.']);
    }

    // ==================== EMPLEADOS ====================

    public function listarEmpleados(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->input('buscar', ''));
        $items = NomEmpleado::with([
            'departamento:id,codigo,nombre',
            'frecuenciaPago:id,codigo,nombre,tipo,pagos_mes,porcentaje_anticipo_default',
            'sucursal:id,codigo,nombre',
        ])
            ->when($request->filled('sucursal_id'), fn ($q) => $q->where('sucursal_id', (int) $request->input('sucursal_id')))
            ->when($request->filled('departamento_id'), fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', strtoupper((string) $request->input('estado'))))
            ->when($request->has('activo') && $request->input('activo') !== '', fn ($q) => $q->where('activo', filter_var($request->input('activo'), FILTER_VALIDATE_BOOLEAN)))
            ->when($buscar !== '', function ($q) use ($buscar) {
                $like = '%' . mb_strtolower($buscar) . '%';
                $q->where(function ($sub) use ($like) {
                    $sub->whereRaw('LOWER(codigo_empleado) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(nombres) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(apellidos) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(dpi, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(puesto, \'\')) LIKE ?', [$like]);
                });
            })
            ->orderBy('apellidos')
            ->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarEmpleado(GuardarEmpleadoRequest $request): JsonResponse
    {
        $emp = $this->gestionService->crearEmpleado($request->validated(), Auth::id());
        return response()->json(['success' => true, 'id' => $emp->id, 'data' => $emp, 'message' => 'Empleado registrado de forma autónoma.'], 201);
    }

    public function actualizarEmpleado(GuardarEmpleadoRequest $request, int $id): JsonResponse
    {
        $emp = $this->gestionService->actualizarEmpleado($id, $request->validated(), Auth::id());
        return response()->json(['success' => true, 'data' => $emp, 'message' => 'Empleado actualizado.']);
    }

    public function bajaEmpleado(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'fecha_baja' => 'required|date',
            'motivo_baja' => 'required|string|min:3|max:255',
        ]);
        try {
            $emp = $this->gestionService->darDeBajaEmpleado($id, $d['fecha_baja'], $d['motivo_baja'], Auth::id());
            return response()->json(['success' => true, 'data' => $emp, 'message' => 'Baja laboral registrada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function reingresoEmpleado(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'fecha_ingreso' => 'required|date',
            'salario_base' => 'nullable|numeric|min:0',
            'bonificacion_incentivo' => 'nullable|numeric|min:0',
            'puesto' => 'nullable|string|max:120',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'motivo' => 'nullable|string|max:255',
        ]);
        try {
            $emp = $this->gestionService->reingresarEmpleado($id, $d, Auth::id());
            return response()->json(['success' => true, 'data' => $emp, 'message' => 'Reingreso laboral registrado.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function listarContratos(int $id): JsonResponse
    {
        $emp = NomEmpleado::with('contratos')->findOrFail($id);
        return response()->json(['success' => true, 'data' => $emp->contratos]);
    }

    public function historialSalarios(int $id): JsonResponse
    {
        $emp = NomEmpleado::with('historialSalarios')->findOrFail($id);
        return response()->json(['success' => true, 'data' => $emp->historialSalarios]);
    }

    public function guardarHistorialSalario(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'salario_anterior' => 'nullable|numeric|min:0',
            'salario_nuevo' => 'required|numeric|min:0',
            'bonificacion_anterior' => 'nullable|numeric|min:0',
            'bonificacion_nueva' => 'nullable|numeric|min:0',
            'fecha_vigencia' => 'required|date',
            'motivo' => 'nullable|string|max:255',
        ]);
        $row = $this->gestionService->crearHistorialSalario($id, $d, Auth::id());
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Tramo salarial registrado.'], 201);
    }

    public function actualizarHistorialSalario(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'salario_anterior' => 'sometimes|numeric|min:0',
            'salario_nuevo' => 'sometimes|numeric|min:0',
            'bonificacion_anterior' => 'sometimes|numeric|min:0',
            'bonificacion_nueva' => 'sometimes|numeric|min:0',
            'fecha_vigencia' => 'sometimes|date',
            'motivo' => 'nullable|string|max:255',
        ]);
        $row = $this->gestionService->actualizarHistorialSalario($id, $d);
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Tramo salarial actualizado.']);
    }

    public function eliminarHistorialSalario(int $id): JsonResponse
    {
        $this->gestionService->eliminarHistorialSalario($id);
        return response()->json(['success' => true, 'message' => 'Tramo salarial eliminado.']);
    }

    // ==================== NOVEDADES ====================

    public function listarIncidencias(Request $request): JsonResponse
    {
        $items = NomIncidencia::with('empleado:id,codigo_empleado,nombres,apellidos')
            ->when($request->filled('anio'), fn ($q) => $q->where('anio', (int) $request->input('anio')))
            ->when($request->filled('mes'), fn ($q) => $q->where('mes', (int) $request->input('mes')))
            ->orderByDesc('id')->limit(200)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarIncidencia(GuardarIncidenciaRequest $request): JsonResponse
    {
        $data = array_merge($request->validated(), ['estado' => 'ACTIVA', 'usuario_id' => Auth::id()]);
        $row = NomIncidencia::create($data);
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Incidencia registrada.'], 201);
    }

    public function actualizarIncidencia(GuardarIncidenciaRequest $request, int $id): JsonResponse
    {
        $row = NomIncidencia::findOrFail($id);
        $row->update($request->validated());
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Incidencia actualizada.']);
    }

    public function eliminarIncidencia(int $id): JsonResponse
    {
        $row = NomIncidencia::findOrFail($id);
        $row->delete();
        return response()->json(['success' => true, 'message' => 'Incidencia eliminada.']);
    }

    public function listarDescuentos(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => NomDescuentoRecurrente::with('empleado:id,codigo_empleado,nombres,apellidos')->orderBy('prioridad')->orderByDesc('id')->get()]);
    }

    public function guardarDescuento(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'tipo_descuento' => 'nullable|in:PRESTAMO,JUDICIAL,AHORRO,OTRO',
            'concepto' => 'required|string|max:160',
            'monto_mensual' => 'required|numeric|min:0.01',
            'monto_total' => 'nullable|numeric|min:0',
            'saldo_pendiente' => 'nullable|numeric|min:0',
            'prioridad' => 'nullable|integer|min:1|max:9',
            'observaciones' => 'nullable|string|max:255',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'nullable|date',
        ]);
        $tipo = strtoupper((string) ($d['tipo_descuento'] ?? 'OTRO'));
        $prioridad = $d['prioridad'] ?? ($tipo === 'JUDICIAL' ? 3 : 5);
        $saldo = array_key_exists('saldo_pendiente', $d) ? $d['saldo_pendiente'] : ($d['monto_total'] ?? null);
        $row = NomDescuentoRecurrente::create(array_merge($d, [
            'tipo_descuento' => $tipo,
            'prioridad' => $prioridad,
            'saldo_pendiente' => $saldo,
            'activo' => true,
            'usuario_id' => Auth::id(),
        ]));
        return response()->json(['success' => true, 'data' => $row], 201);
    }

    public function actualizarDescuento(Request $request, int $id): JsonResponse
    {
        $row = NomDescuentoRecurrente::findOrFail($id);
        $d = $request->validate([
            'tipo_descuento' => 'sometimes|in:PRESTAMO,JUDICIAL,AHORRO,OTRO',
            'concepto' => 'sometimes|string|max:160',
            'monto_mensual' => 'sometimes|numeric|min:0.01',
            'monto_total' => 'nullable|numeric|min:0',
            'saldo_pendiente' => 'nullable|numeric|min:0',
            'prioridad' => 'sometimes|integer|min:1|max:9',
            'observaciones' => 'nullable|string|max:255',
            'fecha_inicio' => 'sometimes|date',
            'fecha_fin' => 'nullable|date',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('activo', $d)) $d['activo'] = (bool) $d['activo'];
        $row->update($d);
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Descuento actualizado.']);
    }

    public function eliminarDescuento(int $id): JsonResponse
    {
        $row = NomDescuentoRecurrente::findOrFail($id);
        $row->delete();
        return response()->json(['success' => true, 'message' => 'Descuento eliminado.']);
    }

    // ==================== COMPLEMENTOS DE CATÁLOGO (FASE 1) ====================

    public function listarPatronoIgss(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => NomPatronoIgss::with('sucursal:id,codigo,nombre')->orderBy('id')->get()]);
    }

    public function guardarPatronoIgss(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'numero_patronal' => 'required|string|max:60',
            'razon_social' => 'required|string|max:180',
            'nit_patrono' => 'nullable|string|max:30',
            'codigo_centro_trabajo' => 'nullable|string|max:40',
            'direccion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomPatronoIgss::create(array_merge($d, [
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
            'usuario_id' => Auth::id(),
        ]));
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Patrono IGSS registrado.'], 201);
    }

    public function actualizarPatronoIgss(Request $request, int $id): JsonResponse
    {
        $row = NomPatronoIgss::findOrFail($id);
        $d = $request->validate([
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'numero_patronal' => 'sometimes|string|max:60',
            'razon_social' => 'sometimes|string|max:180',
            'nit_patrono' => 'nullable|string|max:30',
            'codigo_centro_trabajo' => 'nullable|string|max:40',
            'direccion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('activo', $d)) $d['activo'] = (bool) $d['activo'];
        $row->update($d);
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Patrono IGSS actualizado.']);
    }

    public function listarConceptosIngreso(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => NomConceptoIngreso::orderBy('nombre')->get()]);
    }

    public function guardarConceptoIngreso(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo' => 'required|string|max:30|unique:nom_conceptos_ingreso,codigo',
            'nombre' => 'required|string|max:120',
            'afecto_igss' => 'nullable|boolean',
            'afecto_isr' => 'nullable|boolean',
            'es_comision' => 'nullable|boolean',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomConceptoIngreso::create([
            'codigo' => strtoupper(trim($d['codigo'])),
            'nombre' => trim($d['nombre']),
            'afecto_igss' => array_key_exists('afecto_igss', $d) ? (bool) $d['afecto_igss'] : true,
            'afecto_isr' => array_key_exists('afecto_isr', $d) ? (bool) $d['afecto_isr'] : true,
            'es_comision' => (bool) ($d['es_comision'] ?? false),
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
        ]);
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Concepto de ingreso creado.'], 201);
    }

    public function actualizarConceptoIngreso(Request $request, int $id): JsonResponse
    {
        $row = NomConceptoIngreso::findOrFail($id);
        $d = $request->validate([
            'codigo' => 'sometimes|string|max:30|unique:nom_conceptos_ingreso,codigo,' . $row->id,
            'nombre' => 'sometimes|string|max:120',
            'afecto_igss' => 'nullable|boolean',
            'afecto_isr' => 'nullable|boolean',
            'es_comision' => 'nullable|boolean',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('codigo', $d)) $d['codigo'] = strtoupper(trim($d['codigo']));
        foreach (['afecto_igss', 'afecto_isr', 'es_comision', 'activo'] as $b) {
            if (array_key_exists($b, $d)) $d[$b] = (bool) $d[$b];
        }
        $row->update($d);
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Concepto de ingreso actualizado.']);
    }

    public function eliminarConceptoIngreso(int $id): JsonResponse
    {
        $row = NomConceptoIngreso::findOrFail($id);
        $row->delete();
        return response()->json(['success' => true, 'message' => 'Concepto de ingreso eliminado.']);
    }

    public function listarExcepciones(Request $request): JsonResponse
    {
        $items = NomExcepcion::with('empleado:id,codigo_empleado,nombres,apellidos')
            ->when($request->filled('empleado_id'), fn ($q) => $q->where('empleado_id', (int) $request->input('empleado_id')))
            ->orderByDesc('id')
            ->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarExcepcion(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'anio' => 'nullable|integer|min:2020|max:2100',
            'mes' => 'nullable|integer|min:1|max:12',
            'tipo' => 'required|string|max:40',
            'valor_texto' => 'nullable|string|max:160',
            'valor_numerico' => 'nullable|numeric',
            'motivo' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomExcepcion::create(array_merge($d, [
            'tipo' => strtoupper(trim($d['tipo'])),
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
            'usuario_id' => Auth::id(),
        ]));
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Excepción registrada.'], 201);
    }

    public function actualizarExcepcion(Request $request, int $id): JsonResponse
    {
        $row = NomExcepcion::findOrFail($id);
        $d = $request->validate([
            'anio' => 'nullable|integer|min:2020|max:2100',
            'mes' => 'nullable|integer|min:1|max:12',
            'tipo' => 'sometimes|string|max:40',
            'valor_texto' => 'nullable|string|max:160',
            'valor_numerico' => 'nullable|numeric',
            'motivo' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('tipo', $d)) $d['tipo'] = strtoupper(trim($d['tipo']));
        if (array_key_exists('activo', $d)) $d['activo'] = (bool) $d['activo'];
        $row->update($d);
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Excepción actualizada.']);
    }

    public function eliminarExcepcion(int $id): JsonResponse
    {
        $row = NomExcepcion::findOrFail($id);
        $row->delete();
        return response()->json(['success' => true, 'message' => 'Excepción eliminada.']);
    }

    public function listarPlanillaGrupos(Request $request): JsonResponse
    {
        $items = NomPlanillaGrupo::when($request->filled('tipo_planilla'), fn ($q) => $q->where('tipo_planilla', strtoupper((string) $request->input('tipo_planilla'))))
            ->orderBy('orden')->orderBy('id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarPlanillaGrupo(Request $request): JsonResponse
    {
        $d = $request->validate([
            'tipo_planilla' => 'nullable|in:SUELDOS,AGUINALDO,BONO14',
            'nombre' => 'required|string|max:120',
            'departamentos_json' => 'nullable|string',
            'orden' => 'nullable|integer|min:1|max:999',
            'elaboro_nombre' => 'nullable|string|max:120',
            'elaboro_cargo' => 'nullable|string|max:120',
            'reviso_nombre' => 'nullable|string|max:120',
            'reviso_cargo' => 'nullable|string|max:120',
            'vobo_nombre' => 'nullable|string|max:120',
            'vobo_cargo' => 'nullable|string|max:120',
            'activo' => 'nullable|boolean',
        ]);
        $row = NomPlanillaGrupo::create(array_merge($d, [
            'tipo_planilla' => strtoupper((string) ($d['tipo_planilla'] ?? 'SUELDOS')),
            'orden' => (int) ($d['orden'] ?? 1),
            'activo' => array_key_exists('activo', $d) ? (bool) $d['activo'] : true,
        ]));
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Grupo de planilla creado.'], 201);
    }

    public function actualizarPlanillaGrupo(Request $request, int $id): JsonResponse
    {
        $row = NomPlanillaGrupo::findOrFail($id);
        $d = $request->validate([
            'tipo_planilla' => 'sometimes|in:SUELDOS,AGUINALDO,BONO14',
            'nombre' => 'sometimes|string|max:120',
            'departamentos_json' => 'nullable|string',
            'orden' => 'sometimes|integer|min:1|max:999',
            'elaboro_nombre' => 'nullable|string|max:120',
            'elaboro_cargo' => 'nullable|string|max:120',
            'reviso_nombre' => 'nullable|string|max:120',
            'reviso_cargo' => 'nullable|string|max:120',
            'vobo_nombre' => 'nullable|string|max:120',
            'vobo_cargo' => 'nullable|string|max:120',
            'activo' => 'nullable|boolean',
        ]);
        if (array_key_exists('tipo_planilla', $d)) $d['tipo_planilla'] = strtoupper((string) $d['tipo_planilla']);
        if (array_key_exists('activo', $d)) $d['activo'] = (bool) $d['activo'];
        $row->update($d);
        return response()->json(['success' => true, 'data' => $row->fresh(), 'message' => 'Grupo de planilla actualizado.']);
    }

    public function eliminarPlanillaGrupo(int $id): JsonResponse
    {
        $row = NomPlanillaGrupo::findOrFail($id);
        $row->delete();
        return response()->json(['success' => true, 'message' => 'Grupo de planilla eliminado.']);
    }

    public function listarPrestamos(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => NomPrestamoInterno::with(['empleado:id,codigo_empleado,nombres,apellidos', 'abonos'])->orderByDesc('id')->get()]);
    }

    public function guardarPrestamo(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'fecha_otorgamiento' => 'required|date',
            'monto_total' => 'required|numeric|min:0.01',
            'cuota_mensual' => 'required|numeric|min:0.01',
            'observaciones' => 'nullable|string|max:255',
        ]);
        $row = NomPrestamoInterno::create(array_merge($d, [
            'saldo_pendiente' => round((float) $d['monto_total'], 2),
            'estado' => 'ACTIVO',
            'usuario_id' => Auth::id(),
        ]));
        return response()->json(['success' => true, 'data' => $row], 201);
    }

    public function listarPlanillaIva(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $items = NomPlanillaIva::with('empleado:id,codigo_empleado,nombres,apellidos')->where('anio', $anio)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarPlanillaIva(Request $request): JsonResponse
    {
        $d = $request->validate([
            'empleado_id' => 'required|integer|exists:nom_empleados,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'credito_iva_anual' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:255',
        ]);
        $row = NomPlanillaIva::updateOrCreate(
            ['empleado_id' => $d['empleado_id'], 'anio' => $d['anio']],
            ['credito_iva_anual' => round((float) $d['credito_iva_anual'], 2), 'observaciones' => $d['observaciones'] ?? null, 'usuario_id' => Auth::id()]
        );
        return response()->json(['success' => true, 'data' => $row, 'message' => 'Crédito Planilla IVA guardado.']);
    }

    // ==================== PARAMETRIZACIÓN CONTABLE CON VIGENCIAS ====================

    public function listarParamContable(): JsonResponse
    {
        $items = NomParamContableVigencia::with('repartos.departamento')->orderByDesc('vigente_desde')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarParamContable(GuardarParamContableRequest $request): JsonResponse
    {
        try {
            $vig = $this->contabService->guardarVigencia($request->validated());
            return response()->json(['success' => true, 'data' => $vig, 'message' => 'Vigencia contable guardada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarParamContable(GuardarParamContableRequest $request, int $id): JsonResponse
    {
        try {
            $vig = $this->contabService->guardarVigencia($request->validated(), $id);
            return response()->json(['success' => true, 'data' => $vig, 'message' => 'Vigencia contable actualizada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== PERÍODOS Y PLANILLA ====================

    public function listarPeriodos(): JsonResponse
    {
        $items = NomPeriodo::with(['diario:id,numero_comprobante', 'diarioProvision:id,numero_comprobante'])
            ->withCount('detalles')
            ->orderByDesc('anio')->orderByDesc('mes')->orderByDesc('id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function verPeriodo(int $id): JsonResponse
    {
        $periodo = NomPeriodo::with(['detalles.empleado.departamento', 'diario:id,numero_comprobante', 'diarioProvision:id,numero_comprobante'])->findOrFail($id);
        return response()->json(['success' => true, 'data' => $periodo]);
    }

    public function procesarPeriodo(ProcesarPeriodoNominaRequest $request): JsonResponse
    {
        try {
            $periodo = $this->gestionService->procesarPeriodo($request->validated(), Auth::id());
            return response()->json(['success' => true, 'data' => $periodo, 'message' => "Planilla {$periodo->tipo} procesada correctamente."], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    public function cerrarPeriodo(int $id): JsonResponse
    {
        try {
            $periodo = $this->gestionService->cerrarPeriodo($id, Auth::id());
            return response()->json(['success' => true, 'data' => $periodo, 'message' => 'Período cerrado y contabilizado con pólizas separadas.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    public function reabrirPeriodo(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motivo' => 'required|string|min:5|max:255']);
        try {
            $periodo = $this->gestionService->reabrirPeriodo($id, $d['motivo'], Auth::id());
            return response()->json(['success' => true, 'data' => $periodo, 'message' => 'Período reabierto con auditoría.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    public function calcularPlanillaCompat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'base_minima_igss' => 'nullable|numeric|min:0',
        ]);
        $empleados = NomEmpleado::where('activo', true)->orderBy('apellidos')->get();
        $filas = $empleados->map(function ($e) use ($data) {
            $calc = $this->nominaService->calcularNominaMensual([
                'salario_ordinario' => (float) $e->salario_base,
                'bonificacion_incentivo' => (float) $e->bonificacion_incentivo,
                'jornada' => $e->jornada,
                'regimen_igss' => $e->regimen_igss,
                'base_minima_igss' => (float) ($data['base_minima_igss'] ?? 0),
            ]);
            return array_merge(['empleado_id' => $e->id, 'codigo_empleado' => $e->codigo_empleado, 'nombre' => $e->nombre_completo, 'dpi' => $e->dpi ?? '—', 'numero_igss' => $e->numero_igss ?? '—', 'puesto' => $e->puesto], $calc);
        })->all();

        return response()->json([
            'success' => true,
            'periodo' => "{$data['mes']}/{$data['anio']}",
            'total_devengado' => round(array_sum(array_column($filas, 'total_devengado')), 2),
            'total_igss_laboral' => round(array_sum(array_column($filas, 'igss_laboral')), 2),
            'total_isr' => round(array_sum(array_column($filas, 'isr_mensual')), 2),
            'total_neto' => round(array_sum(array_column($filas, 'salario_neto')), 2),
            'data' => $filas,
        ]);
    }

    // ==================== PRESTACIONES ====================

    public function listarPrestaciones(): JsonResponse
    {
        $items = NomPrestacionPago::with(['empleado:id,codigo_empleado,nombres,apellidos', 'diario:id,numero_comprobante'])->orderByDesc('fecha_pago')->orderByDesc('id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarPrestacion(RegistrarPrestacionRequest $request): JsonResponse
    {
        try {
            $pago = $this->gestionService->registrarPrestacion($request->validated(), Auth::id());
            return response()->json(['success' => true, 'data' => $pago, 'message' => "Prestación {$pago->tipo} registrada y contabilizada."], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    private function formatoError(RuntimeException $e): array
    {
        $cerrado = str_contains(strtoupper($e->getMessage()), 'CERRADO');
        return ['success' => false, 'code' => $cerrado ? 'PERIODO_CONTABLE_CERRADO' : 'ERROR_NOMINA', 'message' => $e->getMessage()];
    }
}
