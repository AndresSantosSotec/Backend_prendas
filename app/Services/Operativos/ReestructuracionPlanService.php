<?php

namespace App\Services\Operativos;

use App\Models\CreditoPlanPago;
use App\Models\CreditoPrendario;
use App\Models\Operativos\CreditoReestructuracion;
use App\Services\AuditoriaService;
use App\Services\Contabilidad\PeriodoContableService;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReestructuracionPlanService
{
    public function __construct(
        private readonly PeriodoContableService $periodoService,
        private readonly NotificacionService $notificacionService
    ) {
    }

    public function reestructurar(int $creditoId, array $data, ?int $userId = null): array
    {
        $userId = $userId ?? Auth::id() ?? 1;
        $credito = CreditoPrendario::findOrFail($creditoId);

        if (in_array($credito->estado, array_merge(CreditoPrendario::ESTADOS_FINALES, ['anulado', 'rechazado']), true)) {
            throw new InvalidArgumentException("No se puede reestructurar un crédito en estado '{$credito->estado}'.");
        }

        $fecha = !empty($data['fecha']) ? substr((string) $data['fecha'], 0, 10) : now()->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fecha, $credito->sucursal_id);

        $motivo = trim((string) ($data['motivo'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            throw new InvalidArgumentException('Debe indicar un motivo detallado para la reestructuración.');
        }

        $tasaInteresNueva = round((float) ($data['tasa_interes'] ?? $credito->tasa_interes ?? 0), 2);
        $tipoInteresNuevo = strtolower(trim((string) ($data['tipo_interes'] ?? $credito->tipo_interes ?? 'mensual')));
        if (!in_array($tipoInteresNuevo, ['semanal', 'quincenal', 'mensual', 'diario'], true)) {
            $tipoInteresNuevo = 'mensual';
        }
        $fechaPrimerPago = Carbon::parse($data['fecha_primer_pago'] ?? now()->addMonth()->toDateString());
        $cuotasPersonalizadas = $data['cuotas_personalizadas'] ?? null;

        return DB::transaction(function () use (
            $credito,
            $data,
            $fecha,
            $motivo,
            $tasaInteresNueva,
            $tipoInteresNuevo,
            $fechaPrimerPago,
            $cuotasPersonalizadas,
            $userId
        ) {
            // Snapshot completo del plan actual
            $cuotasActuales = CreditoPlanPago::where('credito_prendario_id', $credito->id)
                ->orderBy('numero_cuota')
                ->get();

            $planAnteriorJson = $cuotasActuales->map(fn ($c) => [
                'id' => $c->id,
                'numero_cuota' => $c->numero_cuota,
                'fecha_vencimiento' => $c->fecha_vencimiento?->format('Y-m-d'),
                'estado' => $c->estado,
                'capital_proyectado' => (float) $c->capital_proyectado,
                'interes_proyectado' => (float) $c->interes_proyectado,
                'mora_proyectada' => (float) $c->mora_proyectada,
                'monto_cuota_proyectado' => (float) $c->monto_cuota_proyectado,
                'capital_pendiente' => (float) $c->capital_pendiente,
                'interes_pendiente' => (float) $c->interes_pendiente,
                'monto_pendiente' => (float) $c->monto_pendiente,
            ])->values()->all();

            $maxCuotaPagada = 0;
            $capitalDeCanceladas = 0.0;
            $minNum = (int) (CreditoPlanPago::withTrashed()
                ->where('credito_prendario_id', $credito->id)
                ->min('numero_cuota') ?? 0);
            $archiveNum = min(0, $minNum) - 1;

            foreach ($cuotasActuales as $cuota) {
                if ($cuota->estado === 'pagada') {
                    $maxCuotaPagada = max($maxCuotaPagada, (int) $cuota->numero_cuota);
                    continue;
                }

                $capitalDeCanceladas += (float) ($cuota->capital_pendiente ?: $cuota->capital_proyectado);
                $numOriginal = $cuota->numero_cuota;
                $obsExistente = trim((string) ($cuota->observaciones ?? ''));
                $obsNueva = ltrim($obsExistente . ($obsExistente !== '' ? ' | ' : '') . "Cuota original #{$numOriginal} cancelada por reestructuración");

                $cuota->update([
                    'numero_cuota' => $archiveNum--,
                    'estado' => 'cancelada',
                    'tipo_modificacion' => 'reestructuracion',
                    'motivo_modificacion' => $motivo,
                    'observaciones' => $obsNueva,
                    'modificado_por' => $userId,
                    'fecha_modificacion' => now(),
                ]);
                $cuota->delete(); // Soft delete preserva auditoría sin colisionar con unique_credito_cuota
            }

            $capitalBase = isset($data['capital_a_reestructurar']) && (float) $data['capital_a_reestructurar'] > 0
                ? round((float) $data['capital_a_reestructurar'], 2)
                : round($capitalDeCanceladas > 0 ? $capitalDeCanceladas : (float) $credito->capital_pendiente, 2);

            if ($capitalBase <= 0) {
                throw new InvalidArgumentException('El capital a reestructurar debe ser mayor a Q0.00.');
            }

            $diasCuota = match ($tipoInteresNuevo) {
                'diario' => 1,
                'semanal' => 7,
                'quincenal' => 15,
                default => 30,
            };

            $nuevasCuotas = [];

            if (is_array($cuotasPersonalizadas) && count($cuotasPersonalizadas) > 0) {
                $sumaCap = round(array_sum(array_map(fn ($c) => (float) ($c['capital_proyectado'] ?? 0), $cuotasPersonalizadas)), 2);
                if (abs($sumaCap - $capitalBase) >= 0.01) {
                    throw new InvalidArgumentException(
                        sprintf('La suma de capital de las cuotas personalizadas (Q%s) debe coincidir con el capital a reestructurar (Q%s).', number_format($sumaCap, 2, '.', ''), number_format($capitalBase, 2, '.', ''))
                    );
                }

                $saldoRestante = $capitalBase;
                foreach ($cuotasPersonalizadas as $idx => $cp) {
                    $cap = round((float) ($cp['capital_proyectado'] ?? 0), 2);
                    $int = round((float) ($cp['interes_proyectado'] ?? 0), 2);
                    $total = round($cap + $int, 2);
                    $saldoRestante = round(max(0, $saldoRestante - $cap), 2);
                    $fechaVenc = Carbon::parse($cp['fecha_vencimiento'])->format('Y-m-d');

                    $nuevasCuotas[] = $this->crearCuotaReestructurada(
                        $credito->id,
                        $maxCuotaPagada + $idx + 1,
                        $fechaVenc,
                        $cap,
                        $int,
                        $total,
                        $saldoRestante,
                        $tasaInteresNueva,
                        $diasCuota,
                        $motivo,
                        $userId
                    );
                }
            } else {
                $numCuotas = max(1, (int) ($data['numero_cuotas'] ?? 1));
                $capitalPorCuota = floor(($capitalBase / $numCuotas) * 100) / 100;
                $interesPorCuota = round($capitalBase * ($tasaInteresNueva / 100), 2);
                $saldoRestante = $capitalBase;
                $acumCap = 0.0;

                for ($i = 0; $i < $numCuotas; $i++) {
                    $cap = ($i === $numCuotas - 1)
                        ? round($capitalBase - $acumCap, 2)
                        : round($capitalPorCuota, 2);
                    $acumCap += $cap;
                    $int = $interesPorCuota;
                    $total = round($cap + $int, 2);
                    $saldoRestante = round(max(0, $saldoRestante - $cap), 2);

                    $fechaVenc = match ($tipoInteresNuevo) {
                        'diario' => $fechaPrimerPago->copy()->addDays($i),
                        'semanal' => $fechaPrimerPago->copy()->addDays($i * 7),
                        'quincenal' => $fechaPrimerPago->copy()->addDays($i * 15),
                        default => $fechaPrimerPago->copy()->addMonthsNoOverflow($i),
                    };

                    $nuevasCuotas[] = $this->crearCuotaReestructurada(
                        $credito->id,
                        $maxCuotaPagada + $i + 1,
                        $fechaVenc->format('Y-m-d'),
                        $cap,
                        $int,
                        $total,
                        $saldoRestante,
                        $tasaInteresNueva,
                        $diasCuota,
                        $motivo,
                        $userId
                    );
                }
            }

            $planNuevoJson = collect($nuevasCuotas)->map(fn ($c) => [
                'id' => $c->id,
                'numero_cuota' => $c->numero_cuota,
                'fecha_vencimiento' => $c->fecha_vencimiento?->format('Y-m-d'),
                'estado' => $c->estado,
                'capital_proyectado' => (float) $c->capital_proyectado,
                'interes_proyectado' => (float) $c->interes_proyectado,
                'monto_cuota_proyectado' => (float) $c->monto_cuota_proyectado,
            ])->values()->all();

            $ultimaFecha = end($nuevasCuotas)?->fecha_vencimiento?->format('Y-m-d') ?? $credito->fecha_vencimiento;
            $montoCuotaRef = (float) ($nuevasCuotas[0]?->monto_cuota_proyectado ?? $credito->monto_cuota);

            $nuevoEstado = in_array($credito->estado, ['vencido', 'en_mora'], true) ? 'vigente' : $credito->estado;

            $credito->update([
                'tasa_interes' => $tasaInteresNueva,
                'tipo_interes' => $tipoInteresNuevo,
                'numero_cuotas' => $maxCuotaPagada + count($nuevasCuotas),
                'fecha_vencimiento' => $ultimaFecha,
                'monto_cuota' => $montoCuotaRef,
                'estado' => $nuevoEstado,
            ]);

            $registro = CreditoReestructuracion::create([
                'credito_prendario_id' => $credito->id,
                'sucursal_id' => $credito->sucursal_id,
                'fecha' => $fecha,
                'motivo' => $motivo,
                'plan_anterior_json' => $planAnteriorJson,
                'plan_nuevo_json' => $planNuevoJson,
                'capital_reestructurado' => $capitalBase,
                'tasa_interes_nueva' => $tasaInteresNueva,
                'numero_cuotas_nuevas' => count($nuevasCuotas),
                'tipo_interes_nuevo' => $tipoInteresNuevo,
                'fecha_primer_pago_nueva' => $fechaPrimerPago->format('Y-m-d'),
                'aprobado_por' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'creditos',
                accion: 'reestructurar',
                tabla: 'credito_reestructuraciones',
                registroId: (string) $registro->id,
                datosAnteriores: ['cuotas' => count($planAnteriorJson)],
                datosNuevos: [
                    'credito_prendario_id' => $credito->id,
                    'capital_reestructurado' => $capitalBase,
                    'numero_cuotas_nuevas' => count($nuevasCuotas),
                    'tasa_interes_nueva' => $tasaInteresNueva,
                    'motivo' => $motivo,
                ],
                descripcion: "Plan reestructurado crédito #{$credito->numero_credito}: {$motivo}"
            );

            try {
                $this->notificacionService->notificar([
                    'sucursal_id' => $credito->sucursal_id,
                    'rol_destino' => 'administrador',
                    'tipo' => 'REESTRUCTURACION',
                    'titulo' => "Plan reestructurado: #{$credito->numero_credito}",
                    'mensaje' => "Se reestructuraron " . count($nuevasCuotas) . " cuotas (capital Q" . number_format($capitalBase, 2) . "). Motivo: {$motivo}",
                    'modulo' => 'creditos',
                    'referencia_id' => $credito->id,
                    'prioridad' => 'alta',
                ]);
            } catch (\Throwable) {
                // No interrumpir reestructuración
            }

            return [
                'reestructuracion' => $registro->load('aprobador:id,name'),
                'credito' => $credito->fresh(['planPagos']),
                'cuotas_nuevas' => $nuevasCuotas,
            ];
        });
    }

    public function historial(int $creditoId)
    {
        return CreditoReestructuracion::with('aprobador:id,name,email')
            ->where('credito_prendario_id', $creditoId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    private function crearCuotaReestructurada(
        int $creditoId,
        int $numeroCuota,
        string $fechaVencimiento,
        float $capital,
        float $interes,
        float $total,
        float $saldoRestante,
        float $tasaInteres,
        int $diasCuota,
        string $motivo,
        int $userId
    ): CreditoPlanPago {
        return CreditoPlanPago::create([
            'credito_prendario_id' => $creditoId,
            'numero_cuota' => $numeroCuota,
            'fecha_vencimiento' => $fechaVencimiento,
            'estado' => 'pendiente',
            'capital_proyectado' => $capital,
            'interes_proyectado' => $interes,
            'mora_proyectada' => 0,
            'otros_cargos_proyectados' => 0,
            'monto_cuota_proyectado' => $total,
            'capital_pagado' => 0,
            'interes_pagado' => 0,
            'mora_pagada' => 0,
            'otros_cargos_pagados' => 0,
            'monto_total_pagado' => 0,
            'capital_pendiente' => $capital,
            'interes_pendiente' => $interes,
            'mora_pendiente' => 0,
            'otros_cargos_pendientes' => 0,
            'monto_pendiente' => $total,
            'saldo_capital_credito' => $saldoRestante,
            'dias_mora' => 0,
            'tasa_interes_aplicada' => $tasaInteres,
            'dias_cuota' => $diasCuota,
            'permite_pago_parcial' => true,
            'es_cuota_gracia' => false,
            'tipo_modificacion' => 'reestructuracion',
            'motivo_modificacion' => $motivo,
            'modificado_por' => $userId,
            'fecha_modificacion' => now(),
        ]);
    }
}
