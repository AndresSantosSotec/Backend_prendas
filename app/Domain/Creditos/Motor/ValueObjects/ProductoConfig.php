<?php

declare(strict_types=1);

namespace App\Domain\Creditos\Motor\ValueObjects;

use App\Domain\Creditos\Motor\DTOs\GastoConfig;

/**
 * Snapshot inmutable de configuración efectiva de un producto/plan de crédito.
 * Cero Eloquent, cero SQL.
 */
final class ProductoConfig
{
    public const MOTOR_CLASICO = 'prendario_clasico';
    public const MOTOR_UNIVERSAL = 'universal_v1';
    public const SCHEMA_VERSION = 1;

    /**
     * @param string[] $prelacion_pago
     * @param GastoConfig[] $gastos
     */
    public function __construct(
        public readonly int $schema_version = self::SCHEMA_VERSION,
        public readonly string $motor_version = self::MOTOR_CLASICO,
        public readonly string $tipo_amortizacion = 'DIRECTA_PERIODO',
        public readonly string $periodicidad = '1M',
        public readonly string $tipo_tasa = 'MENSUAL',
        public readonly int $dias_calculo = 365,
        public readonly bool $anclar_fin_mes = true,
        public readonly bool $ajustar_inhabiles = false,
        public readonly bool $mora_solo_habiles_vigente = false,
        public readonly bool $dias_corridos = false,
        public readonly int $peripagcap = 1,
        public readonly bool $afecta_interes = false,
        public readonly string $precision_redondeo_cuota = '0.01',
        public readonly string $modo_redondeo = Decimal::ROUND_HALF_UP,
        public readonly string $modo_devengo_interes = 'SEGUN_PLAN',
        public readonly int $dias_interes_minimo = 0,
        public readonly int $dias_bloque_escalonado = 7,
        public readonly int $dias_gracia = 0,
        public readonly bool $gracia_aplica_a_interes = false,
        public readonly bool $mora_corre_durante_gracia = false,
        public readonly int $tipo_mora = 0,
        public readonly int $tipo_calculo_mora = 1,
        public readonly string $valor_mora = '0.00',
        public readonly int $frecuencia_dias_mora = 1,
        public readonly ?string $mora_maxima_pct = null,
        public readonly ?string $mora_maxima_monto = null,
        public readonly array $prelacion_pago = ['OTROS', 'MORA', 'INT_PENDIENTE', 'INTERES', 'CAPITAL'],
        public readonly int $tipo_reestructuracion = 0,
        public readonly bool $desglosar_iva_112 = false,
        public readonly array $gastos = [],
    ) {
    }

