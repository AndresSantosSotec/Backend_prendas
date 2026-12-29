<?php

namespace App\Services\ActivosFijos;

use App\Models\ActivosFijos\AfActivo;
use App\Models\ActivosFijos\AfBandejaPendiente;
use App\Models\ActivosFijos\AfCategoria;
use App\Models\ActivosFijos\AfDepreciacion;
use App\Models\ActivosFijos\AfMovimiento;
use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Moneda;
use App\Models\Sucursal;
use App\Services\AuditoriaService;
use App\Services\Bancos\BancoOperacionService;
use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;

class ActivoFijoService
{
    public function __construct(
        private readonly DepreciacionService $depService,
        private readonly PeriodoContableService $periodoService,
        private readonly BancoOperacionService $bancoService
    ) {
    }

    // ==================== 1. CATEGORÍAS FISCALES GT ====================

    public function listarCategorias(bool $incluirInactivas = false)
    {
        $query = AfCategoria::with([
            'cuentaActivo:id,codigo_cuenta,nombre_cuenta',
            'cuentaGastoDep:id,codigo_cuenta,nombre_cuenta',
            'cuentaDepAcumulada:id,codigo_cuenta,nombre_cuenta',
        ])->when(!$incluirInactivas, fn ($q) => $q->where('activo', true));

        $cats = $query->orderBy('nombre')->get();

        if (!$incluirInactivas && $cats->isEmpty() && AfCategoria::count() === 0) {
            $defaults = [
                ['nombre' => 'Edificios e Instalaciones', 'prefijo' => 'AF-EDI', 'porcentaje_depreciacion_anual' => 5.00],
                ['nombre' => 'Mobiliario, Equipo y Vitrinas', 'prefijo' => 'AF-MOB', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Maquinaria, Bóvedas y Vehículos', 'prefijo' => 'AF-MAQ', 'porcentaje_depreciacion_anual' => 20.00],
                ['nombre' => 'Herramientas y Básculas', 'prefijo' => 'AF-HER', 'porcentaje_depreciacion_anual' => 25.00],
                ['nombre' => 'Equipo de Cómputo y CCTV', 'prefijo' => 'AF-COM', 'porcentaje_depreciacion_anual' => 33.33],
                ['nombre' => 'Terrenos (No Depreciable)', 'prefijo' => 'AF-TER', 'porcentaje_depreciacion_anual' => 0.00],
            ];
            foreach ($defaults as $d) {
                AfCategoria::create(array_merge($d, ['activo' => true]));
            }
            $cats = AfCategoria::with([
                'cuentaActivo:id,codigo_cuenta,nombre_cuenta',
                'cuentaGastoDep:id,codigo_cuenta,nombre_cuenta',
                'cuentaDepAcumulada:id,codigo_cuenta,nombre_cuenta',
            ])->orderBy('nombre')->get();
        }

        return $cats;
    }

    public function guardarCategoria(array $data): AfCategoria
    {
        $this->validarCuentasCategoria($data);

        $cat = AfCategoria::create([
            'nombre' => trim($data['nombre']),
            'prefijo' => strtoupper(trim($data['prefijo'])),
            'porcentaje_depreciacion_anual' => round((float) $data['porcentaje_depreciacion_anual'], 2),
            'cuenta_activo_id' => $data['cuenta_activo_id'] ?? null,
            'cuenta_gasto_dep_id' => $data['cuenta_gasto_dep_id'] ?? null,
            'cuenta_dep_acumulada_id' => $data['cuenta_dep_acumulada_id'] ?? null,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ]);

        AuditoriaService::log(
            modulo: 'activos_fijos',
            accion: 'crear_categoria',
            tabla: 'af_categorias',
            registroId: (string) $cat->id,
            datosNuevos: $cat->toArray(),
            descripcion: "Categoría AF creada: {$cat->nombre} ({$cat->porcentaje_depreciacion_anual}%)"
        );

        return $cat->fresh(['cuentaActivo', 'cuentaGastoDep', 'cuentaDepAcumulada']);
    }

    public function actualizarCategoria(int $id, array $data): AfCategoria
    {
        $cat = AfCategoria::findOrFail($id);
        $this->validarCuentasCategoria($data);
        $anteriores = $cat->toArray();

        $cat->fill([
            'nombre' => trim($data['nombre']),
            'prefijo' => strtoupper(trim($data['prefijo'])),
            'porcentaje_depreciacion_anual' => round((float) $data['porcentaje_depreciacion_anual'], 2),
            'cuenta_activo_id' => array_key_exists('cuenta_activo_id', $data) ? $data['cuenta_activo_id'] : $cat->cuenta_activo_id,
            'cuenta_gasto_dep_id' => array_key_exists('cuenta_gasto_dep_id', $data) ? $data['cuenta_gasto_dep_id'] : $cat->cuenta_gasto_dep_id,
            'cuenta_dep_acumulada_id' => array_key_exists('cuenta_dep_acumulada_id', $data) ? $data['cuenta_dep_acumulada_id'] : $cat->cuenta_dep_acumulada_id,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : $cat->activo,
        ]);
        $cat->save();

        AuditoriaService::log(
            modulo: 'activos_fijos',
            accion: 'actualizar_categoria',
            tabla: 'af_categorias',
            registroId: (string) $cat->id,
            datosAnteriores: $anteriores,
            datosNuevos: $cat->toArray(),
            descripcion: "Categoría AF actualizada: {$cat->nombre}"
        );

        return $cat->fresh(['cuentaActivo', 'cuentaGastoDep', 'cuentaDepAcumulada']);
    }

    private function validarCuentasCategoria(array $data): void
    {
        foreach (['cuenta_activo_id', 'cuenta_gasto_dep_id', 'cuenta_dep_acumulada_id'] as $campo) {
            if (!empty($data[$campo])) {
                $this->bancoService->validarCuentaDetalle((int) $data[$campo]);
            }
        }
    }

    // ==================== 2. BANDEJA DE BIENES DEPRECIABLES PENDIENTES ====================

    public function listarBandejaPendientes(?int $sucursalId = null)
    {
        return AfBandejaPendiente::with([
            'categoria:id,nombre,prefijo,porcentaje_depreciacion_anual',
            'proveedor:id,nit,razon_social',
            'sucursal:id,nombre',
        ])
            ->where('estado', 'PENDIENTE')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->orderByDesc('fecha_adquisicion')
            ->orderByDesc('id')
            ->get();
    }

    public function descartarPendiente(int $id, string $motivo, ?int $userId = null): AfBandejaPendiente
    {
        $userId = $userId ?? Auth::id();
        $item = AfBandejaPendiente::findOrFail($id);

        if ($item->estado !== 'PENDIENTE') {
            throw new InvalidArgumentException('Solo se pueden descartar elementos en estado PENDIENTE.');
        }

        $anteriores = $item->toArray();
        $item->update([
            'estado' => 'DESCARTADO',
            'motivo_descarte' => trim($motivo),
            'descartado_por' => $userId,
            'descartado_en' => now(),
        ]);

        AuditoriaService::log(
            modulo: 'activos_fijos',
            accion: 'descartar_bandeja',
            tabla: 'af_bandeja_pendientes',
            registroId: (string) $item->id,
            datosAnteriores: $anteriores,
            datosNuevos: $item->toArray(),
            descripcion: "Descartado de bandeja AF ({$item->origen_modulo}#{$item->origen_id}): {$motivo}"
        );

        return $item;
    }

    // ==================== 3. MAESTRO DE ACTIVOS FIJOS ====================

    public function crearActivo(array $data, ?UploadedFile $foto = null, ?int $sucursalId = null): AfActivo
    {
        $costo = round((float) $data['costo_adquisicion'], 2);
        $residual = round((float) ($data['valor_residual'] ?? 0), 2);
        if ($residual > $costo) {
            throw new InvalidArgumentException('El valor residual no puede ser mayor al costo de adquisición.');
        }

        $cat = AfCategoria::findOrFail((int) $data['af_categoria_id']);
        $codigo = $this->generarCodigoInventario($cat);
        $sucursalFinal = $data['sucursal_id'] ?? $sucursalId ?? Auth::user()?->sucursal_id;

        $fotoPath = null;
        if ($foto) {
            $fotoPath = $foto->store('activos_fijos', 'public');
        }

        return DB::transaction(function () use ($data, $codigo, $costo, $residual, $sucursalFinal, $fotoPath) {
            $activo = AfActivo::create([
                'codigo_inventario' => $codigo,
                'af_categoria_id' => (int) $data['af_categoria_id'],
                'sucursal_id' => $sucursalFinal,
                'proveedor_id' => $data['proveedor_id'] ?? null,
                'nombre' => trim((string) $data['nombre']),
                'descripcion' => $data['descripcion'] ?? null,
                'marca' => $data['marca'] ?? null,
                'modelo' => $data['modelo'] ?? null,
                'serie' => $data['serie'] ?? null,
                'ubicacion' => $data['ubicacion'] ?? null,
                'responsable_nombre' => $data['responsable_nombre'] ?? null,
                'responsable_user_id' => $data['responsable_user_id'] ?? null,
                'fecha_adquisicion' => $data['fecha_adquisicion'],
                'costo_adquisicion' => $costo,
                'valor_residual' => $residual,
                'depreciacion_acumulada' => 0.00,
                'valor_en_libros' => $costo,
                'estado' => 'ACTIVO',
                'foto_path' => $fotoPath,
            ]);

            if (!empty($data['bandeja_pendiente_id'])) {
                AfBandejaPendiente::where('id', (int) $data['bandeja_pendiente_id'])->update([
                    'estado' => 'CAPITALIZADO',
                    'activo_fijo_id' => $activo->id,
                    'updated_at' => now(),
                ]);
            }

            AuditoriaService::log(
                modulo: 'activos_fijos',
                accion: 'crear',
                tabla: 'af_activos',
                registroId: (string) $activo->id,
                datosNuevos: $activo->toArray(),
                descripcion: "Activo fijo dado de alta: {$activo->codigo_inventario} — {$activo->nombre}"
            );

            return $activo->fresh(['categoria', 'sucursal', 'proveedor']);
        });
    }

    public function actualizarActivo(int $id, array $data, ?UploadedFile $foto = null): AfActivo
    {
        $activo = AfActivo::findOrFail($id);
        $anteriores = $activo->toArray();

        foreach (['af_categoria_id', 'nombre', 'descripcion', 'marca', 'modelo', 'serie', 'ubicacion', 'responsable_nombre', 'responsable_user_id', 'sucursal_id', 'proveedor_id', 'valor_residual'] as $campo) {
            if (array_key_exists($campo, $data) && $data[$campo] !== null) {
                $activo->{$campo} = $data[$campo];
            }
        }

        if ($foto) {
            if ($activo->foto_path) {
                Storage::disk('public')->delete($activo->foto_path);
            }
            $activo->foto_path = $foto->store('activos_fijos', 'public');
        }

        $activo->save();

        AuditoriaService::log(
            modulo: 'activos_fijos',
            accion: 'actualizar',
            tabla: 'af_activos',
            registroId: (string) $activo->id,
            datosAnteriores: $anteriores,
            datosNuevos: $activo->toArray(),
            descripcion: "Activo fijo actualizado: {$activo->codigo_inventario}"
        );

        return $activo->fresh(['categoria', 'sucursal', 'proveedor']);
    }

    public function importarExcel(UploadedFile $file, ?int $sucursalId = null): array
    {
        $sheets = Excel::toArray([], $file);
        $rows = $sheets[0] ?? [];
        if (count($rows) < 2) {
            throw new InvalidArgumentException('El archivo no contiene filas de datos para importar.');
        }

        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0]);
        $creados = [];
        $errores = [];
        $categorias = AfCategoria::all();

