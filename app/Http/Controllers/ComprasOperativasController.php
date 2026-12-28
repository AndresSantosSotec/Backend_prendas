<?php

namespace App\Http\Controllers;

use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ComprasOperativasController extends BaseReporteController
{
    public function __construct(private readonly PeriodoContableService $periodoService)
    {
    }

    // ==================== PROVEEDORES AUTÓNOMOS ====================

    public function listarProveedores(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->input('buscar', ''));
        $items = DB::table('proveedores')
            ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w->where('razon_social', 'like', "%{$buscar}%")->orWhere('nit', 'like', "%{$buscar}%")->orWhere('nombre_comercial', 'like', "%{$buscar}%")))
            ->orderBy('razon_social')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarProveedor(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nit' => 'required|string|max:30',
            'razon_social' => 'required|string|max:180',
            'nombre_comercial' => 'nullable|string|max:180',
            'regimen_fiscal' => 'nullable|string|max:80',
            'telefono' => 'nullable|string|max:40',
            'direccion' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:120',
        ]);

        $id = DB::table('proveedores')->insertGetId([
            'nit' => strtoupper(trim($data['nit'])),
            'razon_social' => trim($data['razon_social']),
            'nombre_comercial' => $data['nombre_comercial'] ?? null,
            'regimen_fiscal' => $data['regimen_fiscal'] ?? 'General IVA',
            'telefono' => $data['telefono'] ?? null,
            'direccion' => $data['direccion'] ?? null,
            'email' => $data['email'] ?? null,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'data' => DB::table('proveedores')->find($id), 'message' => 'Proveedor registrado.'], 201);
    }

    // ==================== COMPRAS OPERATIVAS & CXP ====================

    public function listarComprasOperativas(Request $request): JsonResponse
    {
        $estado = $request->input('estado');
        $items = DB::table('compras_operativas')
            ->join('proveedores', 'proveedores.id', '=', 'compras_operativas.proveedor_id')
            ->select('compras_operativas.*', 'proveedores.nit as proveedor_nit', 'proveedores.razon_social as proveedor_nombre')
            ->when($estado && $estado !== 'todos', fn ($q) => $q->where('compras_operativas.estado', $estado))
            ->orderByDesc('compras_operativas.fecha_factura')
            ->limit(250)
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarCompraOperativa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'proveedor_id' => 'required|integer|exists:proveedores,id',
            'serie' => 'nullable|string|max:30',
            'numero_factura' => 'required|string|max:60',
            'fecha_factura' => 'required|date',
            'fecha_vencimiento' => 'nullable|date',
            'condicion_pago' => 'required|in:CONTADO,CREDITO',
            'clasificacion' => 'required|in:BIEN,SERVICIO,MIXTO',
            'exento' => 'nullable|numeric|min:0',
            'detalles' => 'required|array|min:1',
            'detalles.*.descripcion' => 'required|string|max:220',
            'detalles.*.tipo' => 'required|in:BIEN,SERVICIO',
            'detalles.*.cantidad' => 'required|numeric|min:0.01',
            'detalles.*.precio_unitario' => 'required|numeric|min:0.01',
            'detalles.*.es_depreciable' => 'nullable|boolean',
            'detalles.*.af_categoria_id' => 'nullable|integer',
        ]);

        $sucursalId = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
        $this->periodoService->asegurarPeriodoAbierto($data['fecha_factura'], $sucursalId);

        $total = 0.0;
        foreach ($data['detalles'] as $d) {
            $total += round((float) $d['cantidad'] * (float) $d['precio_unitario'], 2);
        }
        $exento = round((float) ($data['exento'] ?? 0), 2);
        $gravado = max(0.0, round($total - $exento, 2));
        $base = round($gravado / 1.12, 2);
        $iva = round($gravado - $base, 2);

        $esCredito = $data['condicion_pago'] === 'CREDITO';

        $id = DB::transaction(function () use ($data, $sucursalId, $total, $exento, $base, $iva, $esCredito) {
            $cmpId = DB::table('compras_operativas')->insertGetId([
                'proveedor_id' => $data['proveedor_id'],
                'sucursal_id' => $sucursalId,
                'serie' => $data['serie'] ?? null,
                'numero_factura' => $data['numero_factura'],
                'fecha_factura' => $data['fecha_factura'],
                'fecha_vencimiento' => $data['fecha_vencimiento'] ?? ($esCredito ? Carbon::parse($data['fecha_factura'])->addDays(30)->toDateString() : $data['fecha_factura']),
                'condicion_pago' => $data['condicion_pago'],
                'clasificacion' => $data['clasificacion'],
                'base_imponible' => $base,
                'iva' => $iva,
                'exento' => $exento,
                'total' => $total,
                'saldo_pendiente' => $esCredito ? $total : 0.00,
                'estado' => $esCredito ? 'PENDIENTE' : 'PAGADA',
                'usuario_id' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($data['detalles'] as $d) {
                $sub = round((float) $d['cantidad'] * (float) $d['precio_unitario'], 2);
                $detId = DB::table('compras_operativas_detalles')->insertGetId([
                    'compra_operativa_id' => $cmpId,
                    'descripcion' => $d['descripcion'],
                    'tipo' => $d['tipo'],
                    'cantidad' => $d['cantidad'],
                    'precio_unitario' => $d['precio_unitario'],
                    'subtotal' => $sub,
                    'es_depreciable' => (bool) ($d['es_depreciable'] ?? false),
                    'af_categoria_id' => $d['af_categoria_id'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Puente automático hacia Bandeja de Activos Fijos Pendientes
                if (!empty($d['es_depreciable']) && Schema::hasTable('af_bandeja_pendientes')) {
                    DB::table('af_bandeja_pendientes')->insertOrIgnore([
                        'origen_modulo' => 'COMPRAS_OPERATIVAS',
                        'origen_id' => $cmpId,
                        'origen_linea_id' => $detId,
                        'fecha_adquisicion' => $data['fecha_factura'],
                        'descripcion' => $d['descripcion'],
                        'costo_adquisicion' => round($sub / 1.12, 2),
                        'af_categoria_id' => $d['af_categoria_id'] ?? null,
                        'proveedor_id' => $data['proveedor_id'],
                        'sucursal_id' => $sucursalId,
                        'estado' => 'PENDIENTE',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $cmpId;
        });

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Factura operativa registrada.'], 201);
    }

    public function abonarCxP(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'fecha' => 'required|date',
            'forma_pago' => 'required|string|max:40',
            'referencia' => 'nullable|string|max:80',
            'monto' => 'required|numeric|min:0.01',
        ]);

        $cmp = DB::table('compras_operativas')->where('id', $id)->first();
        if (!$cmp || !in_array($cmp->estado, ['PENDIENTE', 'PARCIAL'], true)) {
            return response()->json(['success' => false, 'message' => 'La factura no tiene saldo pendiente.'], 422);
        }

        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $cmp->sucursal_id);

        $monto = round((float) $data['monto'], 2);
        if ($monto > (float) $cmp->saldo_pendiente + 0.01) {
            return response()->json(['success' => false, 'message' => 'El abono excede el saldo pendiente.'], 422);
        }

        DB::transaction(function () use ($cmp, $data, $monto) {
            DB::table('cxp_abonos')->insert([
                'compra_operativa_id' => $cmp->id,
                'fecha' => $data['fecha'],
                'forma_pago' => $data['forma_pago'],
                'referencia' => $data['referencia'] ?? null,
                'monto' => $monto,
                'usuario_id' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $nuevoSaldo = round(max(0.0, (float) $cmp->saldo_pendiente - $monto), 2);
            DB::table('compras_operativas')->where('id', $cmp->id)->update([
                'saldo_pendiente' => $nuevoSaldo,
                'estado' => $nuevoSaldo <= 0.01 ? 'PAGADA' : 'PARCIAL',
                'updated_at' => now(),
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Abono a Cuenta por Pagar registrado.']);
    }

    public function antiguedadCxP(Request $request, string $formato = 'json')
    {
        $hoy = Carbon::now()->startOfDay();
        $rows = DB::table('compras_operativas')
            ->join('proveedores', 'proveedores.id', '=', 'compras_operativas.proveedor_id')
            ->select('compras_operativas.*', 'proveedores.nit', 'proveedores.razon_social')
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
                'nit' => $r->nit,
                'proveedor' => $r->razon_social,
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
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => ['facturas' => count($items), 'saldo_total' => $totalPend]]);
        }

        $headers = ['NIT', 'Proveedor', 'Factura', 'F. Emisión', 'Vencimiento', 'Días', 'Tramo', 'Total', 'Saldo Pendiente'];
        if ($formato === 'pdf') {
            $pdfRows = array_map(fn ($i) => [$i['nit'], $i['proveedor'], $i['factura'], $i['fecha_factura'], $i['fecha_vencimiento'], $i['dias_atraso'] . 'd', $i['tramo'], 'Q ' . number_format($i['total'], 2), 'Q ' . number_format($i['saldo_pendiente'], 2)], $items);
            return $this->renderPdfInstitucional($request, 'Antigüedad de Saldos — Cuentas por Pagar (CxP)', 'Corte al ' . now()->format('d/m/Y'), ['Facturas' => count($items), 'Total por Pagar' => 'Q ' . number_format($totalPend, 2)], $headers, $pdfRows, 'antiguedad-cxp-' . now()->format('Y-m-d') . '.pdf', [5, 7, 8], ['TOTALES', count($items) . ' facturas', '', '', '', '', '', '', 'Q ' . number_format($totalPend, 2)]);
        }

        $xlsRows = array_map(fn ($i) => [$i['nit'], $i['proveedor'], $i['factura'], $i['fecha_factura'], $i['fecha_vencimiento'], (int) $i['dias_atraso'], $i['tramo'], (float) $i['total'], (float) $i['saldo_pendiente']], $items);
        return $this->descargarExcelInstitucional($request, 'Antigüedad CxP', 'Antigüedad de Saldos — Cuentas por Pagar', 'Corte al ' . now()->format('d/m/Y'), ['Total por Pagar' => $totalPend], $headers, $xlsRows, [['TOTALES', '', '', '', '', '', '', '', $totalPend]], 'Antiguedad_CxP_' . now()->format('Y-m-d') . '.xlsx', [7, 8], [], [0, 2]);
    }

    // ==================== NOTAS DE CRÉDITO FEL & RETENCIONES ====================

    public function listarNotasCreditoFel(): JsonResponse
    {
        $items = DB::table('fel_notas_credito')->orderByDesc('fecha_emision')->limit(200)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarNotaCreditoFel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'venta_id' => 'required|integer|exists:ventas,id',
            'monto' => 'required|numeric|min:0.01',
            'motivo' => 'required|string|min:5|max:255',
            'fecha_emision' => 'nullable|date',
        ]);

        $id = DB::table('fel_notas_credito')->insertGetId([
            'venta_id' => $data['venta_id'],
            'fecha_emision' => $data['fecha_emision'] ?? now()->toDateString(),
            'monto' => round((float) $data['monto'], 2),
            'motivo' => $data['motivo'],
            'estado' => 'REGISTRADA',
            'usuario_id' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Nota de Crédito FEL (NCRE) registrada.'], 201);
    }

    public function listarRetenciones(): JsonResponse
    {
        $items = DB::table('retenciones_fiscales')->orderByDesc('fecha')->limit(200)->get();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarRetencion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tipo' => 'required|in:ISR,IVA',
            'sentido' => 'required|in:SOPORTADA,PRACTICADA',
            'proveedor_id' => 'nullable|integer',
            'compra_operativa_id' => 'nullable|integer',
            'numero_constancia' => 'required|string|max:80',
            'fecha' => 'required|date',
            'base' => 'required|numeric|min:0.01',
            'porcentaje' => 'required|numeric|min:0.01|max:100',
        ]);

        $monto = round(((float) $data['base']) * (((float) $data['porcentaje']) / 100), 2);
        $id = DB::table('retenciones_fiscales')->insertGetId([
            'tipo' => $data['tipo'],
            'sentido' => $data['sentido'],
            'proveedor_id' => $data['proveedor_id'] ?? null,
            'compra_operativa_id' => $data['compra_operativa_id'] ?? null,
            'numero_constancia' => $data['numero_constancia'],
            'fecha' => $data['fecha'],
            'base' => round((float) $data['base'], 2),
            'porcentaje' => round((float) $data['porcentaje'], 2),
            'monto' => $monto,
            'usuario_id' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'monto' => $monto, 'message' => 'Retención fiscal registrada.'], 201);
    }
}
