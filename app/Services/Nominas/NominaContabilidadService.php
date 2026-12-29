<?php

namespace App\Services\Nominas;

use App\Models\Contabilidad\CtbNomenclatura;
use App\Models\Moneda;
use App\Models\Nominas\NomParamContableVigencia;
use App\Models\Nominas\NomParamRepartoDepto;
use App\Models\Nominas\NomPeriodo;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomProvisionMensual;
use App\Models\Sucursal;
use App\Services\AuditoriaService;
use App\Services\Bancos\BancoOperacionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class NominaContabilidadService
{
    public const CAMPOS_CUENTAS = [
        'cta_anticipo_id', 'cta_deposito_anticipo_id', 'cta_sueldos_pagar_id', 'cta_banco_caja_id',
        'cta_gasto_sueldos_id', 'cta_gasto_bonificacion_id', 'cta_gasto_horas_extra_id', 'cta_gasto_comisiones_id',
        'cta_gasto_cuota_patronal_id', 'cta_gasto_aguinaldo_id', 'cta_gasto_bono14_id',
        'cta_gasto_vacaciones_id', 'cta_gasto_indemnizacion_id', 'cta_gasto_complemento_igss_id',
        'cta_pasivo_igss_id', 'cta_pasivo_isr_id', 'cta_pasivo_descuentos_id', 'cta_pasivo_judiciales_id',
        'cta_prov_aguinaldo_id', 'cta_prov_bono14_id', 'cta_prov_vacaciones_id', 'cta_prov_indemnizacion_id',
    ];

    public function __construct(
        private readonly BancoOperacionService $bancoService,
        private readonly NominaGuatemalaService $nominaService
    ) {
    }

    public function resolverVigencia(string $fechaCorte): ?NomParamContableVigencia
    {
        return NomParamContableVigencia::with('repartos.departamento')
            ->where('activo', true)
            ->whereDate('vigente_desde', '<=', $fechaCorte)
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id')
            ->first();
    }

    public function guardarVigencia(array $data, ?int $id = null): NomParamContableVigencia
    {
        foreach (self::CAMPOS_CUENTAS as $campo) {
            if (!empty($data[$campo])) {
                $this->bancoService->validarCuentaDetalle((int) $data[$campo]);
            }
        }
        foreach (($data['repartos'] ?? []) as $rep) {
            if (!empty($rep['cta_gasto_override_id'])) {
                $this->bancoService->validarCuentaDetalle((int) $rep['cta_gasto_override_id']);
            }
            if (!empty($rep['cta_isr_override_id'])) {
                $this->bancoService->validarCuentaDetalle((int) $rep['cta_isr_override_id']);
            }
        }

        return DB::transaction(function () use ($data, $id) {
            $payload = [
                'vigente_desde' => $data['vigente_desde'],
                'nombre' => trim((string) $data['nombre']),
                'porcentaje_anticipo_global' => round((float) ($data['porcentaje_anticipo_global'] ?? 40.00), 2),
                'tasa_indemnizacion' => round((float) ($data['tasa_indemnizacion'] ?? 9.7222), 4),
                'base_indemnizacion_tipo' => strtoupper((string) ($data['base_indemnizacion_tipo'] ?? 'CON_PRESTACIONES')),
                'incluir_incentivo_isr' => array_key_exists('incluir_incentivo_isr', $data) ? (bool) $data['incluir_incentivo_isr'] : true,
                'tasa_complemento_igss' => round((float) ($data['tasa_complemento_igss'] ?? 15.50), 2),
                'tasa_igss_laboral' => round((float) ($data['tasa_igss_laboral'] ?? 4.83), 2),
                'tasa_igss_patronal' => round((float) ($data['tasa_igss_patronal'] ?? 10.67), 2),
                'tasa_irtra' => round((float) ($data['tasa_irtra'] ?? 1.00), 2),
                'tasa_intecap' => round((float) ($data['tasa_intecap'] ?? 1.00), 2),
                'base_minima_igss' => round((float) ($data['base_minima_igss'] ?? 0.00), 2),
                'activo' => array_key_exists('activo', $data) ? (bool) $data['activo'] : true,
                'usuario_id' => Auth::id(),
            ];
            foreach (self::CAMPOS_CUENTAS as $campo) {
                $payload[$campo] = $data[$campo] ?? null;
            }

            if ($id) {
                $vig = NomParamContableVigencia::findOrFail($id);
                $vig->update($payload);
            } else {
                $vig = NomParamContableVigencia::create($payload);
            }

            if (array_key_exists('repartos', $data)) {
                NomParamRepartoDepto::where('vigencia_id', $vig->id)->delete();
                foreach (($data['repartos'] ?? []) as $rep) {
                    if (empty($rep['departamento_id'])) {
                        continue;
                    }
                    NomParamRepartoDepto::create([
                        'vigencia_id' => $vig->id,
                        'departamento_id' => (int) $rep['departamento_id'],
                        'actividad' => $rep['actividad'] ?? null,
                        'porcentaje' => round((float) ($rep['porcentaje'] ?? 0), 2),
                        'cta_gasto_override_id' => $rep['cta_gasto_override_id'] ?? null,
                        'cta_isr_override_id' => $rep['cta_isr_override_id'] ?? null,
                    ]);
                }
            }

            AuditoriaService::log(
                modulo: 'nominas',
                accion: $id ? 'actualizar_param_contable' : 'crear_param_contable',
                tabla: 'nom_param_contable_vigencias',
                registroId: (string) $vig->id,
                datosNuevos: $vig->toArray(),
                descripcion: "Parametrización contable nómina vigente desde {$vig->vigente_desde->toDateString()}"
            );

            return $vig->fresh('repartos.departamento');
        });
    }

    /**
     * Póliza estrictamente separada de ANTICIPO quincenal (PE).
     */
    public function contabilizarAnticipo(NomPeriodo $periodo, ?int $userId = null): ?int
    {
        $total = round((float) $periodo->detalles()->sum('salario_neto'), 2);
        if ($total <= 0) {
            return null;
        }

        $vig = $this->resolverVigencia($periodo->fecha_fin->toDateString());
        $ctaAnticipo = $vig?->cta_anticipo_id ?: $this->resolverCuenta(['%anticipo%', '%sueldo%', '%gasto%']);
        $ctaPago = $vig?->cta_banco_caja_id ?: $this->resolverCuenta(['%banco%', '%caja general%', '%caja%'], $ctaAnticipo);

        $diario = $this->bancoService->crearPolizaBancaria(
            tipoCodigo: 'PE',
            tipoOrigen: 'gasto',
            fecha: $periodo->fecha_fin->toDateString(),
            numeroDocumento: "NOM-ANT-{$periodo->anio}{$periodo->mes}",
            glosa: "Anticipo quincenal nómina {$periodo->mes}/{$periodo->anio}",
            sucursalId: $this->sucursalDefault(),
            monedaId: $this->monedaDefault(),
            lineas: [
                ['cuenta_contable_id' => $ctaAnticipo, 'debe' => $total, 'haber' => 0.00, 'detalle' => "Anticipos quincena {$periodo->mes}/{$periodo->anio}"],
                ['cuenta_contable_id' => $ctaPago, 'debe' => 0.00, 'haber' => $total, 'detalle' => "Pago anticipos nómina {$periodo->mes}/{$periodo->anio}"],
            ],
            userId: $userId
        );

        return $diario->id;
    }

    /**
     * Póliza MENSUAL (excluyendo prestaciones) + póliza separada de PROVISIONES sobre sueldo devengado real.
     *
     * @return array{diario_id: int|null, diario_provision_id: int|null}
     */
    public function contabilizarMensualYProvisiones(NomPeriodo $periodo, ?int $userId = null): array
    {
        $detalles = $periodo->detalles()->with('empleado')->get();
        if ($detalles->isEmpty()) {
            return ['diario_id' => null, 'diario_provision_id' => null];
        }

        $vig = $this->resolverVigencia($periodo->fecha_fin->toDateString());
        $sumOrd = round((float) $detalles->sum('salario_ordinario') + (float) $detalles->sum('otros_ingresos'), 2);
        $sumHe = round((float) $detalles->sum('horas_extra_monto'), 2);
        $sumBon = round((float) $detalles->sum('bonificacion_incentivo'), 2);
        $sumPat = round((float) $detalles->sum('igss_patronal') + (float) $detalles->sum('irtra') + (float) $detalles->sum('intecap'), 2);
        $sumComp = round((float) $detalles->sum('complemento_igss'), 2);

        $sumIgssPagar = round((float) $detalles->sum('igss_laboral') + (float) $detalles->sum('igss_patronal') + (float) $detalles->sum('irtra') + (float) $detalles->sum('intecap') + $sumComp, 2);
        $sumIsr = round((float) $detalles->sum('isr_mensual'), 2);
        $sumAnt = round((float) $detalles->sum('anticipo_descontado'), 2);
        $sumOtrosDesc = round((float) $detalles->sum('otros_descuentos') + (float) $detalles->sum('prestamo_descontado'), 2);
        $sumNeto = round((float) $detalles->sum('salario_neto'), 2);

        $ctaGastoSueldo = $vig?->cta_gasto_sueldos_id ?: $this->resolverCuenta(['%sueldo%', '%salario%', '%gasto%']);
        $ctaGastoBon = $vig?->cta_gasto_bonificacion_id ?: $ctaGastoSueldo;
        $ctaGastoHe = $vig?->cta_gasto_horas_extra_id ?: $ctaGastoSueldo;
        $ctaGastoPat = $vig?->cta_gasto_cuota_patronal_id ?: $ctaGastoSueldo;
        $ctaGastoComp = $vig?->cta_gasto_complemento_igss_id ?: $ctaGastoPat;

        $ctaPasivoIgss = $vig?->cta_pasivo_igss_id ?: $this->resolverCuenta(['%igss%', '%cuota%', '%pasivo%'], $ctaGastoSueldo);
        $ctaPasivoIsr = $vig?->cta_pasivo_isr_id ?: $this->resolverCuenta(['%isr%', '%retenci%', '%pasivo%'], $ctaGastoSueldo);
        $ctaAnticipo = $vig?->cta_anticipo_id ?: $this->resolverCuenta(['%anticipo%', '%sueldos por pagar%', '%caja%'], $ctaGastoSueldo);
        $ctaPasivoDesc = $vig?->cta_pasivo_descuentos_id ?: $this->resolverCuenta(['%descuento%', '%préstamo%', '%prestamo%', '%pasivo%'], $ctaGastoSueldo);
        $ctaSueldosPagar = $vig?->cta_sueldos_pagar_id ?: $this->resolverCuenta(['%sueldos por pagar%', '%nomina%', '%nómina%', '%caja%'], $ctaGastoSueldo);

        $lineas = [];
        if ($sumOrd > 0) $lineas[] = ['cuenta_contable_id' => $ctaGastoSueldo, 'debe' => $sumOrd, 'haber' => 0.00, 'detalle' => "Sueldos ordinarios {$periodo->mes}/{$periodo->anio}"];
        if ($sumHe > 0) $lineas[] = ['cuenta_contable_id' => $ctaGastoHe, 'debe' => $sumHe, 'haber' => 0.00, 'detalle' => "Horas extra {$periodo->mes}/{$periodo->anio}"];
        if ($sumBon > 0) $lineas[] = ['cuenta_contable_id' => $ctaGastoBon, 'debe' => $sumBon, 'haber' => 0.00, 'detalle' => "Bonificación incentivo Dto. 37-2001"];
        if ($sumPat > 0) $lineas[] = ['cuenta_contable_id' => $ctaGastoPat, 'debe' => $sumPat, 'haber' => 0.00, 'detalle' => "Cuota patronal IGSS/IRTRA/INTECAP"];
        if ($sumComp > 0) $lineas[] = ['cuenta_contable_id' => $ctaGastoComp, 'debe' => $sumComp, 'haber' => 0.00, 'detalle' => "Complemento IGSS base mínima"];

        if ($sumIgssPagar > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasivoIgss, 'debe' => 0.00, 'haber' => $sumIgssPagar, 'detalle' => "IGSS/IRTRA/INTECAP por pagar"];
        if ($sumIsr > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasivoIsr, 'debe' => 0.00, 'haber' => $sumIsr, 'detalle' => "ISR empleados por pagar"];
        if ($sumAnt > 0) $lineas[] = ['cuenta_contable_id' => $ctaAnticipo, 'debe' => 0.00, 'haber' => $sumAnt, 'detalle' => "Liquidación anticipo 1ra quincena"];
        if ($sumOtrosDesc > 0) $lineas[] = ['cuenta_contable_id' => $ctaPasivoDesc, 'debe' => 0.00, 'haber' => $sumOtrosDesc, 'detalle' => "Descuentos y préstamos internos"];
        if ($sumNeto > 0) $lineas[] = ['cuenta_contable_id' => $ctaSueldosPagar, 'debe' => 0.00, 'haber' => $sumNeto, 'detalle' => "Sueldos líquidos por pagar {$periodo->mes}/{$periodo->anio}"];

        $diarioMensual = $this->bancoService->crearPolizaBancaria(
            tipoCodigo: 'PD',
            tipoOrigen: 'gasto',
            fecha: $periodo->fecha_fin->toDateString(),
            numeroDocumento: "NOM-MEN-{$periodo->anio}{$periodo->mes}",
            glosa: "Planilla mensual {$periodo->mes}/{$periodo->anio} (sin prestaciones)",
            sucursalId: $this->sucursalDefault(),
            monedaId: $this->monedaDefault(),
            lineas: $lineas,
            userId: $userId
        );

        // Provisiones mensuales sobre sueldo devengado real
        $totAgu = 0.0; $totB14 = 0.0; $totVac = 0.0; $totInd = 0.0;
        foreach ($detalles as $d) {
            $devReal = round((float) $d->salario_ordinario + (float) $d->horas_extra_monto, 2);
            $prov = $this->nominaService->calcularProvisionesMensuales($devReal);
            NomProvisionMensual::updateOrCreate(
                ['anio' => $periodo->anio, 'mes' => $periodo->mes, 'empleado_id' => $d->empleado_id],
                array_merge($prov, [
                    'periodo_id' => $periodo->id,
                    'sueldo_devengado_real' => $devReal,
                ])
            );
            $totAgu = round($totAgu + $prov['prov_aguinaldo'], 2);
            $totB14 = round($totB14 + $prov['prov_bono14'], 2);
            $totVac = round($totVac + $prov['prov_vacaciones'], 2);
            $totInd = round($totInd + $prov['prov_indemnizacion'], 2);
        }

        $diarioProvId = null;
        $totalProv = round($totAgu + $totB14 + $totVac + $totInd, 2);
        if ($totalProv > 0) {
            $lineasProv = [];
            $pares = [
                [$totAgu, $vig?->cta_gasto_aguinaldo_id ?: $ctaGastoSueldo, $vig?->cta_prov_aguinaldo_id ?: $ctaSueldosPagar, 'Aguinaldo'],
                [$totB14, $vig?->cta_gasto_bono14_id ?: $ctaGastoSueldo, $vig?->cta_prov_bono14_id ?: $ctaSueldosPagar, 'Bono 14'],
                [$totVac, $vig?->cta_gasto_vacaciones_id ?: $ctaGastoSueldo, $vig?->cta_prov_vacaciones_id ?: $ctaSueldosPagar, 'Vacaciones'],
                [$totInd, $vig?->cta_gasto_indemnizacion_id ?: $ctaGastoSueldo, $vig?->cta_prov_indemnizacion_id ?: $ctaSueldosPagar, 'Indemnización'],
            ];
            foreach ($pares as [$m, $debe, $haber, $lbl]) {
                if ($m > 0) {
                    $lineasProv[] = ['cuenta_contable_id' => $debe, 'debe' => $m, 'haber' => 0.00, 'detalle' => "Gasto provisión {$lbl}"];
                    $lineasProv[] = ['cuenta_contable_id' => $haber, 'debe' => 0.00, 'haber' => $m, 'detalle' => "Provisión acumulada {$lbl}"];
                }
            }
            $diarioProv = $this->bancoService->crearPolizaBancaria(
                tipoCodigo: 'PD',
                tipoOrigen: 'ajuste',
                fecha: $periodo->fecha_fin->toDateString(),
                numeroDocumento: "NOM-PRV-{$periodo->anio}{$periodo->mes}",
                glosa: "Provisiones laborales mensuales {$periodo->mes}/{$periodo->anio}",
                sucursalId: $this->sucursalDefault(),
                monedaId: $this->monedaDefault(),
                lineas: $lineasProv,
                userId: $userId
            );
            $diarioProvId = $diarioProv->id;
            NomProvisionMensual::where('anio', $periodo->anio)->where('mes', $periodo->mes)->update(['diario_id' => $diarioProvId]);
        }

        return ['diario_id' => $diarioMensual->id, 'diario_provision_id' => $diarioProvId];
    }

    /**
     * Póliza estrictamente separada de PRESTACION (rebajando provisión contra Banco/Caja).
     */
    public function contabilizarPrestacion(NomPrestacionPago $pago, ?int $userId = null): ?int
    {
        $total = round((float) $pago->monto_total, 2);
        if ($total <= 0) {
            return null;
        }

        $vig = $this->resolverVigencia($pago->fecha_pago->toDateString());
        $ctaProv = match ($pago->tipo) {
            'AGUINALDO' => $vig?->cta_prov_aguinaldo_id,
            'BONO14' => $vig?->cta_prov_bono14_id,
            'VACACIONES' => $vig?->cta_prov_vacaciones_id,
            default => $vig?->cta_prov_indemnizacion_id,
        } ?: $this->resolverCuenta(['%provisi%', '%sueldos%', '%gasto%']);

        $ctaPago = $vig?->cta_banco_caja_id ?: $this->resolverCuenta(['%banco%', '%caja general%', '%caja%'], $ctaProv);

        $diario = $this->bancoService->crearPolizaBancaria(
            tipoCodigo: 'PE',
            tipoOrigen: 'gasto',
            fecha: $pago->fecha_pago->toDateString(),
            numeroDocumento: "NOM-{$pago->tipo}-{$pago->id}",
            glosa: "Pago prestación {$pago->tipo} empleado #{$pago->empleado_id}",
            sucursalId: $this->sucursalDefault(),
            monedaId: $this->monedaDefault(),
            lineas: [
                ['cuenta_contable_id' => $ctaProv, 'debe' => $total, 'haber' => 0.00, 'detalle' => "Rebaja provisión {$pago->tipo}"],
                ['cuenta_contable_id' => $ctaPago, 'debe' => 0.00, 'haber' => $total, 'detalle' => "Pago {$pago->tipo}"],
            ],
            userId: $userId
        );

        return $diario->id;
    }

    private function resolverCuenta(array $patrones, ?int $excluirId = null): int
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
        $fallback = CtbNomenclatura::where('acepta_movimientos', true)
            ->when($excluirId, fn ($q) => $q->where('id', '!=', $excluirId))
            ->orderBy('codigo_cuenta')
            ->value('id');
        if (!$fallback) {
            throw new InvalidArgumentException('No existe cuenta contable de detalle para contabilizar nóminas.');
        }
        return (int) $fallback;
    }

    private function sucursalDefault(): int
    {
        return (int) (Auth::user()?->sucursal_id ?: Sucursal::query()->value('id') ?: 1);
    }

    private function monedaDefault(): int
    {
        return (int) (Moneda::where('codigo', 'GTQ')->value('id') ?: Moneda::query()->value('id') ?: 1);
    }
}
