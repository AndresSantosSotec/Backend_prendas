<?php

namespace App\Services\Nominas;

use App\Models\Nominas\NomCalendarioPago;
use App\Models\Nominas\NomContrato;
use App\Models\Nominas\NomDescuentoRecurrente;
use App\Models\Nominas\NomEmpleado;
use App\Models\Nominas\NomExcepcion;
use App\Models\Nominas\NomIncidencia;
use App\Models\Nominas\NomIngresoVariable;
use App\Models\Nominas\NomPago;
use App\Models\Nominas\NomPagoDescuento;
use App\Models\Nominas\NomPlanillaDetalle;
use App\Models\Nominas\NomPlanillaIva;
use App\Models\Nominas\NomPoliza;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomPrestamoAbono;
use App\Models\Nominas\NomPrestamoInterno;
use App\Models\Nominas\NomReciboFirmado;
use App\Models\Nominas\NomVacacion;
use App\Services\AuditoriaService;
use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class NominaOperacionService
{
    public const TIPOS_PAGO = [
        'ANTICIPO', 'MENSUAL', 'QUINCENAL', 'CATORCENAL',
        'SEMANAL', 'AGUINALDO', 'BONO14', 'VACACIONES', 'FINIQUITO',
    ];

    public function __construct(
        private readonly NominaMotorLegalService $motor,
        private readonly NominaParametrizacionService $paramService,
        private readonly NominaContabilidadService $contabService,
        private readonly PeriodoContableService $periodoService
    ) {
    }

    // ==================== 1. CALENDARIO DE PAGOS ====================

    public function listarCalendario(?int $anio = null, ?int $mes = null): Collection
    {
        return NomCalendarioPago::with(['frecuenciaPago:id,codigo,nombre,tipo', 'periodo:id,anio,mes,tipo,estado'])
            ->when($anio, fn ($q) => $q->where('anio', $anio))
            ->when($mes, fn ($q) => $q->where('mes', $mes))
            ->orderBy('fecha_programada')
            ->orderBy('id')
            ->get();
    }

    public function guardarCalendario(array $data, ?int $id = null, ?int $userId = null): NomCalendarioPago
    {
        $payload = [
            'anio' => (int) $data['anio'],
            'mes' => (int) $data['mes'],
            'frecuencia_pago_id' => $data['frecuencia_pago_id'] ?? null,
            'tipo_pago' => strtoupper(trim((string) $data['tipo_pago'])),
            'fecha_programada' => $data['fecha_programada'],
            'fecha_corte' => $data['fecha_corte'] ?? null,
            'estado' => strtoupper((string) ($data['estado'] ?? 'PROGRAMADO')),
            'periodo_id' => $data['periodo_id'] ?? null,
            'observaciones' => $data['observaciones'] ?? null,
            'usuario_id' => $userId ?? Auth::id(),
        ];

        if ($id) {
            $row = NomCalendarioPago::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomCalendarioPago::create($payload);
        }

        return $row->fresh(['frecuenciaPago:id,codigo,nombre,tipo']);
    }

    public function eliminarCalendario(int $id): void
    {
        NomCalendarioPago::findOrFail($id)->delete();
    }

    public function generarCalendarioAnual(int $anio, ?int $frecuenciaId = null, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $creados = 0;

        DB::transaction(function () use ($anio, $frecuenciaId, $userId, &$creados) {
            for ($mes = 1; $mes <= 12; $mes++) {
                $dia15 = Carbon::create($anio, $mes, 15)->toDateString();
                $finMes = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();

                $eventos = [
                    ['tipo_pago' => 'ANTICIPO', 'fecha_programada' => $dia15, 'fecha_corte' => $dia15, 'observaciones' => "Anticipo quincenal {$mes}/{$anio}"],
                    ['tipo_pago' => 'MENSUAL', 'fecha_programada' => $finMes, 'fecha_corte' => $finMes, 'observaciones' => "Planilla mensual {$mes}/{$anio}"],
                ];
                if ($mes === 7) {
                    $eventos[] = ['tipo_pago' => 'BONO14', 'fecha_programada' => $dia15, 'fecha_corte' => Carbon::create($anio, 6, 30)->toDateString(), 'observaciones' => "Bono 14 (Dto. 42-92) {$anio}"];
                }
                if ($mes === 12) {
                    $eventos[] = ['tipo_pago' => 'AGUINALDO', 'fecha_programada' => $dia15, 'fecha_corte' => Carbon::create($anio, 11, 30)->toDateString(), 'observaciones' => "Aguinaldo (Dto. 76-78) {$anio}"];
                }

                foreach ($eventos as $ev) {
                    $exists = NomCalendarioPago::where('anio', $anio)
                        ->where('mes', $mes)
                        ->where('tipo_pago', $ev['tipo_pago'])
                        ->exists();
                    if (!$exists) {
                        NomCalendarioPago::create([
                            'anio' => $anio,
                            'mes' => $mes,
                            'frecuencia_pago_id' => $frecuenciaId,
                            'tipo_pago' => $ev['tipo_pago'],
                            'fecha_programada' => $ev['fecha_programada'],
                            'fecha_corte' => $ev['fecha_corte'],
                            'estado' => 'PROGRAMADO',
                            'observaciones' => $ev['observaciones'],
                            'usuario_id' => $userId,
                        ]);
                        $creados++;
                    }
                }
            }
        });

        return [
            'anio' => $anio,
            'creados' => $creados,
            'total_anio' => NomCalendarioPago::where('anio', $anio)->count(),
            'eventos' => $this->listarCalendario($anio)->values()->all(),
        ];
    }

    // ==================== 2. INGRESOS VARIABLES ====================

    public function listarIngresosVariables(array $filtros = []): Collection
    {
        return NomIngresoVariable::with([
            'empleado:id,codigo_empleado,nombres,apellidos',
            'concepto:id,codigo,nombre,afecto_igss,afecto_isr,es_comision',
        ])
            ->when(!empty($filtros['anio']), fn ($q) => $q->where('anio', (int) $filtros['anio']))
            ->when(!empty($filtros['mes']), fn ($q) => $q->where('mes', (int) $filtros['mes']))
            ->when(!empty($filtros['empleado_id']), fn ($q) => $q->where('empleado_id', (int) $filtros['empleado_id']))
            ->orderByDesc('id')
            ->get();
    }

    public function guardarIngresoVariable(array $data, ?int $id = null, ?int $userId = null): NomIngresoVariable
    {
        if ($id) {
            $row = NomIngresoVariable::findOrFail($id);
            if ($row->estado === 'APLICADO' || $row->pago_id !== null) {
                throw new InvalidArgumentException('No se puede editar un ingreso variable que ya fue aplicado en un pago.');
            }
            $row->update(array_intersect_key($data, array_flip([
                'concepto_ingreso_id', 'anio', 'mes', 'fecha', 'monto', 'observaciones', 'estado',
            ])));
            return $row->fresh(['empleado:id,codigo_empleado,nombres,apellidos', 'concepto']);
        }

        $row = NomIngresoVariable::create([
            'empleado_id' => (int) $data['empleado_id'],
            'concepto_ingreso_id' => (int) $data['concepto_ingreso_id'],
            'anio' => (int) $data['anio'],
            'mes' => (int) $data['mes'],
            'fecha' => $data['fecha'] ?? Carbon::create((int) $data['anio'], (int) $data['mes'], 1)->toDateString(),
            'monto' => round((float) $data['monto'], 2),
            'observaciones' => $data['observaciones'] ?? null,
            'estado' => 'ACTIVO',
            'usuario_id' => $userId ?? Auth::id(),
        ]);

        return $row->fresh(['empleado:id,codigo_empleado,nombres,apellidos', 'concepto']);
    }

    public function eliminarIngresoVariable(int $id): void
    {
        $row = NomIngresoVariable::findOrFail($id);
        if ($row->estado === 'APLICADO' || $row->pago_id !== null) {
            throw new InvalidArgumentException('No se puede eliminar un ingreso variable que ya fue aplicado en un pago.');
        }
        $row->delete();
    }

    // ==================== 3. PAGOS (VISTA PREVIA -> APLICAR -> ANULAR) ====================

    public function previsualizarPagos(array $data, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $tipoPago = strtoupper(trim((string) $data['tipo_pago']));
        $guardarBorrador = array_key_exists('guardar_borrador', $data) ? (bool) $data['guardar_borrador'] : true;
        $modalidadAguinaldo = strtoupper((string) ($data['modalidad_aguinaldo'] ?? '100'));
        $montoOverride = isset($data['monto_override']) ? round((float) $data['monto_override'], 2) : null;
        $motivoOverride = trim((string) ($data['motivo_override'] ?? ''));

        $fechaInicio = Carbon::create($anio, $mes, 1)->toDateString();
        $fechaFin = $tipoPago === 'ANTICIPO'
            ? Carbon::create($anio, $mes, 15)->toDateString()
            : Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();
        $fechaPago = (string) ($data['fecha_pago'] ?? $fechaFin);

        $query = NomEmpleado::with(['departamento', 'frecuenciaPago', 'historialSalarios', 'contratoActual'])
            ->where('activo', true);

        if (!empty($data['empleado_id'])) {
            $query->where('id', (int) $data['empleado_id']);
        } elseif (!empty($data['empleado_ids']) && is_array($data['empleado_ids'])) {
            $query->whereIn('id', array_map('intval', $data['empleado_ids']));
        }
        if (!empty($data['sucursal_id'])) {
            $query->where('sucursal_id', (int) $data['sucursal_id']);
        }
        if (!empty($data['departamento_id'])) {
            $query->where('departamento_id', (int) $data['departamento_id']);
        }

        $empleados = $query->orderBy('apellidos')->get();
        if ($montoOverride !== null && $empleados->count() !== 1) {
            throw new InvalidArgumentException('El override manual solo se permite al previsualizar un empleado individual.');
        }

        $items = [];
        $alertas = [];

        DB::transaction(function () use (
            $empleados, $anio, $mes, $tipoPago, $fechaInicio, $fechaFin, $fechaPago,
            $guardarBorrador, $modalidadAguinaldo, $montoOverride, $motivoOverride, $userId,
            &$items, &$alertas
        ) {
            foreach ($empleados as $emp) {
                $duplicado = $this->verificarDuplicadoPago($emp->id, $tipoPago, $anio, $mes, $modalidadAguinaldo);
                $param = $this->paramService->resolverTodo($fechaPago, $emp->departamento_id, (string) $emp->regimen_igss);
                $vig = $param['vigencia_contable'];
                $incluirIncentivoIsr = $vig ? (bool) $vig->incluir_incentivo_isr : true;
                $pctAnticipoGlobal = $vig ? (float) $vig->porcentaje_anticipo_global : 40.0;

                $calcData = $this->calcularFilaEmpleado(
                    $emp, $anio, $mes, $tipoPago, $fechaInicio, $fechaFin, $fechaPago,
                    $param, $incluirIncentivoIsr, $pctAnticipoGlobal, $modalidadAguinaldo,
                    $montoOverride, $motivoOverride, $alertas
                );

                $pagoPersistido = null;
                if ($guardarBorrador && !$duplicado['bloqueado']) {
                    // Reemplaza borrador PREVISUALIZADO previo del mismo empleado/tipo/período
                    $previos = NomPago::where('empleado_id', $emp->id)
                        ->where('tipo_pago', $tipoPago)
                        ->where('anio', $anio)
                        ->where('mes', $mes)
                        ->where('estado', 'PREVISUALIZADO')
                        ->get();
                    foreach ($previos as $p) {
                        NomPagoDescuento::where('pago_id', $p->id)->delete();
                        $p->delete();
                    }

                    $pagoPersistido = NomPago::create([
                        'correlativo' => $this->generarCorrelativoPago($anio),
                        'empleado_id' => $emp->id,
                        'departamento_id' => $emp->departamento_id,
                        'sucursal_id' => $emp->sucursal_id,
                        'tipo_pago' => $tipoPago,
                        'anio' => $anio,
                        'mes' => $mes,
                        'fecha_pago' => $fechaPago,
                        'fecha_inicio' => $fechaInicio,
                        'fecha_fin' => $fechaFin,
                        'dias_laborados' => $calcData['dias_laborados'],
                        'salario_ordinario' => $calcData['salario_ordinario'],
                        'horas_extra_monto' => $calcData['horas_extra_monto'],
                        'bonificacion_incentivo' => $calcData['bonificacion_incentivo'],
                        'comisiones' => $calcData['comisiones'],
                        'otros_ingresos' => $calcData['otros_ingresos'],
                        'total_devengado' => $calcData['total_devengado'],
                        'igss_laboral' => $calcData['igss_laboral'],
                        'isr_retenido' => $calcData['isr_retenido'],
                        'embargos_judiciales' => $calcData['embargos_judiciales'],
                        'anticipo_descontado' => $calcData['anticipo_descontado'],
                        'prestamos_descontados' => $calcData['prestamos_descontados'],
                        'otros_descuentos' => $calcData['otros_descuentos'],
                        'total_deducciones' => $calcData['total_deducciones'],
                        'salario_neto' => $calcData['salario_neto'],
                        'igss_patronal' => $calcData['igss_patronal'],
                        'irtra' => $calcData['irtra'],
                        'intecap' => $calcData['intecap'],
                        'complemento_igss' => $calcData['complemento_igss'],
                        'estado' => 'PREVISUALIZADO',
                        'override_manual' => $calcData['override_manual'],
                        'motivo_override' => $calcData['motivo_override'],
                        'detalle_calculo' => json_encode($calcData['meta']),
                        'observaciones' => $calcData['observaciones'],
                        'usuario_id' => $userId,
                    ]);

                    foreach ($calcData['descuentos_detalle'] as $dItem) {
                        NomPagoDescuento::create([
                            'pago_id' => $pagoPersistido->id,
                            'tipo' => $dItem['tipo'],
                            'referencia_id' => $dItem['referencia_id'] ?? null,
                            'concepto' => $dItem['concepto'],
                            'monto_solicitado' => $dItem['monto_solicitado'],
                            'monto_aplicado' => $dItem['monto_aplicado'],
                            'prioridad' => $dItem['prioridad'],
                        ]);
                    }
                }

                if ($duplicado['bloqueado']) {
                    $alertas[] = "{$emp->codigo_empleado} {$emp->nombre_completo}: {$duplicado['motivo']}";
                }

                $items[] = array_merge([
                    'pago_id' => $pagoPersistido?->id,
                    'correlativo' => $pagoPersistido?->correlativo,
                    'empleado_id' => $emp->id,
                    'codigo_empleado' => $emp->codigo_empleado,
                    'nombre' => $emp->nombre_completo,
                    'departamento' => $emp->departamento?->nombre,
                    'duplicado' => $duplicado['bloqueado'],
                    'motivo_duplicado' => $duplicado['motivo'],
                    'estado' => $pagoPersistido?->estado ?? ($duplicado['bloqueado'] ? 'DUPLICADO' : 'SIMULADO'),
                ], $calcData);
            }
        });

        return [
            'anio' => $anio,
            'mes' => $mes,
            'tipo_pago' => $tipoPago,
            'fecha_pago' => $fechaPago,
            'total_empleados' => count($items),
            'total_devengado' => round(array_sum(array_column($items, 'total_devengado')), 2),
            'total_deducciones' => round(array_sum(array_column($items, 'total_deducciones')), 2),
            'total_neto' => round(array_sum(array_column($items, 'salario_neto')), 2),
            'alertas' => $alertas,
            'items' => $items,
        ];
    }

    public function aplicarPagos(array $pagoIds, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        if (empty($pagoIds)) {
            throw new InvalidArgumentException('Debe indicar al menos un pago previsualizado para aplicar.');
        }

        $aplicados = [];

        DB::transaction(function () use ($pagoIds, $userId, &$aplicados) {
            foreach ($pagoIds as $pid) {
                $pago = NomPago::with('empleado')->findOrFail((int) $pid);
                if ($pago->estado !== 'PREVISUALIZADO') {
                    throw new InvalidArgumentException("El pago {$pago->correlativo} no está en estado PREVISUALIZADO (actual: {$pago->estado}).");
                }

                $this->periodoService->asegurarPeriodoAbierto($pago->fecha_pago->toDateString(), $pago->sucursal_id);

                $meta = json_decode((string) $pago->detalle_calculo, true) ?: [];
                $modalidad = (string) ($meta['modalidad_aguinaldo'] ?? '100');
                $dup = $this->verificarDuplicadoPago($pago->empleado_id, $pago->tipo_pago, $pago->anio, $pago->mes, $modalidad, $pago->id);
                if ($dup['bloqueado']) {
                    throw new InvalidArgumentException("Pago duplicado para {$pago->empleado?->nombre_completo}: {$dup['motivo']}");
                }

                // Aplicar abonos de préstamos internos
                $abonosAplicados = [];
                if ((float) $pago->prestamos_descontados > 0) {
                    $restante = (float) $pago->prestamos_descontados;
                    $prestamos = NomPrestamoInterno::where('empleado_id', $pago->empleado_id)
                        ->where('estado', 'ACTIVO')
                        ->orderBy('id')
                        ->get();
                    foreach ($prestamos as $pr) {
                        if ($restante <= 0) {
                            break;
                        }
                        $abono = round(min($restante, (float) $pr->saldo_pendiente, (float) $pr->cuota_mensual), 2);
                        if ($abono <= 0) {
                            continue;
                        }
                        $nuevoSaldo = round(max(0.0, (float) $pr->saldo_pendiente - $abono), 2);
                        $pr->saldo_pendiente = $nuevoSaldo;
                        $pr->estado = $nuevoSaldo <= 0.01 ? 'LIQUIDADO' : 'ACTIVO';
                        $pr->save();

                        $abRow = NomPrestamoAbono::create([
                            'prestamo_id' => $pr->id,
                            'periodo_id' => $pago->periodo_id,
                            'fecha' => $pago->fecha_pago->toDateString(),
                            'monto' => $abono,
                            'saldo_posterior' => $nuevoSaldo,
                        ]);
                        $abonosAplicados[] = ['abono_id' => $abRow->id, 'prestamo_id' => $pr->id, 'monto' => $abono];
                        $restante = round($restante - $abono, 2);
                    }
                }

                // Rebajar saldos en descuentos recurrentes con saldo_pendiente
                $saldosRebajados = [];
                if ((float) $pago->embargos_judiciales > 0 || (float) $pago->otros_descuentos > 0) {
                    $descs = NomDescuentoRecurrente::where('empleado_id', $pago->empleado_id)
                        ->where('activo', true)
                        ->whereNotNull('saldo_pendiente')
                        ->where('saldo_pendiente', '>', 0)
                        ->whereDate('fecha_inicio', '<=', $pago->fecha_fin ?: $pago->fecha_pago)
                        ->orderBy('prioridad')
                        ->get();
                    $dispJud = (float) $pago->embargos_judiciales;
                    $dispOtros = (float) $pago->otros_descuentos;
                    foreach ($descs as $dr) {
                        if ($dr->tipo_descuento === 'JUDICIAL') {
                            $rebaja = round(min($dispJud, (float) $dr->monto_mensual, (float) $dr->saldo_pendiente), 2);
                            $dispJud = round(max(0.0, $dispJud - $rebaja), 2);
                        } else {
                            $rebaja = round(min($dispOtros, (float) $dr->monto_mensual, (float) $dr->saldo_pendiente), 2);
                            $dispOtros = round(max(0.0, $dispOtros - $rebaja), 2);
                        }
                        if ($rebaja > 0) {
                            $dr->saldo_pendiente = round(max(0.0, (float) $dr->saldo_pendiente - $rebaja), 2);
                            $dr->save();
                            $saldosRebajados[] = ['descuento_id' => $dr->id, 'monto' => $rebaja];
                        }
                    }
                }

                // Marcar ingresos variables del mes como APLICADO
                if (!empty($meta['ingresos_variable_ids'])) {
                    NomIngresoVariable::whereIn('id', $meta['ingresos_variable_ids'])
                        ->where('estado', 'ACTIVO')
                        ->update(['estado' => 'APLICADO', 'pago_id' => $pago->id]);
                }

                // Marcar ajuste anual ISR en diciembre si estaba encolado
                if ($pago->mes === 12 && $pago->tipo_pago === 'MENSUAL') {
                    NomPlanillaIva::where('empleado_id', $pago->empleado_id)
                        ->where('anio', $pago->anio)
                        ->where('encolar_ajuste_isr', true)
                        ->update(['ajuste_aplicado_en' => now()]);
                }

                $meta['abonos_aplicados'] = $abonosAplicados;
                $meta['saldos_descuentos_rebajados'] = $saldosRebajados;

                $pago->detalle_calculo = json_encode($meta);
                $pago->estado = 'APLICADO';
                $pago->aplicado_por = $userId;
                $pago->aplicado_en = now();
                $pago->save();

                AuditoriaService::log(
                    modulo: 'nominas',
                    accion: 'aplicar_pago',
                    tabla: 'nom_pagos',
                    registroId: (string) $pago->id,
                    datosNuevos: ['correlativo' => $pago->correlativo, 'salario_neto' => (float) $pago->salario_neto],
                    descripcion: "Pago {$pago->correlativo} ({$pago->tipo_pago}) aplicado a empleado #{$pago->empleado_id}"
                );

                $aplicados[] = $pago->fresh(['empleado:id,codigo_empleado,nombres,apellidos', 'descuentos']);
            }
        });

        return $aplicados;
    }

    public function anularPago(int $pagoId, string $motivo, ?int $userId = null): NomPago
    {
        $userId = $userId ?? Auth::id();
        $pago = NomPago::findOrFail($pagoId);

        if ($pago->estado === 'ANULADO') {
            throw new InvalidArgumentException("El pago {$pago->correlativo} ya está anulado.");
        }

        if ($pago->poliza_id) {
            $poliza = NomPoliza::find($pago->poliza_id);
            if ($poliza && $poliza->estado === 'CONTABILIZADA') {
                throw new InvalidArgumentException('No se puede anular un pago cuya póliza contable ya fue contabilizada.');
            }
        }

        $this->periodoService->asegurarPeriodoAbierto($pago->fecha_pago->toDateString(), $pago->sucursal_id);

        return DB::transaction(function () use ($pago, $motivo, $userId) {
            if ($pago->estado === 'APLICADO') {
                // Liberar ingresos variables
                NomIngresoVariable::where('pago_id', $pago->id)
                    ->update(['pago_id' => null, 'estado' => 'ACTIVO']);

                $meta = json_decode((string) $pago->detalle_calculo, true) ?: [];

                // Revertir abonos de préstamos
                foreach (($meta['abonos_aplicados'] ?? []) as $ab) {
                    $pr = NomPrestamoInterno::find($ab['prestamo_id'] ?? 0);
                    if ($pr) {
                        $pr->saldo_pendiente = round((float) $pr->saldo_pendiente + (float) ($ab['monto'] ?? 0), 2);
                        $pr->estado = 'ACTIVO';
                        $pr->save();
                    }
                    if (!empty($ab['abono_id'])) {
                        NomPrestamoAbono::where('id', $ab['abono_id'])->delete();
                    }
                }

                // Revertir saldos de descuentos recurrentes
                foreach (($meta['saldos_descuentos_rebajados'] ?? []) as $sr) {
                    $dr = NomDescuentoRecurrente::find($sr['descuento_id'] ?? 0);
                    if ($dr && $dr->saldo_pendiente !== null) {
                        $dr->saldo_pendiente = round((float) $dr->saldo_pendiente + (float) ($sr['monto'] ?? 0), 2);
                        $dr->save();
                    }
                }
            }

            $pago->update([
                'estado' => 'ANULADO',
                'anulado_por' => $userId,
                'anulado_en' => now(),
                'motivo_anulacion' => trim($motivo),
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'anular_pago',
                tabla: 'nom_pagos',
                registroId: (string) $pago->id,
                datosNuevos: ['motivo' => trim($motivo)],
                descripcion: "Pago {$pago->correlativo} anulado: {$motivo}"
            );

            return $pago->fresh(['empleado:id,codigo_empleado,nombres,apellidos', 'descuentos']);
        });
    }

    // ==================== 4. VACACIONES (Art. 130–134) ====================

    public function resumenVacacionesEmpleado(int $empleadoId, ?string $fechaCorte = null): array
    {
        $emp = NomEmpleado::with('contratoActual')->findOrFail($empleadoId);
        $corte = Carbon::parse($fechaCorte ?: now()->toDateString())->startOfDay();
        $ingreso = Carbon::parse($emp->contratoActual?->fecha_ingreso ?? $emp->fecha_ingreso)->startOfDay();
        $diasDerechoAnual = (float) ($emp->dias_vacaciones_contrato ?: 15);

        $aniosCompletos = (int) max(0, $ingreso->diffInYears($corte));
        $cicloInicio = $ingreso->copy()->addYears($aniosCompletos);
        $cicloFin = $cicloInicio->copy()->addYear()->subDay();
        $diasEnCicloActual = $corte->gte($cicloInicio) ? ($cicloInicio->diffInDays($corte) + 1) : 0;

        $registros = NomVacacion::where('empleado_id', $emp->id)
            ->where('estado', '!=', 'ANULADA')
            ->orderByDesc('ciclo_inicio')
            ->get();

        $totalGanados = round($aniosCompletos * $diasDerechoAnual, 2);
        $totalTomados = round((float) $registros->sum('dias_solicitados'), 2);
        $pendientes = round(max(0.0, $totalGanados - $totalTomados), 2);
        $proporcionalActual = round(($diasDerechoAnual / 365) * min(365, $diasEnCicloActual), 2);

        return [
            'empleado_id' => $emp->id,
            'fecha_ingreso' => $ingreso->toDateString(),
            'fecha_corte' => $corte->toDateString(),
            'dias_derecho_anual' => $diasDerechoAnual,
            'anios_completos' => $aniosCompletos,
            'ciclo_actual_inicio' => $cicloInicio->toDateString(),
            'ciclo_actual_fin' => $cicloFin->toDateString(),
            'dias_ciclo_actual' => $diasEnCicloActual,
            'dias_ganados_acumulados' => $totalGanados,
            'dias_tomados_acumulados' => $totalTomados,
            'dias_pendientes' => $pendientes,
            'dias_proporcionales_ciclo' => $proporcionalActual,
            'registros' => $registros->values()->all(),
        ];
    }

    public function registrarVacaciones(array $data, ?int $userId = null): NomVacacion
    {
        $emp = NomEmpleado::with('contratoActual')->findOrFail((int) $data['empleado_id']);
        $modalidad = strtoupper((string) $data['modalidad']); // GOZADAS | PAGADAS
        $diasSolicitados = round((float) $data['dias_solicitados'], 2);
        $permitirAdelanto = (bool) ($data['permitir_adelanto'] ?? false);

        if ($diasSolicitados <= 0) {
            throw new InvalidArgumentException('Los días solicitados deben ser mayores a 0.');
        }

        $resumen = $this->resumenVacacionesEmpleado($emp->id, $data['fecha_inicio'] ?? null);
        $disponible = $resumen['dias_pendientes'] + $resumen['dias_proporcionales_ciclo'];
        if (!$permitirAdelanto && $diasSolicitados > $disponible + 0.01) {
            throw new InvalidArgumentException("El empleado solo dispone de {$disponible} días de vacaciones (pendientes + proporcionales).");
        }

        $montoPagado = 0.00;
        if ($modalidad === 'PAGADAS') {
            $vacCalc = $this->motor->calcularVacaciones((float) $emp->salario_base, $diasSolicitados, 0.0);
            $montoPagado = $vacCalc['monto'];
        }

        $vac = NomVacacion::create([
            'empleado_id' => $emp->id,
            'contrato_id' => $emp->contratacion_actual_id,
            'ciclo_inicio' => $data['ciclo_inicio'] ?? $resumen['ciclo_actual_inicio'],
            'ciclo_fin' => $data['ciclo_fin'] ?? $resumen['ciclo_actual_fin'],
            'modalidad' => $modalidad,
            'fecha_inicio' => $data['fecha_inicio'] ?? null,
            'fecha_fin' => $data['fecha_fin'] ?? null,
            'dias_derecho' => $resumen['dias_derecho_anual'],
            'dias_solicitados' => $diasSolicitados,
            'monto_pagado' => $montoPagado,
            'estado' => $modalidad === 'PAGADAS' ? 'PAGADA' : 'PROGRAMADA',
            'observaciones' => $data['observaciones'] ?? null,
            'usuario_id' => $userId ?? Auth::id(),
        ]);

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'registrar_vacaciones',
            tabla: 'nom_vacaciones',
            registroId: (string) $vac->id,
            datosNuevos: $vac->toArray(),
            descripcion: "Vacaciones {$modalidad} ({$diasSolicitados} días) registradas para {$emp->codigo_empleado}"
        );

        return $vac->fresh('empleado:id,codigo_empleado,nombres,apellidos');
    }

    public function anularVacaciones(int $id, ?int $userId = null): NomVacacion
    {
        $vac = NomVacacion::findOrFail($id);
        $vac->update(['estado' => 'ANULADA']);
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'anular_vacaciones',
            tabla: 'nom_vacaciones',
            registroId: (string) $vac->id,
            descripcion: "Registro de vacaciones #{$vac->id} anulado"
        );
        return $vac->fresh();
    }

    // ==================== 5. FINIQUITO INTEGRAL ====================

    public function simularFiniquito(array $data): array
    {
        $emp = NomEmpleado::with(['historialSalarios', 'contratoActual', 'departamento'])->findOrFail((int) $data['empleado_id']);
        $fechaBaja = (string) ($data['fecha_baja'] ?? now()->toDateString());
        $fechaIngreso = (string) ($emp->contratoActual?->fecha_ingreso?->toDateString() ?? $emp->fecha_ingreso->toDateString());

        $corte = Carbon::parse($fechaBaja)->startOfDay();
        $ingreso = Carbon::parse($fechaIngreso)->startOfDay();
        $diasAntiguedad = (int) ($data['dias_antiguedad_total'] ?? max(0, $ingreso->diffInDays($corte) + 1));

        $tramos = $emp->historialSalarios->map(fn ($h) => [
            'fecha_vigencia' => $h->fecha_vigencia->toDateString(),
            'salario' => (float) $h->salario_nuevo,
        ])->all();
        $winIni = $corte->copy()->subMonths(6)->toDateString();
        $salarioPromedio = isset($data['salario_promedio'])
            ? round((float) $data['salario_promedio'], 2)
            : $this->motor->promedioSalarial($tramos, $winIni, $fechaBaja, (float) $emp->salario_base);

        $saldoPrestamos = isset($data['saldo_prestamos'])
            ? round((float) $data['saldo_prestamos'], 2)
            : round((float) NomPrestamoInterno::where('empleado_id', $emp->id)->where('estado', 'ACTIVO')->sum('saldo_pendiente'), 2);

        $param = $this->paramService->resolverTodo($fechaBaja, $emp->departamento_id, (string) $emp->regimen_igss);
        $vig = $param['vigencia_contable'];
        $baseIndemTipo = strtoupper((string) ($data['base_indemnizacion_tipo'] ?? $vig?->base_indemnizacion_tipo ?? 'CON_PRESTACIONES'));

        $vacResumen = $this->resumenVacacionesEmpleado($emp->id, $fechaBaja);
        $diasVacaciones = isset($data['dias_vacaciones'])
            ? (float) $data['dias_vacaciones']
            : round($vacResumen['dias_pendientes'] + $vacResumen['dias_proporcionales_ciclo'], 2);

        $calc = $this->motor->calcularFiniquitoIntegral([
            'salario_promedio' => $salarioPromedio,
            'dias_antiguedad_total' => $diasAntiguedad,
            'despido_injustificado' => (bool) ($data['despido_injustificado'] ?? false),
            'base_indemnizacion_tipo' => $baseIndemTipo,
            'dias_salario_pendiente' => (float) ($data['dias_salario_pendiente'] ?? 0),
            'bonificacion_incentivo' => (float) $emp->bonificacion_incentivo,
            'dias_aguinaldo' => (int) ($data['dias_aguinaldo'] ?? 0),
            'aguinaldo_ya_pagado' => (float) ($data['aguinaldo_ya_pagado'] ?? 0),
            'dias_bono14' => (int) ($data['dias_bono14'] ?? 0),
            'dias_vacaciones' => $diasVacaciones,
            'pagar_preaviso' => (bool) ($data['pagar_preaviso'] ?? false),
            'descontar_preaviso' => (bool) ($data['descontar_preaviso'] ?? false),
            'saldo_prestamos' => $saldoPrestamos,
            'otros_descuentos' => (float) ($data['otros_descuentos'] ?? 0),
            'tasas_igss' => $param['tasas_igss'],
            'flags' => [
                'tiene_igss' => (bool) $emp->tiene_igss,
                'tiene_irtra' => (bool) $emp->tiene_irtra,
                'tiene_intecap' => (bool) $emp->tiene_intecap,
            ],
            'tiene_aguinaldo' => (bool) $emp->tiene_aguinaldo,
            'tiene_bono14' => (bool) $emp->tiene_bono14,
            'tiene_vacaciones' => (bool) $emp->tiene_vacaciones,
        ]);

        return array_merge([
            'empleado_id' => $emp->id,
            'codigo_empleado' => $emp->codigo_empleado,
            'nombre' => $emp->nombre_completo,
            'fecha_ingreso' => $fechaIngreso,
            'fecha_baja' => $fechaBaja,
            'dias_antiguedad_total' => $diasAntiguedad,
            'salario_promedio' => $salarioPromedio,
            'dias_vacaciones' => $diasVacaciones,
        ], $calc);
    }

    public function aplicarFiniquito(array $data, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $sim = $this->simularFiniquito($data);
        $emp = NomEmpleado::findOrFail($sim['empleado_id']);
        $fechaBaja = $sim['fecha_baja'];
        $cerrarContrato = array_key_exists('cerrar_contrato', $data) ? (bool) $data['cerrar_contrato'] : true;

        $this->periodoService->asegurarPeriodoAbierto($fechaBaja, $emp->sucursal_id);

        return DB::transaction(function () use ($emp, $sim, $data, $fechaBaja, $cerrarContrato, $userId) {
            $carbon = Carbon::parse($fechaBaja);

            $prestacion = NomPrestacionPago::create([
                'empleado_id' => $emp->id,
                'tipo' => 'FINIQUITO',
                'anio' => (int) $carbon->year,
                'fecha_pago' => $fechaBaja,
                'dias_calculados' => $sim['dias_antiguedad_total'],
                'salario_promedio' => $sim['salario_promedio'],
                'salario_pendiente' => $sim['salario_pendiente'],
                'incentivo_proporcional' => $sim['incentivo_proporcional'],
                'indemnizacion' => $sim['indemnizacion'],
                'aguinaldo' => $sim['aguinaldo_proporcional'],
                'bono14' => $sim['bono14_proporcional'],
                'vacaciones' => $sim['vacaciones_proporcionales'],
                'preaviso' => $sim['preaviso_ingreso'],
                'descuento_prestamos' => $sim['saldo_prestamos'],
                'igss_finiquito' => $sim['igss_finiquito'],
                'monto_total' => $sim['neto_a_pagar'],
                'despido_injustificado' => (bool) ($data['despido_injustificado'] ?? false),
                'estado' => 'APLICADO',
                'observaciones' => $data['motivo_baja'] ?? $data['observaciones'] ?? 'Liquidación laboral',
                'usuario_id' => $userId,
            ]);

            $pago = NomPago::create([
                'correlativo' => $this->generarCorrelativoPago((int) $carbon->year),
                'empleado_id' => $emp->id,
                'departamento_id' => $emp->departamento_id,
                'sucursal_id' => $emp->sucursal_id,
                'tipo_pago' => 'FINIQUITO',
                'anio' => (int) $carbon->year,
                'mes' => (int) $carbon->month,
                'fecha_pago' => $fechaBaja,
                'dias_laborados' => $sim['dias_antiguedad_total'],
                'salario_ordinario' => $sim['salario_pendiente'],
                'bonificacion_incentivo' => $sim['incentivo_proporcional'],
                'otros_ingresos' => round($sim['indemnizacion'] + $sim['aguinaldo_proporcional'] + $sim['bono14_proporcional'] + $sim['vacaciones_proporcionales'] + $sim['preaviso_ingreso'], 2),
                'total_devengado' => $sim['total_ingresos'],
                'igss_laboral' => $sim['igss_finiquito'],
                'prestamos_descontados' => $sim['saldo_prestamos'],
                'otros_descuentos' => round($sim['preaviso_descuento'] + $sim['otros_descuentos'], 2),
                'total_deducciones' => $sim['total_deducciones'],
                'salario_neto' => $sim['neto_a_pagar'],
                'estado' => 'APLICADO',
                'detalle_calculo' => json_encode($sim),
                'observaciones' => $data['motivo_baja'] ?? 'Finiquito laboral',
                'usuario_id' => $userId,
                'aplicado_por' => $userId,
                'aplicado_en' => now(),
            ]);

            if ($sim['saldo_prestamos'] > 0) {
                NomPrestamoInterno::where('empleado_id', $emp->id)
                    ->where('estado', 'ACTIVO')
                    ->update(['saldo_pendiente' => 0.00, 'estado' => 'LIQUIDADO']);
            }

            if ($cerrarContrato) {
                NomContrato::where('empleado_id', $emp->id)
                    ->where('estado', 'VIGENTE')
                    ->update([
                        'fecha_baja' => $fechaBaja,
                        'motivo_baja' => $data['motivo_baja'] ?? 'Finiquito laboral',
                        'finiquito_id' => $prestacion->id,
                        'estado' => 'FINALIZADO',
                    ]);
                $emp->update([
                    'fecha_baja' => $fechaBaja,
                    'motivo_baja' => $data['motivo_baja'] ?? 'Finiquito laboral',
                    'estado' => 'INACTIVO',
                    'activo' => false,
                ]);
            }

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'aplicar_finiquito',
                tabla: 'nom_prestaciones_pagos',
                registroId: (string) $prestacion->id,
                datosNuevos: ['correlativo' => $pago->correlativo, 'neto' => $sim['neto_a_pagar']],
                descripcion: "Finiquito aplicado a {$emp->codigo_empleado} por Q" . number_format($sim['neto_a_pagar'], 2)
            );

            return [
                'prestacion' => $prestacion,
                'pago' => $pago,
                'calculo' => $sim,
            ];
        });
    }

    // ==================== 6. PRENÓMINA, PENDIENTES, AJUSTE ISR, RECIBOS FIRMADOS ====================

    public function obtenerPrenomina(
        int $anio,
        int $mes,
        string $tipoPago = 'MENSUAL',
        ?int $sucursalId = null,
        ?int $departamentoId = null
    ): array {
        return $this->previsualizarPagos([
            'anio' => $anio,
            'mes' => $mes,
            'tipo_pago' => $tipoPago,
            'sucursal_id' => $sucursalId,
            'departamento_id' => $departamentoId,
            'guardar_borrador' => false,
        ]);
    }

    public function obtenerPendientesMes(
        int $anio,
        int $mes,
        ?int $sucursalId = null,
        ?int $departamentoId = null
    ): array {
        $empleados = NomEmpleado::with(['departamento:id,codigo,nombre', 'sucursal:id,codigo,nombre'])
            ->where('activo', true)
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($departamentoId, fn ($q) => $q->where('departamento_id', $departamentoId))
            ->orderBy('apellidos')
            ->get();

        $filas = [];
        $completos = 0;
        $parciales = 0;
        $pendientes = 0;

        foreach ($empleados as $emp) {
            $antAplicado = NomPago::where('empleado_id', $emp->id)->where('anio', $anio)->where('mes', $mes)->where('tipo_pago', 'ANTICIPO')->where('estado', 'APLICADO')->exists();
            $menAplicado = NomPago::where('empleado_id', $emp->id)->where('anio', $anio)->where('mes', $mes)->where('tipo_pago', 'MENSUAL')->where('estado', 'APLICADO')->exists();
            $reciboFirmado = NomReciboFirmado::where('empleado_id', $emp->id)->where('anio', $anio)->where('mes', $mes)->exists();
            $incidencias = NomIncidencia::where('empleado_id', $emp->id)->where('anio', $anio)->where('mes', $mes)->where('estado', '!=', 'ANULADA')->count();

            if ($menAplicado && $reciboFirmado) {
                $estadoMes = 'COMPLETO';
                $completos++;
            } elseif ($antAplicado || $menAplicado) {
                $estadoMes = 'PARCIAL';
                $parciales++;
            } else {
                $estadoMes = 'PENDIENTE';
                $pendientes++;
            }

            $filas[] = [
                'empleado_id' => $emp->id,
                'codigo_empleado' => $emp->codigo_empleado,
                'nombre' => $emp->nombre_completo,
                'departamento' => $emp->departamento?->nombre,
                'sucursal' => $emp->sucursal?->nombre,
                'anticipo_aplicado' => $antAplicado,
                'mensual_aplicado' => $menAplicado,
                'recibo_firmado' => $reciboFirmado,
                'incidencias_count' => $incidencias,
                'estado_mes' => $estadoMes,
            ];
        }

        return [
            'anio' => $anio,
            'mes' => $mes,
            'resumen' => [
                'total' => count($filas),
                'completos' => $completos,
                'parciales' => $parciales,
                'pendientes' => $pendientes,
            ],
            'empleados' => $filas,
        ];
    }

    public function encolarAjusteIsr(array $data, ?int $userId = null): array
    {
        $emp = NomEmpleado::findOrFail((int) $data['empleado_id']);
        $anio = (int) $data['anio'];
        $creditoIva = round(max(0.0, (float) $data['credito_iva_anual']), 2);

        $fechaCorte = Carbon::create($anio, 12, 31)->toDateString();
        $paramIsr = $this->paramService->resolverParametrosIsr($emp->departamento_id, $fechaCorte);
        $tope = (float) ($paramIsr['tope_planilla_iva'] ?? 12000.00);
        $topeAplicado = min($tope, $creditoIva);

        $row = NomPlanillaIva::updateOrCreate(
            ['empleado_id' => $emp->id, 'anio' => $anio],
            [
                'credito_iva_anual' => $creditoIva,
                'tope_aplicado' => $topeAplicado,
                'encolar_ajuste_isr' => true,
                'observaciones' => $data['observaciones'] ?? 'Encolado para ajuste anual ISR',
                'usuario_id' => $userId ?? Auth::id(),
            ]
        );

        $ajuste = null;
        if (isset($data['renta_bruta_anual'])) {
            $ajuste = $this->motor->ajusteAnualIsr(
                (float) $data['renta_bruta_anual'],
                (float) ($data['igss_laboral_anual'] ?? 0),
                (float) ($data['isr_retenido_acumulado'] ?? 0),
                $creditoIva,
                $paramIsr
            );
        }

        return [
            'planilla_iva' => $row,
            'tope_planilla_iva' => $tope,
            'credito_aplicable' => $topeAplicado,
            'ajuste_proyectado' => $ajuste,
        ];
    }

    public function listarRecibosFirmados(array $filtros = []): Collection
    {
        return NomReciboFirmado::with([
            'empleado:id,codigo_empleado,nombres,apellidos',
            'pago:id,correlativo,tipo_pago,salario_neto',
        ])
            ->when(!empty($filtros['anio']), fn ($q) => $q->where('anio', (int) $filtros['anio']))
            ->when(!empty($filtros['mes']), fn ($q) => $q->where('mes', (int) $filtros['mes']))
            ->when(!empty($filtros['empleado_id']), fn ($q) => $q->where('empleado_id', (int) $filtros['empleado_id']))
            ->orderByDesc('id')
            ->get();
    }

    public function subirReciboFirmado(array $data, UploadedFile $archivo, ?int $userId = null): NomReciboFirmado
    {
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $dir = "nominas/recibos-firmados/{$anio}/" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT);
        $path = $archivo->store($dir, 'local');

        $row = NomReciboFirmado::create([
            'pago_id' => $data['pago_id'] ?? null,
            'planilla_detalle_id' => $data['planilla_detalle_id'] ?? null,
            'empleado_id' => (int) $data['empleado_id'],
            'anio' => $anio,
            'mes' => $mes,
            'archivo_path' => $path,
            'archivo_nombre' => $archivo->getClientOriginalName(),
            'mime_type' => $archivo->getClientMimeType(),
            'tamano_bytes' => (int) $archivo->getSize(),
            'observaciones' => $data['observaciones'] ?? null,
            'usuario_id' => $userId ?? Auth::id(),
        ]);

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'subir_recibo_firmado',
            tabla: 'nom_recibos_firmados',
            registroId: (string) $row->id,
            datosNuevos: ['archivo_nombre' => $row->archivo_nombre],
            descripcion: "Recibo firmado cargado para empleado #{$row->empleado_id} ({$mes}/{$anio})"
        );

        return $row->fresh(['empleado:id,codigo_empleado,nombres,apellidos', 'pago:id,correlativo,tipo_pago']);
    }

    public function eliminarReciboFirmado(int $id): void
    {
        $row = NomReciboFirmado::findOrFail($id);
        if ($row->archivo_path && Storage::disk('local')->exists($row->archivo_path)) {
            Storage::disk('local')->delete($row->archivo_path);
        }
        $row->delete();
    }

    // ==================== HELPERS INTERNOS ====================

    private function verificarDuplicadoPago(
        int $empleadoId,
        string $tipoPago,
        int $anio,
        int $mes,
        string $modalidadAguinaldo = '100',
        ?int $excluirPagoId = null
    ): array {
        $previos = NomPago::where('empleado_id', $empleadoId)
            ->where('tipo_pago', $tipoPago)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->where('estado', 'APLICADO')
            ->when($excluirPagoId, fn ($q) => $q->where('id', '!=', $excluirPagoId))
            ->get();

        if ($previos->isEmpty()) {
            return ['bloqueado' => false, 'motivo' => null, 'ya_pagado' => 0.0];
        }

        if ($tipoPago === 'AGUINALDO' && in_array($modalidadAguinaldo, ['50_50_TRAMO2'], true)) {
            $yaPagado = round((float) $previos->sum('salario_neto'), 2);
            return ['bloqueado' => false, 'motivo' => null, 'ya_pagado' => $yaPagado];
        }

        return [
            'bloqueado' => true,
            'motivo' => "Ya existe un pago APLICADO de {$tipoPago} para {$mes}/{$anio} ({$previos->first()->correlativo}).",
            'ya_pagado' => round((float) $previos->sum('salario_neto'), 2),
        ];
    }

    private function calcularFilaEmpleado(
        NomEmpleado $emp,
        int $anio,
        int $mes,
        string $tipoPago,
        string $fechaInicio,
        string $fechaFin,
        string $fechaPago,
        array $param,
        bool $incluirIncentivoIsr,
        float $pctAnticipoGlobal,
        string $modalidadAguinaldo,
        ?float $montoOverride,
        string $motivoOverride,
        array &$alertas
    ): array {
        $flags = [
            'tiene_igss' => (bool) $emp->tiene_igss,
            'tiene_irtra' => (bool) $emp->tiene_irtra,
            'tiene_intecap' => (bool) $emp->tiene_intecap,
        ];

        // ANTICIPO
        if ($tipoPago === 'ANTICIPO') {
            $exonerado = NomExcepcion::where('empleado_id', $emp->id)
                ->where('activo', true)
                ->where('tipo', 'EXONERA_ANTICIPO')
                ->where(fn ($q) => $q->whereNull('anio')->orWhere('anio', $anio))
                ->where(fn ($q) => $q->whereNull('mes')->orWhere('mes', $mes))
                ->exists();

            $pct = $emp->frecuenciaPago?->porcentaje_anticipo_default !== null
                ? (float) $emp->frecuenciaPago->porcentaje_anticipo_default
                : $pctAnticipoGlobal;

            $monto = $exonerado
                ? 0.00
                : $this->motor->calcularAnticipoQuincenal(
                    (float) $emp->salario_base,
                    (string) $emp->anticipo_modo,
                    (float) $emp->anticipo_valor,
                    $pct
                );

            return [
                'dias_laborados' => 15.0,
                'salario_ordinario' => $monto,
                'horas_extra_monto' => 0.00,
                'bonificacion_incentivo' => 0.00,
                'comisiones' => 0.00,
                'otros_ingresos' => 0.00,
                'total_devengado' => $monto,
                'igss_laboral' => 0.00,
                'isr_retenido' => 0.00,
                'embargos_judiciales' => 0.00,
                'anticipo_descontado' => 0.00,
                'prestamos_descontados' => 0.00,
                'otros_descuentos' => 0.00,
                'total_deducciones' => 0.00,
                'salario_neto' => $monto,
                'igss_patronal' => 0.00,
                'irtra' => 0.00,
                'intecap' => 0.00,
                'complemento_igss' => 0.00,
                'override_manual' => false,
                'motivo_override' => null,
                'observaciones' => $exonerado ? 'Exonerado de anticipo por excepción' : 'Anticipo quincenal',
                'descuentos_detalle' => [],
                'meta' => ['exonerado' => $exonerado],
            ];
        }

        // AGUINALDO / BONO14
        if (in_array($tipoPago, ['AGUINALDO', 'BONO14'], true)) {
            $tramos = $emp->historialSalarios->map(fn ($h) => [
                'fecha_vigencia' => $h->fecha_vigencia->toDateString(),
                'salario' => (float) $h->salario_nuevo,
            ])->all();
            $winIni = Carbon::parse($fechaPago)->subYear()->addDay()->toDateString();
            $prom = $this->motor->promedioSalarial($tramos, $winIni, $fechaPago, (float) $emp->salario_base);
            $ingreso = Carbon::parse($emp->contratoActual?->fecha_ingreso ?? $emp->fecha_ingreso)->startOfDay();
            $corte = Carbon::parse($fechaPago)->startOfDay();
            $dias = (int) min(365, max(0, $ingreso->diffInDays($corte) + 1));

            if ($tipoPago === 'AGUINALDO') {
                $yaPagado = round((float) NomPago::where('empleado_id', $emp->id)
                    ->where('tipo_pago', 'AGUINALDO')
                    ->where('anio', $anio)
                    ->where('estado', 'APLICADO')
                    ->sum('salario_neto'), 2);
                $agu = $this->motor->calcularAguinaldo($prom, $dias, $modalidadAguinaldo, $yaPagado, (bool) $emp->tiene_aguinaldo);
                $montoCalc = $agu['monto_pago'];
                $meta = array_merge($agu, ['salario_promedio' => $prom]);
            } else {
                $montoCalc = $this->motor->calcularBono14($prom, $dias, (bool) $emp->tiene_bono14);
                $meta = ['salario_promedio' => $prom, 'dias_laborados' => $dias];
            }

            $overrideFlag = false;
            $motivoOv = null;
            $montoFinal = $montoCalc;

            if ($montoOverride !== null) {
                if ($montoOverride < $montoCalc - 0.009) {
                    throw new InvalidArgumentException("No se permite reducir {$tipoPago} por debajo del monto legal calculado (Q" . number_format($montoCalc, 2) . ").");
                }
                if ($montoOverride > $montoCalc + 0.009) {
                    if ($motivoOverride === '') {
                        throw new InvalidArgumentException('Debe indicar el motivo cuando realiza un override manual al alza.');
                    }
                    $overrideFlag = true;
                    $motivoOv = $motivoOverride;
                    $montoFinal = $montoOverride;
                    $alertas[] = "Override manual al alza en {$tipoPago} para {$emp->codigo_empleado}: Q" . number_format($montoCalc, 2) . " → Q" . number_format($montoFinal, 2);
                }
            }

            return [
                'dias_laborados' => (float) $dias,
                'salario_ordinario' => $montoFinal,
                'horas_extra_monto' => 0.00,
                'bonificacion_incentivo' => 0.00,
                'comisiones' => 0.00,
                'otros_ingresos' => 0.00,
                'total_devengado' => $montoFinal,
                'igss_laboral' => 0.00,
                'isr_retenido' => 0.00,
                'embargos_judiciales' => 0.00,
                'anticipo_descontado' => 0.00,
                'prestamos_descontados' => 0.00,
                'otros_descuentos' => 0.00,
                'total_deducciones' => 0.00,
                'salario_neto' => $montoFinal,
                'igss_patronal' => 0.00,
                'irtra' => 0.00,
                'intecap' => 0.00,
                'complemento_igss' => 0.00,
                'override_manual' => $overrideFlag,
                'motivo_override' => $motivoOv,
                'observaciones' => "{$tipoPago} {$anio}" . ($overrideFlag ? " (override: {$motivoOv})" : ''),
                'descuentos_detalle' => [],
                'meta' => array_merge($meta, ['modalidad_aguinaldo' => $modalidadAguinaldo]),
            ];
        }

        // MENSUAL / QUINCENAL / CATORCENAL / SEMANAL
        $incidencias = NomIncidencia::where('empleado_id', $emp->id)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->where('estado', '!=', 'ANULADA')
            ->get();

        $diasSinGoce = 0.0;
        foreach ($incidencias as $inc) {
            if (in_array($inc->tipo, ['SUSPENSION_IGSS', 'MATERNIDAD', 'FALTA', 'FALTA_INJUSTIFICADA', 'PERMISO_SIN_GOCE'], true)) {
                $diasSinGoce += (float) ($inc->dias > 0 ? $inc->dias : $inc->cantidad);
            } elseif ($inc->tipo === 'INCAPACIDAD' && !$inc->con_goce) {
                $diasSinGoce += (float) ($inc->dias > 0 ? $inc->dias : $inc->cantidad);
            }
        }
        $horasExtra = (float) $incidencias->where('tipo', 'HORAS_EXTRA')->sum('cantidad');
        $bonosInc = round((float) $incidencias->where('tipo', 'BONO_VARIABLE')->sum('monto'), 2);

        $vars = NomIngresoVariable::with('concepto')
            ->where('empleado_id', $emp->id)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->where('estado', 'ACTIVO')
            ->get();

        $comisiones = 0.0;
        $otrosAfectos = $bonosInc;
        $otrosExentos = 0.0;
        $varIds = [];
        foreach ($vars as $v) {
            $varIds[] = $v->id;
            $c = $v->concepto;
            if ($c && $c->es_comision) {
                $comisiones = round($comisiones + (float) $v->monto, 2);
            } elseif ($c && !$c->afecto_igss) {
                $otrosExentos = round($otrosExentos + (float) $v->monto, 2);
            } else {
                $otrosAfectos = round($otrosAfectos + (float) $v->monto, 2);
            }
        }

        // Descuentos recurrentes activos (judiciales prioridad 3, otros prioridad 5)
        $descsRec = NomDescuentoRecurrente::where('empleado_id', $emp->id)
            ->where('activo', true)
            ->whereDate('fecha_inicio', '<=', $fechaFin)
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $fechaInicio))
            ->orderBy('prioridad')
            ->get();

        $embargos = 0.0;
        $otrosDesc = 0.0;
        foreach ($descsRec as $dr) {
            $cuota = $dr->saldo_pendiente !== null
                ? min((float) $dr->monto_mensual, (float) $dr->saldo_pendiente)
                : (float) $dr->monto_mensual;
            if ($cuota <= 0) {
                continue;
            }
            if ($dr->tipo_descuento === 'JUDICIAL') {
                $embargos = round($embargos + $cuota, 2);
            } else {
                $otrosDesc = round($otrosDesc + $cuota, 2);
            }
        }

        $cuotaPrestamos = 0.0;
        foreach (NomPrestamoInterno::where('empleado_id', $emp->id)->where('estado', 'ACTIVO')->get() as $pr) {
            $cuotaPrestamos = round($cuotaPrestamos + min((float) $pr->saldo_pendiente, (float) $pr->cuota_mensual), 2);
        }

        // Anticipo ya aplicado en el mismo mes
        $anticipoDesc = round((float) NomPago::where('empleado_id', $emp->id)
            ->where('anio', $anio)->where('mes', $mes)
            ->where('tipo_pago', 'ANTICIPO')->where('estado', 'APLICADO')
            ->sum('salario_neto'), 2);
        if ($anticipoDesc <= 0) {
            $anticipoDesc = round((float) NomPlanillaDetalle::where('empleado_id', $emp->id)
                ->where('es_anticipo', true)
                ->whereHas('periodo', fn ($q) => $q->where('anio', $anio)->where('mes', $mes))
                ->sum('salario_neto'), 2);
        }

        $ivaRow = NomPlanillaIva::where('empleado_id', $emp->id)->where('anio', $anio)->first();
        $creditoIva = $ivaRow ? (float) $ivaRow->credito_iva_anual : 0.0;
        $pagosPorAnio = $this->motor->pagosPorAnio($tipoPago === 'MENSUAL' ? 'MENSUAL' : (string) ($emp->frecuenciaPago?->tipo ?? 'MENSUAL'));

        $calc = $this->motor->calcularPagoPeriodo([
            'salario_base' => (float) $emp->salario_base,
            'bonificacion_incentivo' => (float) $emp->bonificacion_incentivo,
            'dias_sin_goce' => $diasSinGoce,
            'horas_extra' => $horasExtra,
            'jornada' => (string) $emp->jornada,
            'comisiones' => $comisiones,
            'otros_ingresos' => $otrosAfectos,
            'otros_ingresos_exentos_igss' => $otrosExentos,
            'tasas_igss' => $param['tasas_igss'],
            'flags' => $flags,
            'param_isr' => $param['parametros_isr'],
            'incluir_incentivo_isr' => $incluirIncentivoIsr,
            'credito_iva_anual' => $creditoIva,
            'pagos_por_anio' => $pagosPorAnio,
            'embargos_judiciales' => $embargos,
            'anticipo_quincenal' => $anticipoDesc,
            'prestamos' => $cuotaPrestamos,
            'otros_descuentos' => $otrosDesc,
        ]);

        $descuentosDetalle = array_map(fn ($d) => [
            'tipo' => $d['tipo'],
            'referencia_id' => null,
            'concepto' => $d['clave'],
            'monto_solicitado' => $d['monto_solicitado'],
            'monto_aplicado' => $d['monto_aplicado'],
            'prioridad' => $d['prioridad'],
        ], $calc['detalle_descuentos']);

        return [
            'dias_laborados' => $calc['dias_laborados'],
            'salario_ordinario' => $calc['salario_ordinario'],
            'horas_extra_monto' => $calc['horas_extra_monto'],
            'bonificacion_incentivo' => $calc['bonificacion_incentivo'],
            'comisiones' => $calc['comisiones'],
            'otros_ingresos' => $calc['otros_ingresos'],
            'total_devengado' => $calc['total_devengado'],
            'igss_laboral' => $calc['igss_laboral'],
            'isr_retenido' => $calc['isr_retenido'],
            'embargos_judiciales' => $calc['embargos_judiciales'],
            'anticipo_descontado' => $calc['anticipo_descontado'],
            'prestamos_descontados' => $calc['prestamos_descontados'],
            'otros_descuentos' => $calc['otros_descuentos'],
            'total_deducciones' => $calc['total_deducciones'],
            'salario_neto' => $calc['salario_neto'],
            'igss_patronal' => $calc['igss_patronal'],
            'irtra' => $calc['irtra'],
            'intecap' => $calc['intecap'],
            'complemento_igss' => $calc['complemento_igss'],
            'override_manual' => false,
            'motivo_override' => null,
            'observaciones' => "Pago {$tipoPago} {$mes}/{$anio}",
            'descuentos_detalle' => $descuentosDetalle,
            'meta' => [
                'ingresos_variable_ids' => $varIds,
                'regimen_igss' => $param['regimen_igss'],
                'isr_detalle' => $calc['isr_detalle'],
                'pendientes_descuento' => $calc['pendientes'],
            ],
        ];
    }

    private function generarCorrelativoPago(int $anio): string
    {
        $prefix = "REC-{$anio}-";
        $ultimo = NomPago::where('correlativo', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->value('correlativo');

        $seq = 1;
        if ($ultimo && preg_match('/^REC-\d{4}-(\d+)$/', $ultimo, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        do {
            $candidato = $prefix . str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
            $seq++;
        } while (NomPago::where('correlativo', $candidato)->exists());

        return $candidato;
    }
}
