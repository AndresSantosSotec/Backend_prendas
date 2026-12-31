<?php

namespace App\Http\Controllers;

use App\Services\Reportes\Buro\BuroCredirefReportService;
use App\Services\Reportes\Buro\BuroDatosService;
use App\Services\Reportes\Buro\BuroTransUnionReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class BuroCreditoController extends BaseReporteController
{
    public function __construct(
        private readonly BuroCredirefReportService $crediref,
        private readonly BuroTransUnionReportService $transUnion,
        private readonly BuroDatosService $datos
    ) {
    }

    public function configuracion()
    {
        return response()->json([
            'status' => 1,
            'data' => [
                'crediref' => $this->datos->codigoInstitucion(1),
                'transunion' => $this->datos->codigoInstitucion(2),
                'instituciones' => Schema::hasTable('tb_buro_instituciones')
                    ? DB::table('tb_buro_instituciones')->orderBy('id')->get()
                    : [],
            ],
        ]);
    }

    public function guardarConfiguracion(Request $request)
    {
        $data = $request->validate([
            'crediref' => 'nullable|string|max:20',
            'transunion' => 'nullable|string|max:20',
        ]);

        if (!Schema::hasTable('tb_infoinstituciones_buro')) {
            return response()->json(['status' => 0, 'mensaje' => 'Falta la configuración de buró. Ejecuta las migraciones.'], 422);
        }

        foreach ([1 => 'crediref', 2 => 'transunion'] as $idBuro => $clave) {
            if (!array_key_exists($clave, $data)) {
                continue;
            }
            DB::table('tb_infoinstituciones_buro')->updateOrInsert(
                ['id_buro' => $idBuro, 'id_institucion' => 1],
                ['codigo' => trim((string) $data[$clave]) ?: null, 'updated_at' => now(), 'created_at' => now()]
            );
        }

        return $this->configuracion();
    }

    public function crediref(Request $request)
    {
        $data = $request->validate([
            'mes' => 'required|integer|min:1|max:12',
            'anio' => 'required|integer|min:2000|max:2100',
            'sucursal_id' => 'nullable',
        ]);

        try {
            $reporte = $this->crediref->generar((int) $data['mes'], (int) $data['anio'], [
                'sucursal_id' => $this->resolverSucursalPermitida($request),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['status' => 0, 'mensaje' => $e->getMessage()], 422);
        }

        return $this->respuestaArchivo($reporte['contenido'], $reporte['namefile'], 'txt', 'text/plain', $reporte['registros']);
    }

    public function transunion(Request $request)
    {
        $data = $request->validate([
            'fecha_fin' => 'required|date',
            'alcance' => 'nullable|in:consolidado,agencia,region',
            'sucursal_id' => 'nullable',
            'region' => 'nullable|string|max:80',
            'fuente_fondos' => 'nullable|string|max:40',
            'estado' => 'nullable|in:todos,vigentes,cancelados',
            'asesor' => 'nullable|integer',
            'tipo' => 'nullable|in:txt,xlsx',
            'historico' => 'nullable|boolean',
        ]);

        $alcance = $data['alcance'] ?? 'consolidado';
        $sucursalId = $this->resolverSucursalPermitida($request);
        if ($alcance === 'agencia' && empty($data['sucursal_id']) && !$sucursalId) {
            return response()->json(['status' => 0, 'mensaje' => 'Selecciona la agencia para el alcance solicitado.'], 422);
        }
        if ($alcance === 'agencia' && !empty($data['sucursal_id'])) {
            $sucursalId = $sucursalId ?: (int) $data['sucursal_id'];
        }

        $reporte = $this->transUnion->generar([
            'fecha_fin' => Carbon::parse($data['fecha_fin'])->toDateString(),
            'sucursal_id' => $alcance === 'consolidado' ? $sucursalId : ($alcance === 'agencia' ? ($sucursalId ?: (int) ($data['sucursal_id'] ?? 0)) : $sucursalId),
            'region' => $alcance === 'region' ? ($data['region'] ?? null) : null,
            'fuente_fondos' => $data['fuente_fondos'] ?? null,
            'estado' => $data['estado'] ?? 'todos',
            'asesor_id' => $data['asesor'] ?? null,
            'tipo' => $data['tipo'] ?? 'txt',
            'historico' => (bool) ($data['historico'] ?? false),
        ]);

        return $this->respuestaArchivo($reporte['contenido'], $reporte['namefile'], $reporte['tipo'], $reporte['mime'], $reporte['registros']);
    }

    private function respuestaArchivo(string $contenido, string $namefile, string $tipo, string $mime, int $registros)
    {
        $extension = $tipo === 'xlsx' ? 'xlsx' : 'txt';

        return response()->json([
            'status' => 1,
            'mensaje' => 'Reporte generado correctamente',
            'namefile' => $namefile,
            'tipo' => $tipo,
            'registros' => $registros,
            'data' => 'data:' . $mime . ';base64,' . base64_encode($contenido),
            'filename' => $namefile . '.' . $extension,
        ]);
    }
}