        foreach (array_slice($rows, 1) as $idx => $row) {
            $filaNum = $idx + 2;
            $assoc = [];
            foreach ($headers as $colIdx => $colName) {
                if ($colName !== '') {
                    $assoc[$colName] = $row[$colIdx] ?? null;
                }
            }

            $nombre = trim((string) ($assoc['nombre'] ?? ''));
            if ($nombre === '') {
                continue;
            }

            try {
                $catVal = trim((string) ($assoc['categoria'] ?? $assoc['af_categoria_id'] ?? ''));
                $cat = $categorias->first(fn ($c) =>
                    (is_numeric($catVal) && (int) $c->id === (int) $catVal) ||
                    strcasecmp($c->prefijo, $catVal) === 0 ||
                    stripos($c->nombre, $catVal) !== false
                );

                if (!$cat) {
                    throw new InvalidArgumentException("Categoría no reconocida: '{$catVal}'");
                }

                $fechaRaw = $assoc['fecha_adquisicion'] ?? now()->toDateString();
                $fecha = is_numeric($fechaRaw)
                    ? Carbon::create(1899, 12, 30)->addDays((int) $fechaRaw)->toDateString()
                    : Carbon::parse((string) $fechaRaw)->toDateString();

                $costo = (float) ($assoc['costo_adquisicion'] ?? 0);
                if ($costo <= 0) {
                    throw new InvalidArgumentException('El costo de adquisición debe ser mayor a 0.');
                }

                $activo = $this->crearActivo([
                    'af_categoria_id' => $cat->id,
                    'nombre' => $nombre,
                    'descripcion' => $assoc['descripcion'] ?? null,
                    'marca' => $assoc['marca'] ?? null,
                    'modelo' => $assoc['modelo'] ?? null,
                    'serie' => isset($assoc['serie']) ? (string) $assoc['serie'] : null,
                    'ubicacion' => $assoc['ubicacion'] ?? null,
                    'responsable_nombre' => $assoc['responsable'] ?? $assoc['responsable_nombre'] ?? null,
                    'fecha_adquisicion' => $fecha,
                    'costo_adquisicion' => $costo,
                    'valor_residual' => (float) ($assoc['valor_residual'] ?? 0),
                ], null, $sucursalId);

                $creados[] = $activo;
            } catch (\Throwable $e) {
                $errores[] = "Fila {$filaNum}: {$e->getMessage()}";
            }
        }

