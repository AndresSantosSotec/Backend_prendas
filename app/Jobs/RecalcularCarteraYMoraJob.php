<?php

namespace App\Jobs;

use App\Domain\Creditos\Motor\Calendario\CalculadorFechas;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\Mora\CalculadoraMoraEngine;
use App\Domain\Creditos\Motor\Pagos\FifoIdempotenteAllocator;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Models\CreditoAtributo;
use App\Models\CreditoPrendario;
use App\Services\Creditos\CreditEngineResolver;
use App\Services\MoraService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Schema;

/**
 * Recálculo masivo de cartera y mora por lotes (chunkById 200) sin N+1.
 * Protege estrictamente estados legales/finales y delega créditos clásicos a MoraService.
 */
class RecalcularCarteraYMoraJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public ?string $fechaCorte = null,
        public ?int $sucursalId = null,
    ) {
    }

    public function handle(MoraService $moraService, CreditEngineResolver $resolver): void
    {
        $corte = $this->fechaCorte
            ? CarbonImmutable::parse($this->fechaCorte)->startOfDay()
            : CarbonImmutable::today();

        $cacheCalendarios = [];
        $calculadorFechas = new CalculadorFechas();
        $moraEngine = new CalculadoraMoraEngine($calculadorFechas);
        $tieneAtributos = Schema::hasTable('credito_atributos');

        $query = CreditoPrendario::query()
            ->whereIn('estado', CreditoPrendario::ESTADOS_CARTERA_ACTIVA)
            ->with($tieneAtributos ? ['planPagos', 'atributos'] : ['planPagos']);

        if ($this->sucursalId !== null) {
            $query->where('sucursal_id', $this->sucursalId);
        }

        $query->chunkById(200, function ($creditos) use (
            $moraService,
            $resolver,
            $corte,
            $calculadorFechas,
            $moraEngine,
            $tieneAtributos,
            &$cacheCalendarios
        ): void {
            foreach ($creditos as $credito) {
                if (in_array(strtolower((string) $credito->estado), FifoIdempotenteAllocator::ESTADOS_PROTEGIDOS, true)) {
                    continue;
                }

                if (!$resolver->usaMotorUniversal($credito)) {
                    $moraService->recalcularMoraCredito($credito);
                    continue;
                }

                $config = $resolver->resolverConfig($credito);
                $sucKey = $credito->sucursal_id !== null ? (int) $credito->sucursal_id : -1;
                if (!array_key_exists($sucKey, $cacheCalendarios)) {
                    $cacheCalendarios[$sucKey] = $resolver->cargarCalendario(
                        $credito->sucursal_id !== null ? (int) $credito->sucursal_id : null
                    );
                }
                $calendario = $cacheCalendarios[$sucKey];

                $atributosMapa = [];
                if ($tieneAtributos && $credito->relationLoaded('atributos')) {
                    foreach ($credito->atributos as $attr) {
                        $atributosMapa[$attr->clave] = $attr->valor;
                    }
                }

                $fechaDesembolso = $credito->fecha_desembolso
                    ? CarbonImmutable::parse($credito->fecha_desembolso->toDateString())
                    : $corte;
                $fechaVencCredito = $credito->fecha_vencimiento
                    ? CarbonImmutable::parse($credito->fecha_vencimiento->toDateString())
                    : $corte;

                $state = new CreditoState(
                    capital_desembolsado: Decimal::of($credito->monto_desembolsado ?: ($credito->monto_aprobado ?? 0)),
                    capital_pagado: Decimal::of($credito->capital_pagado ?? 0),
                    saldo_capital: Decimal::of($credito->capital_pendiente ?? 0),
                    valor_avaluo_total: Decimal::of($credito->valor_tasacion ?? 0),
                    tasa_interes: Decimal::of($credito->tasa_interes ?? 0),
                    fecha_desembolso: $fechaDesembolso,
                    fecha_primer_pago: $credito->fecha_primer_pago
                        ? CarbonImmutable::parse($credito->fecha_primer_pago->toDateString())
                        : null,
                    fecha_vencimiento: $fechaVencCredito,
                    fecha_ultimo_pago: $credito->fecha_ultimo_pago
                        ? CarbonImmutable::parse($credito->fecha_ultimo_pago->toDateString())
                        : null,
                    cuota_original: Decimal::of($credito->monto_cuota ?? 0),
                    interes_pendiente: Decimal::of($atributosMapa[CreditoAtributo::CLAVE_INT_PENDIENTE] ?? '0'),
                    fecha_venc_int_pendiente: !empty($atributosMapa[CreditoAtributo::CLAVE_FECHA_VENC_INT_PENDIENTE])
                        ? CarbonImmutable::parse($atributosMapa[CreditoAtributo::CLAVE_FECHA_VENC_INT_PENDIENTE])
                        : null,
                    fecha_corte_interes: !empty($atributosMapa[CreditoAtributo::CLAVE_FECHA_CORTE_INTERES])
                        ? CarbonImmutable::parse($atributosMapa[CreditoAtributo::CLAVE_FECHA_CORTE_INTERES])
                        : null,
                    mora_acumulada_historica: Decimal::of($credito->mora_pagada ?? 0),
                );

                $cuotasMora = [];
                $diasMoraMax = 0;

                foreach ($credito->planPagos as $cuota) {
                    if (in_array(strtolower((string) $cuota->estado), ['pagada', 'renovada'], true)) {
                        continue;
                    }
                    if (!$cuota->fecha_vencimiento) {
                        continue;
                    }

                    $vencCuota = CarbonImmutable::parse($cuota->fecha_vencimiento->toDateString());
                    $diasAtraso = $calculadorFechas->calcularDiasAtrasoMora(
                        $vencCuota,
                        $corte,
                        $fechaVencCredito,
                        $calendario,
                        $config->mora_solo_habiles_vigente,
                    );

                    if ($diasAtraso <= 0) {
                        continue;
                    }

                    $diasMoraMax = max($diasMoraMax, $diasAtraso);
                    $cuotasMora[] = new DatosCuotaMoraDTO(
                        cuota_id: (int) $cuota->id,
                        nro_cuota: (int) $cuota->numero_cuota,
                        fecha_vencimiento: $vencCuota,
                        dias_atraso: $diasAtraso,
                        capital_pendiente: Decimal::of($cuota->capital_pendiente ?? 0),
                        interes_pendiente: Decimal::of($cuota->interes_pendiente ?? 0),
                        gastos_pendientes: Decimal::of($cuota->otros_cargos_pendientes ?? 0),
                    );
                }

                $resultado = $moraEngine->calcular($config, $state, $cuotasMora, $corte, $calendario);
                $moraStr = $resultado->mora_total->toString(2);

                if ($tieneAtributos) {
                    CreditoAtributo::establecer((int) $credito->id, CreditoAtributo::CLAVE_SALDO_MORA, $moraStr);
                }

                $credito->mora_generada = $resultado->mora_total->toFloat();
                $credito->dias_mora = $diasMoraMax;
                if ($diasMoraMax > 0 && in_array($credito->estado, ['vigente', 'vencido'], true)) {
                    $credito->estado = 'en_mora';
                }
                $credito->save();
            }
        });
    }
}
