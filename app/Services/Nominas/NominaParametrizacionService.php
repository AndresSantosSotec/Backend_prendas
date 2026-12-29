<?php

namespace App\Services\Nominas;

use App\Models\Nominas\NomActividadCosto;
use App\Models\Nominas\NomDepartamento;
use App\Models\Nominas\NomIgssComplementoCuenta;
use App\Models\Nominas\NomIgssParametro;
use App\Models\Nominas\NomIgssRegimenDepto;
use App\Models\Nominas\NomIsrParametro;
use App\Models\Nominas\NomParamContableVigencia;
use App\Models\Nominas\NomRepartoContable;
use App\Services\AuditoriaService;
use App\Services\Bancos\BancoOperacionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class NominaParametrizacionService
{
    public const CONCEPTOS_REPARTO = [
        'sueldos',
        'bonificacion',
        'horas_extra',
        'comisiones',
        'igss_patronal',
        'aguinaldo',
        'bono14',
        'indemnizacion',
        'vacaciones',
    ];

    public const REGIMENES_IGSS = ['GENERAL', 'SOLO_EMA'];

    public function __construct(
        private readonly BancoOperacionService $bancoService,
        private readonly NominaContabilidadService $contabService
    ) {
    }

    // ==================== RESOLUCIÓN HISTÓRICA POR FECHA DE CORTE ====================

    public function resolverRegimenIgssDepto(?int $departamentoId, string $fechaCorte, string $fallbackEmpleado = 'GENERAL'): string
    {
        $fallback = strtoupper(trim($fallbackEmpleado ?: 'GENERAL'));
        if ($fallback === 'EXENTO') {
            return 'EXENTO';
        }

        if ($departamentoId && $departamentoId > 0) {
            $reg = NomIgssRegimenDepto::where('departamento_id', $departamentoId)
                ->where('activo', true)
                ->whereDate('vigente_desde', '<=', $fechaCorte)
                ->orderByDesc('vigente_desde')
                ->orderByDesc('id')
                ->first();
            if ($reg) {
                return strtoupper((string) $reg->regimen);
            }
        }

        return $fallback;
    }

    public function resolverTasasIgss(string $regimen, string $fechaCorte): array
    {
        $reg = strtoupper(trim($regimen ?: 'GENERAL'));
        if ($reg === 'EXENTO') {
            return [
                'regimen' => 'EXENTO',
                'vigente_desde' => null,
                'origen' => 'EXENTO',
                'tasa_laboral' => 0.0,
                'tasa_patronal' => 0.0,
                'tasa_intecap' => 0.0,
                'tasa_irtra' => 0.0,
                'tasa_complemento' => 0.0,
                'base_minima' => 0.0,
            ];
        }

        $param = NomIgssParametro::where('regimen', $reg)
            ->where('activo', true)
            ->whereDate('vigente_desde', '<=', $fechaCorte)
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id')
            ->first();

        if ($param) {
            return [
                'regimen' => $reg,
                'vigente_desde' => $param->vigente_desde?->toDateString(),
                'origen' => 'PARAMETRO',
                'tasa_laboral' => (float) $param->tasa_laboral,
                'tasa_patronal' => (float) $param->tasa_patronal,
                'tasa_intecap' => (float) $param->tasa_intecap,
                'tasa_irtra' => (float) $param->tasa_irtra,
                'tasa_complemento' => (float) $param->tasa_complemento,
                'base_minima' => (float) $param->base_minima,
            ];
        }

        if ($reg === 'SOLO_EMA') {
            return [
                'regimen' => 'SOLO_EMA',
                'vigente_desde' => null,
                'origen' => 'LEY_DEFAULT',
                'tasa_laboral' => 3.00,
                'tasa_patronal' => 6.67,
                'tasa_intecap' => 1.00,
                'tasa_irtra' => 1.00,
                'tasa_complemento' => 9.67,
                'base_minima' => 0.00,
            ];
        }

        return [
            'regimen' => 'GENERAL',
            'vigente_desde' => null,
            'origen' => 'LEY_DEFAULT',
            'tasa_laboral' => 4.83,
            'tasa_patronal' => 10.67,
            'tasa_intecap' => 1.00,
            'tasa_irtra' => 1.00,
            'tasa_complemento' => 15.50,
            'base_minima' => 0.00,
        ];
    }

    public function resolverCuentaComplementoIgss(?int $departamentoId, string $fechaCorte): ?int
    {
        if ($departamentoId && $departamentoId > 0) {
            $row = NomIgssComplementoCuenta::where('departamento_id', $departamentoId)
                ->where('activo', true)
                ->whereDate('vigente_desde', '<=', $fechaCorte)
                ->orderByDesc('vigente_desde')
                ->orderByDesc('id')
                ->first();
            if ($row) {
                return (int) $row->cuenta_gasto_id;
            }
        }

        $vig = $this->contabService->resolverVigencia($fechaCorte);
        return $vig?->cta_gasto_complemento_igss_id ? (int) $vig->cta_gasto_complemento_igss_id : null;
    }

    public function resolverParametrosIsr(?int $departamentoId, string $fechaCorte): array
    {
        if ($departamentoId && $departamentoId > 0) {
            $depto = NomIsrParametro::where('departamento_id', $departamentoId)
                ->where('activo', true)
                ->whereDate('vigente_desde', '<=', $fechaCorte)
                ->orderByDesc('vigente_desde')
                ->orderByDesc('id')
                ->first();
            if ($depto) {
                return [
                    'departamento_id' => (int) $depto->departamento_id,
                    'vigente_desde' => $depto->vigente_desde?->toDateString(),
                    'origen' => 'DEPARTAMENTO',
                    'tasa_primer_tramo' => (float) $depto->tasa_primer_tramo,
                    'tasa_segundo_tramo' => (float) $depto->tasa_segundo_tramo,
                    'deduccion_personal' => (float) $depto->deduccion_personal,
                    'limite_primer_tramo' => (float) $depto->limite_primer_tramo,
                    'tope_planilla_iva' => (float) $depto->tope_planilla_iva,
                ];
            }
        }

        $general = NomIsrParametro::where('departamento_id', 0)
            ->where('activo', true)
            ->whereDate('vigente_desde', '<=', $fechaCorte)
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id')
            ->first();

        if ($general) {
            return [
                'departamento_id' => 0,
                'vigente_desde' => $general->vigente_desde?->toDateString(),
                'origen' => 'GENERAL',
                'tasa_primer_tramo' => (float) $general->tasa_primer_tramo,
                'tasa_segundo_tramo' => (float) $general->tasa_segundo_tramo,
                'deduccion_personal' => (float) $general->deduccion_personal,
                'limite_primer_tramo' => (float) $general->limite_primer_tramo,
                'tope_planilla_iva' => (float) $general->tope_planilla_iva,
            ];
        }

        return [
            'departamento_id' => 0,
            'vigente_desde' => null,
            'origen' => 'LEY_DEFAULT',
            'tasa_primer_tramo' => 5.00,
            'tasa_segundo_tramo' => 7.00,
            'deduccion_personal' => 48000.00,
            'limite_primer_tramo' => 300000.00,
            'tope_planilla_iva' => 12000.00,
        ];
    }

    public function resolverRepartoContable(int $departamentoId, string $concepto, string $fechaCorte): array
    {
        $conceptoNorm = $this->normalizarConceptoReparto($concepto);

        $latestDate = NomRepartoContable::where('departamento_id', $departamentoId)
            ->where('concepto', $conceptoNorm)
            ->where('activo', true)
            ->whereDate('vigente_desde', '<=', $fechaCorte)
            ->where(function ($q) use ($fechaCorte) {
                $q->whereNull('vigente_hasta')
                    ->orWhereDate('vigente_hasta', '>=', $fechaCorte);
            })
            ->max('vigente_desde');

        if (!$latestDate) {
            return [
                'departamento_id' => $departamentoId,
                'concepto' => $conceptoNorm,
                'vigente_desde' => null,
                'suma_porcentaje' => 0.0,
                'lineas' => [],
            ];
        }

        $filas = NomRepartoContable::with(['actividadCosto:id,codigo,nombre', 'cuentaContable:id,codigo_cuenta,nombre_cuenta,acepta_movimientos'])
            ->where('departamento_id', $departamentoId)
            ->where('concepto', $conceptoNorm)
            ->where('activo', true)
            ->whereDate('vigente_desde', $latestDate)
            ->where(function ($q) use ($fechaCorte) {
                $q->whereNull('vigente_hasta')
                    ->orWhereDate('vigente_hasta', '>=', $fechaCorte);
            })
            ->orderBy('id')
            ->get();

        $suma = round((float) $filas->sum('porcentaje'), 4);

        return [
            'departamento_id' => $departamentoId,
            'concepto' => $conceptoNorm,
            'vigente_desde' => is_string($latestDate) ? substr($latestDate, 0, 10) : $latestDate,
            'suma_porcentaje' => $suma,
            'lineas' => $filas->values()->all(),
        ];
    }

    public function resolverTodo(string $fechaCorte, ?int $departamentoId = null, string $regimenFallback = 'GENERAL'): array
    {
        $vigencia = $this->contabService->resolverVigencia($fechaCorte);
        $regimen = $this->resolverRegimenIgssDepto($departamentoId, $fechaCorte, $regimenFallback);
        $tasasIgss = $this->resolverTasasIgss($regimen, $fechaCorte);
        $ctaComplemento = $this->resolverCuentaComplementoIgss($departamentoId, $fechaCorte);
        $isr = $this->resolverParametrosIsr($departamentoId, $fechaCorte);

        $repartos = [];
        if ($departamentoId && $departamentoId > 0) {
            foreach (self::CONCEPTOS_REPARTO as $concepto) {
                $repartos[$concepto] = $this->resolverRepartoContable($departamentoId, $concepto, $fechaCorte);
            }
        }

        return [
            'fecha_corte' => $fechaCorte,
            'departamento_id' => $departamentoId,
            'vigencia_contable' => $vigencia,
            'regimen_igss' => $regimen,
            'tasas_igss' => $tasasIgss,
            'cuenta_complemento_igss_id' => $ctaComplemento,
            'parametros_isr' => $isr,
            'repartos_por_concepto' => $repartos,
        ];
    }

    public function obtenerResumen5Pestanas(?string $fechaCorte = null): array
    {
        $corte = $fechaCorte ?: now()->toDateString();
        $vigencia = $this->contabService->resolverVigencia($corte);
        $vigencias = NomParamContableVigencia::with('repartos.departamento')->orderByDesc('vigente_desde')->get();

        return [
            'fecha_corte' => $corte,
            'conceptos_reparto' => self::CONCEPTOS_REPARTO,
            'vigencias_contables' => $vigencias,
            'tab1_quincena_liquidacion' => [
                'vigencia_id' => $vigencia?->id,
                'porcentaje_anticipo_global' => (float) ($vigencia?->porcentaje_anticipo_global ?? 40.00),
                'cta_anticipo_id' => $vigencia?->cta_anticipo_id,
                'cta_deposito_anticipo_id' => $vigencia?->cta_deposito_anticipo_id,
                'cta_sueldos_pagar_id' => $vigencia?->cta_sueldos_pagar_id,
                'cta_banco_caja_id' => $vigencia?->cta_banco_caja_id,
            ],
            'tab2_ingresos_gasto' => [
                'cta_gasto_sueldos_id' => $vigencia?->cta_gasto_sueldos_id,
                'cta_gasto_bonificacion_id' => $vigencia?->cta_gasto_bonificacion_id,
                'cta_gasto_horas_extra_id' => $vigencia?->cta_gasto_horas_extra_id,
                'cta_gasto_comisiones_id' => $vigencia?->cta_gasto_comisiones_id,
            ],
            'tab3_retenciones_pasivo' => [
                'cta_pasivo_igss_id' => $vigencia?->cta_pasivo_igss_id,
                'cta_pasivo_isr_id' => $vigencia?->cta_pasivo_isr_id,
                'cta_pasivo_descuentos_id' => $vigencia?->cta_pasivo_descuentos_id,
                'cta_pasivo_judiciales_id' => $vigencia?->cta_pasivo_judiciales_id,
            ],
            'tab4_provisiones_igss' => [
                'tasa_indemnizacion' => (float) ($vigencia?->tasa_indemnizacion ?? 9.7222),
                'base_indemnizacion_tipo' => $vigencia?->base_indemnizacion_tipo ?? 'CON_PRESTACIONES',
                'incluir_incentivo_isr' => (bool) ($vigencia?->incluir_incentivo_isr ?? true),
                'tasa_complemento_igss' => (float) ($vigencia?->tasa_complemento_igss ?? 15.50),
                'cuentas_provision' => [
                    'cta_gasto_cuota_patronal_id' => $vigencia?->cta_gasto_cuota_patronal_id,
                    'cta_gasto_complemento_igss_id' => $vigencia?->cta_gasto_complemento_igss_id,
                    'cta_gasto_aguinaldo_id' => $vigencia?->cta_gasto_aguinaldo_id,
                    'cta_prov_aguinaldo_id' => $vigencia?->cta_prov_aguinaldo_id,
                    'cta_gasto_bono14_id' => $vigencia?->cta_gasto_bono14_id,
                    'cta_prov_bono14_id' => $vigencia?->cta_prov_bono14_id,
                    'cta_gasto_vacaciones_id' => $vigencia?->cta_gasto_vacaciones_id,
                    'cta_prov_vacaciones_id' => $vigencia?->cta_prov_vacaciones_id,
                    'cta_gasto_indemnizacion_id' => $vigencia?->cta_gasto_indemnizacion_id,
                    'cta_prov_indemnizacion_id' => $vigencia?->cta_prov_indemnizacion_id,
                ],
                'tasas_igss' => NomIgssParametro::orderByDesc('vigente_desde')->orderBy('regimen')->get(),
                'cuentas_complemento_depto' => NomIgssComplementoCuenta::with([
                    'departamento:id,codigo,nombre',
                    'cuentaGasto:id,codigo_cuenta,nombre_cuenta',
                ])->orderByDesc('vigente_desde')->get(),
            ],
            'tab5_reparto_isr_depto' => [
                'actividades_costo' => NomActividadCosto::orderBy('codigo')->get(),
                'regimenes_depto' => NomIgssRegimenDepto::with('departamento:id,codigo,nombre')->orderByDesc('vigente_desde')->get(),
                'parametros_isr' => NomIsrParametro::orderByDesc('vigente_desde')->orderBy('departamento_id')->get(),
                'repartos' => NomRepartoContable::with([
                    'departamento:id,codigo,nombre',
                    'actividadCosto:id,codigo,nombre',
                    'cuentaContable:id,codigo_cuenta,nombre_cuenta',
                ])->orderByDesc('vigente_desde')->orderBy('departamento_id')->orderBy('concepto')->get(),
            ],
        ];
    }

    // ==================== CRUD TASAS IGSS ====================

    public function guardarTasaIgss(array $data, ?int $id = null): NomIgssParametro
    {
        $regimen = strtoupper(trim((string) $data['regimen']));
        if (!in_array($regimen, self::REGIMENES_IGSS, true)) {
            throw new InvalidArgumentException("Régimen IGSS inválido: {$regimen}.");
        }

        $existe = NomIgssParametro::where('regimen', $regimen)
            ->whereDate('vigente_desde', $data['vigente_desde'])
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();
        if ($existe) {
            throw new InvalidArgumentException("Ya existe una tasa IGSS para {$regimen} vigente desde {$data['vigente_desde']}.");
        }

        $payload = [
            'vigente_desde' => $data['vigente_desde'],
            'regimen' => $regimen,
            'tasa_laboral' => round((float) $data['tasa_laboral'], 4),
            'tasa_patronal' => round((float) $data['tasa_patronal'], 4),
            'tasa_intecap' => round((float) ($data['tasa_intecap'] ?? 1.00), 4),
            'tasa_irtra' => round((float) ($data['tasa_irtra'] ?? 1.00), 4),
            'tasa_complemento' => round((float) ($data['tasa_complemento'] ?? ($data['tasa_laboral'] + $data['tasa_patronal'])), 4),
            'base_minima' => round((float) ($data['base_minima'] ?? 0.00), 2),
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
            'usuario_id' => Auth::id(),
        ];

        if ($id) {
            $row = NomIgssParametro::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomIgssParametro::create($payload);
        }

        AuditoriaService::log(
            modulo: 'nominas',
            accion: $id ? 'actualizar_tasa_igss' : 'crear_tasa_igss',
            tabla: 'nom_igss_parametros',
            registroId: (string) $row->id,
            datosNuevos: $row->toArray(),
            descripcion: "Tasa IGSS {$row->regimen} vigente desde {$row->vigente_desde->toDateString()}"
        );

        return $row->fresh();
    }

    public function eliminarTasaIgss(int $id): void
    {
        $row = NomIgssParametro::findOrFail($id);
        $row->delete();
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_tasa_igss',
            tabla: 'nom_igss_parametros',
            registroId: (string) $id,
            descripcion: "Tasa IGSS eliminada (#{$id})"
        );
    }

    // ==================== CRUD RÉGIMEN IGSS POR DEPARTAMENTO ====================

    public function guardarRegimenIgssDepto(array $data, ?int $id = null): NomIgssRegimenDepto
    {
        $departamentoId = (int) $data['departamento_id'];
        $regimen = strtoupper(trim((string) $data['regimen']));
        if (!in_array($regimen, self::REGIMENES_IGSS, true)) {
            throw new InvalidArgumentException("Régimen IGSS inválido: {$regimen}.");
        }

        $existe = NomIgssRegimenDepto::where('departamento_id', $departamentoId)
            ->whereDate('vigente_desde', $data['vigente_desde'])
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();
        if ($existe) {
            throw new InvalidArgumentException("Ya existe un régimen IGSS para este departamento vigente desde {$data['vigente_desde']}.");
        }

        $payload = [
            'departamento_id' => $departamentoId,
            'vigente_desde' => $data['vigente_desde'],
            'regimen' => $regimen,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
            'usuario_id' => Auth::id(),
        ];

        if ($id) {
            $row = NomIgssRegimenDepto::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomIgssRegimenDepto::create($payload);
        }

        AuditoriaService::log(
            modulo: 'nominas',
            accion: $id ? 'actualizar_regimen_igss_depto' : 'crear_regimen_igss_depto',
            tabla: 'nom_igss_regimen_depto',
            registroId: (string) $row->id,
            datosNuevos: $row->toArray(),
            descripcion: "Régimen IGSS {$row->regimen} asignado al depto #{$departamentoId}"
        );

        return $row->fresh('departamento:id,codigo,nombre');
    }

    public function eliminarRegimenIgssDepto(int $id): void
    {
        $row = NomIgssRegimenDepto::findOrFail($id);
        $row->delete();
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_regimen_igss_depto',
            tabla: 'nom_igss_regimen_depto',
            registroId: (string) $id,
            descripcion: "Régimen IGSS depto eliminado (#{$id})"
        );
    }

    // ==================== CRUD CUENTA COMPLEMENTO IGSS POR DEPARTAMENTO ====================

    public function guardarCuentaComplementoIgss(array $data, ?int $id = null): NomIgssComplementoCuenta
    {
        $departamentoId = (int) $data['departamento_id'];
        $cuentaGastoId = (int) $data['cuenta_gasto_id'];
        $this->bancoService->validarCuentaDetalle($cuentaGastoId);

        $existe = NomIgssComplementoCuenta::where('departamento_id', $departamentoId)
            ->whereDate('vigente_desde', $data['vigente_desde'])
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();
        if ($existe) {
            throw new InvalidArgumentException("Ya existe una cuenta de complemento IGSS para este departamento vigente desde {$data['vigente_desde']}.");
        }

        $payload = [
            'departamento_id' => $departamentoId,
            'vigente_desde' => $data['vigente_desde'],
            'cuenta_gasto_id' => $cuentaGastoId,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
            'usuario_id' => Auth::id(),
        ];

        if ($id) {
            $row = NomIgssComplementoCuenta::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomIgssComplementoCuenta::create($payload);
        }

        AuditoriaService::log(
            modulo: 'nominas',
            accion: $id ? 'actualizar_complemento_igss_cta' : 'crear_complemento_igss_cta',
            tabla: 'nom_igss_complemento_cuenta',
            registroId: (string) $row->id,
            datosNuevos: $row->toArray(),
            descripcion: "Cuenta complemento IGSS configurada para depto #{$departamentoId}"
        );

        return $row->fresh(['departamento:id,codigo,nombre', 'cuentaGasto:id,codigo_cuenta,nombre_cuenta']);
    }

    public function eliminarCuentaComplementoIgss(int $id): void
    {
        $row = NomIgssComplementoCuenta::findOrFail($id);
        $row->delete();
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_complemento_igss_cta',
            tabla: 'nom_igss_complemento_cuenta',
            registroId: (string) $id,
            descripcion: "Cuenta complemento IGSS eliminada (#{$id})"
        );
    }

    // ==================== CRUD PARÁMETROS ISR ====================

    public function guardarParametroIsr(array $data, ?int $id = null): NomIsrParametro
    {
        $departamentoId = (int) ($data['departamento_id'] ?? 0);
        if ($departamentoId > 0 && !NomDepartamento::where('id', $departamentoId)->exists()) {
            throw new InvalidArgumentException("El departamento #{$departamentoId} no existe.");
        }

        $existe = NomIsrParametro::where('departamento_id', $departamentoId)
            ->whereDate('vigente_desde', $data['vigente_desde'])
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();
        if ($existe) {
            throw new InvalidArgumentException("Ya existe un parámetro ISR para este alcance vigente desde {$data['vigente_desde']}.");
        }

        $payload = [
            'departamento_id' => $departamentoId,
            'vigente_desde' => $data['vigente_desde'],
            'tasa_primer_tramo' => round((float) $data['tasa_primer_tramo'], 4),
            'tasa_segundo_tramo' => round((float) $data['tasa_segundo_tramo'], 4),
            'deduccion_personal' => round((float) ($data['deduccion_personal'] ?? 48000.00), 2),
            'limite_primer_tramo' => round((float) ($data['limite_primer_tramo'] ?? 300000.00), 2),
            'tope_planilla_iva' => round((float) ($data['tope_planilla_iva'] ?? 12000.00), 2),
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
            'usuario_id' => Auth::id(),
        ];

        if ($id) {
            $row = NomIsrParametro::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomIsrParametro::create($payload);
        }

        AuditoriaService::log(
            modulo: 'nominas',
            accion: $id ? 'actualizar_param_isr' : 'crear_param_isr',
            tabla: 'nom_isr_parametros',
            registroId: (string) $row->id,
            datosNuevos: $row->toArray(),
            descripcion: "Parámetro ISR vigente desde {$row->vigente_desde->toDateString()} (depto {$departamentoId})"
        );

        return $row->fresh();
    }

    public function eliminarParametroIsr(int $id): void
    {
        $row = NomIsrParametro::findOrFail($id);
        $row->delete();
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_param_isr',
            tabla: 'nom_isr_parametros',
            registroId: (string) $id,
            descripcion: "Parámetro ISR eliminado (#{$id})"
        );
    }

    // ==================== CRUD ACTIVIDADES DE COSTO ====================

    public function guardarActividadCosto(array $data, ?int $id = null): NomActividadCosto
    {
        $codigo = strtoupper(trim((string) $data['codigo']));
        $existe = NomActividadCosto::where('codigo', $codigo)
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();
        if ($existe) {
            throw new InvalidArgumentException("Ya existe una actividad de costo con el código {$codigo}.");
        }

        $payload = [
            'codigo' => $codigo,
            'nombre' => trim((string) $data['nombre']),
            'descripcion' => $data['descripcion'] ?? null,
            'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
        ];

        if ($id) {
            $row = NomActividadCosto::findOrFail($id);
            $row->update($payload);
        } else {
            $row = NomActividadCosto::create($payload);
        }

        AuditoriaService::log(
            modulo: 'nominas',
            accion: $id ? 'actualizar_actividad_costo' : 'crear_actividad_costo',
            tabla: 'nom_actividades_costo',
            registroId: (string) $row->id,
            datosNuevos: $row->toArray(),
            descripcion: "Actividad de costo {$row->codigo} - {$row->nombre}"
        );

        return $row->fresh();
    }

    public function eliminarActividadCosto(int $id): void
    {
        $row = NomActividadCosto::findOrFail($id);
        if (NomRepartoContable::where('actividad_costo_id', $row->id)->exists()) {
            throw new InvalidArgumentException('No se puede eliminar la actividad de costo porque está asignada en el reparto contable.');
        }
        $row->delete();
        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_actividad_costo',
            tabla: 'nom_actividades_costo',
            registroId: (string) $id,
            descripcion: "Actividad de costo eliminada (#{$id})"
        );
    }

    // ==================== MATRIZ DE REPARTO CONTABLE (9 CONCEPTOS, 4 DECIMALES) ====================

    public function guardarMatrizReparto(array $data, ?int $userId = null): array
    {
        $departamentoId = (int) $data['departamento_id'];
        $concepto = $this->normalizarConceptoReparto((string) $data['concepto']);
        $vigenteDesde = (string) $data['vigente_desde'];
        $vigenteHasta = !empty($data['vigente_hasta']) ? (string) $data['vigente_hasta'] : null;
        $permitirParcial = (bool) ($data['permitir_parcial'] ?? false);
        $lineas = $data['lineas'] ?? [];

        if (!empty($vigenteHasta) && $vigenteHasta < $vigenteDesde) {
            throw new InvalidArgumentException('La fecha vigente_hasta debe ser igual o posterior a vigente_desde.');
        }
        if (empty($lineas)) {
            throw new InvalidArgumentException('Debe proporcionar al menos una línea de reparto contable.');
        }

        $actividadesVistas = [];
        $suma = 0.0;
        $lineasLimpias = [];

        foreach ($lineas as $linea) {
            $actId = (int) ($linea['actividad_costo_id'] ?? 0);
            $ctaId = (int) ($linea['cuenta_contable_id'] ?? 0);
            $pct = round((float) ($linea['porcentaje'] ?? 0), 4);

            if (in_array($actId, $actividadesVistas, true)) {
                throw new InvalidArgumentException("No se permiten actividades de costo duplicadas en el reparto (actividad #{$actId}).");
            }
            $actividadesVistas[] = $actId;

            if ($pct <= 0 || $pct > 100) {
                throw new InvalidArgumentException('Cada porcentaje de reparto debe ser mayor a 0 y menor o igual a 100.');
            }

            $this->bancoService->validarCuentaDetalle($ctaId);

            $suma = round($suma + $pct, 4);
            $lineasLimpias[] = [
                'actividad_costo_id' => $actId,
                'cuenta_contable_id' => $ctaId,
                'porcentaje' => $pct,
            ];
        }

        if (!$permitirParcial && abs($suma - 100.0) > 0.0001) {
            throw new InvalidArgumentException("La suma de porcentajes del reparto debe ser exactamente 100.0000% (actual: " . number_format($suma, 4, '.', '') . "%).");
        }
        if ($permitirParcial && ($suma <= 0 || $suma > 100.0001)) {
            throw new InvalidArgumentException("La suma parcial de porcentajes debe estar entre 0.0001% y 100.0000% (actual: " . number_format($suma, 4, '.', '') . "%).");
        }

        $userId = $userId ?? Auth::id();

        $creadas = DB::transaction(function () use ($departamentoId, $concepto, $vigenteDesde, $vigenteHasta, $lineasLimpias, $userId) {
            NomRepartoContable::where('departamento_id', $departamentoId)
                ->where('concepto', $concepto)
                ->whereDate('vigente_desde', $vigenteDesde)
                ->delete();

            $result = [];
            foreach ($lineasLimpias as $l) {
                $result[] = NomRepartoContable::create([
                    'departamento_id' => $departamentoId,
                    'actividad_costo_id' => $l['actividad_costo_id'],
                    'concepto' => $concepto,
                    'cuenta_contable_id' => $l['cuenta_contable_id'],
                    'porcentaje' => $l['porcentaje'],
                    'vigente_desde' => $vigenteDesde,
                    'vigente_hasta' => $vigenteHasta,
                    'activo' => true,
                    'usuario_id' => $userId,
                ]);
            }
            return $result;
        });

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'guardar_reparto_contable',
            tabla: 'nom_reparto_contable',
            registroId: "{$departamentoId}:{$concepto}:{$vigenteDesde}",
            datosNuevos: ['suma_porcentaje' => $suma, 'lineas' => $lineasLimpias],
            descripcion: "Matriz de reparto '{$concepto}' guardada para depto #{$departamentoId} (vigente {$vigenteDesde}, suma {$suma}%)"
        );

        $ids = array_map(fn ($r) => $r->id, $creadas);
        $filas = NomRepartoContable::with(['actividadCosto:id,codigo,nombre', 'cuentaContable:id,codigo_cuenta,nombre_cuenta'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        return [
            'departamento_id' => $departamentoId,
            'concepto' => $concepto,
            'vigente_desde' => $vigenteDesde,
            'vigente_hasta' => $vigenteHasta,
            'suma_porcentaje' => $suma,
            'lineas' => $filas->values()->all(),
        ];
    }

    public function eliminarMatrizReparto(int $departamentoId, string $concepto, string $vigenteDesde): int
    {
        $conceptoNorm = $this->normalizarConceptoReparto($concepto);
        $eliminadas = NomRepartoContable::where('departamento_id', $departamentoId)
            ->where('concepto', $conceptoNorm)
            ->whereDate('vigente_desde', $vigenteDesde)
            ->delete();

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'eliminar_reparto_contable',
            tabla: 'nom_reparto_contable',
            registroId: "{$departamentoId}:{$conceptoNorm}:{$vigenteDesde}",
            datosNuevos: ['eliminadas' => $eliminadas],
            descripcion: "Matriz de reparto '{$conceptoNorm}' eliminada para depto #{$departamentoId} ({$vigenteDesde})"
        );

        return $eliminadas;
    }

    private function normalizarConceptoReparto(string $concepto): string
    {
        $norm = strtolower(trim($concepto));
        if (!in_array($norm, self::CONCEPTOS_REPARTO, true)) {
            throw new InvalidArgumentException("Concepto de reparto inválido: {$concepto}. Permitidos: " . implode(', ', self::CONCEPTOS_REPARTO));
        }
        return $norm;
    }
}
