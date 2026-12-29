<?php

namespace App\Services\Nominas;

use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Moneda;
use App\Models\Nominas\NomEmpleado;
use App\Models\Nominas\NomPago;
use App\Models\Nominas\NomPeriodo;
use App\Models\Nominas\NomPlanillaDetalle;
use App\Models\Nominas\NomPoliza;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomProvisionMensual;
use App\Models\Sucursal;
use App\Services\AuditoriaService;
use App\Services\Bancos\BancoOperacionService;
use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class NominaPolizaService
{
    public const TIPOS_POLIZA = ['ANTICIPO', 'MENSUAL', 'PRESTACION', 'PROVISION'];
    public const SUBTIPOS_PRESTACION = ['AGUINALDO', 'BONO14', 'VACACIONES', 'FINIQUITO'];

    public function __construct(
        private readonly BancoOperacionService $bancoService,
        private readonly PeriodoContableService $periodoService,
        private readonly NominaParametrizacionService $paramService,
        private readonly NominaContabilidadService $contabService,
        private readonly RepartoContableNominaService $repartoService,
        private readonly NominaMotorLegalService $motor
    ) {
    }

    // ==================== 1. PROVISIONES MENSUALES INDEPENDIENTES ====================

    public function registrarProvisionesMes(
        int $anio,
        int $mes,
        ?int $departamentoId = null,
        ?int $sucursalId = null,
        ?int $userId = null
    ): array {
        $fechaCorte = Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();
        $vig = $this->contabService->resolverVigencia($fechaCorte);
        $tasaIndem = (float) ($vig?->tasa_indemnizacion ?? 9.7222);

        $periodo = NomPeriodo::where('anio', $anio)->where('mes', $mes)->where('tipo', 'MENSUAL')->first();

        $pagos = NomPago::with('empleado')
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->whereIn('tipo_pago', ['MENSUAL', 'QUINCENAL', 'CATORCENAL', 'SEMANAL'])
            ->where('estado', 'APLICADO')
            ->when($departamentoId, fn ($q) => $q->where('departamento_id', $departamentoId))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $porEmpleado = [];

        if ($pagos->isNotEmpty()) {
            foreach ($pagos as $p) {
                $empId = (int) $p->empleado_id;
                $devReal = round((float) $p->salario_ordinario + (float) $p->horas_extra_monto + (float) $p->comisiones, 2);
                if (!isset($porEmpleado[$empId])) {
                    $porEmpleado[$empId] = [
                        'empleado' => $p->empleado,
                        'departamento_id' => $p->departamento_id,
                        'devengado_real' => 0.0,
                    ];
                }
                $porEmpleado[$empId]['devengado_real'] = round($porEmpleado[$empId]['devengado_real'] + $devReal, 2);
            }
        } elseif ($periodo) {
            $detalles = NomPlanillaDetalle::with('empleado')
                ->where('periodo_id', $periodo->id)
                ->get();
            foreach ($detalles as $d) {
                if ($departamentoId && (int) $d->empleado?->departamento_id !== $departamentoId) {
                    continue;
                }
                if ($sucursalId && (int) $d->empleado?->sucursal_id !== $sucursalId) {
                    continue;
                }
                $devReal = round((float) $d->salario_ordinario + (float) $d->horas_extra_monto, 2);
                $porEmpleado[(int) $d->empleado_id] = [
                    'empleado' => $d->empleado,
                    'departamento_id' => $d->empleado?->departamento_id,
                    'devengado_real' => $devReal,
                ];
            }
        }

        if (empty($porEmpleado)) {
            throw new InvalidArgumentException("No existen pagos o planilla mensual aplicada para calcular provisiones de {$mes}/{$anio}.");
        }

        $items = [];
        $totAgu = 0.0;
        $totB14 = 0.0;
        $totVac = 0.0;
        $totInd = 0.0;

        DB::transaction(function () use (
            $porEmpleado, $anio, $mes, $tasaIndem, $periodo,
            &$items, &$totAgu, &$totB14, &$totVac, &$totInd
        ) {
            foreach ($porEmpleado as $empId => $info) {
                /** @var NomEmpleado|null $emp */
                $emp = $info['empleado'];
                $flags = [
                    'tiene_aguinaldo' => $emp ? (bool) $emp->tiene_aguinaldo : true,
                    'tiene_bono14' => $emp ? (bool) $emp->tiene_bono14 : true,
                    'tiene_vacaciones' => $emp ? (bool) $emp->tiene_vacaciones : true,
                ];
                $calc = $this->motor->calcularProvisionesMensuales($info['devengado_real'], $tasaIndem, $flags);

                $row = NomProvisionMensual::updateOrCreate(
                    ['anio' => $anio, 'mes' => $mes, 'empleado_id' => $empId],
                    [
                        'periodo_id' => $periodo?->id ?? 0,
                        'departamento_id' => $info['departamento_id'],
                        'sueldo_devengado_real' => $info['devengado_real'],
                        'tasa_indemnizacion' => $tasaIndem,
                        'prov_aguinaldo' => $calc['prov_aguinaldo'],
                        'prov_bono14' => $calc['prov_bono14'],
                        'prov_vacaciones' => $calc['prov_vacaciones'],
                        'prov_indemnizacion' => $calc['prov_indemnizacion'],
                    ]
                );

                $totAgu = round($totAgu + $calc['prov_aguinaldo'], 2);
                $totB14 = round($totB14 + $calc['prov_bono14'], 2);
                $totVac = round($totVac + $calc['prov_vacaciones'], 2);
                $totInd = round($totInd + $calc['prov_indemnizacion'], 2);
                $items[] = $row->fresh('empleado:id,codigo_empleado,nombres,apellidos');
            }

            if ($periodo) {
                $periodo->update(['provisiones_registradas' => true]);
            }
        });

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'registrar_provisiones',
            tabla: 'nom_provisiones_mensuales',
            registroId: "{$anio}-{$mes}",
            datosNuevos: ['tasa_indemnizacion' => $tasaIndem, 'cantidad' => count($items)],
            descripcion: "Provisiones laborales {$mes}/{$anio} registradas (tasa indem. {$tasaIndem}%)"
        );

        return [
            'anio' => $anio,
            'mes' => $mes,
            'tasa_indemnizacion' => $tasaIndem,
            'total_aguinaldo' => $totAgu,
            'total_bono14' => $totB14,
            'total_vacaciones' => $totVac,
            'total_indemnizacion' => $totInd,
            'total_general' => round($totAgu + $totB14 + $totVac + $totInd, 2),
            'items' => $items,
        ];
    }

    // ==================== 2. GENERACIÓN DE PÓLIZA EN BORRADOR ====================

    public function generarPolizaBorrador(array $data, ?int $userId = null): NomPoliza
    {
        $userId = $userId ?? Auth::id();
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $tipo = strtoupper(trim((string) $data['tipo_poliza_nomina']));
        $subtipo = !empty($data['subtipo_prestacion']) ? strtoupper(trim((string) $data['subtipo_prestacion'])) : null;
        $deptoId = !empty($data['departamento_id']) ? (int) $data['departamento_id'] : null;
        $sucursalId = !empty($data['sucursal_id']) ? (int) $data['sucursal_id'] : null;

        if (!in_array($tipo, self::TIPOS_POLIZA, true)) {
            throw new InvalidArgumentException("Tipo de póliza de nómina inválido: {$tipo}.");
        }
        if ($tipo === 'PRESTACION' && (!$subtipo || !in_array($subtipo, self::SUBTIPOS_PRESTACION, true))) {
            throw new InvalidArgumentException('Debe indicar subtipo_prestacion válido (AGUINALDO, BONO14, VACACIONES o FINIQUITO).');
        }

        $fechaPoliza = (string) ($data['fecha_poliza'] ?? (
            $tipo === 'ANTICIPO'
                ? Carbon::create($anio, $mes, 15)->toDateString()
                : Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString()
        ));

        // Anti-duplicado contra pólizas ya CONTABILIZADAS
        $yaContab = NomPoliza::where('anio', $anio)
            ->where('mes', $mes)
            ->where('tipo_poliza_nomina', $tipo)
            ->when($subtipo, fn ($q) => $q->where('subtipo_prestacion', $subtipo), fn ($q) => $q->whereNull('subtipo_prestacion'))
            ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId), fn ($q) => $q->whereNull('departamento_id'))
            ->where('estado', 'CONTABILIZADA')
            ->exists();

        if ($yaContab) {
            throw new InvalidArgumentException("Ya existe una póliza {$tipo} CONTABILIZADA para {$mes}/{$anio} en este alcance.");
        }

        $vig = $this->contabService->resolverVigencia($fechaPoliza);
        $lineasCrudas = [];
        $pagoIds = [];
        $provisionIds = [];
        $resumenIgss = null;
        $glosa = trim((string) ($data['glosa'] ?? ''));

        switch ($tipo) {
            case 'ANTICIPO':
                [$lineasCrudas, $pagoIds] = $this->construirLineasAnticipo($anio, $mes, $deptoId, $sucursalId, $vig);
                $glosa = $glosa ?: "Anticipo quincenal nómina {$mes}/{$anio}";
                break;

            case 'MENSUAL':
                [$lineasCrudas, $pagoIds, $resumenIgss] = $this->construirLineasMensual($anio, $mes, $fechaPoliza, $deptoId, $sucursalId, $vig);
                $glosa = $glosa ?: "Planilla mensual {$mes}/{$anio}";
                break;

            case 'PROVISION':
                [$lineasCrudas, $provisionIds] = $this->construirLineasProvision($anio, $mes, $fechaPoliza, $deptoId, $sucursalId, $vig, $userId);
                $glosa = $glosa ?: "Provisiones laborales mensuales {$mes}/{$anio}";
                break;

            case 'PRESTACION':
                [$lineasCrudas, $pagoIds] = $this->construirLineasPrestacion($anio, $mes, $subtipo, $deptoId, $sucursalId, $vig);
                $glosa = $glosa ?: "Pago prestación {$subtipo} {$mes}/{$anio}";
                break;
        }

        $agrupado = $this->repartoService->agruparPorCuentaYLado($lineasCrudas);
        if (empty($agrupado['lineas']) || $agrupado['total_debe'] <= 0) {
            throw new InvalidArgumentException("No hay movimientos aplicables para generar la póliza {$tipo} {$mes}/{$anio}.");
        }
        if (!$agrupado['cuadra']) {
            throw new InvalidArgumentException(
                "La póliza generada no cuadra: Debe Q{$agrupado['total_debe']} ≠ Haber Q{$agrupado['total_haber']}."
            );
        }

        // Enriquecer con código y nombre de cuenta contable
        $cuentaIds = array_unique(array_column($agrupado['lineas'], 'cuenta_contable_id'));
        $cuentasMap = CtbNomenclatura::whereIn('id', $cuentaIds)->get()->keyBy('id');
        $lineasEnriquecidas = array_map(function ($l) use ($cuentasMap) {
            $cta = $cuentasMap->get($l['cuenta_contable_id']);
            return array_merge($l, [
                'codigo_cuenta' => $cta?->codigo_cuenta ?? '',
                'nombre_cuenta' => $cta?->nombre_cuenta ?? '',
            ]);
        }, $agrupado['lineas']);

        $periodo = NomPeriodo::where('anio', $anio)->where('mes', $mes)->where('tipo', $tipo === 'ANTICIPO' ? 'ANTICIPO' : 'MENSUAL')->first();

        return DB::transaction(function () use (
            $anio, $mes, $tipo, $subtipo, $deptoId, $sucursalId, $fechaPoliza, $glosa,
            $agrupado, $lineasEnriquecidas, $pagoIds, $provisionIds, $resumenIgss, $periodo, $userId
        ) {
            // Reemplaza cualquier borrador previo del mismo alcance
            NomPoliza::where('anio', $anio)
                ->where('mes', $mes)
                ->where('tipo_poliza_nomina', $tipo)
                ->when($subtipo, fn ($q) => $q->where('subtipo_prestacion', $subtipo), fn ($q) => $q->whereNull('subtipo_prestacion'))
                ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId), fn ($q) => $q->whereNull('departamento_id'))
                ->where('estado', 'BORRADOR')
                ->delete();

            $codigo = $this->generarCodigoPoliza($tipo, $anio, $mes, $subtipo);

            $poliza = NomPoliza::create([
                'codigo' => $codigo,
                'periodo_id' => $periodo?->id,
                'anio' => $anio,
                'mes' => $mes,
                'tipo_poliza_nomina' => $tipo,
                'subtipo_prestacion' => $subtipo,
                'departamento_id' => $deptoId,
                'sucursal_id' => $sucursalId,
                'fecha_poliza' => $fechaPoliza,
                'glosa' => $glosa,
                'total_debe' => $agrupado['total_debe'],
                'total_haber' => $agrupado['total_haber'],
                'estado' => 'BORRADOR',
                'detalle_json' => json_encode([
                    'lineas' => $lineasEnriquecidas,
                    'pago_ids' => array_values(array_unique($pagoIds)),
                    'provision_ids' => array_values(array_unique($provisionIds)),
                ]),
                'resumen_igss_json' => $resumenIgss ? json_encode($resumenIgss) : null,
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'generar_poliza_borrador',
                tabla: 'nom_polizas',
                registroId: (string) $poliza->id,
                datosNuevos: ['codigo' => $poliza->codigo, 'total_debe' => $agrupado['total_debe']],
                descripcion: "Póliza borrador {$poliza->codigo} generada ({$tipo} {$mes}/{$anio})"
            );

            return $poliza;
        });
    }

    public function verPoliza(int $polizaId): array
    {
        $poliza = NomPoliza::with(['departamento:id,codigo,nombre', 'sucursal:id,codigo,nombre', 'diario:id,numero_comprobante', 'diarioReverso:id,numero_comprobante'])->findOrFail($polizaId);
        $detalle = json_decode((string) $poliza->detalle_json, true) ?: [];
        $resumenIgss = $poliza->resumen_igss_json ? (json_decode((string) $poliza->resumen_igss_json, true) ?: null) : null;

        return [
            'poliza' => $poliza,
            'lineas' => $detalle['lineas'] ?? [],
            'pago_ids' => $detalle['pago_ids'] ?? [],
            'provision_ids' => $detalle['provision_ids'] ?? [],
            'resumen_igss' => $resumenIgss,
            'cuadra' => abs((float) $poliza->total_debe - (float) $poliza->total_haber) <= 0.001,
        ];
    }

    // ==================== 3. CONTABILIZAR (INMUTABLE) Y ANULAR (CON REVERSO) ====================

    public function contabilizarPoliza(int $polizaId, ?int $userId = null): NomPoliza
    {
        $userId = $userId ?? Auth::id();
        $poliza = NomPoliza::findOrFail($polizaId);

        if ($poliza->estado !== 'BORRADOR') {
            throw new InvalidArgumentException("Solo se puede contabilizar una póliza en estado BORRADOR (actual: {$poliza->estado}).");
        }

        $this->periodoService->asegurarPeriodoAbierto($poliza->fecha_poliza->toDateString(), $poliza->sucursal_id);

        $detalle = json_decode((string) $poliza->detalle_json, true) ?: [];
        $lineas = $detalle['lineas'] ?? [];
        if (count($lineas) < 2) {
            throw new InvalidArgumentException('La póliza debe contener al menos 2 líneas contables.');
        }

        return DB::transaction(function () use ($poliza, $detalle, $lineas, $userId) {
            $tipoCodigo = in_array($poliza->tipo_poliza_nomina, ['ANTICIPO', 'PRESTACION'], true) ? 'PE' : 'PD';
            $tipoOrigen = $poliza->tipo_poliza_nomina === 'PROVISION' ? 'ajuste' : 'gasto';

            $diario = $this->bancoService->crearPolizaBancaria(
                tipoCodigo: $tipoCodigo,
                tipoOrigen: $tipoOrigen,
                fecha: $poliza->fecha_poliza->toDateString(),
                numeroDocumento: $poliza->codigo,
                glosa: $poliza->glosa,
                sucursalId: $this->sucursalDefault($poliza->sucursal_id),
                monedaId: $this->monedaDefault(),
                lineas: $lineas,
                userId: $userId,
                codAux: 'NOM_' . $poliza->tipo_poliza_nomina
            );

            $poliza->update([
                'estado' => 'CONTABILIZADA',
                'diario_id' => $diario->id,
                'contabilizado_por' => $userId,
                'contabilizado_en' => now(),
            ]);

            if (!empty($detalle['pago_ids'])) {
                NomPago::whereIn('id', $detalle['pago_ids'])->update(['poliza_id' => $poliza->id]);
            }
            if (!empty($detalle['provision_ids'])) {
                NomProvisionMensual::whereIn('id', $detalle['provision_ids'])
                    ->update(['poliza_id' => $poliza->id, 'diario_id' => $diario->id]);
            }

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'contabilizar_poliza',
                tabla: 'nom_polizas',
                registroId: (string) $poliza->id,
                datosNuevos: ['diario_id' => $diario->id, 'numero_comprobante' => $diario->numero_comprobante],
                descripcion: "Póliza {$poliza->codigo} contabilizada en diario {$diario->numero_comprobante}"
            );

            return $poliza->fresh(['diario:id,numero_comprobante', 'departamento:id,codigo,nombre']);
        });
    }

    public function anularPoliza(int $polizaId, string $motivo, ?int $userId = null): NomPoliza
    {
        $userId = $userId ?? Auth::id();
        $poliza = NomPoliza::findOrFail($polizaId);

        if ($poliza->estado === 'ANULADA') {
            throw new InvalidArgumentException("La póliza {$poliza->codigo} ya está anulada.");
        }

        if ($poliza->estado === 'CONTABILIZADA') {
            $this->periodoService->asegurarPeriodoAbierto($poliza->fecha_poliza->toDateString(), $poliza->sucursal_id);
        }

        return DB::transaction(function () use ($poliza, $motivo, $userId) {
            $diarioReversoId = null;

            if ($poliza->estado === 'CONTABILIZADA' && $poliza->diario_id) {
                $detalle = json_decode((string) $poliza->detalle_json, true) ?: [];
                $lineasInvertidas = array_map(fn ($l) => [
                    'cuenta_contable_id' => $l['cuenta_contable_id'],
                    'debe' => round((float) ($l['haber'] ?? 0), 2),
                    'haber' => round((float) ($l['debe'] ?? 0), 2),
                    'detalle' => 'Reverso: ' . ($l['detalle'] ?? $poliza->glosa),
                ], $detalle['lineas'] ?? []);

                $diarioRev = $this->bancoService->crearPolizaBancaria(
                    tipoCodigo: 'PD',
                    tipoOrigen: 'ajuste',
                    fecha: $poliza->fecha_poliza->toDateString(),
                    numeroDocumento: "REV-{$poliza->codigo}",
                    glosa: "Reverso póliza {$poliza->codigo}: " . trim($motivo),
                    sucursalId: $this->sucursalDefault($poliza->sucursal_id),
                    monedaId: $this->monedaDefault(),
                    lineas: $lineasInvertidas,
                    userId: $userId,
                    codAux: 'NOM_REVERSO'
                );
                $diarioReversoId = $diarioRev->id;

                NomPago::where('poliza_id', $poliza->id)->update(['poliza_id' => null]);
                NomProvisionMensual::where('poliza_id', $poliza->id)->update(['poliza_id' => null]);
            }

            $poliza->update([
                'estado' => 'ANULADA',
                'diario_reverso_id' => $diarioReversoId,
                'anulado_por' => $userId,
                'anulado_en' => now(),
                'motivo_anulacion' => trim($motivo),
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'anular_poliza',
                tabla: 'nom_polizas',
                registroId: (string) $poliza->id,
                datosNuevos: ['motivo' => trim($motivo), 'diario_reverso_id' => $diarioReversoId],
                descripcion: "Póliza {$poliza->codigo} anulada: {$motivo}"
            );

            return $poliza->fresh(['diario:id,numero_comprobante', 'diarioReverso:id,numero_comprobante']);
        });
    }

    // ==================== 4. ESTADO GUIADO DE CIERRE MENSUAL (5 PASOS) ====================

    public function estadoCierreMensual(int $anio, int $mes, ?int $sucursalId = null): array
    {
        $pagosAplicados = NomPago::where('anio', $anio)->where('mes', $mes)
            ->where('estado', 'APLICADO')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->count();
        $provisionesCount = NomProvisionMensual::where('anio', $anio)->where('mes', $mes)->count();
        $polizasBorrador = NomPoliza::where('anio', $anio)->where('mes', $mes)->where('estado', 'BORRADOR')->count();
        $polizasContab = NomPoliza::where('anio', $anio)->where('mes', $mes)->where('estado', 'CONTABILIZADA')->count();
        $periodoCerrado = NomPeriodo::where('anio', $anio)->where('mes', $mes)->where('tipo', 'MENSUAL')->where('estado', 'CERRADO')->exists();

        return [
            'anio' => $anio,
            'mes' => $mes,
            'paso1_pagos_aplicados' => $pagosAplicados,
            'paso2_provisiones_registradas' => $provisionesCount,
            'paso3_polizas_borrador' => $polizasBorrador,
            'paso4_polizas_contabilizadas' => $polizasContab,
            'paso5_periodo_cerrado' => $periodoCerrado,
            'pasos' => [
                ['paso' => 1, 'titulo' => 'Pagos aplicados', 'completo' => $pagosAplicados > 0, 'detalle' => "{$pagosAplicados} pago(s)"],
                ['paso' => 2, 'titulo' => 'Provisiones registradas', 'completo' => $provisionesCount > 0, 'detalle' => "{$provisionesCount} empleado(s)"],
                ['paso' => 3, 'titulo' => 'Pólizas en borrador', 'completo' => ($polizasBorrador + $polizasContab) > 0, 'detalle' => "{$polizasBorrador} borrador(es)"],
                ['paso' => 4, 'titulo' => 'Pólizas contabilizadas', 'completo' => $polizasContab > 0 && $polizasBorrador === 0, 'detalle' => "{$polizasContab} contabilizada(s)"],
                ['paso' => 5, 'titulo' => 'Período cerrado', 'completo' => $periodoCerrado, 'detalle' => $periodoCerrado ? 'Cerrado' : 'Abierto'],
            ],
        ];
    }

    // ==================== CONSTRUCTORES DE LÍNEAS CONTABLES ====================

    private function construirLineasAnticipo(int $anio, int $mes, ?int $deptoId, ?int $sucursalId, $vig): array
    {
        $pagos = NomPago::where('anio', $anio)->where('mes', $mes)
            ->where('tipo_pago', 'ANTICIPO')->where('estado', 'APLICADO')
            ->whereNull('poliza_id')
            ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $total = 0.0;
        $pagoIds = [];
        if ($pagos->isNotEmpty()) {
            $total = round((float) $pagos->sum('salario_neto'), 2);
            $pagoIds = $pagos->pluck('id')->all();
        } else {
            $periodo = NomPeriodo::where('anio', $anio)->where('mes', $mes)->where('tipo', 'ANTICIPO')->first();
            if ($periodo) {
                $total = round((float) NomPlanillaDetalle::where('periodo_id', $periodo->id)->sum('salario_neto'), 2);
            }
        }

        if ($total <= 0) {
            return [[], []];
        }

        $ctaAnt = $vig?->cta_anticipo_id ?: $this->resolverCuenta(['%anticipo%', '%sueldo%']);
        $ctaSal = $vig?->cta_deposito_anticipo_id ?: $vig?->cta_banco_caja_id ?: $this->resolverCuenta(['%banco%', '%caja%'], $ctaAnt);

        return [[
            ['cuenta_contable_id' => $ctaAnt, 'debe' => $total, 'haber' => 0.00, 'detalle' => "Anticipos quincena {$mes}/{$anio}"],
            ['cuenta_contable_id' => $ctaSal, 'debe' => 0.00, 'haber' => $total, 'detalle' => "Salida anticipos {$mes}/{$anio}"],
        ], $pagoIds];
    }

    private function construirLineasMensual(int $anio, int $mes, string $fechaPoliza, ?int $deptoId, ?int $sucursalId, $vig): array
    {
        $pagos = NomPago::where('anio', $anio)->where('mes', $mes)
            ->whereIn('tipo_pago', ['MENSUAL', 'QUINCENAL', 'CATORCENAL', 'SEMANAL'])
            ->where('estado', 'APLICADO')
            ->whereNull('poliza_id')
            ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        if ($pagos->isEmpty()) {
            return [[], [], null];
        }

        $ctaGastoSueldo = $vig?->cta_gasto_sueldos_id ?: $this->resolverCuenta(['%sueldo%', '%salario%']);
        $ctaGastoBon = $vig?->cta_gasto_bonificacion_id ?: $ctaGastoSueldo;
        $ctaGastoHe = $vig?->cta_gasto_horas_extra_id ?: $ctaGastoSueldo;
        $ctaGastoCom = $vig?->cta_gasto_comisiones_id ?: $ctaGastoSueldo;
        $ctaGastoPat = $vig?->cta_gasto_cuota_patronal_id ?: $ctaGastoSueldo;

        $ctaPasIgss = $vig?->cta_pasivo_igss_id ?: $this->resolverCuenta(['%igss%', '%pasivo%'], $ctaGastoSueldo);
        $ctaPasIsr = $vig?->cta_pasivo_isr_id ?: $this->resolverCuenta(['%isr%', '%retenci%', '%pasivo%'], $ctaGastoSueldo);
        $ctaPasJud = $vig?->cta_pasivo_judiciales_id ?: $vig?->cta_pasivo_descuentos_id ?: $this->resolverCuenta(['%judicial%', '%descuento%', '%pasivo%'], $ctaGastoSueldo);
        $ctaAnt = $vig?->cta_anticipo_id ?: $this->resolverCuenta(['%anticipo%', '%sueldo%'], $ctaGastoSueldo);
        $ctaPasDesc = $vig?->cta_pasivo_descuentos_id ?: $this->resolverCuenta(['%descuento%', '%prestamo%', '%pasivo%'], $ctaGastoSueldo);
        $ctaSueldosPagar = $vig?->cta_sueldos_pagar_id ?: $this->resolverCuenta(['%sueldos por pagar%', '%nomina%', '%pasivo%'], $ctaGastoSueldo);

        $lineas = [];
        $totIgssLab = 0.0;
        $totIgssPat = 0.0;
        $totIrtra = 0.0;
        $totIntecap = 0.0;
        $totComp = 0.0;
        $totIsr = 0.0;
        $totJud = 0.0;
        $totAnt = 0.0;
        $totDesc = 0.0;
        $totNeto = 0.0;

        foreach ($pagos as $p) {
            $dep = $p->departamento_id ? (int) $p->departamento_id : 0;

            $conceptosDebe = [
                ['sueldos', round((float) $p->salario_ordinario + (float) $p->otros_ingresos, 2), $ctaGastoSueldo, 'Sueldos ordinarios'],
                ['horas_extra', round((float) $p->horas_extra_monto, 2), $ctaGastoHe, 'Horas extra'],
                ['bonificacion', round((float) $p->bonificacion_incentivo, 2), $ctaGastoBon, 'Bonificación incentivo'],
                ['comisiones', round((float) $p->comisiones, 2), $ctaGastoCom, 'Comisiones'],
                ['igss_patronal', round((float) $p->igss_patronal + (float) $p->irtra + (float) $p->intecap, 2), $ctaGastoPat, 'Cuota patronal IGSS/IRTRA/INTECAP'],
            ];

            foreach ($conceptosDebe as [$concepto, $monto, $fallbackCta, $lbl]) {
                if ($monto <= 0) {
                    continue;
                }
                $repartoCfg = $dep > 0 ? $this->paramService->resolverRepartoContable($dep, $concepto, $fechaPoliza) : ['lineas' => []];
                $dist = $this->repartoService->distribuir($monto, $repartoCfg['lineas'], $fallbackCta, $concepto);
                foreach ($dist['lineas'] as $dl) {
                    $lineas[] = [
                        'cuenta_contable_id' => $dl['cuenta_contable_id'],
                        'debe' => $dl['monto'],
                        'haber' => 0.00,
                        'detalle' => "{$lbl} {$mes}/{$anio}",
                    ];
                }
                if ($dist['monto_sin_asignar'] > 0) {
                    $lineas[] = [
                        'cuenta_contable_id' => $fallbackCta,
                        'debe' => $dist['monto_sin_asignar'],
                        'haber' => 0.00,
                        'detalle' => "{$lbl} (sin asignar) {$mes}/{$anio}",
                    ];
                }
            }

            $comp = round((float) $p->complemento_igss, 2);
            if ($comp > 0) {
                $ctaComp = $this->paramService->resolverCuentaComplementoIgss($dep > 0 ? $dep : null, $fechaPoliza);
                if (!$ctaComp) {
                    throw new InvalidArgumentException("Falta configurar la cuenta de gasto de Complemento IGSS para el departamento #{$dep}.");
                }
                $lineas[] = [
                    'cuenta_contable_id' => $ctaComp,
                    'debe' => $comp,
                    'haber' => 0.00,
                    'detalle' => "Complemento IGSS base mínima {$mes}/{$anio}",
                ];
            }

            $totIgssLab = round($totIgssLab + (float) $p->igss_laboral, 2);
            $totIgssPat = round($totIgssPat + (float) $p->igss_patronal, 2);
            $totIrtra = round($totIrtra + (float) $p->irtra, 2);
            $totIntecap = round($totIntecap + (float) $p->intecap, 2);
            $totComp = round($totComp + $comp, 2);
            $totIsr = round($totIsr + (float) $p->isr_retenido, 2);
            $totJud = round($totJud + (float) $p->embargos_judiciales, 2);
            $totAnt = round($totAnt + (float) $p->anticipo_descontado, 2);
            $totDesc = round($totDesc + (float) $p->prestamos_descontados + (float) $p->otros_descuentos, 2);
            $totNeto = round($totNeto + (float) $p->salario_neto, 2);
        }

        $totalIgssPagar = round($totIgssLab + $totIgssPat + $totIrtra + $totIntecap + $totComp, 2);

        if ($totalIgssPagar > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasIgss, 'debe' => 0.00, 'haber' => $totalIgssPagar, 'detalle' => 'IGSS/IRTRA/INTECAP por pagar'];
        if ($totIsr > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasIsr, 'debe' => 0.00, 'haber' => $totIsr, 'detalle' => 'ISR empleados por pagar'];
        if ($totJud > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasJud, 'debe' => 0.00, 'haber' => $totJud, 'detalle' => 'Embargos judiciales por pagar'];
        if ($totAnt > 0) $lineas[] = ['cuenta_contable_id' => $ctaAnt, 'debe' => 0.00, 'haber' => $totAnt, 'detalle' => 'Liquidación anticipo quincenal'];
        if ($totDesc > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasDesc, 'debe' => 0.00, 'haber' => $totDesc, 'detalle' => 'Préstamos y otros descuentos'];
        if ($totNeto > 0) $lineas[] = ['cuenta_contable_id' => $ctaSueldosPagar, 'debe' => 0.00, 'haber' => $totNeto, 'detalle' => "Sueldos líquidos por pagar {$mes}/{$anio}"];

        $resumenIgss = [
            'igss_laboral' => $totIgssLab,
            'igss_patronal' => $totIgssPat,
            'irtra' => $totIrtra,
            'intecap' => $totIntecap,
            'complemento_igss' => $totComp,
            'total_igss_pagar' => $totalIgssPagar,
        ];

        return [$lineas, $pagos->pluck('id')->all(), $resumenIgss];
    }

    private function construirLineasProvision(int $anio, int $mes, string $fechaPoliza, ?int $deptoId, ?int $sucursalId, $vig, ?int $userId): array
    {
        $provs = NomProvisionMensual::where('anio', $anio)->where('mes', $mes)
            ->whereNull('poliza_id')
            ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId))
            ->get();

        if ($provs->isEmpty()) {
            $this->registrarProvisionesMes($anio, $mes, $deptoId, $sucursalId, $userId);
            $provs = NomProvisionMensual::where('anio', $anio)->where('mes', $mes)
                ->whereNull('poliza_id')
                ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId))
                ->get();
        }

        if ($provs->isEmpty()) {
            return [[], []];
        }

        $fallbackGasto = $vig?->cta_gasto_sueldos_id ?: $this->resolverCuenta(['%sueldo%', '%gasto%']);
        $fallbackPas = $vig?->cta_sueldos_pagar_id ?: $this->resolverCuenta(['%provisi%', '%pasivo%'], $fallbackGasto);

        $lineas = [];
        foreach ($provs as $pr) {
            $dep = $pr->departamento_id ? (int) $pr->departamento_id : 0;
            $items = [
                ['aguinaldo', (float) $pr->prov_aguinaldo, $vig?->cta_gasto_aguinaldo_id ?: $fallbackGasto, $vig?->cta_prov_aguinaldo_id ?: $fallbackPas, 'Provisión Aguinaldo'],
                ['bono14', (float) $pr->prov_bono14, $vig?->cta_gasto_bono14_id ?: $fallbackGasto, $vig?->cta_prov_bono14_id ?: $fallbackPas, 'Provisión Bono 14'],
                ['vacaciones', (float) $pr->prov_vacaciones, $vig?->cta_gasto_vacaciones_id ?: $fallbackGasto, $vig?->cta_prov_vacaciones_id ?: $fallbackPas, 'Provisión Vacaciones'],
                ['indemnizacion', (float) $pr->prov_indemnizacion, $vig?->cta_gasto_indemnizacion_id ?: $fallbackGasto, $vig?->cta_prov_indemnizacion_id ?: $fallbackPas, 'Provisión Indemnización'],
            ];

            foreach ($items as [$concepto, $monto, $ctaGasto, $ctaPas, $lbl]) {
                $m = round($monto, 2);
                if ($m <= 0) {
                    continue;
                }
                $repartoCfg = $dep > 0 ? $this->paramService->resolverRepartoContable($dep, $concepto, $fechaPoliza) : ['lineas' => []];
                $dist = $this->repartoService->distribuir($m, $repartoCfg['lineas'], $ctaGasto, $concepto);
                foreach ($dist['lineas'] as $dl) {
                    $lineas[] = ['cuenta_contable_id' => $dl['cuenta_contable_id'], 'debe' => $dl['monto'], 'haber' => 0.00, 'detalle' => "Gasto {$lbl}"];
                }
                if ($dist['monto_sin_asignar'] > 0) {
                    $lineas[] = ['cuenta_contable_id' => $ctaGasto, 'debe' => $dist['monto_sin_asignar'], 'haber' => 0.00, 'detalle' => "Gasto {$lbl}"];
                }
                $lineas[] = ['cuenta_contable_id' => $ctaPas, 'debe' => 0.00, 'haber' => $m, 'detalle' => "{$lbl} acumulada"];
            }
        }

        return [$lineas, $provs->pluck('id')->all()];
    }

    private function construirLineasPrestacion(int $anio, int $mes, string $subtipo, ?int $deptoId, ?int $sucursalId, $vig): array
    {
        $pagos = NomPago::where('anio', $anio)->where('mes', $mes)
            ->where('tipo_pago', $subtipo)->where('estado', 'APLICADO')
            ->whereNull('poliza_id')
            ->when($deptoId, fn ($q) => $q->where('departamento_id', $deptoId))
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        if ($pagos->isEmpty()) {
            return [[], []];
        }

        $ctaProv = match ($subtipo) {
            'AGUINALDO' => $vig?->cta_prov_aguinaldo_id,
            'BONO14' => $vig?->cta_prov_bono14_id,
            'VACACIONES' => $vig?->cta_prov_vacaciones_id,
            default => $vig?->cta_prov_indemnizacion_id,
        } ?: $this->resolverCuenta(['%provisi%', '%sueldos%', '%gasto%']);

        $ctaPago = $vig?->cta_sueldos_pagar_id ?: $vig?->cta_banco_caja_id ?: $this->resolverCuenta(['%banco%', '%caja%'], $ctaProv);
        $ctaIgss = $vig?->cta_pasivo_igss_id ?: $this->resolverCuenta(['%igss%', '%pasivo%'], $ctaProv);
        $ctaDesc = $vig?->cta_pasivo_descuentos_id ?: $this->resolverCuenta(['%descuento%', '%pasivo%'], $ctaProv);

        $totBruto = round((float) $pagos->sum('total_devengado'), 2);
        $totIgss = round((float) $pagos->sum('igss_laboral'), 2);
        $totDesc = round((float) $pagos->sum('prestamos_descontados') + (float) $pagos->sum('otros_descuentos'), 2);
        $totNeto = round((float) $pagos->sum('salario_neto'), 2);

        $lineas = [];
        if ($totBruto > 0) $lineas[] = ['cuenta_contable_id' => $ctaProv, 'debe' => $totBruto, 'haber' => 0.00, 'detalle' => "Rebaja provisión {$subtipo}"];
        if ($totIgss > 0) $lineas[] = ['cuenta_contable_id' => $ctaIgss, 'debe' => 0.00, 'haber' => $totIgss, 'detalle' => "IGSS {$subtipo}"];
        if ($totDesc > 0) $lineas[] = ['cuenta_contable_id' => $ctaDesc, 'debe' => 0.00, 'haber' => $totDesc, 'detalle' => "Descuentos {$subtipo}"];
        if ($totNeto > 0) $lineas[] = ['cuenta_contable_id' => $ctaPago, 'debe' => 0.00, 'haber' => $totNeto, 'detalle' => "Por pagar {$subtipo}"];

        return [$lineas, $pagos->pluck('id')->all()];
    }

    private function generarCodigoPoliza(string $tipo, int $anio, int $mes, ?string $subtipo): string
    {
        $pref = 'POL-NOM-' . substr($tipo, 0, 3) . ($subtipo ? '-' . substr($subtipo, 0, 3) : '') . "-{$anio}" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT) . '-';
        $seq = 1;
        do {
            $candidato = $pref . str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
            $seq++;
        } while (NomPoliza::where('codigo', $candidato)->exists());

        return $candidato;
    }

    private function resolverCuenta(array $patrones, ?int $excluirId = null): int
    {
        foreach ($patrones as $like) {
            $id = CtbNomenclatura::where('acepta_movimientos', true)
                ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
                ->whereRaw('LOWER(nombre_cuenta) LIKE ?', [$like])
                ->orderBy('codigo_cuenta')
                ->value('id');
            if ($id) {
                return (int) $id;
            }
        }
        $fallback = CtbNomenclatura::where('acepta_movimientos', true)
            ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
            ->orderBy('codigo_cuenta')
            ->value('id');
        if (!$fallback) {
            throw new InvalidArgumentException('No existe cuenta contable de detalle para contabilizar nóminas.');
        }
        return (int) $fallback;
    }

    private function sucursalDefault(?int $sucursalId = null): int
    {
        return (int) ($sucursalId ?: Auth::user()?->sucursal_id ?: Sucursal::query()->value('id') ?: 1);
    }

    private function monedaDefault(): int
    {
        return (int) (Moneda::where('codigo', 'GTQ')->value('id') ?: Moneda::query()->value('id') ?: 1);
    }
}
