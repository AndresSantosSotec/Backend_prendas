<?php

namespace App\Http\Controllers;

use App\Http\Requests\Bancos\ActualizarChequeRequest;
use App\Http\Requests\Bancos\ActualizarMovimientoBancarioRequest;
use App\Http\Requests\Bancos\AnularMovimientoBancarioRequest;
use App\Http\Requests\Bancos\GuardarBancoRequest;
use App\Http\Requests\Bancos\GuardarCatalogoChequeRequest;
use App\Http\Requests\Bancos\GuardarConciliacionRequest;
use App\Http\Requests\Bancos\GuardarCuentaBancariaRequest;
use App\Http\Requests\Bancos\GuardarSaldoBancoRequest;
use App\Http\Requests\Bancos\RegistrarChequeRecibidoRequest;
use App\Http\Requests\Bancos\RegistrarMovimientoBancarioRequest;
use App\Http\Requests\Bancos\ResolverChequeRecibidoRequest;
use App\Models\Bancos\BancoChequeRecibido;
use App\Models\Bancos\BancoConciliacion;
use App\Models\Bancos\BancoMovimiento;
use App\Models\Contabilidad\CtbBanco;
use App\Models\TbDoc;
use App\Services\Bancos\BancoOperacionService;
use App\Services\Bancos\BancoPermisoAsignacionService;
use App\Services\Bancos\ChequePlantillaService;
use App\Services\Bancos\NumeroALetrasService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class BancoOperacionController extends BaseReporteController
{
    public function __construct(
        private readonly BancoOperacionService $bancoService,
        private readonly BancoPermisoAsignacionService $permisoAsignacion,
        private readonly NumeroALetrasService $numeroALetras
    ) {
    }

    // ==================== 1. CATÁLOGO DE BANCOS (tb_bancos) ====================

    public function listarBancos(Request $request): JsonResponse
    {
        $soloActivos = $request->has('activos') ? $request->boolean('activos') : null;
        return response()->json([
            'success' => true,
            'data' => $this->bancoService->listarBancos($soloActivos),
        ]);
    }

    public function guardarBanco(GuardarBancoRequest $request): JsonResponse
    {
        $banco = $this->bancoService->guardarBanco($request->validated());
        return response()->json([
            'success' => true,
            'data' => $banco,
            'message' => 'Banco registrado en el catálogo.',
        ], 201);
    }

    public function actualizarBanco(GuardarBancoRequest $request, int $id): JsonResponse
    {
        $banco = $this->bancoService->actualizarBanco($id, $request->validated());
        return response()->json([
            'success' => true,
            'data' => $banco,
            'message' => 'Banco actualizado correctamente.',
        ]);
    }

    public function toggleBanco(int $id): JsonResponse
    {
        $banco = $this->bancoService->toggleBanco($id);
        return response()->json([
            'success' => true,
            'data' => $banco,
            'message' => $banco->activo ? 'Banco activado.' : 'Banco desactivado.',
        ]);
    }

    public function eliminarBanco(int $id): JsonResponse
    {
        try {
            $this->bancoService->eliminarBanco($id);
            return response()->json([
                'success' => true,
                'message' => 'Banco eliminado correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== 2. CUENTAS BANCARIAS (ctb_bancos) ====================

    public function listarCuentas(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $estado = $request->input('estado');

        return response()->json([
            'success' => true,
            'data' => $this->bancoService->listarCuentas($sucursalId, $estado),
        ]);
    }

    public function guardarCuenta(GuardarCuentaBancariaRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();
            if (empty($data['sucursal_id'])) {
                $data['sucursal_id'] = $this->resolverSucursalPermitida($request) ?? Auth::user()?->sucursal_id;
            }
            $cuenta = $this->bancoService->crearCuentaBancaria($data, Auth::id());

            return response()->json([
                'success' => true,
                'data' => $cuenta,
                'message' => 'Cuenta bancaria registrada.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarCuenta(GuardarCuentaBancariaRequest $request, int $id): JsonResponse
    {
        try {
            $cuenta = $this->bancoService->actualizarCuentaBancaria($id, $request->validated());
            return response()->json([
                'success' => true,
                'data' => $cuenta,
                'message' => 'Cuenta bancaria actualizada.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function toggleCuenta(int $id): JsonResponse
    {
        $cuenta = $this->bancoService->toggleCuentaBancaria($id);
        return response()->json([
            'success' => true,
            'data' => $cuenta,
            'message' => "Cuenta bancaria marcada como {$cuenta->estado}.",
        ]);
    }

    public function eliminarCuenta(int $id): JsonResponse
    {
        try {
            $this->bancoService->eliminarCuentaBancaria($id);
            return response()->json([
                'success' => true,
                'message' => 'Cuenta bancaria eliminada correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== 2b. SALDOS INICIALES MENSUALES (ctb_saldos_bancos) ====================

    public function listarSaldosIniciales(Request $request): JsonResponse
    {
        $cuentaId = $request->filled('cuenta_bancaria_id') ? (int) $request->input('cuenta_bancaria_id') : null;
        $anio = $request->filled('anio') ? (int) $request->input('anio') : null;

        return response()->json([
            'success' => true,
            'data' => $this->bancoService->listarSaldosIniciales($cuentaId, $anio),
        ]);
    }

    public function guardarSaldoInicial(GuardarSaldoBancoRequest $request): JsonResponse
    {
        try {
            $saldo = $this->bancoService->guardarSaldoInicial($request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'data' => $saldo,
                'message' => 'Saldo inicial mensual guardado correctamente.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarSaldoInicial(GuardarSaldoBancoRequest $request, int $id): JsonResponse
    {
        try {
            $saldo = $this->bancoService->actualizarSaldoInicial($id, $request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'data' => $saldo,
                'message' => 'Saldo inicial mensual actualizado correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarSaldoInicial(int $id): JsonResponse
    {
        $this->bancoService->eliminarSaldoInicial($id);
        return response()->json([
            'success' => true,
            'message' => 'Saldo inicial mensual eliminado.',
        ]);
    }

    // ==================== 2c. CATÁLOGO DE CHEQUES (banco_catalogo_cheques) ====================

    public function listarCatalogoCheques(Request $request): JsonResponse
    {
        $soloActivos = $request->has('activos') ? $request->boolean('activos') : null;

        return response()->json([
            'success' => true,
            'data' => $this->bancoService->listarCatalogoCheques($soloActivos),
        ]);
    }

    public function guardarCatalogoCheque(GuardarCatalogoChequeRequest $request): JsonResponse
    {
        $item = $this->bancoService->guardarCatalogoCheque($request->validated());
        return response()->json([
            'success' => true,
            'data' => $item,
            'message' => 'Campo adicional de cheque registrado.',
        ], 201);
    }

    public function actualizarCatalogoCheque(GuardarCatalogoChequeRequest $request, int $id): JsonResponse
    {
        $item = $this->bancoService->actualizarCatalogoCheque($id, $request->validated());
        return response()->json([
            'success' => true,
            'data' => $item,
            'message' => 'Campo adicional de cheque actualizado.',
        ]);
    }

    public function eliminarCatalogoCheque(int $id): JsonResponse
    {
        try {
            $this->bancoService->eliminarCatalogoCheque($id);
            return response()->json([
                'success' => true,
                'message' => 'Campo adicional de cheque eliminado.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    // ==================== 3. CHEQUES VOUCHER Y MOVIMIENTOS ====================

    public function siguienteNumeroCheque(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'excluir_id' => 'nullable|integer',
        ]);

        $user = Auth::user();
        $siguiente = $this->bancoService->siguienteNumeroCheque(
            (int) $data['cuenta_bancaria_id'],
            isset($data['excluir_id']) ? (int) $data['excluir_id'] : null
        );

        return response()->json([
            'success' => true,
            'siguiente_numero' => $siguiente,
            'puede_reimprimir' => $this->permisoAsignacion->puedeReimprimirCheques($user),
            'nivel_asignacion_cheques' => $this->permisoAsignacion->nivelAsignacion($user, 'cheques'),
            'nivel_asignacion_transferencias' => $this->permisoAsignacion->nivelAsignacion($user, 'transferencias'),
        ]);
    }

    public function verMovimiento(int $id): JsonResponse
    {
        $res = $this->bancoService->obtenerMovimiento($id, Auth::user());

        return response()->json(array_merge(['success' => true], $res, [
            'data' => $res['movimiento'],
        ]));
    }

    public function actualizarMovimiento(ActualizarMovimientoBancarioRequest $request, int $id): JsonResponse
    {
        try {
            $existente = BancoMovimiento::findOrFail($id);
            $mov = $existente->tipo === 'CHEQUE'
                ? $this->bancoService->actualizarCheque($id, $request->validated(), Auth::user())
                : $this->bancoService->actualizarMovimientoNoCheque($id, $request->validated(), Auth::user());

            return response()->json([
                'success' => true,
                'id' => $mov->id,
                'data' => $mov,
                'message' => $existente->tipo === 'CHEQUE'
                    ? 'Cheque actualizado correctamente.'
                    : 'Movimiento bancario actualizado correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function actualizarCheque(ActualizarChequeRequest $request, int $id): JsonResponse
    {
        try {
            $mov = $this->bancoService->actualizarCheque($id, $request->validated(), Auth::user());
            return response()->json([
                'success' => true,
                'id' => $mov->id,
                'data' => $mov,
                'message' => 'Cheque actualizado correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function imprimirCheque(int $id): JsonResponse
    {
        try {
            $mov = $this->bancoService->imprimirCheque($id, Auth::user());
            return response()->json([
                'success' => true,
                'data' => $mov,
                'message' => "Cheque #{$mov->numero_documento} marcado para impresión (emitido = {$mov->emitido}).",
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarMovimiento(int $id): JsonResponse
    {
        try {
            $this->bancoService->eliminarMovimiento($id, Auth::id());
            return response()->json([
                'success' => true,
                'message' => 'Movimiento bancario eliminado (soft-delete) correctamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function listarMovimientos(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $cuentaId = $request->input('cuenta_bancaria_id');
        $tipo = $request->input('tipo');
        $estado = $request->input('estado');
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');

        $movs = BancoMovimiento::query()
            ->leftJoin('ctb_bancos', 'ctb_bancos.id', '=', 'banco_movimientos.cuenta_bancaria_id')
            ->leftJoin('tb_bancos', 'tb_bancos.id', '=', 'ctb_bancos.banco_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'banco_movimientos.diario_id')
            ->leftJoin('ctb_tipo_poliza', 'ctb_tipo_poliza.id', '=', 'ctb_diario.tipo_poliza_id')
            ->leftJoin('proveedores', 'proveedores.id', '=', 'banco_movimientos.proveedor_id')
            ->select(
                'banco_movimientos.*',
                DB::raw('COALESCE(ctb_bancos.nombre_banco, tb_bancos.nombre) as nombre_banco'),
                'ctb_bancos.numero_cuenta',
                'ctb_diario.numero_comprobante as poliza_numero',
                'ctb_tipo_poliza.codigo as tipo_poliza_codigo',
                'proveedores.razon_social as proveedor_nombre'
            )
            ->when($sucursalId, fn ($q) => $q->where('banco_movimientos.sucursal_id', $sucursalId))
            ->when($cuentaId && $cuentaId !== 'todas', fn ($w) => $w->where('banco_movimientos.cuenta_bancaria_id', (int) $cuentaId))
            ->when($tipo && $tipo !== 'todos', fn ($w) => $w->where('banco_movimientos.tipo', $tipo))
            ->when($estado && $estado !== 'todos', fn ($w) => $w->where('banco_movimientos.estado', $estado))
            ->when($fechaInicio, fn ($w) => $w->whereDate('banco_movimientos.fecha', '>=', $fechaInicio))
            ->when($fechaFin, fn ($w) => $w->whereDate('banco_movimientos.fecha', '<=', $fechaFin))
            ->with([
                'detalles.cuentaContable:id,codigo_cuenta,nombre_cuenta',
                'fuenteFondo:id,codigo,nombre',
            ])
            ->orderByDesc('banco_movimientos.fecha')
            ->orderByDesc('banco_movimientos.id')
            ->limit(300)
            ->get();

        return response()->json(['success' => true, 'data' => $movs]);
    }

    public function registrarMovimiento(RegistrarMovimientoBancarioRequest $request): JsonResponse
    {
        try {
            $res = $this->bancoService->registrarMovimiento($request->validated(), Auth::id());
            $mov = $res['movimiento'];

            if ($res['idempotente']) {
                return response()->json([
                    'success' => true,
                    'id' => $mov->id,
                    'data' => $mov,
                    'idempotente' => true,
                    'message' => 'Operación ya registrada (idempotente).',
                ]);
            }

            return response()->json([
                'success' => true,
                'id' => $mov->id,
                'data' => $mov,
                'message' => 'Movimiento bancario registrado y contabilizado correctamente.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function marcarEntregado(int $id): JsonResponse
    {
        try {
            $mov = $this->bancoService->marcarEntregado($id, Auth::id());
            return response()->json([
                'success' => true,
                'data' => $mov,
                'message' => 'Documento marcado como ENTREGADO.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function anularMovimiento(AnularMovimientoBancarioRequest $request, int $id): JsonResponse
    {
        try {
            $mov = $this->bancoService->anularMovimiento($id, $request->validated('motivo'), Auth::id());
            return response()->json([
                'success' => true,
                'data' => $mov,
                'message' => 'Movimiento bancario anulado, saldo revertido y póliza de reverso generada.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function chequeVoucherPdf(Request $request, int $id)
    {
        $mov = DB::table('banco_movimientos')
            ->join('ctb_bancos', 'ctb_bancos.id', '=', 'banco_movimientos.cuenta_bancaria_id')
            ->leftJoin('tb_bancos', 'tb_bancos.id', '=', 'ctb_bancos.banco_id')
            ->leftJoin('monedas', 'monedas.id', '=', 'ctb_bancos.moneda_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'banco_movimientos.diario_id')
            ->select(
                'banco_movimientos.*',
                DB::raw('COALESCE(ctb_bancos.nombre_banco, tb_bancos.nombre) as nombre_banco'),
                'ctb_bancos.numero_cuenta',
                DB::raw("COALESCE(monedas.simbolo, 'Q') as moneda_simbolo"),
                'ctb_diario.numero_comprobante as diario_comprobante'
            )
            ->where('banco_movimientos.id', $id)
            ->first();

        abort_if(!$mov, 404, 'Cheque no encontrado');

        $lineas = [];
        if ($mov->diario_id) {
            $rows = DB::table('ctb_movimientos')
                ->join('ctb_nomenclatura', 'ctb_nomenclatura.id', '=', 'ctb_movimientos.cuenta_contable_id')
                ->select(
                    'ctb_nomenclatura.codigo_cuenta',
                    'ctb_nomenclatura.nombre_cuenta',
                    'ctb_movimientos.detalle as descripcion',
                    'ctb_movimientos.debe',
                    'ctb_movimientos.haber'
                )
                ->where('ctb_movimientos.diario_id', $mov->diario_id)
                ->orderByDesc('ctb_movimientos.debe')
                ->get();

            $lineas = $rows->map(fn ($r) => (array) $r)->all();
        } else {
            $rows = DB::table('banco_movimiento_detalles')
                ->join('ctb_nomenclatura', 'ctb_nomenclatura.id', '=', 'banco_movimiento_detalles.cuenta_contable_id')
                ->select(
                    'ctb_nomenclatura.codigo_cuenta',
                    'ctb_nomenclatura.nombre_cuenta',
                    'banco_movimiento_detalles.descripcion',
                    'banco_movimiento_detalles.debe',
                    'banco_movimiento_detalles.haber'
                )
                ->where('banco_movimiento_id', $id)
                ->get();

            $lineas = $rows->map(fn ($r) => (array) $r)->all();
        }

        $totalDebe = round(array_sum(array_map(fn ($l) => (float) ($l['debe'] ?? 0), $lineas)), 2);
        $totalHaber = round(array_sum(array_map(fn ($l) => (float) ($l['haber'] ?? 0), $lineas)), 2);

        if ($request->boolean('registrar_impresion')) {
            try {
                $movActualizado = $this->bancoService->imprimirCheque($id, Auth::user());
                $mov->emitido = $movActualizado->emitido;
            } catch (AuthorizationException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 403);
            } catch (InvalidArgumentException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
        }

        $adicionales = DB::table('banco_cheque_adicionales')
            ->join('banco_catalogo_cheques', 'banco_catalogo_cheques.id', '=', 'banco_cheque_adicionales.catalogo_id')
            ->where('banco_cheque_adicionales.banco_movimiento_id', $id)
            ->select('banco_catalogo_cheques.nombre', 'banco_cheque_adicionales.valor')
            ->orderBy('banco_catalogo_cheques.nombre')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();

        $cantidadLetras = !empty($mov->cantidad_letras)
            ? (string) $mov->cantidad_letras
            : $this->numeroALetras->convertir((float) $mov->monto);

        $ctx = $this->obtenerContextoInstitucional($mov->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('cheque_voucher', $mov->sucursal_id);

        if ($request->filled('plantilla_id') || $request->input('formato_cheque') === 'coordenadas') {
            $plantillaSvc = app(ChequePlantillaService::class);
            $cuenta = CtbBanco::find($mov->cuenta_bancaria_id);
            $plantilla = $request->filled('plantilla_id')
                ? \App\Models\Bancos\ChequePlantilla::findOrFail((int) $request->input('plantilla_id'))
                : $plantillaSvc->resolverParaCheque($cuenta?->id, $cuenta?->banco_id, $mov->sucursal_id, 'COORDENADAS');

            if ($plantilla) {
                $valores = [
                    'lugar_y_fecha' => ($ctx['sucursal'] ?: 'Guatemala') . ', ' . Carbon::parse($mov->fecha)->format('d/m/Y'),
                    'monto_numero' => ($mov->moneda_simbolo ?? 'Q') . ' ' . number_format((float) $mov->monto, 2),
                    'beneficiario' => (string) ($mov->beneficiario ?: 'Portador'),
                    'monto_letras' => $cantidadLetras,
                    'no_negociable' => !$mov->negociable ? 'NO NEGOCIABLE' : '',
                    'voucher_numero' => 'Chq #' . $mov->numero_documento,
                    'voucher_banco_cuenta' => trim(($mov->nombre_banco ?? '') . ' - ' . ($mov->numero_cuenta ?? '')),
                    'voucher_poliza' => (string) ($mov->diario_comprobante ?? ''),
                    'voucher_empeno' => !empty($mov->credito_prendario_id) ? 'Crédito #' . $mov->credito_prendario_id : '',
                    'voucher_fecha' => Carbon::parse($mov->fecha)->format('d/m/Y'),
                    'voucher_concepto' => (string) ($mov->concepto ?? ''),
                ];

                if ($plantilla->modo === 'HTML_CUSTOM' && !empty($plantilla->html_template)) {
                    $html = $plantillaSvc->renderHtmlCustom($plantilla, $valores);
                    $pdf = Pdf::loadHTML($html)->setPaper('letter', 'portrait');
                } else {
                    $config = $plantilla->config_mm ?: $plantillaSvc->configMmDefault();
                    $pdf = Pdf::loadView('reportes.bancos.cheque-coordenadas', [
                        'plantilla' => $plantilla,
                        'config' => $config,
                        'valores' => $valores,
                        'esHojaPrueba' => false,
                    ]);
                }

                $fileName = "cheque-calibrado-{$mov->numero_documento}.pdf";
                return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
            }
        }

        $pdf = Pdf::loadView('reportes.bancos.cheque-voucher', [
            'mov' => $mov,
            'lineas' => $lineas,
            'adicionales' => $adicionales,
            'cantidadLetras' => $cantidadLetras,
            'totalDebe' => $totalDebe,
            'totalHaber' => $totalHaber,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $fileName = "cheque-voucher-{$mov->numero_documento}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    // ==================== 4. CHEQUES RECIBIDOS EN COMPENSACIÓN ====================

    public function listarChequesRecibidos(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $estado = $request->input('estado');

        $items = BancoChequeRecibido::query()
            ->leftJoin('ctb_bancos', 'ctb_bancos.id', '=', 'banco_cheques_recibidos.cuenta_bancaria_id')
            ->leftJoin('tb_bancos', 'tb_bancos.id', '=', 'ctb_bancos.banco_id')
            ->leftJoin('ctb_diario', 'ctb_diario.id', '=', 'banco_cheques_recibidos.diario_id')
            ->leftJoin('ctb_diario as dr', 'dr.id', '=', 'banco_cheques_recibidos.diario_reverso_id')
            ->select(
                'banco_cheques_recibidos.*',
                DB::raw('COALESCE(ctb_bancos.nombre_banco, tb_bancos.nombre) as nombre_banco'),
                'ctb_bancos.numero_cuenta',
                'ctb_diario.numero_comprobante as poliza_numero',
                'dr.numero_comprobante as poliza_reverso_numero'
            )
            ->when($sucursalId, fn ($q) => $q->where('banco_cheques_recibidos.sucursal_id', $sucursalId))
            ->when($estado && $estado !== 'todos', fn ($q) => $q->where('banco_cheques_recibidos.estado', $estado))
            ->orderByDesc('banco_cheques_recibidos.fecha_recepcion')
            ->orderByDesc('banco_cheques_recibidos.id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function registrarChequeRecibido(RegistrarChequeRecibidoRequest $request): JsonResponse
    {
        try {
            $chq = $this->bancoService->registrarChequeRecibido($request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'id' => $chq->id,
                'data' => $chq,
                'message' => 'Cheque registrado en compensación.',
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function resolverChequeRecibido(ResolverChequeRecibidoRequest $request, int $id): JsonResponse
    {
        try {
            $chq = $this->bancoService->resolverChequeRecibido($id, $request->validated(), Auth::id());
            return response()->json([
                'success' => true,
                'data' => $chq,
                'message' => "Cheque marcado como {$chq->estado}.",
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    // ==================== 5. CONCILIACIÓN BANCARIA INTERACTIVA & HISTORIAL ====================

    public function movimientosConciliacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'required|date',
            'conciliacion_id' => 'nullable|integer|exists:banco_conciliaciones,id',
            'saldo_banco' => 'nullable|numeric',
            'ajustes' => 'nullable|numeric',
        ]);

        try {
            $res = $this->bancoService->obtenerMovimientosConciliacion(
                (int) $data['cuenta_bancaria_id'],
                (string) $data['fecha_inicio'],
                (string) $data['fecha_fin'],
                isset($data['conciliacion_id']) ? (int) $data['conciliacion_id'] : null,
                isset($data['saldo_banco']) ? (float) $data['saldo_banco'] : null,
                (float) ($data['ajustes'] ?? 0)
            );

            return response()->json(array_merge(['success' => true], $res));
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function chequesAnterioresConciliacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'fecha_inicio' => 'required|date',
            'conciliacion_id' => 'nullable|integer|exists:banco_conciliaciones,id',
        ]);

        try {
            $res = $this->bancoService->obtenerChequesAnteriores(
                (int) $data['cuenta_bancaria_id'],
                (string) $data['fecha_inicio'],
                isset($data['conciliacion_id']) ? (int) $data['conciliacion_id'] : null
            );

            return response()->json(array_merge(['success' => true], $res));
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function verConciliacion(int $id): JsonResponse
    {
        $res = $this->bancoService->obtenerConciliacion($id);

        return response()->json(array_merge(['success' => true], $res));
    }

    public function vistaPreviaConciliacion(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'anio' => 'required|integer|min:2020|max:2100',
            'mes' => 'required|integer|min:1|max:12',
            'saldo_banco' => 'nullable|numeric',
            'ajustes' => 'nullable|numeric',
        ]);

        $res = $this->bancoService->vistaPreviaConciliacion(
            (int) $data['cuenta_bancaria_id'],
            (int) $data['anio'],
            (int) $data['mes'],
            isset($data['saldo_banco']) ? (float) $data['saldo_banco'] : null,
            (float) ($data['ajustes'] ?? 0)
        );

        return response()->json(array_merge(['success' => true], $res));
    }

    public function guardarConciliacion(GuardarConciliacionRequest $request): JsonResponse
    {
        try {
            $res = $this->bancoService->guardarConciliacion($request->validated(), Auth::id());
            $cuadre = $res['cuadre'];

            return response()->json([
                'success' => true,
                'conciliacion' => $res['conciliacion'],
                'cuadre' => $cuadre,
                'resumen' => $res['resumen'] ?? $cuadre,
                'message' => $cuadre['cuadra']
                    ? 'Conciliación cuadrada y guardada correctamente.'
                    : 'Conciliación guardada como borrador (con diferencia).',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function historialConciliaciones(Request $request): JsonResponse
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $cuentaId = $request->input('cuenta_bancaria_id');

        $items = BancoConciliacion::query()
            ->leftJoin('ctb_bancos', 'ctb_bancos.id', '=', 'banco_conciliaciones.cuenta_bancaria_id')
            ->leftJoin('tb_bancos', 'tb_bancos.id', '=', 'ctb_bancos.banco_id')
            ->leftJoin('users', 'users.id', '=', 'banco_conciliaciones.usuario_id')
            ->select(
                'banco_conciliaciones.*',
                DB::raw('COALESCE(ctb_bancos.nombre_banco, tb_bancos.nombre) as nombre_banco'),
                'ctb_bancos.numero_cuenta',
                'users.name as usuario_nombre'
            )
            ->when($sucursalId, fn ($q) => $q->where('ctb_bancos.sucursal_id', $sucursalId))
            ->when($cuentaId && $cuentaId !== 'todas', fn ($q) => $q->where('banco_conciliaciones.cuenta_bancaria_id', (int) $cuentaId))
            ->orderByDesc('banco_conciliaciones.anio')
            ->orderByDesc('banco_conciliaciones.mes')
            ->orderByDesc('banco_conciliaciones.id')
            ->get();

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function exportarConciliacion(Request $request, int $id, string $formato)
    {
        $datos = $this->bancoService->construirDatosReporteConciliacion($id);
        $conciliacion = $datos['conciliacion'];
        $cuenta = $datos['cuenta'];
        $resumen = $datos['resumen'];
        $nombreBanco = $cuenta->nombre_banco ?: ($cuenta->banco->nombre ?? 'Banco');
        $periodoLbl = Carbon::parse($datos['fecha_inicio'])->format('d/m/Y') . ' al ' . Carbon::parse($datos['fecha_fin'])->format('d/m/Y');

        if ($formato === 'excel') {
            $headers = ['Fecha', 'Sección / Tipo', 'No. Documento', 'No. Cuenta', 'Beneficiario / Origen', 'Concepto', 'Monto', 'Estado'];
            $rows = array_map(fn ($m) => [
                $m['fecha'],
                ($m['seccion'] ?? $m['tipo']),
                (string) $m['numero_documento'],
                (string) $cuenta->numero_cuenta,
                (string) ($m['beneficiario'] ?? ''),
                (string) $m['concepto'],
                round((float) $m['monto'], 2),
                $m['estado_etiqueta'],
            ], $datos['todos_movimientos']);

            $kpis = [
                'Saldo Inicial Libros' => round((float) $resumen['saldo_libros_inicial'], 2),
                'Saldo Final Libros' => round((float) $resumen['saldo_libros_final'], 2),
                'Saldo Banco' => round((float) $resumen['saldo_banco'], 2),
                'Dep. Tránsito' => round((float) $resumen['total_depositos_transito'], 2),
                'Chq. Tránsito' => round((float) $resumen['total_cheques_transito'], 2),
                'Diferencia' => round((float) $resumen['diferencia'], 2),
            ];

            $summaryRows = [
                ['', '', '', '', '', 'Saldo Inicial Libros', round((float) $resumen['saldo_libros_inicial'], 2), ''],
                ['', '', '', '', '', '(+) Ingresos del Período', round((float) $resumen['total_ingresos'], 2), ''],
                ['', '', '', '', '', '(-) Egresos del Período', round((float) $resumen['total_egresos'], 2), ''],
                ['', '', '', '', '', 'Saldo Final Libros', round((float) $resumen['saldo_libros_final'], 2), ''],
                ['', '', '', '', '', 'Saldo Estado de Cuenta Bancario', round((float) $resumen['saldo_banco'], 2), ''],
                ['', '', '', '', '', '(+) Depósitos en Tránsito', round((float) $resumen['total_depositos_transito'], 2), ''],
                ['', '', '', '', '', '(-) Cheques en Tránsito', round((float) $resumen['total_cheques_transito'], 2), ''],
                ['', '', '', '', '', '(+/-) Ajustes Bancarios', round((float) $resumen['ajustes'], 2), ''],
                ['', '', '', '', '', 'Saldo Bancario Conciliado', round((float) $resumen['saldo_conciliado'], 2), ''],
                ['', '', '', '', '', 'DIFERENCIA', round((float) $resumen['diferencia'], 2), $conciliacion->estado],
            ];

            return $this->descargarExcelInstitucional(
                $request,
                'Conciliación',
                "CONCILIACIÓN BANCARIA — {$nombreBanco}",
                "Cuenta {$cuenta->numero_cuenta} | Período {$periodoLbl}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                "conciliacion-{$datos['fecha_inicio']}-al-{$datos['fecha_fin']}-cta-{$cuenta->id}.xlsx",
                moneyCols: [6],
                percentCols: [],
                textCols: [2, 3]
            );
        }

        $ctx = $this->obtenerContextoInstitucional($cuenta->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('conciliacion_bancaria', $cuenta->sucursal_id);

        $pdf = Pdf::loadView('reportes.bancos.conciliacion-bancaria', [
            'conciliacion' => $conciliacion,
            'cuenta' => $cuenta,
            'fechaInicio' => $datos['fecha_inicio'],
            'fechaFin' => $datos['fecha_fin'],
            'resumen' => $resumen,
            'chequesTransito' => $datos['cheques_transito'],
            'depositosTransito' => $datos['depositos_transito'],
            'chequesAnterioresTransito' => $datos['cheques_anteriores_transito'],
            'movimientosConciliados' => $datos['movimientos_conciliados'],
            'subtotales' => $datos['subtotales'],
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('letter', 'portrait');

        $fileName = "conciliacion-{$datos['fecha_inicio']}-al-{$datos['fecha_fin']}-cta-{$cuenta->id}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    // ==================== 6. REPORTES BANCARIOS (FASE 5) ====================

    public function reporteLibroBancos(Request $request, string $formato = 'json')
    {
        $validated = $request->validate([
            'cuenta_bancaria_id' => 'required|integer|exists:ctb_bancos,id',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
        ]);

        $fechaInicio = $validated['fecha_inicio'] ?? $request->input('fecha_desde') ?? now()->startOfMonth()->toDateString();
        $fechaFin = $validated['fecha_fin'] ?? $request->input('fecha_hasta') ?? now()->toDateString();

        try {
            $data = $this->bancoService->generarLibroBancos(
                (int) $validated['cuenta_bancaria_id'],
                (string) $fechaInicio,
                (string) $fechaFin
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        if ($formato === 'json') {
            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        }

        $cuenta = $data['cuenta'];
        $nombreBanco = $cuenta->nombre_banco ?: ($cuenta->banco?->nombre ?? 'Banco');
        $ctx = $this->obtenerContextoInstitucional($cuenta->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('libro_bancos', $cuenta->sucursal_id);

        if ($formato === 'excel') {
            $headers = ['Fecha', 'Partida', 'Destino / Beneficiario', 'No. Doc', 'Debe', 'Haber', 'Saldo'];
            $rows = [
                [
                    Carbon::parse($data['fecha_inicio'])->format('d/m/Y'),
                    '',
                    'SALDO ANTERIOR — ' . $data['saldo_inicial_info']['detalle'],
                    '',
                    0.00,
                    0.00,
                    (float) $data['saldo_inicial'],
                ],
            ];

            foreach ($data['movimientos'] as $m) {
                $rows[] = [
                    $m['fecha_fmt'],
                    (string) $m['partida'],
                    (string) $m['destino_beneficiario'],
                    (string) $m['numero_documento'],
                    (float) $m['debe'],
                    (float) $m['haber'],
                    (float) $m['saldo'],
                ];
            }

            $summaryRows = [
                [
                    '',
                    '',
                    'TOTALES (' . count($data['movimientos']) . ' movimientos)',
                    '',
                    (float) $data['total_debe'],
                    (float) $data['total_haber'],
                    (float) $data['saldo_final'],
                ],
            ];

            $kpis = [
                'Saldo Inicial' => (float) $data['saldo_inicial'],
                'Total Debe' => (float) $data['total_debe'],
                'Total Haber' => (float) $data['total_haber'],
                'Saldo Final' => (float) $data['saldo_final'],
            ];

            return $this->descargarExcelInstitucional(
                $request,
                'Libro Bancos',
                "LIBRO AUXILIAR DE BANCOS — {$nombreBanco}",
                "Cuenta {$cuenta->numero_cuenta} | Período {$data['fecha_inicio']} al {$data['fecha_fin']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                "libro-bancos-cta-{$cuenta->id}-{$data['fecha_inicio']}-al-{$data['fecha_fin']}.xlsx",
                moneyCols: [4, 5, 6],
                percentCols: [],
                textCols: [1, 3]
            );
        }

        $pdf = Pdf::loadView('reportes.bancos.libro-bancos', [
            'data' => $data,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('letter', 'landscape');

        $fileName = "libro-bancos-cta-{$cuenta->id}-{$data['fecha_inicio']}-al-{$data['fecha_fin']}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    public function reporteResumenSaldos(Request $request, string $formato = 'json')
    {
        $fechaCorte = $request->input('fecha_corte') ?? $request->input('fecha_fin') ?? now()->toDateString();
        $fechaInicio = $request->input('fecha_inicio');
        $sucursalId = $this->resolverSucursalPermitida($request);

        try {
            $data = $this->bancoService->generarResumenSaldos(
                (string) $fechaCorte,
                $fechaInicio ? (string) $fechaInicio : null,
                $sucursalId
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        if ($formato === 'json') {
            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        }

        $ctx = $this->obtenerContextoInstitucional($sucursalId);
        $doc = TbDoc::obtenerPlantilla('resumen_saldos_bancos', $sucursalId);

        if ($formato === 'excel') {
            $headers = ['Banco', 'No. Cuenta', 'Cuenta Contable', 'Moneda', 'Saldo Inicial', 'Débitos', 'Créditos', 'Saldo Final'];
            $rows = array_map(fn ($c) => [
                $c['banco'],
                (string) $c['numero_cuenta'],
                (string) $c['cuenta_contable'],
                $c['moneda'],
                (float) $c['saldo_inicial'],
                (float) $c['debitos'],
                (float) $c['creditos'],
                (float) $c['saldo_final'],
            ], $data['cuentas']);

            $summaryRows = [
                [
                    'TOTALES GENERALES',
                    $data['totales']['cantidad_cuentas'] . ' cuentas',
                    '',
                    '',
                    (float) $data['totales']['saldo_inicial'],
                    (float) $data['totales']['debitos'],
                    (float) $data['totales']['creditos'],
                    (float) $data['totales']['saldo_final'],
                ],
            ];

            $kpis = [
                'Cuentas Activas' => (int) $data['totales']['cantidad_cuentas'],
                'Saldo Inicial Total' => (float) $data['totales']['saldo_inicial'],
                'Débitos' => (float) $data['totales']['debitos'],
                'Créditos' => (float) $data['totales']['creditos'],
                'Saldo Final Total' => (float) $data['totales']['saldo_final'],
            ];

            return $this->descargarExcelInstitucional(
                $request,
                'Resumen Saldos',
                'RESUMEN DE SALDOS BANCARIOS A FECHA DE CORTE',
                "Período {$data['fecha_inicio']} al {$data['fecha_corte']}",
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                "resumen-saldos-bancos-{$data['fecha_corte']}.xlsx",
                moneyCols: [4, 5, 6, 7],
                percentCols: [],
                textCols: [1, 2]
            );
        }

        $pdf = Pdf::loadView('reportes.bancos.resumen-saldos', [
            'data' => $data,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('letter', 'landscape');

        $fileName = "resumen-saldos-bancos-{$data['fecha_corte']}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    public function reponerCheque(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'motivo' => 'required|string|min:3|max:255',
            'nuevo_numero_documento' => 'nullable|string|max:50',
        ]);

        try {
            $res = $this->bancoService->reponerChequeDanado(
                $id,
                (string) $data['motivo'],
                $data['nuevo_numero_documento'] ?? null,
                Auth::id()
            );

            return response()->json([
                'success' => true,
                'message' => "Cheque #{$res['cheque_anulado']->numero_documento} repuesto por #{$res['cheque_nuevo']->numero_documento} sin anular el crédito.",
                'data' => $res,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json($this->formatoErrorPeriodo($e), 422);
        }
    }

    public function listarPlantillasCheque(): JsonResponse
    {
        $items = app(ChequePlantillaService::class)->listar();
        return response()->json(['success' => true, 'data' => $items]);
    }

    public function guardarPlantillaCheque(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:120',
            'modo' => 'required|in:COORDENADAS,HTML_CUSTOM',
            'sucursal_id' => 'nullable|integer',
            'banco_id' => 'nullable|integer',
            'cuenta_bancaria_id' => 'nullable|integer',
            'config_mm' => 'nullable|array',
            'html_template' => 'nullable|string',
            'activo' => 'nullable|boolean',
        ]);

        try {
            $plantilla = app(ChequePlantillaService::class)->guardar($data);
            return response()->json(['success' => true, 'message' => 'Plantilla de cheque creada.', 'data' => $plantilla], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function actualizarPlantillaCheque(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'nombre' => 'sometimes|string|max:120',
            'modo' => 'sometimes|in:COORDENADAS,HTML_CUSTOM',
            'sucursal_id' => 'nullable|integer',
            'banco_id' => 'nullable|integer',
            'cuenta_bancaria_id' => 'nullable|integer',
            'config_mm' => 'nullable|array',
            'html_template' => 'nullable|string',
            'activo' => 'nullable|boolean',
        ]);

        try {
            $plantilla = app(ChequePlantillaService::class)->actualizar($id, $data);
            return response()->json(['success' => true, 'message' => 'Plantilla actualizada.', 'data' => $plantilla]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function eliminarPlantillaCheque(int $id): JsonResponse
    {
        try {
            app(ChequePlantillaService::class)->eliminar($id);
            return response()->json(['success' => true, 'message' => 'Plantilla eliminada.']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function hojaPruebaPlantillaPdf(Request $request, int $id)
    {
        $plantillaSvc = app(ChequePlantillaService::class);
        $plantilla = \App\Models\Bancos\ChequePlantilla::findOrFail($id);
        $config = $plantilla->config_mm ?: $plantillaSvc->configMmDefault();

        $valoresPrueba = [
            'lugar_y_fecha' => 'Guatemala, ' . now()->format('d/m/Y'),
            'monto_numero' => 'Q 12,345.67',
            'beneficiario' => 'BENEFICIARIO DE PRUEBA CALIBRACIÓN',
            'monto_letras' => 'DOCE MIL TRESCIENTOS CUARENTA Y CINCO QUETZALES CON 67/100',
            'no_negociable' => 'NO NEGOCIABLE',
            'voucher_numero' => 'Chq #000999',
            'voucher_banco_cuenta' => 'BANCO DE PRUEBA - 000-000000-0',
            'voucher_poliza' => 'PC-0001',
            'voucher_empeno' => 'Crédito #000123',
            'voucher_fecha' => now()->format('d/m/Y'),
            'voucher_concepto' => 'Prueba de alineación física de campos en milímetros.',
        ];

        if ($plantilla->modo === 'HTML_CUSTOM' && !empty($plantilla->html_template)) {
            $html = $plantillaSvc->renderHtmlCustom($plantilla, $valoresPrueba);
            $pdf = Pdf::loadHTML($html)->setPaper('letter', 'portrait');
        } else {
            $pdf = Pdf::loadView('reportes.bancos.cheque-coordenadas', [
                'plantilla' => $plantilla,
                'config' => $config,
                'valores' => $valoresPrueba,
                'esHojaPrueba' => true,
            ]);
        }

        $fileName = "hoja-prueba-cheque-{$plantilla->id}.pdf";
        return $request->boolean('inline') ? $pdf->stream($fileName) : $pdf->download($fileName);
    }

    private function formatoErrorPeriodo(RuntimeException $e): array
    {
        $esCerrado = str_contains(strtoupper($e->getMessage()), 'CERRADO');
        return [
            'success' => false,
            'code' => $esCerrado ? 'PERIODO_CONTABLE_CERRADO' : 'ERROR_BANCOS',
            'message' => $e->getMessage(),
        ];
    }
}
