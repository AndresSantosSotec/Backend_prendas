<?php

namespace App\Http\Controllers;

use App\Services\ActivosFijos\DepreciacionService;
use App\Services\Contabilidad\PeriodoContableService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ActivoFijoController extends BaseReporteController
{
    public function __construct(
        private readonly DepreciacionService $depService,
        private readonly PeriodoContableService $periodoService
    ) {
    }

    // ==================== CATEGORÍAS FISCALES GT ====================

    public function listarCategorias(): JsonResponse
    {
        $cats = DB::table('af_categorias')->where('activo', true)->orderBy('nombre')->get();
        if ($cats->isEmpty()) {
            // Semilla fiscal Decreto 10-2012 Art. 27 Guatemala si aún está vacía
            $defaults = [
                ['nombre' => 'Edificios e Instalaciones', 'prefijo' => 'AF-EDI', 'porcentaje_depreciacion_anual' => 5.00],
                ['nombre' => 'Mobiliario, Equipo y Vitrinas', 'prefijo' => 'AF-MOB', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Maquinaria, Bóvedas y Vehículos', 'prefijo' => 'AF-MAQ', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Herramientas y Básculas', 'prefijo' => 'AF-HER', 'porcentaje_depreciacion_anual' => 25.00],
                ['nombre' => 'Equipo de Cómputo y CCTV', 'prefijo' => 'AF-COM', 'porcentaje_depreciacion_anual' => 33.33],
                ['nombre' => 'Terrenos (No Depreciable)', 'prefijo' => 'AF-TER', 'porcentaje_depreciacion_anual' => 0.00],
            ];
            foreach ($defaults as $d) {
                DB::table('af_categorias')->insert(array_merge($d, ['activo' => true, 'created_at' => now(), 'updated_at' => now()]));
            }
            $cats = DB::table('af_categorias')->where('activo', true)->orderBy('nombre')->get();
        }
        return response()->json(['success' => true, 'data' => $cats]);
    }

    // ==================== BANDEJA DE BIENES DEPRECIABLES PENDIENTES ====================

    public function listarBandejaPendientes(): JsonResponse
    {
        $items = DB::table('af_bandeja_pendientes')
            ->where('estado', 'PENDIENTE')
            ->orderByDesc('fecha_adquisicion')
            ->get();

        return response()->json(['success' => true, 'data' => $items, 'total_pendientes' => $items->count()]);
    }

    // ==================== MAESTRO DE ACTIVOS FIJOS ====================

    public function listarActivos(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $items = DB::table('af_activos')
            ->join('af_categorias', 'af_categorias.id', '=', 'af_activos.af_categoria_id')
            ->select('af_activos.*', 'af_categorias.nombre as categoria_nombre', 'af_categorias.porcentaje_depreciacion_anual')
            ->when($sucursalId, fn ($q) => $q->where('af_activos.sucursal_id', $sucursalId))
            ->orderByDesc('af_activos.id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarActivo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'af_categoria_id' => 'required|integer|exists:af_categorias,id',
            'nombre' => 'required|string|max:180',
            'descripcion' => 'nullable|string|max:255',
            'marca' => 'nullable|string|max:80',
            'modelo' => 'nullable|string|max:80',
            'serie' => 'nullable|string|max:100',
            'ubicacion' => 'nullable|string|max:140',
            'responsable_nombre' => 'nullable|string|max:160',
            'sucursal_id' => 'nullable|integer',
            'proveedor_id' => 'nullable|integer',
            'fecha_adquisicion' => 'required|date',
            'costo_adquisicion' => 'required|numeric|min:0.01',
            'valor_residual' => 'nullable|numeric|min:0',
            'bandeja_pendiente_id' => 'nullable|integer',
        ]);

        $cat = DB::table('af_categorias')->find($data['af_categoria_id']);
        $seq = DB::table('af_activos')->where('af_categoria_id', $cat->id)->count() + 1;
        $codigo = ($cat->prefijo ?: 'AF') . '-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
        $costo = round((float) $data['costo_adquisicion'], 2);

        $id = DB::transaction(function () use ($data, $codigo, $costo) {
            $afId = DB::table('af_activos')->insertGetId([
                'codigo_inventario' => $codigo,
                'af_categoria_id' => $data['af_categoria_id'],
                'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'marca' => $data['marca'] ?? null,
                'modelo' => $data['modelo'] ?? null,
                'serie' => $data['serie'] ?? null,
                'ubicacion' => $data['ubicacion'] ?? null,
                'responsable_nombre' => $data['responsable_nombre'] ?? null,
                'fecha_adquisicion' => $data['fecha_adquisicion'],
                'costo_adquisicion' => $costo,
                'valor_residual' => round((float) ($data['valor_residual'] ?? 0), 2),
                'depreciacion_acumulada' => 0.00,
                'valor_en_libros' => $costo,
                'estado' => 'ACTIVO',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!empty($data['bandeja_pendiente_id'])) {
                DB::table('af_bandeja_pendientes')
                    ->where('id', $data['bandeja_pendiente_id'])
                    ->update(['estado' => 'CAPITALIZADO', 'activo_fijo_id' => $afId, 'updated_at' => now()]);
            }

            return $afId;
        });

        return response()->json(['success' => true, 'id' => $id, 'codigo_inventario' => $codigo, 'message' => 'Activo fijo registrado.'], 201);
    }

    // ==================== 6 MOVIMIENTOS DE CICLO DE VIDA ====================

    public function registrarMovimiento(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'tipo' => 'required|in:traslado_sucursal,cambio_responsable,mantenimiento,retorno_mantenimiento,mejora,baja',
            'fecha' => 'required|date',
            'valor_nuevo' => 'nullable|string|max:180',
            'monto' => 'nullable|numeric|min:0',
            'observaciones' => 'nullable|string|max:255',
        ]);

        $activo = DB::table('af_activos')->find($id);
        if (!$activo || $activo->estado === 'BAJA') {
            return response()->json(['success' => false, 'message' => 'Activo no disponible o ya dado de baja.'], 422);
        }

        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $activo->sucursal_id);

        DB::transaction(function () use ($activo, $data) {
            $updates = ['updated_at' => now()];
            $valorAnt = null;

            switch ($data['tipo']) {
                case 'cambio_responsable':
                    $valorAnt = $activo->responsable_nombre;
                    $updates['responsable_nombre'] = $data['valor_nuevo'];
                    break;
                case 'traslado_sucursal':
                    $valorAnt = (string) $activo->sucursal_id;
                    $updates['sucursal_id'] = is_numeric($data['valor_nuevo']) ? (int) $data['valor_nuevo'] : $activo->sucursal_id;
                    break;
                case 'mantenimiento':
                    $valorAnt = $activo->estado;
                    $updates['estado'] = 'MANTENIMIENTO';
                    break;
                case 'retorno_mantenimiento':
                    $valorAnt = $activo->estado;
                    $updates['estado'] = 'ACTIVO';
                    break;
                case 'mejora':
                    $mejora = round((float) ($data['monto'] ?? 0), 2);
                    $valorAnt = (string) $activo->costo_adquisicion;
                    $updates['costo_adquisicion'] = round((float) $activo->costo_adquisicion + $mejora, 2);
                    $updates['valor_en_libros'] = round((float) $activo->valor_en_libros + $mejora, 2);
                    break;
                case 'baja':
                    $valorAnt = $activo->estado;
                    $updates['estado'] = 'BAJA';
                    $updates['fecha_baja'] = $data['fecha'];
                    $updates['motivo_baja'] = $data['observaciones'] ?? 'Baja de activo';
                    $updates['valor_venta_baja'] = round((float) ($data['monto'] ?? 0), 2);
                    break;
            }

            DB::table('af_activos')->where('id', $activo->id)->update($updates);
            DB::table('af_movimientos')->insert([
                'activo_fijo_id' => $activo->id,
                'tipo' => $data['tipo'],
                'fecha' => $data['fecha'],
                'valor_anterior' => $valorAnt,
                'valor_nuevo' => $data['valor_nuevo'] ?? ($updates['estado'] ?? null),
                'monto' => round((float) ($data['monto'] ?? 0), 2),
                'observaciones' => $data['observaciones'] ?? null,
                'usuario_id' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Movimiento de activo fijo registrado.']);
    }

    // ==================== MOTOR DE DEPRECIACIÓN MENSUAL (VISTA PREVIA + EJECUCIÓN) ====================

    public function ejecutarDepreciacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'solo_vista_previa' => 'nullable|boolean',
        ]);

        $soloPreview = (bool) ($data['solo_vista_previa'] ?? false);
        $fechaCorte = Carbon::create($data['anio'], $data['mes'], 1)->endOfMonth();
        if (!$soloPreview) {
            $this->periodoService->asegurarPeriodoAbierto($fechaCorte);
        }

        $activos = DB::table('af_activos')
            ->join('af_categorias', 'af_categorias.id', '=', 'af_activos.af_categoria_id')
            ->select('af_activos.*', 'af_categorias.nombre as categoria_nombre', 'af_categorias.porcentaje_depreciacion_anual')
            ->whereIn('af_activos.estado', ['ACTIVO', 'MANTENIMIENTO'])
            ->get();

        $detalle = [];
        $totalMes = 0.0;

        foreach ($activos as $a) {
            $yaCorrida = DB::table('af_depreciaciones')
                ->where('activo_fijo_id', $a->id)
                ->where('anio', $data['anio'])
                ->where('mes', $data['mes'])
                ->exists();
            if ($yaCorrida) {
                continue;
            }

            $calc = $this->depService->calcularPeriodo(
                (float) $a->costo_adquisicion,
                (float) $a->valor_residual,
                (float) $a->porcentaje_depreciacion_anual,
                (float) $a->depreciacion_acumulada,
                $a->fecha_adquisicion,
                $data['anio'],
                $data['mes']
            );

            if ($calc['monto_depreciacion'] <= 0) {
                continue;
            }

            $totalMes = round($totalMes + $calc['monto_depreciacion'], 2);
            $detalle[] = array_merge([
                'activo_fijo_id' => $a->id,
                'codigo_inventario' => $a->codigo_inventario,
                'nombre' => $a->nombre,
                'categoria' => $a->categoria_nombre,
            ], $calc);
        }

        if (!$soloPreview && !empty($detalle)) {
            DB::transaction(function () use ($detalle, $data) {
                foreach ($detalle as $d) {
                    DB::table('af_depreciaciones')->insert([
                        'activo_fijo_id' => $d['activo_fijo_id'],
                        'anio' => $data['anio'],
                        'mes' => $data['mes'],
                        'dias_periodo' => $d['dias_periodo'],
                        'dias_anio' => $d['dias_anio'],
                        'base_depreciable' => $d['base_depreciable'],
                        'monto_depreciacion' => $d['monto_depreciacion'],
                        'depreciacion_acumulada' => $d['depreciacion_acumulada'],
                        'valor_en_libros' => $d['valor_en_libros'],
                        'usuario_id' => Auth::id(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::table('af_activos')->where('id', $d['activo_fijo_id'])->update([
                        'depreciacion_acumulada' => $d['depreciacion_acumulada'],
                        'valor_en_libros' => $d['valor_en_libros'],
                        'updated_at' => now(),
                    ]);
                }
            });
        }

        return response()->json([
            'success' => true,
            'solo_vista_previa' => $soloPreview,
            'total_depreciacion' => $totalMes,
            'activos_procesados' => count($detalle),
            'data' => $detalle,
        ]);
    }

    // ==================== TARJETA DE RESPONSABILIDAD PDF ====================

    public function tarjetaResponsabilidadPdf(Request $request, int $id)
    {
        $a = DB::table('af_activos')
            ->join('af_categorias', 'af_categorias.id', '=', 'af_activos.af_categoria_id')
            ->select('af_activos.*', 'af_categorias.nombre as categoria_nombre')
            ->where('af_activos.id', $id)
            ->first();
        abort_if(!$a, 404, 'Activo fijo no encontrado');

        $ctx = $this->obtenerContextoInstitucional($a->sucursal_id);
        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            . '@page{margin:18mm 16mm;}body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#0f172a;}'
            . 'h1{font-size:14px;text-align:center;color:#1e3a8a;margin:0;} .sub{text-align:center;font-size:9px;color:#475569;margin-bottom:16px;}'
            . 'table{width:100%;border-collapse:collapse;margin:10px 0;} td{border:1px solid #cbd5e1;padding:6px;font-size:9.5px;}'
            . '.firmas{margin-top:46px;} .firmas td{border:none;text-align:center;padding:28px 18px 0;} .l{border-top:1px solid #334155;padding-top:4px;font-size:9px;}'
            . '</style></head><body>'
            . '<h1>' . e($ctx['empresa']) . '</h1>'
            . '<div class="sub">TARJETA DE RESPONSABILIDAD DE ACTIVO FIJO | ' . e($ctx['sucursal']) . '</div>'
            . '<table>'
            . '<tr><td><strong>Código Inventario:</strong> ' . e($a->codigo_inventario) . '</td><td><strong>Categoría:</strong> ' . e($a->categoria_nombre) . '</td></tr>'
            . '<tr><td colspan="2"><strong>Activo:</strong> ' . e($a->nombre) . '</td></tr>'
            . '<tr><td><strong>Marca / Modelo:</strong> ' . e(trim(($a->marca ?: '') . ' ' . ($a->modelo ?: '')) ?: '—') . '</td><td><strong>Serie:</strong> ' . e($a->serie ?: '—') . '</td></tr>'
            . '<tr><td><strong>Ubicación:</strong> ' . e($a->ubicacion ?: '—') . '</td><td><strong>Fecha Adquisición:</strong> ' . Carbon::parse($a->fecha_adquisicion)->format('d/m/Y') . '</td></tr>'
            . '<tr><td><strong>Costo Adquisición:</strong> Q ' . number_format((float) $a->costo_adquisicion, 2) . '</td><td><strong>Valor en Libros:</strong> Q ' . number_format((float) $a->valor_en_libros, 2) . '</td></tr>'
            . '<tr><td colspan="2"><strong>Responsable Asignado:</strong> ' . e($a->responsable_nombre ?: 'Sin asignar') . '</td></tr>'
            . '</table>'
            . '<p style="font-size:9px;">El colaborador abajo firmante recibe bajo su guarda y responsabilidad el bien institucional descrito, comprometiéndose a su buen uso, custodia y devolución al ser requerido.</p>'
            . '<table class="firmas"><tr><td><div class="l">Responsable Asignado<br>' . e($a->responsable_nombre ?: '') . '</div></td><td><div class="l">Administración / Inventarios<br>' . e($ctx['usuario']) . '</div></td></tr></table>'
            . '</body></html>';

        $pdf = Pdf::loadHTML($html)->setPaper('A4', 'portrait');
        return $request->boolean('inline') ? $pdf->stream("tarjeta-af-{$a->codigo_inventario}.pdf") : $pdf->download("tarjeta-af-{$a->codigo_inventario}.pdf");
    }
}
