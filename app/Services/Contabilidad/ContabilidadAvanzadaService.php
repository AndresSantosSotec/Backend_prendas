<?php

namespace App\Services\Contabilidad;

use App\Models\Contabilidad\CtbDiario;
use App\Models\Contabilidad\CtbMovimiento;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Contabilidad\CtbPlantillaPoliza;
use App\Models\Contabilidad\CtbTipoPoliza;
use App\Models\Moneda;
use App\Models\Sucursal;
use App\Services\AuditoriaService;
use App\Services\ContabilidadAutomaticaService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ContabilidadAvanzadaService
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly ContabilidadAutomaticaService $contabilidadAutomaticaService
    ) {
    }

    /**
     * Obtiene el Estado de Resultados para un rango de fechas (compatible MySQL y SQLite).
     */
    public function obtenerEstadoResultados(
        string $fechaInicio,
        string $fechaFin,
        ?int $sucursalId = null,
        ?int $fuenteFondoId = null,
        ?int $centroCostoId = null
    ): array {
        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', '!=', 'anulado')
            ->whereDate('d.fecha_contabilizacion', '>=', $fechaInicio)
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaFin)
            ->whereIn('n.tipo', ['ingreso', 'gasto', 'costos']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }
        if ($fuenteFondoId && Schema::hasColumn('ctb_diario', 'fuente_fondo_id')) {
            $query->where('d.fuente_fondo_id', $fuenteFondoId);
        }
        if ($centroCostoId && Schema::hasColumn('ctb_diario', 'centro_costo_sucursal_id')) {
            $query->where('d.centro_costo_sucursal_id', $centroCostoId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $ingresos = [];
        $gastos = [];
        $costos = [];

        foreach ($movimientos as $mov) {
            $nat = strtolower((string) $mov->naturaleza);
            $saldo = in_array($nat, ['acreedora', 'acreedor'], true)
                ? round((float) $mov->total_haber - (float) $mov->total_debe, 2)
                : round((float) $mov->total_debe - (float) $mov->total_haber, 2);

            $item = [
                'id' => $mov->id,
                'codigo_cuenta' => (string) $mov->codigo_cuenta,
                'nombre_cuenta' => (string) $mov->nombre_cuenta,
                'tipo' => (string) $mov->tipo,
                'total_debe' => round((float) $mov->total_debe, 2),
                'total_haber' => round((float) $mov->total_haber, 2),
                'saldo' => $saldo,
            ];

            if ($mov->tipo === 'ingreso') {
                $ingresos[] = $item;
            } elseif ($mov->tipo === 'gasto') {
                $gastos[] = $item;
            } elseif ($mov->tipo === 'costos') {
                $costos[] = $item;
            }
        }

        $totalIngresos = round(array_sum(array_column($ingresos, 'saldo')), 2);
        $totalGastos = round(array_sum(array_column($gastos, 'saldo')), 2);
        $totalCostos = round(array_sum(array_column($costos, 'saldo')), 2);
        $utilidadNeta = round($totalIngresos - $totalCostos - $totalGastos, 2);

        return [
            'ingresos' => ['cuentas' => $ingresos, 'total' => $totalIngresos],
            'costos' => ['cuentas' => $costos, 'total' => $totalCostos],
            'gastos' => ['cuentas' => $gastos, 'total' => $totalGastos],
            'total_ingresos' => $totalIngresos,
            'total_costos' => $totalCostos,
            'total_gastos' => $totalGastos,
            'utilidad_neta' => $utilidadNeta,
        ];
    }

    /**
     * Obtiene el Balance General acumulado hasta una fecha de corte (compatible MySQL y SQLite).
     */
    public function obtenerBalanceGeneral(
        string $fechaCorte,
        ?int $sucursalId = null,
        ?int $fuenteFondoId = null,
        ?int $centroCostoId = null
    ): array {
        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', '!=', 'anulado')
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaCorte)
            ->whereIn('n.tipo', ['activo', 'pasivo', 'patrimonio']);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }
        if ($fuenteFondoId && Schema::hasColumn('ctb_diario', 'fuente_fondo_id')) {
            $query->where('d.fuente_fondo_id', $fuenteFondoId);
        }
        if ($centroCostoId && Schema::hasColumn('ctb_diario', 'centro_costo_sucursal_id')) {
            $query->where('d.centro_costo_sucursal_id', $centroCostoId);
        }

        $movimientos = $query
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                'n.naturaleza',
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo', 'n.naturaleza')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $activos = [];
        $pasivos = [];
        $patrimonio = [];

        foreach ($movimientos as $mov) {
            $nat = strtolower((string) $mov->naturaleza);
            $saldo = in_array($nat, ['deudora', 'deudor'], true)
                ? round((float) $mov->total_debe - (float) $mov->total_haber, 2)
                : round((float) $mov->total_haber - (float) $mov->total_debe, 2);

            $item = [
                'id' => $mov->id,
                'codigo_cuenta' => (string) $mov->codigo_cuenta,
                'nombre_cuenta' => (string) $mov->nombre_cuenta,
                'tipo' => (string) $mov->tipo,
                'total_debe' => round((float) $mov->total_debe, 2),
                'total_haber' => round((float) $mov->total_haber, 2),
                'saldo' => $saldo,
            ];

            if ($mov->tipo === 'activo') {
                $activos[] = $item;
            } elseif ($mov->tipo === 'pasivo') {
                $pasivos[] = $item;
            } elseif ($mov->tipo === 'patrimonio') {
                $patrimonio[] = $item;
            }
        }

        // Incluir resultado del período acumulado hasta la fecha de corte
        $inicioAnio = Carbon::parse($fechaCorte)->startOfYear()->toDateString();
        $er = $this->obtenerEstadoResultados($inicioAnio, $fechaCorte, $sucursalId, $fuenteFondoId, $centroCostoId);
        $utilidadAcumulada = $er['utilidad_neta'];

        $totalActivos = round(array_sum(array_column($activos, 'saldo')), 2);
        $totalPasivos = round(array_sum(array_column($pasivos, 'saldo')), 2);
        $totalPatrimonio = round(array_sum(array_column($patrimonio, 'saldo')) + $utilidadAcumulada, 2);

        return [
            'activos' => ['cuentas' => $activos, 'total' => $totalActivos],
            'pasivos' => ['cuentas' => $pasivos, 'total' => $totalPasivos],
            'patrimonio' => ['cuentas' => $patrimonio, 'total' => $totalPatrimonio],
            'utilidad_acumulada' => $utilidadAcumulada,
            'total_activos' => $totalActivos,
            'total_pasivos' => $totalPasivos,
            'total_patrimonio' => $totalPatrimonio,
            'total_pasivo_patrimonio' => round($totalPasivos + $totalPatrimonio, 2),
        ];
    }

    /**
     * Genera en 1 clic una partida contable real y cuadrada desde una plantilla semiautomática.
     */
    public function generarPartidaDesdePlantilla(int $plantillaId, array $params, ?int $userId = null): CtbDiario
    {
        $plantilla = CtbPlantillaPoliza::with(['detalles.cuentaContable'])->findOrFail($plantillaId);

        if (!$plantilla->activo) {
            throw new \InvalidArgumentException('La plantilla seleccionada está inactiva.');
        }

        if ($plantilla->detalles->count() < 2) {
            throw new \InvalidArgumentException('La plantilla debe contener al menos 2 líneas de detalle.');
        }

        $fecha = (string) $params['fecha_contabilizacion'];
        $monto = round((float) $params['monto'], 2);
        $sucursalId = isset($params['sucursal_id']) ? (int) $params['sucursal_id'] : (int) (Sucursal::query()->value('id') ?? 1);
        $centroCostoId = isset($params['centro_costo_sucursal_id']) ? (int) $params['centro_costo_sucursal_id'] : $sucursalId;
        $fuenteFondoId = $params['fuente_fondo_id'] ?? $plantilla->fuente_fondo_id;

        $this->periodoService->asegurarPeriodoAbierto($fecha, $sucursalId);

        $debeDetalles = $plantilla->detalles->where('naturaleza', 'DEBE')->values();
        $haberDetalles = $plantilla->detalles->where('naturaleza', 'HABER')->values();

        if ($debeDetalles->isEmpty() || $haberDetalles->isEmpty()) {
            throw new \InvalidArgumentException('La plantilla debe tener al menos una línea al DEBE y una al HABER.');
        }

        $sumDebePct = round((float) $debeDetalles->sum('porcentaje'), 2);
        $sumHaberPct = round((float) $haberDetalles->sum('porcentaje'), 2);

        if (abs($sumDebePct - $sumHaberPct) >= 0.01) {
            throw new \InvalidArgumentException("La plantilla está descuadrada: DEBE {$sumDebePct}% vs HABER {$sumHaberPct}%.");
        }

        foreach ($plantilla->detalles as $det) {
            $cuenta = $det->cuentaContable;
            if (!$cuenta) {
                throw new \InvalidArgumentException('Una línea de la plantilla referencia una cuenta contable inexistente.');
            }
            if (!$cuenta->acepta_movimientos) {
                throw new \InvalidArgumentException("La cuenta {$cuenta->codigo_cuenta} ({$cuenta->nombre_cuenta}) no es cuenta de detalle.");
            }
        }

        $calcularLineas = function ($lineas, float $baseTotal, string $naturaleza): array {
            $resultado = [];
            $acumulado = 0.0;
            $count = $lineas->count();
            $pctTotal = (float) $lineas->sum('porcentaje');

            foreach ($lineas as $idx => $det) {
                $esUltima = $idx === ($count - 1);
                if ($esUltima) {
                    $valor = round($baseTotal - $acumulado, 2);
                } else {
                    $valor = round($baseTotal * ((float) $det->porcentaje / max($pctTotal, 0.01)), 2);
                    $acumulado = round($acumulado + $valor, 2);
                }

                $resultado[] = [
                    'cuenta_contable_id' => (int) $det->cuenta_contable_id,
                    'debe' => $naturaleza === 'DEBE' ? $valor : 0.00,
                    'haber' => $naturaleza === 'HABER' ? $valor : 0.00,
                    'detalle' => $det->concepto_linea ?: null,
                ];
            }

            return $resultado;
        };

        $lineasDebe = $calcularLineas($debeDetalles, $monto, 'DEBE');
        $lineasHaber = $calcularLineas($haberDetalles, $monto, 'HABER');
        $todasLineas = array_merge($lineasDebe, $lineasHaber);

        $totalDebe = round(array_sum(array_column($todasLineas, 'debe')), 2);
        $totalHaber = round(array_sum(array_column($todasLineas, 'haber')), 2);

        if (abs($totalDebe - $totalHaber) >= 0.009) {
            throw new \RuntimeException("Error de cuadre interno al generar póliza desde plantilla: Debe {$totalDebe} ≠ Haber {$totalHaber}.");
        }

        $diario = DB::transaction(function () use ($plantilla, $params, $fecha, $sucursalId, $centroCostoId, $fuenteFondoId, $todasLineas, $userId) {
            $tipoPoliza = $plantilla->tipo_poliza_id
                ? CtbTipoPoliza::find($plantilla->tipo_poliza_id)
                : CtbTipoPoliza::where('codigo', 'PD')->first();

            if (!$tipoPoliza) {
                $tipoPoliza = CtbTipoPoliza::query()->first();
            }

            $codigoPoliza = $tipoPoliza?->codigo ?? 'PD';
            $numeroComprobante = $this->contabilidadAutomaticaService->generarNumeroComprobante($codigoPoliza, $sucursalId);
            $monedaId = Moneda::where('codigo', config('contabilidad.moneda_defecto', 'GTQ'))->first()?->id
                ?? (Moneda::query()->value('id') ?? 1);

            $glosa = trim((string) ($params['glosa'] ?? '')) ?: "Partida semiautomática: {$plantilla->nombre}";

            $diario = CtbDiario::create([
                'numero_comprobante' => $numeroComprobante,
                'tipo_poliza_id' => $tipoPoliza?->id,
                'moneda_id' => $monedaId,
                'tipo_origen' => 'otro',
                'numero_documento' => $params['numero_documento'] ?? "PLT-{$plantilla->id}-{$numeroComprobante}",
                'glosa' => $glosa,
                'fecha_documento' => $fecha,
                'fecha_contabilizacion' => $fecha,
                'sucursal_id' => $sucursalId,
                'fuente_fondo_id' => $fuenteFondoId,
                'centro_costo_sucursal_id' => $centroCostoId,
                'usuario_id' => $userId ?? 1,
                'estado' => 'registrado',
                'editable' => true,
            ]);

            foreach ($todasLineas as $linea) {
                CtbMovimiento::create([
                    'diario_id' => $diario->id,
                    'cuenta_contable_id' => $linea['cuenta_contable_id'],
                    'debe' => $linea['debe'],
                    'haber' => $linea['haber'],
                    'numero_comprobante' => $numeroComprobante,
                    'detalle' => $linea['detalle'] ?: $glosa,
                ]);
            }

            return $diario;
        });

        $diario->load(['tipoPoliza', 'sucursal', 'fuenteFondo', 'centroCostoSucursal', 'movimientos.cuentaContable']);

        AuditoriaService::log(
            modulo: 'contabilidad',
            accion: 'generar_plantilla',
            tabla: 'ctb_diario',
            registroId: (string) $diario->id,
            datosNuevos: [
                'plantilla_id' => $plantilla->id,
                'plantilla_nombre' => $plantilla->nombre,
                'numero_comprobante' => $diario->numero_comprobante,
                'monto' => $monto,
                'fuente_fondo_id' => $fuenteFondoId,
                'centro_costo_sucursal_id' => $centroCostoId,
            ],
            descripcion: "Partida {$diario->numero_comprobante} generada en 1 clic desde plantilla '{$plantilla->nombre}'"
        );

        return $diario;
    }

    /**
     * Balance General Comparativo (corte actual vs corte anterior).
     */
    public function obtenerBalanceGeneralComparativo(
        string $fechaActual,
        string $fechaAnterior,
        ?int $sucursalId = null,
        ?int $fuenteFondoId = null
    ): array {
        $actual = $this->obtenerBalanceGeneral($fechaActual, $sucursalId, $fuenteFondoId);
        $anterior = $this->obtenerBalanceGeneral($fechaAnterior, $sucursalId, $fuenteFondoId);

        $mapAnt = [];
        foreach (['activos', 'pasivos', 'patrimonio'] as $grupoKey) {
            foreach (($anterior[$grupoKey]['cuentas'] ?? []) as $c) {
                $mapAnt[$c['codigo_cuenta']] = $c;
            }
        }

        $items = [];
        $vistos = [];

        foreach (['activos' => 'ACTIVO', 'pasivos' => 'PASIVO', 'patrimonio' => 'PATRIMONIO'] as $key => $grupo) {
            foreach (($actual[$key]['cuentas'] ?? []) as $c) {
                $cod = $c['codigo_cuenta'];
                $vistos[$cod] = true;
                $mAct = round((float) $c['saldo'], 2);
                $mAnt = round((float) ($mapAnt[$cod]['saldo'] ?? 0.0), 2);
                $var = round($mAct - $mAnt, 2);
                $varPct = abs($mAnt) > 0.009 ? round(($var / abs($mAnt)) * 100, 2) : ($mAct != 0.0 ? 100.0 : 0.0);

                $items[] = [
                    'grupo' => $grupo,
                    'codigo_cuenta' => $cod,
                    'nombre_cuenta' => $c['nombre_cuenta'],
                    'saldo_anterior' => $mAnt,
                    'saldo_actual' => $mAct,
                    'variacion' => $var,
                    'variacion_pct' => $varPct,
                ];
            }
        }

        // Incluir cuentas que solo tuvieron saldo en el corte anterior
        foreach ($mapAnt as $cod => $c) {
            if (isset($vistos[$cod])) {
                continue;
            }
            $mAnt = round((float) $c['saldo'], 2);
            $items[] = [
                'grupo' => strtoupper((string) $c['tipo']),
                'codigo_cuenta' => $cod,
                'nombre_cuenta' => $c['nombre_cuenta'],
                'saldo_anterior' => $mAnt,
                'saldo_actual' => 0.00,
                'variacion' => round(0.0 - $mAnt, 2),
                'variacion_pct' => abs($mAnt) > 0.009 ? -100.0 : 0.0,
            ];
        }

        return [
            'items' => $items,
            'estadisticas' => [
                'total_activos_anterior' => $anterior['total_activos'],
                'total_activos_actual' => $actual['total_activos'],
                'total_pasivos_anterior' => $anterior['total_pasivos'],
                'total_pasivos_actual' => $actual['total_pasivos'],
                'total_patrimonio_anterior' => $anterior['total_patrimonio'],
                'total_patrimonio_actual' => $actual['total_patrimonio'],
                'variacion_activos' => round($actual['total_activos'] - $anterior['total_activos'], 2),
            ],
        ];
    }

    /**
     * Estado de Cambios en el Patrimonio para un período.
     */
    public function obtenerEstadoCambiosPatrimonio(string $fechaInicio, string $fechaFin, ?int $sucursalId = null): array
    {
        $inicioDt = Carbon::parse($fechaInicio);
        $fechaPrevia = $inicioDt->copy()->subDay()->toDateString();

        $saldoInicialQuery = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', '!=', 'anulado')
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaPrevia)
            ->where('n.tipo', 'patrimonio');

        if ($sucursalId) {
            $saldoInicialQuery->where('d.sucursal_id', $sucursalId);
        }

        $iniRows = $saldoInicialQuery
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                DB::raw('COALESCE(SUM(m.haber) - SUM(m.debe), 0) as saldo_inicial')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta')
            ->get()
            ->keyBy('codigo_cuenta');

        $movPeriodoQuery = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', '!=', 'anulado')
            ->whereDate('d.fecha_contabilizacion', '>=', $fechaInicio)
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaFin)
            ->where('n.tipo', 'patrimonio');

        if ($sucursalId) {
            $movPeriodoQuery->where('d.sucursal_id', $sucursalId);
        }

        $movRows = $movPeriodoQuery
            ->select(
                'n.id',
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                DB::raw('COALESCE(SUM(m.haber), 0) as aumentos'),
                DB::raw('COALESCE(SUM(m.debe), 0) as disminuciones')
            )
            ->groupBy('n.id', 'n.codigo_cuenta', 'n.nombre_cuenta')
            ->get()
            ->keyBy('codigo_cuenta');

        $codigos = collect($iniRows->keys())->merge($movRows->keys())->unique()->sort()->values();
        $items = [];

        foreach ($codigos as $cod) {
            $ini = $iniRows->get($cod);
            $mov = $movRows->get($cod);
            $nombre = (string) ($mov->nombre_cuenta ?? $ini->nombre_cuenta ?? '');
            $sIni = round((float) ($ini->saldo_inicial ?? 0), 2);
            $aum = round((float) ($mov->aumentos ?? 0), 2);
            $dis = round((float) ($mov->disminuciones ?? 0), 2);
            $sFin = round($sIni + $aum - $dis, 2);

            $items[] = [
                'codigo_cuenta' => (string) $cod,
                'nombre_cuenta' => $nombre,
                'saldo_inicial' => $sIni,
                'aumentos' => $aum,
                'disminuciones' => $dis,
                'saldo_final' => $sFin,
            ];
        }

        // Agregar línea del Resultado Neto del Período
        $er = $this->obtenerEstadoResultados($fechaInicio, $fechaFin, $sucursalId);
        $utilidad = $er['utilidad_neta'];
        $items[] = [
            'codigo_cuenta' => 'RES-PER',
            'nombre_cuenta' => 'Resultado Neto del Período',
            'saldo_inicial' => 0.00,
            'aumentos' => $utilidad > 0 ? $utilidad : 0.00,
            'disminuciones' => $utilidad < 0 ? abs($utilidad) : 0.00,
            'saldo_final' => $utilidad,
        ];

        return [
            'items' => $items,
            'estadisticas' => [
                'total_inicial' => round(array_sum(array_column($items, 'saldo_inicial')), 2),
                'total_aumentos' => round(array_sum(array_column($items, 'aumentos')), 2),
                'total_disminuciones' => round(array_sum(array_column($items, 'disminuciones')), 2),
                'total_final' => round(array_sum(array_column($items, 'saldo_final')), 2),
                'resultado_periodo' => $utilidad,
            ],
        ];
    }

    /**
     * Partida Contable Consolidada: agrupa todos los movimientos activos del período por cuenta.
     */
    public function obtenerPartidaConsolidada(
        string $fechaInicio,
        string $fechaFin,
        ?int $sucursalId = null,
        ?int $fuenteFondoId = null
    ): array {
        $query = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'm.diario_id', '=', 'd.id')
            ->join('ctb_nomenclatura as n', 'm.cuenta_contable_id', '=', 'n.id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', '!=', 'anulado')
            ->whereDate('d.fecha_contabilizacion', '>=', $fechaInicio)
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaFin);

        if ($sucursalId) {
            $query->where('d.sucursal_id', $sucursalId);
        }
        if ($fuenteFondoId && Schema::hasColumn('ctb_diario', 'fuente_fondo_id')) {
            $query->where('d.fuente_fondo_id', $fuenteFondoId);
        }

        $rows = $query
            ->select(
                'n.codigo_cuenta',
                'n.nombre_cuenta',
                'n.tipo',
                DB::raw('COUNT(DISTINCT d.id) as cantidad_polizas'),
                DB::raw('COALESCE(SUM(m.debe), 0) as total_debe'),
                DB::raw('COALESCE(SUM(m.haber), 0) as total_haber')
            )
            ->groupBy('n.codigo_cuenta', 'n.nombre_cuenta', 'n.tipo')
            ->orderBy('n.codigo_cuenta')
            ->get();

        $items = $rows->map(fn ($r) => [
            'codigo_cuenta' => (string) $r->codigo_cuenta,
            'nombre_cuenta' => (string) $r->nombre_cuenta,
            'tipo' => strtoupper((string) $r->tipo),
            'cantidad_polizas' => (int) $r->cantidad_polizas,
            'total_debe' => round((float) $r->total_debe, 2),
            'total_haber' => round((float) $r->total_haber, 2),
        ])->values()->all();

        $totDebe = round(array_sum(array_column($items, 'total_debe')), 2);
        $totHaber = round(array_sum(array_column($items, 'total_haber')), 2);

        return [
            'items' => $items,
            'estadisticas' => [
                'cuentas' => count($items),
                'total_debe' => $totDebe,
                'total_haber' => $totHaber,
                'diferencia' => round($totDebe - $totHaber, 2),
                'cuadra' => abs($totDebe - $totHaber) < 0.009,
            ],
        ];
    }

    /**
     * Reporte de Retenciones de ISR por Pagar.
     */
    public function obtenerRetencionesIsrPorPagar(string $fechaInicio, string $fechaFin, ?int $sucursalId = null): array
    {
        if (!Schema::hasTable('retenciones_fiscales')) {
            return [
                'items' => [],
                'estadisticas' => ['cantidad' => 0, 'total_base' => 0.00, 'total_isr' => 0.00],
            ];
        }

        $query = DB::table('retenciones_fiscales as r')
            ->where('r.tipo', 'ISR')
            ->whereDate('r.fecha', '>=', $fechaInicio)
            ->whereDate('r.fecha', '<=', $fechaFin);

        $tieneProveedores = Schema::hasTable('proveedores');
        if ($tieneProveedores) {
            $query->leftJoin('proveedores as p', 'p.id', '=', 'r.proveedor_id')
                ->select('r.*', 'p.nit as proveedor_nit', 'p.razon_social as proveedor_nombre');
        } else {
            $query->select('r.*');
        }

        $rows = $query->orderBy('r.fecha')->get();

        $items = $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'fecha' => Carbon::parse($r->fecha)->format('d/m/Y'),
            'numero_constancia' => (string) $r->numero_constancia,
            'sentido' => (string) $r->sentido,
            'proveedor_nit' => (string) ($r->proveedor_nit ?? '—'),
            'proveedor_nombre' => (string) ($r->proveedor_nombre ?? '—'),
            'base' => round((float) $r->base, 2),
            'porcentaje' => round((float) $r->porcentaje, 2),
            'monto' => round((float) $r->monto, 2),
        ])->values()->all();

        return [
            'items' => $items,
            'estadisticas' => [
                'cantidad' => count($items),
                'total_base' => round(array_sum(array_column($items, 'base')), 2),
                'total_isr' => round(array_sum(array_column($items, 'monto')), 2),
            ],
        ];
    }

    /**
     * Estado de Flujo de Efectivo nativo (clasificado en Operación, Inversión y Financiamiento).
     */
    public function obtenerFlujoEfectivo(string $fechaInicio, string $fechaFin, ?int $sucursalId = null): array
    {
        $cuentasEfectivoIds = DB::table('ctb_nomenclatura')
            ->where('acepta_movimientos', true)
            ->where(function ($q) {
                $q->where('codigo_cuenta', 'like', '111%')
                    ->orWhere('codigo_cuenta', 'like', '1101%')
                    ->orWhere('codigo_cuenta', 'like', '1.1.01%')
                    ->orWhere('nombre_cuenta', 'like', '%caja%')
                    ->orWhere('nombre_cuenta', 'like', '%banco%');
            })
            ->pluck('id')
            ->all();

        if (empty($cuentasEfectivoIds)) {
            return [
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => $fechaFin,
                'saldo_inicial' => 0.00,
                'items' => [],
                'estadisticas' => [
                    'saldo_inicial' => 0.00,
                    'operacion_neto' => 0.00,
                    'inversion_neto' => 0.00,
                    'financiamiento_neto' => 0.00,
                    'flujo_neto' => 0.00,
                    'saldo_final' => 0.00,
                ],
            ];
        }

        $saldoInicialRaw = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'd.id', '=', 'm.diario_id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', 'registrado')
            ->whereIn('m.cuenta_contable_id', $cuentasEfectivoIds)
            ->whereDate('d.fecha_contabilizacion', '<', $fechaInicio)
            ->when($sucursalId, fn ($q) => $q->where('d.sucursal_id', $sucursalId))
            ->selectRaw('COALESCE(SUM(m.debe - m.haber), 0) as saldo')
            ->value('saldo');
        $saldoInicial = round((float) $saldoInicialRaw, 2);

        $movs = DB::table('ctb_movimientos as m')
            ->join('ctb_diario as d', 'd.id', '=', 'm.diario_id')
            ->whereNull('d.deleted_at')
            ->where('d.estado', 'registrado')
            ->whereIn('m.cuenta_contable_id', $cuentasEfectivoIds)
            ->whereDate('d.fecha_contabilizacion', '>=', $fechaInicio)
            ->whereDate('d.fecha_contabilizacion', '<=', $fechaFin)
            ->when($sucursalId, fn ($q) => $q->where('d.sucursal_id', $sucursalId))
            ->select(
                'd.tipo_origen',
                'm.debe',
                'm.haber'
            )
            ->get();

        $grupos = [
            'OPERACION' => ['label' => 'Actividades de Operación', 'entradas' => 0.0, 'salidas' => 0.0, 'detalle' => []],
            'INVERSION' => ['label' => 'Actividades de Inversión', 'entradas' => 0.0, 'salidas' => 0.0, 'detalle' => []],
            'FINANCIAMIENTO' => ['label' => 'Actividades de Financiamiento', 'entradas' => 0.0, 'salidas' => 0.0, 'detalle' => []],
        ];

        foreach ($movs as $mv) {
            $origen = strtolower((string) ($mv->tipo_origen ?? 'general'));
            $actividad = match (true) {
                str_contains($origen, 'activo') || str_contains($origen, 'invers') => 'INVERSION',
                str_contains($origen, 'finan') || str_contains($origen, 'capital') || str_contains($origen, 'aporte') || str_contains($origen, 'prestamo') => 'FINANCIAMIENTO',
                default => 'OPERACION',
            };

            $entrada = round((float) $mv->debe, 2);
            $salida = round((float) $mv->haber, 2);
            $grupos[$actividad]['entradas'] += $entrada;
            $grupos[$actividad]['salidas'] += $salida;

            $claveConcepto = $origen !== '' ? $origen : 'general';
            if (!isset($grupos[$actividad]['detalle'][$claveConcepto])) {
                $grupos[$actividad]['detalle'][$claveConcepto] = ['entradas' => 0.0, 'salidas' => 0.0];
            }
            $grupos[$actividad]['detalle'][$claveConcepto]['entradas'] += $entrada;
            $grupos[$actividad]['detalle'][$claveConcepto]['salidas'] += $salida;
        }

        $items = [];
        $netos = ['OPERACION' => 0.0, 'INVERSION' => 0.0, 'FINANCIAMIENTO' => 0.0];
        foreach ($grupos as $codigo => $g) {
            $netos[$codigo] = round($g['entradas'] - $g['salidas'], 2);
            foreach ($g['detalle'] as $concepto => $vals) {
                $items[] = [
                    'actividad' => $g['label'],
                    'concepto' => ucwords(str_replace('_', ' ', $concepto)),
                    'entradas' => round($vals['entradas'], 2),
                    'salidas' => round($vals['salidas'], 2),
                    'flujo_neto' => round($vals['entradas'] - $vals['salidas'], 2),
                ];
            }
        }

        $flujoNeto = round($netos['OPERACION'] + $netos['INVERSION'] + $netos['FINANCIAMIENTO'], 2);
        $saldoFinal = round($saldoInicial + $flujoNeto, 2);

        return [
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'saldo_inicial' => $saldoInicial,
            'items' => $items,
            'estadisticas' => [
                'saldo_inicial' => $saldoInicial,
                'operacion_neto' => $netos['OPERACION'],
                'inversion_neto' => $netos['INVERSION'],
                'financiamiento_neto' => $netos['FINANCIAMIENTO'],
                'flujo_neto' => $flujoNeto,
                'saldo_final' => $saldoFinal,
            ],
        ];
    }
}
