<?php

namespace App\Http\Controllers;

use App\Models\CreditoPrendario;
use App\Models\Prenda;
use App\Models\PrendaDatoAdicional;
use App\Models\PrendaImagen;
use App\Models\Tasacion;
use App\Models\Cliente;
use App\Models\CreditoMovimiento;
use App\Models\CreditoPlanPago;
use App\Models\IdempotencyKey;
use App\Models\AuditoriaCredito;
use App\Models\CodigoPrereservado;
use App\Models\PlanInteresCategoria;
use App\Models\ConfiguracionSistema;
use App\Services\CajaService;
use App\Services\ContabilidadAutomaticaService;
use App\Services\Creditos\CreditEngineResolver;
use App\Enums\EstadoCredito;
use App\Enums\EstadoPrenda;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use Picqer\Barcode\BarcodeGeneratorPNG;

/**
 * Controlador para gestión de créditos prendarios
 *
 * @phpstan-ignore-next-line
 */
class CreditoPrendarioController extends Controller
{
    protected $contabilidadService;

    public function __construct(ContabilidadAutomaticaService $contabilidadService)
    {
        $this->contabilidadService = $contabilidadService;
    }

    /**
     * Listar todos los créditos prendarios con paginación y filtros
     */
    public function index(Request $request): JsonResponse
    {
        try {
            // OPTIMIZACIÓN: Limitar eager loading solo a lo necesario
            $query = CreditoPrendario::with([
                'cliente:id,nombres,apellidos,dpi,codigo_cliente', // Solo campos necesarios
                'sucursal:id,nombre',
                'prendas:id,credito_prendario_id,codigo_prenda,descripcion,marca,modelo,categoria_producto_id,valor_tasacion,valor_prestamo,estado', // Campos básicos de prendas con categoría
                'prendas.categoriaProducto:id,nombre', // Cargar categoría de las prendas
                // NO cargar imágenes aquí - muy pesado. Cargarlas solo en show()
            ]);

            // Filtros
            if ($request->has('busqueda') && $request->busqueda !== '') {
                $busqueda = $request->busqueda;
                $query->where(function ($q) use ($busqueda) {
                    $q->where('numero_credito', 'like', "%{$busqueda}%")
                      ->orWhere('numero_contrato', 'like', "%{$busqueda}%")
                      ->orWhere('numero_pagare', 'like', "%{$busqueda}%")
                      ->orWhereHas('cliente', function ($q) use ($busqueda) {
                          $q->where('nombres', 'like', "%{$busqueda}%")
                            ->orWhere('apellidos', 'like', "%{$busqueda}%")
                            ->orWhere('dpi', 'like', "%{$busqueda}%")
                            ->orWhere('codigo_cliente', 'like', "%{$busqueda}%");
                      })
                      ->orWhereHas('prendas', function ($q) use ($busqueda) {
                          $q->where('codigo_prenda', 'like', "%{$busqueda}%")
                            ->orWhere('descripcion', 'like', "%{$busqueda}%")
                            ->orWhere('marca', 'like', "%{$busqueda}%")
                            ->orWhere('modelo', 'like', "%{$busqueda}%")
                            ->orWhere('serie', 'like', "%{$busqueda}%");
                      });
                });
            }

            if ($request->has('estado') && $request->estado !== '' && $request->estado !== 'todos') {
                $query->where('estado', $request->estado);
            }

            if ($request->has('monto_min') && $request->monto_min !== '') {
                $query->where('monto_aprobado', '>=', $request->monto_min);
            }

            if ($request->has('monto_max') && $request->monto_max !== '') {
                $query->where('monto_aprobado', '<=', $request->monto_max);
            }

            if ($request->has('fecha_desde') && $request->fecha_desde !== '') {
                $query->where('fecha_solicitud', '>=', $request->fecha_desde);
            }

            if ($request->has('fecha_hasta') && $request->fecha_hasta !== '') {
                $query->where('fecha_solicitud', '<=', $request->fecha_hasta);
            }

            if ($request->has('fecha_vencimiento_desde') && $request->fecha_vencimiento_desde !== '') {
                $query->whereDate('fecha_vencimiento', '>=', $request->fecha_vencimiento_desde);
            }

            if ($request->has('fecha_vencimiento_hasta') && $request->fecha_vencimiento_hasta !== '') {
                $query->whereDate('fecha_vencimiento', '<=', $request->fecha_vencimiento_hasta);
            }

            if ($request->has('sucursal_id') && $request->sucursal_id !== '' && $request->sucursal_id !== 'todos') {
                $query->where('sucursal_id', $request->sucursal_id);
            }

            if ($request->has('cliente_id') && $request->cliente_id !== '') {
                $query->where('cliente_id', $request->cliente_id);
            }

            // Ordenamiento: Por defecto del más reciente al más antiguo (id desc)
            $orderBy = $request->get('order_by', 'id');
            $orderDir = $request->get('order_dir', 'desc');
            $allowedOrderFields = ['id', 'fecha_solicitud', 'fecha_vencimiento', 'monto_aprobado', 'estado', 'numero_credito', 'created_at'];

            if (in_array($orderBy, $allowedOrderFields)) {
                $query->orderBy($orderBy, $orderDir === 'asc' ? 'asc' : 'desc');
            } else {
                // Orden por defecto: más reciente primero
                $query->orderBy('id', 'desc');
            }

            // Paginación optimizada con chunks (mínimo 10, máximo 100)
            $perPage = (int) $request->get('per_page', 10);
            $perPage = max(10, min(100, $perPage)); // Asegurar rango 10-100
            $page = (int) $request->get('page', 1);

            // Usar cursor pagination para mejor performance en datasets grandes
            $useCursor = $request->get('use_cursor', false);

            if ($useCursor && $request->has('cursor')) {
                // Cursor pagination - más eficiente para datasets grandes
                $cursor = $request->get('cursor');
                $creditos = $query
                    ->where('id', '>', $cursor)
                    ->take($perPage)
                    ->get();

                $nextCursor = $creditos->last()?->id;
                $hasMore = $creditos->count() === $perPage;

                return response()->json([
                    'success' => true,
                    'data' => $creditos->map(function ($credito) {
                        return $this->formatCreditoList($credito);
                    }),
                    'cursor' => [
                        'next' => $hasMore ? $nextCursor : null,
                        'has_more' => $hasMore,
                        'per_page' => $perPage,
                    ],
                ], 200, [], JSON_UNESCAPED_UNICODE);
            }

            // Paginación tradicional mejorada con lazy loading para datasets grandes
            $totalFiltrado = (clone $query)->count();

            // Si hay muchos registros (>1000), usar lazy loading
            if ($totalFiltrado > 1000) {
                $creditos = $query
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->lazy(100) // Carga en chunks de 100
                    ->map(function ($credito) {
                        return $this->formatCreditoList($credito);
                    })
                    ->values();
            } else {
                $creditos = $query
                    ->skip(($page - 1) * $perPage)
                    ->take($perPage)
                    ->get()
                    ->map(function ($credito) {
                        return $this->formatCreditoList($credito);
                    });
            }

            return response()->json([
                'success' => true,
                'data' => $creditos,
                'pagination' => [
                    'total' => $totalFiltrado,
                    'per_page' => $perPage,
                    'current_page' => $page,
                    'last_page' => ceil($totalFiltrado / $perPage),
                    'from' => (($page - 1) * $perPage) + 1,
                    'to' => min($page * $perPage, $totalFiltrado),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error en CreditoPrendarioController@index', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al cargar créditos: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Obtener estadísticas de créditos prendarios
     */
    public function getEstadisticas(): JsonResponse
    {
        try {
            // OPTIMIZACIÓN: Una sola consulta con CASE para todas las estadísticas
            $statsRaw = CreditoPrendario::selectRaw('
                COUNT(*) as total,
                SUM(CASE WHEN estado = "solicitado" THEN 1 ELSE 0 END) as solicitados,
                SUM(CASE WHEN estado = "en_analisis" THEN 1 ELSE 0 END) as en_analisis,
                SUM(CASE WHEN estado = "aprobado" THEN 1 ELSE 0 END) as aprobados,
                SUM(CASE WHEN estado = "vigente" THEN 1 ELSE 0 END) as vigentes,
                SUM(CASE WHEN estado = "vencido" THEN 1 ELSE 0 END) as vencidos,
                SUM(CASE WHEN estado = "en_mora" THEN 1 ELSE 0 END) as en_mora,
                SUM(CASE WHEN estado = "pagado" THEN 1 ELSE 0 END) as pagados,
                SUM(CASE WHEN estado = "cancelado" THEN 1 ELSE 0 END) as cancelados,
                SUM(CASE WHEN estado IN ("vigente", "vencido", "en_mora", "pagado") THEN monto_desembolsado ELSE 0 END) as monto_total_prestado,
                SUM(CASE WHEN estado IN ("vigente", "vencido", "en_mora") THEN capital_pendiente ELSE 0 END) as monto_capital_pendiente,
                SUM(CASE WHEN estado IN ("vigente", "vencido", "en_mora") THEN (interes_generado - interes_pagado) ELSE 0 END) as monto_interes_pendiente,
                SUM(CASE WHEN estado IN ("vigente", "vencido", "en_mora") THEN (mora_generada - mora_pagada) ELSE 0 END) as monto_mora_pendiente
            ')
            ->first();

            $stats = [
                'total' => (int) $statsRaw->total,
                'solicitados' => (int) $statsRaw->solicitados,
                'en_analisis' => (int) $statsRaw->en_analisis,
                'aprobados' => (int) $statsRaw->aprobados,
                'vigentes' => (int) $statsRaw->vigentes,
                'vencidos' => (int) $statsRaw->vencidos,
                'en_mora' => (int) $statsRaw->en_mora,
                'pagados' => (int) $statsRaw->pagados,
                'cancelados' => (int) $statsRaw->cancelados,
                'monto_total_prestado' => (float) $statsRaw->monto_total_prestado,
                'monto_capital_pendiente' => (float) $statsRaw->monto_capital_pendiente,
                'monto_interes_pendiente' => (float) $statsRaw->monto_interes_pendiente,
                'monto_mora_pendiente' => (float) $statsRaw->monto_mora_pendiente,
            ];

            return response()->json([
                'success' => true,
                'data' => $stats
            ]);
        } catch (\Exception $e) {
            Log::error('Error en CreditoPrendarioController@getEstadisticas', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al obtener estadísticas: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Crear un nuevo crédito prendario
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cliente_id' => 'required|exists:clientes,id',
            'sucursal_id' => 'required|exists:sucursales,id',
            'monto_solicitado' => 'required|numeric|min:0',
            'monto_aprobado' => 'nullable|numeric|min:0',
            'valor_tasacion' => 'nullable|numeric|min:0',
            'tasa_interes' => 'nullable|numeric|gt:0',
            'porcentaje_descuento_interes' => 'nullable|numeric|min:0|max:100',
            'descuento_interes_motivo' => 'nullable|string|max:255',
            'tasa_mora' => 'nullable|numeric|min:0',
            'tipo_mora' => 'nullable|in:porcentaje,monto_fijo',
            'mora_monto_fijo' => 'nullable|numeric|min:0',
            'tipo_interes' => 'nullable|in:semanal,quincenal,mensual',
            'metodo_calculo' => 'nullable|in:francesa,flat',
            'afecta_interes_mensual' => 'nullable|boolean',
            'permite_pago_capital_diferente' => 'nullable|boolean',
            'plazo_dias' => 'nullable|integer|min:1',
            'dias_gracia' => 'nullable|integer|min:0',
            'numero_cuotas' => 'nullable|integer|min:1',
            'monto_cuota' => 'nullable|numeric|min:0',
            'fecha_desembolso' => 'nullable|date',
            'fecha_primer_pago' => 'nullable|date',
            'observaciones' => 'nullable|string|max:1000',
            'tasador_id' => 'nullable|exists:users,id',
            'plan_interes_id' => 'nullable|exists:planes_interes_categoria,id',
            // Códigos pre-reservados del wizard
            'numero_credito' => 'nullable|string|max:30',
            'codigo_prenda' => 'nullable|string|max:50',
            'session_token' => 'nullable|string|max:100',
            // Gastos adicionales
            'gas_ids' => 'nullable|array',
            'gas_ids.*' => 'integer|exists:gastos,id_gasto',
            'forma_desembolso' => 'nullable|in:efectivo,transferencia,cheque,deposito_bancario,mixto',
            'referencia_desembolso' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|max:255',
            'medios' => 'nullable|array|min:1',
            'medios.*.medio' => 'required_with:medios|in:EFECTIVO,CHEQUE,TRANSFERENCIA,efectivo,cheque,transferencia',
            'medios.*.monto' => 'required_with:medios|numeric|min:0.01',
            'medios.*.cuenta_bancaria_id' => 'nullable|integer',
            'medios.*.banco_id' => 'nullable|integer',
            'medios.*.referencia' => 'nullable|string|max:80',
            'medios.*.beneficiario' => 'nullable|string|max:180',
            'medios.*.fecha_transferencia' => 'nullable|date',
            'medios.*.cuenta_destino_cliente' => 'nullable|string|max:80',
            'medios.*.es_no_negociable' => 'nullable|boolean',
            'prendas' => 'required|array|min:1',
            'prendas.*.categoria_producto_id' => 'required|exists:categoria_productos,id',
            'prendas.*.descripcion_general' => 'required|string|max:500',
            'prendas.*.marca' => 'nullable|string|max:100',
            'prendas.*.modelo' => 'nullable|string|max:100',
            'prendas.*.numero_serie' => 'nullable|string|max:100',
            'prendas.*.condicion_fisica' => 'nullable|in:excelente,muy_buena,buena,bueno,regular,deteriorado,mala',
            'prendas.*.fotos' => 'nullable|array',
            'prendas.*.datos_adicionales' => 'nullable|array',
            'prendas.*.valor_tasacion' => 'nullable|numeric|min:0',
            'prendas.*.valor_prestamo' => 'nullable|numeric|min:0',
            'prendas.*.porcentaje_prestamo' => 'nullable|numeric|min:0|max:100',
            'prendas.*.valor_estimado_cliente' => 'nullable|numeric|min:0',
        ], [
            'cliente_id.required' => 'El ID del cliente es requerido',
            'cliente_id.exists' => 'El cliente no existe en la base de datos',
            'sucursal_id.required' => 'El ID de la sucursal es requerido',
            'sucursal_id.exists' => 'La sucursal no existe en la base de datos',
            'monto_solicitado.required' => 'El monto solicitado es requerido',
            'monto_solicitado.numeric' => 'El monto debe ser un número',
            'monto_solicitado.min' => 'El monto debe ser mayor o igual a 0',
            'prendas.required' => 'Debe incluir al menos una prenda',
            'prendas.array' => 'Las prendas deben ser un array',
            'prendas.min' => 'Debe incluir al menos una prenda',
            'prendas.*.categoria_producto_id.required' => 'La categoría de la prenda es requerida',
            'prendas.*.categoria_producto_id.exists' => 'La categoría de producto no existe',
            'prendas.*.descripcion_general.required' => 'La descripción de la prenda es requerida',
            'prendas.*.descripcion_general.string' => 'La descripción debe ser texto',
            'prendas.*.descripcion_general.max' => 'La descripción no puede exceder 500 caracteres',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Multi-garantía: si cada prenda trae valor_prestamo, el desembolso debe cuadrar con la suma
            $sumaPrestamosPrenda = collect($request->prendas)
                ->sum(fn ($p) => (float) ($p['valor_prestamo'] ?? 0));
            $prendasConMonto = collect($request->prendas)
                ->filter(fn ($p) => isset($p['valor_prestamo']) && (float) $p['valor_prestamo'] > 0)
                ->count();

            if ($prendasConMonto > 1 && $sumaPrestamosPrenda > 0) {
                $montoCredito = (float) ($request->monto_aprobado ?? $request->monto_solicitado ?? 0);
                if (abs($montoCredito - $sumaPrestamosPrenda) > 0.05) {
                    return response()->json([
                        'success' => false,
                        'message' => 'El monto del crédito debe ser igual a la suma de los montos prestados por prenda (Q'
                            . number_format($sumaPrestamosPrenda, 2) . ').',
                        'errors' => [
                            'monto_aprobado' => [
                                'Suma de garantías: Q' . number_format($sumaPrestamosPrenda, 2)
                                    . ' vs monto crédito: Q' . number_format($montoCredito, 2),
                            ],
                        ],
                    ], 422);
                }
            }

            // VALIDACIÓN: Verificar que las prendas no estén en estado "en_venta"
            // Una prenda en venta no puede ser empeñada
            foreach ($request->prendas as $prendaData) {
                // Esta validación solo aplica si se está intentando crear con una prenda existente
                // (normalmente se crean prendas nuevas, pero por si acaso)
                if (isset($prendaData['id'])) {
                    $prendaExistente = Prenda::find($prendaData['id']);
                    if ($prendaExistente && $prendaExistente->estado === 'en_venta') {
                        DB::rollBack();
                        return response()->json([
                            'success' => false,
                            'message' => 'No se puede crear un crédito con prendas en estado "en venta". La prenda debe cambiarse a otro estado primero.',
                            'errors' => ['prenda' => ['La prenda está en venta y no puede ser empeñada']]
                        ], 422);
                    }
                }
            }

            // Usar código pre-reservado si se proporciona, sino generar uno nuevo
            $numeroCredito = $request->numero_credito;

            if (!$numeroCredito) {
                $sucursalId = $request->sucursal_id ?? 1;
                $numeroCredito = \App\Models\CodigoPrereservado::generarCodigoCredito((int) $sucursalId);
            }

            // Calcular fecha de vencimiento si hay plazo
            $fechaVencimiento = null;
            if ($request->plazo_dias) {
                $fechaVencimiento = now()->addDays($request->plazo_dias);
            }

            // Calcular monto de cuota si hay número de cuotas
            $montoCuota = null;
            if ($request->monto_aprobado && $request->numero_cuotas && $request->numero_cuotas > 0) {
                $montoCuota = $request->monto_aprobado / $request->numero_cuotas;
            }

            // Obtener parámetros de la categoría y plan si no se proporcionan
            $categoriaId = $request->prendas[0]['categoria_producto_id'] ?? null;
            $categoria = null;
            if ($categoriaId) {
                $categoria = \App\Models\CategoriaProducto::find($categoriaId);
            }
            $plan = null;
            if ($request->plan_interes_id) {
                $plan = \App\Models\PlanInteresCategoria::find($request->plan_interes_id);
            }
            $user = Auth::user();
            $tasaInteresPlanOCat = (float) ($plan?->tasa_interes ?? $categoria?->tasa_interes_default ?? 0);

            if ($request->filled('tasa_interes') && (float) $request->tasa_interes <= 0) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'La tasa de interés debe ser mayor a 0',
                    'errors' => [
                        'tasa_interes' => ['La tasa de interés debe ser mayor a 0']
                    ]
                ], 422);
            }

            if ($user && $user->hasPermission('creditos', 'editar_tasa_interes')) {
                $tasaInteresFinal = $request->filled('tasa_interes')
                    ? (float) $request->tasa_interes
                    : $tasaInteresPlanOCat;
            } else {
                $tasaInteresFinal = $tasaInteresPlanOCat;
            }

            // Fallback de seguridad: si no hubo parametrización aplicable pero el request trae tasa,
            // usarla para no generar planes con interés en cero por omisión de plan/categoría.
            if ($tasaInteresFinal <= 0 && $request->filled('tasa_interes')) {
                $tasaInteresFinal = (float) $request->tasa_interes;
            }

            if ($tasaInteresFinal <= 0) {
                $tasaInteresFinal = 15.0;
            }

            if ($user && $user->hasPermission('creditos', 'editar_mora')) {
                $tasaMora = $request->tasa_mora ?? $plan?->tasa_moratorios ?? $categoria?->tasa_mora_default ?? 0;
                $tipoMora = $request->tipo_mora ?? $plan?->tipo_mora ?? $categoria?->tipo_mora_default ?? 'porcentaje';
                $moraMontoFijo = $request->mora_monto_fijo ?? $plan?->mora_monto_fijo ?? $categoria?->mora_monto_fijo_default ?? null;
            } else {
                $tasaMora = $plan?->tasa_moratorios ?? $categoria?->tasa_mora_default ?? 0;
                $tipoMora = $plan?->tipo_mora ?? $categoria?->tipo_mora_default ?? 'porcentaje';
                $moraMontoFijo = $plan?->mora_monto_fijo ?? $categoria?->mora_monto_fijo_default ?? null;
            }

            $mediosRequest = $request->input('medios');
            $usaDesembolsoPorMedios = is_array($mediosRequest) && count($mediosRequest) > 0;
            $formaPedida = strtolower((string) ($request->forma_desembolso ?? 'efectivo'));
            if (!$usaDesembolsoPorMedios && in_array($formaPedida, ['cheque', 'transferencia', 'mixto', 'deposito_bancario'], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Indica los medios de desembolso (efectivo, cheque o transferencia) antes de confirmar el empeño.',
                ], 422);
            }

            // Crear crédito prendario con todos los campos
            $datosCredito = [
                'numero_credito' => $numeroCredito,
                'cliente_id' => $request->cliente_id,
                'sucursal_id' => $request->sucursal_id,
                'plan_interes_id' => $request->plan_interes_id ?? null,
                'tasador_id' => $request->tasador_id ?? Auth::id(),
                'monto_solicitado' => $request->monto_solicitado,
                'monto_aprobado' => $request->monto_aprobado ?? $request->monto_solicitado,
                'valor_tasacion' => $request->valor_tasacion,
                'tasa_interes' => $tasaInteresFinal,
                'porcentaje_descuento_interes' => (float) ($request->porcentaje_descuento_interes ?? 0),
                'descuento_interes_motivo' => $request->descuento_interes_motivo ?? null,
                'tasa_mora' => $tasaMora,
                'tipo_mora' => $tipoMora,
                'mora_monto_fijo' => $moraMontoFijo,
                'tipo_interes' => $request->tipo_interes ?? 'mensual',
                'metodo_calculo' => 'flat', // Siempre 'flat' para créditos prendarios
                'afecta_interes_mensual' => $request->afecta_interes_mensual ?? ($categoria?->afecta_interes_mensual ?? false),
                'permite_pago_capital_diferente' => $request->permite_pago_capital_diferente ?? ($categoria?->permite_pago_capital_diferente ?? false),
                'plazo_dias' => $request->plazo_dias,
                'dias_gracia' => $request->dias_gracia ?? 0,
                'numero_cuotas' => $request->numero_cuotas ?? 1,
                'monto_cuota' => $montoCuota,
                'fecha_desembolso' => $request->fecha_desembolso ? Carbon::parse($request->fecha_desembolso) : null,
                'observaciones' => $request->observaciones,
                // Efectivo simple: vigente y desembolsado al crear, igual que antes.
                // Cheque, transferencia o mixto: aprobado; el motor mixto desembolsa antes del commit.
                'estado' => $usaDesembolsoPorMedios ? 'aprobado' : 'vigente',
                'fecha_solicitud' => now(),
                'fecha_aprobacion' => now(),
                'fecha_desembolso' => $usaDesembolsoPorMedios
                    ? null
                    : ($request->fecha_desembolso ? Carbon::parse($request->fecha_desembolso) : now()),
                'monto_desembolsado' => $usaDesembolsoPorMedios
                    ? 0
                    : ($request->monto_aprobado ?? $request->monto_solicitado),
                'fecha_vencimiento' => $fechaVencimiento,
                // Inicializar campos de capital e intereses
                'capital_pendiente' => $request->monto_aprobado ?? $request->monto_solicitado,
                'capital_pagado' => 0,
                'interes_generado' => 0,
                'interes_pagado' => 0,
                'mora_generada' => 0,
                'mora_pagada' => 0,
            ];

            // Agregar fecha_primer_pago solo si la columna existe en la base de datos
            // Esto permite que el código funcione antes de ejecutar la migración
            if ($request->fecha_primer_pago) {
                try {
                    // Verificar si la columna existe consultando el esquema
                    $columnExists = DB::select("SHOW COLUMNS FROM `creditos_prendarios` LIKE 'fecha_primer_pago'");
                    if (!empty($columnExists)) {
                        $datosCredito['fecha_primer_pago'] = Carbon::parse($request->fecha_primer_pago);
                        Log::info('fecha_primer_pago agregada al crédito', [
                            'fecha_primer_pago' => $request->fecha_primer_pago,
                            'parseada' => $datosCredito['fecha_primer_pago']->format('Y-m-d'),
                        ]);
                    } else {
                        Log::warning('Columna fecha_primer_pago NO existe en la tabla');
                    }
                } catch (\Exception $e) {
                    // Si hay error al verificar, simplemente no agregamos el campo
                    Log::warning('No se pudo verificar columna fecha_primer_pago: ' . $e->getMessage());
                }
            } else {
                Log::info('No se recibió fecha_primer_pago en el request', [
                    'fecha_desembolso' => $request->fecha_desembolso,
                    'tiene_fecha_primer_pago' => $request->has('fecha_primer_pago'),
                    'valor' => $request->input('fecha_primer_pago'),
                ]);
            }

            $creditoSnapshotMotor = null;
            if (!$usaDesembolsoPorMedios && isset($plan)) {
                $creditoSnapshotMotor = app(CreditEngineResolver::class)->construirSnapshotParaDesembolso($plan);
                if ($creditoSnapshotMotor !== null) {
                    $datosCredito['reglas_calculo_json'] = $creditoSnapshotMotor;
                }
            }

            $credito = CreditoPrendario::create($datosCredito);

            // Generar código único de prenda (una vez para todas las prendas)
            $ultimaPrenda = Prenda::withTrashed()
                ->whereNotNull('codigo_prenda')
                ->orderBy('id', 'desc')
                ->first();

            $numeroPrendaBase = 1;
            if ($ultimaPrenda && $ultimaPrenda->codigo_prenda) {
                // Extraer número del formato PRN-XXXXXX
                $ultimoNumero = (int) substr($ultimaPrenda->codigo_prenda, 4);
                $numeroPrendaBase = $ultimoNumero;
            }

            // Crear prendas y tasaciones
            $primeraPrendaId = null;
            foreach ($request->prendas as $index => $prendaData) {
                // Usar código pre-reservado para la primera prenda si se proporciona
                $codigoPrenda = null;
                if ($index === 0 && $request->codigo_prenda) {
                    $codigoPrenda = $request->codigo_prenda;
                } else {
                    $numeroPrenda = $numeroPrendaBase + $index + 1;
                    $codigoPrenda = 'PRN-' . str_pad($numeroPrenda, 6, '0', STR_PAD_LEFT);
                }

                // Mapear condición física del frontend al formato de BD
                // Frontend: excelente, bueno, regular, deteriorado
                // BD: excelente, muy_buena, buena, regular, mala
                $condicionMap = [
                    'excelente' => 'excelente',
                    'muy_buena' => 'muy_buena',
                    'muy_bueno' => 'muy_buena',  // Mapeo masculino->femenino
                    'bueno' => 'buena',  // Mapeo masculino->femenino
                    'buena' => 'buena',
                    'regular' => 'regular',
                    'deteriorado' => 'mala',
                    'deteriorada' => 'mala',
                    'mala' => 'mala',
                    'malo' => 'mala'
                ];

                $condicionFisica = $prendaData['condicion_fisica'] ?? 'bueno';
                $condicion = $condicionMap[$condicionFisica] ?? 'buena';

                // Validar que fotos sea un array válido
                $fotos = [];
                if (isset($prendaData['fotos'])) {
                    if (is_array($prendaData['fotos'])) {
                        $fotos = $prendaData['fotos'];
                    } elseif (is_string($prendaData['fotos'])) {
                        // Intentar decodificar si es JSON string
                        $decoded = json_decode($prendaData['fotos'], true);
                        $fotos = is_array($decoded) ? $decoded : [];
                    }
                }

                $prenda = Prenda::create([
                    'credito_prendario_id' => $credito->id,
                    'categoria_producto_id' => $prendaData['categoria_producto_id'],
                    'codigo_prenda' => $codigoPrenda,
                    'descripcion' => $prendaData['descripcion_general'],
                    'marca' => $prendaData['marca'] ?? null,
                    'modelo' => $prendaData['modelo'] ?? null,
                    'serie' => $prendaData['numero_serie'] ?? null,
                    'condicion' => $condicion,
                    'fotos' => $fotos,
                    'estado' => 'en_custodia',
                    'fecha_ingreso' => now(),
                    // Valores de tasación
                    'valor_estimado_cliente' => $prendaData['valor_estimado_cliente'] ?? null,
                    'valor_tasacion' => $prendaData['valor_tasacion'] ?? $request->valor_tasacion,
                    'valor_prestamo' => $prendaData['valor_prestamo'] ?? $request->monto_aprobado,
                    'porcentaje_prestamo' => $prendaData['porcentaje_prestamo'] ?? null,
                    // Datos adicionales dinámicos según la categoría
                    'datos_adicionales' => $prendaData['datos_adicionales'] ?? null,
                ]);

                // Guardar datos adicionales en tabla normalizada (EAV)
                if (!empty($prendaData['datos_adicionales']) && is_array($prendaData['datos_adicionales'])) {
                    $orden = 0;
                    foreach ($prendaData['datos_adicionales'] as $campoNombre => $campoValor) {
                        if ($campoValor !== null && $campoValor !== '') {
                            // Determinar el tipo de campo basado en el valor
                            $campoTipo = 'text';
                            if (is_numeric($campoValor)) {
                                $campoTipo = 'number';
                            } elseif (is_bool($campoValor)) {
                                $campoTipo = 'checkbox';
                            }

                            // Crear etiqueta legible desde el nombre del campo (snake_case a Title Case)
                            $campoLabel = ucwords(str_replace('_', ' ', $campoNombre));

                            PrendaDatoAdicional::create([
                                'prenda_id' => $prenda->id,
                                'campo_nombre' => $campoNombre,
                                'campo_valor' => is_array($campoValor) ? json_encode($campoValor) : (string) $campoValor,
                                'campo_tipo' => $campoTipo,
                                'campo_label' => $campoLabel,
                                'orden' => $orden++,
                            ]);
                        }
                    }
                }

                // Guardar imágenes en tabla normalizada
                if (!empty($fotos) && is_array($fotos)) {
                    foreach ($fotos as $ordenFoto => $foto) {
                        $tipoImagen = 'general';
                        $base64Data = null;
                        $urlExterna = null;

                        // Determinar si es base64 o URL
                        if (is_string($foto)) {
                            if (strpos($foto, 'data:image') === 0) {
                                $base64Data = $foto;
                            } else {
                                $urlExterna = $foto;
                            }
                        } elseif (is_array($foto)) {
                            $base64Data = $foto['data'] ?? $foto['base64'] ?? null;
                            $urlExterna = $foto['url'] ?? null;
                            $tipoImagen = $foto['tipo'] ?? $foto['tipo_imagen'] ?? 'general';
                        }

                        if ($base64Data) {
                            // Guardar imagen desde base64
                            PrendaImagen::crearDesdeBase64(
                                $prenda->id,
                                $base64Data,
                                $tipoImagen,
                                Auth::id(),
                                $ordenFoto
                            );
                        } elseif ($urlExterna) {
                            // Guardar referencia a URL externa
                            PrendaImagen::create([
                                'prenda_id' => $prenda->id,
                                'nombre_archivo' => basename(parse_url($urlExterna, PHP_URL_PATH) ?: 'imagen_' . $ordenFoto),
                                'ruta_almacenamiento' => $urlExterna,
                                'url_publica' => $urlExterna,
                                'tipo_imagen' => $tipoImagen,
                                'es_principal' => $ordenFoto === 0,
                                'orden' => $ordenFoto,
                                'subida_por' => Auth::id(),
                            ]);
                        }
                    }
                }

                if ($index === 0) {
                    $primeraPrendaId = $prenda->id;
                }
            }

            // Crear registro de tasación si se proporcionaron datos
            if ($request->has('tasacion') && !empty($request->tasacion) && $primeraPrendaId) {
                $tasacionData = $request->tasacion;

                // Generar número de tasación
                $ultimaTasacion = Tasacion::withTrashed()
                    ->whereNotNull('numero_tasacion')
                    ->orderBy('id', 'desc')
                    ->first();

                $numeroTasacion = 1;
                if ($ultimaTasacion && $ultimaTasacion->numero_tasacion) {
                    $ultimoNumero = (int) substr($ultimaTasacion->numero_tasacion, 4);
                    $numeroTasacion = $ultimoNumero + 1;
                }

                $numeroTasacion = 'TAS-' . str_pad($numeroTasacion, 6, '0', STR_PAD_LEFT);

                // Preparar referencias de mercado si existen factores aplicados
                $referenciasMercado = [];
                if (isset($tasacionData['factores_aplicados'])) {
                    $factores = is_string($tasacionData['factores_aplicados'])
                        ? json_decode($tasacionData['factores_aplicados'], true)
                        : $tasacionData['factores_aplicados'];

                    if (is_array($factores)) {
                        $referenciasMercado = [
                            'porcentaje_base' => $tasacionData['porcentaje_base'] ?? null,
                            'antiguedad' => $tasacionData['antiguedad'] ?? null,
                            'demanda_local' => $tasacionData['demanda_local'] ?? null,
                            'riesgo_almacenamiento' => $tasacionData['riesgo_almacenamiento'] ?? null,
                            'dificultad_reventa' => $tasacionData['dificultad_reventa'] ?? null,
                            'ajuste_manual' => $tasacionData['ajuste_manual'] ?? null,
                            'factores' => $factores
                        ];
                    }
                }

                $valorMercado = $tasacionData['valor_mercado'] ?? $tasacionData['valor_comercial'] ?? null;
                $valorComercial = $tasacionData['valor_comercial']
                    ?? $tasacionData['valor_final_asignado']
                    ?? $valorMercado;
                $valorLiquidacion = $tasacionData['valor_liquidacion']
                    ?? $valorComercial
                    ?? $valorMercado;
                $valorFinal = $tasacionData['valor_final_asignado']
                    ?? $valorComercial
                    ?? $valorMercado;

                Tasacion::create([
                    'prenda_id' => $primeraPrendaId,
                    'tasador_id' => $request->tasador_id ?? Auth::id(),
                    'credito_prendario_id' => $credito->id,
                    'numero_tasacion' => $numeroTasacion,
                    'fecha_tasacion' => now(),
                    'valor_mercado' => $valorMercado,
                    'valor_comercial' => $valorComercial,
                    'valor_liquidacion' => $valorLiquidacion,
                    'valor_final_asignado' => $valorFinal,
                    'condicion_fisica' => $condicion,  // Usar el valor mapeado correctamente
                    'antiguedad_estimada' => $tasacionData['antiguedad'] ?? null,
                    'metodo_tasacion' => $this->mapearMetodoTasacion($tasacionData['metodo_valuacion'] ?? 'comparativo'),
                    'observaciones' => $tasacionData['observaciones'] ?? null,
                    'referencias_mercado' => $referenciasMercado,
                    'fotos_tasacion' => $tasacionData['fotos_tasacion'] ?? [],
                    'estado' => 'aprobada',
                    'aprobado_por' => Auth::id(),
                    'fecha_aprobacion' => now(),
                ]);
            }

            // Generar plan de pagos automáticamente
            // Pasar fecha_primer_pago del request directamente para asegurar que se use
            if ($credito->numero_cuotas && $credito->numero_cuotas > 0 && $credito->monto_aprobado) {
                $fechaPrimerPagoRequest = $request->fecha_primer_pago ? Carbon::parse($request->fecha_primer_pago) : null;
                $this->generarPlanPagos($credito, $fechaPrimerPagoRequest);
            }

            // Marcar códigos pre-reservados como usados si se proporcionó session_token
            if ($request->session_token) {
                try {
                    CodigoPrereservado::where('session_token', $request->session_token)
                        ->where('estado', 'reservado')
                        ->update([
                            'estado' => 'usado'
                        ]);
                } catch (\Exception $e) {
                    // Log del error pero no fallar la transacción
                    Log::warning('Error al marcar códigos como usados: ' . $e->getMessage());
                }
            }

            // ========================================
            // SINCRONIZAR GASTOS ADICIONALES (SI SE ENVIARON)
            // ========================================
            if ($request->has('gas_ids') && is_array($request->gas_ids) && count($request->gas_ids) > 0) {
                try {
                    // sincronizarGastos ya prorratea Otros en el plan de pagos
                    $gastosService = app(\App\Services\GastosService::class);
                    $gastosService->sincronizarGastos($credito, $request->gas_ids);

                    Log::info('Gastos asociados y prorrateados en plan', [
                        'credito_id' => $credito->id,
                        'gas_ids' => $request->gas_ids,
                    ]);
                } catch (\Exception $gastoEx) {
                    // Log pero no fallar la transacción si hay error con gastos
                    Log::warning('Error al sincronizar gastos: ' . $gastoEx->getMessage());
                }
            }

            // ========================================
            // REGISTRAR DESEMBOLSO EN CAJA (EGRESO)
            // ========================================
            // Solo si el desembolso es en efectivo y hay caja abierta.
            // Si llegaron medios, el motor mixto registra caja, bancos y la póliza.
            $formaDesembolso = $request->forma_desembolso ?? 'efectivo';
            if ($usaDesembolsoPorMedios) {
                try {
                    $credito->load('cliente');
                    $mixtoService = app(\App\Services\Operativos\DesembolsoMixtoService::class);
                    $resultadoMixto = $mixtoService->ejecutar($credito, [
                        'medios' => $mediosRequest,
                        'fecha' => $request->fecha_desembolso
                            ? Carbon::parse($request->fecha_desembolso)->toDateString()
                            : now()->toDateString(),
                        'idempotency_key' => (string) ($request->idempotency_key ?? ''),
                        'referencia_desembolso' => $request->referencia_desembolso,
                    ], Auth::id());

                    if (!empty($resultadoMixto['idempotente'])) {
                        DB::rollBack();

                        return response()->json([
                            'success' => false,
                            'message' => 'La clave de este desembolso ya fue usada. Vuelve a confirmar el empeño.',
                        ], 422);
                    }

                    $credito = $resultadoMixto['credito'] ?? $credito->fresh();
                    $formaDesembolso = $credito->forma_desembolso ?? $formaDesembolso;
                } catch (\Illuminate\Database\QueryException $desembolsoSql) {
                    throw $desembolsoSql;
                } catch (\InvalidArgumentException | \RuntimeException $desembolsoEx) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => $desembolsoEx->getMessage(),
                    ], 422);
                }
            } elseif ($formaDesembolso === 'efectivo') {
                $montoDesembolso = $credito->monto_aprobado ?? $credito->monto_solicitado;
                $clienteNombre = null;
                if ($credito->cliente) {
                    $clienteNombre = $credito->cliente->nombres . ' ' . $credito->cliente->apellidos;
                }

                // 🔒 REQUERIR CAJA ABIERTA para desembolso en efectivo (422 con mensaje claro; no usar excepción genérica que en prod ocultaba el detalle)
                if (!CajaService::tieneCajaAbierta()) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Debe tener una caja abierta para realizar desembolsos en efectivo. Vaya a Caja → Aperturar Caja.',
                    ], 422);
                }
                CajaService::registrarDesembolso(
                    $montoDesembolso,
                    $credito->numero_credito,
                    $clienteNombre,
                    $formaDesembolso
                );
            }

            DB::commit();

            // Registrar asiento contable automático del desembolso al crear crédito vigente.
            // El desembolso por medios ya dejó su póliza dentro de la transacción.
            try {
                $montoContable = (float) ($credito->monto_aprobado ?? $credito->monto_solicitado ?? 0);
                if (!$usaDesembolsoPorMedios && $montoContable > 0) {
                    $this->contabilidadService->registrarAsiento('credito_desembolso', [
                        'sucursal_id' => $credito->sucursal_id,
                        'usuario_id' => Auth::id() ?? $credito->cajero_id,
                        'monto' => $montoContable,
                        'monto_capital' => $montoContable,
                        'monto_desembolsado' => $montoContable,
                        'forma_desembolso' => $formaDesembolso,
                        'credito_prendario_id' => $credito->id,
                        'numero_documento' => $credito->numero_credito,
                        'glosa' => "Desembolso crédito #{$credito->numero_credito} - " . ($credito->cliente->nombres ?? ''),
                        'fecha_documento' => $credito->fecha_desembolso ?? now(),
                        'fecha_contabilizacion' => now()->toDateString(),
                    ]);
                }
            } catch (\Exception $contError) {
                Log::warning('Error al registrar asiento contable al crear crédito: ' . $contError->getMessage());
            }

            try {
                $creditoFormateado = $this->formatCredito(
                    $credito->fresh(['cliente', 'sucursal', 'prendas.categoriaProducto', 'planPagos', 'gastos'])
                );
            } catch (\Throwable $formatEx) {
                // El crédito ya quedó persistido; no reportar fallo de formateo como error de creación.
                Log::warning('Crédito creado pero falló el formateo de respuesta', [
                    'credito_id' => $credito->id,
                    'numero_credito' => $credito->numero_credito,
                    'error' => $formatEx->getMessage(),
                ]);
                $creditoFormateado = [
                    'id' => (string) $credito->id,
                    'numero_credito' => $credito->numero_credito,
                    'estado' => $credito->estado,
                    'monto_aprobado' => (float) $credito->monto_aprobado,
                ];
            }

            return response()->json([
                'success' => true,
                'message' => 'Crédito prendario creado exitosamente',
                'data' => $creditoFormateado,
            ], 201);

        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();

            // Detectar errores específicos de SQL para devolver mensajes más claros
            $errorMessage = 'Error al crear el crédito prendario';

            // Error ENUM: Data truncated
            if (strpos($e->getMessage(), '1265') !== false || strpos($e->getMessage(), 'Data truncated') !== false) {
                if (strpos($e->getMessage(), 'condicion_fisica') !== false) {
                    $errorMessage = 'Valor inválido para condición física. Valores permitidos: excelente, muy_buena, buena, regular, mala';
                } else {
                    // Intentar extraer el nombre de la columna del mensaje de error
                    preg_match("/for column '([^']+)'/", $e->getMessage(), $matches);
                    $columna = $matches[1] ?? 'campo';
                    $errorMessage = "Valor inválido para el campo '{$columna}'";
                }
            }
            // Error de clave duplicada
            else if (strpos($e->getMessage(), '1062') !== false || strpos($e->getMessage(), 'Duplicate entry') !== false) {
                $errorMessage = 'Ya existe un registro con estos datos';
            }
            // Error de clave foránea
            else if (strpos($e->getMessage(), '1452') !== false || strpos($e->getMessage(), 'foreign key constraint') !== false) {
                $errorMessage = 'Error de referencia: verifique que todos los datos existan';
            }

            // Log del error completo para debugging
            Log::error('Error SQL al crear crédito prendario: ' . $e->getMessage(), [
                'code' => $e->getCode(),
                'sql' => $e->getSql() ?? 'N/A',
                'bindings' => $e->getBindings() ?? [],
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => $errorMessage,
                'error' => config('app.debug') ? $e->getMessage() : null,
                'code' => $e->getCode()
            ], 422);

        } catch (\Exception $e) {
            DB::rollBack();

            // Log del error completo para debugging
            Log::error('Error al crear crédito prendario: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            $technical = $e->getMessage();
            $userMessage = 'Error al crear el crédito prendario';
            // Mensajes de negocio ya redactados en español (evitar respuesta opaca en producción)
            if (str_contains($technical, 'caja abierta')) {
                $userMessage = $technical;
            }

            return response()->json([
                'success' => false,
                'message' => $userMessage,
                'error' => config('app.debug') ? $technical : ($userMessage === 'Error al crear el crédito prendario' ? 'Error interno del servidor' : null),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], $userMessage !== 'Error al crear el crédito prendario' ? 422 : 500);
        }
    }

    /**
     * Obtener un crédito por ID
     */
    public function show(string $id): JsonResponse
    {
        $credito = CreditoPrendario::with([
            'cliente',
            'sucursal',
            'prendas.imagenesNormalizadas',
            'prendas.imagenPrincipal',
            'prendas.datosAdicionalesNormalizados',
            'prendas.categoriaProducto',
            'tasaciones',
            'movimientos',
            'planPagos' => function($query) {
                $query->orderBy('numero_cuota', 'asc');
            },
            'gastos'
        ])->find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Recalcular mora en tiempo real para cuotas vencidas
        app(\App\Services\MoraService::class)->recalcularMoraCredito($credito);
        $credito->refresh();
        $credito->load([
            'cliente',
            'sucursal',
            'prendas.imagenesNormalizadas',
            'prendas.imagenPrincipal',
            'prendas.datosAdicionalesNormalizados',
            'prendas.categoriaProducto',
            'tasaciones',
            'movimientos',
            'planPagos' => function($query) {
                $query->orderBy('numero_cuota', 'asc');
            },
            'gastos'
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->formatCredito($credito)
        ]);
    }

    /**
     * Obtener plan de pagos de un crédito
     */
    public function getPlanPagos(string $id): JsonResponse
    {
        $credito = CreditoPrendario::with('gastos')->find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Recalcular y persistir mora en cuotas vencidas para que aparezca al consultar y al pagar
        app(\App\Services\MoraService::class)->recalcularMoraCredito($credito);
        $credito->refresh();

        $planPagos = $credito->planPagos()->orderBy('numero_cuota')->get();
        $numeroCuotas = $planPagos->count();

        // Calcular gastos del crédito
        $gastosService = app(\App\Services\GastosService::class);
        $montoOtorgado = (float) ($credito->monto_aprobado ?? $credito->monto_solicitado ?? 0);
        $gastosResult = $gastosService->obtenerGastosCredito($credito);
        $totalGastos = $gastosResult['total_gastos'];

        // Calcular prorrateo de gastos por cuota
        $gastosPorCuota = $numeroCuotas > 0
            ? $gastosService->calcularProrrateoPorCuota($totalGastos, $numeroCuotas)
            : [];

        // Calcular totales
        $totalCapital = 0;
        $totalInteres = 0;
        $cuotasFormateadas = [];
        $index = 0;

        foreach ($planPagos as $cuota) {
            $capital = (float) $cuota->capital_proyectado;
            $interes = (float) $cuota->interes_proyectado;
            $mora = (float) $cuota->mora_proyectada;
            // Preferir lo persistido en la cuota (fuente de verdad del plan)
            $gastoPersistido = (float) ($cuota->otros_cargos_proyectados ?? 0);
            $gastoCuota = $gastoPersistido > 0
                ? $gastoPersistido
                : (float) ($gastosPorCuota[$index] ?? 0);
            $cuotaBase = $capital + $interes;
            $cuotaTotal = $cuotaBase + $gastoCuota + $mora;

            $totalCapital += $capital;
            $totalInteres += $interes;

            $cuotasFormateadas[] = [
                'id' => (string) $cuota->id,
                'numero_cuota' => $cuota->numero_cuota,
                'fecha_vencimiento' => $cuota->fecha_vencimiento?->toISOString(),
                'fecha_pago' => $cuota->fecha_pago?->toISOString(),
                'estado' => $cuota->estado,
                // Componentes de la cuota
                'capital' => round($capital, 2),
                'interes' => round($interes, 2),
                'gastos' => round($gastoCuota, 2),
                'mora' => round($mora, 2),
                'cuota_base' => round($cuotaBase, 2),
                'cuota_total' => round($cuotaTotal, 2),
                // Datos originales (compatibilidad)
                'capital_proyectado' => round($capital, 2),
                'interes_proyectado' => round($interes, 2),
                'mora_proyectada' => round($mora, 2),
                'gastos_proyectado' => round($gastoCuota, 2),
                'monto_cuota_proyectado' => round($cuotaTotal, 2),
                // Pagos realizados
                'capital_pagado' => (float) $cuota->capital_pagado,
                'interes_pagado' => (float) $cuota->interes_pagado,
                'mora_pagada' => (float) $cuota->mora_pagada,
                'monto_total_pagado' => (float) $cuota->monto_total_pagado,
                // Pendientes
                'capital_pendiente' => (float) $cuota->capital_pendiente,
                'interes_pendiente' => (float) $cuota->interes_pendiente,
                'mora_pendiente' => (float) $cuota->mora_pendiente,
                'monto_pendiente' => (float) $cuota->monto_pendiente,
                'saldo_capital_credito' => (float) $cuota->saldo_capital_credito,
                'dias_mora' => $cuota->dias_mora,
                'es_cuota_gracia' => (bool) $cuota->es_cuota_gracia,
                'observaciones' => $cuota->observaciones,
            ];
            $index++;
        }

        // Calcular total a pagar
        $totalAPagar = round($montoOtorgado + $totalInteres + $totalGastos, 2);

        // Calcular promedios mensuales
        $interesMensual = $numeroCuotas > 0 ? round($totalInteres / $numeroCuotas, 2) : 0;
        $capitalMensual = $numeroCuotas > 0 ? round($montoOtorgado / $numeroCuotas, 2) : 0;
        $gastosMensual = $numeroCuotas > 0 ? round($totalGastos / $numeroCuotas, 2) : 0;
        $cuotaMensualBase = round($capitalMensual + $interesMensual, 2);
        $cuotaTotalPromedio = round($cuotaMensualBase + $gastosMensual, 2);

        return response()->json([
            'success' => true,
            'data' => $cuotasFormateadas,
            'resumen' => [
                'monto_otorgado' => round($montoOtorgado, 2),
                'total_capital' => round($totalCapital, 2),
                'total_interes' => round($totalInteres, 2),
                'total_gastos' => round($totalGastos, 2),
                'total_a_pagar' => $totalAPagar,
                'numero_cuotas' => $numeroCuotas,
                'gastos_detalle' => $gastosResult['gastos'],
                // Valores mensuales para mostrar en UI
                'interes_mensual' => $interesMensual,
                'capital_mensual' => $capitalMensual,
                'gastos_mensual' => $gastosMensual,
                'cuota_mensual_base' => $cuotaMensualBase,
                'cuota_total_promedio' => $cuotaTotalPromedio,
            ],
        ]);
    }

    /**
     * Formatear crédito para respuesta
     */
    private function formatCredito(CreditoPrendario $credito): array
    {
        $capitalPendiente = $this->calcularCapitalPendienteReal($credito);
        $interesesPendientes = $this->calcularInteresesPendientesReales($credito);

        $estadosSinMora = ['pagado', 'cancelado', 'liquidado', 'anulado', 'rechazado', 'incobrable'];
        $moraPendienteFmt = (float) ($credito->mora_generada - $credito->mora_pagada);
        $diasMoraFmt = $credito->dias_mora;

        if (!in_array($credito->estado, $estadosSinMora, true)) {
            $pagoSvc = app(\App\Services\PagoService::class);
            if ($pagoSvc->debeUsarInteresEscalonadoSemanal($credito)) {
                $deudaReal = $pagoSvc->calcularDeudaAlDia($credito);
                $interesesPendientes = (float) ($deudaReal['interes_acumulado'] ?? $interesesPendientes);
                $moraPendienteFmt = (float) ($deudaReal['mora_acumulada'] ?? 0.0);
                $diasMoraFmt = (int) ($deudaReal['dias_mora'] ?? 0);
            }
        }

        return [
            'id' => (string) $credito->id,
            'numero_credito' => $credito->numero_credito,
            'codigo_credito' => $credito->numero_credito, // Alias para compatibilidad con frontend
            'cliente' => $credito->cliente ? [
                'id' => (string) $credito->cliente->id,
                'codigo_cliente' => $credito->cliente->codigo_cliente,
                'nombres' => $credito->cliente->nombres,
                'apellidos' => $credito->cliente->apellidos,
                'dpi' => $credito->cliente->dpi,
                'telefono' => $credito->cliente->telefono,
            ] : null,
            'sucursal' => $credito->sucursal ? [
                'id' => (string) $credito->sucursal->id,
                'nombre' => $credito->sucursal->nombre,
            ] : null,
            'estado' => $credito->estado,
            'fecha_solicitud' => $credito->fecha_solicitud?->toISOString(),
            'fecha_vencimiento' => $credito->fecha_vencimiento?->toISOString(),
            'monto_solicitado' => (float) $credito->monto_solicitado,
            'monto_aprobado' => (float) $credito->monto_aprobado,
            'monto_desembolsado' => (float) $credito->monto_desembolsado,
            'capital_pendiente' => $capitalPendiente,
            'capital_pagado' => (float) $credito->capital_pagado,
            'interes_generado' => (float) $credito->interes_generado,
            'interes_pagado' => (float) $credito->interes_pagado,
            'intereses_pendientes' => $interesesPendientes, // Calcular intereses pendientes
            'mora_generada' => (float) $credito->mora_generada,
            'mora_pagada' => (float) $credito->mora_pagada,
            'mora_pendiente' => $moraPendienteFmt, // Calcular mora pendiente
            'tasa_interes' => (float) $credito->tasa_interes,
            'tasa_mora' => (float) $credito->tasa_mora,
            'tipo_mora' => $credito->tipo_mora ?? 'porcentaje',
            'mora_monto_fijo' => $credito->mora_monto_fijo ? (float) $credito->mora_monto_fijo : null,
            'plazo_dias' => $credito->plazo_dias,
            'dias_mora' => $diasMoraFmt,
            'reglas_calculo_json' => $credito->reglas_calculo_json,
            'prendas' => $credito->prendas->map(function ($prenda) {
                return [
                    'id' => (string) $prenda->id,
                    'codigo_prenda' => $prenda->codigo_prenda,
                    'descripcion' => $prenda->descripcion,
                    'descripcion_general' => $prenda->descripcion, // Alias para compatibilidad con frontend
                    'marca' => $prenda->marca,
                    'modelo' => $prenda->modelo,
                    'numero_serie' => $prenda->numero_serie,
                    'categoria' => $prenda->categoriaProducto?->nombre,
                    'categoria_producto_id' => $prenda->categoria_producto_id ? (string) $prenda->categoria_producto_id : null,
                    'valor_tasacion' => $prenda->valor_tasacion ? (float) $prenda->valor_tasacion : null,
                    'valor_prestamo' => $prenda->valor_prestamo ? (float) $prenda->valor_prestamo : null,
                    'estado' => $prenda->estado,
                    'condicion_fisica' => $prenda->condicion_fisica,
                    'fotos' => is_array($prenda->fotos) ? $prenda->fotos : (is_string($prenda->fotos) ? json_decode($prenda->fotos, true) ?? [] : []),
                    // Imágenes normalizadas (vacío si la relación/tabla no está disponible)
                    'imagenes' => rescue(
                        fn () => $prenda->imagenesNormalizadas->map(function ($img) {
                            return [
                                'id' => (string) $img->id,
                                'url' => $img->url,
                                'thumbnail_url' => $img->thumbnail_url,
                                'tipo' => $img->tipo_imagen,
                                'etiqueta' => $img->etiqueta,
                                'descripcion' => $img->descripcion,
                                'es_principal' => $img->es_principal,
                                'orden' => $img->orden,
                                'dimensiones' => $img->dimensiones,
                                'tamano' => $img->tamano_formateado,
                            ];
                        }),
                        collect()
                    ),
                    'imagen_principal' => rescue(fn () => $prenda->imagenPrincipal ? [
                        'id' => (string) $prenda->imagenPrincipal->id,
                        'url' => $prenda->imagenPrincipal->url,
                        'thumbnail_url' => $prenda->imagenPrincipal->thumbnail_url,
                    ] : null, null),
                    // Datos adicionales normalizados
                    'datos_adicionales_normalizados' => $prenda->datosAdicionalesNormalizados->map(function ($dato) {
                        return [
                            'campo' => $dato->campo_nombre,
                            'valor' => $dato->campo_valor,
                            'tipo' => $dato->campo_tipo,
                            'label' => $dato->campo_label,
                        ];
                    }),
                ];
            }),
            'plan_pagos' => $credito->planPagos ? $credito->planPagos->sortBy('numero_cuota')->map(function ($cuota) {
                return [
                    'id' => (string) $cuota->id,
                    'numero_cuota' => $cuota->numero_cuota,
                    'fecha_vencimiento' => $cuota->fecha_vencimiento?->toISOString(),
                    'fecha_pago' => $cuota->fecha_pago?->toISOString(),
                    'estado' => $cuota->estado,
                    'capital_proyectado' => (float) $cuota->capital_proyectado,
                    'interes_proyectado' => (float) $cuota->interes_proyectado,
                    'mora_proyectada' => (float) $cuota->mora_proyectada,
                    'gastos_proyectado' => (float) $cuota->otros_cargos_proyectados, // Gastos prorrateados por cuota
                    'monto_cuota_proyectado' => (float) $cuota->monto_cuota_proyectado,
                    'capital_pagado' => (float) $cuota->capital_pagado,
                    'interes_pagado' => (float) $cuota->interes_pagado,
                    'mora_pagada' => (float) $cuota->mora_pagada,
                    'gastos_pagado' => (float) $cuota->otros_cargos_pagados, // Gastos pagados
                    'monto_total_pagado' => (float) $cuota->monto_total_pagado,
                    'capital_pendiente' => (float) $cuota->capital_pendiente,
                    'interes_pendiente' => (float) $cuota->interes_pendiente,
                    'mora_pendiente' => (float) $cuota->mora_pendiente,
                    'gastos_pendiente' => (float) $cuota->otros_cargos_pendientes, // Gastos pendientes
                    'monto_pendiente' => (float) $cuota->monto_pendiente,
                    'saldo_capital_credito' => (float) $cuota->saldo_capital_credito,
                    'dias_mora' => $cuota->dias_mora,
                    'es_cuota_gracia' => (bool) $cuota->es_cuota_gracia,
                    'tipo_modificacion' => $cuota->tipo_modificacion ?? 'original',
                    'motivo_modificacion' => $cuota->motivo_modificacion,
                    'fecha_modificacion' => $cuota->fecha_modificacion?->toISOString(),
                ];
            })->values() : [],
            // Gastos asociados al crédito
            'gastos' => $credito->gastos ? $credito->gastos->map(function ($gasto) {
                return [
                    'id_gasto' => $gasto->id_gasto,
                    'nombre' => $gasto->nombre,
                    'tipo' => $gasto->tipo,
                    'porcentaje' => $gasto->porcentaje ? (float) $gasto->porcentaje : null,
                    'monto' => $gasto->monto ? (float) $gasto->monto : null,
                    'valor_calculado' => (float) ($gasto->pivot->valor_calculado ?? 0),
                ];
            }) : [],
            'total_gastos' => $credito->gastos ? $credito->gastos->sum(function ($g) {
                return (float) ($g->pivot->valor_calculado ?? 0);
            }) : 0,
            'creadoEn' => $credito->created_at->toISOString(),
            'actualizadoEn' => $credito->updated_at->toISOString(),
        ];
    }

    /**
     * Formatear crédito para listado (versión ligera sin relaciones pesadas)
     */
    private function formatCreditoList(CreditoPrendario $credito): array
    {
        $capitalPendiente = $this->calcularCapitalPendienteReal($credito);
        $interesesPendientes = $this->calcularInteresesPendientesReales($credito);

        // Calcular días de mora en tiempo real (sin necesitar cron job)
        $diasMoraRealtime = $this->calcularDiasMoraRealtime($credito);

        // Recalcular mora pendiente en tiempo real si hay días de mora
        $moraPendiente = $this->calcularMoraPendienteRealtime($credito, $diasMoraRealtime);

        $estadosSinMora = ['pagado', 'cancelado', 'liquidado', 'anulado', 'rechazado', 'incobrable'];
        if (!in_array($credito->estado, $estadosSinMora, true)) {
            $pagoSvc = app(\App\Services\PagoService::class);
            if ($pagoSvc->debeUsarInteresEscalonadoSemanal($credito)) {
                $deudaReal = $pagoSvc->calcularDeudaAlDia($credito);
                $interesesPendientes = (float) ($deudaReal['interes_acumulado'] ?? $interesesPendientes);
                $moraPendiente = (float) ($deudaReal['mora_acumulada'] ?? 0.0);
                $diasMoraRealtime = (int) ($deudaReal['dias_mora'] ?? 0);
            }
        }

        return [
            'id' => (string) $credito->id,
            'numero_credito' => $credito->numero_credito,
            'codigo_credito' => $credito->numero_credito,
            'cliente' => $credito->cliente ? [
                'id' => (string) $credito->cliente->id,
                'codigo_cliente' => $credito->cliente->codigo_cliente,
                'nombres' => $credito->cliente->nombres,
                'apellidos' => $credito->cliente->apellidos,
                'dpi' => $credito->cliente->dpi,
                'telefono' => $credito->cliente->telefono,
            ] : null,
            'sucursal' => $credito->sucursal ? [
                'id' => (string) $credito->sucursal->id,
                'nombre' => $credito->sucursal->nombre,
            ] : null,
            'estado' => $credito->estado,
            'fecha_solicitud' => $credito->fecha_solicitud?->toISOString(),
            'fecha_vencimiento' => $credito->fecha_vencimiento?->toISOString(),
            'monto_solicitado' => (float) $credito->monto_solicitado,
            'monto_aprobado' => (float) $credito->monto_aprobado,
            'capital_pendiente' => $capitalPendiente,
            'intereses_pendientes' => $interesesPendientes,
            'mora_pendiente' => $moraPendiente,
            'tasa_interes' => (float) $credito->tasa_interes,
            'plazo_dias' => $credito->plazo_dias,
            'dias_mora' => $diasMoraRealtime,
            // Incluir información básica de prendas para el listado
            'prendas' => $credito->prendas ? $credito->prendas->map(function ($prenda) {
                return [
                    'id' => (string) $prenda->id,
                    'codigo_prenda' => $prenda->codigo_prenda,
                    'descripcion' => $prenda->descripcion,
                    'marca' => $prenda->marca,
                    'modelo' => $prenda->modelo,
                    'categoria' => $prenda->categoriaProducto ? $prenda->categoriaProducto->nombre : null,
                    'categoria_producto_id' => $prenda->categoria_producto_id ? (string) $prenda->categoria_producto_id : null,
                    'valor_tasacion' => $prenda->valor_tasacion ? (float) $prenda->valor_tasacion : null,
                    'valor_prestamo' => $prenda->valor_prestamo ? (float) $prenda->valor_prestamo : null,
                    'estado' => $prenda->estado,
                ];
            })->values() : [],
            'creadoEn' => $credito->created_at->toISOString(),
            'actualizadoEn' => $credito->updated_at->toISOString(),
        ];
    }

    /**
     * Calcula los días de mora en tiempo real usando la fecha de hoy vs. fecha de vencimiento.
     * NO escribe a BD — solo devuelve el valor correcto para mostrarlo en el listado.
     * Respeta los días de gracia configurados en el crédito.
     */
    private function calcularDiasMoraRealtime(CreditoPrendario $credito): int
    {
        // Solo aplica a créditos activos con fecha de vencimiento
        $estadosSinMora = ['pagado', 'cancelado', 'liquidado', 'anulado', 'rechazado', 'incobrable'];
        if (in_array($credito->estado, $estadosSinMora, true)) {
            return 0;
        }

        if (!$credito->fecha_vencimiento) {
            return (int) ($credito->dias_mora ?? 0);
        }

        $hoy = Carbon::now()->startOfDay();
        $fechaVenc = Carbon::parse($credito->fecha_vencimiento)->startOfDay();

        // Si aun no ha vencido, no hay mora
        if ($hoy->lte($fechaVenc)) {
            return 0;
        }

        $diasGracia = (int) ($credito->dias_gracia ?? 0);
        $diasTranscurridos = (int) $hoy->diffInDays($fechaVenc);
        $diasMora = max(0, $diasTranscurridos - $diasGracia);

        return $diasMora;
    }

    /**
     * Calcula el monto de mora pendiente en tiempo real usando los días reales de mora.
     * Para tipo monto_fijo: dias * monto_fijo_por_dia.
     * Para porcentaje: capital activo * (tasa_mora% diaria) * dias.
     */
    private function calcularMoraPendienteRealtime(CreditoPrendario $credito, int $diasMora): float
    {
        if ($diasMora <= 0) {
            return 0.0;
        }

        $moraPagada = (float) ($credito->mora_pagada ?? 0);
        $moraService = app(\App\Services\MoraService::class);
        $cfg = $moraService->resolverConfiguracionMora($credito);

        $tipoMora = (string) ($cfg['tipo_mora'] ?? 'porcentaje');
        $tasaMora = (float) ($cfg['tasa_mora'] ?? 0);
        $moraFijo = (float) ($cfg['mora_monto_fijo'] ?? 0);

        if ($tipoMora === 'monto_fijo' && $moraFijo > 0) {
            $moraTotal = round($moraFijo * $diasMora, 2);
        } elseif ($tipoMora === 'porcentaje' && $tasaMora > 0) {
            $base = $moraService->resolverCapitalActivoParaMora($credito);
            $moraTotal = round($base * $moraService->tasaMoraDiariaDecimal($tasaMora) * $diasMora, 2);
        } else {
            return max(0.0, (float) ($credito->mora_generada - $moraPagada));
        }

        return max(0.0, $moraTotal - $moraPagada);
    }

    /**
     * Recalcula el capital pendiente a partir del plan de pagos si está disponible.
     */
    private function calcularCapitalPendienteReal(CreditoPrendario $credito): float
    {
        $capitalHeader = (float) ($credito->capital_pendiente ?? 0);
        $capitalMaximo = max(0, (float) ($credito->monto_aprobado ?? 0) - (float) ($credito->capital_pagado ?? 0));

        if (!$credito->relationLoaded('planPagos')) {
            return $capitalMaximo > 0 ? min($capitalHeader, $capitalMaximo) : $capitalHeader;
        }

        $capitalPlan = (float) $credito->planPagos
            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
            ->sum(function ($cuota) {
                return (float) ($cuota->capital_pendiente ?? 0);
            });

        if ($capitalPlan <= 0) {
            return $capitalMaximo > 0 ? min($capitalHeader, $capitalMaximo) : $capitalHeader;
        }

        return $capitalMaximo > 0 ? min($capitalPlan, $capitalMaximo) : $capitalPlan;
    }

    /**
     * Calcular intereses pendientes reales excluyendo cuotas renovadas o canceladas.
     */
    private function calcularInteresesPendientesReales(CreditoPrendario $credito): float
    {
        $interesHeader = max(0, (float) ($credito->interes_generado ?? 0) - (float) ($credito->interes_pagado ?? 0));

        if (!$credito->relationLoaded('planPagos')) {
            return $interesHeader;
        }

        $estadosActivos = ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'];
        $tieneActivas = $credito->planPagos->whereIn('estado', $estadosActivos)->isNotEmpty();

        if (!$tieneActivas) {
            return $interesHeader;
        }

        return (float) $credito->planPagos
            ->whereIn('estado', $estadosActivos)
            ->sum(function ($cuota) {
                return max(0, (float) ($cuota->interes_pendiente ?? 0));
            });
    }

    /**
     * Generar plan de pagos automáticamente al crear un crédito
     * Soporta dos métodos: francesa (amortización) y flat (interés fijo)
     *
     * @param CreditoPrendario $credito El crédito para el cual generar el plan
     * @param Carbon|null $fechaPrimerPagoRequest La fecha del primer pago del request (opcional)
     */
    private function generarPlanPagos(CreditoPrendario $credito, ?Carbon $fechaPrimerPagoRequest = null): void
    {
        $montoAprobado = $credito->monto_aprobado;
        $numeroCuotas = $credito->numero_cuotas ?? 1;
        $tasaInteres = $credito->tasa_interes ?? 0;
        $tipoInteres = $credito->tipo_interes ?? 'mensual';
        $diasGracia = $credito->dias_gracia ?? 0;
        $tasaMora = $credito->tasa_mora ?? 0;
        // Método de cálculo siempre es 'flat' para créditos prendarios
        $metodoCalculo = 'flat';
        $afectaInteresMensual = $credito->afecta_interes_mensual ?? false;
        $permitePagoCapitalDiferente = $credito->permite_pago_capital_diferente ?? false;

        // Calcular fecha de inicio (fecha de desembolso o fecha del primer pago si está definida)
        $fechaDesembolso = $credito->fecha_desembolso ? Carbon::parse($credito->fecha_desembolso) : now();

        // Prioridad: usar fecha_primer_pago del request, luego del crédito guardado, luego calcular desde desembolso
        $fechaPrimerPago = $fechaPrimerPagoRequest;
        if (!$fechaPrimerPago && $credito->fecha_primer_pago) {
            $fechaPrimerPago = Carbon::parse($credito->fecha_primer_pago);
        }

        // DEBUG: Log para identificar problemas de fecha
        Log::info('generarPlanPagos - Fechas recibidas', [
            'credito_id' => $credito->id,
            'numero_credito' => $credito->numero_credito,
            'fechaPrimerPagoRequest' => $fechaPrimerPagoRequest?->format('Y-m-d'),
            'credito_fecha_primer_pago' => $credito->fecha_primer_pago,
            'fechaPrimerPago_final' => $fechaPrimerPago?->format('Y-m-d'),
            'fechaDesembolso' => $fechaDesembolso->format('Y-m-d'),
            'dias_gracia' => $diasGracia,
        ]);

        // Calcular días entre cuotas según tipo de interés
        $diasEntreCuotas = $this->calcularDiasEntreCuotasPorTipo($tipoInteres);

        // Calcular tasa de interés por período (respeta tasas por período en Prendamás)
        $tasaPorPeriodo = $this->calcularTasaPorPeriodo($tasaInteres, $tipoInteres, $credito->plan_interes_id, $credito);

        // Calcular según método de cálculo
        if ($metodoCalculo === 'flat') {
            // MÉTODO FLAT PRENDARIO:
            //   Interés total = Monto × Tasa (fijo, independiente del número de cuotas)
            //   Interés por cuota = Interés total / Número de cuotas
            //   Capital por cuota = Monto / Número de cuotas
            //
            // Ejemplos con Q1,000 al 15%:
            //   1 cuota:  interés total = Q150, por cuota = Q150.00
            //   2 cuotas: interés total = Q150, por cuota = Q75.00
            //   3 cuotas: interés total = Q150, por cuota = Q50.00

            // Descuento pactado al crédito sobre los intereses
            $pctDescuento = (float) ($credito->porcentaje_descuento_interes ?? 0);

            $interesBasePorCuota = $montoAprobado * $tasaPorPeriodo;
            if ($pctDescuento > 0) {
                $descuentoPorCuota = round($interesBasePorCuota * ($pctDescuento / 100), 2);
                $interesPorCuota = max(0, round($interesBasePorCuota - $descuentoPorCuota, 2));
            } else {
                $interesPorCuota = round($interesBasePorCuota, 2);
            }
            $interesTotal = round($interesPorCuota * $numeroCuotas, 2);

            // Capital por cuota = Monto / Número_cuotas
            $capitalPorCuota = $montoAprobado / $numeroCuotas;

            // Cuota total = Capital_por_cuota + Interés_por_cuota
            $cuotaPeriodo = round($capitalPorCuota + $interesPorCuota, 2);

            $saldoCapital = $montoAprobado;
        } else {
            // MÉTODO FRANCESA: Amortización francesa (método original)
            $cuotaExacta = 0;
            if ($tasaPorPeriodo > 0 && $numeroCuotas > 0) {
                // Fórmula de amortización francesa: Cuota = Monto * (tasa * (1+tasa)^n) / ((1+tasa)^n - 1)
                $base = 1 + $tasaPorPeriodo;
                $baseElevado = pow($base, $numeroCuotas);
                $cuotaExacta = ($montoAprobado * $tasaPorPeriodo * $baseElevado) / ($baseElevado - 1);
            } else {
                // Sin interés, solo capital
                $cuotaExacta = $montoAprobado / $numeroCuotas;
            }

            // Redondear cuota a 2 decimales
            $cuotaPeriodo = round($cuotaExacta, 2);
            $saldoCapital = $montoAprobado;
        }

        $totalCapital = 0;
        $totalInteres = 0;

        // Generar cada cuota
        for ($numeroCuota = 1; $numeroCuota <= $numeroCuotas; $numeroCuota++) {
            // Calcular fecha de vencimiento según la periodicidad seleccionada.
            $fechaBaseCuota = $fechaPrimerPago ? $fechaPrimerPago : $fechaDesembolso;
            $fechaVencimiento = $this->calcularFechaVencimientoPorCuota(
                $fechaBaseCuota,
                $numeroCuota,
                $tipoInteres,
                $diasEntreCuotas
            );

            // Si hay días de gracia en la primera cuota, agregarlos
            if ($numeroCuota === 1 && $diasGracia > 0 && !$fechaPrimerPago) {
                $fechaVencimiento->addDays($diasGracia);
            }

            // DEBUG: Log para la primera cuota
            if ($numeroCuota === 1) {
                Log::info('generarPlanPagos - Primera cuota calculada', [
                    'credito_id' => $credito->id,
                    'fechaPrimerPago_existe' => !is_null($fechaPrimerPago),
                    'fechaVencimiento' => $fechaVencimiento->format('Y-m-d'),
                    'diasGracia' => $diasGracia,
                    'fecha_base' => $fechaPrimerPago ? 'fechaPrimerPago' : 'fechaDesembolso',
                ]);
            }

            // Calcular interés y capital según método
            if ($metodoCalculo === 'flat') {
                // Método FLAT: Interés constante, capital fijo
                // Fórmula: Interés_total = Monto × Tasa
                //          Capital_por_cuota = Monto / Número_periodos
                //          Cuota = Capital_por_cuota + (Interés_total / Número_periodos)

                // Interés por cuota es constante (Interés_total / Número_cuotas)
                $interesProyectado = round($interesPorCuota, 2);

                // Capital por cuota es constante (Monto / Número_cuotas)
                $capitalProyectado = round($capitalPorCuota, 2);

                // Si es la última cuota, ajustar para evitar desfases por redondeo
                if ($numeroCuota === $numeroCuotas) {
                    $capitalProyectado = round($saldoCapital, 2);
                    $interesProyectado = max(0, round($interesTotal - $totalInteres, 2));
                }

                // Cuota = Capital_por_cuota + Interés_por_cuota
                $montoCuotaProyectado = round($capitalProyectado + $interesProyectado, 2);
            } else {
                // Método FRANCESA: Amortización
                $tasaEfectiva = $pctDescuento > 0 ? max(0, $tasaPorPeriodo * (1 - ($pctDescuento / 100))) : $tasaPorPeriodo;
                $interesProyectado = round($saldoCapital * $tasaEfectiva, 2);

                // Si es la última cuota, ajustar para evitar desfases por redondeo
                if ($numeroCuota === $numeroCuotas) {
                    $capitalProyectado = round($saldoCapital, 2);
                    $montoCuotaProyectado = round($capitalProyectado + $interesProyectado, 2);
                } else {
                    $capitalProyectado = round($cuotaPeriodo - $interesProyectado, 2);
                    $montoCuotaProyectado = $cuotaPeriodo;
                }
            }

            // NOTA DE SEGURIDAD: dias_gracia representa días de tolerancia antes de cobrar mora.
            // NUNCA debe anular el capital de la cuota ni convertirla en cuota de solo interés.
            $esCuotaGracia = false;

            // Salvaguarda: En la última (o única) cuota, asegurar que absorba todo el saldo de capital restante
            if ($numeroCuota === $numeroCuotas && $saldoCapital > 0) {
                $capitalProyectado = round($saldoCapital, 2);
                $montoCuotaProyectado = round($capitalProyectado + $interesProyectado, 2);
            }

            $diasCuota = $diasEntreCuotas;
            if ($numeroCuota === 1 && $diasGracia > 0) {
                $diasCuota += $diasGracia;
            }

            // Crear registro de cuota
            \App\Models\CreditoPlanPago::create([
                'credito_prendario_id' => $credito->id,
                'numero_cuota' => $numeroCuota,
                'fecha_vencimiento' => $fechaVencimiento,
                'estado' => 'pendiente',
                'capital_proyectado' => $capitalProyectado,
                'interes_proyectado' => $interesProyectado,
                'mora_proyectada' => 0,
                'otros_cargos_proyectados' => 0,
                'monto_cuota_proyectado' => $montoCuotaProyectado,
                'capital_pagado' => 0,
                'interes_pagado' => 0,
                'mora_pagada' => 0,
                'otros_cargos_pagados' => 0,
                'monto_total_pagado' => 0,
                'capital_pendiente' => $capitalProyectado,
                'interes_pendiente' => $interesProyectado,
                'mora_pendiente' => 0,
                'otros_cargos_pendientes' => 0,
                'monto_pendiente' => $montoCuotaProyectado,
                'saldo_capital_credito' => round($saldoCapital - $capitalProyectado, 2),
                'dias_mora' => 0,
                'tasa_interes_aplicada' => $tasaInteres,
                'tasa_mora_aplicada' => $tasaMora,
                'mora_monto_fijo_aplicado' => $credito->mora_monto_fijo ?? null,
                'dias_cuota' => $diasCuota,
                'es_cuota_gracia' => $esCuotaGracia,
                'permite_pago_parcial' => $permitePagoCapitalDiferente || true,
                'tipo_modificacion' => 'original',
            ]);

            // Actualizar saldos para la siguiente cuota
            $saldoCapital -= $capitalProyectado;
            $totalCapital += $capitalProyectado;
            $totalInteres += $interesProyectado;
        }

        // Sincronizar monto_cuota en el crédito para que refleje el plan generado con descuento
        if ($credito->monto_cuota != $cuotaPeriodo) {
            $credito->updateQuietly(['monto_cuota' => $cuotaPeriodo]);
        }
    }

    /**
     * Prorratear gastos adicionales en el plan de pagos
     * Los gastos se distribuyen uniformemente entre las cuotas
     * NO generan interés y NO se suman al capital
     *
     * @param CreditoPrendario $credito El crédito con gastos ya sincronizados
     */
    private function prorratearGastosEnPlanPagos(CreditoPrendario $credito): void
    {
        // Delegar al servicio (reemplaza Otros, no suma encima)
        app(\App\Services\GastosService::class)->prorratearEnPlanPagos($credito);
    }

    /**
     * Calcular días entre cuotas según tipo de interés (sin depender de plazo_dias)
     */
    private function calcularDiasEntreCuotasPorTipo(string $tipoInteres): int
    {
        switch ($tipoInteres) {
            case 'diario':
                return 1;
            case 'semanal':
                return 7;
            case 'catorcenal':
                return 14;
            case 'quincenal':
                return 15;
            case 'cada_28_dias':
                return 28;
            case 'mensual':
            default:
                return 30;
        }
    }

    /**
     * Calcular fecha de vencimiento por número de cuota respetando el tipo de período.
     */
    private function calcularFechaVencimientoPorCuota(Carbon $fechaBase, int $numeroCuota, string $tipoInteres, int $diasEntreCuotas): Carbon
    {
        $offset = max(0, $numeroCuota - 1);

        if ($offset === 0) {
            return $fechaBase->copy();
        }

        if ($tipoInteres === 'mensual') {
            return $fechaBase->copy()->addMonths($offset);
        }

        return $fechaBase->copy()->addDays($offset * $diasEntreCuotas);
    }

    /**
     * Calcular tasa de interés por período según tipo
     */
    /**
     * Mapear método de valuación del frontend a valores permitidos en BD
     */
    private function mapearMetodoTasacion(?string $metodoValuacion): string
    {
        $mapeo = [
            'comparacion_mercado' => 'comparativo',
            'catalogo' => 'comparativo',
            'valor_reposicion' => 'costo',
            'valor_liquidacion' => 'ingreso',
            'pericial' => 'mixto',
            'comparativo' => 'comparativo',
            'costo' => 'costo',
            'ingreso' => 'ingreso',
            'mixto' => 'mixto',
        ];

        return $mapeo[$metodoValuacion] ?? 'comparativo';
    }

    /**
     * Determina si se debe aplicar la tasa de interés directamente por período (sin prorratear)
     * o si se debe prorratear desde una tasa mensual (comportamiento estándar tradicional).
     * 
     * Configuración:
     * - En Avanza y organizaciones estándar: Retorna false (prorrateo mensual: /2 quincenal, /4 semanal).
     * - En Prendamás o tenants con tasa directa: Retorna true (tasa directa por período: 7.64% quincenal, etc.).
     */
    public static function debeAplicarTasaDirectaPorPeriodo($planIdOObjeto = null): bool
    {
        // Créditos migrados semanales (MIG-*) ya traen su tasa semanal directa (ej. 2.80% semanal)
        if ($planIdOObjeto instanceof CreditoPrendario
            && str_starts_with((string) $planIdOObjeto->numero_credito, 'MIG-')
            && $planIdOObjeto->tipo_interes === 'semanal') {
            return true;
        }

        // IMPORTANTE: PrendaMás SIEMPRE usa tasa directa (4.03% semanal = 4.03%, NO /4).
        // Antes, si la config existía en false, cortaba aquí y calculaba mal (Q8.06 en vez de Q32.24).

        // 1) Organización / URL PrendaMás
        // 1) Config explícita del tenant en configuraciones_sistema (controlada desde Productos Crediticios)
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('configuraciones_sistema')) {
                $configVal = ConfiguracionSistema::obtener('credito_tasa_por_periodo_directa', null);
                if ($configVal !== null) {
                    return filter_var($configVal, FILTER_VALIDATE_BOOLEAN);
                }
            }
        } catch (\Throwable) {}

        // 2) Fallback por tenant PrendaMás o Crediprendas: tasa directa por período por defecto
        if (static::esOrganizacionPrendamas() || static::esOrganizacionCrediprendas()) {
            return true;
        }

        // 3) Plan PM-* o códigos legacy
        if (static::esPlanCatalogoPrendamas($planIdOObjeto)) {
            return true;
        }

        // 4) Variable de entorno
        if (filter_var(env('CREDITO_TASA_POR_PERIODO_DIRECTA', false), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        return false;
    }

    public static function esOrganizacionPrendamas(): bool
    {
        $orgSlug = strtolower(trim((string) (env('ORGANIZATION_SLUG') ?: env('EMPRESA_NOMBRE') ?: env('APP_NAME') ?: '')));
        $appUrl = strtolower((string) (env('APP_URL') ?: ''));
        $apiUrl = strtolower((string) (env('API_URL') ?: env('APP_URL') ?: ''));

        return str_contains($orgSlug, 'prendam')
            || str_contains($appUrl, 'prendamas')
            || str_contains($appUrl, 'predamas')
            || str_contains($apiUrl, 'prendamas')
            || str_contains($apiUrl, 'predamas');
    }

    public static function esOrganizacionCrediprendas(): bool
    {
        $orgSlug = strtolower(trim((string) (env('ORGANIZATION_SLUG') ?: env('EMPRESA_NOMBRE') ?: env('APP_NAME') ?: '')));
        $appUrl = strtolower((string) (env('APP_URL') ?: ''));
        $apiUrl = strtolower((string) (env('API_URL') ?: env('APP_URL') ?: ''));

        return str_contains($orgSlug, 'crediprenda')
            || str_contains($appUrl, 'crediprenda')
            || str_contains($apiUrl, 'crediprenda');
    }

    public static function esPlanCatalogoPrendamas($planIdOObjeto = null): bool
    {
        if (!$planIdOObjeto) {
            return false;
        }

        $plan = null;
        if ($planIdOObjeto instanceof CreditoPrendario) {
            if ($planIdOObjeto->plan_interes_id) {
                $plan = PlanInteresCategoria::find($planIdOObjeto->plan_interes_id);
            }
        } elseif ($planIdOObjeto instanceof PlanInteresCategoria) {
            $plan = $planIdOObjeto;
        } elseif (is_numeric($planIdOObjeto)) {
            $plan = PlanInteresCategoria::find((int) $planIdOObjeto);
        }

        if (!$plan) {
            return false;
        }

        $codigoPlan = strtoupper((string) ($plan->codigo ?? ''));
        $nombrePlan = strtolower((string) ($plan->nombre ?? ''));
        $codigosLegacy = ['S04S4', 'Q02Q3', 'M01M3', 'PM-SEMANAL', 'PM-QUINCENAL', 'PM-MENSUAL'];

        return str_starts_with($codigoPlan, 'PM-')
            || in_array($codigoPlan, $codigosLegacy, true)
            || str_contains($nombrePlan, 'prendam');
    }

    /**
     * Alias de retrocompatibilidad
     */
    public static function esInstanciaPrendamas($planIdOObjeto = null): bool
    {
        return static::debeAplicarTasaDirectaPorPeriodo($planIdOObjeto);
    }

    private function calcularTasaPorPeriodo(float $tasaInteres, string $tipoInteres, $planIdOObjeto = null, ?CreditoPrendario $credito = null): float
    {
        // Si el tenant o el plan tiene configurado el cálculo directo por período:
        // (ej: Plan Quincenal = 7.64% por quincena, Plan Semanal = 4.03% por semana, Plan Mensual = 15.05% por mes).
        // NO se divide entre 2 ni entre 4 porque ya es la tasa efectiva del período.
        if (static::debeAplicarTasaDirectaPorPeriodo($planIdOObjeto ?? $credito)) {
            return $tasaInteres / 100;
        }

        // En Avanza y otras organizaciones (comportamiento estándar tradicional):
        // La tasa ingresada se considera mensual (ej: 15% mensual) y se prorratea.
        switch ($tipoInteres) {
            case 'diario':
                return ($tasaInteres / 30) / 100;
            case 'semanal':
                return ($tasaInteres / 4) / 100;
            case 'catorcenal':
                return ($tasaInteres / 2.14) / 100;
            case 'quincenal':
                return ($tasaInteres / 2) / 100;
            case 'cada_28_dias':
                return ($tasaInteres * (28 / 30)) / 100;
            case 'mensual':
            default:
                return $tasaInteres / 100;
        }
    }

    // ============================================
    // FASE 2: PAGOS Y DESEMBOLSOS
    // ============================================

    /**
     * Obtener movimientos (kardex) de un crédito
     */
    public function getMovimientos(string $id): JsonResponse
    {
        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        $movimientos = $credito->movimientos()
            ->orderBy('fecha_movimiento', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $movimientos->map(function ($movimiento) {
                return [
                    'id' => (string) $movimiento->id,
                    'numero_movimiento' => $movimiento->numero_movimiento,
                    'numero_recibo' => $movimiento->numero_recibo,
                    'tipo_movimiento' => $movimiento->tipo_movimiento,
                    'numero_cuota' => $movimiento->numero_cuota,
                    'fecha_movimiento' => $movimiento->fecha_movimiento?->toISOString(),
                    'fecha_registro' => $movimiento->fecha_registro?->toISOString(),
                    'monto_total' => (float) $movimiento->monto_total,
                    'capital' => (float) $movimiento->capital,
                    'interes' => (float) $movimiento->interes,
                    'mora' => (float) $movimiento->mora,
                    'otros_cargos' => (float) $movimiento->otros_cargos,
                    'saldo_capital' => (float) $movimiento->saldo_capital,
                    'saldo_interes' => (float) $movimiento->saldo_interes,
                    'saldo_mora' => (float) $movimiento->saldo_mora,
                    'forma_pago' => $movimiento->forma_pago,
                    'concepto' => $movimiento->concepto,
                    'observaciones' => $movimiento->observaciones,
                    'estado' => $movimiento->estado,
                    'motivo_reversion' => $movimiento->motivo_reversion,
                    'fecha_reversion' => $movimiento->fecha_reversion?->toISOString(),
                    'movimiento_reversa_id' => $movimiento->movimiento_reversa_id
                        ? (string) $movimiento->movimiento_reversa_id
                        : null,
                    'usuario' => $movimiento->usuario ? [
                        'id' => (string) $movimiento->usuario->id,
                        'nombre' => $movimiento->usuario->name,
                    ] : null,
                ];
            })
        ]);
    }

    /**
     * Obtener saldo actual calculado desde kardex
     */
    public function getSaldo(string $id): JsonResponse
    {
        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        $saldo = $credito->getSaldoDesdeKardex();

        return response()->json([
            'success' => true,
            'data' => $saldo
        ]);
    }

    /**
     * Desembolsar crédito (Estado: aprobado → vigente).
     * Soporta desembolso único y desembolso múltiple/mixto (EFECTIVO + CHEQUE + TRANSFERENCIA).
     */
    public function desembolsar(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'forma_desembolso' => 'required|in:efectivo,transferencia,cheque,deposito_bancario,mixto',
            'referencia_desembolso' => 'nullable|string|max:100',
            'idempotency_key' => 'required|string|max:255',
            'fecha' => 'nullable|date',
            'medios' => 'nullable|array|min:1',
            'medios.*.medio' => 'required_with:medios|in:EFECTIVO,CHEQUE,TRANSFERENCIA,efectivo,cheque,transferencia',
            'medios.*.monto' => 'required_with:medios|numeric|min:0.01',
            'medios.*.cuenta_bancaria_id' => 'nullable|integer',
            'medios.*.referencia' => 'nullable|string|max:80',
            'medios.*.beneficiario' => 'nullable|string|max:180',
        ], [
            'forma_desembolso.required' => 'La forma de desembolso es requerida',
            'idempotency_key.required' => 'El idempotency_key es requerido',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $credito = CreditoPrendario::with('cliente')->find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Desembolso múltiple / mixto (o con array medios explícito)
        if ($request->filled('medios') || strtolower((string) $request->forma_desembolso) === 'mixto') {
            try {
                $mixtoService = app(\App\Services\Operativos\DesembolsoMixtoService::class);
                $res = $mixtoService->ejecutar($credito, $request->all(), Auth::id());

                if (!empty($res['idempotente'])) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Desembolso ya procesado (idempotencia)',
                        'data' => $res['resultado'],
                    ]);
                }

                $formatted = $this->formatCredito($res['credito']);
                $formatted['medios_desembolso'] = $res['medios'];
                $formatted['diario_id'] = $res['diario']->id;

                IdempotencyKey::guardar(
                    (string) $request->idempotency_key,
                    'desembolso',
                    $credito->id,
                    $res['movimiento']->id,
                    $formatted
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Crédito desembolsado exitosamente',
                    'data' => $formatted,
                    'medios' => $res['medios'],
                    'diario_id' => $res['diario']->id,
                ], 200);
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\RuntimeException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            } catch (\Exception $e) {
                Log::error('Error al desembolsar crédito (mixto): ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'request' => $request->all(),
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Error al desembolsar el crédito',
                    'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor',
                ], 500);
            }
        }

        // Asegurar período contable abierto para desembolso simple
        try {
            $fechaDesem = $request->filled('fecha') ? substr((string) $request->fecha, 0, 10) : now()->toDateString();
            app(\App\Services\Contabilidad\PeriodoContableService::class)->asegurarPeriodoAbierto($fechaDesem, $credito->sucursal_id);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        // Validar estado (debe ser 'aprobado' o 'solicitado' para permitir desembolso directo)
        if (!in_array($credito->estado, ['aprobado', 'solicitado'])) {
            return response()->json([
                'success' => false,
                'message' => "No se puede desembolsar un crédito con estado '{$credito->estado}'. Debe estar 'aprobado' o 'solicitado'"
            ], 422);
        }

        // Validar que no se haya desembolsado ya
        if ($credito->monto_desembolsado && $credito->monto_desembolsado > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Este crédito ya ha sido desembolsado'
            ], 422);
        }

        // Validar idempotency_key
        $idempotencyKey = $request->idempotency_key;
        if (IdempotencyKey::existe($idempotencyKey)) {
            // Si ya existe, retornar el resultado guardado
            $resultado = IdempotencyKey::obtenerResultado($idempotencyKey);
            if ($resultado) {
                return response()->json([
                    'success' => true,
                    'message' => 'Desembolso ya procesado (idempotencia)',
                    'data' => $resultado
                ]);
            }
        }

        try {
            DB::beginTransaction();

            // Generar número único de movimiento
            $numeroMovimiento = 'DES-' . str_pad($credito->id, 6, '0', STR_PAD_LEFT) . '-' . now()->format('YmdHis');

            // Crear movimiento en kardex
            $movimiento = CreditoMovimiento::create([
                'credito_prendario_id' => $credito->id,
                'usuario_id' => Auth::id(),
                'sucursal_id' => $credito->sucursal_id,
                'cuota_id' => null,
                'numero_movimiento' => $numeroMovimiento,
                'numero_recibo' => $request->referencia_desembolso,
                'tipo_movimiento' => 'desembolso',
                'numero_cuota' => 0,
                'fecha_movimiento' => now(),
                'fecha_registro' => now(),
                'monto_total' => $credito->monto_aprobado,
                'capital' => $credito->monto_aprobado,
                'interes' => 0,
                'mora' => 0,
                'otros_cargos' => 0,
                'saldo_capital' => $credito->monto_aprobado,
                'saldo_interes' => 0,
                'saldo_mora' => 0,
                'forma_pago' => $request->forma_desembolso,
                'concepto' => 'Desembolso inicial del crédito',
                'observaciones' => $request->referencia_desembolso ? "Referencia: {$request->referencia_desembolso}" : null,
                'estado' => 'activo',
                'moneda' => 'GTQ',
                'tipo_cambio' => 1,
            ]);

            // Actualizar crédito
            $datosDesembolso = [
                'estado' => 'vigente',
                'fecha_desembolso' => now(),
                'monto_desembolsado' => $credito->monto_aprobado,
                'cajero_id' => Auth::id(),
            ];
            if ($credito->reglas_calculo_json === null && $credito->plan_interes_id) {
                $snapshotMotor = app(CreditEngineResolver::class)
                    ->construirSnapshotParaDesembolso($credito->planInteres);
                if ($snapshotMotor !== null) {
                    $datosDesembolso['reglas_calculo_json'] = $snapshotMotor;
                }
            }
            $credito->update($datosDesembolso);

            // Recalcular saldos desde kardex
            $credito->recalcularSaldosDesdeKardex();

            // Guardar idempotency_key
            $creditoFresh = $credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos']);
            $resultado = $this->formatCredito($creditoFresh);

            IdempotencyKey::guardar(
                $idempotencyKey,
                'desembolso',
                $credito->id,
                $movimiento->id,
                $resultado
            );

            // Registrar asiento contable automático
            try {
                $this->contabilidadService->registrarAsiento('credito_desembolso', [
                    'sucursal_id' => $credito->sucursal_id,
                    'usuario_id' => Auth::id(),
                    'monto' => $credito->monto_aprobado,
                    'monto_capital' => $credito->monto_aprobado,
                    'monto_desembolsado' => $credito->monto_aprobado,
                    'credito_prendario_id' => $credito->id,
                    'movimiento_credito_id' => $movimiento->id,
                    'numero_documento' => $movimiento->numero_movimiento,
                    'glosa' => "Desembolso crédito #{$credito->numero_credito} - {$credito->cliente->nombres}",
                    'fecha_documento' => $movimiento->fecha_movimiento,
                ]);
            } catch (\Exception $contError) {
                Log::warning('Error al registrar asiento contable para desembolso: ' . $contError->getMessage());
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Crédito desembolsado exitosamente',
                'data' => $resultado
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al desembolsar crédito: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al desembolsar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Registrar pago de cuota
     */
    public function pagar(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'cuota_id' => 'required|exists:credito_plan_pagos,id',
            'monto_capital' => 'nullable|numeric|min:0',
            'monto_interes' => 'nullable|numeric|min:0',
            'monto_mora' => 'nullable|numeric|min:0',
            'forma_pago' => 'required|in:efectivo,transferencia,cheque,tarjeta_debito,tarjeta_credito,deposito_bancario,mixto',
            'referencia' => 'nullable|string|max:100',
            'idempotency_key' => 'required|string|max:255',
            'es_pago_completo' => 'nullable|boolean',
        ], [
            'cuota_id.required' => 'El ID de la cuota es requerido',
            'cuota_id.exists' => 'La cuota no existe',
            'forma_pago.required' => 'La forma de pago es requerida',
            'idempotency_key.required' => 'El idempotency_key es requerido',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Recalcular mora antes de procesar pago para que mora_pendiente esté actualizado
        app(\App\Services\MoraService::class)->recalcularMoraCredito($credito);
        $credito->refresh();
        $cuota = CreditoPlanPago::where('id', $request->cuota_id)
            ->where('credito_prendario_id', $credito->id)
            ->first();

        // Validar estado del crédito
        if (!in_array($credito->estado, ['vigente', 'en_mora', 'vencido'])) {
            return response()->json([
                'success' => false,
                'message' => "No se puede registrar un pago en un crédito con estado '{$credito->estado}'"
            ], 422);
        }

        if (!$cuota) {
            return response()->json([
                'success' => false,
                'message' => 'La cuota no pertenece a este crédito'
            ], 404);
        }

        // Validar estado de la cuota
        if (!in_array($cuota->estado, ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])) {
            return response()->json([
                'success' => false,
                'message' => "No se puede pagar una cuota con estado '{$cuota->estado}'"
            ], 422);
        }

        // Validar idempotency_key
        $idempotencyKey = $request->idempotency_key;
        if (IdempotencyKey::existe($idempotencyKey)) {
            $resultado = IdempotencyKey::obtenerResultado($idempotencyKey);
            if ($resultado) {
                return response()->json([
                    'success' => true,
                    'message' => 'Pago ya procesado (idempotencia)',
                    'data' => $resultado
                ]);
            }
        }

        try {
            DB::beginTransaction();

            // Calcular montos
            $esPagoCompleto = $request->boolean('es_pago_completo', true);

            if ($esPagoCompleto) {
                // Pago completo: usar montos pendientes de la cuota
                $montoCapital = $cuota->capital_pendiente;
                $montoInteres = $cuota->interes_pendiente;
                $montoMora = $cuota->mora_pendiente;
            } else {
                // Pago parcial: usar montos proporcionados
                $montoCapital = $request->monto_capital ?? 0;
                $montoInteres = $request->monto_interes ?? 0;
                $montoMora = $request->monto_mora ?? 0;

                // Validar que no exceda lo pendiente
                if ($montoCapital > $cuota->capital_pendiente ||
                    $montoInteres > $cuota->interes_pendiente ||
                    $montoMora > $cuota->mora_pendiente) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Los montos exceden lo pendiente de la cuota'
                    ], 422);
                }
            }

            $montoTotal = $montoCapital + $montoInteres + $montoMora;

            if ($montoTotal <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'El monto total debe ser mayor a cero'
                ], 422);
            }

            // Generar número único de movimiento
            $numeroMovimiento = 'PAG-' . str_pad($credito->id, 6, '0', STR_PAD_LEFT) . '-' .
                                str_pad($cuota->numero_cuota, 3, '0', STR_PAD_LEFT) . '-' .
                                now()->format('YmdHis');

            // Calcular saldos después del pago
            $saldoCapitalDespues = $credito->capital_pendiente - $montoCapital;
            $saldoInteresDespues = ($credito->interes_generado - $credito->interes_pagado) - $montoInteres;
            $saldoMoraDespues = ($credito->mora_generada - $credito->mora_pagada) - $montoMora;

            // Crear movimiento en kardex
            $movimiento = CreditoMovimiento::create([
                'credito_prendario_id' => $credito->id,
                'usuario_id' => Auth::id(),
                'sucursal_id' => $credito->sucursal_id,
                'cuota_id' => $cuota->id,
                'numero_movimiento' => $numeroMovimiento,
                'numero_recibo' => $request->referencia,
                'tipo_movimiento' => $esPagoCompleto ? 'pago' : 'pago_parcial',
                'numero_cuota' => $cuota->numero_cuota,
                'fecha_movimiento' => now(),
                'fecha_registro' => now(),
                'monto_total' => $montoTotal,
                'capital' => $montoCapital,
                'interes' => $montoInteres,
                'mora' => $montoMora,
                'otros_cargos' => 0,
                'saldo_capital' => $saldoCapitalDespues,
                'saldo_interes' => $saldoInteresDespues,
                'saldo_mora' => $saldoMoraDespues,
                'forma_pago' => $request->forma_pago,
                'concepto' => "Pago de cuota {$cuota->numero_cuota}",
                'observaciones' => $request->referencia ? "Referencia: {$request->referencia}" : null,
                'estado' => 'activo',
                'moneda' => 'GTQ',
                'tipo_cambio' => 1,
            ]);

            // Actualizar cuota
            $capitalPagadoNuevo = $cuota->capital_pagado + $montoCapital;
            $interesPagadoNuevo = $cuota->interes_pagado + $montoInteres;
            $moraPagadaNueva = $cuota->mora_pagada + $montoMora;
            $montoTotalPagadoNuevo = $cuota->monto_total_pagado + $montoTotal;

            $capitalPendienteNuevo = $cuota->capital_proyectado - $capitalPagadoNuevo;
            $interesPendienteNuevo = $cuota->interes_proyectado - $interesPagadoNuevo;
            $moraPendienteNueva = $cuota->mora_proyectada - $moraPagadaNueva;
            $montoPendienteNuevo = $cuota->monto_cuota_proyectado - $montoTotalPagadoNuevo;

            // Determinar nuevo estado de la cuota
            $nuevoEstadoCuota = 'pagada_parcial';
            if ($montoPendienteNuevo <= 0) {
                $nuevoEstadoCuota = 'pagada';
            }

            $cuota->update([
                'capital_pagado' => $capitalPagadoNuevo,
                'interes_pagado' => $interesPagadoNuevo,
                'mora_pagada' => $moraPagadaNueva,
                'monto_total_pagado' => $montoTotalPagadoNuevo,
                'capital_pendiente' => $capitalPendienteNuevo,
                'interes_pendiente' => $interesPendienteNuevo,
                'mora_pendiente' => $moraPendienteNueva,
                'monto_pendiente' => $montoPendienteNuevo,
                'estado' => $nuevoEstadoCuota,
                'fecha_pago' => $nuevoEstadoCuota === 'pagada' ? now() : null,
                'usuario_pago_id' => Auth::id(),
                'ultimo_movimiento_id' => $movimiento->id,
            ]);

            // Recalcular saldos del crédito desde kardex
            $credito->recalcularSaldosDesdeKardex();

            // Verificar si todas las cuotas están pagadas
            $cuotasPendientes = $credito->planPagos()
                ->whereIn('estado', ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])
                ->count();

            if ($cuotasPendientes === 0) {
                $credito->update([
                    'estado' => 'rescatado',
                    'fecha_cancelacion' => now(),
                ]);
            }

            // Actualizar fecha de último pago
            $credito->update([
                'fecha_ultimo_pago' => now(),
            ]);

            // Guardar idempotency_key
            $creditoFresh = $credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos', 'movimientos']);
            $resultado = $this->formatCredito($creditoFresh);

            IdempotencyKey::guardar(
                $idempotencyKey,
                'pago',
                $credito->id,
                $movimiento->id,
                $resultado
            );

            // Registrar asientos contables automáticos (capital, interés, mora)
            try {
                if ($montoCapital > 0) {
                    $this->contabilidadService->registrarAsiento('credito_pago_capital', [
                        'sucursal_id' => $credito->sucursal_id,
                        'usuario_id' => Auth::id(),
                        'monto' => $montoCapital,
                        'monto_capital' => $montoCapital,
                        'credito_id' => $credito->id,
                        'credito_prendario_id' => $credito->id,
                        'movimiento_credito_id' => $movimiento->id,
                        'numero_documento' => $movimiento->numero_movimiento,
                        'glosa' => "Pago capital crédito #{$credito->numero_credito} - Cuota {$cuota->numero_cuota}",
                        'fecha_documento' => $movimiento->fecha_movimiento,
                    ]);
                }

                if ($montoInteres > 0) {
                    $this->contabilidadService->registrarAsiento('credito_pago_interes', [
                        'sucursal_id' => $credito->sucursal_id,
                        'usuario_id' => Auth::id(),
                        'monto' => $montoInteres,
                        'monto_interes' => $montoInteres,
                        'monto_intereses' => $montoInteres,
                        'credito_id' => $credito->id,
                        'credito_prendario_id' => $credito->id,
                        'movimiento_credito_id' => $movimiento->id,
                        'numero_documento' => $movimiento->numero_movimiento,
                        'glosa' => "Pago interés crédito #{$credito->numero_credito} - Cuota {$cuota->numero_cuota}",
                        'fecha_documento' => $movimiento->fecha_movimiento,
                    ]);
                }

                if ($montoMora > 0) {
                    $this->contabilidadService->registrarAsiento('credito_pago_mora', [
                        'sucursal_id' => $credito->sucursal_id,
                        'usuario_id' => Auth::id(),
                        'monto' => $montoMora,
                        'monto_mora' => $montoMora,
                        'credito_id' => $credito->id,
                        'credito_prendario_id' => $credito->id,
                        'movimiento_credito_id' => $movimiento->id,
                        'numero_documento' => $movimiento->numero_movimiento,
                        'glosa' => "Pago mora crédito #{$credito->numero_credito} - Cuota {$cuota->numero_cuota}",
                        'fecha_documento' => $movimiento->fecha_movimiento,
                    ]);
                }
            } catch (\Exception $contError) {
                Log::warning('Error al registrar asientos contables para pago: ' . $contError->getMessage());
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pago registrado exitosamente',
                'data' => $resultado
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al registrar pago: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al registrar el pago',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    // ============================================
    // FASE 3: ESTADOS Y APROBACIONES
    // ============================================

    /**
     * Aprobar crédito (Estado: solicitado/en_analisis → aprobado)
     */
    public function aprobar(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'observaciones' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Validar estado actual
        if (!in_array($credito->estado, [EstadoCredito::SOLICITADO->value, EstadoCredito::EN_ANALISIS->value])) {
            return response()->json([
                'success' => false,
                'message' => "No se puede aprobar un crédito con estado '{$credito->estado}'. Debe estar 'solicitado' o 'en_analisis'"
            ], 422);
        }

        // Validar transición
        if (!EstadoCredito::transicionValida($credito->estado, EstadoCredito::APROBADO->value)) {
            return response()->json([
                'success' => false,
                'message' => "Transición no válida: de '{$credito->estado}' a 'aprobado'"
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Actualizar crédito
            $credito->update([
                'estado' => EstadoCredito::APROBADO->value,
                'fecha_aprobacion' => now(),
                'analista_id' => Auth::id(),
                'observaciones' => $request->observaciones ?
                    ($credito->observaciones ? $credito->observaciones . "\n\nAprobado: " . $request->observaciones :
                     "Aprobado: " . $request->observaciones) :
                    $credito->observaciones,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Crédito aprobado exitosamente',
                'data' => $this->formatCredito($credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos']))
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al aprobar crédito: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'credito_id' => $id
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al aprobar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Rechazar crédito (Estado: solicitado/en_analisis → rechazado)
     */
    public function rechazar(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'motivo_rechazo' => 'required|string|max:1000',
        ], [
            'motivo_rechazo.required' => 'El motivo del rechazo es requerido',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        // Validar estado actual
        if (!in_array($credito->estado, [EstadoCredito::SOLICITADO->value, EstadoCredito::EN_ANALISIS->value])) {
            return response()->json([
                'success' => false,
                'message' => "No se puede rechazar un crédito con estado '{$credito->estado}'. Debe estar 'solicitado' o 'en_analisis'"
            ], 422);
        }

        // Validar transición
        if (!EstadoCredito::transicionValida($credito->estado, EstadoCredito::RECHAZADO->value)) {
            return response()->json([
                'success' => false,
                'message' => "Transición no válida: de '{$credito->estado}' a 'rechazado'"
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Actualizar crédito
            $credito->update([
                'estado' => EstadoCredito::RECHAZADO->value,
                'fecha_analisis' => now(),
                'analista_id' => Auth::id(),
                'motivo_rechazo' => $request->motivo_rechazo,
                'observaciones' => $request->motivo_rechazo,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Crédito rechazado exitosamente',
                'data' => $this->formatCredito($credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos']))
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al rechazar crédito: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'credito_id' => $id
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al rechazar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Obtener transiciones válidas para un crédito
     */
    public function getTransiciones(string $id): JsonResponse
    {
        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        $transiciones = EstadoCredito::transicionesDesde($credito->estado);

        $transicionesFormateadas = array_map(function ($estado) {
            $enum = EstadoCredito::from($estado);
            return [
                'valor' => $estado,
                'etiqueta' => $enum->etiqueta(),
                'color' => $enum->color(),
            ];
        }, $transiciones);

            return response()->json([
                'success' => true,
                'data' => [
                    'estado_actual' => $credito->estado,
                    'transiciones_disponibles' => $transicionesFormateadas,
                ]
            ]);
    }

    // ============================================
    // FASE 4: AUDITORÍA Y ANULACIÓN
    // ============================================

    /**
     * Obtener historial de auditoría de un crédito
     */
    public function getAuditoria(string $id): JsonResponse
    {
        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        $auditoria = AuditoriaCredito::porCredito($credito->id)
            ->recientes()
            ->with('usuario:id,name,email')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $auditoria->map(function ($registro) {
                return [
                    'id' => (string) $registro->id,
                    'accion' => $registro->accion,
                    'campo_modificado' => $registro->campo_modificado,
                    'valor_anterior' => $registro->valor_anterior,
                    'valor_nuevo' => $registro->valor_nuevo,
                    'observaciones' => $registro->observaciones,
                    'usuario' => $registro->usuario ? [
                        'id' => (string) $registro->usuario->id,
                        'nombre' => $registro->usuario->name,
                        'email' => $registro->usuario->email,
                    ] : null,
                    'ip_address' => $registro->ip_address,
                    'fecha' => $registro->created_at->toISOString(),
                ];
            })
        ]);
    }

    /**
     * Anular movimiento (Estado: activo → anulado)
     */
    public function anularMovimiento(Request $request, string $id, string $movimientoId): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'No autenticado'], 401);
        }

        if (!in_array($user->rol, ['superadmin', 'administrador']) && !$user->hasPermission('creditos', 'cancelar') && !$user->hasPermission('creditos', 'anular_movimiento')) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permisos para anular movimientos de crédito'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'motivo' => 'required|string|max:1000',
            'idempotency_key' => 'required|string|max:255',
        ], [
            'motivo.required' => 'El motivo de anulación es requerido',
            'idempotency_key.required' => 'El idempotency_key es requerido',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $credito = CreditoPrendario::find($id);

        if (!$credito) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito prendario no encontrado'
            ], 404);
        }

        $movimiento = CreditoMovimiento::where('id', $movimientoId)
            ->where('credito_prendario_id', $credito->id)
            ->first();

        if (!$movimiento) {
            return response()->json([
                'success' => false,
                'message' => 'Movimiento no encontrado o no pertenece a este crédito'
            ], 404);
        }

        // Validar estado del movimiento
        if ($movimiento->estado !== 'activo') {
            return response()->json([
                'success' => false,
                'message' => "No se puede anular un movimiento con estado '{$movimiento->estado}'. Debe estar 'activo'"
            ], 422);
        }

        // Validar que no sea un desembolso (no se pueden anular desembolsos)
        if ($movimiento->tipo_movimiento === 'desembolso') {
            return response()->json([
                'success' => false,
                'message' => 'No se pueden anular movimientos de desembolso'
            ], 422);
        }

        // Validar idempotency_key
        $idempotencyKey = $request->idempotency_key;
        if (IdempotencyKey::existe($idempotencyKey)) {
            $resultado = IdempotencyKey::obtenerResultado($idempotencyKey);
            if ($resultado) {
                return response()->json([
                    'success' => true,
                    'message' => 'Anulación ya procesada (idempotencia)',
                    'data' => $resultado
                ]);
            }
        }

        try {
            DB::beginTransaction();

            // Actualizar movimiento: marcar como anulado
            $movimiento->update([
                'estado' => 'anulado',
                'reversado_por' => Auth::id(),
                'fecha_reversion' => now(),
                'motivo_reversion' => $request->motivo,
            ]);

            // Revertir impacto en plan de pagos para CUALQUIER tipo de cobro
            // (antes solo 'pago'/'pago_parcial' → renovación/abono dejaba interés/mora como "pagados")
            $tiposCobro = ['pago', 'pago_parcial', 'pago_total', 'pago_adelantado', 'pago_interes', 'renovacion'];
            if (in_array($movimiento->tipo_movimiento, $tiposCobro, true)) {
                if ($movimiento->cuota_id) {
                    $cuota = CreditoPlanPago::find($movimiento->cuota_id);
                    if ($cuota) {
                        $cuota->capital_pagado = max(0, (float) $cuota->capital_pagado - (float) $movimiento->capital);
                        $cuota->interes_pagado = max(0, (float) $cuota->interes_pagado - (float) $movimiento->interes);
                        $cuota->mora_pagada = max(0, (float) $cuota->mora_pagada - (float) $movimiento->mora);
                        $cuota->otros_cargos_pagados = max(0, (float) ($cuota->otros_cargos_pagados ?? 0) - (float) ($movimiento->otros_cargos ?? 0));
                        $cuota->monto_total_pagado = max(
                            0,
                            (float) $cuota->capital_pagado
                            + (float) $cuota->interes_pagado
                            + (float) $cuota->mora_pagada
                            + (float) ($cuota->otros_cargos_pagados ?? 0)
                        );
                        $cuota->capital_pendiente = max(0, (float) $cuota->capital_proyectado - (float) $cuota->capital_pagado);
                        $cuota->interes_pendiente = max(0, (float) $cuota->interes_proyectado - (float) $cuota->interes_pagado);
                        $cuota->mora_pendiente = max(0, (float) ($cuota->mora_proyectada ?? 0) - (float) $cuota->mora_pagada);
                        $cuota->otros_cargos_pendientes = max(0, (float) ($cuota->otros_cargos_proyectados ?? 0) - (float) ($cuota->otros_cargos_pagados ?? 0));
                        $cuota->monto_pendiente = max(
                            0,
                            (float) $cuota->capital_pendiente
                            + (float) $cuota->interes_pendiente
                            + (float) $cuota->mora_pendiente
                            + (float) ($cuota->otros_cargos_pendientes ?? 0)
                        );

                        if ($cuota->monto_pendiente <= 0.01) {
                            $cuota->estado = 'pagada';
                        } elseif ($cuota->monto_total_pagado > 0.01) {
                            $cuota->estado = 'pagada_parcial';
                            $cuota->fecha_pago = null;
                        } else {
                            $cuota->fecha_pago = null;
                            if ((int) ($cuota->dias_mora ?? 0) > 0) {
                                $cuota->estado = 'en_mora';
                            } elseif ($cuota->fecha_vencimiento && now()->gt($cuota->fecha_vencimiento)) {
                                $cuota->estado = 'vencida';
                            } else {
                                $cuota->estado = 'pendiente';
                            }
                        }
                        $cuota->save();
                    }
                } else {
                    // Movimientos sin cuota_id (renovación/abono): devolver montos a cuotas abiertas
                    $restanteInteres = (float) $movimiento->interes;
                    $restanteMora = (float) $movimiento->mora;
                    $restanteCapital = (float) $movimiento->capital;
                    $restanteOtros = (float) ($movimiento->otros_cargos ?? 0);

                    $cuotas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                        ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial', 'pagada', 'renovada'])
                        ->orderBy('numero_cuota', 'desc')
                        ->get();

                    foreach ($cuotas as $cuota) {
                        if ($restanteInteres <= 0.009 && $restanteMora <= 0.009 && $restanteCapital <= 0.009 && $restanteOtros <= 0.009) {
                            break;
                        }

                        $revInteres = min($restanteInteres, (float) ($cuota->interes_pagado ?? 0));
                        $revMora = min($restanteMora, (float) ($cuota->mora_pagada ?? 0));
                        $revCapital = min($restanteCapital, (float) ($cuota->capital_pagado ?? 0));
                        $revOtros = min($restanteOtros, (float) ($cuota->otros_cargos_pagados ?? 0));

                        if ($revInteres + $revMora + $revCapital + $revOtros <= 0) {
                            continue;
                        }

                        $cuota->interes_pagado = max(0, (float) $cuota->interes_pagado - $revInteres);
                        $cuota->mora_pagada = max(0, (float) $cuota->mora_pagada - $revMora);
                        $cuota->capital_pagado = max(0, (float) $cuota->capital_pagado - $revCapital);
                        $cuota->otros_cargos_pagados = max(0, (float) ($cuota->otros_cargos_pagados ?? 0) - $revOtros);
                        $cuota->interes_pendiente = max(0, (float) $cuota->interes_proyectado - (float) $cuota->interes_pagado);
                        $cuota->mora_pendiente = max(0, (float) ($cuota->mora_proyectada ?? 0) - (float) $cuota->mora_pagada);
                        $cuota->capital_pendiente = max(0, (float) $cuota->capital_proyectado - (float) $cuota->capital_pagado);
                        $cuota->otros_cargos_pendientes = max(0, (float) ($cuota->otros_cargos_proyectados ?? 0) - (float) ($cuota->otros_cargos_pagados ?? 0));
                        $cuota->monto_total_pagado = (float) $cuota->capital_pagado + (float) $cuota->interes_pagado + (float) $cuota->mora_pagada + (float) ($cuota->otros_cargos_pagados ?? 0);
                        $cuota->monto_pendiente = (float) $cuota->capital_pendiente + (float) $cuota->interes_pendiente + (float) $cuota->mora_pendiente + (float) ($cuota->otros_cargos_pendientes ?? 0);

                        if ($cuota->estado === 'renovada' && $cuota->monto_pendiente > 0.01) {
                            if ((int) ($cuota->dias_mora ?? 0) > 0) {
                                $cuota->estado = 'en_mora';
                            } elseif ($cuota->fecha_vencimiento && now()->gt($cuota->fecha_vencimiento)) {
                                $cuota->estado = 'vencida';
                            } else {
                                $cuota->estado = 'pendiente';
                            }
                            $cuota->fecha_pago = null;
                        } elseif ($cuota->monto_pendiente <= 0.01) {
                            $cuota->estado = 'pagada';
                        } elseif ($cuota->monto_total_pagado > 0.01) {
                            $cuota->estado = 'pagada_parcial';
                            $cuota->fecha_pago = null;
                        } else {
                            $cuota->fecha_pago = null;
                            if ((int) ($cuota->dias_mora ?? 0) > 0) {
                                $cuota->estado = 'en_mora';
                            } elseif ($cuota->fecha_vencimiento && now()->gt($cuota->fecha_vencimiento)) {
                                $cuota->estado = 'vencida';
                            } else {
                                $cuota->estado = 'pendiente';
                            }
                        }

                        $cuota->save();
                        $restanteInteres -= $revInteres;
                        $restanteMora -= $revMora;
                        $restanteCapital -= $revCapital;
                        $restanteOtros -= $revOtros;
                    }

                    // Si el movimiento anulado fue una RENOVACIÓN, eliminar las cuotas futuras que esa renovación creó al final del plan
                    // para evitar que el capital y el interés proyectado se dupliquen.
                    if ($movimiento->tipo_movimiento === 'renovacion') {
                        $periodosRenovados = 1;
                        if (preg_match('/RENOVACIÓN\s+(\d+)\s+período/iu', (string) $movimiento->observaciones, $matches)) {
                            $periodosRenovados = max(1, (int) $matches[1]);
                        }

                        $cuotasRefinanciamiento = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                            ->where('tipo_modificacion', 'refinanciamiento')
                            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora'])
                            ->where('monto_total_pagado', '<=', 0.01)
                            ->orderBy('numero_cuota', 'desc')
                            ->limit($periodosRenovados)
                            ->get();

                        foreach ($cuotasRefinanciamiento as $cuotaExtra) {
                            // Nunca eliminar la única cuota del crédito
                            if (CreditoPlanPago::where('credito_prendario_id', $credito->id)->count() > 1) {
                                $cuotaExtra->delete();
                            }
                        }

                        // Redistribuir el capital real pendiente entre las cuotas activas restantes para que jamás supere el capital prestado
                        $cuotasActivasRestantes = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                            ->whereIn('estado', ['pendiente', 'vencida', 'en_mora', 'pagada_parcial'])
                            ->orderBy('numero_cuota', 'asc')
                            ->get();

                        $conteoActivas = $cuotasActivasRestantes->count();
                        if ($conteoActivas > 0) {
                            $capitalRealPendiente = max(0, (float) $credito->monto_aprobado - (float) $credito->capital_pagado);
                            $capitalPorCuota = round($capitalRealPendiente / $conteoActivas, 2);

                            foreach ($cuotasActivasRestantes as $ca) {
                                $ca->capital_proyectado = $capitalPorCuota + (float) ($ca->capital_pagado ?? 0);
                                $ca->capital_pendiente = $capitalPorCuota;
                                $ca->monto_cuota_proyectado = $ca->capital_proyectado + (float) $ca->interes_proyectado + (float) ($ca->otros_cargos_proyectados ?? 0);
                                $ca->monto_pendiente = $ca->capital_pendiente + (float) $ca->interes_pendiente + (float) ($ca->mora_pendiente ?? 0) + (float) ($ca->otros_cargos_pendientes ?? 0);
                                $ca->save();
                            }
                        }

                        // Restaurar fecha_vencimiento y numero_cuotas del crédito según la última cuota válida
                        $ultimaCuotaValida = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                            ->whereNotIn('estado', ['cancelada'])
                            ->orderBy('numero_cuota', 'desc')
                            ->first();

                        if ($ultimaCuotaValida) {
                            $credito->fecha_vencimiento = $ultimaCuotaValida->fecha_vencimiento;
                            $credito->numero_cuotas = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                                ->whereNotIn('estado', ['cancelada'])
                                ->count();
                            $credito->save();
                        }
                    }
                }
            }

            // Recalcular saldos del crédito desde kardex (excluyendo el movimiento anulado)
            $credito->recalcularSaldosDesdeKardex();

            // Crear movimiento de reverso
            $numeroMovimientoReverso = 'REV-' . str_pad($credito->id, 6, '0', STR_PAD_LEFT) . '-' . now()->format('YmdHis');

            $movimientoReverso = CreditoMovimiento::create([
                'credito_prendario_id' => $credito->id,
                'usuario_id' => Auth::id(),
                'sucursal_id' => $credito->sucursal_id,
                'cuota_id' => $movimiento->cuota_id,
                'numero_movimiento' => $numeroMovimientoReverso,
                'tipo_movimiento' => 'reversion',
                'numero_cuota' => $movimiento->numero_cuota,
                'fecha_movimiento' => now(),
                'fecha_registro' => now(),
                'monto_total' => -$movimiento->monto_total,
                'capital' => -$movimiento->capital,
                'interes' => -$movimiento->interes,
                'mora' => -$movimiento->mora,
                'otros_cargos' => -$movimiento->otros_cargos,
                'saldo_capital' => $credito->capital_pendiente,
                'saldo_interes' => $credito->interes_generado - $credito->interes_pagado,
                'saldo_mora' => $credito->mora_generada - $credito->mora_pagada,
                'forma_pago' => $movimiento->forma_pago,
                'concepto' => "Reversión de movimiento {$movimiento->numero_movimiento}",
                'observaciones' => "Motivo: {$request->motivo}",
                'estado' => 'activo',
                'movimiento_reversa_id' => $movimiento->id,
                'moneda' => 'GTQ',
                'tipo_cambio' => 1,
            ]);

            $cajaReversion = null;
            if (in_array($movimiento->tipo_movimiento, ['pago', 'pago_parcial', 'pago_total', 'pago_adelantado', 'pago_interes'], true)) {
                $cajaReversion = \App\Services\CajaService::revertirPagoCredito(
                    $movimiento,
                    $credito,
                    (string) $request->motivo
                );
            }

            // Sincronizar Contabilidad: agrupar el orWhere para no anular otro asiento
            $diario = \App\Models\Contabilidad\CtbDiario::where(function ($q) use ($movimiento) {
                $q->where('movimiento_credito_id', $movimiento->id)
                    ->orWhere('numero_documento', $movimiento->numero_movimiento);
            })->first();

            if ($diario && $diario->estado !== 'anulado') {
                try {
                    app(\App\Services\ContabilidadAutomaticaService::class)->anularAsiento(
                        $diario->id,
                        'Anulación de movimiento de crédito #' . $credito->numero_credito . ': ' . $request->motivo,
                        Auth::id()
                    );
                } catch (\Exception $ce) {
                    Log::warning('No se pudo anular asiento contable automático: ' . $ce->getMessage());
                }
            }

            // Registrar auditoría
            AuditoriaCredito::registrar(
                $credito->id,
                'movimiento_anulado',
                'estado',
                'activo',
                'anulado',
                "Movimiento {$movimiento->numero_movimiento} anulado. Motivo: {$request->motivo}"
            );

            // Guardar idempotency_key
            $creditoFresh = $credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos', 'movimientos']);
            $resultado = $this->formatCredito($creditoFresh);

            IdempotencyKey::guardar(
                $idempotencyKey,
                'anulacion',
                $credito->id,
                $movimientoReverso->id,
                $resultado
            );

            DB::commit();

            try {
                app(\App\Services\NotificacionService::class)->notificar([
                    'sucursal_id' => $credito->sucursal_id,
                    'rol_destino' => 'administrador',
                    'tipo' => 'ANULACION',
                    'titulo' => "Movimiento anulado (#{$credito->numero_credito})",
                    'mensaje' => "Se anuló {$movimiento->numero_movimiento}. Motivo: {$request->motivo}",
                    'modulo' => 'creditos',
                    'referencia_id' => $credito->id,
                    'prioridad' => 'alta',
                ]);
            } catch (\Throwable) {
            }

            return response()->json([
                'success' => true,
                'message' => 'Movimiento anulado exitosamente',
                'data' => $resultado,
                'caja' => $cajaReversion,
            ], 200);

        } catch (\RuntimeException $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al anular movimiento: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'movimiento_id' => $movimientoId
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al anular el movimiento',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Eliminar un crédito prendario (soft delete con borrado en cascada)
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        try {
            $credito = CreditoPrendario::find($id);

            if (!$credito) {
                return response()->json([
                    'success' => false,
                    'message' => 'Crédito no encontrado'
                ], 404);
            }

            // Validar que el crédito pueda ser eliminado
            // No permitir eliminar créditos que ya fueron desembolsados o tienen pagos
            if ($credito->estado === EstadoCredito::VIGENTE->value ||
                $credito->estado === EstadoCredito::EN_MORA->value ||
                $credito->estado === EstadoCredito::VENCIDO->value) {

                $tieneMovimientos = CreditoMovimiento::where('credito_prendario_id', $credito->id)
                    ->where('estado', '!=', 'anulado')
                    ->exists();

                if ($tieneMovimientos) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No se puede eliminar un crédito que ya tiene movimientos registrados. Use la opción de anulación en su lugar.'
                    ], 422);
                }
            }

            DB::beginTransaction();

            try {
                // Registrar auditoría antes de eliminar
                $observaciones = 'Eliminación del crédito. Usuario: ' . (Auth::user()?->name ?? 'Desconocido');
                AuditoriaCredito::registrar(
                    (int) $credito->id,
                    'anulado',
                    'estado',
                    $credito->estado,
                    'anulado',
                    $observaciones,
                    Auth::id()
                );

                // Eliminar registros relacionados manualmente (los que no tienen cascade en BD)
                // Nota: prendas, credito_plan_pagos, credito_movimientos, auditoria_creditos
                // se eliminan automáticamente por cascade en la base de datos

                // Eliminar idempotency keys relacionadas (hard delete, son temporales)
                // Estas no tienen cascade porque son registros temporales
                IdempotencyKey::where('credito_prendario_id', $credito->id)->delete();

                // Las auditorías se mantienen para trazabilidad histórica
                // No se eliminan

                // Eliminar el crédito (soft delete)
                $credito->delete();

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Crédito eliminado exitosamente'
                ]);

            } catch (\Exception $e) {
                DB::rollBack();
                Log::error('Error al eliminar crédito: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'credito_id' => $id
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Error al eliminar el crédito',
                    'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
                ], 500);
            }

        } catch (\Exception $e) {
            Log::error('Error al eliminar crédito: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'credito_id' => $id
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar y descargar plan de pagos en PDF
     */
    public function descargarPlanPagos(string $id)
    {
        try {
            $credito = CreditoPrendario::with([
                'cliente',
                'sucursal',
                'gastos',
                'prendas.categoriaProducto',
                'planPagos' => function($query) {
                    $query->orderBy('numero_cuota', 'asc');
                }
            ])->findOrFail($id);

            $planPagos = $credito->planPagos;

            if ($planPagos->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este crédito no tiene plan de pagos registrado'
                ], 404);
            }

            // Calcular total de gastos para mostrar en el resumen
            $totalGastos = 0;
            if ($credito->gastos && $credito->gastos->count() > 0) {
                $totalGastos = $credito->gastos->sum(function ($gasto) {
                    return (float) ($gasto->pivot->valor_calculado ?? 0);
                });
            }

            $data = [
                'credito' => $credito,
                'cliente' => $credito->cliente,
                'sucursal' => $credito->sucursal,
                'prendas' => $credito->prendas,
                'planPagos' => $planPagos,
                'totalGastos' => $totalGastos,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
            ];

            $variante = request()->query('variante');
            $formatId = request()->query('format_id') ? (int) request()->query('format_id') : null;

            $docService = app(\App\Documents\DocumentService::class);
            $result = $docService->generate(
                tipoDocumento: 'plan_pagos',
                businessData: $data,
                formatId: $formatId,
                sucursalId: $credito->sucursal_id,
                varianteOverride: $variante
            );

            return response($result->content, 200, [
                'Content-Type' => $result->mimeType,
                'Content-Disposition' => (request()->query('download') ? 'attachment' : 'inline') . '; filename="' . $result->filename . '"',
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Crédito no encontrado para plan de pagos PDF: ' . $id);
            return response()->json([
                'success' => false,
                'message' => 'Crédito no encontrado'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar plan de pagos PDF: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el plan de pagos',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar y descargar contrato de crédito prendario en PDF
     */
    public function descargarContrato(string $id)
    {
        try {
            $credito = CreditoPrendario::with([
                'cliente',
                'sucursal',
                'prendas.categoriaProducto',
                'planPagos' => function($query) {
                    $query->orderBy('numero_cuota');
                }
            ])->findOrFail($id);

            // Formatear fecha en español
            Carbon::setLocale('es');
            $fechaContrato = Carbon::now();
            $meses = [
                1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
                5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
                9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'
            ];
            $fechaFormateada = $fechaContrato->day . ' de ' . $meses[$fechaContrato->month] . ' de ' . $fechaContrato->year;

            $data = [
                'credito' => $credito,
                'cliente' => $credito->cliente,
                'sucursal' => $credito->sucursal,
                'prendas' => $credito->prendas,
                'planPagos' => $credito->planPagos,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
                'fechaContrato' => $fechaFormateada,
            ];

            $variante = request()->query('variante');
            $formatId = request()->query('format_id') ? (int) request()->query('format_id') : null;

            $docService = app(\App\Documents\DocumentService::class);
            $result = $docService->generate(
                tipoDocumento: 'contrato_credito',
                businessData: $data,
                formatId: $formatId,
                sucursalId: $credito->sucursal_id,
                varianteOverride: $variante
            );

            return response($result->content, 200, [
                'Content-Type' => $result->mimeType,
                'Content-Disposition' => (request()->query('download') ? 'attachment' : 'inline') . '; filename="' . $result->filename . '"',
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Crédito no encontrado para contrato PDF: ' . $id);
            return response()->json([
                'success' => false,
                'message' => 'Crédito no encontrado'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar contrato PDF: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el contrato',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar recibo preliminar desde datos del wizard (antes de crear el crédito)
     */
    private function normalizarCodigoParaBarcode(?string $codigo): string
    {
        $normalizado = strtoupper(trim((string) $codigo));
        return preg_replace('/\s+/', '', $normalizado) ?: '';
    }

    public function generarReciboPreliminar(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'cliente' => 'required|array',
                'cliente.id' => 'required',
                'cliente.nombres' => 'required|string',
                'cliente.apellidos' => 'required|string',
                'cliente.dpi' => 'nullable|string',
                'cliente.telefono' => 'nullable|string',
                'prenda' => 'required|array',
                'prenda.descripcion_general' => 'required|string',
                'prenda.marca' => 'nullable|string',
                'prenda.modelo' => 'nullable|string',
                'prenda.codigo_prenda' => 'nullable|string',
                'credito' => 'required|array',
                'credito.numero_credito' => 'required|string',
                'credito.monto_aprobado' => 'required|numeric',
                'credito.tasa_interes' => 'required|numeric|gt:0',
                'credito.tipo_interes' => 'required|string',
                'credito.plazo_dias' => 'nullable|integer',
                'credito.numero_cuotas' => 'nullable|integer',
                'credito.fecha_desembolso' => 'nullable|date',
                'credito.fecha_vencimiento' => 'nullable|date',
                'tasacion' => 'nullable|array',
                'tasacion.valor_mercado' => 'nullable|numeric',
                'sucursal' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error de validación',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Obtener sucursal
            $sucursalId = $request->sucursal['id'] ?? '1';
            $sucursal = \App\Models\Sucursal::find($sucursalId);

            // Generar código de barras usando el mismo valor canónico del crédito
            $numeroCredito = $request->credito['numero_credito'];
            $barcodeValue = $this->normalizarCodigoParaBarcode($numeroCredito);
            if ($barcodeValue === '') {
                $barcodeValue = $numeroCredito;
            }

            $generator = new BarcodeGeneratorPNG();
            $barcodeData = $generator->getBarcode(
                $barcodeValue,
                $generator::TYPE_CODE_128,
                2,
                60
            );
            $barcodeImage = base64_encode($barcodeData);

            // Preparar datos para la vista
            // Preparar prenda con todas las propiedades necesarias para la vista
            $prendaData = array_merge($request->prenda, [
                'descripcion' => $request->prenda['descripcion_general'], // Alias para la vista
                'valor_tasacion' => $request->tasacion['valor_mercado'] ?? $request->credito['monto_aprobado'],
            ]);

            $data = [
                'credito' => (object) array_merge($request->credito, [
                    'numero_credito' => $numeroCredito,
                    'codigo_credito' => $numeroCredito, // Alias para compatibilidad
                    'valor_tasacion' => $request->tasacion['valor_mercado'] ?? $request->credito['monto_aprobado'],
                ]),
                'cliente' => (object) $request->cliente,
                'sucursal' => $sucursal,
                'prendas' => [(object) $prendaData],
                'barcodeImage' => $barcodeImage,
                'barcodeValue' => $barcodeValue,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
                'esPreliminar' => true,
            ];

            try {
                $docService = app(\App\Documents\DocumentService::class);
                $result = $docService->generate(
                    tipoDocumento: 'recibo_pago',
                    businessData: $data,
                    formatId: null,
                    sucursalId: $sucursal?->id
                );

                return response($result->content, 200, [
                    'Content-Type' => $result->mimeType,
                    'Content-Disposition' => 'attachment; filename="' . $result->filename . '"',
                ]);
            } catch (\Throwable $eDoc) {
                Log::warning('DocumentService recibo preliminar fallback: ' . $eDoc->getMessage());
                $pdf = Pdf::loadView('creditos.recibo', $data);
                $pdf->setPaper('letter', 'portrait');

                $nombreArchivo = 'Recibo_Preliminar_' . $numeroCredito . '_' . date('Ymd') . '.pdf';

                return $pdf->download($nombreArchivo);
            }

        } catch (\Exception $e) {
            Log::error('Error al generar recibo preliminar: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el recibo preliminar',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar contrato preliminar desde datos del wizard (antes de crear el crédito)
     */
    public function generarContratoPreliminar(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'cliente' => 'required|array',
                'cliente.id' => 'required',
                'cliente.nombres' => 'required|string',
                'cliente.apellidos' => 'required|string',
                'cliente.dpi' => 'nullable|string',
                'cliente.telefono' => 'nullable|string',
                'cliente.direccion' => 'nullable|string',
                'prenda' => 'required|array',
                'prenda.descripcion_general' => 'required|string',
                'prenda.marca' => 'nullable|string',
                'prenda.modelo' => 'nullable|string',
                'credito' => 'required|array',
                'credito.numero_credito' => 'required|string',
                'credito.monto_aprobado' => 'required|numeric',
                'credito.tasa_interes' => 'required|numeric|gt:0',
                'credito.tipo_interes' => 'required|string',
                'credito.plazo_dias' => 'nullable|integer',
                'credito.numero_cuotas' => 'nullable|integer',
                'credito.fecha_vencimiento' => 'nullable|date',
                'credito.dias_gracia' => 'nullable|integer',
                'tasacion' => 'nullable|array',
                'tasacion.valor_mercado' => 'nullable|numeric',
                'sucursal' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error de validación',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Obtener sucursal
            $sucursalId = $request->sucursal['id'] ?? '1';
            $sucursal = \App\Models\Sucursal::find($sucursalId);

            // Formatear fecha en español
            Carbon::setLocale('es');
            $fechaContrato = Carbon::now();
            $meses = [
                1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril',
                5 => 'mayo', 6 => 'junio', 7 => 'julio', 8 => 'agosto',
                9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'
            ];
            $fechaFormateada = $fechaContrato->day . ' de ' . $meses[$fechaContrato->month] . ' de ' . $fechaContrato->year;

            // Preparar datos para la vista
            $numeroCredito = $request->credito['numero_credito'];

            // Preparar prenda con todas las propiedades necesarias para la vista
            $prendaData = array_merge($request->prenda, [
                'descripcion' => $request->prenda['descripcion_general'], // Alias para la vista
                'valor_tasacion' => $request->tasacion['valor_mercado'] ?? $request->credito['monto_aprobado'] ?? 0,
            ]);

            // Preparar crédito con todas las propiedades necesarias
            $creditoData = array_merge($request->credito, [
                'codigo_credito' => $numeroCredito, // Alias para compatibilidad con la vista
                'fecha_vencimiento' => $request->credito['fecha_vencimiento'] ?? Carbon::now()->addDays($request->credito['plazo_dias'] ?? 30)->format('Y-m-d'),
                'dias_gracia' => $request->credito['dias_gracia'] ?? 0,
            ]);

            // Calcular plan de pagos preliminar para que el contrato tenga cuotas completas
            $tasaInteres = (float) ($request->credito['tasa_interes'] ?? 15);
            $tipoInteres = $request->credito['tipo_interes'] ?? 'mensual';
            $numeroCuotas = (int) ($request->credito['numero_cuotas'] ?? 1);
            $montoAprobado = (float) ($request->credito['monto_aprobado'] ?? 0);
            $diasGracia = (int) ($request->credito['dias_gracia'] ?? 0);
            $fechaDesembolso = isset($request->credito['fecha_desembolso']) ? Carbon::parse($request->credito['fecha_desembolso']) : Carbon::now();
            $fechaPrimerPago = isset($request->credito['fecha_primer_pago']) ? Carbon::parse($request->credito['fecha_primer_pago']) : null;

            $planIdPrelim = $request->credito['plan_interes_id'] ?? $request->credito['plan_id'] ?? null;
            $tasaPorPeriodo = $this->calcularTasaPorPeriodo($tasaInteres, $tipoInteres, $planIdPrelim);
            $interesPorCuota = round($montoAprobado * $tasaPorPeriodo, 2);
            $capitalPorCuota = round($montoAprobado / max(1, $numeroCuotas), 2);
            $diasEntreCuotas = $this->calcularDiasEntreCuotasPorTipo($tipoInteres);

            $planPagos = collect([]);
            $saldoCapital = $montoAprobado;

            for ($i = 1; $i <= $numeroCuotas; $i++) {
                $fechaBaseCuota = $fechaPrimerPago ? $fechaPrimerPago : $fechaDesembolso;
                $fechaVencimientoCuota = $this->calcularFechaVencimientoPorCuota(
                    $fechaBaseCuota,
                    $i,
                    $tipoInteres,
                    $diasEntreCuotas
                );

                if ($i === 1 && $diasGracia > 0 && !$fechaPrimerPago) {
                    $fechaVencimientoCuota->addDays($diasGracia);
                }

                $abonoCapital = ($i === $numeroCuotas) ? $saldoCapital : $capitalPorCuota;
                $totalCuota = round($abonoCapital + $interesPorCuota, 2);

                $planPagos->push((object)[
                    'numero_cuota' => $i,
                    'fecha_vencimiento' => $fechaVencimientoCuota->format('Y-m-d'),
                    'capital_proyectado' => $abonoCapital,
                    'interes_proyectado' => $interesPorCuota,
                    'mora_proyectada' => 0,
                    'otros_cargos_proyectados' => 0,
                    'monto_cuota_proyectado' => $totalCuota,
                    'capital_pendiente' => $abonoCapital,
                    'interes_pendiente' => $interesPorCuota,
                    'monto_pendiente' => $totalCuota,
                    'saldo_capital_credito' => round(max(0, $saldoCapital - $abonoCapital), 2),
                    'estado' => 'pendiente'
                ]);

                $saldoCapital -= $abonoCapital;
            }

            $data = [
                'credito' => (object) $creditoData,
                'cliente' => (object) $request->cliente,
                'sucursal' => $sucursal,
                'prendas' => [(object) $prendaData],
                'planPagos' => $planPagos,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
                'fechaContrato' => $fechaFormateada,
                'esPreliminar' => true,
            ];

            try {
                $docService = app(\App\Documents\DocumentService::class);
                $result = $docService->generate(
                    tipoDocumento: 'contrato_credito',
                    businessData: $data,
                    formatId: null,
                    sucursalId: $sucursal?->id
                );

                return response($result->content, 200, [
                    'Content-Type' => $result->mimeType,
                    'Content-Disposition' => 'attachment; filename="' . $result->filename . '"',
                ]);
            } catch (\Throwable $eDoc) {
                Log::warning('DocumentService contrato preliminar fallback: ' . $eDoc->getMessage());
                $pdf = Pdf::loadView('creditos.contrato', $data);
                $pdf->setPaper('letter', 'portrait');

                $nombreArchivo = 'Contrato_Preliminar_' . $request->credito['numero_credito'] . '_' . date('Ymd') . '.pdf';

                return $pdf->download($nombreArchivo);
            }

        } catch (\Exception $e) {
            Log::error('Error al generar contrato preliminar: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el contrato preliminar',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar plan de pagos preliminar desde datos del wizard (antes de crear el crédito)
     */
    /**
     * Simular plan de pagos (Retorna JSON)
     *
     * Ahora incluye cálculo de gastos si se proporcionan gas_ids
     */
    public function simularPlan(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'monto' => 'required|numeric|min:0',
                'tasa_interes' => 'required|numeric|gt:0',
                'tipo_interes' => 'required|string',
                'numero_cuotas' => 'required|integer|min:1',
                'porcentaje_descuento_interes' => 'nullable|numeric|min:0|max:100',
                'porcentaje_descuento' => 'nullable|numeric|min:0|max:100',
                'descuento_interes_motivo' => 'nullable|string|max:255',
                'plazo_dias' => 'nullable|integer',
                'fecha_desembolso' => 'nullable|date',
                'fecha_primer_pago' => 'nullable|date|after_or_equal:fecha_desembolso',
                'gas_ids' => 'nullable|array',
                'gas_ids.*' => 'integer|exists:gastos,id_gasto',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error de validación',
                    'errors' => $validator->errors()
                ], 422);
            }

            $montoAprobado = $request->monto;
            $numeroCuotas = $request->numero_cuotas;
            $tasaInteres = $request->tasa_interes;
            $tipoInteres = $request->tipo_interes;
            $diasGracia = $request->dias_gracia ?? 0;
            $fechaDesembolso = isset($request->fecha_desembolso) ? Carbon::parse($request->fecha_desembolso) : Carbon::now();
            $fechaPrimerPago = isset($request->fecha_primer_pago) ? Carbon::parse($request->fecha_primer_pago) : null;

            // Calcular gastos si se proporcionan
            $totalGastos = 0;
            $gastosDetalle = [];
            $gastosPorCuota = [];

            if (!empty($request->gas_ids)) {
                $gastosService = app(\App\Services\GastosService::class);
                $gastos = \App\Models\Gasto::whereIn('id_gasto', $request->gas_ids)->activos()->get();
                $resultado = $gastosService->calcularValoresGastos($gastos, $montoAprobado);
                $totalGastos = $resultado['total_gastos'];
                $gastosDetalle = $resultado['gastos'];
                $gastosPorCuota = $gastosService->calcularProrrateoPorCuota($totalGastos, $numeroCuotas);
            }

            // Cálculo tipo "flat" prendario:
            // Interés total = monto × tasa (fijo, NO se multiplica por cuotas)
            // Interés por cuota = interés total / número de cuotas
            $planId = $request->plan_id ?? $request->plan_interes_id;
            $tasaPorPeriodo = $this->calcularTasaPorPeriodo($tasaInteres, $tipoInteres, $planId);
            $interesBasePorCuota = $montoAprobado * $tasaPorPeriodo;
            $interesOriginalTotal = round($interesBasePorCuota * $numeroCuotas, 2);

            // Descuento en intereses (si aplica)
            $pctDescuento = (float) ($request->porcentaje_descuento_interes ?? $request->porcentaje_descuento ?? 0);
            $descuentoTotal = 0;
            if ($pctDescuento > 0) {
                $descuentoPorCuota = round($interesBasePorCuota * ($pctDescuento / 100), 2);
                $interesPorCuota = max(0, round($interesBasePorCuota - $descuentoPorCuota, 2));
                $descuentoTotal = round($interesOriginalTotal * ($pctDescuento / 100), 2);
                $interesTotal = max(0, round($interesOriginalTotal - $descuentoTotal, 2));
            } else {
                $interesPorCuota = round($interesBasePorCuota, 2);
                $interesTotal = $interesOriginalTotal;
            }

            $capitalPorCuota = round($montoAprobado / $numeroCuotas, 2);

            $diasEntreCuotas = $this->calcularDiasEntreCuotasPorTipo($tipoInteres);

            $planPagos = [];
            $saldoCapital = $montoAprobado;
            $totalInteresPlan = 0;

            for ($i = 1; $i <= $numeroCuotas; $i++) {
                $fechaBaseCuota = $fechaPrimerPago ? $fechaPrimerPago : $fechaDesembolso;
                $fechaVencimiento = $this->calcularFechaVencimientoPorCuota(
                    $fechaBaseCuota,
                    $i,
                    $tipoInteres,
                    $diasEntreCuotas
                );

                if ($i === 1 && $diasGracia > 0 && !$fechaPrimerPago) {
                    $fechaVencimiento->addDays($diasGracia);
                }

                $abonoCapital = $capitalPorCuota;
                // Última cuota: ajustar capital e interés por redondeo
                $interesEstaCuota = $interesPorCuota;
                if ($i === $numeroCuotas) {
                    $abonoCapital = $saldoCapital;
                    // Ajustar interés para que la suma total cuadre exactamente
                    $interesEstaCuota = round($interesTotal - $totalInteresPlan, 2);
                }

                $gastoCuota = $gastosPorCuota[$i - 1] ?? 0;
                $cuotaBase = $abonoCapital + $interesEstaCuota;
                $totalCuota = $cuotaBase + $gastoCuota;

                $totalInteresPlan += $interesEstaCuota;

                $planPagos[] = [
                    'numero_cuota' => $i,
                    'fecha_vencimiento' => $fechaVencimiento->format('Y-m-d'),
                    'capital' => round($abonoCapital, 2),
                    'interes' => round($interesEstaCuota, 2),
                    'gastos' => round($gastoCuota, 2),
                    'cuota_base' => round($cuotaBase, 2),
                    'cuota_total' => round($totalCuota, 2),
                    // Compatibilidad con formato anterior
                    'otros' => round($gastoCuota, 2),
                    'cuota' => round($totalCuota, 2),
                    'saldo' => max(0, round($saldoCapital - $abonoCapital, 2))
                ];

                $saldoCapital -= $abonoCapital;
            }

            // Calcular total a pagar
            $totalAPagar = round($montoAprobado + $totalInteresPlan + $totalGastos, 2);

            // Calcular promedios mensuales para el resumen
            $interesMensual = round($interesPorCuota, 2); // Ya está calculado correctamente
            $capitalMensual = round($capitalPorCuota, 2); // Ya está calculado correctamente
            $gastosMensual = $totalGastos > 0 ? round($totalGastos / $numeroCuotas, 2) : 0;
            $cuotaMensualBase = round($capitalMensual + $interesMensual, 2);
            $cuotaTotalPromedio = round($cuotaMensualBase + $gastosMensual, 2);

            return response()->json([
                'success' => true,
                'data' => $planPagos,
                'resumen' => [
                    'monto_otorgado' => round($montoAprobado, 2),
                    'total_interes' => round($totalInteresPlan, 2),
                    'total_gastos' => round($totalGastos, 2),
                    'total_a_pagar' => $totalAPagar,
                    'numero_cuotas' => $numeroCuotas,
                    'gastos_detalle' => $gastosDetalle,
                    'porcentaje_descuento_interes' => $pctDescuento,
                    'descuento_interes_total' => round($descuentoTotal, 2),
                    'interes_original_total' => round($interesOriginalTotal, 2),
                    // Valores mensuales para mostrar en UI
                    'interes_mensual' => $interesMensual,
                    'capital_mensual' => $capitalMensual,
                    'gastos_mensual' => $gastosMensual,
                    'cuota_mensual_base' => $cuotaMensualBase,
                    'cuota_total_promedio' => $cuotaTotalPromedio,
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Error en simulación: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al simular plan',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generar plan de pagos preliminar desde datos del wizard (antes de crear el crédito)
     */
    public function generarPlanPagosPreliminar(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'cliente' => 'nullable|array', // Allow nullable for simulation download
                'credito' => 'required|array',
                'credito.numero_credito' => 'required|string',
                'credito.monto_aprobado' => 'required|numeric',
                'credito.tasa_interes' => 'required|numeric|gt:0',
                'credito.porcentaje_descuento_interes' => 'nullable|numeric|min:0|max:100',
                'credito.descuento_interes_motivo' => 'nullable|string|max:255',
                'credito.tipo_interes' => 'required|string',
                'credito.numero_cuotas' => 'required|integer|min:1',
                'credito.gas_ids' => 'nullable|array',
                'credito.gas_ids.*' => 'nullable|integer|exists:gastos,id_gasto',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error de validación',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Datos del crédito
            $datosCredito = $request->credito;
            $montoAprobado = $datosCredito['monto_aprobado'];
            $numeroCuotas = $datosCredito['numero_cuotas'];
            $tasaInteres = $datosCredito['tasa_interes'];
            $tipoInteres = $datosCredito['tipo_interes'];
            $diasGracia = $datosCredito['dias_gracia'] ?? 0;
            $fechaDesembolso = isset($datosCredito['fecha_desembolso']) ? Carbon::parse($datosCredito['fecha_desembolso']) : Carbon::now();
            $fechaPrimerPago = isset($datosCredito['fecha_primer_pago']) ? Carbon::parse($datosCredito['fecha_primer_pago']) : null;

            // Calcular gastos si están incluidos (robusto ante distintos formatos del payload)
            $gastosIdsRaw = $datosCredito['gas_ids']
                ?? $request->input('credito.gas_ids')
                ?? $request->input('gas_ids')
                ?? [];

            if (is_string($gastosIdsRaw)) {
                $decoded = json_decode($gastosIdsRaw, true);
                if (is_array($decoded)) {
                    $gastosIdsRaw = $decoded;
                } else {
                    $gastosIdsRaw = array_filter(array_map('trim', explode(',', $gastosIdsRaw)));
                }
            }

            $gastosIds = collect(is_array($gastosIdsRaw) ? $gastosIdsRaw : [])
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            $totalGastos = 0;
            $gastosPorCuota = [];

            if (!empty($gastosIds)) {
                $gastosService = app(\App\Services\GastosService::class);
                $gastos = \App\Models\Gasto::whereIn('id_gasto', $gastosIds)->activos()->get();
                $resultado = $gastosService->calcularValoresGastos($gastos, (float) $montoAprobado);

                $totalGastos = (float) ($resultado['total_gastos'] ?? 0);
                $gastosPorCuota = $gastosService->calcularProrrateoPorCuota($totalGastos, (int) $numeroCuotas);
            }

            Log::info('Plan preliminar - cálculo de gastos', [
                'numero_credito' => $datosCredito['numero_credito'] ?? null,
                'tipo_interes' => $tipoInteres,
                'gas_ids_recibidos' => $gastosIds,
                'total_gastos' => $totalGastos,
                'gastos_por_cuota' => $gastosPorCuota,
            ]);

            // Cálculo tipo "flat" prendario:
            // Interés total = monto × tasa (fijo, NO se multiplica por cuotas)
            // Interés por cuota = interés total / número de cuotas
            $planId = $datosCredito['plan_id'] ?? $datosCredito['plan_interes_id'] ?? null;
            $tasaPorPeriodo = $this->calcularTasaPorPeriodo($tasaInteres, $tipoInteres, $planId);
            $interesBasePorCuota = $montoAprobado * $tasaPorPeriodo;
            $interesOriginalTotal = round($interesBasePorCuota * $numeroCuotas, 2);

            // Descuento en intereses pactado al crédito
            $pctDescuento = (float) (
                $datosCredito['porcentaje_descuento_interes'] 
                ?? $request->input('porcentaje_descuento_interes') 
                ?? $datosCredito['porcentaje_descuento'] 
                ?? 0
            );

            if ($pctDescuento > 0) {
                $descuentoPorCuota = round($interesBasePorCuota * ($pctDescuento / 100), 2);
                $interesPorCuota = max(0, round($interesBasePorCuota - $descuentoPorCuota, 2));
                $descuentoTotal = round($interesOriginalTotal * ($pctDescuento / 100), 2);
                $interesTotal = max(0, round($interesOriginalTotal - $descuentoTotal, 2));
            } else {
                $interesPorCuota = round($interesBasePorCuota, 2);
                $interesTotal = $interesOriginalTotal;
            }

            $capitalPorCuota = round($montoAprobado / $numeroCuotas, 2);

            $diasEntreCuotas = $this->calcularDiasEntreCuotasPorTipo($tipoInteres);

            $planPagos = collect([]);
            $saldoCapital = $montoAprobado;

             for ($i = 1; $i <= $numeroCuotas; $i++) {
                $fechaBaseCuota = $fechaPrimerPago ? $fechaPrimerPago : $fechaDesembolso;
                $fechaVencimiento = $this->calcularFechaVencimientoPorCuota(
                    $fechaBaseCuota,
                    $i,
                    $tipoInteres,
                    $diasEntreCuotas
                );

                if ($i === 1 && $diasGracia > 0 && !$fechaPrimerPago) {
                    $fechaVencimiento->addDays($diasGracia);
                }

                $abonoCapital = $capitalPorCuota;
                $interesEstaCuota = $interesPorCuota;
                if ($i === $numeroCuotas) {
                    $abonoCapital = $saldoCapital;
                    $interesEstaCuota = max(0, round($interesTotal - ($interesPorCuota * ($numeroCuotas - 1)), 2));
                }

                $gastosEstaCuota = (float) ($gastosPorCuota[$i - 1] ?? 0);

                $totalCuota = $abonoCapital + $interesEstaCuota + $gastosEstaCuota;

                $cuota = (object)[
                    'numero_cuota' => $i,
                    'fecha_vencimiento' => $fechaVencimiento->format('Y-m-d'),
                    'capital_proyectado' => $abonoCapital,
                    'interes_proyectado' => $interesEstaCuota,
                    'mora_proyectada' => 0,
                    'otros_cargos_proyectados' => $gastosEstaCuota,
                    'otros_proyectados' => $gastosEstaCuota,
                    'monto_cuota_proyectado' => $totalCuota,
                    'capital_pendiente' => $abonoCapital,
                    'interes_pendiente' => $interesEstaCuota,
                    'monto_pendiente' => $totalCuota,
                    'saldo_capital_credito' => round(max(0, $saldoCapital - $abonoCapital), 2),
                    'estado' => 'pendiente'
                ];

                $planPagos->push($cuota);
                $saldoCapital -= $abonoCapital;
            }

            // Preparar objeto crédito fake para la vista
             $creditoObj = (object) array_merge($datosCredito, [
                'codigo_credito' => $datosCredito['numero_credito'],
                'monto_aprobado' => $montoAprobado,
                'tasa_interes' => $tasaInteres,
                'porcentaje_descuento_interes' => $pctDescuento,
                'descuento_interes_motivo' => $datosCredito['descuento_interes_motivo'] ?? $request->input('descuento_interes_motivo') ?? null,
                'tipo_interes' => $tipoInteres,
                'numero_cuotas' => $numeroCuotas,
                'fecha_desembolso' => $fechaDesembolso->format('Y-m-d')
            ]);

            // Obtener sucursal
            $sucursalId = $request->sucursal['id'] ?? '1';
            $sucursal = \App\Models\Sucursal::find($sucursalId);

            // Preparar objeto cliente (puede ser dummy para simulación)
            $clienteData = $request->cliente ?? [];
            $clienteObj = (object) [
                'nombres' => $clienteData['nombres'] ?? 'Consumidor',
                'apellidos' => $clienteData['apellidos'] ?? 'Final',
                'dpi' => $clienteData['dpi'] ?? $clienteData['numero_documento'] ?? 'CF',
                'numero_documento' => $clienteData['numero_documento'] ?? $clienteData['dpi'] ?? 'CF',
                'telefono' => $clienteData['telefono'] ?? null,
                'direccion' => $clienteData['direccion'] ?? null,
            ];

            // Preparar prendas si vienen en la petición (para el Estado de Cuenta de 2 páginas de Prendamás)
            $prendas = [];
            if ($request->has('prenda')) {
                $prendaInput = $request->input('prenda');
                $prendas[] = (object) array_merge($prendaInput, [
                    'descripcion' => $prendaInput['descripcion_general'] ?? $prendaInput['descripcion'] ?? 'Prenda empeñada',
                    'valor_tasacion' => $request->input('tasacion.valor_mercado') ?? $request->input('tasacion.valor_comercial') ?? $montoAprobado,
                ]);
            } elseif ($request->has('prendas')) {
                foreach ($request->input('prendas') as $p) {
                    $prendas[] = (object) array_merge($p, [
                        'descripcion' => $p['descripcion_general'] ?? $p['descripcion'] ?? 'Prenda empeñada',
                        'valor_tasacion' => $p['valor_tasacion'] ?? $montoAprobado,
                    ]);
                }
            }

            $data = [
                'credito' => $creditoObj,
                'cliente' => $clienteObj,
                'sucursal' => $sucursal,
                'prendas' => $prendas,
                'planPagos' => $planPagos,
                'totalGastos' => $totalGastos,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
                'esPreliminar' => true,
            ];

            try {
                $docService = app(\App\Documents\DocumentService::class);
                $result = $docService->generate(
                    tipoDocumento: 'plan_pagos',
                    businessData: $data,
                    formatId: null,
                    sucursalId: $sucursal?->id
                );

                return response($result->content, 200, [
                    'Content-Type' => $result->mimeType,
                    'Content-Disposition' => 'attachment; filename="' . $result->filename . '"',
                ]);
            } catch (\Throwable $eDoc) {
                Log::warning('DocumentService plan_pagos preliminar fallback: ' . $eDoc->getMessage());
                $pdf = Pdf::loadView('creditos.plan-pagos', $data);
                $pdf->setPaper('letter', 'portrait');

                $nombreArchivo = 'Plan_Pagos_Simulacion_' . ($datosCredito['numero_credito'] ?? 'SIM') . '.pdf';

                return $pdf->download($nombreArchivo);
            }

        } catch (\Exception $e) {
            Log::error('Error al generar plan de pagos preliminar: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el plan de pagos preliminar',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar y descargar recibo de crédito prendario en PDF con código de barras
     */
    public function descargarRecibo(string $id)
    {
        try {
            $credito = CreditoPrendario::with([
                'cliente',
                'sucursal',
                'prendas.categoriaProducto'
            ])->findOrFail($id);

            // Generar código de barras usando el mismo valor canónico del crédito
            $barcodeValue = $this->normalizarCodigoParaBarcode((string) ($credito->numero_credito ?? ''));
            if ($barcodeValue === '') {
                $barcodeValue = (string) ($credito->numero_credito ?? $credito->id);
            }

            $generator = new BarcodeGeneratorPNG();
            $barcodeData = $generator->getBarcode(
                $barcodeValue,
                $generator::TYPE_CODE_128,
                2,
                60
            );
            $barcodeImage = base64_encode($barcodeData);

            $data = [
                'credito' => $credito,
                'cliente' => $credito->cliente,
                'sucursal' => $credito->sucursal,
                'prendas' => $credito->prendas,
                'barcodeImage' => $barcodeImage,
                'barcodeValue' => $barcodeValue,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
            ];

            $pdf = Pdf::loadView('creditos.recibo', $data);
            $pdf->setPaper('letter', 'portrait');

            $nombreArchivo = 'Recibo_Credito_' . ($credito->numero_credito) . '_' . date('Ymd') . '.pdf';

            return $pdf->download($nombreArchivo);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Crédito no encontrado para recibo PDF: ' . $id);
            return response()->json([
                'success' => false,
                'message' => 'Crédito no encontrado'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar recibo PDF: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el recibo',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Generar y descargar historial de pagos en PDF
     */
    public function descargarHistorialPagos(string $id)
    {
        try {
            $credito = CreditoPrendario::with([
                'cliente',
                'sucursal',
                'movimientos' => function($query) {
                    $query->orderBy('fecha_movimiento', 'desc')
                          ->orderBy('created_at', 'desc');
                },
                'movimientos.usuario'
            ])->findOrFail($id);

            $movimientos = $credito->movimientos;

            // Calcular totales
            $totales = [
                'total_pagado' => 0,
                'capital_pagado' => 0,
                'interes_pagado' => 0,
                'mora_pagada' => 0,
                'total_desembolsado' => 0,
            ];

            foreach ($movimientos as $mov) {
                if ($mov->estado === 'activo') {
                    if ($mov->tipo_movimiento !== 'desembolso') {
                        $totales['total_pagado'] += (float) $mov->monto_total;
                        $totales['capital_pagado'] += (float) $mov->capital;
                        $totales['interes_pagado'] += (float) $mov->interes;
                        $totales['mora_pagada'] += (float) $mov->mora;
                    } else {
                        $totales['total_desembolsado'] += (float) $mov->monto_total;
                    }
                }
            }

            $data = [
                'credito' => $credito,
                'cliente' => $credito->cliente,
                'sucursal' => $credito->sucursal,
                'movimientos' => $movimientos,
                'totales' => $totales,
                'fechaGeneracion' => now()->format('d/m/Y H:i:s'),
            ];

            $pdf = Pdf::loadView('creditos.historial-pagos', $data);
            $pdf->setPaper('letter', 'portrait');

            $nombreArchivo = 'Historial_Pagos_' . ($credito->codigo_credito ?? $credito->numero_credito) . '_' . date('Ymd') . '.pdf';

            return $pdf->download($nombreArchivo);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::error('Crédito no encontrado para historial de pagos PDF: ' . $id);
            return response()->json([
                'success' => false,
                'message' => 'Crédito no encontrado'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error al generar historial de pagos PDF: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el historial de pagos',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Reactivar un crédito (cambiar de vencido/anulado a vigente)
     * Extiende el plazo y recalcula fechas de vencimiento
     */
    public function reactivar(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'observaciones' => 'nullable|string|max:1000',
            'nuevo_plazo_dias' => 'nullable|integer|min:1',
            'extender_plan_pagos' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $credito = CreditoPrendario::with(['cliente', 'sucursal', 'prendas', 'planPagos'])->findOrFail($id);

            // Validar que el crédito pueda ser reactivado
            $estadosPermitidos = [
                EstadoCredito::VENCIDO->value,
                EstadoCredito::EN_MORA->value,
                EstadoCredito::ANULADO->value,
            ];

            if (!in_array($credito->estado, $estadosPermitidos)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este crédito no puede ser reactivado. Solo se pueden reactivar créditos vencidos, en mora o anulados.',
                    'estado_actual' => $credito->estado
                ], 422);
            }

            // Calcular nuevo plazo si se proporciona, sino usar el plazo original
            $nuevoPlazoDias = $request->nuevo_plazo_dias ?? $credito->plazo_dias ?? 30;

            // Calcular nueva fecha de vencimiento
            $fechaBase = $credito->fecha_vencimiento ? Carbon::parse($credito->fecha_vencimiento) : now();
            $nuevaFechaVencimiento = $fechaBase->copy()->addDays($nuevoPlazoDias);

            // Actualizar crédito
            $estadoAnterior = $credito->estado;
            $credito->update([
                'estado' => EstadoCredito::VIGENTE->value,
                'plazo_dias' => $nuevoPlazoDias,
                'fecha_vencimiento' => $nuevaFechaVencimiento,
                'observaciones' => $request->observaciones
                    ? ($credito->observaciones ? $credito->observaciones . "\n\nReactivado: " . $request->observaciones : "Reactivado: " . $request->observaciones)
                    : $credito->observaciones,
            ]);

            // Si se solicita extender el plan de pagos, recalcular las fechas
            if ($request->extender_plan_pagos && $credito->planPagos) {
                $planPagos = $credito->planPagos()->where('estado', '!=', 'pagada')->orderBy('numero_cuota')->get();

                if ($planPagos->isNotEmpty()) {
                    // Obtener la última cuota pagada para calcular desde ahí
                    $ultimaCuotaPagada = $credito->planPagos()
                        ->where('estado', 'pagada')
                        ->orderBy('numero_cuota', 'desc')
                        ->first();

                    $fechaInicio = $ultimaCuotaPagada && $ultimaCuotaPagada->fecha_vencimiento
                        ? Carbon::parse($ultimaCuotaPagada->fecha_vencimiento)
                        : now();

                    // Calcular días entre cuotas según tipo de interés
                    $diasEntreCuotas = $this->calcularDiasEntreCuotasPorTipo($credito->tipo_interes ?? 'mensual');

                    foreach ($planPagos as $index => $cuota) {
                        $nuevaFechaVencimiento = $fechaInicio->copy()->addDays(($index + 1) * $diasEntreCuotas);
                        $cuota->update([
                            'fecha_vencimiento' => $nuevaFechaVencimiento,
                        ]);
                    }
                }
            }

            // Registrar en auditoría
            AuditoriaCredito::registrar(
                $credito->id,
                'reactivado',
                'estado',
                $estadoAnterior,
                EstadoCredito::VIGENTE->value,
                $request->observaciones ?? 'Crédito reactivado'
            );

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Crédito reactivado exitosamente',
                'data' => $this->formatCredito($credito->fresh(['cliente', 'sucursal', 'prendas', 'planPagos']))
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al reactivar crédito: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al reactivar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }

    /**
     * Actualizar crédito prendario (especialmente el estado)
     */
    public function update(Request $request, string $id): JsonResponse
    {
        try {
            $credito = CreditoPrendario::with(['prendas', 'cliente'])->findOrFail($id);

            // Validar restricción de edición si tiene prendas vendidas o es un estado final.
            $tienePrendasVendidas = $credito->prendas->contains(function ($prenda) {
                return in_array($prenda->estado, ['vendida', 'rematada']);
            });

            if ($tienePrendasVendidas || in_array($credito->estado, ['vendido', 'rematado', 'incobrable'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'El crédito no puede ser modificado. Contiene prendas que ya han sido vendidas o su estado final no lo permite. Se conserva únicamente como histórico.',
                ], 422);
            }

            // Validar datos
            $validator = Validator::make($request->all(), [
                'estado' => 'sometimes|string|in:' . implode(',', EstadoCredito::valores()),
                'observaciones' => 'nullable|string|max:500',
                'monto_aprobado' => 'sometimes|numeric|min:0',
                'plazo_dias' => 'sometimes|integer|min:1',
                'tasa_interes' => 'sometimes|numeric|gt:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Errores de validación',
                    'errors' => $validator->errors()
                ], 422);
            }

            DB::beginTransaction();

            // Guardar estado anterior para auditoría
            $estadoAnterior = $credito->estado;

            if ($request->has('tasa_interes') && ! $request->user()->hasPermission('creditos', 'editar_tasa_interes')) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'No tienes permiso para modificar la tasa de interés.',
                ], 403);
            }

            // Actualizar campos permitidos
            $camposActualizables = [
                'estado',
                'monto_aprobado',
                'plazo_dias',
                'tasa_interes',
                'observaciones',
            ];

            foreach ($camposActualizables as $campo) {
                if ($request->has($campo)) {
                    $credito->{$campo} = $request->{$campo};
                }
            }

            // Lógica especial para cambios de estado
            if ($request->has('estado') && $request->estado !== $estadoAnterior) {
                $nuevoEstado = $request->estado;

                // Validar transición de estado
                $transicionesValidas = EstadoCredito::transicionesDesde($estadoAnterior);

                if (!in_array($nuevoEstado, $transicionesValidas)) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => "No se puede cambiar de estado '{$estadoAnterior}' a '{$nuevoEstado}'",
                        'transiciones_validas' => $transicionesValidas
                    ], 400);
                }

                // Actualizar fechas según el nuevo estado
                switch ($nuevoEstado) {
                    case EstadoCredito::APROBADO->value:
                        $credito->fecha_aprobacion = now();
                        break;

                    case EstadoCredito::VIGENTE->value:
                        if (!$credito->fecha_desembolso) {
                            $credito->fecha_desembolso = now();
                        }
                        break;

                    case EstadoCredito::RESCATADO->value:
                    case EstadoCredito::VENDIDO->value:
                        $credito->fecha_liquidacion = now();
                        break;

                    case EstadoCredito::VENCIDO->value:
                    case EstadoCredito::EN_MORA->value:
                        if (!$credito->fecha_vencimiento || $credito->fecha_vencimiento->isFuture()) {
                            $credito->fecha_vencimiento = now();
                        }
                        break;

                    case EstadoCredito::ANULADO->value:
                        $credito->fecha_cancelacion = now();

                        // Cargar relaciones si no están cargadas
                        $credito->loadMissing(['movimientos', 'planPagos', 'prendas']);

                        $motivoAnulacion = $request->observaciones ?? 'Anulación del crédito prendario';

                        // 1. Revertir desembolso en caja / bóveda
                        try {
                            CajaService::revertirDesembolsoCredito(
                                $credito,
                                $motivoAnulacion
                            );
                        } catch (\Throwable $cajaEx) {
                            Log::warning('Error al revertir desembolso en caja al anular crédito: ' . $cajaEx->getMessage(), [
                                'credito_id' => $credito->id,
                                'numero_credito' => $credito->numero_credito,
                            ]);
                        }

                        // 2. Anular todos los movimientos activos (y revertir pagos en caja si hubiere)
                        foreach ($credito->movimientos as $movimiento) {
                            if ($movimiento->estado === 'activo') {
                                if ($movimiento->tipo_movimiento !== 'desembolso') {
                                    try {
                                        CajaService::revertirPagoCredito(
                                            $movimiento,
                                            $credito,
                                            $motivoAnulacion
                                        );
                                    } catch (\Throwable $pagoEx) {
                                        Log::warning('Error al revertir pago en caja al anular crédito: ' . $pagoEx->getMessage());
                                    }
                                }

                                $movimiento->update([
                                    'estado' => 'anulado',
                                    'reversado_por' => Auth::id(),
                                    'fecha_reversion' => now(),
                                    'motivo_reversion' => 'Anulación del crédito: ' . $motivoAnulacion,
                                ]);
                            }
                        }

                        // 3. Cancelar cuotas pendientes
                        foreach ($credito->planPagos as $cuota) {
                            if (in_array($cuota->estado, ['pendiente', 'pagada_parcial', 'vencida', 'en_mora'])) {
                                $cuota->update([
                                    'estado' => 'cancelada',
                                    'observaciones' => 'Crédito anulado',
                                ]);
                            }
                        }

                        // 4. Devolver y eliminar prendas
                        foreach ($credito->prendas as $prenda) {
                            if (!in_array($prenda->estado, ['recuperada', 'vendida', 'perdida', 'devuelta'])) {
                                $prenda->update([
                                    'estado' => EstadoPrenda::DEVUELTA->value,
                                    'fecha_recuperacion' => now(),
                                    'observaciones' => 'Crédito anulado',
                                ]);
                            }
                            $prenda->delete();
                        }

                        // 5. Revertir o anular asientos contables asociados al crédito
                        try {
                            $diarios = \App\Models\Contabilidad\CtbDiario::where('credito_prendario_id', $credito->id)
                                ->where('estado', '!=', 'anulado')
                                ->get();
                            $ctbService = app(\App\Services\ContabilidadAutomaticaService::class);
                            foreach ($diarios as $diario) {
                                $ctbService->anularAsiento(
                                    $diario->id,
                                    'Anulación de crédito prendario #' . $credito->numero_credito . ': ' . $motivoAnulacion,
                                    Auth::id()
                                );
                            }
                        } catch (\Throwable $ctbEx) {
                            Log::warning('Error al anular asientos contables al anular crédito: ' . $ctbEx->getMessage());
                        }

                        // Forzar recalculado de saldos a cero
                        $credito->estado = EstadoCredito::ANULADO->value;
                        $credito->recalcularSaldosDesdeKardex();
                        break;
                }

                // Si cambia a VENDIDO o REMATADO, actualizar prendas a "vendida"
                if (in_array($nuevoEstado, [EstadoCredito::VENDIDO->value, EstadoCredito::REMATADO->value])) {
                    foreach ($credito->prendas as $prenda) {
                        $prenda->update([
                            'estado' => EstadoPrenda::VENDIDA->value,
                            'fecha_venta' => now(),
                        ]);
                    }
                }

                // Si cambia a EN_INVENTARIO o VENCIDO, actualizar prendas a "en_venta"
                if (in_array($nuevoEstado, [EstadoCredito::EN_INVENTARIO->value, EstadoCredito::VENCIDO->value])) {
                    foreach ($credito->prendas as $prenda) {
                        if ($prenda->estado !== EstadoPrenda::EN_VENTA->value && !in_array($prenda->estado, EstadoPrenda::estadosFinales())) {
                            $prenda->update([
                                'estado' => EstadoPrenda::EN_VENTA->value,
                                'fecha_publicacion_venta' => now(),
                            ]);
                        }
                    }
                }

                // Registrar auditoría del cambio de estado
                AuditoriaCredito::registrar(
                    $credito->id,
                    'estado_actualizado',
                    'estado',
                    $estadoAnterior,
                    $nuevoEstado,
                    $request->observaciones ?? "Estado actualizado de '{$estadoAnterior}' a '{$nuevoEstado}'"
                );
            }

            $credito->save();

            // Asegurarse de que si el crédito queda como VENCIDO o EN_INVENTARIO, las prendas estén en venta
            if (in_array($credito->estado, [EstadoCredito::VENCIDO->value, EstadoCredito::EN_INVENTARIO->value])) {
                foreach ($credito->prendas as $prenda) {
                    if ($prenda->estado !== EstadoPrenda::EN_VENTA->value && !in_array($prenda->estado, EstadoPrenda::estadosFinales())) {
                        $prenda->update([
                            'estado' => EstadoPrenda::EN_VENTA->value,
                            'fecha_publicacion_venta' => now(),
                        ]);
                    }
                }
            }

            DB::commit();

            Log::info("Crédito {$credito->numero_credito} actualizado", [
                'credito_id' => $credito->id,
                'cambios' => $request->only($camposActualizables),
                'usuario' => Auth::id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Crédito actualizado exitosamente',
                'data' => $this->formatCredito($credito->fresh(['cliente', 'sucursal', 'prendas']))
            ], 200);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Crédito no encontrado',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al actualizar crédito: ' . $e->getMessage(), [
                'credito_id' => $id,
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el crédito',
                'error' => config('app.debug') ? $e->getMessage() : 'Error interno del servidor'
            ], 500);
        }
    }
}

