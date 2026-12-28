<?php

namespace App\Http\Controllers;

use App\Models\CtbBanco;
use App\Models\CtbNomenclatura;
use App\Services\Bancos\ConciliacionBancariaService;
use App\Services\Contabilidad\PeriodoContableService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BancoOperacionController extends BaseReporteController
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ConciliacionBancariaService $conciliacionService
    ) {
    }

    // ==================== 1. CUENTAS BANCARIAS ====================

    public function listarCuentas(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $cuentas = CtbBanco::with(['cuentaContable:id,codigo_cuenta,nombre_cuenta', 'sucursal:id,nombre', 'moneda:id,codigo,simbolo'])
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderBy('nombre_banco')
            ->get();

        return response()->json(['success' => true, 'data' => $cuentas]);
    }

    public function guardarCuenta(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo_banco' => 'required|string|max:30',
            'nombre_banco' => 'required|string|max:120',
            'abreviatura' => 'nullable|string|max:30',
            'cuenta_contable_id' => 'required|integer|exists:ctb_nomenclatura,id',
            'numero_cuenta' => 'required|string|max:60',
            'tipo_cuenta' => 'required|string|max:40',
            'moneda_id' => 'nullable|integer',
            'saldo_inicial' => 'nullable|numeric',
            'correlativo_cheque_actual' => 'nullable|integer|min:1',
            'sucursal_id' => 'nullable|integer',
        ]);

        $cuentaContable = CtbNomenclatura::find($data['cuenta_contable_id']);
        if ($cuentaContable && isset($cuentaContable->acepta_movimientos) && !$cuentaContable->acepta_movimientos) {
            return response()->json(['success' => false, 'message' => 'Debe seleccionar una cuenta contable de detalle (que acepte movimientos).'], 422);
        }

        $saldoIni = round((float) ($data['saldo_inicial'] ?? 0), 2);
        $banco = CtbBanco::create([
            'codigo_banco' => $data['codigo_banco'],
            'nombre_banco' => $data['nombre_banco'],
            'cuenta_contable_id' => $data['cuenta_contable_id'],
            'numero_cuenta' => $data['numero_cuenta'],
            'tipo_cuenta' => $data['tipo_cuenta'],
            'moneda_id' => $data['moneda_id'] ?? 1,
            'saldo_inicial' => $saldoIni,
            'saldo_actual' => $saldoIni,
            'fecha_apertura' => now()->toDateString(),
            'estado' => true,
            'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
        ]);

        if (Schema::hasColumn('ctb_bancos', 'correlativo_cheque_actual')) {
            DB::table('ctb_bancos')->where('id', $banco->id)->update([
                'correlativo_cheque_actual' => (int) ($data['correlativo_cheque_actual'] ?? 1),
                'abreviatura' => $data['abreviatura'] ?? null,
            ]);
        }

        return response()->json(['success' => true, 'data' => $banco, 'message' => 'Cuenta bancaria registrada.'], 201);
    }

    // ==================== 2. CHEQUES VOUCHER Y MOVIMIENTOS ====================

    public function listarMovimientos(Request $request): JsonResponse
    {
        $cuentaId = $request->input('cuenta_bancaria_id');
        $tipo = $request->input('tipo');
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');

        $q = DB::table('banco_movimientos')
            ->join('ctb_bancos', 'ctb_bancos.id', '=', 'banco_movimientos.cuenta_bancaria_id')
            ->select('banco_movimientos.*', 'ctb_bancos.nombre_banco', 'ctb_bancos.numero_cuenta')
            ->when($cuentaId && $cuentaId !== 'todas', fn ($w) => $w->where('banco_movimientos.cuenta_bancaria_id', (int) $cuentaId))
            ->when($tipo && $tipo !== 'todos', fn ($w) => $w->where('banco_movimientos.tipo', $tipo))
            ->when($fechaInicio, fn ($w) => $w->whereDate('banco_movimientos.fecha', '>=', $fechaInicio))
            ->when($fechaFin, fn ($w) => $w->whereDate('banco_movimientos.fecha', '<=', $fechaFin))
            ->orderByDesc('banco_movimientos.fecha')
            ->orderByDesc('banco_movimientos.id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'data' => $q]);
    }

    public function registrarMovimiento(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'tipo' => 'required|in:CHEQUE,DEPOSITO,NOTA_CREDITO,NOTA_DEBITO,TRANSFERENCIA_SALIDA',
            'numero_documento' => 'required|string|max:60',
            'fecha' => 'required|date',
            'beneficiario' => 'nullable|string|max:180',
            'proveedor_id' => 'nullable|integer',
            'concepto' => 'required|string|max:255',
            'negociable' => 'nullable|boolean',
            'monto' => 'required|numeric|min:0.01',
            'cuenta_destino_id' => 'nullable|integer|exists:ctb_bancos,id',
            'idempotency_key' => 'nullable|string|max:100',
            'detalles' => 'nullable|array',
            'detalles.*.cuenta_contable_id' => 'required_with:detalles|integer|exists:ctb_nomenclatura,id',
            'detalles.*.descripcion' => 'nullable|string|max:200',
            'detalles.*.debe' => 'required_with:detalles|numeric|min:0',
            'detalles.*.haber' => 'nullable|numeric|min:0',
            'detalles.*.es_depreciable' => 'nullable|boolean',
            'detalles.*.af_categoria_id' => 'nullable|integer',
        ]);

        // Verificar idempotency_key para evitar doble emisión de cheque
        if (!empty($data['idempotency_key'])) {
            $existente = DB::table('banco_movimientos')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existente) {
                return response()->json(['success' => true, 'data' => $existente, 'message' => 'Operación ya registrada (idempotente).']);
            }
        }

        $cuenta = CtbBanco::findOrFail($data['cuenta_bancaria_id']);
        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $cuenta->sucursal_id);

        // Validar cheque único por cuenta
        if ($data['tipo'] === 'CHEQUE') {
            $dup = DB::table('banco_movimientos')
                ->where('cuenta_bancaria_id', $cuenta->id)
                ->where('tipo', 'CHEQUE')
                ->where('numero_documento', $data['numero_documento'])
                ->exists();
            if ($dup) {
                return response()->json(['success' => false, 'message' => "El cheque No. {$data['numero_documento']} ya existe en esta cuenta bancaria."], 422);
            }
        }

        $monto = round((float) $data['monto'], 2);
        $esSalida = in_array($data['tipo'], ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true);

        $movId = DB::transaction(function () use ($data, $cuenta, $monto, $esSalida) {
            $id = DB::table('banco_movimientos')->insertGetId([
                'cuenta_bancaria_id' => $cuenta->id,
                'sucursal_id' => $cuenta->sucursal_id,
                'tipo' => $data['tipo'],
                'numero_documento' => $data['numero_documento'],
                'fecha' => $data['fecha'],
                'beneficiario' => $data['beneficiario'] ?? null,
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'concepto' => $data['concepto'],
                'negociable' => (bool) ($data['negociable'] ?? true),
                'monto' => $monto,
                'estado' => 'EMITIDO',
                'conciliado' => false,
                'cuenta_destino_id' => $data['cuenta_destino_id'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'usuario_id' => Auth::id(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach (($data['detalles'] ?? []) as $det) {
                $detId = DB::table('banco_movimiento_detalles')->insertGetId([
                    'banco_movimiento_id' => $id,
                    'cuenta_contable_id' => $det['cuenta_contable_id'],
                    'descripcion' => $det['descripcion'] ?? $data['concepto'],
                    'debe' => round((float) ($det['debe'] ?? 0), 2),
                    'haber' => round((float) ($det['haber'] ?? 0), 2),
                    'es_depreciable' => (bool) ($det['es_depreciable'] ?? false),
                    'af_categoria_id' => $det['af_categoria_id'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Puente automático hacia bandeja de bienes depreciables (si ya existe la tabla de Fase 4)
                if (!empty($det['es_depreciable']) && Schema::hasTable('af_bandeja_pendientes')) {
                    DB::table('af_bandeja_pendientes')->insertOrIgnore([
                        'origen_modulo' => 'BANCOS',
                        'origen_id' => $id,
                        'origen_linea_id' => $detId,
                        'fecha_adquisicion' => $data['fecha'],
                        'descripcion' => $det['descripcion'] ?? $data['concepto'],
                        'costo_adquisicion' => round((float) ($det['debe'] ?? $monto), 2),
                        'af_categoria_id' => $det['af_categoria_id'] ?? null,
                        'proveedor_id' => $data['proveedor_id'] ?? null,
                        'sucursal_id' => $cuenta->sucursal_id,
                        'estado' => 'PENDIENTE',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // Actualizar saldo bancario y correlativo de cheques
            $nuevoSaldo = $esSalida ? round((float) $cuenta->saldo_actual - $monto, 2) : round((float) $cuenta->saldo_actual + $monto, 2);
            $cuenta->saldo_actual = $nuevoSaldo;
            $cuenta->save();

            if ($data['tipo'] === 'CHEQUE' && is_numeric($data['numero_documento']) && Schema::hasColumn('ctb_bancos', 'correlativo_cheque_actual')) {
                DB::table('ctb_bancos')->where('id', $cuenta->id)->update([
                    'correlativo_cheque_actual' => ((int) $data['numero_documento']) + 1,
                ]);
            }

            // Si es transferencia entre cuentas propias, crear la entrada espejo en la cuenta destino
            if ($data['tipo'] === 'TRANSFERENCIA_SALIDA' && !empty($data['cuenta_destino_id'])) {
                $dest = CtbBanco::findOrFail($data['cuenta_destino_id']);
                DB::table('banco_movimientos')->insert([
                    'cuenta_bancaria_id' => $dest->id,
                    'sucursal_id' => $dest->sucursal_id,
                    'tipo' => 'TRANSFERENCIA_ENTRADA',
                    'numero_documento' => $data['numero_documento'],
                    'fecha' => $data['fecha'],
                    'beneficiario' => $dest->nombre_banco,
                    'concepto' => 'Transferencia recibida de ' . $cuenta->nombre_banco . ' — ' . $data['concepto'],
                    'monto' => $monto,
                    'estado' => 'EMITIDO',
                    'conciliado' => false,
                    'usuario_id' => Auth::id(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $dest->saldo_actual = round((float) $dest->saldo_actual + $monto, 2);
                $dest->save();
            }

            return $id;
        });

        return response()->json(['success' => true, 'id' => $movId, 'message' => 'Movimiento bancario registrado correctamente.'], 201);
    }

    public function anularMovimiento(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['motivo' => 'required|string|min:4|max:255']);
        $mov = DB::table('banco_movimientos')->where('id', $id)->first();
        if (!$mov) {
            return response()->json(['success' => false, 'message' => 'Movimiento no encontrado.'], 404);
        }
        if ($mov->estado === 'ANULADO') {
            return response()->json(['success' => false, 'message' => 'El movimiento ya se encuentra anulado.'], 422);
        }

        $this->periodoService->asegurarPeriodoAbierto($mov->fecha, $mov->sucursal_id);

        DB::transaction(function () use ($mov, $data) {
            DB::table('banco_movimientos')->where('id', $mov->id)->update([
                'estado' => 'ANULADO',
                'motivo_anulacion' => $data['motivo'],
                'anulado_por' => Auth::id(),
                'anulado_en' => now(),
                'updated_at' => now(),
            ]);

            $cuenta = CtbBanco::find($mov->cuenta_bancaria_id);
            if ($cuenta) {
                $esSalida = in_array($mov->tipo, ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA'], true);
                $cuenta->saldo_actual = $esSalida
                    ? round((float) $cuenta->saldo_actual + (float) $mov->monto, 2)
                    : round((float) $cuenta->saldo_actual - (float) $mov->monto, 2);
                $cuenta->save();
            }
        });

        return response()->json(['success' => true, 'message' => 'Movimiento bancario anulado y saldo revertido.']);
    }

    public function chequeVoucherPdf(Request $request, int $id)
    {
        $mov = DB::table('banco_movimientos')
            ->join('ctb_bancos', 'ctb_bancos.id', '=', 'banco_movimientos.cuenta_bancaria_id')
            ->select('banco_movimientos.*', 'ctb_bancos.nombre_banco', 'ctb_bancos.numero_cuenta')
            ->where('banco_movimientos.id', $id)
            ->first();
        abort_if(!$mov, 404, 'Cheque no encontrado');

        $detalles = DB::table('banco_movimiento_detalles')
            ->join('ctb_nomenclatura', 'ctb_nomenclatura.id', '=', 'banco_movimiento_detalles.cuenta_contable_id')
            ->select('banco_movimiento_detalles.*', 'ctb_nomenclatura.codigo_cuenta', 'ctb_nomenclatura.nombre_cuenta')
            ->where('banco_movimiento_id', $id)
            ->get();

        $ctx = $this->obtenerContextoInstitucional($mov->sucursal_id);
        $detRows = '';
        foreach ($detalles as $d) {
            $detRows .= '<tr><td>' . e($d->codigo_cuenta) . '</td><td>' . e($d->nombre_cuenta) . '</td><td>' . e($d->descripcion) . '</td><td style="text-align:right;">Q ' . number_format((float) $d->debe, 2) . '</td><td style="text-align:right;">Q ' . number_format((float) $d->haber, 2) . '</td></tr>';
        }

        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            . '@page{margin:14mm 14mm;}body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#0f172a;}'
            . '.cheque-box{border:1.5px solid #1e3a8a;padding:12px;margin-bottom:16px;border-radius:4px;}'
            . '.neg{color:#b91c1c;font-weight:bold;font-size:10px;text-align:right;}'
            . 'table{width:100%;border-collapse:collapse;margin-top:8px;}th{background:#0f172a;color:#fff;padding:5px;text-align:left;font-size:8px;}td{border:1px solid #cbd5e1;padding:5px;font-size:8.5px;}'
            . '.firmas{margin-top:40px;} .firmas td{border:none;text-align:center;padding:24px 14px 0;} .l{border-top:1px solid #334155;padding-top:4px;font-size:8px;}'
            . '</style></head><body>'
            . '<div class="cheque-box">'
            . '<div style="font-size:12px;font-weight:bold;color:#1e3a8a;">' . e($ctx['empresa']) . ' — CHEQUE VOUCHER</div>'
            . '<div style="margin-top:4px;"><strong>Banco:</strong> ' . e($mov->nombre_banco) . ' | <strong>Cuenta:</strong> ' . e($mov->numero_cuenta) . ' | <strong>Cheque No.:</strong> ' . e($mov->numero_documento) . '</div>'
            . '<div style="margin-top:6px;"><strong>Fecha:</strong> ' . Carbon::parse($mov->fecha)->format('d/m/Y') . ' &nbsp;&nbsp;|&nbsp;&nbsp; <strong>Monto:</strong> <span style="font-size:12px;font-weight:bold;">Q ' . number_format((float) $mov->monto, 2) . '</span></div>'
            . '<div style="margin-top:6px;"><strong>Páguese a la orden de:</strong> ' . e($mov->beneficiario ?: 'Portador') . '</div>'
            . '<div style="margin-top:4px;"><strong>Concepto:</strong> ' . e($mov->concepto) . '</div>'
            . (!$mov->negociable ? '<div class="neg">NO NEGOCIABLE</div>' : '')
            . '</div>'
            . '<strong>Detalle Contable del Voucher</strong>'
            . '<table><thead><tr><th>Código</th><th>Cuenta</th><th>Descripción</th><th style="text-align:right;">Debe</th><th style="text-align:right;">Haber</th></tr></thead><tbody>' . ($detRows ?: '<tr><td colspan="5" style="text-align:center;">Asiento automático contra cuenta bancaria</td></tr>') . '</tbody></table>'
            . '<table class="firmas"><tr><td><div class="l">Elaboró</div></td><td><div class="l">Autorizó</div></td><td><div class="l">Recibí Conforme</div></td></tr></table>'
            . '</body></html>';

        $pdf = Pdf::loadHTML($html)->setPaper('A4', 'portrait');
        return $request->boolean('inline') ? $pdf->stream("cheque-{$mov->numero_documento}.pdf") : $pdf->download("cheque-{$mov->numero_documento}.pdf");
    }

    // ==================== 3. CHEQUES EN COMPENSACIÓN ====================

    public function listarChequesRecibidos(Request $request): JsonResponse
    {
        $items = DB::table('banco_cheques_recibidos')
            ->join('ctb_bancos', 'ctb_bancos.id', '=', 'banco_cheques_recibidos.cuenta_bancaria_id')
            ->select('banco_cheques_recibidos.*', 'ctb_bancos.nombre_banco', 'ctb_bancos.numero_cuenta')
            ->orderByDesc('banco_cheques_recibidos.fecha_recepcion')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarChequeRecibido(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'numero_cheque' => 'required|string|max:60',
            'banco_emisor' => 'required|string|max:120',
            'librador' => 'nullable|string|max:180',
            'fecha_recepcion' => 'required|date',
            'monto' => 'required|numeric|min:0.01',
        ]);

        $id = DB::table('banco_cheques_recibidos')->insertGetId([
            'cuenta_bancaria_id' => $data['cuenta_bancaria_id'],
            'numero_cheque' => $data['numero_cheque'],
            'banco_emisor' => $data['banco_emisor'],
            'librador' => $data['librador'] ?? null,
            'fecha_recepcion' => $data['fecha_recepcion'],
            'monto' => round((float) $data['monto'], 2),
            'estado' => 'EN_COMPENSACION',
            'usuario_id' => Auth::id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'id' => $id, 'message' => 'Cheque registrado en compensación.'], 201);
    }

    public function resolverChequeRecibido(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'estado' => 'required|in:ACREDITADO,RECHAZADO',
            'motivo_rechazo' => 'nullable|string|max:255',
        ]);

        $chq = DB::table('banco_cheques_recibidos')->where('id', $id)->first();
        if (!$chq || $chq->estado !== 'EN_COMPENSACION') {
            return response()->json(['success' => false, 'message' => 'Cheque no disponible en compensación.'], 422);
        }

        DB::transaction(function () use ($chq, $data) {
            DB::table('banco_cheques_recibidos')->where('id', $chq->id)->update([
                'estado' => $data['estado'],
                'fecha_resolucion' => now()->toDateString(),
                'motivo_rechazo' => $data['motivo_rechazo'] ?? null,
                'updated_at' => now(),
            ]);

            if ($data['estado'] === 'ACREDITADO') {
                $cuenta = CtbBanco::find($chq->cuenta_bancaria_id);
                if ($cuenta) {
                    $cuenta->saldo_actual = round((float) $cuenta->saldo_actual + (float) $chq->monto, 2);
                    $cuenta->save();
                }
            }
        });

        return response()->json(['success' => true, 'message' => "Cheque marcado como {$data['estado']}."]);
    }

    // ==================== 4. CONCILIACIÓN BANCARIA INTERACTIVA ====================

    public function vistaPreviaConciliacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'saldo_banco' => 'nullable|numeric',
            'ajustes' => 'nullable|numeric',
        ]);

        $cuenta = CtbBanco::findOrFail($data['cuenta_bancaria_id']);
        $corte = Carbon::create($data['anio'], $data['mes'], 1)->endOfMonth()->toDateString();

        $movs = DB::table('banco_movimientos')
            ->where('cuenta_bancaria_id', $cuenta->id)
            ->where('estado', '!=', 'ANULADO')
            ->whereDate('fecha', '<=', $corte)
            ->orderBy('fecha')
            ->get();

        $entradas = $movs->whereIn('tipo', ['DEPOSITO', 'NOTA_CREDITO', 'TRANSFERENCIA_ENTRADA']);
        $salidas = $movs->whereIn('tipo', ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA']);

        $saldoLibros = round((float) $cuenta->saldo_inicial + (float) $entradas->sum('monto') - (float) $salidas->sum('monto'), 2);
        $depTransito = round((float) $entradas->where('conciliado', false)->sum('monto'), 2);
        $chqCirculacion = round((float) $salidas->where('conciliado', false)->sum('monto'), 2);

        $cuadre = $this->conciliacionService->calcularCuadre(
            $saldoLibros,
            (float) ($data['saldo_banco'] ?? $saldoLibros),
            $depTransito,
            $chqCirculacion,
            (float) ($data['ajustes'] ?? 0)
        );

        return response()->json([
            'success' => true,
            'cuenta' => $cuenta,
            'fecha_corte' => $corte,
            'cuadre' => $cuadre,
            'movimientos' => $movs,
        ]);
    }

    public function guardarConciliacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'saldo_banco' => 'required|numeric',
            'ajustes' => 'nullable|numeric',
            'movimientos_conciliados' => 'nullable|array',
            'movimientos_conciliados.*' => 'integer',
            'observaciones' => 'nullable|string',
        ]);

        $cuenta = CtbBanco::findOrFail($data['cuenta_bancaria_id']);
        $corte = Carbon::create($data['anio'], $data['mes'], 1)->endOfMonth()->toDateString();

        $cuadre = DB::transaction(function () use ($data, $cuenta, $corte) {
            $ids = $data['movimientos_conciliados'] ?? [];
            DB::table('banco_movimientos')
                ->where('cuenta_bancaria_id', $cuenta->id)
                ->where('estado', '!=', 'ANULADO')
                ->whereDate('fecha', '<=', $corte)
                ->update(['conciliado' => false]);

            if (!empty($ids)) {
                DB::table('banco_movimientos')
                    ->where('cuenta_bancaria_id', $cuenta->id)
                    ->whereIn('id', $ids)
                    ->update(['conciliado' => true, 'estado' => 'COBRADO_CONCILIADO']);
            }

            $movs = DB::table('banco_movimientos')
                ->where('cuenta_bancaria_id', $cuenta->id)
                ->where('estado', '!=', 'ANULADO')
                ->whereDate('fecha', '<=', $corte)
                ->get();

            $entradas = $movs->whereIn('tipo', ['DEPOSITO', 'NOTA_CREDITO', 'TRANSFERENCIA_ENTRADA']);
            $salidas = $movs->whereIn('tipo', ['CHEQUE', 'NOTA_DEBITO', 'TRANSFERENCIA_SALIDA']);

            $saldoLibros = round((float) $cuenta->saldo_inicial + (float) $entradas->sum('monto') - (float) $salidas->sum('monto'), 2);
            $depTransito = round((float) $entradas->where('conciliado', false)->sum('monto'), 2);
            $chqCirculacion = round((float) $salidas->where('conciliado', false)->sum('monto'), 2);

            $res = $this->conciliacionService->calcularCuadre(
                $saldoLibros,
                (float) $data['saldo_banco'],
                $depTransito,
                $chqCirculacion,
                (float) ($data['ajustes'] ?? 0)
            );

            DB::table('banco_conciliaciones')->updateOrInsert(
                ['cuenta_bancaria_id' => $cuenta->id, 'anio' => $data['anio'], 'mes' => $data['mes']],
                [
                    'fecha_corte' => $corte,
                    'saldo_libros' => $res['saldo_libros'],
                    'saldo_banco' => $res['saldo_banco'],
                    'depositos_transito' => $res['depositos_transito'],
                    'cheques_circulacion' => $res['cheques_circulacion'],
                    'ajustes' => $res['ajustes'],
                    'diferencia' => $res['diferencia'],
                    'estado' => $res['cuadra'] ? 'CONCILIADA' : 'BORRADOR',
                    'observaciones' => $data['observaciones'] ?? null,
                    'usuario_id' => Auth::id(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            return $res;
        });

        return response()->json(['success' => true, 'cuadre' => $cuadre, 'message' => $cuadre['cuadra'] ? 'Conciliación cuadrada y guardada.' : 'Conciliación guardada como borrador (con diferencia).']);
    }
}