        return [
            'creados' => count($creados),
            'errores' => $errores,
            'activos' => $creados,
        ];
    }

    // ==================== 4. SEIS MOVIMIENTOS DE CICLO DE VIDA ====================

    public function registrarMovimiento(int $activoId, array $data, ?int $userId = null): AfMovimiento
    {
        $userId = $userId ?? Auth::id();
        $activo = AfActivo::with('categoria')->findOrFail($activoId);

        if ($activo->estado === 'BAJA') {
            throw new InvalidArgumentException('No se pueden registrar movimientos sobre un activo dado de baja.');
        }

        $this->periodoService->asegurarPeriodoAbierto($data['fecha'], $activo->sucursal_id);

        return DB::transaction(function () use ($activo, $data, $userId) {
            $valorAnt = null;
            $diarioId = null;
            $sucDestinoId = $data['sucursal_destino_id'] ?? null;
            $monto = round((float) ($data['monto'] ?? 0), 2);
            $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
            $sucursalPoliza = (int) ($activo->sucursal_id ?: Sucursal::query()->value('id') ?: 1);

            switch ($data['tipo']) {
                case 'cambio_responsable':
                    $valorAnt = $activo->responsable_nombre;
                    $activo->responsable_nombre = $data['valor_nuevo'] ?? $activo->responsable_nombre;
                    break;
                case 'traslado_sucursal':
                    $valorAnt = (string) $activo->sucursal_id;
                    if (!$sucDestinoId && isset($data['valor_nuevo']) && is_numeric($data['valor_nuevo'])) {
                        $sucDestinoId = (int) $data['valor_nuevo'];
                    }
                    if ($sucDestinoId) {
                        $activo->sucursal_id = $sucDestinoId;
                    }
                    break;
                case 'mantenimiento':
                    $valorAnt = $activo->estado;
                    $activo->estado = 'MANTENIMIENTO';
                    break;
                case 'retorno_mantenimiento':
                    $valorAnt = $activo->estado;
                    $activo->estado = 'ACTIVO';
                    break;
                case 'mejora':
                    $valorAnt = (string) $activo->costo_adquisicion;
                    $activo->costo_adquisicion = round((float) $activo->costo_adquisicion + $monto, 2);
                    $activo->valor_en_libros = round((float) $activo->valor_en_libros + $monto, 2);

                    if ($monto > 0) {
                        $ctaActivo = $activo->categoria?->cuenta_activo_id
                            ?: $this->resolverCuentaDetalle(['%mobiliario%', '%equipo%', '%activo%']);
                        $ctaContra = $this->resolverCuentaDetalle(['%caja general%', '%caja%', '%proveedores%'], $ctaActivo);
                        $diario = $this->bancoService->crearPolizaBancaria(
                            tipoCodigo: 'PD',
                            tipoOrigen: 'ajuste',
                            fecha: $data['fecha'],
                            numeroDocumento: "MEJ-{$activo->codigo_inventario}",
                            glosa: "Mejora capitalizable activo {$activo->codigo_inventario}: " . ($data['observaciones'] ?? ''),
                            sucursalId: $sucursalPoliza,
                            monedaId: $monedaId,
                            lineas: [
                                ['cuenta_contable_id' => $ctaActivo, 'debe' => $monto, 'haber' => 0.00, 'detalle' => "Mejora {$activo->codigo_inventario}"],
                                ['cuenta_contable_id' => $ctaContra, 'debe' => 0.00, 'haber' => $monto, 'detalle' => "Desembolso mejora {$activo->codigo_inventario}"],
                            ],
                            userId: $userId
                        );
                        $diarioId = $diario->id;
                    }
                    break;
                case 'baja':
                    $valorAnt = $activo->estado;
                    $resBaja = $this->depService->calcularResultadoBaja(
                        (float) $activo->costo_adquisicion,
                        (float) $activo->depreciacion_acumulada,
                        $monto
                    );
                    $activo->estado = 'BAJA';
                    $activo->fecha_baja = $data['fecha'];
                    $activo->motivo_baja = $data['observaciones'] ?? 'Baja de activo';
                    $activo->valor_venta_baja = $monto;

                    $ctaActivo = $activo->categoria?->cuenta_activo_id
                        ?: $this->resolverCuentaDetalle(['%mobiliario%', '%equipo%', '%activo%']);
                    $ctaDepAcum = $activo->categoria?->cuenta_dep_acumulada_id
                        ?: $this->resolverCuentaDetalle(['%depreciaci%acum%', '%acumulada%'], $ctaActivo);
                    $ctaCaja = $this->resolverCuentaDetalle(['%caja general%', '%caja%'], $ctaActivo);
                    $ctaPerdida = $this->resolverCuentaDetalle(['%perdida%', '%pérdida%', '%gasto%'], $ctaActivo);
                    $ctaUtilidad = $this->resolverCuentaDetalle(['%utilidad%', '%otros ingresos%', '%ingreso%'], $ctaActivo);

                    $lineas = [
                        ['cuenta_contable_id' => $ctaActivo, 'debe' => 0.00, 'haber' => round((float) $activo->costo_adquisicion, 2), 'detalle' => "Baja activo {$activo->codigo_inventario}"],
                    ];
                    if ((float) $activo->depreciacion_acumulada > 0) {
                        $lineas[] = ['cuenta_contable_id' => $ctaDepAcum, 'debe' => round((float) $activo->depreciacion_acumulada, 2), 'haber' => 0.00, 'detalle' => "Cancelación dep. acum. {$activo->codigo_inventario}"];
                    }
                    if ($monto > 0) {
                        $lineas[] = ['cuenta_contable_id' => $ctaCaja, 'debe' => $monto, 'haber' => 0.00, 'detalle' => "Venta baja {$activo->codigo_inventario}"];
                    }
                    if ($resBaja['resultado'] < 0) {
                        $lineas[] = ['cuenta_contable_id' => $ctaPerdida, 'debe' => abs($resBaja['resultado']), 'haber' => 0.00, 'detalle' => "Pérdida en baja {$activo->codigo_inventario}"];
                    } elseif ($resBaja['resultado'] > 0) {
                        $lineas[] = ['cuenta_contable_id' => $ctaUtilidad, 'debe' => 0.00, 'haber' => $resBaja['resultado'], 'detalle' => "Utilidad en baja {$activo->codigo_inventario}"];
                    }

                    $diario = $this->bancoService->crearPolizaBancaria(
                        tipoCodigo: 'PD',
                        tipoOrigen: 'ajuste',
                        fecha: $data['fecha'],
                        numeroDocumento: "BAJA-{$activo->codigo_inventario}",
                        glosa: "Baja de activo {$activo->codigo_inventario} ({$resBaja['tipo_resultado']}): " . ($data['observaciones'] ?? ''),
                        sucursalId: $sucursalPoliza,
                        monedaId: $monedaId,
                        lineas: $lineas,
                        userId: $userId
                    );
                    $diarioId = $diario->id;
                    break;
            }

            $activo->save();

            $mov = AfMovimiento::create([
                'activo_fijo_id' => $activo->id,
                'tipo' => $data['tipo'],
                'fecha' => $data['fecha'],
                'valor_anterior' => $valorAnt,
                'valor_nuevo' => $data['valor_nuevo'] ?? ($sucDestinoId ? (string) $sucDestinoId : $activo->estado),
                'sucursal_destino_id' => $sucDestinoId,
                'monto' => $monto,
                'observaciones' => $data['observaciones'] ?? null,
                'diario_id' => $diarioId,
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'activos_fijos',
                accion: 'movimiento_' . $data['tipo'],
                tabla: 'af_movimientos',
                registroId: (string) $mov->id,
                datosNuevos: $mov->toArray(),
                descripcion: "Movimiento {$data['tipo']} en activo {$activo->codigo_inventario}"
            );

            return $mov->fresh(['activo', 'diario']);
        });
    }

    // ==================== 5. DEPRECIACIÓN POR BLOQUES + PÓLIZA AGRUPADA ====================

    public function ejecutarDepreciacion(int $anio, int $mes, string $bloque = 'mensual', bool $soloPreview = false, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id();
        $meses = $this->depService->mesesDelBloque($mes, $bloque);
        $ultimoMes = max($meses);
        $fechaCorte = Carbon::create($anio, $ultimoMes, 1)->endOfMonth();

        if (!$soloPreview) {
            $this->periodoService->asegurarPeriodoAbierto($fechaCorte);
        }

        $activos = AfActivo::with('categoria')
            ->whereIn('estado', ['ACTIVO', 'MANTENIMIENTO'])
            ->get();

        $detalle = [];
        $totalPeriodo = 0.0;
        $agrupadoPorCategoria = [];

        foreach ($activos as $a) {
            $acumuladaLocal = (float) $a->depreciacion_acumulada;
            $cat = $a->categoria;
            if (!$cat) {
                continue;
            }

            foreach ($meses as $m) {
                $yaCorrida = AfDepreciacion::where('activo_fijo_id', $a->id)
                    ->where('anio', $anio)
                    ->where('mes', $m)
                    ->exists();
                if ($yaCorrida) {
                    continue;
                }

                $calc = $this->depService->calcularPeriodo(
                    (float) $a->costo_adquisicion,
                    (float) $a->valor_residual,
                    (float) $cat->porcentaje_depreciacion_anual,
                    $acumuladaLocal,
                    $a->fecha_adquisicion,
                    $anio,
                    $m
                );

                if ($calc['monto_depreciacion'] <= 0) {
                    continue;
                }

                $acumuladaLocal = $calc['depreciacion_acumulada'];
                $totalPeriodo = round($totalPeriodo + $calc['monto_depreciacion'], 2);

                $detalle[] = array_merge([
                    'activo_fijo_id' => $a->id,
                    'af_categoria_id' => $cat->id,
                    'codigo_inventario' => $a->codigo_inventario,
                    'nombre' => $a->nombre,
                    'categoria' => $cat->nombre,
                    'anio' => $anio,
                    'mes' => $m,
                    'bloque' => $bloque,
                ], $calc);

                if (!isset($agrupadoPorCategoria[$cat->id])) {
                    $agrupadoPorCategoria[$cat->id] = [
                        'categoria' => $cat,
                        'monto' => 0.0,
                    ];
                }
                $agrupadoPorCategoria[$cat->id]['monto'] = round(
                    $agrupadoPorCategoria[$cat->id]['monto'] + $calc['monto_depreciacion'],
                    2
                );
            }
        }

        $diarioId = null;
        if (!$soloPreview && !empty($detalle)) {
            $diarioId = DB::transaction(function () use ($detalle, $agrupadoPorCategoria, $anio, $ultimoMes, $bloque, $fechaCorte, $totalPeriodo, $userId) {
                // Generar una póliza agrupada por categoría contable
                $lineas = [];
                foreach ($agrupadoPorCategoria as $grupo) {
                    $cat = $grupo['categoria'];
                    $montoCat = $grupo['monto'];
                    if ($montoCat <= 0) {
                        continue;
                    }
                    $ctaGasto = $cat->cuenta_gasto_dep_id
                        ?: $this->resolverCuentaDetalle(['%gasto%depreciaci%', '%depreciaci%gasto%', '%gasto%']);
                    $ctaDepAcum = $cat->cuenta_dep_acumulada_id
                        ?: $this->resolverCuentaDetalle(['%depreciaci%acum%', '%acumulada%'], $ctaGasto);

                    $lineas[] = [
                        'cuenta_contable_id' => $ctaGasto,
                        'debe' => $montoCat,
                        'haber' => 0.00,
                        'detalle' => "Gasto dep. {$cat->nombre} ({$bloque} {$ultimoMes}/{$anio})",
                    ];
                    $lineas[] = [
                        'cuenta_contable_id' => $ctaDepAcum,
                        'debe' => 0.00,
                        'haber' => $montoCat,
                        'detalle' => "Dep. acumulada {$cat->nombre} ({$bloque} {$ultimoMes}/{$anio})",
                    ];
                }

                $monedaId = (int) (Moneda::where('codigo', 'GTQ')->value('id') ?? Moneda::query()->value('id') ?? 1);
                $sucursalId = (int) (Auth::user()?->sucursal_id ?: Sucursal::query()->value('id') ?: 1);

                $diario = $this->bancoService->crearPolizaBancaria(
                    tipoCodigo: 'PD',
                    tipoOrigen: 'ajuste',
                    fecha: $fechaCorte->toDateString(),
                    numeroDocumento: "DEP-{$anio}-" . str_pad((string) $ultimoMes, 2, '0', STR_PAD_LEFT),
                    glosa: "Depreciación activos fijos ({$bloque}) corte {$fechaCorte->format('d/m/Y')}",
                    sucursalId: $sucursalId,
                    monedaId: $monedaId,
                    lineas: $lineas,
                    userId: $userId
                );

                foreach ($detalle as $d) {
                    AfDepreciacion::create([
                        'activo_fijo_id' => $d['activo_fijo_id'],
                        'anio' => $d['anio'],
                        'mes' => $d['mes'],
                        'bloque' => $bloque,
                        'dias_periodo' => $d['dias_periodo'],
                        'dias_anio' => $d['dias_anio'],
                        'base_depreciable' => $d['base_depreciable'],
                        'monto_depreciacion' => $d['monto_depreciacion'],
                        'depreciacion_acumulada' => $d['depreciacion_acumulada'],
                        'valor_en_libros' => $d['valor_en_libros'],
                        'diario_id' => $diario->id,
                        'usuario_id' => $userId,
                    ]);

                    AfActivo::where('id', $d['activo_fijo_id'])->update([
                        'depreciacion_acumulada' => $d['depreciacion_acumulada'],
                        'valor_en_libros' => $d['valor_en_libros'],
                    ]);
                }

                AuditoriaService::log(
                    modulo: 'activos_fijos',
                    accion: 'depreciar',
                    tabla: 'af_depreciaciones',
                    registroId: (string) $diario->id,
                    datosNuevos: ['anio' => $anio, 'mes' => $ultimoMes, 'bloque' => $bloque, 'total' => $totalPeriodo, 'registros' => count($detalle)],
                    descripcion: "Depreciación ({$bloque}) {$ultimoMes}/{$anio} contabilizada por Q" . number_format($totalPeriodo, 2)
                );

                return $diario->id;
            });
        }

        return [
            'solo_vista_previa' => $soloPreview,
            'bloque' => $bloque,
            'meses' => $meses,
            'total_depreciacion' => $totalPeriodo,
            'activos_procesados' => count($detalle),
            'diario_id' => $diarioId,
            'data' => $detalle,
        ];
    }

    // ==================== HELPERS ====================

    private function generarCodigoInventario(AfCategoria $cat): string
    {
        $prefijo = strtoupper(trim($cat->prefijo ?: 'AF'));
        $seq = AfActivo::where('af_categoria_id', $cat->id)->count() + 1;
        do {
            $codigo = $prefijo . '-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            $existe = AfActivo::where('codigo_inventario', $codigo)->exists();
            $seq++;
        } while ($existe);

        return $codigo;
    }

    private function resolverCuentaDetalle(array $patrones, ?int $excluirId = null): int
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

        $fallbackId = CtbNomenclatura::where('acepta_movimientos', true)
            ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
            ->orderBy('codigo_cuenta')
            ->value('id');

        if (!$fallbackId) {
            throw new InvalidArgumentException('No existe una cuenta contable de detalle configurada para contabilizar Activos Fijos.');
        }

        return (int) $fallbackId;
    }
}
