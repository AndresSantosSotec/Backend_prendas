<?php

namespace App\Http\Controllers;

use App\Http\Requests\Nominas\GuardarIgssParametroRequest;
use App\Http\Requests\Nominas\GuardarIsrParametroRequest;
use App\Http\Requests\Nominas\GuardarRepartoContableRequest;
use App\Models\Nominas\NomActividadCosto;
use App\Models\Nominas\NomIgssComplementoCuenta;
use App\Models\Nominas\NomIgssParametro;
use App\Models\Nominas\NomIgssRegimenDepto;
use App\Models\Nominas\NomIsrParametro;
use App\Models\Nominas\NomRepartoContable;
use App\Services\Nominas\NominaParametrizacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class NominaParametrizacionController extends Controller
{
    public function __construct(
        private readonly NominaParametrizacionService $paramService
    ) {
    }

    public function resumen(Request $request): JsonResponse
    {
        $fechaCorte = $request->input('fecha_corte');
        return response()->json([
            'success' => true,
            'data' => $this->paramService->obtenerResumen5Pestanas($fechaCorte ? (string) $fechaCorte : null),
        ]);
    }

    public function resolver(Request $request): JsonResponse
    {
        $d = $request->validate([
            'fecha_corte' => 'nullable|date',
            'departamento_id' => 'nullable|integer|min:1',
            'regimen_fallback' => 'nullable|in:GENERAL,SOLO_EMA,EXENTO',
        ]);

        $fechaCorte = (string) ($d['fecha_corte'] ?? now()->toDateString());
        $departamentoId = isset($d['departamento_id']) ? (int) $d['departamento_id'] : null;
        $regimenFallback = (string) ($d['regimen_fallback'] ?? 'GENERAL');

        try {
            return response()->json([
                'success' => true,
                'data' => $this->paramService->resolverTodo($fechaCorte, $departamentoId, $regimenFallback),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== TASAS IGSS ====================

    public function listarTasasIgss(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => NomIgssParametro::orderByDesc('vigente_desde')->orderBy('regimen')->get(),
        ]);
    }

    public function guardarTasaIgss(GuardarIgssParametroRequest $request): JsonResponse
    {
        try {
            $row = $this->paramService->guardarTasaIgss($request->validated());
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Tasa IGSS guardada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarTasaIgss(GuardarIgssParametroRequest $request, int $id): JsonResponse
    {
        try {
            $existing = NomIgssParametro::findOrFail($id);
            $merged = array_merge($existing->only([
                'vigente_desde', 'regimen', 'tasa_laboral', 'tasa_patronal',
                'tasa_intecap', 'tasa_irtra', 'tasa_complemento', 'base_minima', 'activo',
            ]), $request->validated());
            if (is_object($merged['vigente_desde'])) {
                $merged['vigente_desde'] = $merged['vigente_desde']->toDateString();
            }
            $row = $this->paramService->guardarTasaIgss($merged, $id);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Tasa IGSS actualizada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarTasaIgss(int $id): JsonResponse
    {
        $this->paramService->eliminarTasaIgss($id);
        return response()->json(['success' => true, 'message' => 'Tasa IGSS eliminada.']);
    }

    // ==================== RÉGIMEN IGSS POR DEPARTAMENTO ====================

    public function listarRegimenesIgssDepto(Request $request): JsonResponse
    {
        $items = NomIgssRegimenDepto::with('departamento:id,codigo,nombre')
            ->when($request->filled('departamento_id'), fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->orderByDesc('vigente_desde')->orderBy('departamento_id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarRegimenIgssDepto(Request $request): JsonResponse
    {
        $d = $request->validate([
            'departamento_id' => 'required|integer|exists:nom_departamentos,id',
            'vigente_desde' => 'required|date',
            'regimen' => 'required|in:GENERAL,SOLO_EMA',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $row = $this->paramService->guardarRegimenIgssDepto($d);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Régimen IGSS asignado al departamento.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarRegimenIgssDepto(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'departamento_id' => 'sometimes|integer|exists:nom_departamentos,id',
            'vigente_desde' => 'sometimes|date',
            'regimen' => 'sometimes|in:GENERAL,SOLO_EMA',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $existing = NomIgssRegimenDepto::findOrFail($id);
            $merged = array_merge($existing->only(['departamento_id', 'vigente_desde', 'regimen', 'activo']), $d);
            if (is_object($merged['vigente_desde'])) {
                $merged['vigente_desde'] = $merged['vigente_desde']->toDateString();
            }
            $row = $this->paramService->guardarRegimenIgssDepto($merged, $id);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Régimen IGSS de departamento actualizado.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarRegimenIgssDepto(int $id): JsonResponse
    {
        $this->paramService->eliminarRegimenIgssDepto($id);
        return response()->json(['success' => true, 'message' => 'Régimen IGSS de departamento eliminado.']);
    }

    // ==================== CUENTA COMPLEMENTO IGSS POR DEPARTAMENTO ====================

    public function listarCuentasComplementoIgss(Request $request): JsonResponse
    {
        $items = NomIgssComplementoCuenta::with([
            'departamento:id,codigo,nombre',
            'cuentaGasto:id,codigo_cuenta,nombre_cuenta',
        ])
            ->when($request->filled('departamento_id'), fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->orderByDesc('vigente_desde')->orderBy('departamento_id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarCuentaComplementoIgss(Request $request): JsonResponse
    {
        $d = $request->validate([
            'departamento_id' => 'required|integer|exists:nom_departamentos,id',
            'vigente_desde' => 'required|date',
            'cuenta_gasto_id' => 'required|integer|exists:ctb_nomenclatura,id',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $row = $this->paramService->guardarCuentaComplementoIgss($d);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Cuenta de complemento IGSS guardada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarCuentaComplementoIgss(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'departamento_id' => 'sometimes|integer|exists:nom_departamentos,id',
            'vigente_desde' => 'sometimes|date',
            'cuenta_gasto_id' => 'sometimes|integer|exists:ctb_nomenclatura,id',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $existing = NomIgssComplementoCuenta::findOrFail($id);
            $merged = array_merge($existing->only(['departamento_id', 'vigente_desde', 'cuenta_gasto_id', 'activo']), $d);
            if (is_object($merged['vigente_desde'])) {
                $merged['vigente_desde'] = $merged['vigente_desde']->toDateString();
            }
            $row = $this->paramService->guardarCuentaComplementoIgss($merged, $id);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Cuenta de complemento IGSS actualizada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarCuentaComplementoIgss(int $id): JsonResponse
    {
        $this->paramService->eliminarCuentaComplementoIgss($id);
        return response()->json(['success' => true, 'message' => 'Cuenta de complemento IGSS eliminada.']);
    }

    // ==================== PARÁMETROS ISR ====================

    public function listarParametrosIsr(Request $request): JsonResponse
    {
        $items = NomIsrParametro::when($request->has('departamento_id') && $request->input('departamento_id') !== '', fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->orderByDesc('vigente_desde')->orderBy('departamento_id')->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarParametroIsr(GuardarIsrParametroRequest $request): JsonResponse
    {
        try {
            $row = $this->paramService->guardarParametroIsr($request->validated());
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Parámetro ISR guardado.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarParametroIsr(GuardarIsrParametroRequest $request, int $id): JsonResponse
    {
        try {
            $existing = NomIsrParametro::findOrFail($id);
            $merged = array_merge($existing->only([
                'departamento_id', 'vigente_desde', 'tasa_primer_tramo', 'tasa_segundo_tramo',
                'deduccion_personal', 'limite_primer_tramo', 'tope_planilla_iva', 'activo',
            ]), $request->validated());
            if (is_object($merged['vigente_desde'])) {
                $merged['vigente_desde'] = $merged['vigente_desde']->toDateString();
            }
            $row = $this->paramService->guardarParametroIsr($merged, $id);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Parámetro ISR actualizado.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarParametroIsr(int $id): JsonResponse
    {
        $this->paramService->eliminarParametroIsr($id);
        return response()->json(['success' => true, 'message' => 'Parámetro ISR eliminado.']);
    }

    // ==================== ACTIVIDADES DE COSTO ====================

    public function listarActividadesCosto(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => NomActividadCosto::orderBy('codigo')->get(),
        ]);
    }

    public function guardarActividadCosto(Request $request): JsonResponse
    {
        $d = $request->validate([
            'codigo' => 'required|string|max:30',
            'nombre' => 'required|string|max:120',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $row = $this->paramService->guardarActividadCosto($d);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Actividad de costo creada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarActividadCosto(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'codigo' => 'sometimes|string|max:30',
            'nombre' => 'sometimes|string|max:120',
            'descripcion' => 'nullable|string|max:255',
            'activo' => 'nullable|boolean',
        ]);
        try {
            $existing = NomActividadCosto::findOrFail($id);
            $merged = array_merge($existing->only(['codigo', 'nombre', 'descripcion', 'activo']), $d);
            $row = $this->paramService->guardarActividadCosto($merged, $id);
            return response()->json(['success' => true, 'data' => $row, 'message' => 'Actividad de costo actualizada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarActividadCosto(int $id): JsonResponse
    {
        try {
            $this->paramService->eliminarActividadCosto($id);
            return response()->json(['success' => true, 'message' => 'Actividad de costo eliminada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== MATRIZ DE REPARTO CONTABLE ====================

    public function listarRepartoContable(Request $request): JsonResponse
    {
        $items = NomRepartoContable::with([
            'departamento:id,codigo,nombre',
            'actividadCosto:id,codigo,nombre',
            'cuentaContable:id,codigo_cuenta,nombre_cuenta',
        ])
            ->when($request->filled('departamento_id'), fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->when($request->filled('concepto'), fn ($q) => $q->where('concepto', strtolower((string) $request->input('concepto'))))
            ->when($request->filled('vigente_desde'), fn ($q) => $q->whereDate('vigente_desde', (string) $request->input('vigente_desde')))
            ->orderByDesc('vigente_desde')
            ->orderBy('departamento_id')
            ->orderBy('concepto')
            ->orderBy('id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarRepartoContable(GuardarRepartoContableRequest $request): JsonResponse
    {
        try {
            $res = $this->paramService->guardarMatrizReparto($request->validated(), Auth::id());
            return response()->json(['success' => true, 'data' => $res, 'message' => 'Matriz de reparto contable guardada.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarRepartoContable(Request $request): JsonResponse
    {
        $d = $request->validate([
            'departamento_id' => 'required|integer|exists:nom_departamentos,id',
            'concepto' => 'required|string',
            'vigente_desde' => 'required|date',
        ]);
        try {
            $count = $this->paramService->eliminarMatrizReparto(
                (int) $d['departamento_id'],
                (string) $d['concepto'],
                (string) $d['vigente_desde']
            );
            return response()->json(['success' => true, 'eliminadas' => $count, 'message' => 'Matriz de reparto eliminada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
