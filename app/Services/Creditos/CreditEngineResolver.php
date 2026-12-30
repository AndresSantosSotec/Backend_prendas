<?php

namespace App\Services\Creditos;

use App\Domain\Creditos\Motor\Amortizacion\AmortizationStrategyFactory;
use App\Domain\Creditos\Motor\DTOs\CalendarioConfig;
use App\Domain\Creditos\Motor\DTOs\CuotaPlan;
use App\Domain\Creditos\Motor\DTOs\DatosCuotaMoraDTO;
use App\Domain\Creditos\Motor\DTOs\ResultadoMora;
use App\Domain\Creditos\Motor\Interes\InterestAccrualStrategy;
use App\Domain\Creditos\Motor\Mora\CalculadoraMoraEngine;
use App\Domain\Creditos\Motor\Pagos\FifoIdempotenteAllocator;
use App\Domain\Creditos\Motor\Pagos\ValidadorAntiSobrepago;
use App\Domain\Creditos\Motor\Reestructuracion\RestructureStrategy;
use App\Domain\Creditos\Motor\ValueObjects\CreditoState;
use App\Domain\Creditos\Motor\ValueObjects\Decimal;
use App\Domain\Creditos\Motor\ValueObjects\ProductoConfig;
use App\Models\CalendarioLaboral;
use App\Models\ConfiguracionSistema;
use App\Models\CreditoPrendario;
use App\Models\Feriado;
use App\Models\PlanInteresCategoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Resuelve si un crédito opera bajo el motor clásico de DigiPrenda o bajo
 * el Motor Universal (universal_v1), y congela snapshots inmutables al desembolsar.
 */
class CreditEngineResolver
{
    public function resolverConfig(CreditoPrendario $credito): ProductoConfig
    {
        $raw = $credito->reglas_calculo_json;
        if (empty($raw) || !is_array($raw)) {
            return ProductoConfig::clasico();
        }

        return ProductoConfig::fromArray($raw);
    }

    public function usaMotorUniversal(CreditoPrendario $credito): bool
    {
        return $this->resolverConfig($credito)->esMotorUniversal();
    }

    /**
     * Construye el snapshot inmutable para congelar en `creditos_prendarios.reglas_calculo_json`
     * al momento del desembolso. Retorna null para planes clásicos (cero impacto).
     *
     * @return array<string, mixed>|null
     */
    public function construirSnapshotParaDesembolso(?PlanInteresCategoria $plan): ?array
    {
        if (!$plan) {
            return null;
        }

        $reglas = $plan->reglas_motor_json;
        if (empty($reglas) || !is_array($reglas)) {
            return null;
        }

        $config = ProductoConfig::fromArray($reglas);
        if (!$config->esMotorUniversal()) {
            return null;
        }

        return $config->toArray();
    }

    /**
     * Carga el calendario laboral y feriados (global + override por sucursal).
     * Si el flag global está apagado o las tablas están vacías, retorna CalendarioConfig::vacio().
     */
    public function cargarCalendario(?int $sucursalId = null): CalendarioConfig
    {
        if (!ConfiguracionSistema::calendarioFeriadosActivo()) {
            return CalendarioConfig::vacio();
        }

        if (!Schema::hasTable('calendario_laboral') && !Schema::hasTable('feriados')) {
            return CalendarioConfig::vacio();
        }

        $diasSemana = Schema::hasTable('calendario_laboral')
            ? CalendarioLaboral::obtenerMapaParaSucursal($sucursalId)
            : [];

        $feriados = [];
        if (Schema::hasTable('feriados')) {
            foreach (Feriado::activosParaSucursal($sucursalId) as $feriado) {
                $feriados[] = [
                    'fecha' => $feriado->fecha->toDateString(),
                    'recurrente_anual' => (bool) $feriado->recurrente_anual,
                ];
            }
        }

        if (empty($diasSemana) && empty($feriados)) {
            return CalendarioConfig::vacio();
        }

        return new CalendarioConfig($diasSemana, $feriados);
    }

