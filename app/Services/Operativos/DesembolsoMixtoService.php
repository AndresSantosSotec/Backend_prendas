<?php

namespace App\Services\Operativos;

use App\Models\Bancos\BancoMovimiento;
use App\Models\Contabilidad\CtbBanco;
use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbMovimiento;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\CtbParametrizacionCuenta;
use App\Models\Contabilidad\CtbTipoPoliza;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Models\IdempotencyKey;
use App\Models\Moneda;
use App\Models\MovimientoCaja;
use App\Models\Operativos\CreditoDesembolsoMedio;
use App\Services\AuditoriaService;
use App\Services\CajaService;
use App\Services\Contabilidad\PeriodoContableService;
use App\Services\Bancos\NumeroALetrasService;
use App\Services\ContabilidadAutomaticaService;
use App\Services\Creditos\CreditEngineResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class DesembolsoMixtoService
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ContabilidadAutomaticaService $contabilidadService
    ) {
    }

    /**
     * Ejecuta un desembolso único o mixto (EFECTIVO + CHEQUE + TRANSFERENCIA) de forma atómica.
     */
    public function ejecutar(CreditoPrendario $credito, array $data, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $fecha = !empty($data['fecha']) ? substr((string) $data['fecha'], 0, 10) : now()->toDateString();

        $idempotencyKey = (string) ($data['idempotency_key'] ?? '');
        if ($idempotencyKey !== '' && IdempotencyKey::existe($idempotencyKey)) {
            $resultado = IdempotencyKey::obtenerResultado($idempotencyKey);
            if ($resultado) {
                return ['idempotente' => true, 'resultado' => $resultado];
            }
        }

        // Validar período contable abierto ANTES de tocar registros
        $this->periodoService->asegurarPeriodoAbierto($fecha, $credito->sucursal_id);

        if (!in_array($credito->estado, ['aprobado', 'solicitado'], true)) {
            throw new InvalidArgumentException(
                "No se puede desembolsar un crédito con estado '{$credito->estado}'. Debe estar 'aprobado' o 'solicitado'."
            );
        }

        if ($credito->monto_desembolsado && (float) $credito->monto_desembolsado > 0) {
            throw new InvalidArgumentException('Este crédito ya ha sido desembolsado.');
        }

        $medios = $data['medios'] ?? [];
        if (empty($medios) || !is_array($medios)) {
            throw new InvalidArgumentException('Debe indicar al menos un medio de desembolso.');
        }

        $montoAprobado = round((float) $credito->monto_aprobado, 2);
        if ($montoAprobado <= 0) {
            throw new InvalidArgumentException('El monto aprobado del crédito debe ser mayor a Q0.00.');
        }

        $sumaMedios = 0.0;
        $mediosNormalizados = [];
        $chequesEnPayload = [];

        foreach ($medios as $idx => $item) {
            $tipo = strtoupper(trim((string) ($item['medio'] ?? '')));
            if (!in_array($tipo, ['EFECTIVO', 'CHEQUE', 'TRANSFERENCIA'], true)) {
                throw new InvalidArgumentException('Medio de desembolso inválido en la línea ' . ($idx + 1) . '. Use EFECTIVO, CHEQUE o TRANSFERENCIA.');
            }

            $monto = round((float) ($item['monto'] ?? 0), 2);
            if ($monto <= 0) {
                throw new InvalidArgumentException('El monto de cada medio de desembolso debe ser mayor a Q0.00.');
            }

            $cuentaBancariaId = !empty($item['cuenta_bancaria_id']) ? (int) $item['cuenta_bancaria_id'] : null;
            $referencia = isset($item['referencia']) ? trim((string) $item['referencia']) : null;
            $beneficiario = isset($item['beneficiario']) && trim((string) $item['beneficiario']) !== ''
                ? trim((string) $item['beneficiario'])
                : trim(($credito->cliente?->nombres ?? '') . ' ' . ($credito->cliente?->apellidos ?? ''));

            if (in_array($tipo, ['CHEQUE', 'TRANSFERENCIA'], true)) {
                if (!$cuentaBancariaId) {
                    throw new InvalidArgumentException("El medio {$tipo} requiere seleccionar una cuenta bancaria.");
                }
                if ($tipo === 'CHEQUE' && ($referencia === null || $referencia === '')) {
                    throw new InvalidArgumentException('El medio CHEQUE requiere el número de cheque en referencia.');
                }
                if ($tipo === 'CHEQUE') {
                    $claveCheque = "{$cuentaBancariaId}:{$referencia}";
                    if (isset($chequesEnPayload[$claveCheque])) {
                        throw new InvalidArgumentException("El cheque No. {$referencia} está duplicado en este desembolso.");
                    }
                    $chequesEnPayload[$claveCheque] = true;
                }
            }

            $sumaMedios += $monto;
            $mediosNormalizados[] = [
                'medio' => $tipo,
                'monto' => $monto,
                'cuenta_bancaria_id' => $cuentaBancariaId,
                'banco_id' => !empty($item['banco_id']) ? (int) $item['banco_id'] : null,
                'referencia' => $referencia,
                'beneficiario' => $beneficiario ?: 'Cliente',
                'fecha_transferencia' => !empty($item['fecha_transferencia']) ? substr((string) $item['fecha_transferencia'], 0, 10) : null,
                'cuenta_destino_cliente' => isset($item['cuenta_destino_cliente']) ? trim((string) $item['cuenta_destino_cliente']) : null,
                'es_no_negociable' => filter_var($item['es_no_negociable'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        $sumaMedios = round($sumaMedios, 2);
        if (abs($sumaMedios - $montoAprobado) >= 0.009) {
            throw new InvalidArgumentException(
                sprintf(
                    'La suma de medios (Q%s) no coincide con el monto aprobado del crédito (Q%s). Diferencia: Q%s.',
                    number_format($sumaMedios, 2, '.', ''),
                    number_format($montoAprobado, 2, '.', ''),
                    number_format($sumaMedios - $montoAprobado, 2, '.', '')
                )
            );
        }

        // Pre-validar existencia de caja abierta y cuentas bancarias activas
        $requiereEfectivo = collect($mediosNormalizados)->contains('medio', 'EFECTIVO');
        $caja = null;
        if ($requiereEfectivo && Schema::hasTable('movimiento_cajas')) {
            $caja = CajaService::getCajaAbierta($userId, $credito->sucursal_id);
            if (!$caja) {
                throw new InvalidArgumentException('No hay una caja abierta en la sucursal para desembolsar la porción en efectivo.');
            }
        }

        $cuentasBancarias = [];
        foreach ($mediosNormalizados as $m) {
            if (in_array($m['medio'], ['CHEQUE', 'TRANSFERENCIA'], true)) {
                $cuenta = CtbBanco::with('cuentaContable')->find($m['cuenta_bancaria_id']);
                if (!$cuenta) {
                    throw new InvalidArgumentException("Cuenta bancaria #{$m['cuenta_bancaria_id']} no encontrada.");
                }
                if ($cuenta->estado !== 'activa') {
                    throw new InvalidArgumentException("La cuenta bancaria {$cuenta->numero_cuenta} no está activa.");
                }
                if (!$cuenta->cuenta_contable_id) {
                    throw new InvalidArgumentException("La cuenta bancaria {$cuenta->numero_cuenta} no tiene cuenta contable vinculada.");
                }
                if ($m['medio'] === 'CHEQUE') {
                    $dup = BancoMovimiento::where('cuenta_bancaria_id', $cuenta->id)
                        ->where('tipo', 'CHEQUE')
                        ->where('numero_documento', $m['referencia'])
                        ->exists();
                    if ($dup) {
                        throw new InvalidArgumentException("El cheque No. {$m['referencia']} ya existe en la cuenta {$cuenta->numero_cuenta}.");
                    }
                }
                $cuentasBancarias[$cuenta->id] = $cuenta;
            }
        }

        return DB::transaction(function () use (
            $credito,
            $mediosNormalizados,
            $cuentasBancarias,
            $caja,
            $montoAprobado,
            $fecha,
            $idempotencyKey,
            $data,
            $userId
        ) {
            // Re-bloquear crédito y cuentas bancarias dentro de la transacción para evitar doble desembolso/correlativo
            $credito = CreditoPrendario::whereKey($credito->id)->lockForUpdate()->firstOrFail();
            if (!in_array($credito->estado, ['aprobado', 'solicitado'], true)) {
                throw new InvalidArgumentException(
                    "No se puede desembolsar un crédito con estado '{$credito->estado}'. Debe estar 'aprobado' o 'solicitado'."
                );
            }
            if ($credito->monto_desembolsado && (float) $credito->monto_desembolsado > 0) {
                throw new InvalidArgumentException('Este crédito ya ha sido desembolsado.');
            }
            foreach (array_keys($cuentasBancarias) as $cuentaLockId) {
                $cuentasBancarias[$cuentaLockId] = CtbBanco::with('cuentaContable')
                    ->whereKey($cuentaLockId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            foreach ($mediosNormalizados as $mLock) {
                if ($mLock['medio'] === 'CHEQUE') {
                    $dupLock = BancoMovimiento::where('cuenta_bancaria_id', $mLock['cuenta_bancaria_id'])
                        ->where('tipo', 'CHEQUE')
                        ->where('numero_documento', $mLock['referencia'])
                        ->exists();
                    if ($dupLock) {
                        $ctaNum = $cuentasBancarias[$mLock['cuenta_bancaria_id']]->numero_cuenta ?? $mLock['cuenta_bancaria_id'];
                        throw new InvalidArgumentException("El cheque No. {$mLock['referencia']} ya existe en la cuenta {$ctaNum}.");
                    }
                }
            }

            $esMixto = count($mediosNormalizados) > 1;
            $formaPago = $esMixto ? 'mixto' : strtolower($mediosNormalizados[0]['medio']);
            $numeroMovimiento = 'DES-' . str_pad((string) $credito->id, 6, '0', STR_PAD_LEFT) . '-' . now()->format('YmdHis');

            $referencias = collect($mediosNormalizados)
                ->map(fn ($m) => $m['medio'] . ($m['referencia'] ? ":{$m['referencia']}" : '') . ' Q' . number_format($m['monto'], 2, '.', ''))
                ->implode(' | ');

            // El observador de CreditoMovimiento arma una póliza de caja por el total.
            // El desembolso mixto publica su propia póliza (caja y/o bancos), así que
            // se crea el kardex sin disparar ese asiento automático.
            $movimientoCredito = CreditoMovimiento::withoutEvents(function () use (
                $credito,
                $userId,
                $numeroMovimiento,
                $data,
                $mediosNormalizados,
                $fecha,
                $montoAprobado,
                $formaPago,
                $esMixto,
                $referencias
            ) {
                return CreditoMovimiento::create([
                    'credito_prendario_id' => $credito->id,
                    'usuario_id' => $userId,
                    'sucursal_id' => $credito->sucursal_id,
                    'cuota_id' => null,
                    'numero_movimiento' => $numeroMovimiento,
                    'numero_recibo' => $data['referencia_desembolso'] ?? ($mediosNormalizados[0]['referencia'] ?? null),
                    'tipo_movimiento' => 'desembolso',
                    'numero_cuota' => 0,
                    'fecha_movimiento' => $fecha,
                    'fecha_registro' => now(),
                    'monto_total' => $montoAprobado,
                    'capital' => $montoAprobado,
                    'interes' => 0,
                    'mora' => 0,
                    'otros_cargos' => 0,
                    'saldo_capital' => $montoAprobado,
                    'saldo_interes' => 0,
                    'saldo_mora' => 0,
                    'forma_pago' => $formaPago,
                    'concepto' => $esMixto ? "Desembolso mixto ({$referencias})" : "Desembolso inicial ({$formaPago})",
                    'observaciones' => $data['referencia_desembolso'] ?? null,
                    'estado' => 'activo',
                    'moneda' => 'GTQ',
                    'tipo_cambio' => 1,
                ]);
            });

            $lineasHaber = [];
            $bancoMovimientosCreados = [];
            $mediosGuardados = [];

            $cuentaCartera = $this->resolverCuentaCartera($credito->sucursal_id);
            $cuentaCaja = $this->resolverCuentaCaja($credito->sucursal_id);

            foreach ($mediosNormalizados as $idx => $m) {
                $cajaMovId = null;
                $bancoMovId = null;

                if ($m['medio'] === 'EFECTIVO') {
                    if ($caja) {
                        $cajaMov = MovimientoCaja::create([
                            'caja_id' => $caja->id,
                            'tipo' => 'egreso_desembolso',
                            'monto' => $m['monto'],
                            'concepto' => "Desembolso crédito #{$credito->numero_credito}" . ($esMixto ? ' (porción efectivo)' : ''),
                            'detalles_movimiento' => [
                                'tipo_operacion' => 'desembolso_credito',
                                'credito_prendario_id' => $credito->id,
                                'numero_credito' => $credito->numero_credito,
                                'movimiento_credito_id' => $movimientoCredito->id,
                                'es_mixto' => $esMixto,
                            ],
                            'estado' => 'aplicado',
                            'user_id' => $userId,
                        ]);
                        $cajaMovId = $cajaMov->id;
                    }

                    $lineasHaber[] = [
                        'cuenta_contable_id' => $cuentaCaja->id,
                        'debe' => 0.00,
                        'haber' => $m['monto'],
                        'detalle' => "Desembolso efectivo crédito #{$credito->numero_credito}",
                        'banco_ctb_id' => null,
                    ];
                } else {
                    $cuenta = $cuentasBancarias[$m['cuenta_bancaria_id']];
                    $tipoMovBanco = $m['medio'] === 'CHEQUE' ? 'CHEQUE' : 'TRANSFERENCIA_SALIDA';
                    $numDoc = $m['referencia'] ?: ('TRF-' . $credito->id . '-' . ($idx + 1));

                    $fechaBanco = $m['medio'] === 'TRANSFERENCIA' && !empty($m['fecha_transferencia'])
                        ? $m['fecha_transferencia']
                        : $fecha;
                    $datosBanco = [
                        'cuenta_bancaria_id' => $cuenta->id,
                        'sucursal_id' => $credito->sucursal_id ?? $cuenta->sucursal_id,
                        'tipo' => $tipoMovBanco,
                        'numero_documento' => $numDoc,
                        'fecha' => $fechaBanco,
                        'fecha_bancaria' => $fechaBanco,
                        'beneficiario' => $m['beneficiario'],
                        'concepto' => "Desembolso crédito #{$credito->numero_credito} ({$m['medio']})",
                        'negociable' => $m['medio'] === 'CHEQUE' ? empty($m['es_no_negociable']) : true,
                        'monto' => $m['monto'],
                        'estado' => 'EMITIDO',
                        'conciliado' => false,
                        'idempotency_key' => $idempotencyKey !== '' ? "{$idempotencyKey}-med-{$idx}" : null,
                        'usuario_id' => $userId,
                    ];
                    if (Schema::hasColumn('banco_movimientos', 'credito_prendario_id')) {
                        $datosBanco['credito_prendario_id'] = $credito->id;
                    }
                    if ($m['medio'] === 'CHEQUE' && Schema::hasColumn('banco_movimientos', 'cantidad_letras')) {
                        $datosBanco['cantidad_letras'] = app(NumeroALetrasService::class)->convertir((float) $m['monto']);
                    }
                    if ($m['medio'] === 'CHEQUE' && Schema::hasColumn('banco_movimientos', 'emitido')) {
                        $datosBanco['emitido'] = 0;
                    }
                    if (!empty($m['cuenta_destino_cliente']) && Schema::hasColumn('banco_movimientos', 'destino')) {
                        $datosBanco['destino'] = $m['cuenta_destino_cliente'];
                    }

                    $bancoMov = BancoMovimiento::create($datosBanco);
                    $bancoMovId = $bancoMov->id;
                    $bancoMovimientosCreados[] = $bancoMov;

                    $cuenta->saldo_actual = round((float) $cuenta->saldo_actual - $m['monto'], 2);
                    if ($m['medio'] === 'CHEQUE' && is_numeric($numDoc)) {
                        $numInt = (int) $numDoc;
                        if ($numInt >= (int) $cuenta->correlativo_cheque_actual) {
                            $cuenta->correlativo_cheque_actual = $numInt + 1;
                        }
                    }
                    $cuenta->save();

                    $lineasHaber[] = [
                        'cuenta_contable_id' => (int) $cuenta->cuenta_contable_id,
                        'debe' => 0.00,
                        'haber' => $m['monto'],
                        'detalle' => "Desembolso {$m['medio']} #{$numDoc} crédito #{$credito->numero_credito}",
                        'banco_ctb_id' => $cuenta->id,
                    ];
                }

                $filaMedio = [
                    'credito_prendario_id' => $credito->id,
                    'medio' => $m['medio'],
                    'monto' => $m['monto'],
                    'cuenta_bancaria_id' => $m['cuenta_bancaria_id'],
                    'referencia' => $m['referencia'],
                    'beneficiario' => $m['beneficiario'],
                    'banco_movimiento_id' => $bancoMovId,
                    'caja_movimiento_id' => $cajaMovId,
                    'idempotency_key' => $idempotencyKey !== '' ? $idempotencyKey : null,
                ];
                if (Schema::hasColumn('credito_desembolso_medios', 'sucursal_id')) {
                    $filaMedio['sucursal_id'] = $credito->sucursal_id;
                }
                if (Schema::hasColumn('credito_desembolso_medios', 'banco_id')) {
                    $filaMedio['banco_id'] = $m['banco_id']
                        ?? ($m['cuenta_bancaria_id'] ? ($cuentasBancarias[$m['cuenta_bancaria_id']]->banco_id ?? null) : null);
                }
                if (Schema::hasColumn('credito_desembolso_medios', 'fecha_transferencia')) {
                    $filaMedio['fecha_transferencia'] = $m['medio'] === 'TRANSFERENCIA' ? ($m['fecha_transferencia'] ?: $fecha) : null;
                }
                if (Schema::hasColumn('credito_desembolso_medios', 'cuenta_destino_cliente')) {
                    $filaMedio['cuenta_destino_cliente'] = $m['medio'] === 'TRANSFERENCIA' ? ($m['cuenta_destino_cliente'] ?: null) : null;
                }
                $mediosGuardados[] = $filaMedio;
            }

            // Construir UNA única póliza contable cuadrada
            $tipoPoliza = CtbTipoPoliza::where('codigo', 'PE')->first()
                ?? CtbTipoPoliza::query()->first();
            $monedaId = Moneda::where('codigo', 'GTQ')->value('id')
                ?? Moneda::query()->value('id');

            $totalDebe = $montoAprobado;
            $totalHaber = round(array_sum(array_column($lineasHaber, 'haber')), 2);
            if (abs($totalDebe - $totalHaber) >= 0.009) {
                throw new InvalidArgumentException('La póliza contable del desembolso mixto no cuadra.');
            }

            $diario = CtbDiario::create([
                'numero_comprobante' => $this->contabilidadService->generarNumeroComprobante($tipoPoliza?->codigo ?? 'PE', $credito->sucursal_id),
                'tipo_poliza_id' => $tipoPoliza?->id ?? 1,
                'moneda_id' => $monedaId ?? 1,
                'tipo_origen' => 'credito_prendario',
                'credito_prendario_id' => $credito->id,
                'movimiento_credito_id' => $movimientoCredito->id,
                'numero_documento' => $numeroMovimiento,
                'glosa' => "Desembolso {$formaPago} crédito #{$credito->numero_credito} ({$referencias})",
                'fecha_documento' => $fecha,
                'fecha_contabilizacion' => $fecha,
                'sucursal_id' => $credito->sucursal_id,
                'centro_costo_sucursal_id' => $credito->sucursal_id,
                'usuario_id' => $userId,
                'estado' => 'registrado',
                'editable' => false,
            ]);

            CtbMovimiento::create([
                'diario_id' => $diario->id,
                'cuenta_contable_id' => $cuentaCartera->id,
                'debe' => $montoAprobado,
                'haber' => 0.00,
                'numero_comprobante' => $diario->numero_comprobante,
                'detalle' => "Cartera crédito #{$credito->numero_credito}",
                'cliente_id' => $credito->cliente_id,
            ]);

            foreach ($lineasHaber as $linea) {
                CtbMovimiento::create([
                    'diario_id' => $diario->id,
                    'cuenta_contable_id' => $linea['cuenta_contable_id'],
                    'debe' => 0.00,
                    'haber' => $linea['haber'],
                    'numero_comprobante' => $diario->numero_comprobante,
                    'detalle' => $linea['detalle'],
                    'cliente_id' => $credito->cliente_id,
                    'banco_ctb_id' => $linea['banco_ctb_id'],
                ]);
            }

            foreach ($bancoMovimientosCreados as $bm) {
                $bm->diario_id = $diario->id;
                $bm->save();
            }

            $registrosMedios = [];
            foreach ($mediosGuardados as $mg) {
                $mg['diario_id'] = $diario->id;
                $medioGuardado = CreditoDesembolsoMedio::create($mg);
                $registrosMedios[] = $medioGuardado;
                if (!empty($mg['banco_movimiento_id']) && Schema::hasColumn('banco_movimientos', 'desembolso_medio_id')) {
                    BancoMovimiento::where('id', $mg['banco_movimiento_id'])->update([
                        'desembolso_medio_id' => $medioGuardado->id,
                    ]);
                }
            }

            $tiposMedio = collect($mediosNormalizados)->pluck('medio')->unique()->values();
            $clasificacion = $tiposMedio->count() > 1
                ? 'M'
                : match ($tiposMedio->first()) {
                    'CHEQUE' => 'C',
                    'TRANSFERENCIA' => 'T',
                    default => 'E',
                };

            // Actualizar crédito
            $datosActualizar = [
                'estado' => 'vigente',
                'fecha_desembolso' => $fecha,
                'monto_desembolsado' => $montoAprobado,
                'forma_desembolso' => $formaPago,
                'referencia_desembolso' => mb_substr($data['referencia_desembolso'] ?? $referencias, 0, 100),
                'cajero_id' => $userId,
            ];
            if (Schema::hasColumn('creditos_prendarios', 'clasificacion_desembolso')) {
                $datosActualizar['clasificacion_desembolso'] = $clasificacion;
            }
            if (
                Schema::hasColumn('creditos_prendarios', 'reglas_calculo_json')
                && $credito->reglas_calculo_json === null
                && $credito->plan_interes_id
            ) {
                $snapshotMotor = app(CreditEngineResolver::class)
                    ->construirSnapshotParaDesembolso($credito->planInteres);
                if ($snapshotMotor !== null) {
                    $datosActualizar['reglas_calculo_json'] = $snapshotMotor;
                }
            }
            $credito->update($datosActualizar);

            $credito->recalcularSaldosDesdeKardex();

            AuditoriaService::log(
                modulo: 'creditos',
                accion: 'desembolso_mixto',
                tabla: 'creditos_prendarios',
                registroId: (string) $credito->id,
                datosNuevos: [
                    'forma_desembolso' => $formaPago,
                    'monto' => $montoAprobado,
                    'medios' => $mediosNormalizados,
                    'diario_id' => $diario->id,
                ],
                descripcion: "Desembolso {$formaPago} de crédito #{$credito->numero_credito} por Q" . number_format($montoAprobado, 2)
            );

            if ($idempotencyKey !== '') {
                IdempotencyKey::guardar(
                    $idempotencyKey,
                    'desembolso_mixto',
                    $credito->id,
                    $movimientoCredito->id,
                    [
                        'movimiento_id' => $movimientoCredito->id,
                        'diario_id' => $diario->id,
                        'credito_id' => $credito->id,
                        'forma_desembolso' => $formaPago,
                        'monto' => $montoAprobado,
                    ]
                );
            }

            return [
                'idempotente' => false,
                'movimiento' => $movimientoCredito,
                'diario' => $diario,
                'medios' => $registrosMedios,
                'credito' => $credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos']),
            ];
        });
    }

    public function listarMedios(int $creditoId)
    {
        return CreditoDesembolsoMedio::with([
            'cuentaBancaria:id,nombre_banco,numero_cuenta,abreviatura',
            'diario:id,numero_comprobante,fecha_documento,estado',
        ])
            ->where('credito_prendario_id', $creditoId)
            ->orderBy('id')
            ->get();
    }

    private function resolverCuentaCartera(?int $sucursalId): CtbNomenclatura
    {
        if (Schema::hasTable('ctb_parametrizacion_cuentas')) {
            $param = CtbParametrizacionCuenta::query()
                ->where('tipo_operacion', 'credito_desembolso')
                ->where('tipo_movimiento', 'debe')
                ->where('activo', true)
                ->when($sucursalId, fn ($q) => $q->where(fn ($s) => $s->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id')))
                ->orderBy('orden')
                ->first();
            if ($param?->cuenta_contable_id) {
                $cuenta = CtbNomenclatura::find($param->cuenta_contable_id);
                if ($cuenta && $cuenta->acepta_movimientos) {
                    return $cuenta;
                }
            }
        }

        foreach (['11201001', '1101.02.001', '11201'] as $codigo) {
            $cuenta = CtbNomenclatura::where('codigo_cuenta', $codigo)->where('acepta_movimientos', true)->first();
            if ($cuenta) {
                return $cuenta;
            }
        }

        $fallback = CtbNomenclatura::where('acepta_movimientos', true)
            ->where(fn ($q) => $q->where('nombre_cuenta', 'like', '%credit%')->orWhere('nombre_cuenta', 'like', '%cartera%'))
            ->first()
            ?? CtbNomenclatura::where('acepta_movimientos', true)->first();

        if (!$fallback) {
            throw new InvalidArgumentException('No existe una cuenta contable de detalle para la cartera de créditos.');
        }

        return $fallback;
    }

    private function resolverCuentaCaja(?int $sucursalId): CtbNomenclatura
    {
        if (Schema::hasTable('ctb_parametrizacion_cuentas')) {
            $param = CtbParametrizacionCuenta::query()
                ->where('tipo_operacion', 'credito_desembolso')
                ->where('tipo_movimiento', 'haber')
                ->where('activo', true)
                ->when($sucursalId, fn ($q) => $q->where(fn ($s) => $s->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id')))
                ->orderBy('orden')
                ->first();
            if ($param?->cuenta_contable_id) {
                $cuenta = CtbNomenclatura::find($param->cuenta_contable_id);
                if ($cuenta && $cuenta->acepta_movimientos) {
                    return $cuenta;
                }
            }
        }

        foreach (['11101001', '1101.01.001', '11101'] as $codigo) {
            $cuenta = CtbNomenclatura::where('codigo_cuenta', $codigo)->where('acepta_movimientos', true)->first();
                if ($cuenta) {
                    return $cuenta;
                }
        }

        $fallback = CtbNomenclatura::where('acepta_movimientos', true)
            ->where('nombre_cuenta', 'like', '%caja%')
            ->first()
            ?? CtbNomenclatura::where('acepta_movimientos', true)->first();

        if (!$fallback) {
            throw new InvalidArgumentException('No existe una cuenta contable de detalle para Caja General.');
        }

        return $fallback;
    }
}
