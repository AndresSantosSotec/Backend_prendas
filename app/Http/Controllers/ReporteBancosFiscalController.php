<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Models\OtroGastoMovimiento;
use App\Models\Venta;
use App\Services\ContabilidadService;
use App\Services\Reportes\CalculoPrendarioReporteService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReporteBancosFiscalController extends BaseReporteController
{
    public function __construct(
        private readonly CalculoPrendarioReporteService $calculoService,
        private readonly ContabilidadService $contabilidadService
    ) {
    }

    // =========================================================================
    // 6.5 FLUJO DE EFECTIVO
    // =========================================================================

    private function buildFlujoEfectivoData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $pagosQ = CreditoMovimiento::where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);
        $empenosQ = CreditoPrendario::whereNotIn('estado', ['anulado', 'rechazado'])
            ->whereBetween('fecha_desembolso', [$fechaInicio, $fechaFin]);
        $ventasQ = Venta::whereNotIn('estado', ['cancelada', 'anulada'])
            ->whereDate('fecha_venta', '>=', $fechaInicio)->whereDate('fecha_venta', '<=', $fechaFin);
        $comprasQ = Compra::whereNotIn('estado', ['anulada', 'cancelada'])
            ->whereDate('created_at', '>=', $fechaInicio)->whereDate('created_at', '<=', $fechaFin);
        $otrosQ = OtroGastoMovimiento::where('estado', '!=', 'anulado')
            ->whereDate('fecha', '>=', $fechaInicio)->whereDate('fecha', '<=', $fechaFin);

        if ($sucursalId) {
            $pagosQ->where('sucursal_id', $sucursalId);
            $empenosQ->where('sucursal_id', $sucursalId);
            $ventasQ->where('sucursal_id', $sucursalId);
            $comprasQ->where('sucursal_id', $sucursalId);
            $otrosQ->where('sucursal_id', $sucursalId);
        }

        $pagos = $pagosQ->get();
        $empenos = $empenosQ->get();
        $ventas = $ventasQ->get();
        $compras = $comprasQ->get();
        $otros = $otrosQ->get();

        $entInt = round((float) $pagos->sum('interes') + (float) $pagos->sum('mora') + (float) $pagos->sum('otros_cargos'), 2);
        $entCap = round((float) $pagos->sum('capital'), 2);
        $entVta = round((float) $ventas->sum('total_pagado'), 2);
        $entOtr = round((float) $otros->where('tipo', 'ingreso')->sum('monto'), 2);
        $salEmp = round((float) $empenos->sum(fn ($c) => (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0)), 2);
        $salCmp = round((float) $compras->sum('monto_pagado'), 2);
        $salGas = round((float) $otros->where('tipo', 'egreso')->sum('monto'), 2);

        $items = [
            ['seccion' => 'Actividades de Operación', 'concepto' => 'Cobro de Intereses, Mora y Almacenaje', 'entrada' => $entInt, 'salida' => 0.0, 'neto' => $entInt],
            ['seccion' => 'Actividades de Operación', 'concepto' => 'Ventas de Prendas / Mercadería', 'entrada' => $entVta, 'salida' => 0.0, 'neto' => $entVta],
            ['seccion' => 'Actividades de Operación', 'concepto' => 'Otros Ingresos Operativos', 'entrada' => $entOtr, 'salida' => 0.0, 'neto' => $entOtr],
            ['seccion' => 'Actividades de Operación', 'concepto' => 'Gastos Operativos y Caja Chica', 'entrada' => 0.0, 'salida' => $salGas, 'neto' => -$salGas],
            ['seccion' => 'Actividades de Cartera / Inversión', 'concepto' => 'Recuperación de Capital Prendario', 'entrada' => $entCap, 'salida' => 0.0, 'neto' => $entCap],
            ['seccion' => 'Actividades de Cartera / Inversión', 'concepto' => 'Colocación de Nuevos Empeños (Desembolsos)', 'entrada' => 0.0, 'salida' => $salEmp, 'neto' => -$salEmp],
            ['seccion' => 'Actividades de Cartera / Inversión', 'concepto' => 'Compras Directas de Prendas', 'entrada' => 0.0, 'salida' => $salCmp, 'neto' => -$salCmp],
        ];

        $totalEntradas = round($entInt + $entCap + $entVta + $entOtr, 2);
        $totalSalidas = round($salEmp + $salCmp + $salGas, 2);
        $flujoNeto = round($totalEntradas - $totalSalidas, 2);

        $estadisticas = compact('totalEntradas', 'totalSalidas', 'flujoNeto');

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function flujoEfectivo(Request $request, string $formato = 'json')
    {
        $d = $this->buildFlujoEfectivoData($request);
        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $d['items'], 'estadisticas' => $d['estadisticas']]);
        }
        $headers = ['Sección', 'Concepto', 'Entradas (+)', 'Salidas (-)', 'Flujo Neto'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['seccion'], $i['concepto'], 'Q ' . number_format($i['entrada'], 2), 'Q ' . number_format($i['salida'], 2), 'Q ' . number_format($i['neto'], 2)], $d['items']);
            return $this->renderPdfInstitucional(
                $request,
                'Estado de Flujo de Efectivo',
                "Período: {$d['fechaInicio']} al {$d['fechaFin']}",
                ['Entradas' => 'Q ' . number_format($d['estadisticas']['totalEntradas'], 2), 'Salidas' => 'Q ' . number_format($d['estadisticas']['totalSalidas'], 2), 'Flujo Neto' => 'Q ' . number_format($d['estadisticas']['flujoNeto'], 2)],
                $headers,
                $rows,
                "flujo-efectivo-{$d['fechaInicio']}-al-{$d['fechaFin']}.pdf",
                [2, 3, 4],
                ['TOTALES', '', 'Q ' . number_format($d['estadisticas']['totalEntradas'], 2), 'Q ' . number_format($d['estadisticas']['totalSalidas'], 2), 'Q ' . number_format($d['estadisticas']['flujoNeto'], 2)],
                'portrait',
                ['Contador General', 'Gerencia General']
            );
        }
        $rows = array_map(fn ($i) => [$i['seccion'], $i['concepto'], (float) $i['entrada'], (float) $i['salida'], (float) $i['neto']], $d['items']);
        $summary = [['TOTALES', '', (float) $d['estadisticas']['totalEntradas'], (float) $d['estadisticas']['totalSalidas'], (float) $d['estadisticas']['flujoNeto']]];
        return $this->descargarExcelInstitucional($request, 'Flujo Efectivo', 'Estado de Flujo de Efectivo', "Período: {$d['fechaInicio']} al {$d['fechaFin']}", ['Flujo Neto' => (float) $d['estadisticas']['flujoNeto']], $headers, $rows, $summary, "Flujo_Efectivo_{$d['fechaInicio']}_al_{$d['fechaFin']}.xlsx", [2, 3, 4]);
    }

    // =========================================================================
    // 6.6 LIBRO BANCOS Y SALDO CORRIDO
    // =========================================================================

    private function buildLibroBancosData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $saldoInicial = (float) ($request->input('saldo_inicial') ?? 0);

        $movsQ = CreditoMovimiento::with(['creditoPrendario.cliente', 'sucursal'])
            ->where('estado', 'activo')
            ->whereIn('forma_pago', ['transferencia', 'deposito_bancario', 'deposito', 'cheque', 'tarjeta_debito', 'tarjeta_credito'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);

        if ($sucursalId) {
            $movsQ->where('sucursal_id', $sucursalId);
        }

        $raw = [];
        foreach ($movsQ->orderBy('fecha_movimiento', 'asc')->orderBy('id', 'asc')->get() as $m) {
            $esSalida = $m->tipo_movimiento === 'desembolso';
            $raw[] = [
                'fecha' => $m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—',
                'documento' => (string) ($m->referencia_bancaria ?: $m->numero_cheque ?: $m->numero_recibo ?: $m->numero_movimiento),
                'banco' => (string) ($m->banco ?: ucfirst((string) $m->forma_pago)),
                'concepto' => ($esSalida ? 'Desembolso ' : 'Cobro ') . ($m->creditoPrendario?->numero_credito ?? '') . ' - ' . trim(($m->creditoPrendario?->cliente?->nombres ?? '') . ' ' . ($m->creditoPrendario?->cliente?->apellidos ?? '')),
                'deposito' => $esSalida ? 0.0 : (float) $m->monto_total,
                'retiro' => $esSalida ? (float) $m->monto_total : 0.0,
            ];
        }

        $items = $this->calculoService->calcularSaldoCorridoBancos($saldoInicial, $raw);
        $totalDep = round(array_sum(array_column($items, 'deposito')), 2);
        $totalRet = round(array_sum(array_column($items, 'retiro')), 2);
        $saldoFinal = round($saldoInicial + $totalDep - $totalRet, 2);

        $estadisticas = [
            'movimientos' => count($items),
            'saldo_inicial' => round($saldoInicial, 2),
            'total_depositos' => $totalDep,
            'total_retiros' => $totalRet,
            'saldo_final' => $saldoFinal,
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function libroBancos(Request $request, string $formato = 'json')
    {
        if ($request->filled('cuenta_bancaria_id')) {
            return app(BancoOperacionController::class)->reporteLibroBancos($request, $formato);
        }

        $d = $this->buildLibroBancosData($request);
        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $d['items'], 'estadisticas' => $d['estadisticas']]);
        }
        $headers = ['Fecha', 'Referencia / Boleta', 'Banco / Medio', 'Concepto', 'Depósitos / NC', 'Cheques / ND', 'Saldo Corrido'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['fecha'], $i['documento'], $i['banco'], mb_strimwidth($i['concepto'], 0, 48, '...'), 'Q ' . number_format($i['deposito'], 2), 'Q ' . number_format($i['retiro'], 2), 'Q ' . number_format($i['saldo_corrido'], 2)], $d['items']);
            return $this->renderPdfInstitucional(
                $request,
                'Libro Bancos y Saldos al Corte',
                "Período: {$d['fechaInicio']} al {$d['fechaFin']}",
                ['Depósitos' => 'Q ' . number_format($d['estadisticas']['total_depositos'], 2), 'Retiros' => 'Q ' . number_format($d['estadisticas']['total_retiros'], 2), 'Saldo Final' => 'Q ' . number_format($d['estadisticas']['saldo_final'], 2)],
                $headers,
                $rows,
                "libro-bancos-{$d['fechaInicio']}-al-{$d['fechaFin']}.pdf",
                [4, 5, 6],
                ['TOTALES', $d['estadisticas']['movimientos'] . ' movs', '', '', 'Q ' . number_format($d['estadisticas']['total_depositos'], 2), 'Q ' . number_format($d['estadisticas']['total_retiros'], 2), 'Q ' . number_format($d['estadisticas']['saldo_final'], 2)],
                'landscape',
                ['Tesorería', 'Contabilidad']
            );
        }
        $rows = array_map(fn ($i) => [$i['fecha'], $i['documento'], $i['banco'], $i['concepto'], (float) $i['deposito'], (float) $i['retiro'], (float) $i['saldo_corrido']], $d['items']);
        $summary = [['TOTALES', $d['estadisticas']['movimientos'] . ' movs', '', '', (float) $d['estadisticas']['total_depositos'], (float) $d['estadisticas']['total_retiros'], (float) $d['estadisticas']['saldo_final']]];
        return $this->descargarExcelInstitucional($request, 'Libro Bancos', 'Libro Bancos y Saldos al Corte', "Período: {$d['fechaInicio']} al {$d['fechaFin']}", ['Saldo Final' => (float) $d['estadisticas']['saldo_final']], $headers, $rows, $summary, "Libro_Bancos_{$d['fechaInicio']}_al_{$d['fechaFin']}.xlsx", [4, 5, 6], [], [1]);
    }

    // =========================================================================
    // 6.7 CAJA CHICA Y OTROS INGRESOS / EGRESOS
    // =========================================================================

    private function buildCajaChicaData(Request $request): array
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $q = OtroGastoMovimiento::with(['tipo_gasto', 'user:id,name', 'sucursal:id,nombre'])
            ->where('estado', '!=', 'anulado')
            ->whereDate('fecha', '>=', $fechaInicio)
            ->whereDate('fecha', '<=', $fechaFin);

        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }
        if ($request->filled('tipo') && in_array(strtolower((string) $request->tipo), ['ingreso', 'egreso'], true)) {
            $q->where('tipo', strtolower((string) $request->tipo));
        }
        if ($request->filled('user_id')) {
            $q->where('user_id', (int) $request->user_id);
        }

        $items = $q->orderByDesc('fecha')->orderByDesc('id')->get()->map(function ($g) {
            $tipo = strtoupper((string) ($g->tipo ?? 'EGRESO'));
            $monto = round((float) $g->monto, 2);
            $usuarioNombre = $g->user?->name ?? 'Sistema';
            return [
                'fecha' => $g->fecha ? Carbon::parse($g->fecha)->format('d/m/Y') : '—',
                'tipo' => $tipo,
                'categoria' => $g->tipo_gasto?->nombre ?? 'General',
                'concepto' => (string) ($g->concepto ?: $g->descripcion ?: '—'),
                'forma_pago' => ucfirst((string) ($g->forma_pago ?? 'efectivo')),
                'documento' => (string) ($g->numero_recibo ?? '—'),
                'ingreso' => $tipo === 'INGRESO' ? $monto : 0.0,
                'egreso' => $tipo !== 'INGRESO' ? $monto : 0.0,
                'monto' => $monto,
                'usuario' => $usuarioNombre,
                'cajero' => $usuarioNombre,
                'sucursal' => $g->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $ingresos = round(array_sum(array_column($items, 'ingreso')), 2);
        $egresos = round(array_sum(array_column($items, 'egreso')), 2);

        $estadisticas = [
            'movimientos' => count($items),
            'total_ingresos' => $ingresos,
            'total_egresos' => $egresos,
            'neto' => round($ingresos - $egresos, 2),
        ];

        return compact('items', 'estadisticas', 'fechaInicio', 'fechaFin');
    }

    public function cajaChica(Request $request, string $formato = 'json')
    {
        $d = $this->buildCajaChicaData($request);
        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $d['items'], 'estadisticas' => $d['estadisticas']]);
        }
        $headers = ['Fecha', 'Tipo', 'Categoría', 'Concepto', 'Forma Pago', 'Recibo', 'Ingreso', 'Egreso', 'Registrado Por', 'Sucursal'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [
                $i['fecha'],
                $i['tipo'],
                $i['categoria'],
                mb_strimwidth($i['concepto'], 0, 40, '...'),
                $i['forma_pago'],
                $i['documento'],
                $i['ingreso'] > 0 ? 'Q ' . number_format($i['ingreso'], 2) : '—',
                $i['egreso'] > 0 ? 'Q ' . number_format($i['egreso'], 2) : '—',
                $i['usuario'],
                $i['sucursal'],
            ], $d['items']);
            return $this->renderPdfInstitucional(
                $request,
                'Reporte de Caja Chica y Otros Ingresos / Egresos',
                "Período: {$d['fechaInicio']} al {$d['fechaFin']}",
                ['Ingresos' => 'Q ' . number_format($d['estadisticas']['total_ingresos'], 2), 'Egresos' => 'Q ' . number_format($d['estadisticas']['total_egresos'], 2), 'Neto' => 'Q ' . number_format($d['estadisticas']['neto'], 2)],
                $headers,
                $rows,
                "caja-chica-otros-gastos-{$d['fechaInicio']}-al-{$d['fechaFin']}.pdf",
                [6, 7],
                ['TOTALES', $d['estadisticas']['movimientos'] . ' movs', '', '', '', '', 'Q ' . number_format($d['estadisticas']['total_ingresos'], 2), 'Q ' . number_format($d['estadisticas']['total_egresos'], 2), 'Neto: Q ' . number_format($d['estadisticas']['neto'], 2), '']
            );
        }
        $rows = array_map(fn ($i) => [
            $i['fecha'],
            $i['tipo'],
            $i['categoria'],
            $i['concepto'],
            $i['forma_pago'],
            $i['documento'],
            (float) $i['ingreso'],
            (float) $i['egreso'],
            $i['usuario'],
            $i['sucursal'],
        ], $d['items']);
        $summary = [['TOTALES', $d['estadisticas']['movimientos'] . ' movs', '', '', '', '', (float) $d['estadisticas']['total_ingresos'], (float) $d['estadisticas']['total_egresos'], 'Neto: Q ' . number_format($d['estadisticas']['neto'], 2), '']];
        return $this->descargarExcelInstitucional($request, 'Caja Chica y Gastos', 'Reporte de Caja Chica y Otros Ingresos / Egresos', "Período: {$d['fechaInicio']} al {$d['fechaFin']}", ['Ingresos' => (float) $d['estadisticas']['total_ingresos'], 'Egresos' => (float) $d['estadisticas']['total_egresos'], 'Neto' => (float) $d['estadisticas']['neto']], $headers, $rows, $summary, "Caja_Chica_Otros_Gastos_{$d['fechaInicio']}_al_{$d['fechaFin']}.xlsx", [6, 7], [], [5, 8]);
    }

    // =========================================================================
    // 6.8 LIBRO DE VENTAS Y LIBRO DE COMPRAS SAT / FEL (IVA 12% GUATEMALA)
    // =========================================================================

    public function libroVentasFel(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $q = Venta::with(['cliente', 'sucursal'])
            ->whereNotIn('estado', ['cancelada', 'anulada'])
            ->whereDate('fecha_venta', '>=', $fechaInicio)
            ->whereDate('fecha_venta', '<=', $fechaFin);
        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }

        $items = $q->orderBy('fecha_venta', 'asc')->get()->map(function ($v) {
            $total = round((float) $v->total_final, 2);
            $base = round($total / 1.12, 2);
            $iva = round($total - $base, 2);
            return [
                'fecha' => $v->fecha_venta ? Carbon::parse($v->fecha_venta)->format('d/m/Y') : '—',
                'tipo_comprobante' => (string) ($v->tipo_comprobante ?: 'FEL'),
                'documento' => (string) ($v->numero_documento ?: $v->codigo_venta),
                'nit' => (string) ($v->nit ?: $v->cliente?->nit ?: 'C/F'),
                'cliente' => $v->cliente ? trim(($v->cliente->nombres ?? '') . ' ' . ($v->cliente->apellidos ?? '')) : 'Consumidor Final',
                'base_imponible' => $base,
                'iva' => $iva,
                'total' => $total,
                'sucursal' => $v->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $totBase = round(array_sum(array_column($items, 'base_imponible')), 2);
        $totIva = round(array_sum(array_column($items, 'iva')), 2);
        $totVenta = round(array_sum(array_column($items, 'total')), 2);
        $estadisticas = ['documentos' => count($items), 'base_imponible' => $totBase, 'iva_debito' => $totIva, 'total_ventas' => $totVenta];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $estadisticas]);
        }
        $headers = ['Fecha', 'Tipo', 'Serie / Documento', 'NIT', 'Cliente', 'Base Imponible', 'IVA (12%)', 'Total Facturado', 'Sucursal'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['fecha'], $i['tipo_comprobante'], $i['documento'], $i['nit'], mb_strimwidth($i['cliente'], 0, 32, '...'), 'Q ' . number_format($i['base_imponible'], 2), 'Q ' . number_format($i['iva'], 2), 'Q ' . number_format($i['total'], 2), $i['sucursal']], $items);
            return $this->renderPdfInstitucional($request, 'Libro de Ventas (SAT / FEL Guatemala)', "Período: {$fechaInicio} al {$fechaFin}", ['Documentos' => count($items), 'Base' => 'Q ' . number_format($totBase, 2), 'IVA Débito 12%' => 'Q ' . number_format($totIva, 2), 'Total' => 'Q ' . number_format($totVenta, 2)], $headers, $rows, "libro-ventas-fel-{$fechaInicio}-al-{$fechaFin}.pdf", [5, 6, 7], ['TOTALES', count($items) . ' docs', '', '', '', 'Q ' . number_format($totBase, 2), 'Q ' . number_format($totIva, 2), 'Q ' . number_format($totVenta, 2), ''], 'landscape', ['Perito Contador']);
        }
        $rows = array_map(fn ($i) => [$i['fecha'], $i['tipo_comprobante'], $i['documento'], $i['nit'], $i['cliente'], (float) $i['base_imponible'], (float) $i['iva'], (float) $i['total'], $i['sucursal']], $items);
        $summary = [['TOTALES', count($items) . ' docs', '', '', '', $totBase, $totIva, $totVenta, '']];
        return $this->descargarExcelInstitucional($request, 'Libro Ventas FEL', 'Libro de Ventas (SAT / FEL Guatemala)', "Período: {$fechaInicio} al {$fechaFin}", ['IVA Débito' => $totIva, 'Total' => $totVenta], $headers, $rows, $summary, "Libro_Ventas_FEL_{$fechaInicio}_al_{$fechaFin}.xlsx", [5, 6, 7], [], [2, 3]);
    }

    public function libroComprasFel(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);

        $q = Compra::with(['cliente', 'sucursal'])
            ->whereNotIn('estado', ['anulada', 'cancelada'])
            ->whereDate('created_at', '>=', $fechaInicio)
            ->whereDate('created_at', '<=', $fechaFin);
        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }

        $items = $q->orderBy('created_at', 'asc')->get()->map(function ($c) {
            $total = round((float) $c->monto_pagado, 2);
            $base = round($total / 1.12, 2);
            $iva = round($total - $base, 2);
            return [
                'fecha' => $c->created_at ? $c->created_at->format('d/m/Y') : '—',
                'documento' => (string) ($c->codigo_compra ?: 'CMP-' . $c->id),
                'nit' => (string) ($c->cliente?->nit ?: $c->cliente?->dpi ?: 'C/F'),
                'proveedor' => $c->cliente ? trim(($c->cliente->nombres ?? '') . ' ' . ($c->cliente->apellidos ?? '')) : 'Vendedor Directo',
                'descripcion' => (string) ($c->descripcion ?? 'Compra de Prenda'),
                'base_imponible' => $base,
                'iva' => $iva,
                'total' => $total,
                'sucursal' => $c->sucursal?->nombre ?? '—',
            ];
        })->values()->all();

        $totBase = round(array_sum(array_column($items, 'base_imponible')), 2);
        $totIva = round(array_sum(array_column($items, 'iva')), 2);
        $totCompra = round(array_sum(array_column($items, 'total')), 2);
        $estadisticas = ['documentos' => count($items), 'base_imponible' => $totBase, 'iva_credito' => $totIva, 'total_compras' => $totCompra];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $estadisticas]);
        }
        $headers = ['Fecha', 'Documento', 'NIT / DPI', 'Proveedor / Cliente', 'Descripción', 'Base Imponible', 'IVA (12%)', 'Total Compra', 'Sucursal'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['fecha'], $i['documento'], $i['nit'], mb_strimwidth($i['proveedor'], 0, 28, '...'), mb_strimwidth($i['descripcion'], 0, 32, '...'), 'Q ' . number_format($i['base_imponible'], 2), 'Q ' . number_format($i['iva'], 2), 'Q ' . number_format($i['total'], 2), $i['sucursal']], $items);
            return $this->renderPdfInstitucional($request, 'Libro de Compras (SAT / FEL Guatemala)', "Período: {$fechaInicio} al {$fechaFin}", ['Documentos' => count($items), 'Base' => 'Q ' . number_format($totBase, 2), 'IVA Crédito 12%' => 'Q ' . number_format($totIva, 2), 'Total' => 'Q ' . number_format($totCompra, 2)], $headers, $rows, "libro-compras-fel-{$fechaInicio}-al-{$fechaFin}.pdf", [5, 6, 7], ['TOTALES', count($items) . ' docs', '', '', '', 'Q ' . number_format($totBase, 2), 'Q ' . number_format($totIva, 2), 'Q ' . number_format($totCompra, 2), ''], 'landscape', ['Perito Contador']);
        }
        $rows = array_map(fn ($i) => [$i['fecha'], $i['documento'], $i['nit'], $i['proveedor'], $i['descripcion'], (float) $i['base_imponible'], (float) $i['iva'], (float) $i['total'], $i['sucursal']], $items);
        $summary = [['TOTALES', count($items) . ' docs', '', '', '', $totBase, $totIva, $totCompra, '']];
        return $this->descargarExcelInstitucional($request, 'Libro Compras FEL', 'Libro de Compras (SAT / FEL Guatemala)', "Período: {$fechaInicio} al {$fechaFin}", ['IVA Crédito' => $totIva, 'Total' => $totCompra], $headers, $rows, $summary, "Libro_Compras_FEL_{$fechaInicio}_al_{$fechaFin}.xlsx", [5, 6, 7], [], [1, 2]);
    }

    // =========================================================================
    // 6.9 MONITOREO TRANSACCIONAL (EFECTIVO ALTO + RESCATES ANTICIPADOS)
    // =========================================================================

    public function monitoreoTransaccional(Request $request, string $formato = 'json')
    {
        $fechaInicio = $request->input('fecha_inicio') ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? $request->input('fecha_hasta') ?? now()->toDateString();
        $umbralEfectivo = (float) ($request->input('umbral_efectivo') ?: 10000);
        $sucursalId = $this->resolverSucursalPermitida($request);

        $q = CreditoMovimiento::with(['creditoPrendario.cliente', 'sucursal', 'usuario'])
            ->where('estado', 'activo')
            ->whereNotIn('tipo_movimiento', ['desembolso', 'reversion', 'cargo_mora', 'cargo_administracion'])
            ->whereDate('fecha_movimiento', '>=', $fechaInicio)
            ->whereDate('fecha_movimiento', '<=', $fechaFin);
        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }

        $items = [];
        foreach ($q->orderByDesc('fecha_movimiento')->get() as $m) {
            $cred = $m->creditoPrendario;
            $cli = $cred?->cliente;
            $esEfectivoAlto = strtolower((string) $m->forma_pago) === 'efectivo' && (float) $m->monto_total >= $umbralEfectivo;
            $esRescateAnticipado = false;
            $diasDesdeDesem = null;
            if ($m->tipo_movimiento === 'pago_total' && $cred?->fecha_desembolso && $m->fecha_movimiento) {
                $diasDesdeDesem = (int) Carbon::parse($cred->fecha_desembolso)->diffInDays(Carbon::parse($m->fecha_movimiento));
                $esRescateAnticipado = $diasDesdeDesem <= 7;
            }
            if (!$esEfectivoAlto && !$esRescateAnticipado) {
                continue;
            }
            $alerta = trim(($esEfectivoAlto ? 'Efectivo >= Q' . number_format($umbralEfectivo, 0) : '') . ($esEfectivoAlto && $esRescateAnticipado ? ' + ' : '') . ($esRescateAnticipado ? "Rescate Anticipado ({$diasDesdeDesem}d)" : ''));
            $items[] = [
                'fecha' => $m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—',
                'numero_credito' => (string) ($cred?->numero_credito ?? '—'),
                'cliente' => $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : '—',
                'dpi' => (string) ($cli?->dpi ?? '—'),
                'forma_pago' => ucfirst((string) ($m->forma_pago ?? 'efectivo')),
                'monto_total' => round((float) $m->monto_total, 2),
                'alerta' => $alerta,
                'cajero' => $m->usuario?->name ?? 'Sistema',
                'sucursal' => $m->sucursal?->nombre ?? '—',
            ];
        }

        $estadisticas = [
            'alertas_detectadas' => count($items),
            'monto_monitoreado' => round(array_sum(array_column($items, 'monto_total')), 2),
            'umbral_efectivo' => $umbralEfectivo,
        ];

        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $items, 'estadisticas' => $estadisticas]);
        }
        $headers = ['Fecha', 'Crédito', 'Cliente', 'DPI', 'Forma Pago', 'Monto', 'Motivo de Alerta PLA/IVE', 'Cajero', 'Sucursal'];
        if ($formato === 'pdf') {
            $rows = array_map(fn ($i) => [$i['fecha'], $i['numero_credito'], $i['cliente'], $i['dpi'], $i['forma_pago'], 'Q ' . number_format($i['monto_total'], 2), $i['alerta'], $i['cajero'], $i['sucursal']], $items);
            return $this->renderPdfInstitucional($request, 'Monitoreo Transaccional (PLA / IVE)', "Período: {$fechaInicio} al {$fechaFin} | Umbral Efectivo: Q " . number_format($umbralEfectivo, 2), ['Alertas' => count($items), 'Monto Total' => 'Q ' . number_format($estadisticas['monto_monitoreado'], 2)], $headers, $rows, "monitoreo-transaccional-{$fechaInicio}-al-{$fechaFin}.pdf", [5], ['TOTALES', count($items) . ' alertas', '', '', '', 'Q ' . number_format($estadisticas['monto_monitoreado'], 2), '', '', ''], 'landscape', ['Oficial de Cumplimiento']);
        }
        $rows = array_map(fn ($i) => [$i['fecha'], $i['numero_credito'], $i['cliente'], $i['dpi'], $i['forma_pago'], (float) $i['monto_total'], $i['alerta'], $i['cajero'], $i['sucursal']], $items);
        $summary = [['TOTALES', count($items) . ' alertas', '', '', '', (float) $estadisticas['monto_monitoreado'], '', '', '']];
        return $this->descargarExcelInstitucional($request, 'Monitoreo PLA-IVE', 'Monitoreo Transaccional (PLA / IVE)', "Período: {$fechaInicio} al {$fechaFin}", ['Alertas' => count($items)], $headers, $rows, $summary, "Monitoreo_Transaccional_{$fechaInicio}_al_{$fechaFin}.xlsx", [5], [], [1, 3]);
    }

    // =========================================================================
    // 6.11 BURÓ DE CRÉDITO (.XLSX ESTÁNDAR)
    // =========================================================================

    public function buroCreditoExcel(Request $request)
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $q = CreditoPrendario::with(['cliente', 'sucursal'])
            ->carteraActiva();
        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }

        $headers = ['DPI', 'NIT', 'Nombre Completo', 'No. Crédito', 'Fecha Otorgamiento', 'Fecha Vencimiento', 'Monto Original', 'Saldo Actual', 'Días Mora', 'Calificación', 'Sucursal'];
        $rows = $q->orderBy('id')->get()->map(function ($c) {
            $cli = $c->cliente;
            return [
                (string) ($cli?->dpi ?? ''),
                (string) ($cli?->nit ?? ''),
                $cli ? trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? '')) : '',
                (string) $c->numero_credito,
                $c->fecha_desembolso ? Carbon::parse($c->fecha_desembolso)->format('d/m/Y') : '',
                $c->fecha_vencimiento ? Carbon::parse($c->fecha_vencimiento)->format('d/m/Y') : '',
                (float) ($c->monto_desembolsado ?: $c->monto_aprobado ?: 0),
                (float) $c->capital_pendiente,
                (int) ($c->dias_mora ?? 0),
                (string) ($c->calificacion ?: 'A'),
                $c->sucursal?->nombre ?? '',
            ];
        })->values()->all();

        return $this->descargarExcelInstitucional(
            $request,
            'Buró de Crédito',
            'Exportación Estándar para Buró de Crédito',
            'Corte al ' . now()->format('d/m/Y'),
            ['Registros' => count($rows)],
            $headers,
            $rows,
            [],
            'Buro_Credito_' . now()->format('Y-m-d') . '.xlsx',
            [6, 7],
            [],
            [0, 1, 3]
        );
    }

    // =========================================================================
    // EXPORTS .XLSX NATIVOS PARA CONTABILIDAD (BALANCE COMPROB., ER, BG)
    // =========================================================================

    public function balanceComprobacionExcel(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $balance = $this->contabilidadService->obtenerBalanceComprobacion($fechaInicio, $fechaFin, $sucursalId);
        $cuentas = $balance['cuentas'] ?? [];

        $headers = ['Código Cuenta', 'Nombre de Cuenta', 'Tipo', 'Debe', 'Haber', 'Saldo Deudor', 'Saldo Acreedor'];
        $rows = array_map(fn ($c) => [
            (string) ($c['codigo_cuenta'] ?? ''), (string) ($c['nombre_cuenta'] ?? ''), (string) ($c['tipo'] ?? ''),
            (float) ($c['debe'] ?? 0), (float) ($c['haber'] ?? 0), (float) ($c['saldo_deudor'] ?? 0), (float) ($c['saldo_acreedor'] ?? 0),
        ], $cuentas);
        $tot = $balance['totales'] ?? [];
        $summary = [['TOTALES', '', '', (float) ($tot['debe'] ?? 0), (float) ($tot['haber'] ?? 0), (float) ($tot['saldo_deudor'] ?? 0), (float) ($tot['saldo_acreedor'] ?? 0)]];

        return $this->descargarExcelInstitucional($request, 'Balance Comprobación', 'Balance de Comprobación', "Período: {$fechaInicio} al {$fechaFin}", ['Total Debe' => (float) ($tot['debe'] ?? 0), 'Total Haber' => (float) ($tot['haber'] ?? 0)], $headers, $rows, $summary, "Balance_Comprobacion_{$fechaInicio}_al_{$fechaFin}.xlsx", [3, 4, 5, 6], [], [0]);
    }

    public function estadoResultadosExcel(Request $request)
    {
        $fechaInicio = $request->input('fecha_inicio') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $request->input('fecha_fin') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $er = $this->contabilidadService->obtenerEstadoResultados($fechaInicio, $fechaFin, $sucursalId);

        $headers = ['Rubro', 'Código', 'Cuenta', 'Monto'];
        $rows = [];
        foreach (($er['ingresos']['cuentas'] ?? []) as $c) {
            $rows[] = ['INGRESOS', (string) ($c['codigo_cuenta'] ?? ''), (string) ($c['nombre_cuenta'] ?? ''), (float) ($c['saldo'] ?? 0)];
        }
        foreach (($er['gastos']['cuentas'] ?? []) as $c) {
            $rows[] = ['GASTOS / COSTOS', (string) ($c['codigo_cuenta'] ?? ''), (string) ($c['nombre_cuenta'] ?? ''), (float) ($c['saldo'] ?? 0)];
        }
        $summary = [
            ['TOTAL INGRESOS', '', '', (float) ($er['ingresos']['total'] ?? 0)],
            ['TOTAL GASTOS', '', '', (float) ($er['gastos']['total'] ?? 0)],
            ['UTILIDAD / PÉRDIDA NETA', '', '', (float) ($er['utilidad_neta'] ?? 0)],
        ];

        return $this->descargarExcelInstitucional($request, 'Estado Resultados', 'Estado de Resultados', "Período: {$fechaInicio} al {$fechaFin}", ['Utilidad Neta' => (float) ($er['utilidad_neta'] ?? 0)], $headers, $rows, $summary, "Estado_Resultados_{$fechaInicio}_al_{$fechaFin}.xlsx", [3], [], [1]);
    }

    public function balanceGeneralExcel(Request $request)
    {
        $fechaCorte = $request->input('fecha_fin') ?? $request->input('fecha_corte') ?? now()->toDateString();
        $sucursalId = $this->resolverSucursalPermitida($request);
        $bg = $this->contabilidadService->obtenerBalanceGeneral($fechaCorte, $sucursalId);

        $headers = ['Grupo', 'Código', 'Cuenta', 'Saldo'];
        $rows = [];
        foreach (['activos' => 'ACTIVO', 'pasivos' => 'PASIVO', 'patrimonio' => 'PATRIMONIO'] as $key => $label) {
            foreach (($bg[$key]['cuentas'] ?? []) as $c) {
                $rows[] = [$label, (string) ($c['codigo_cuenta'] ?? ''), (string) ($c['nombre_cuenta'] ?? ''), (float) ($c['saldo'] ?? 0)];
            }
        }
        $summary = [
            ['TOTAL ACTIVO', '', '', (float) ($bg['activos']['total'] ?? 0)],
            ['TOTAL PASIVO + PATRIMONIO', '', '', round((float) ($bg['pasivos']['total'] ?? 0) + (float) ($bg['patrimonio']['total'] ?? 0), 2)],
        ];

        return $this->descargarExcelInstitucional($request, 'Balance General', 'Balance General', "Corte al: {$fechaCorte}", ['Total Activo' => (float) ($bg['activos']['total'] ?? 0)], $headers, $rows, $summary, "Balance_General_{$fechaCorte}.xlsx", [3], [], [1]);
    }
}