    /**
     * Genera un plan de pagos usando el Eje 1 (Motor Universal) sin tocar el flujo clásico.
     *
     * @return CuotaPlan[]
     */
    public function generarPlanPagos(
        ProductoConfig $config,
        Decimal $monto,
        int $numCuotas,
        CarbonImmutable $fechaDesembolso,
        CarbonImmutable $fechaPrimerPago,
        Decimal $tasaInteres,
        ?int $sucursalId = null,
        ?Decimal $valorAvaluo = null,
    ): array {
        $strategy = AmortizationStrategyFactory::crear($config->tipo_amortizacion);
        $calendario = $this->cargarCalendario($sucursalId);

        return $strategy->generar(
            $config,
            $monto,
            $numCuotas,
            $fechaDesembolso,
            $fechaPrimerPago,
            $tasaInteres,
            $calendario,
            $valorAvaluo,
        );
    }

    /**
     * Calcula interés al corte usando el Eje 2 (Motor Universal).
     *
     * @param CuotaPlan[] $cuotas
     * @return array<string, mixed>
     */
    public function calcularInteresAlCorte(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotas,
        CarbonImmutable $fechaCorte,
    ): array {
        return (new InterestAccrualStrategy())->calcularAlCorte($config, $state, $cuotas, $fechaCorte);
    }

    /**
     * Calcula mora usando el Eje 3 (Motor Universal).
     *
     * @param DatosCuotaMoraDTO[] $cuotasMora
     */
    public function calcularMoraUniversal(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotasMora,
        CarbonImmutable $fechaCorte,
        ?int $sucursalId = null,
    ): ResultadoMora {
        $calendario = $this->cargarCalendario($sucursalId);

        return (new CalculadoraMoraEngine())->calcular($config, $state, $cuotasMora, $fechaCorte, $calendario);
    }

    /**
     * Imputa pagos usando Waterfall + FIFO idempotente (Eje 5).
     *
     * @param CuotaPlan[] $cuotasPactadas
     * @return array<string, mixed>
     */
    public function asignarPagoFifo(
        array $cuotasPactadas,
        Decimal $totalCapitalPagado,
        Decimal $totalInteresPagado,
        Decimal $totalGastosPagados,
        CarbonImmutable $fechaCorte,
        ?CarbonImmutable $fechaUltimoPago = null,
    ): array {
        return (new FifoIdempotenteAllocator())->reconstruirPlanDesdeTotales(
            $cuotasPactadas,
            $totalCapitalPagado,
            $totalInteresPagado,
            $totalGastosPagados,
            $fechaCorte,
            $fechaUltimoPago,
        );
    }

    /**
     * Valida anti-sobrepago y detecta condonaciones de mora auditables (Caso #17).
     *
     * @return array<string, mixed>
     */
    public function validarAntiSobrepago(
        Decimal $capitalPago,
        Decimal $interesPago,
        Decimal $moraPago,
        Decimal $otrosPago,
        Decimal $saldoCapital,
        Decimal $interesExigible,
        Decimal $moraExigible,
        Decimal $otrosExigibles,
        bool $autorizaCondonacionMora = false,
    ): array {
        $modoEstricto = ConfiguracionSistema::validarAntisobrepagoEstricto();

        return (new ValidadorAntiSobrepago())->validar(
            $capitalPago,
            $interesPago,
            $moraPago,
            $otrosPago,
            $saldoCapital,
            $interesExigible,
            $moraExigible,
            $otrosExigibles,
            $modoEstricto,
            $autorizaCondonacionMora,
        );
    }

    /**
     * Ejecuta reestructuración/refrendo en dominio puro (Eje 6, Caso #18).
     *
     * @param CuotaPlan[] $cuotasActuales
     * @return array<string, mixed>
     */
    public function reestructurarUniversal(
        ProductoConfig $config,
        CreditoState $state,
        array $cuotasActuales,
        CarbonImmutable $fechaCorte,
        ?int $sucursalId = null,
        ?Decimal $cuotaAcordada = null,
        ?int $nuevoPlazoCuotas = null,
    ): array {
        $calendario = $this->cargarCalendario($sucursalId);

        return (new RestructureStrategy())->reestructurar(
            $config,
            $state,
            $cuotasActuales,
            $fechaCorte,
            $calendario,
            $cuotaAcordada,
            $nuevoPlazoCuotas,
        );
    }
}
