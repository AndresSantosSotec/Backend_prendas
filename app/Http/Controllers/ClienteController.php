<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\ClienteComplementoPep;
use App\Models\ClienteReferencia;
use App\Models\CreditoPrendario;
use App\Http\Requests\StoreClienteRequest;
use App\Http\Requests\UpdateClienteRequest;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    /**
     * Relaciones seguras a cargar según tablas migradas (zero-downtime).
     */
    private function clienteWithRelations(bool $incluirSucursal = false): array
    {
        $relations = ['referencias'];
        if (Schema::hasTable('cli_pep')) {
            $relations[] = 'pep';
        }
        if (Schema::hasTable('cli_complementos_pep')) {
            $relations[] = 'complementosPep';
        }
        if ($incluirSucursal) {
            $relations[] = 'sucursalRelacion';
        }
        return $relations;
    }

    /**
     * Listar todos los clientes con paginación
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Cliente::query()
                ->with($this->clienteWithRelations())
                ->withCount([
                'creditosPrendarios as total_creditos',
                'creditosPrendarios as activos_creditos' => function($q) {
                    $q->whereIn('estado', ['vigente', 'en_mora']);
                },
                'creditosPrendarios as vencidos_creditos' => function($q) {
                    $q->where('estado', 'vencido');
                }
            ]);

            // Filtros
            if ($request->has('estado') && $request->estado !== '' && $request->estado !== 'todos') {
                $query->where('estado', $request->estado);
            }

            if ($request->has('tipo_cliente') && $request->tipo_cliente !== '' && $request->tipo_cliente !== 'todos') {
                $query->where('tipo_cliente', $request->tipo_cliente);
            }

            if ($request->has('genero') && $request->genero !== '' && $request->genero !== 'todos') {
                $query->where('genero', $request->genero);
            }

            if ($request->has('sucursal') && $request->sucursal !== '' && $request->sucursal !== 'todos') {
                $query->where('sucursal', $request->sucursal);
            }

            if ($request->has('busqueda') && $request->busqueda !== '') {
                $busqueda = $request->busqueda;
                $query->where(function ($q) use ($busqueda) {
                    $q->where('nombres', 'like', "%{$busqueda}%")
                      ->orWhere('apellidos', 'like', "%{$busqueda}%")
                      ->orWhere('dpi', 'like', "%{$busqueda}%")
                      ->orWhere('nit', 'like', "%{$busqueda}%")
                      ->orWhere('telefono', 'like', "%{$busqueda}%")
                      ->orWhere('email', 'like', "%{$busqueda}%");
                });
            }

            // Excluir eliminados
            $query->where('eliminado', false);

            // Ordenamiento
            $orderBy = $request->get('order_by', 'created_at');
            $orderDir = $request->get('order_dir', 'desc');
            $allowedOrderFields = ['nombres', 'apellidos', 'dpi', 'created_at', 'estado', 'tipo_cliente'];

            if (in_array($orderBy, $allowedOrderFields)) {
                $query->orderBy($orderBy, $orderDir === 'asc' ? 'asc' : 'desc');
            } else {
                $query->orderBy('created_at', 'desc');
            }

            // Estadísticas OPTIMIZADAS - UNA sola consulta usando DB::raw con CASE
            $statsRaw = Cliente::where('eliminado', false)
                ->selectRaw('
                    COUNT(*) as total,
                    SUM(CASE WHEN estado = "activo" THEN 1 ELSE 0 END) as activos,
                    SUM(CASE WHEN estado = "inactivo" THEN 1 ELSE 0 END) as inactivos,
                    SUM(CASE WHEN tipo_cliente = "vip" THEN 1 ELSE 0 END) as vip,
                    SUM(CASE WHEN genero = "masculino" THEN 1 ELSE 0 END) as masculino,
                    SUM(CASE WHEN genero = "femenino" THEN 1 ELSE 0 END) as femenino,
                    SUM(CASE WHEN genero = "otro" THEN 1 ELSE 0 END) as otro
                ')
                ->first();

            $stats = [
                'total' => (int) $statsRaw->total,
                'activos' => (int) $statsRaw->activos,
                'inactivos' => (int) $statsRaw->inactivos,
                'vip' => (int) $statsRaw->vip,
                'por_genero' => [
                    'masculino' => (int) $statsRaw->masculino,
                    'femenino' => (int) $statsRaw->femenino,
                    'otro' => (int) $statsRaw->otro,
                ],
            ];

            // Sucursales únicas
            $sucursales = Cliente::where('eliminado', false)
                ->whereNotNull('sucursal')
                ->where('sucursal', '!=', '')
                ->distinct()
                ->pluck('sucursal')
                ->toArray();

            // Paginación optimizada con chunks (mínimo 10, máximo 100)
            $perPage = (int) $request->get('per_page', 10);
            $perPage = max(10, min(100, $perPage)); // Asegurar rango 10-100
            $page = (int) $request->get('page', 1);

            // Usar cursor pagination para mejor performance en datasets grandes
            $useCursor = $request->get('use_cursor', false);

            if ($useCursor && $request->has('cursor')) {
                // Cursor pagination - más eficiente para datasets grandes
                $cursor = $request->get('cursor');
                $clientes = $query
                    ->where('id', '>', $cursor)
                    ->take($perPage)
                    ->get();

                $nextCursor = $clientes->last()?->id;
                $hasMore = $clientes->count() === $perPage;

                return response()->json([
                    'success' => true,
                    'data' => $clientes->map(function ($cliente) {
                        return $this->formatCliente($cliente);
                    }),
                    'cursor' => [
                        'next' => $hasMore ? $nextCursor : null,
                        'has_more' => $hasMore,
                        'per_page' => $perPage,
                    ],
                    'stats' => $stats,
                    'sucursales' => $sucursales,
                ], 200, [], JSON_UNESCAPED_UNICODE);
            }

            // Paginación tradicional mejorada - usar lazy() para chunks
            $totalFiltrado = (clone $query)->count();

            // Si hay muchos registros (>1000), usar lazy loading
            if ($totalFiltrado > 1000) {
                $clientes = $query
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->lazy(100) // Carga en chunks de 100
                    ->map(function ($cliente) {
                        return $this->formatCliente($cliente);
                    })
                    ->values();
            } else {
                $clientes = $query
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->get()
                    ->map(function ($cliente) {
                        return $this->formatCliente($cliente);
                    });
            }

            return response()->json([
                'success' => true,
                'data' => $clientes,
                'pagination' => [
                    'total' => $totalFiltrado,
                    'per_page' => $perPage,
                    'current_page' => $page,
                    'last_page' => ceil($totalFiltrado / $perPage),
                    'from' => (($page - 1) * $perPage) + 1,
                    'to' => min($page * $perPage, $totalFiltrado),
                ],
                'stats' => $stats,
                'sucursales' => $sucursales,
            ]);
        } catch (\Exception $e) {
            Log::error('Error en ClienteController@index', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al cargar clientes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Obtener solo clientes activos (para selects en frontend)
     */
    public function activos(): JsonResponse
    {
        $clientes = Cliente::where('eliminado', false)
            ->where('estado', 'activo')
            ->orderBy('nombres', 'asc')
            ->orderBy('apellidos', 'asc')
            ->get(['id', 'nombres', 'apellidos', 'dpi', 'nit', 'email']);

        return response()->json([
            'success' => true,
            'data' => $clientes->map(function ($cliente) {
                return [
                    'id' => (string) $cliente->id,
                    'nombres' => $cliente->nombres,
                    'apellidos' => $cliente->apellidos,
                    'dpi' => $cliente->dpi,
                    'nit' => $cliente->nit,
                    'email' => $cliente->email,
                ];
            })
        ]);
    }

    /**
     * Obtener un cliente por ID
     */
    public function show(string $id): JsonResponse
    {
        $cliente = Cliente::with($this->clienteWithRelations(true))
            ->where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatCliente($cliente)
        ]);
    }

    /**
     * Obtener historial de créditos prendarios de un cliente
     *
     * IMPORTANTE: Este método incluye créditos eliminados (soft deleted) para mostrar
     * el historial completo del cliente. Los créditos eliminados se marcan con 'eliminado: true'
     * y las prendas eliminadas también se incluyen para mantener la trazabilidad.
     */
    public function creditosPrendarios(Request $request, string $id): JsonResponse
    {
        $cliente = Cliente::where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        // withTrashed() para incluir créditos eliminados (soft deleted) en el historial
        // También incluimos prendas eliminadas en la relación para trazabilidad completa
        $query = CreditoPrendario::withTrashed()
            ->with(['sucursal', 'prendas' => function ($q) {
                $q->withTrashed(); // Incluir prendas eliminadas también
            }])
            ->where('cliente_id', $cliente->id)
            ->orderBy('fecha_solicitud', 'desc')
            ->orderBy('id', 'desc');

        $perPage = min((int) $request->get('per_page', 50), 200);
        $page = (int) $request->get('page', 1);

        $total = (clone $query)->count();
        $creditos = $query->skip(($page - 1) * $perPage)->take($perPage)->get();

        return response()->json([
            'success' => true,
            'data' => $creditos->map(function (CreditoPrendario $c) {
                return [
                    'id' => (string) $c->id,
                    'numero_credito' => $c->numero_credito,
                    'estado' => $c->estado,
                    'eliminado' => $c->trashed(), // Indicar si el crédito fue eliminado
                    'fecha_eliminacion' => $c->deleted_at?->toISOString(),
                    'fecha_solicitud' => $c->fecha_solicitud?->toISOString(),
                    'fecha_vencimiento' => $c->fecha_vencimiento?->toISOString(),
                    'monto_aprobado' => (float) $c->monto_aprobado,
                    'monto_solicitado' => (float) $c->monto_solicitado,
                    'capital_pendiente' => (float) $c->capital_pendiente,
                    'intereses_pendientes' => (float) ($c->interes_generado - $c->interes_pagado),
                    'mora_pendiente' => (float) ($c->mora_generada - $c->mora_pagada),
                    'numero_cuotas' => $c->numero_cuotas,
                    'tasa_interes' => (float) $c->tasa_interes,
                    'tipo_interes' => $c->tipo_interes,
                    'sucursal' => $c->sucursal ? [
                        'id' => (string) $c->sucursal->id,
                        'nombre' => $c->sucursal->nombre,
                    ] : null,
                    'prendas' => $c->prendas->map(function ($p) {
                        return [
                            'id' => (string) $p->id,
                            'codigo_prenda' => $p->codigo_prenda,
                            'descripcion' => $p->descripcion,
                            'ubicacion_fisica' => $p->ubicacion_fisica,
                            'ubicacion_detalle' => $p->ubicacion_fisica ?? ($p->seccion ? "{$p->seccion}-{$p->estante}" : null),
                            'ubicacionBodega' => $p->ubicacion_fisica ?? ($p->seccion ? "{$p->seccion}-{$p->estante}" : null),
                            'seccion' => $p->seccion,
                            'estante' => $p->estante,
                            'eliminado' => $p->trashed(), // Indicar si la prenda fue eliminada
                        ];
                    })->values(),
                ];
            })->values(),
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => (int) ceil($total / $perPage),
                'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
                'to' => min($page * $perPage, $total),
            ],
        ]);
    }

    /**
     * Obtener la Ficha Detallada del Cliente (Ficha del Cliente)
     */
    public function ficha(string $id): JsonResponse
    {
        $cliente = Cliente::with($this->clienteWithRelations(true))
            ->where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        // Estadísticas de créditos
        $creditos = CreditoPrendario::where('cliente_id', $cliente->id)->get();

        $stats = [
            'total_historial' => $creditos->count(),
            'activos' => $creditos->whereIn('estado', ['vigente', 'en_mora', 'aprobado'])->count(),
            'pagados' => $creditos->where('estado', 'pagado')->count(),
            'vencidos' => $creditos->where('estado', 'vencido')->count(),
            'monto_total_prestado' => (float) $creditos->sum('monto_aprobado'),
            'monto_capital_pendiente' => (float) $creditos->sum('capital_pendiente'),
            'total_interes_pagado' => (float) $creditos->sum('interes_pagado'),
            'total_mora_pagada' => (float) $creditos->sum('mora_pagada'),
            'saldo_actual_total' => (float) $creditos->sum(function($c) {
                return $c->capital_pendiente + ($c->interes_generado - $c->interes_pagado) + ($c->mora_generada - $c->mora_pagada);
            }),
            'ultima_operacion' => $creditos->max('updated_at')?->toISOString(),
            'primer_credito' => $creditos->min('fecha_solicitud')?->format('Y-m-d'),
        ];

        // Comportamiento de pago y calificación de riesgo (helper reutilizable sin N+1)
        $comportamientoYRiesgo = $this->calcularComportamientoYRiesgo($creditos, $stats);

        // Añadir saldo_pendiente_actual a stats
        $stats['saldo_pendiente_actual'] = $stats['saldo_actual_total'];

        return response()->json([
            'success' => true,
            'data' => [
                'cliente' => $this->formatCliente($cliente),
                'stats' => $stats, // Cambiar de resumen_financiero a stats
                'comportamiento' => $comportamientoYRiesgo,
                'creditos_recientes' => $creditos->sortByDesc('fecha_solicitud')->take(5)->map(function($c) {
                    return [
                        'id' => (string) $c->id,
                        'numero' => $c->numero_credito,
                        'monto' => (float) $c->monto_aprobado,
                        'fecha' => $c->fecha_solicitud?->format('Y-m-d'),
                        'estado' => $c->estado,
                        'saldo' => (float) ($c->capital_pendiente + ($c->interes_generado - $c->interes_pagado) + ($c->mora_generada - $c->mora_pagada))
                    ];
                })->values()
            ]
        ]);
    }

    /**
     * Generar y descargar ficha completa del cliente en PDF
     */
    public function descargarFichaCliente(string $id)
    {
        try {
            $cliente = Cliente::with($this->clienteWithRelations(true))->findOrFail($id);

            // Obtener todos los créditos del cliente (activos y archivados)
            $creditos = \App\Models\CreditoPrendario::where('cliente_id', $id)
                ->with(['prendas', 'planPagos', 'movimientos'])
                ->get();

            // Estadísticas financieras
            $stats = [
                'total_historial' => $creditos->count(),
                'activos' => $creditos->where('estado', '!=', 'liquidado')->where('eliminado', false)->count(),
                'liquidados' => $creditos->where('estado', 'liquidado')->count(),
                'vencidos' => $creditos->where('estado', 'vencido')->count(),
                'monto_total_prestado' => $creditos->sum('monto_aprobado'),
                'saldo_actual_total' => $creditos->where('estado', '!=', 'liquidado')->sum(function($c) {
                    return $c->capital_pendiente + ($c->interes_generado - $c->interes_pagado) + ($c->mora_generada - $c->mora_pagada);
                }),
            ];

            // Comportamiento de pago y calificación de riesgo (helper reutilizable sin N+1)
            $comportamientoYRiesgo = $this->calcularComportamientoYRiesgo($creditos, $stats);

            $data = [
                'cliente' => $cliente,
                'stats' => $stats,
                'comportamiento' => $comportamientoYRiesgo,
                'creditos_activos' => $creditos->where('estado', '!=', 'liquidado')->where('eliminado', false)->sortByDesc('fecha_solicitud')->take(10),
                'creditos_liquidados' => $creditos->where('estado', 'liquidado')->sortByDesc('fecha_solicitud')->take(5),
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
            ];

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('clientes.ficha', $data);
            $pdf->setPaper('letter', 'portrait');

            $nombreArchivo = 'Ficha_Cliente_' . ($cliente->codigo_cliente ?? $cliente->id) . '_' . date('Ymd') . '.pdf';

            return $pdf->download($nombreArchivo);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Cliente no encontrado para ficha PDF: ' . $id);
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar ficha del cliente PDF: ' . $e->getMessage(), [
                'cliente_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar la ficha del cliente',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar y descargar el FEIC del cliente en PDF
     */
    public function descargarFeicCliente(string $id)
    {
        try {
            $cliente = Cliente::with($this->clienteWithRelations(true))
                ->where('eliminado', false)
                ->findOrFail($id);

            $credito = $cliente->creditosPrendarios()
                ->with('prendas')
                ->orderByDesc('fecha_solicitud')
                ->first();

            $data = [
                'cliente' => $cliente,
                'credito' => $credito,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
            ];

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.FEIC.feic', $data);
            $pdf->setPaper('letter', 'portrait');

            $nombreArchivo = 'FEIC_Cliente_' . ($cliente->codigo_cliente ?? $cliente->id) . '_' . date('Ymd') . '.pdf';

            return $pdf->download($nombreArchivo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Cliente no encontrado para FEIC PDF: ' . $id);

            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado',
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar el FEIC del cliente PDF: ' . $e->getMessage(), [
                'cliente_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al generar el FEIC del cliente',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor',
            ], 500);
        }
    }

    /**
     * Crear un nuevo cliente
     */
    public function store(StoreClienteRequest $request): JsonResponse
    {
        $data = $request->validated();
        $referencias = $data['referencias'] ?? [];

        $hasComplementosPep = array_key_exists('complementos_pep', $data) || array_key_exists('complemento_pep', $data);
        $complementosPep = $data['complementos_pep'] ?? null;
        if ($complementosPep === null && isset($data['complemento_pep'])) {
            $complementosPep = [$data['complemento_pep']];
        }

        $entidad = $data['entidad'] ?? null;
        $puesto = $data['puesto'] ?? null;
        $paisEntidad = $data['paisEntidad'] ?? 'Guatemala';
        $origen = $data['origen'] ?? null;
        $hasDetallePep = trim((string) $entidad) !== '' || trim((string) $puesto) !== '';

        unset(
            $data['referencias'],
            $data['complemento_pep'],
            $data['complementos_pep'],
            $data['entidad'],
            $data['puesto'],
            $data['paisEntidad'],
            $data['origen']
        );

        $esPep = (bool) ($data['es_pep'] ?? false);
        if ($esPep && empty($data['cargo_pep_cpe']) && $hasDetallePep) {
            $resumenCargo = trim(implode(' - ', array_filter([trim((string) $puesto), trim((string) $entidad)])));
            if ($resumenCargo !== '') {
                $data['cargo_pep_cpe'] = mb_substr($resumenCargo, 0, 180);
            }
        }

        $data['estado'] = $data['estado'] ?? 'activo';
        $data['tipo_cliente'] = $data['tipo_cliente'] ?? 'regular';
        $data['eliminado'] = false;

        $cliente = DB::transaction(function () use (
            $data,
            $referencias,
            $esPep,
            $hasDetallePep,
            $entidad,
            $puesto,
            $paisEntidad,
            $origen,
            $hasComplementosPep,
            $complementosPep
        ) {
            // Procesar fotografía si es base64
            if (!empty($data['fotografia']) && str_starts_with($data['fotografia'], 'data:image')) {
                $data['fotografia'] = $this->savePhotoFromBase64($data['fotografia']);
            }

            $cliente = Cliente::create($data);

            if ($esPep && $hasDetallePep && Schema::hasTable('cli_pep')) {
                $cliente->pep()->create([
                    'entidad' => trim((string) ($entidad ?? '')),
                    'puesto' => trim((string) ($puesto ?? '')),
                    'paisEntidad' => trim((string) ($paisEntidad ?: 'Guatemala')),
                    'origen' => $origen !== null ? trim((string) $origen) : null,
                ]);
            }

            if ($hasComplementosPep && Schema::hasTable('cli_complementos_pep')) {
                $this->sincronizarComplementosPep($cliente, $complementosPep ?? []);
            }

            // Crear referencias si vienen en la petición
            foreach ($referencias as $ref) {
                $nombre = trim($ref['nombre'] ?? '');
                $telefono = trim($ref['telefono'] ?? '');

                if ($nombre === '' && $telefono === '') {
                    continue;
                }

                $cliente->referencias()->create([
                    'nombre' => $nombre,
                    'telefono' => $telefono,
                    'relacion' => $ref['relacion'] ?? null,
                ]);
            }

            return $cliente;
        });

        $cliente->load($this->clienteWithRelations());

        return response()->json([
            'success' => true,
            'message' => 'Cliente creado exitosamente',
            'data' => $this->formatCliente($cliente)
        ], 201);
    }

    /**
     * Actualizar un cliente
     */
    public function update(UpdateClienteRequest $request, string $id): JsonResponse
    {
        $cliente = Cliente::where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        $data = $request->validated();
        $tieneReferencias = array_key_exists('referencias', $data);
        $referencias = $data['referencias'] ?? [];

        $hasEsPep = array_key_exists('es_pep', $data);
        $hasDetallePep = array_key_exists('entidad', $data)
            || array_key_exists('puesto', $data)
            || array_key_exists('paisEntidad', $data)
            || array_key_exists('origen', $data);

        $entidad = $data['entidad'] ?? null;
        $puesto = $data['puesto'] ?? null;
        $paisEntidad = $data['paisEntidad'] ?? 'Guatemala';
        $origen = $data['origen'] ?? null;

        $hasComplementosPep = array_key_exists('complementos_pep', $data) || array_key_exists('complemento_pep', $data);
        $complementosPep = $data['complementos_pep'] ?? null;
        if ($complementosPep === null && array_key_exists('complemento_pep', $data) && is_array($data['complemento_pep'])) {
            $complementosPep = [$data['complemento_pep']];
        }

        unset(
            $data['referencias'],
            $data['complemento_pep'],
            $data['complementos_pep'],
            $data['entidad'],
            $data['puesto'],
            $data['paisEntidad'],
            $data['origen']
        );

        $esPepFinal = $hasEsPep ? (bool) $data['es_pep'] : (bool) $cliente->es_pep;
        $tieneDatosPepNoVacios = trim((string) $entidad) !== '' || trim((string) $puesto) !== '';
        if ($esPepFinal && empty($data['cargo_pep_cpe']) && empty($cliente->cargo_pep_cpe) && $tieneDatosPepNoVacios) {
            $resumenCargo = trim(implode(' - ', array_filter([trim((string) $puesto), trim((string) $entidad)])));
            if ($resumenCargo !== '') {
                $data['cargo_pep_cpe'] = mb_substr($resumenCargo, 0, 180);
            }
        }

        DB::transaction(function () use (
            $cliente,
            $data,
            $tieneReferencias,
            $referencias,
            $hasEsPep,
            $esPepFinal,
            $hasDetallePep,
            $tieneDatosPepNoVacios,
            $entidad,
            $puesto,
            $paisEntidad,
            $origen,
            $hasComplementosPep,
            $complementosPep
        ) {
            // Procesar fotografía si es base64
            if (isset($data['fotografia']) && str_starts_with($data['fotografia'], 'data:image')) {
                // Eliminar foto anterior si existe
                if ($cliente->fotografia && !str_starts_with($cliente->fotografia, 'data:image')) {
                    Storage::disk('public')->delete($cliente->fotografia);
                }
                $data['fotografia'] = $this->savePhotoFromBase64($data['fotografia']);
            }

            $cliente->update($data);

            if (Schema::hasTable('cli_pep')) {
                if (!$esPepFinal && $hasEsPep) {
                    $cliente->pep()->delete();
                } elseif ($esPepFinal && $hasDetallePep && $tieneDatosPepNoVacios) {
                    $pepExistente = $cliente->pep()->withTrashed()->first();
                    $pepPayload = [
                        'entidad' => trim((string) ($entidad ?? '')),
                        'puesto' => trim((string) ($puesto ?? '')),
                        'paisEntidad' => trim((string) ($paisEntidad ?: 'Guatemala')),
                        'origen' => $origen !== null ? trim((string) $origen) : null,
                    ];

                    if ($pepExistente) {
                        if ($pepExistente->trashed()) {
                            $pepExistente->restore();
                        }
                        $pepExistente->update($pepPayload);
                    } else {
                        $cliente->pep()->create($pepPayload);
                    }
                }
            }

            if ($hasComplementosPep && Schema::hasTable('cli_complementos_pep')) {
                $this->sincronizarComplementosPep($cliente, $complementosPep ?? []);
            }

            // Si vienen referencias en la petición, reemplazarlas completamente
            if ($tieneReferencias) {
                $cliente->referencias()->delete();

                foreach ($referencias as $ref) {
                    $nombre = trim($ref['nombre'] ?? '');
                    $telefono = trim($ref['telefono'] ?? '');

                    if ($nombre === '' && $telefono === '') {
                        continue;
                    }

                    $cliente->referencias()->create([
                        'nombre' => $nombre,
                        'telefono' => $telefono,
                        'relacion' => $ref['relacion'] ?? null,
                    ]);
                }
            }
        });

        $cliente->load($this->clienteWithRelations());

        return response()->json([
            'success' => true,
            'message' => 'Cliente actualizado exitosamente',
            'data' => $this->formatCliente($cliente)
        ]);
    }

    /**
     * Sincroniza los registros de parentesco/asociado PEP del cliente.
     */
    private function sincronizarComplementosPep(Cliente $cliente, array $complementosPep): void
    {
        $tiposGuardados = [];

        foreach ($complementosPep as $complementoPep) {
            if (!is_array($complementoPep) || empty($complementoPep['tipo'])) {
                continue;
            }

            $tipo = $complementoPep['tipo'];
            $tiposGuardados[] = $tipo;

            $datosComplemento = [
                'tipo' => $tipo,
                'parentesco' => $complementoPep['parentesco'] ?? '',
                'motivoAsociacion' => ($tipo === 'asociado')
                    ? ($complementoPep['motivoAsociacion'] ?? $complementoPep['detalleOtro'] ?? '')
                    : ($complementoPep['motivoAsociacion'] ?? ''),
                'detalleOtro' => $complementoPep['detalleOtro'] ?? '',
                'primerNombre' => $complementoPep['primerNombre'],
                'segundoNombre' => $complementoPep['segundoNombre'] ?? null,
                'otrosNombres' => $complementoPep['otrosNombres'] ?? null,
                'primerApellido' => $complementoPep['primerApellido'],
                'segundoApellido' => $complementoPep['segundoApellido'] ?? null,
                'apellidoCasada' => $complementoPep['apellidoCasada'] ?? null,
                'genero' => $complementoPep['genero'],
                'condicion' => $complementoPep['condicion'],
                'entidad' => $complementoPep['entidad'],
                'puesto' => $complementoPep['puesto'],
                'pais' => $complementoPep['pais'],
                'estado' => $complementoPep['estado'] ?? 'activo',
            ];

            $complementoExistente = $cliente->complementosPep()
                ->withTrashed()
                ->where('tipo', $tipo)
                ->latest('id')
                ->first();

            if ($complementoExistente) {
                if ($complementoExistente->trashed()) {
                    $complementoExistente->restore();
                }
                $complementoExistente->update($datosComplemento);
            } else {
                $cliente->complementosPep()->create($datosComplemento);
            }
        }

        $cliente->complementosPep()
            ->whereNotIn('tipo', $tiposGuardados ?: ['__ninguno__'])
            ->delete();
    }

    /**
     * Eliminar un cliente (soft delete)
     */
    public function destroy(string $id): JsonResponse
    {
        $cliente = Cliente::where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        $cliente->update([
            'eliminado' => true,
            'eliminado_en' => now()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Cliente eliminado exitosamente'
        ]);
    }

    /**
     * Subir fotografía del cliente
     */
    public function uploadPhoto(Request $request, string $id): JsonResponse
    {
        $cliente = Cliente::where('id', $id)
            ->where('eliminado', false)
            ->first();

        if (!$cliente) {
            return response()->json([
                'success' => false,
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'fotografia' => 'required|string', // Base64
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $base64 = $request->fotografia;

        if (!str_starts_with($base64, 'data:image')) {
            return response()->json([
                'success' => false,
                'message' => 'Formato de imagen inválido'
            ], 422);
        }

        // Eliminar foto anterior si existe
        if ($cliente->fotografia && !str_starts_with($cliente->fotografia, 'data:image')) {
            Storage::disk('public')->delete($cliente->fotografia);
        }

        $path = $this->savePhotoFromBase64($base64);
        $cliente->update(['fotografia' => $path]);

        return response()->json([
            'success' => true,
            'message' => 'Fotografía subida exitosamente',
            'data' => [
                'fotografia' => $cliente->fotografia_url
            ]
        ]);
    }

    /**
     * Activar / desactivar clientes de forma masiva
     */
    public function toggleMasivo(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids'    => 'required|array|min:1',
            'ids.*'  => 'integer|exists:clientes,id',
            'accion' => 'required|in:activar,desactivar',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Datos inválidos',
                'errors'  => $validator->errors(),
            ], 422);
        }

        $nuevoEstado = $request->accion === 'activar' ? 'activo' : 'inactivo';
        $count = Cliente::whereIn('id', $request->ids)
            ->where('eliminado', false)
            ->update(['estado' => $nuevoEstado]);

        return response()->json([
            'success' => true,
            'message' => "{$count} cliente(s) {$nuevoEstado}s exitosamente",
            'count'   => $count,
        ]);
    }

    /**
     * Descargar reporte de clientes en CSV
     */
    public function reporte(Request $request)
    {
        $query = Cliente::query()
            ->where('eliminado', false)
            ->withCount([
                'creditosPrendarios as total_creditos',
                'creditosPrendarios as activos_creditos' => function($q) {
                    $q->whereIn('estado', ['vigente', 'en_mora']);
                },
            ]);

        if ($request->has('estado') && $request->estado !== '' && $request->estado !== 'todos') {
            $query->where('estado', $request->estado);
        }
        if ($request->has('busqueda') && $request->busqueda !== '') {
            $busqueda = $request->busqueda;
            $query->where(function ($q) use ($busqueda) {
                $q->where('nombres', 'like', "%{$busqueda}%")
                  ->orWhere('apellidos', 'like', "%{$busqueda}%")
                  ->orWhere('dpi', 'like', "%{$busqueda}%");
            });
        }

        $clientes = $query->orderBy('created_at', 'desc')->get();

        $formato = $request->get('formato', 'csv');
        $filename = 'Clientes_' . date('Y-m-d') . '.csv';

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () use ($clientes) {
            $file = fopen('php://output', 'w');
            // BOM para Excel
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));
            // Encabezados
            fputcsv($file, [
                'ID', 'Nombres', 'Apellidos', 'DPI', 'NIT', 'Género',
                'Teléfono', 'Email', 'Dirección', 'Sucursal',
                'Estado', 'Total Créditos', 'Créditos Activos', 'Fecha Registro',
            ]);
            foreach ($clientes as $c) {
                fputcsv($file, [
                    $c->id,
                    $c->nombres,
                    $c->apellidos,
                    $c->dpi,
                    $c->nit ?? '',
                    $c->genero ?? '',
                    $c->telefono,
                    $c->email ?? '',
                    $c->direccion ?? '',
                    $c->sucursal ?? '',
                    $c->estado,
                    $c->total_creditos ?? 0,
                    $c->activos_creditos ?? 0,
                    $c->created_at->format('d/m/Y'),
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Guardar foto desde base64
     */
    private function savePhotoFromBase64(string $base64): string
    {
        // Extraer datos de la imagen
        if (preg_match('/^data:image\/(\w+);base64,/', $base64, $matches)) {
            $extension = $matches[1];
            $imageData = base64_decode(substr($base64, strpos($base64, ',') + 1));

            // Generar nombre único
            $filename = 'clientes/' . uniqid() . '_' . time() . '.' . $extension;

            // Guardar en storage
            Storage::disk('public')->put($filename, $imageData);

            return $filename;
        }

        // Si no es base64 válido, retornar como está
        return $base64;
    }

    /**
     * Formatear cliente para respuesta
     */
    private function formatCliente(Cliente $cliente): array
    {
        return [
            'id' => (string) $cliente->id,
            'nombres' => $cliente->nombres,
            'apellidos' => $cliente->apellidos,
            'dpi' => $cliente->dpi,
            'nit' => $cliente->nit,
            'fechaNacimiento' => $cliente->fecha_nacimiento->format('Y-m-d'),
            'genero' => $cliente->genero,
            'estadoCivil' => $cliente->estado_civil,
            'profesion' => $cliente->profesion,
            'telefono' => $cliente->telefono,
            'telefonoSecundario' => $cliente->telefono_secundario,
            'email' => $cliente->email,
            'direccion' => $cliente->direccion,
            'municipio' => $cliente->municipio,
            'departamentoGeonameId' => $cliente->departamento_geoname_id,
            'municipioGeonameId' => $cliente->municipio_geoname_id,
            'fotografia' => $cliente->fotografia_url,
            'estado' => $cliente->estado,
            'sucursal' => $cliente->sucursal,
            'tipoCliente' => $cliente->tipo_cliente,
            'esPep' => (bool) ($cliente->es_pep || ($cliente->relationLoaded('pep') && $cliente->pep !== null)),
            'esCpe' => (bool) ($cliente->es_cpe ?? false),
            'esCPE' => (bool) ($cliente->es_cpe ?? false),
            'cargoPepCpe' => $cliente->cargo_pep_cpe,
            'es_pep' => (bool) ($cliente->es_pep || ($cliente->relationLoaded('pep') && $cliente->pep !== null)),
            'es_cpe' => (bool) ($cliente->es_cpe ?? false),
            'cargo_pep_cpe' => $cliente->cargo_pep_cpe,
            'entidad' => $cliente->relationLoaded('pep') ? $cliente->pep?->entidad : null,
            'puesto' => $cliente->relationLoaded('pep') ? $cliente->pep?->puesto : null,
            'paisEntidad' => $cliente->relationLoaded('pep') ? $cliente->pep?->paisEntidad : null,
            'origen' => $cliente->relationLoaded('pep') ? $cliente->pep?->origen : null,
            'notas' => $cliente->notas,
            'eliminado' => $cliente->eliminado,
            'creadoEn' => $cliente->created_at->toISOString(),
            'actualizadoEn' => $cliente->updated_at->toISOString(),
            'creditosInfo' => [
                'total' => $cliente->total_creditos ?? 0,
                'activos' => $cliente->activos_creditos ?? 0,
                'vencidos' => $cliente->vencidos_creditos ?? 0,
            ],
            'referencias' => $cliente->referencias
                ? $cliente->referencias->map(function (ClienteReferencia $ref) {
                    return [
                        'id' => (string) $ref->id,
                        'nombre' => $ref->nombre,
                        'telefono' => $ref->telefono,
                        'relacion' => $ref->relacion,
                    ];
                })->values()->all()
                : [],
            'complementosPep' => ($cliente->relationLoaded('complementosPep') && $cliente->complementosPep)
                ? $cliente->complementosPep->map(function (ClienteComplementoPep $complemento) {
                    return [
                        'id' => (string) $complemento->id,
                        'tipo' => $complemento->tipo,
                        'parentesco' => $complemento->parentesco,
                        'motivoAsociacion' => $complemento->motivoAsociacion,
                        'detalleOtro' => $complemento->detalleOtro,
                        'primerNombre' => $complemento->primerNombre,
                        'segundoNombre' => $complemento->segundoNombre,
                        'otrosNombres' => $complemento->otrosNombres,
                        'primerApellido' => $complemento->primerApellido,
                        'segundoApellido' => $complemento->segundoApellido,
                        'apellidoCasada' => $complemento->apellidoCasada,
                        'genero' => $complemento->genero,
                        'condicion' => $complemento->condicion,
                        'entidad' => $complemento->entidad,
                        'puesto' => $complemento->puesto,
                        'pais' => $complemento->pais,
                        'estado' => $complemento->estado,
                    ];
                })->values()->all()
                : [],
        ];
    }

    /**
     * Calcula métricas de puntualidad y calificación integral de riesgo del cliente.
     * Reutilizado por fichaCliente() y descargarFichaCliente().
     */
    private function calcularComportamientoYRiesgo($creditos, array $stats): array
    {
        $creditoIds = $creditos->pluck('id')->filter()->values();
        $totalHistorial = (int) ($stats['total_historial'] ?? $creditos->count());
        $vencidos = (int) ($stats['vencidos'] ?? $creditos->where('estado', 'vencido')->count());
        $liquidados = (int) ($stats['liquidados'] ?? $creditos->where('estado', 'liquidado')->count());
        $enMora = (int) $creditos->where('estado', 'en_mora')->count();
        $rematados = (int) $creditos->whereIn('estado', ['rematado', 'en_remate'])->count();
        $maxDiasMora = (int) ($creditos->max('dias_mora') ?? 0);

        $movimientosPago = $creditoIds->isNotEmpty()
            ? \App\Models\CreditoMovimiento::whereIn('credito_prendario_id', $creditoIds)
                ->where('tipo_movimiento', '!=', 'desembolso')
                ->where(function ($q) {
                    $q->whereNull('estado')
                        ->orWhereNotIn('estado', ['anulado', 'reversado']);
                })
                ->get(['id', 'credito_prendario_id', 'cuota_id', 'fecha_movimiento', 'mora'])
            : collect();

        $cuotaIds = $movimientosPago->pluck('cuota_id')->filter()->unique()->values();
        $cuotasMap = $cuotaIds->isNotEmpty()
            ? \App\Models\CreditoPlanPago::whereIn('id', $cuotaIds)->get(['id', 'fecha_vencimiento'])->keyBy('id')
            : collect();

        $pagosTotal = $movimientosPago->count();
        $pagosPuntuales = 0;

        foreach ($movimientosPago as $mov) {
            if ($mov->cuota_id && $cuotasMap->has($mov->cuota_id)) {
                $cuota = $cuotasMap->get($mov->cuota_id);
                if ($mov->fecha_movimiento && $cuota->fecha_vencimiento && $mov->fecha_movimiento <= $cuota->fecha_vencimiento) {
                    $pagosPuntuales++;
                }
            } elseif (((float) ($mov->mora ?? 0)) <= 0) {
                $pagosPuntuales++;
            }
        }

        $tasaPuntualidad = $pagosTotal > 0 ? round(($pagosPuntuales / $pagosTotal) * 100, 1) : null;

        // 1. Sin créditos registrados
        if ($totalHistorial === 0) {
            return [
                'pagos_puntuales' => 0,
                'pagos_total' => 0,
                'tasa_puntualidad' => null,
                'comportamiento' => 'Cliente Nuevo',
                'puntos' => null,
                'nivel' => 'Sin Historial',
                'color' => 'slate',
                'resumen' => 'Sin créditos registrados aún',
            ];
        }

        // 2. Crédito(s) vigente(s) al día sin pagos registrados aún
        if ($pagosTotal === 0 && $vencidos === 0 && $enMora === 0 && $rematados === 0) {
            return [
                'pagos_puntuales' => 0,
                'pagos_total' => 0,
                'tasa_puntualidad' => null,
                'comportamiento' => 'Al Día (Nuevo)',
                'puntos' => 85,
                'nivel' => 'Riesgo Bajo',
                'color' => 'blue',
                'resumen' => 'Crédito vigente sin atrasos · Pendiente de primer pago',
            ];
        }

        // 3. Con historial evaluable (pagos o atrasos/mora/remates)
        $puntos = 100.0;
        if ($tasaPuntualidad !== null) {
            $puntos -= round((100 - $tasaPuntualidad) * 0.4);
        }
        $puntos -= ($vencidos * 20);
        $puntos -= ($enMora * 15);
        $puntos -= ($rematados * 25);
        $puntos -= min(20, intdiv($maxDiasMora, 5) * 2);
        $puntos += min(10, $liquidados * 3);

        $puntosFinal = max(0, min(100, (int) round($puntos)));

        if ($puntosFinal >= 85) {
            $nivel = 'Riesgo Bajo';
            $etiqueta = 'Excelente';
            $color = 'emerald';
        } elseif ($puntosFinal >= 70) {
            $nivel = 'Riesgo Moderado';
            $etiqueta = 'Bueno';
            $color = 'blue';
        } elseif ($puntosFinal >= 50) {
            $nivel = 'Riesgo Medio';
            $etiqueta = 'Regular';
            $color = 'amber';
        } else {
            $nivel = 'Riesgo Alto';
            $etiqueta = 'Moroso';
            $color = 'red';
        }

        $partesResumen = [];
        if ($tasaPuntualidad !== null) {
            $partesResumen[] = round($tasaPuntualidad) . '% pagos a tiempo';
        }
        if ($liquidados > 0) {
            $partesResumen[] = $liquidados . ($liquidados === 1 ? ' liquidado' : ' liquidados');
        }
        if ($vencidos > 0) {
            $partesResumen[] = $vencidos . ($vencidos === 1 ? ' vencido' : ' vencidos');
        }
        if ($enMora > 0) {
            $partesResumen[] = $enMora . ' en mora';
        }
        if ($maxDiasMora > 0) {
            $partesResumen[] = $maxDiasMora . ' días mora máx.';
        }
        if ($rematados > 0) {
            $partesResumen[] = $rematados . ($rematados === 1 ? ' rematado' : ' rematados');
        }

        return [
            'pagos_puntuales' => $pagosPuntuales,
            'pagos_total' => $pagosTotal,
            'tasa_puntualidad' => $tasaPuntualidad,
            'comportamiento' => $etiqueta,
            'puntos' => $puntosFinal,
            'nivel' => $nivel,
            'color' => $color,
            'resumen' => !empty($partesResumen) ? implode(' · ', $partesResumen) : 'Historial al día',
        ];
    }

    /**
     * Consultar NIT en SAT mediante TEKRA
     */
    public function consultaNit(string $nit, \App\Services\FelService $felService): JsonResponse
    {
        try {
            $resultado = $felService->consultarNit($nit);
            return response()->json($resultado);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * Consultar CUI en SAT mediante TEKRA
     */
    public function consultaCui(string $cui, \App\Services\FelService $felService): JsonResponse
    {
        try {
            $resultado = $felService->consultarCui($cui);
            return response()->json($resultado);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 400);
        }
    }
}