    public static function clasico(): self
    {
        return new self(
            schema_version: self::SCHEMA_VERSION,
            motor_version: self::MOTOR_CLASICO,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $gastos = [];
        if (isset($data['gastos']) && is_array($data['gastos'])) {
            foreach ($data['gastos'] as $gasto) {
                if ($gasto instanceof GastoConfig) {
                    $gastos[] = $gasto;
                } elseif (is_array($gasto)) {
                    $gastos[] = GastoConfig::fromArray($gasto);
                }
            }
        }

        $prelacion = isset($data['prelacion_pago']) && is_array($data['prelacion_pago']) && count($data['prelacion_pago']) > 0
            ? array_values(array_map('strval', $data['prelacion_pago']))
            : ['OTROS', 'MORA', 'INT_PENDIENTE', 'INTERES', 'CAPITAL'];

        $precision = isset($data['precision_redondeo_cuota'])
            ? Decimal::of($data['precision_redondeo_cuota'])->toString(2)
            : '0.01';

        $valorMora = isset($data['valor_mora'])
            ? Decimal::of($data['valor_mora'])->toString(2)
            : '0.00';

        $moraMaxPct = isset($data['mora_maxima_pct']) && $data['mora_maxima_pct'] !== ''
            ? Decimal::of($data['mora_maxima_pct'])->toString(4)
            : null;

        $moraMaxMonto = isset($data['mora_maxima_monto']) && $data['mora_maxima_monto'] !== ''
            ? Decimal::of($data['mora_maxima_monto'])->toString(2)
            : null;

        $motorVersion = (string) ($data['motor_version'] ?? self::MOTOR_CLASICO);
        if (!in_array($motorVersion, [self::MOTOR_CLASICO, self::MOTOR_UNIVERSAL], true)) {
            $motorVersion = self::MOTOR_CLASICO;
        }

        $modoRedondeo = (string) ($data['modo_redondeo'] ?? Decimal::ROUND_HALF_UP);
        if (!in_array($modoRedondeo, [Decimal::ROUND_HALF_UP, Decimal::ROUND_HALF_EVEN], true)) {
            $modoRedondeo = Decimal::ROUND_HALF_UP;
        }

        return new self(
            schema_version: (int) ($data['schema_version'] ?? self::SCHEMA_VERSION),
            motor_version: $motorVersion,
            tipo_amortizacion: strtoupper((string) ($data['tipo_amortizacion'] ?? 'DIRECTA_PERIODO')),
            periodicidad: strtoupper((string) ($data['periodicidad'] ?? '1M')),
            tipo_tasa: strtoupper((string) ($data['tipo_tasa'] ?? 'MENSUAL')),
            dias_calculo: ((int) ($data['dias_calculo'] ?? 365)) === 360 ? 360 : 365,
            anclar_fin_mes: (bool) ($data['anclar_fin_mes'] ?? true),
            ajustar_inhabiles: (bool) ($data['ajustar_inhabiles'] ?? false),
            mora_solo_habiles_vigente: (bool) ($data['mora_solo_habiles_vigente'] ?? false),
            dias_corridos: (bool) ($data['dias_corridos'] ?? false),
            peripagcap: max(1, (int) ($data['peripagcap'] ?? 1)),
            afecta_interes: (bool) ($data['afecta_interes'] ?? false),
            precision_redondeo_cuota: $precision,
            modo_redondeo: $modoRedondeo,
            modo_devengo_interes: strtoupper((string) ($data['modo_devengo_interes'] ?? 'SEGUN_PLAN')),
            dias_interes_minimo: max(0, (int) ($data['dias_interes_minimo'] ?? 0)),
            dias_bloque_escalonado: max(1, (int) ($data['dias_bloque_escalonado'] ?? 7)),
            dias_gracia: max(0, (int) ($data['dias_gracia'] ?? 0)),
            gracia_aplica_a_interes: (bool) ($data['gracia_aplica_a_interes'] ?? false),
            mora_corre_durante_gracia: (bool) ($data['mora_corre_durante_gracia'] ?? false),
            tipo_mora: max(0, min(3, (int) ($data['tipo_mora'] ?? 0))),
            tipo_calculo_mora: max(1, min(9, (int) ($data['tipo_calculo_mora'] ?? 1))),
            valor_mora: $valorMora,
            frecuencia_dias_mora: max(1, (int) ($data['frecuencia_dias_mora'] ?? 1)),
            mora_maxima_pct: $moraMaxPct,
            mora_maxima_monto: $moraMaxMonto,
            prelacion_pago: $prelacion,
            tipo_reestructuracion: max(0, min(4, (int) ($data['tipo_reestructuracion'] ?? 0))),
            desglosar_iva_112: (bool) ($data['desglosar_iva_112'] ?? false),
            gastos: $gastos,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => $this->schema_version,
            'motor_version' => $this->motor_version,
            'tipo_amortizacion' => $this->tipo_amortizacion,
            'periodicidad' => $this->periodicidad,
            'tipo_tasa' => $this->tipo_tasa,
            'dias_calculo' => $this->dias_calculo,
            'anclar_fin_mes' => $this->anclar_fin_mes,
            'ajustar_inhabiles' => $this->ajustar_inhabiles,
            'mora_solo_habiles_vigente' => $this->mora_solo_habiles_vigente,
            'dias_corridos' => $this->dias_corridos,
            'peripagcap' => $this->peripagcap,
            'afecta_interes' => $this->afecta_interes,
            'precision_redondeo_cuota' => $this->precision_redondeo_cuota,
            'modo_redondeo' => $this->modo_redondeo,
            'modo_devengo_interes' => $this->modo_devengo_interes,
            'dias_interes_minimo' => $this->dias_interes_minimo,
            'dias_bloque_escalonado' => $this->dias_bloque_escalonado,
            'dias_gracia' => $this->dias_gracia,
            'gracia_aplica_a_interes' => $this->gracia_aplica_a_interes,
            'mora_corre_durante_gracia' => $this->mora_corre_durante_gracia,
            'tipo_mora' => $this->tipo_mora,
            'tipo_calculo_mora' => $this->tipo_calculo_mora,
            'valor_mora' => $this->valor_mora,
            'frecuencia_dias_mora' => $this->frecuencia_dias_mora,
            'mora_maxima_pct' => $this->mora_maxima_pct,
            'mora_maxima_monto' => $this->mora_maxima_monto,
            'prelacion_pago' => $this->prelacion_pago,
            'tipo_reestructuracion' => $this->tipo_reestructuracion,
            'desglosar_iva_112' => $this->desglosar_iva_112,
            'gastos' => array_map(static fn (GastoConfig $g): array => $g->toArray(), $this->gastos),
        ];
    }

    public function esMotorUniversal(): bool
    {
        return $this->motor_version === self::MOTOR_UNIVERSAL;
    }
}
