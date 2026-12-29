<?php

namespace App\Http\Controllers;

use App\Models\Nominas\NomPoliza;
use App\Models\Nominas\NomProvisionMensual;
use App\Services\Nominas\NominaPolizaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use RuntimeException;

class NominaPolizaController extends Controller
{
    public function __construct(
        private readonly NominaPolizaService $polizaService
    ) {
    }

    public function estadoCierre(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
        ]);
        return response()->json([
            'success' => true,
            'data' => $this->polizaService->estadoCierreMensual(
                (int) $d['anio'],
                (int) $d['mes'],
                isset($d['sucursal_id']) ? (int) $d['sucursal_id'] : null
            ),
        ]);
    }

    public function registrarProvisiones(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
        ]);
        try {
            $res = $this->polizaService->registrarProvisionesMes(
                (int) $d['anio'],
                (int) $d['mes'],
                isset($d['departamento_id']) ? (int) $d['departamento_id'] : null,
                isset($d['sucursal_id']) ? (int) $d['sucursal_id'] : null,
                Auth::id()
            );
            return response()->json(['success' => true, 'data' => $res, 'message' => 'Provisiones mensuales registradas.'], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function resumenProvisiones(Request $request): JsonResponse
    {
        $items = NomProvisionMensual::with(['empleado:id,codigo_empleado,nombres,apellidos', 'diario:id,numero_comprobante'])
            ->when($request->filled('anio'), fn ($q) => $q->where('anio', (int) $request->input('anio')))
            ->when($request->filled('mes'), fn ($q) => $q->where('mes', (int) $request->input('mes')))
            ->when($request->filled('departamento_id'), fn ($q) => $q->where('departamento_id', (int) $request->input('departamento_id')))
            ->orderBy('anio')->orderBy('mes')->orderBy('empleado_id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'total_aguinaldo' => round((float) $items->sum('prov_aguinaldo'), 2),
                'total_bono14' => round((float) $items->sum('prov_bono14'), 2),
                'total_vacaciones' => round((float) $items->sum('prov_vacaciones'), 2),
                'total_indemnizacion' => round((float) $items->sum('prov_indemnizacion'), 2),
                'items' => $items,
            ],
        ]);
    }

    public function listarPolizas(Request $request): JsonResponse
    {
        $items = NomPoliza::with([
            'departamento:id,codigo,nombre',
            'sucursal:id,codigo,nombre',
            'diario:id,numero_comprobante',
            'diarioReverso:id,numero_comprobante',
        ])
            ->when($request->filled('anio'), fn ($q) => $q->where('anio', (int) $request->input('anio')))
            ->when($request->filled('mes'), fn ($q) => $q->where('mes', (int) $request->input('mes')))
            ->when($request->filled('tipo_poliza_nomina'), fn ($q) => $q->where('tipo_poliza_nomina', strtoupper((string) $request->input('tipo_poliza_nomina'))))
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', strtoupper((string) $request->input('estado'))))
            ->orderByDesc('id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function generarPoliza(Request $request): JsonResponse
    {
        $d = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'tipo_poliza_nomina' => 'required|in:ANTICIPO,MENSUAL,PRESTACION,PROVISION',
            'subtipo_prestacion' => 'nullable|in:AGUINALDO,BONO14,VACACIONES,FINIQUITO',
            'departamento_id' => 'nullable|integer|exists:nom_departamentos,id',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'fecha_poliza' => 'nullable|date',
            'glosa' => 'nullable|string|max:255',
        ]);
        try {
            $poliza = $this->polizaService->generarPolizaBorrador($d, Auth::id());
            return response()->json([
                'success' => true,
                'data' => $this->polizaService->verPoliza($poliza->id),
                'message' => "Póliza borrador {$poliza->codigo} generada.",
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function verPoliza(int $id): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->polizaService->verPoliza($id),
        ]);
    }

    public function contabilizarPoliza(int $id): JsonResponse
    {
        try {
            $poliza = $this->polizaService->contabilizarPoliza($id, Auth::id());
            return response()->json([
                'success' => true,
                'data' => $this->polizaService->verPoliza($poliza->id),
                'message' => "Póliza {$poliza->codigo} contabilizada en el libro diario.",
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
    }

    public function anularPoliza(Request $request, int $id): JsonResponse
    {
        $d = $request->validate(['motivo' => 'required|string|min:3|max:255']);
        try {
            $poliza = $this->polizaService->anularPoliza($id, $d['motivo'], Auth::id());
            return response()->json([
                'success' => true,
                'data' => $this->polizaService->verPoliza($poliza->id),
                'message' => "Póliza {$poliza->codigo} anulada.",
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoError($e), 422);
        }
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
