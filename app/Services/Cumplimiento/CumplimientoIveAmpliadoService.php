<?php

namespace App\Services\Cumplimiento;

use App\Models\Cliente;
use App\Models\Cumplimiento\CumplimientoEstadoPatrimonial;
use App\Models\Cumplimiento\CumplimientoRts;
use App\Models\Cumplimiento\CumplimientoRtsEvidencia;
use App\Services\AuditoriaService;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class CumplimientoIveAmpliadoService
{
    private const RTS_TRANSICIONES = [
        'EN_ANALISIS' => ['REPORTADO_IVE', 'DESCARTADO'],
        'REPORTADO_IVE' => ['EN_ANALISIS'],
        'DESCARTADO' => ['EN_ANALISIS'],
    ];

    public function __construct(private readonly NotificacionService $notificacionService)
    {
    }

    // ==================== 7.1 EMPLEADOS / DIRECTIVOS Y ESTADO PATRIMONIAL ====================

    public function listarEmpleadosDirectivos(array $filtros = []): array
    {
        $anio = (int) ($filtros['anio'] ?? now()->year);
        $sucursalId = !empty($filtros['sucursal_id']) ? (int) $filtros['sucursal_id'] : null;
        $soloDirectivos = !empty($filtros['solo_directivos']);
        $soloPep = !empty($filtros['solo_pep']);
        $buscar = !empty($filtros['buscar']) ? trim(mb_strtolower((string) $filtros['buscar'])) : null;

        if (!Schema::hasTable('nom_empleados')) {
            return ['anio' => $anio, 'data' => [], 'totales' => ['total' => 0, 'directivos' => 0, 'pep' => 0, 'con_declaracion' => 0]];
        }

        $q = DB::table('nom_empleados')
            ->leftJoin('sucursales', 'sucursales.id', '=', 'nom_empleados.sucursal_id')
            ->leftJoin('nom_departamentos', 'nom_departamentos.id', '=', 'nom_empleados.departamento_id')
            ->where('nom_empleados.activo', true)
            ->select([
                'nom_empleados.id',
                'nom_empleados.codigo_empleado',
                'nom_empleados.nombres',
                'nom_empleados.apellidos',
                'nom_empleados.dpi',
                'nom_empleados.nit',
                'nom_empleados.numero_igss',
                'nom_empleados.puesto',
                'nom_empleados.sucursal_id',
                'nom_empleados.salario_base',
                'nom_empleados.fecha_ingreso',
                'nom_empleados.es_pep',
                'nom_empleados.es_directivo',
                'sucursales.nombre as sucursal_nombre',
                'nom_departamentos.nombre as departamento_nombre',
            ]);

        if ($sucursalId) {
            $q->where('nom_empleados.sucursal_id', $sucursalId);
        }
        if ($soloDirectivos) {
            $q->where('nom_empleados.es_directivo', true);
        }
        if ($soloPep) {
            $q->where('nom_empleados.es_pep', true);
        }

        $empleados = $q->orderBy('nom_empleados.apellidos')->orderBy('nom_empleados.nombres')->get();

        $declaraciones = CumplimientoEstadoPatrimonial::where('anio', $anio)
            ->orderByDesc('id')
            ->get()
            ->groupBy('empleado_id');

        $filas = [];
        foreach ($empleados as $e) {
            $nombre = trim($e->nombres . ' ' . $e->apellidos);
            if ($buscar && !str_contains(mb_strtolower($nombre), $buscar) && !str_contains(mb_strtolower((string) $e->dpi), $buscar) && !str_contains(mb_strtolower((string) $e->puesto), $buscar)) {
                continue;
            }

            $decl = $declaraciones->get($e->id)?->first();
            $filas[] = [
                'id' => $e->id,
                'codigo_empleado' => (string) $e->codigo_empleado,
                'nombre_completo' => $nombre,
                'dpi' => (string) ($e->dpi ?? ''),
                'nit' => (string) ($e->nit ?? ''),
                'numero_igss' => (string) ($e->numero_igss ?? ''),
                'puesto' => (string) $e->puesto,
                'departamento' => (string) ($e->departamento_nombre ?? '—'),
                'sucursal' => (string) ($e->sucursal_nombre ?? '—'),
                'salario_base' => round((float) $e->salario_base, 2),
                'fecha_ingreso' => $e->fecha_ingreso ? (string) $e->fecha_ingreso : '',
                'es_directivo' => (bool) $e->es_directivo,
                'es_pep' => (bool) $e->es_pep,
                'tiene_declaracion' => (bool) $decl,
                'declaracion_id' => $decl?->id,
                'patrimonio_neto' => $decl ? round((float) $decl->patrimonio_neto, 2) : null,
                'ingresos_anuales' => $decl ? round((float) $decl->ingresos_anuales, 2) : null,
            ];
        }

        return [
            'anio' => $anio,
            'totales' => [
                'total' => count($filas),
                'directivos' => count(array_filter($filas, fn ($f) => $f['es_directivo'])),
                'pep' => count(array_filter($filas, fn ($f) => $f['es_pep'])),
                'con_declaracion' => count(array_filter($filas, fn ($f) => $f['tiene_declaracion'])),
            ],
            'data' => $filas,
        ];
    }

    public function listarEstadosPatrimoniales(array $filtros = [])
    {
        return CumplimientoEstadoPatrimonial::with(['sucursal:id,nombre', 'usuario:id,name'])
            ->when(!empty($filtros['anio']), fn ($q) => $q->where('anio', (int) $filtros['anio']))
            ->when(!empty($filtros['empleado_id']), fn ($q) => $q->where('empleado_id', (int) $filtros['empleado_id']))
            ->when(!empty($filtros['sucursal_id']), fn ($q) => $q->where('sucursal_id', (int) $filtros['sucursal_id']))
            ->orderByDesc('anio')
            ->orderByDesc('id')
            ->get();
    }

    public function obtenerEstadoPatrimonial(int $id): CumplimientoEstadoPatrimonial
    {
        return CumplimientoEstadoPatrimonial::with(['sucursal:id,nombre', 'usuario:id,name', 'empleado'])->findOrFail($id);
    }

    public function guardarEstadoPatrimonial(array $data, ?int $userId = null): CumplimientoEstadoPatrimonial
    {
        $activos = round((float) $data['activos_totales'], 2);
        $pasivos = round((float) $data['pasivos_totales'], 2);
        $patrimonioNeto = round($activos - $pasivos, 2);

        $registro = CumplimientoEstadoPatrimonial::create([
            'empleado_id' => !empty($data['empleado_id']) ? (int) $data['empleado_id'] : null,
            'user_id' => $userId ?? Auth::id(),
            'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
            'nombre_completo' => trim((string) $data['nombre_completo']),
            'dpi' => isset($data['dpi']) ? trim((string) $data['dpi']) : null,
            'puesto' => isset($data['puesto']) ? trim((string) $data['puesto']) : null,
            'es_directivo' => (bool) ($data['es_directivo'] ?? false),
            'es_pep' => (bool) ($data['es_pep'] ?? false),
            'anio' => (int) $data['anio'],
            'fecha_declaracion' => $data['fecha_declaracion'] ?? now()->toDateString(),
            'activos_totales' => $activos,
            'pasivos_totales' => $pasivos,
            'patrimonio_neto' => $patrimonioNeto,
            'ingresos_anuales' => round((float) ($data['ingresos_anuales'] ?? 0), 2),
            'detalle_activos_json' => $data['detalle_activos_json'] ?? null,
            'detalle_pasivos_json' => $data['detalle_pasivos_json'] ?? null,
            'observaciones' => $data['observaciones'] ?? null,
        ]);

        AuditoriaService::log(
            modulo: 'cumplimiento',
            accion: 'estado_patrimonial',
            tabla: 'cumplimiento_estados_patrimoniales',
            registroId: (string) $registro->id,
            datosNuevos: [
                'nombre_completo' => $registro->nombre_completo,
                'anio' => $registro->anio,
                'patrimonio_neto' => $patrimonioNeto,
            ],
            descripcion: "Declaración patrimonial {$registro->anio} registrada para {$registro->nombre_completo}"
        );

        return $registro->load(['sucursal:id,nombre', 'usuario:id,name']);
    }

    // ==================== 7.2 PEP, CPE Y VINCULADOS PEP ====================

    public function listarPepCpe(array $filtros = []): array
    {
        $tipo = strtoupper(trim((string) ($filtros['tipo'] ?? 'TODOS')));
        $buscar = !empty($filtros['buscar']) ? trim(mb_strtolower((string) $filtros['buscar'])) : null;

        $tieneTablaPep = Schema::hasTable('cli_pep');
        $tieneTablaComp = Schema::hasTable('cli_complementos_pep');

        $relaciones = [];
        if ($tieneTablaPep) {
            $relaciones[] = 'pep';
        }
        if ($tieneTablaComp) {
            $relaciones[] = 'complementosPep';
        }

        $q = Cliente::query()->with($relaciones);
        if (Schema::hasColumn('clientes', 'eliminado')) {
            $q->where('eliminado', false);
        }

        $q->where(function ($sub) use ($tipo, $tieneTablaPep, $tieneTablaComp) {
            if ($tipo === 'PEP') {
                $sub->where('es_pep', true);
                if ($tieneTablaPep) {
                    $sub->orWhereHas('pep');
                }
            } elseif ($tipo === 'CPE') {
                $sub->where('es_cpe', true);
            } elseif ($tipo === 'VINCULADO_PEP') {
                if ($tieneTablaComp) {
                    $sub->whereHas('complementosPep');
                } else {
                    $sub->whereRaw('1 = 0');
                }
            } else {
                $sub->where('es_pep', true)->orWhere('es_cpe', true);
                if ($tieneTablaPep) {
                    $sub->orWhereHas('pep');
                }
                if ($tieneTablaComp) {
                    $sub->orWhereHas('complementosPep');
                }
            }
        });

        $clientes = $q->orderBy('apellidos')->orderBy('nombres')->get();

        $creditosResumen = [];
        if ($clientes->isNotEmpty() && Schema::hasTable('creditos_prendarios')) {
            $ids = $clientes->pluck('id')->all();
            $rows = DB::table('creditos_prendarios')
                ->whereIn('cliente_id', $ids)
                ->whereNotIn('estado', ['anulado', 'rechazado'])
                ->selectRaw('cliente_id, COUNT(*) as total_creditos, COALESCE(SUM(CASE WHEN monto_desembolsado > 0 THEN monto_desembolsado ELSE monto_aprobado END), 0) as monto_acumulado')
                ->groupBy('cliente_id')
                ->get();
            foreach ($rows as $r) {
                $creditosResumen[$r->cliente_id] = [
                    'total_creditos' => (int) $r->total_creditos,
                    'monto_acumulado' => round((float) $r->monto_acumulado, 2),
                ];
            }
        }

        $filas = [];
        foreach ($clientes as $c) {
            $nombre = trim($c->nombres . ' ' . $c->apellidos);
            $pepReg = $tieneTablaPep && $c->relationLoaded('pep') ? $c->pep : null;
            $complementos = $tieneTablaComp && $c->relationLoaded('complementosPep') ? $c->complementosPep : collect();

            $esPep = (bool) $c->es_pep || $pepReg !== null;
            $esCpe = (bool) $c->es_cpe;
            $tieneParentesco = $complementos->contains(fn ($comp) => strtolower((string) $comp->tipo) === 'parentesco');
            $tieneAsociado = $complementos->contains(fn ($comp) => strtolower((string) $comp->tipo) === 'asociado');

            $entidadPep = (string) ($pepReg?->entidad ?? '');
            $puestoPep = (string) ($pepReg?->puesto ?? '');
            $paisEntidadPep = (string) ($pepReg?->paisEntidad ?? '');
            $origenRiqueza = (string) ($pepReg?->origen ?? '');

            $partesVinculo = [];
            foreach ($complementos as $comp) {
                $nombreComp = trim(implode(' ', array_filter([
                    $comp->primerNombre ?? '',
                    $comp->segundoNombre ?? '',
                    $comp->primerApellido ?? '',
                    $comp->segundoApellido ?? '',
                ])));
                if (strtolower((string) $comp->tipo) === 'parentesco') {
                    $par = trim((string) ($comp->parentesco ?? ''));
                    $partesVinculo[] = 'Parentesco' . ($par !== '' ? " ({$par})" : '') . ": {$nombreComp}";
                } elseif (strtolower((string) $comp->tipo) === 'asociado') {
                    $mot = strtolower((string) ($comp->motivoAsociacion ?? '')) === 'otros'
                        ? trim((string) ($comp->detalleOtro ?? 'otros'))
                        : trim((string) ($comp->motivoAsociacion ?? ''));
                    $partesVinculo[] = 'Asociado' . ($mot !== '' ? " ({$mot})" : '') . ": {$nombreComp}";
                }
            }
            $vinculosPep = implode(' · ', $partesVinculo);

            $cargoResumen = trim((string) ($c->cargo_pep_cpe ?? ''));
            if ($cargoResumen === '') {
                $cargoResumen = trim(implode(' - ', array_filter([$puestoPep, $entidadPep])));
            }

            if ($buscar) {
                $hay = str_contains(mb_strtolower($nombre), $buscar)
                    || str_contains(mb_strtolower((string) $c->dpi), $buscar)
                    || str_contains(mb_strtolower((string) $c->nit), $buscar)
                    || str_contains(mb_strtolower($cargoResumen), $buscar)
                    || str_contains(mb_strtolower($entidadPep), $buscar)
                    || str_contains(mb_strtolower($puestoPep), $buscar)
                    || str_contains(mb_strtolower($origenRiqueza), $buscar)
                    || str_contains(mb_strtolower($vinculosPep), $buscar);
                if (!$hay) {
                    continue;
                }
            }

            $etiquetas = [];
            if ($esPep) {
                $etiquetas[] = 'PEP';
            }
            if ($esCpe) {
                $etiquetas[] = 'CPE';
            }
            if ($tieneParentesco) {
                $etiquetas[] = 'Parentesco PEP';
            }
            if ($tieneAsociado) {
                $etiquetas[] = 'Asociado PEP';
            }

            $res = $creditosResumen[$c->id] ?? ['total_creditos' => 0, 'monto_acumulado' => 0.0];

            $filas[] = [
                'id' => $c->id,
                'nombre_completo' => $nombre,
                'dpi' => (string) ($c->dpi ?? ''),
                'nit' => (string) ($c->nit ?? ''),
                'telefono' => (string) ($c->telefono ?? ''),
                'es_pep' => $esPep,
                'es_cpe' => $esCpe,
                'tiene_parentesco_pep' => $tieneParentesco,
                'tiene_asociado_pep' => $tieneAsociado,
                'clasificacion' => implode(' / ', $etiquetas),
                'cargo_pep_cpe' => $cargoResumen,
                'entidad_pep' => $entidadPep,
                'puesto_pep' => $puestoPep,
                'pais_entidad_pep' => $paisEntidadPep,
                'origen_riqueza' => $origenRiqueza,
                'vinculos_pep' => $vinculosPep,
                'sucursal' => (string) ($c->sucursal ?? '—'),
                'total_creditos' => $res['total_creditos'],
                'monto_acumulado' => $res['monto_acumulado'],
            ];
        }

        return [
            'totales' => [
                'total' => count($filas),
                'pep' => count(array_filter($filas, fn ($f) => $f['es_pep'])),
                'cpe' => count(array_filter($filas, fn ($f) => $f['es_cpe'])),
                'vinculados_pep' => count(array_filter($filas, fn ($f) => $f['tiene_parentesco_pep'] || $f['tiene_asociado_pep'])),
                'monto_total' => round(array_sum(array_column($filas, 'monto_acumulado')), 2),
            ],
            'data' => $filas,
        ];
    }

    // ==================== 7.3 EXPEDIENTE RTS ====================

    public function listarRts(array $filtros = [])
    {
        return CumplimientoRts::with([
            'cliente:id,nombres,apellidos,dpi,nit',
            'sucursal:id,nombre',
            'oficial:id,name',
            'resueltoPor:id,name',
        ])
            ->withCount('evidencias')
            ->when(!empty($filtros['estado']) && $filtros['estado'] !== 'TODOS', fn ($q) => $q->where('estado', strtoupper($filtros['estado'])))
            ->when(!empty($filtros['sucursal_id']), fn ($q) => $q->where('sucursal_id', (int) $filtros['sucursal_id']))
            ->orderByDesc('fecha_deteccion')
            ->orderByDesc('id')
            ->get();
    }

    public function detalleRts(int $id): CumplimientoRts
    {
        return CumplimientoRts::with([
            'cliente:id,nombres,apellidos,dpi,nit,telefono,direccion,es_pep,es_cpe,cargo_pep_cpe',
            'sucursal:id,nombre',
            'oficial:id,name',
            'resueltoPor:id,name',
            'evidencias.subidoPor:id,name',
        ])->findOrFail($id);
    }

    public function crearRts(array $data, ?int $userId = null): CumplimientoRts
    {
        $seq = CumplimientoRts::count() + 1;
        $num = 'RTS-' . now()->format('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        while (CumplimientoRts::where('numero_expediente', $num)->exists()) {
            $seq++;
            $num = 'RTS-' . now()->format('Y') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        }

        $rts = CumplimientoRts::create([
            'numero_expediente' => $num,
            'cliente_id' => !empty($data['cliente_id']) ? (int) $data['cliente_id'] : null,
            'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
            'fecha_deteccion' => $data['fecha_deteccion'],
            'monto_sospechoso' => round((float) $data['monto_sospechoso'], 2),
            'modalidad' => $data['modalidad'] ?? null,
            'forma_pago' => $data['forma_pago'] ?? null,
            'descripcion_hechos' => trim((string) $data['descripcion_hechos']),
            'analisis_oficial' => $data['analisis_oficial'] ?? null,
            'estado' => 'EN_ANALISIS',
            'oficial_id' => $userId ?? Auth::id(),
        ]);

        AuditoriaService::log(
            modulo: 'cumplimiento',
            accion: 'crear_rts',
            tabla: 'cumplimiento_rts',
            registroId: (string) $rts->id,
            datosNuevos: $rts->toArray(),
            descripcion: "Expediente RTS {$rts->numero_expediente} abierto"
        );

        try {
            $this->notificacionService->notificar([
                'sucursal_id' => $rts->sucursal_id,
                'rol_destino' => 'administrador',
                'tipo' => 'PLA_ALERTA',
                'titulo' => "Nueva alerta PLA/IVE ({$rts->numero_expediente})",
                'mensaje' => 'Expediente RTS registrado por Q' . number_format((float) $rts->monto_sospechoso, 2) . '.',
                'modulo' => 'cumplimiento',
                'referencia_id' => $rts->id,
                'prioridad' => 'alta',
            ]);
        } catch (\Throwable) {
        }

        return $this->detalleRts($rts->id);
    }

    public function adjuntarEvidencia(
        int $rtsId,
        UploadedFile $archivo,
        ?string $descripcion = null,
        ?int $userId = null
    ): CumplimientoRtsEvidencia {
        $rts = CumplimientoRts::findOrFail($rtsId);
        $ruta = $archivo->store("cumplimiento/rts/{$rts->id}", 'local');

        $evidencia = CumplimientoRtsEvidencia::create([
            'rts_id' => $rts->id,
            'nombre_archivo' => mb_substr($archivo->getClientOriginalName(), 0, 200),
            'ruta' => $ruta,
            'mime' => $archivo->getClientMimeType(),
            'tamano_bytes' => $archivo->getSize(),
            'descripcion' => $descripcion ? mb_substr(trim($descripcion), 0, 255) : null,
            'subido_por' => $userId ?? Auth::id(),
        ]);

        AuditoriaService::log(
            modulo: 'cumplimiento',
            accion: 'adjuntar_evidencia_rts',
            tabla: 'cumplimiento_rts_evidencias',
            registroId: (string) $evidencia->id,
            datosNuevos: ['rts_id' => $rts->id, 'nombre_archivo' => $evidencia->nombre_archivo],
            descripcion: "Evidencia adjunta en {$rts->numero_expediente}: {$evidencia->nombre_archivo}"
        );

        return $evidencia->load('subidoPor:id,name');
    }

    public function cambiarEstadoRts(
        int $rtsId,
        string $nuevoEstado,
        ?string $analisisOficial = null,
        ?string $observacionCierre = null,
        ?string $numeroReporteIve = null,
        ?int $userId = null
    ): CumplimientoRts {
        $rts = CumplimientoRts::findOrFail($rtsId);
        $nuevo = strtoupper(trim($nuevoEstado));
        $actual = $rts->estado;

        if ($nuevo !== $actual) {
            $permitidos = self::RTS_TRANSICIONES[$actual] ?? [];
            if (!in_array($nuevo, $permitidos, true)) {
                throw new InvalidArgumentException("Transición inválida de {$actual} a {$nuevo}.");
            }
        }

        $anteriores = $rts->toArray();
        $rts->estado = $nuevo;
        if ($analisisOficial !== null) {
            $rts->analisis_oficial = trim($analisisOficial);
        }
        if ($observacionCierre !== null) {
            $rts->observacion_cierre = trim($observacionCierre);
        }
        if ($numeroReporteIve !== null && trim($numeroReporteIve) !== '') {
            $rts->numero_reporte_ive = trim($numeroReporteIve);
        }
        if (in_array($nuevo, ['REPORTADO_IVE', 'DESCARTADO'], true)) {
            $rts->resuelto_por = $userId ?? Auth::id();
            $rts->resuelto_en = now();
        } else {
            $rts->resuelto_por = null;
            $rts->resuelto_en = null;
        }
        $rts->save();

        AuditoriaService::log(
            modulo: 'cumplimiento',
            accion: 'cambiar_estado_rts',
            tabla: 'cumplimiento_rts',
            registroId: (string) $rts->id,
            datosAnteriores: ['estado' => $actual],
            datosNuevos: ['estado' => $nuevo, 'numero_reporte_ive' => $rts->numero_reporte_ive],
            descripcion: "Expediente {$rts->numero_expediente}: {$actual} -> {$nuevo}"
        );

        return $this->detalleRts($rts->id);
    }

    // ==================== 7.4 MONITOREO TRANSACCIONAL REFINADO ====================

    public function monitoreoTransaccionalRefinado(array $filtros = []): array
    {
        $fechaInicio = !empty($filtros['fecha_inicio']) ? Carbon::parse($filtros['fecha_inicio'])->toDateString() : now()->startOfMonth()->toDateString();
        $fechaFin = !empty($filtros['fecha_fin']) ? Carbon::parse($filtros['fecha_fin'])->toDateString() : now()->toDateString();
        $sucursalId = !empty($filtros['sucursal_id']) ? (int) $filtros['sucursal_id'] : null;
        $modalidadFiltro = !empty($filtros['modalidad']) && strtoupper($filtros['modalidad']) !== 'TODAS' ? trim((string) $filtros['modalidad']) : null;
        $formaPagoFiltro = !empty($filtros['forma_pago']) && strtoupper($filtros['forma_pago']) !== 'TODAS' ? trim((string) $filtros['forma_pago']) : null;
        $tipoClienteFiltro = !empty($filtros['tipo_cliente']) && strtoupper($filtros['tipo_cliente']) !== 'TODOS' ? trim((string) $filtros['tipo_cliente']) : null;
        $montoMinimo = isset($filtros['monto_minimo']) && $filtros['monto_minimo'] !== '' ? (float) $filtros['monto_minimo'] : 0.0;
        $buscar = !empty($filtros['buscar']) ? trim(mb_strtolower((string) $filtros['buscar'])) : null;

        // Mapa rápido de empleados por DPI para clasificar Cliente como Empleado / Directivo
        $empleadosPorDpi = [];
        if (Schema::hasTable('nom_empleados')) {
            foreach (DB::table('nom_empleados')->whereNotNull('dpi')->get(['dpi', 'es_directivo']) as $emp) {
                $dpiNorm = preg_replace('/\D+/', '', (string) $emp->dpi);
                if ($dpiNorm !== '') {
                    $empleadosPorDpi[$dpiNorm] = ['es_directivo' => (bool) $emp->es_directivo];
                }
            }
        }

        // Conjuntos de clientes con ficha detallada PEP o vínculos PEP activos
        $clientesPepDetalle = [];
        if (Schema::hasTable('cli_pep')) {
            $pepIds = DB::table('cli_pep')->whereNull('deleted_at')->pluck('id_cliente')->all();
            $clientesPepDetalle = array_fill_keys(array_map('intval', $pepIds), true);
        }
        $clientesVinculadosPep = [];
        if (Schema::hasTable('cli_complementos_pep')) {
            $vincIds = DB::table('cli_complementos_pep')->whereNull('deleted_at')->pluck('id_cliente')->all();
            $clientesVinculadosPep = array_fill_keys(array_map('intval', $vincIds), true);
        }

        $items = [];

        // 1. Movimientos de créditos prendarios
        if (Schema::hasTable('credito_movimientos')) {
            $qm = DB::table('credito_movimientos as m')
                ->leftJoin('creditos_prendarios as c', 'c.id', '=', 'm.credito_prendario_id')
                ->leftJoin('clientes as cli', 'cli.id', '=', 'c.cliente_id')
                ->leftJoin('sucursales as s', 's.id', '=', 'm.sucursal_id')
                ->leftJoin('users as u', 'u.id', '=', 'm.usuario_id')
                ->where('m.estado', 'activo')
                ->whereNotIn('m.tipo_movimiento', ['reversion', 'cargo_mora', 'cargo_administracion'])
                ->whereBetween('m.fecha_movimiento', [$fechaInicio, $fechaFin . ' 23:59:59'])
                ->select([
                    'm.id',
                    'm.fecha_movimiento',
                    'm.numero_movimiento',
                    'm.tipo_movimiento',
                    'm.forma_pago',
                    'm.monto_total',
                    'c.numero_credito',
                    'c.cliente_id',
                    'cli.nombres',
                    'cli.apellidos',
                    'cli.dpi',
                    'cli.es_pep',
                    'cli.es_cpe',
                    's.nombre as sucursal_nombre',
                    'u.name as usuario_nombre',
                ]);
            if (Schema::hasColumn('credito_movimientos', 'deleted_at')) {
                $qm->whereNull('m.deleted_at');
            }
            if ($sucursalId) {
                $qm->where('m.sucursal_id', $sucursalId);
            }

            foreach ($qm->orderByDesc('m.fecha_movimiento')->get() as $m) {
                $modalidad = $this->normalizarModalidad((string) $m->tipo_movimiento);
                $formaPago = $this->normalizarFormaPago((string) ($m->forma_pago ?? 'efectivo'));
                $clienteIdInt = (int) ($m->cliente_id ?? 0);
                $esPepOp = (bool) $m->es_pep || ($clienteIdInt > 0 && isset($clientesPepDetalle[$clienteIdInt]));
                $esVincOp = $clienteIdInt > 0 && isset($clientesVinculadosPep[$clienteIdInt]);
                $tipoCliente = $this->clasificarTipoCliente($esPepOp, (bool) $m->es_cpe, $esVincOp, (string) ($m->dpi ?? ''), $empleadosPorDpi);
                $clienteNombre = trim(($m->nombres ?? '') . ' ' . ($m->apellidos ?? '')) ?: '—';

                $items[] = [
                    'origen' => 'credito_movimiento',
                    'referencia' => (string) ($m->numero_credito ?: $m->numero_movimiento),
                    'fecha' => Carbon::parse($m->fecha_movimiento)->format('Y-m-d'),
                    'modalidad' => $modalidad,
                    'forma_pago' => $formaPago,
                    'tipo_cliente' => $tipoCliente,
                    'cliente' => $clienteNombre,
                    'dpi' => (string) ($m->dpi ?? ''),
                    'monto' => round((float) $m->monto_total, 2),
                    'sucursal' => (string) ($m->sucursal_nombre ?? '—'),
                    'usuario' => (string) ($m->usuario_nombre ?? 'Sistema'),
                ];
            }
        }

        // 2. Ventas
        if (Schema::hasTable('ventas')) {
            $colTotal = Schema::hasColumn('ventas', 'total_final') ? 'v.total_final' : 'v.precio_final';
            $colFecha = Schema::hasColumn('ventas', 'fecha_venta') ? 'v.fecha_venta' : 'v.created_at';
            $colMetodo = Schema::hasColumn('ventas', 'metodo_pago') ? 'v.metodo_pago' : DB::raw("'efectivo'");
            $colVendedor = Schema::hasColumn('ventas', 'vendedor_id') ? 'v.vendedor_id' : (Schema::hasColumn('ventas', 'usuario_id') ? 'v.usuario_id' : null);

            $qv = DB::table('ventas as v')
                ->leftJoin('clientes as cli', 'cli.id', '=', 'v.cliente_id')
                ->leftJoin('sucursales as s', 's.id', '=', 'v.sucursal_id')
                ->whereNotIn('v.estado', ['cancelada', 'anulada'])
                ->whereBetween($colFecha, [$fechaInicio, $fechaFin . ' 23:59:59']);

            if ($colVendedor) {
                $qv->leftJoin('users as u', 'u.id', '=', $colVendedor);
            }
            if (Schema::hasColumn('ventas', 'deleted_at')) {
                $qv->whereNull('v.deleted_at');
            }
            if ($sucursalId && Schema::hasColumn('ventas', 'sucursal_id')) {
                $qv->where('v.sucursal_id', $sucursalId);
            }

            $qv->select([
                'v.id',
                DB::raw("{$colFecha} as fecha_op"),
                'v.codigo_venta',
                'v.cliente_id',
                DB::raw("{$colTotal} as monto_op"),
                DB::raw("{$colMetodo} as metodo_op"),
                'v.cliente_nombre',
                'cli.nombres',
                'cli.apellidos',
                'cli.dpi',
                'cli.es_pep',
                'cli.es_cpe',
                's.nombre as sucursal_nombre',
                DB::raw($colVendedor ? 'u.name as usuario_nombre' : "'Sistema' as usuario_nombre"),
            ]);

            foreach ($qv->orderByDesc('fecha_op')->get() as $v) {
                $formaPago = $this->normalizarFormaPago((string) ($v->metodo_op ?? 'efectivo'));
                $clienteIdInt = (int) ($v->cliente_id ?? 0);
                $esPepOp = (bool) $v->es_pep || ($clienteIdInt > 0 && isset($clientesPepDetalle[$clienteIdInt]));
                $esVincOp = $clienteIdInt > 0 && isset($clientesVinculadosPep[$clienteIdInt]);
                $tipoCliente = $this->clasificarTipoCliente($esPepOp, (bool) $v->es_cpe, $esVincOp, (string) ($v->dpi ?? ''), $empleadosPorDpi);
                $clienteNombre = trim(($v->nombres ?? '') . ' ' . ($v->apellidos ?? '')) ?: (string) ($v->cliente_nombre ?? 'Consumidor Final');

                $items[] = [
                    'origen' => 'venta',
                    'referencia' => (string) ($v->codigo_venta ?: ('VNT-' . $v->id)),
                    'fecha' => Carbon::parse($v->fecha_op)->format('Y-m-d'),
                    'modalidad' => 'Venta',
                    'forma_pago' => $formaPago,
                    'tipo_cliente' => $tipoCliente,
                    'cliente' => $clienteNombre,
                    'dpi' => (string) ($v->dpi ?? ''),
                    'monto' => round((float) $v->monto_op, 2),
                    'sucursal' => (string) ($v->sucursal_nombre ?? '—'),
                    'usuario' => (string) ($v->usuario_nombre ?? 'Sistema'),
                ];
            }
        }

        // Aplicar filtros consistentes
        $filtrados = array_values(array_filter($items, function ($it) use (
            $modalidadFiltro,
            $formaPagoFiltro,
            $tipoClienteFiltro,
            $montoMinimo,
            $buscar
        ) {
            if ($modalidadFiltro && strcasecmp($it['modalidad'], $modalidadFiltro) !== 0) {
                return false;
            }
            if ($formaPagoFiltro && strcasecmp($it['forma_pago'], $formaPagoFiltro) !== 0) {
                return false;
            }
            if ($tipoClienteFiltro && strcasecmp($it['tipo_cliente'], $tipoClienteFiltro) !== 0) {
                return false;
            }
            if ($montoMinimo > 0 && $it['monto'] < $montoMinimo) {
                return false;
            }
            if ($buscar) {
                $hay = str_contains(mb_strtolower($it['cliente']), $buscar)
                    || str_contains(mb_strtolower($it['dpi']), $buscar)
                    || str_contains(mb_strtolower($it['referencia']), $buscar);
                if (!$hay) {
                    return false;
                }
            }
            return true;
        }));

        usort($filtrados, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));

        $resumenModalidad = [];
        $resumenFormaPago = [];
        $resumenTipoCliente = [];
        $montoTotal = 0.0;

        foreach ($filtrados as $it) {
            $montoTotal += $it['monto'];
            $resumenModalidad[$it['modalidad']] = ($resumenModalidad[$it['modalidad']] ?? 0) + $it['monto'];
            $resumenFormaPago[$it['forma_pago']] = ($resumenFormaPago[$it['forma_pago']] ?? 0) + $it['monto'];
            $resumenTipoCliente[$it['tipo_cliente']] = ($resumenTipoCliente[$it['tipo_cliente']] ?? 0) + $it['monto'];
        }

        return [
            'periodo' => ['fecha_inicio' => $fechaInicio, 'fecha_fin' => $fechaFin],
            'totales' => [
                'operaciones' => count($filtrados),
                'monto_total' => round($montoTotal, 2),
            ],
            'resumen_modalidad' => array_map(fn ($v) => round($v, 2), $resumenModalidad),
            'resumen_forma_pago' => array_map(fn ($v) => round($v, 2), $resumenFormaPago),
            'resumen_tipo_cliente' => array_map(fn ($v) => round($v, 2), $resumenTipoCliente),
            'data' => $filtrados,
        ];
    }

    private function normalizarModalidad(string $tipo): string
    {
        return match (strtolower(trim($tipo))) {
            'desembolso' => 'Desembolso',
            'renovacion', 'refrendo' => 'Refrendo',
            'pago_total', 'liquidacion' => 'Rescate',
            default => 'Abono',
        };
    }

    private function normalizarFormaPago(string $forma): string
    {
        $f = strtolower(trim($forma));
        return match (true) {
            str_contains($f, 'cheq') => 'Cheque',
            str_contains($f, 'transf') => 'Transferencia',
            str_contains($f, 'tarj') => 'Tarjeta',
            str_contains($f, 'boleta') || str_contains($f, 'deposit') || str_contains($f, 'banco') => 'Boleta/Banco',
            default => 'Efectivo',
        };
    }

    private function clasificarTipoCliente(bool $esPep, bool $esCpe, bool $esVinculadoPep, string $dpi, array $empleadosPorDpi): string
    {
        if ($esPep) {
            return 'PEP';
        }
        if ($esCpe) {
            return 'CPE';
        }
        if ($esVinculadoPep) {
            return 'Vinculado PEP';
        }
        $dpiNorm = preg_replace('/\D+/', '', $dpi);
        if ($dpiNorm !== '' && isset($empleadosPorDpi[$dpiNorm])) {
            return $empleadosPorDpi[$dpiNorm]['es_directivo'] ? 'Directivo' : 'Empleado';
        }
        return 'Cliente';
    }
}
