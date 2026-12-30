<?php

namespace App\Http\Controllers;

use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use App\Models\CalendarioLaboral;
use App\Models\ConfiguracionSistema;
use App\Models\Feriado;
use App\Models\PlanInteresCategoria;
use App\Services\Creditos\CreditEngineResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class MotorCreditosController extends Controller
{
    public function calendario(Request $request): JsonResponse
    {
        $sucursalId = $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null;
        $mapa = Schema::hasTable('calendario_laboral')
            ? CalendarioLaboral::obtenerMapaParaSucursal($sucursalId)
            : [];

        $nombresDias = [
            1 => 'Lunes',
            2 => 'Martes',
            3 => 'Miércoles',
            4 => 'Jueves',
            5 => 'Viernes',
            6 => 'Sábado',
            7 => 'Domingo',
        ];

        $dias = [];
        for ($d = 1; $d <= 7; $d++) {
            $dias[] = [
                'dia_semana' => $d,
                'nombre' => $nombresDias[$d],
                'es_laboral' => $mapa[$d]['es_laboral'] ?? true,
                'cuenta_para_mora' => $mapa[$d]['cuenta_para_mora'] ?? true,
                'dia_ajuste' => $mapa[$d]['dia_ajuste'] ?? null,
            ];
        }

        $feriados = Schema::hasTable('feriados')
            ? Feriado::activosParaSucursal($sucursalId)->map(static fn (Feriado $f): array => [
                'id' => $f->id,
                'sucursal_id' => $f->sucursal_id,
                'fecha' => $f->fecha->toDateString(),
                'descripcion' => $f->descripcion,
                'recurrente_anual' => (bool) $f->recurrente_anual,
                'activo' => (bool) $f->activo,
            ])->values()
            : collect();

        return response()->json([
            'success' => true,
            'data' => [
                'sucursal_id' => $sucursalId,
                'flag_calendario_activo' => ConfiguracionSistema::calendarioFeriadosActivo(),
                'dias' => $dias,
                'feriados' => $feriados,
            ],
        ]);
    }

    public function guardarCalendarioLaboral(Request $request): JsonResponse
    {
        if (!Schema::hasTable('calendario_laboral')) {
            return response()->json([
                'success' => false,
                'message' => 'Las tablas del Motor Universal aún no están migradas. Ejecute php artisan migrate.',
            ], 503);
        }

        $validator = Validator::make($request->all(), [
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'dias' => 'required|array|min:1|max:7',
            'dias.*.dia_semana' => 'required|integer|min:1|max:7',
            'dias.*.es_laboral' => 'required|boolean',
            'dias.*.cuenta_para_mora' => 'required|boolean',
            'dias.*.dia_ajuste' => 'nullable|integer|min:1|max:7',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación en calendario laboral.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $sucursalId = $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null;

        foreach ($request->input('dias') as $item) {
            CalendarioLaboral::updateOrCreate(
                [
                    'sucursal_id' => $sucursalId,
                    'dia_semana' => (int) $item['dia_semana'],
                ],
                [
                    'es_laboral' => (bool) $item['es_laboral'],
                    'cuenta_para_mora' => (bool) $item['cuenta_para_mora'],
                    'dia_ajuste' => !empty($item['dia_ajuste']) ? (int) $item['dia_ajuste'] : null,
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Calendario laboral guardado correctamente.',
        ]);
    }

    public function crearFeriado(Request $request): JsonResponse
    {
        if (!Schema::hasTable('feriados')) {
            return response()->json([
                'success' => false,
                'message' => 'Las tablas del Motor Universal aún no están migradas. Ejecute php artisan migrate.',
            ], 503);
        }

        $validator = Validator::make($request->all(), [
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'fecha' => 'required|date',
            'descripcion' => 'required|string|max:150',
            'recurrente_anual' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación al crear feriado.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $feriado = Feriado::create([
            'sucursal_id' => $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null,
            'fecha' => $request->input('fecha'),
            'descripcion' => trim((string) $request->input('descripcion')),
            'recurrente_anual' => (bool) $request->input('recurrente_anual', false),
            'activo' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Feriado registrado correctamente.',
            'data' => [
                'id' => $feriado->id,
                'sucursal_id' => $feriado->sucursal_id,
                'fecha' => $feriado->fecha->toDateString(),
                'descripcion' => $feriado->descripcion,
                'recurrente_anual' => (bool) $feriado->recurrente_anual,
                'activo' => (bool) $feriado->activo,
            ],
        ], 201);
    }

    public function eliminarFeriado(int $id): JsonResponse
    {
        if (!Schema::hasTable('feriados')) {
            return response()->json([
                'success' => false,
                'message' => 'Las tablas del Motor Universal aún no están migradas. Ejecute php artisan migrate.',
            ], 503);
        }

        $feriado = Feriado::findOrFail($id);
        $feriado->delete();

        return response()->json([
            'success' => true,
            'message' => 'Feriado eliminado correctamente.',
        ]);
    }

    public function simularFechaCorte(Request $request, CreditEngineResolver $resolver): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'monto' => 'required|numeric|gt:0',
            'tasa_interes' => 'required|numeric|min:0',
            'num_cuotas' => 'required|integer|min:1|max:360',
            'fecha_desembolso' => 'required|date',
            'fecha_primer_pago' => 'required|date|after_or_equal:fecha_desembolso',
            'fecha_corte_futura' => 'required|date|after_or_equal:fecha_desembolso',
            'plan_id' => 'nullable|integer|exists:planes_interes_categoria,id',
            'reglas_motor_json' => 'nullable|array',
            'valor_avaluo' => 'nullable|numeric|min:0',
            'sucursal_id' => 'nullable|integer|exists:sucursales,id',
            'periodicidad' => 'nullable|string|in:1D,7D,14D,15D,28D,1M,2M,3M,6M',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Errores de validación en simulación a fecha futura.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $reglasInput = $request->input('reglas_motor_json');
        if (empty($reglasInput) && $request->filled('plan_id')) {
            $plan = PlanInteresCategoria::find((int) $request->input('plan_id'));
            if ($plan && is_array($plan->reglas_motor_json) && !empty($plan->reglas_motor_json)) {
                $reglasInput = $plan->reglas_motor_json;
            }
        }

        if (is_array($reglasInput) && !empty($reglasInput)) {
            $reglasInput['motor_version'] = ProductoConfig::MOTOR_UNIVERSAL;
            $config = ProductoConfig::fromArray($reglasInput);
        } else {
            $config = ProductoConfig::fromArray([
                'motor_version' => ProductoConfig::MOTOR_UNIVERSAL,
                'tipo_amortizacion' => 'DIRECTA_PERIODO',
                'periodicidad' => $request->input('periodicidad', '1M'),
                'tipo_tasa' => 'MENSUAL',
                'modo_devengo_interes' => 'SEGUN_PLAN',
            ]);
        }

        $monto = Decimal::of($request->input('monto'));
        $tasa = Decimal::of($request->input('tasa_interes'));
        $numCuotas = (int) $request->input('num_cuotas');
        $fechaDesembolso = CarbonImmutable::parse($request->input('fecha_desembolso'))->startOfDay();
        $fechaPrimerPago = CarbonImmutable::parse($request->input('fecha_primer_pago'))->startOfDay();
        $fechaCorte = CarbonImmutable::parse($request->input('fecha_corte_futura'))->startOfDay();
        $sucursalId = $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null;
        $valorAvaluo = Decimal::of($request->input('valor_avaluo', 0));

        $cuotas = $resolver->generarPlanPagos(
            $config,
            $monto,
            $numCuotas,
            $fechaDesembolso,
            $fechaPrimerPago,
            $tasa,
            $sucursalId,
            $valorAvaluo,
        );

        $ultimaFecha = end($cuotas)?->fecha_vencimiento ?? $fechaPrimerPago;
        $cuotaOriginal = isset($cuotas[0])
            ? $cuotas[0]->capital_pactado->add($cuotas[0]->interes_pactado)->add($cuotas[0]->gastos_pactados)
            : Decimal::zero();

        $state = new CreditoState(
            capital_desembolsado: $monto->round(2),
            capital_pagado: Decimal::zero(),
            saldo_capital: $monto->round(2),
            valor_avaluo_total: $valorAvaluo->round(2),
            tasa_interes: $tasa,
            fecha_desembolso: $fechaDesembolso,
            fecha_primer_pago: $fechaPrimerPago,
            fecha_vencimiento: $ultimaFecha,
            fecha_ultimo_pago: null,
            cuota_original: $cuotaOriginal,
            interes_pendiente: Decimal::zero(),
            fecha_venc_int_pendiente: null,
            fecha_corte_interes: null,
            mora_acumulada_historica: Decimal::zero(),
        );

        $calcInteres = $resolver->calcularInteresAlCorte($config, $state, $cuotas, $fechaCorte);

        $calendario = $resolver->cargarCalendario($sucursalId);
        $calcFechas = new CalculadorFechas();
        $cuotasMora = [];
        $gastosPendientes = Decimal::zero();
        $capitalExigible = Decimal::zero();

        foreach ($cuotas as $cuota) {
            $gastosPendientes = $gastosPendientes->add($cuota->gastos_pendientes)->round(2);
            if ($cuota->fecha_vencimiento->lessThanOrEqualTo($fechaCorte)) {
                $capitalExigible = $capitalExigible->add($cuota->capital_pendiente)->round(2);
            }

            $diasAtraso = $calcFechas->calcularDiasAtrasoMora(
                $cuota->fecha_vencimiento,
                $fechaCorte,
                $ultimaFecha,
                $calendario,
                $config->mora_solo_habiles_vigente,
            );

            if ($diasAtraso > 0) {
                $cuotasMora[] = new DatosCuotaMoraDTO(
                    cuota_id: null,
                    nro_cuota: $cuota->nro_cuota,
                    fecha_vencimiento: $cuota->fecha_vencimiento,
                    dias_atraso: $diasAtraso,
                    capital_pendiente: $cuota->capital_pendiente,
                    interes_pendiente: $cuota->interes_pendiente,
                    gastos_pendientes: $cuota->gastos_pendientes,
                );
            }
        }

        $resMora = $resolver->calcularMoraUniversal($config, $state, $cuotasMora, $fechaCorte, $sucursalId);
        $interesDevengado = $calcInteres['interes_devengado'];
        $totalLiquidar = $monto->round(2)
            ->add($interesDevengado)
            ->add($resMora->mora_total)
            ->add($gastosPendientes)
            ->round(2);

        return response()->json([
            'success' => true,
            'data' => [
                'resumen_corte' => [
                    'fecha_corte' => $fechaCorte->toDateString(),
                    'dias_transcurridos' => $calcInteres['dias_transcurridos'],
                    'en_gracia' => $calcInteres['en_gracia'],
                    'modo_devengo' => $calcInteres['modo'],
                    'capital_pendiente' => $monto->toString(2),
                    'capital_exigible' => $capitalExigible->toString(2),
                    'interes_devengado' => $interesDevengado->toString(2),
                    'mora_calculada' => $resMora->mora_total->toString(2),
                    'tope_mora_aplicado' => $resMora->tope_aplicado,
                    'gastos_pendientes' => $gastosPendientes->toString(2),
                    'total_a_pagar' => $totalLiquidar->toString(2),
                    'reglas_aplicadas' => $config->toArray(),
                ],
                'cuotas' => array_map(static fn ($c): array => [
                    'nro_cuota' => $c->nro_cuota,
                    'fecha_vencimiento' => $c->fecha_vencimiento->toDateString(),
                    'capital' => $c->capital_pactado->toString(2),
                    'interes' => $c->interes_pactado->toString(2),
                    'gastos' => $c->gastos_pactados->toString(2),
                    'cuota_total' => $c->capital_pactado->add($c->interes_pactado)->add($c->gastos_pactados)->toString(2),
                ], $cuotas),
            ],
        ]);
    }
}
