<?php

namespace App\Services\Nominas;

use App\Models\Nominas\NomContrato;
use App\Models\Nominas\NomDescuentoRecurrente;
use App\Models\Nominas\NomEmpleado;
use App\Models\Nominas\NomFrecuenciaPago;
use App\Models\Nominas\NomHistorialSalario;
use App\Models\Nominas\NomIncidencia;
use App\Models\Nominas\NomPeriodo;
use App\Models\Nominas\NomPlanillaDetalle;
use App\Models\Nominas\NomPlanillaIva;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomPrestamoAbono;
use App\Models\Nominas\NomPrestamoInterno;
use App\Services\AuditoriaService;
use App\Services\Contabilidad\PeriodoContableService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class NominaGestionService
{
    public function __construct(
        private readonly NominaGuatemalaService $nominaService,
        private readonly NominaContabilidadService $contabService,
        private readonly PeriodoContableService $periodoService
    ) {
    }

    public function crearEmpleado(array $data, ?int $userId = null): NomEmpleado
    {
        $userId = $userId ?? Auth::id();
        return DB::transaction(function () use ($data, $userId) {
            $codigo = !empty($data['codigo_empleado'])
                ? strtoupper(trim((string) $data['codigo_empleado']))
                : $this->generarCodigoEmpleado();

            $estado = strtoupper((string) ($data['estado'] ?? 'ACTIVO'));
            $activo = array_key_exists('activo', $data)
                ? (bool) $data['activo']
                : ($estado !== 'INACTIVO');

            $emp = NomEmpleado::create([
                'codigo_empleado' => $codigo,
                'cliente_id' => $data['cliente_id'] ?? null,
                'nombres' => trim($data['nombres']),
                'apellidos' => trim($data['apellidos']),
                'dpi' => $data['dpi'] ?? null,
                'nit' => $data['nit'] ?? null,
                'numero_igss' => $data['numero_igss'] ?? null,
                'genero' => $data['genero'] ?? null,
                'puesto' => trim($data['puesto']),
                'departamento_id' => $data['departamento_id'] ?? null,
                'frecuencia_pago_id' => $data['frecuencia_pago_id'] ?? null,
                'sucursal_id' => $data['sucursal_id'] ?? Auth::user()?->sucursal_id,
                'jornada' => $data['jornada'],
                'regimen_igss' => $data['regimen_igss'],
                'salario_base' => round((float) $data['salario_base'], 2),
                'bonificacion_incentivo' => round((float) ($data['bonificacion_incentivo'] ?? 250.00), 2),
                'dias_vacaciones_contrato' => (int) ($data['dias_vacaciones_contrato'] ?? 15),
                'anticipo_modo' => $data['anticipo_modo'] ?? 'HEREDA',
                'anticipo_valor' => round((float) ($data['anticipo_valor'] ?? 0), 2),
                'banco_nombre' => $data['banco_nombre'] ?? null,
                'cuenta_bancaria' => $data['cuenta_bancaria'] ?? null,
                'cuenta_ahorro' => $data['cuenta_ahorro'] ?? null,
                'telefono' => $data['telefono'] ?? null,
                'email' => $data['email'] ?? null,
                'direccion' => $data['direccion'] ?? null,
                'fecha_nacimiento' => $data['fecha_nacimiento'] ?? null,
                'fecha_ingreso' => $data['fecha_ingreso'],
                'tiene_igss' => array_key_exists('tiene_igss', $data) ? (bool) $data['tiene_igss'] : true,
                'tiene_irtra' => array_key_exists('tiene_irtra', $data) ? (bool) $data['tiene_irtra'] : true,
                'tiene_intecap' => array_key_exists('tiene_intecap', $data) ? (bool) $data['tiene_intecap'] : true,
                'tiene_aguinaldo' => array_key_exists('tiene_aguinaldo', $data) ? (bool) $data['tiene_aguinaldo'] : true,
                'tiene_bono14' => array_key_exists('tiene_bono14', $data) ? (bool) $data['tiene_bono14'] : true,
                'tiene_vacaciones' => array_key_exists('tiene_vacaciones', $data) ? (bool) $data['tiene_vacaciones'] : true,
                'estado' => $estado,
                'es_pep' => (bool) ($data['es_pep'] ?? false),
                'es_directivo' => (bool) ($data['es_directivo'] ?? false),
                'activo' => $activo,
            ]);

            $contrato = NomContrato::create([
                'empleado_id' => $emp->id,
                'numero_ciclo' => 1,
                'fecha_ingreso' => $emp->fecha_ingreso,
                'salario_inicial' => $emp->salario_base,
                'puesto' => $emp->puesto,
                'estado' => $activo ? 'VIGENTE' : 'FINALIZADO',
                'usuario_id' => $userId,
            ]);
            $emp->contratacion_actual_id = $contrato->id;
            $emp->save();

            NomHistorialSalario::create([
                'empleado_id' => $emp->id,
                'salario_anterior' => 0.00,
                'salario_nuevo' => $emp->salario_base,
                'bonificacion_anterior' => 0.00,
                'bonificacion_nueva' => $emp->bonificacion_incentivo,
                'fecha_vigencia' => $emp->fecha_ingreso,
                'motivo' => 'Alta inicial',
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'crear_empleado',
                tabla: 'nom_empleados',
                registroId: (string) $emp->id,
                datosNuevos: $emp->toArray(),
                descripcion: "Empleado creado: {$emp->codigo_empleado} {$emp->nombre_completo}"
            );

            return $emp->fresh(['departamento', 'frecuenciaPago', 'contratoActual']);
        });
    }

    public function actualizarEmpleado(int $id, array $data, ?int $userId = null): NomEmpleado
    {
        $userId = $userId ?? Auth::id();
        $emp = NomEmpleado::findOrFail($id);

        return DB::transaction(function () use ($emp, $data, $userId) {
            $salAnt = (float) $emp->salario_base;
            $bonAnt = (float) $emp->bonificacion_incentivo;

            $filtered = array_filter($data, fn ($v) => $v !== null);
            unset($filtered['fecha_vigencia_salario'], $filtered['motivo_cambio_salario']);
            if (array_key_exists('codigo_empleado', $filtered)) {
                $filtered['codigo_empleado'] = strtoupper(trim((string) $filtered['codigo_empleado']));
            }
            $emp->fill($filtered);

            foreach ([
                'tiene_igss', 'tiene_irtra', 'tiene_intecap',
                'tiene_aguinaldo', 'tiene_bono14', 'tiene_vacaciones',
                'es_pep', 'es_directivo',
            ] as $boolCol) {
                if (array_key_exists($boolCol, $data)) {
                    $emp->{$boolCol} = (bool) $data[$boolCol];
                }
            }

            if (array_key_exists('estado', $data) && $data['estado'] !== null) {
                $emp->estado = strtoupper((string) $data['estado']);
                if (!array_key_exists('activo', $data)) {
                    $emp->activo = $emp->estado !== 'INACTIVO';
                }
            }
            if (array_key_exists('activo', $data) && $data['activo'] !== null) {
                $emp->activo = (bool) $data['activo'];
                if (!array_key_exists('estado', $data)) {
                    $emp->estado = $emp->activo ? ($emp->estado === 'INACTIVO' ? 'ACTIVO' : $emp->estado) : 'INACTIVO';
                }
            }
            $emp->save();

            if (abs((float) $emp->salario_base - $salAnt) > 0.009 || abs((float) $emp->bonificacion_incentivo - $bonAnt) > 0.009) {
                NomHistorialSalario::create([
                    'empleado_id' => $emp->id,
                    'salario_anterior' => $salAnt,
                    'salario_nuevo' => $emp->salario_base,
                    'bonificacion_anterior' => $bonAnt,
                    'bonificacion_nueva' => $emp->bonificacion_incentivo,
                    'fecha_vigencia' => $data['fecha_vigencia_salario'] ?? now()->toDateString(),
                    'motivo' => $data['motivo_cambio_salario'] ?? 'Actualización salarial',
                    'usuario_id' => $userId,
                ]);
            }

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'actualizar_empleado',
                tabla: 'nom_empleados',
                registroId: (string) $emp->id,
                datosNuevos: $emp->toArray(),
                descripcion: "Empleado actualizado: {$emp->codigo_empleado}"
            );

            return $emp->fresh(['departamento', 'frecuenciaPago', 'contratoActual']);
        });
    }

    public function darDeBajaEmpleado(int $id, string $fechaBaja, string $motivo, ?int $userId = null): NomEmpleado
    {
        $userId = $userId ?? Auth::id();
        $emp = NomEmpleado::findOrFail($id);

        if (!$emp->activo && $emp->estado === 'INACTIVO') {
            throw new InvalidArgumentException('El empleado ya se encuentra dado de baja.');
        }

        return DB::transaction(function () use ($emp, $fechaBaja, $motivo, $userId) {
            NomContrato::where('empleado_id', $emp->id)
                ->where('estado', 'VIGENTE')
                ->update([
                    'fecha_baja' => $fechaBaja,
                    'motivo_baja' => trim($motivo),
                    'estado' => 'FINALIZADO',
                ]);

            $emp->update([
                'fecha_baja' => $fechaBaja,
                'motivo_baja' => trim($motivo),
                'estado' => 'INACTIVO',
                'activo' => false,
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'baja_empleado',
                tabla: 'nom_empleados',
                registroId: (string) $emp->id,
                datosNuevos: ['fecha_baja' => $fechaBaja, 'motivo_baja' => trim($motivo)],
                descripcion: "Baja laboral de {$emp->codigo_empleado}: {$motivo}"
            );

            return $emp->fresh(['departamento', 'frecuenciaPago', 'contratos']);
        });
    }

    public function reingresarEmpleado(int $id, array $data, ?int $userId = null): NomEmpleado
    {
        $userId = $userId ?? Auth::id();
        $emp = NomEmpleado::findOrFail($id);

        if ($emp->activo && $emp->estado !== 'INACTIVO') {
            throw new InvalidArgumentException('Solo se puede reingresar a un empleado que esté dado de baja (INACTIVO).');
        }

        return DB::transaction(function () use ($emp, $data, $userId) {
            $salAnt = (float) $emp->salario_base;
            $bonAnt = (float) $emp->bonificacion_incentivo;

            $maxCiclo = (int) NomContrato::where('empleado_id', $emp->id)->max('numero_ciclo');
            $nuevoSalario = isset($data['salario_base']) ? round((float) $data['salario_base'], 2) : $salAnt;
            $nuevaBonif = isset($data['bonificacion_incentivo']) ? round((float) $data['bonificacion_incentivo'], 2) : $bonAnt;
            $nuevoPuesto = !empty($data['puesto']) ? trim((string) $data['puesto']) : $emp->puesto;
            $fechaIngreso = $data['fecha_ingreso'];

            $contrato = NomContrato::create([
                'empleado_id' => $emp->id,
                'numero_ciclo' => $maxCiclo + 1,
                'fecha_ingreso' => $fechaIngreso,
                'salario_inicial' => $nuevoSalario,
                'puesto' => $nuevoPuesto,
                'estado' => 'VIGENTE',
                'usuario_id' => $userId,
            ]);

            $emp->update([
                'fecha_ingreso' => $fechaIngreso,
                'fecha_baja' => null,
                'motivo_baja' => null,
                'puesto' => $nuevoPuesto,
                'departamento_id' => $data['departamento_id'] ?? $emp->departamento_id,
                'sucursal_id' => $data['sucursal_id'] ?? $emp->sucursal_id,
                'salario_base' => $nuevoSalario,
                'bonificacion_incentivo' => $nuevaBonif,
                'contratacion_actual_id' => $contrato->id,
                'estado' => 'ACTIVO',
                'activo' => true,
            ]);

            NomHistorialSalario::create([
                'empleado_id' => $emp->id,
                'salario_anterior' => $salAnt,
                'salario_nuevo' => $nuevoSalario,
                'bonificacion_anterior' => $bonAnt,
                'bonificacion_nueva' => $nuevaBonif,
                'fecha_vigencia' => $fechaIngreso,
                'motivo' => $data['motivo'] ?? "Reingreso laboral (ciclo #{$contrato->numero_ciclo})",
                'usuario_id' => $userId,
            ]);

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'reingreso_empleado',
                tabla: 'nom_empleados',
                registroId: (string) $emp->id,
                datosNuevos: $contrato->toArray(),
                descripcion: "Reingreso laboral de {$emp->codigo_empleado} (ciclo #{$contrato->numero_ciclo})"
            );

            return $emp->fresh(['departamento', 'frecuenciaPago', 'contratos', 'contratoActual']);
        });
    }

    public function crearHistorialSalario(int $empleadoId, array $data, ?int $userId = null): NomHistorialSalario
    {
        $emp = NomEmpleado::findOrFail($empleadoId);
        return NomHistorialSalario::create([
            'empleado_id' => $emp->id,
            'salario_anterior' => round((float) ($data['salario_anterior'] ?? $emp->salario_base), 2),
            'salario_nuevo' => round((float) $data['salario_nuevo'], 2),
            'bonificacion_anterior' => round((float) ($data['bonificacion_anterior'] ?? $emp->bonificacion_incentivo), 2),
            'bonificacion_nueva' => round((float) ($data['bonificacion_nueva'] ?? $emp->bonificacion_incentivo), 2),
            'fecha_vigencia' => $data['fecha_vigencia'],
            'motivo' => $data['motivo'] ?? 'Ajuste salarial manual',
            'usuario_id' => $userId ?? Auth::id(),
        ]);
    }

    public function actualizarHistorialSalario(int $id, array $data): NomHistorialSalario
    {
        $hist = NomHistorialSalario::findOrFail($id);
        $hist->update(array_intersect_key($data, array_flip([
            'salario_anterior', 'salario_nuevo', 'bonificacion_anterior',
            'bonificacion_nueva', 'fecha_vigencia', 'motivo',
        ])));
        return $hist->fresh();
    }

    public function eliminarHistorialSalario(int $id): void
    {
        $hist = NomHistorialSalario::findOrFail($id);
        $hist->delete();
    }

    private function generarCodigoEmpleado(): string
    {
        $existentes = NomEmpleado::where('codigo_empleado', 'like', 'EMP-%')->pluck('codigo_empleado');
        $max = 0;
        foreach ($existentes as $cod) {
            if (preg_match('/^EMP-(\d+)$/', $cod, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        $next = $max + 1;
        do {
            $candidato = 'EMP-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while (NomEmpleado::where('codigo_empleado', $candidato)->exists());

        return $candidato;
    }

    public function procesarPeriodo(array $data, ?int $userId = null): NomPeriodo
    {
        $anio = (int) $data['anio'];
        $mes = (int) $data['mes'];
        $tipo = strtoupper($data['tipo']); // ANTICIPO | MENSUAL

        $fechaInicio = $tipo === 'ANTICIPO'
            ? Carbon::create($anio, $mes, 1)->toDateString()
            : Carbon::create($anio, $mes, 1)->toDateString();
        $fechaFin = $tipo === 'ANTICIPO'
            ? Carbon::create($anio, $mes, 15)->toDateString()
            : Carbon::create($anio, $mes, 1)->endOfMonth()->toDateString();

        $this->periodoService->asegurarPeriodoAbierto($fechaFin);

        $periodo = NomPeriodo::firstOrCreate(
            ['anio' => $anio, 'mes' => $mes, 'tipo' => $tipo],
            ['fecha_inicio' => $fechaInicio, 'fecha_fin' => $fechaFin, 'estado' => 'ABIERTO']
        );

        if ($periodo->estado === 'CERRADO') {
            throw new InvalidArgumentException("El período {$tipo} {$mes}/{$anio} está CERRADO. Reábrelo antes de recalcular.");
        }

        if (!empty($data['firmantes'])) {
            $periodo->firmantes_json = json_encode($data['firmantes']);
            $periodo->save();
        }

        $vig = $this->contabService->resolverVigencia($fechaFin);
        $baseMinimaIgss = (float) ($data['base_minima_igss'] ?? $vig?->base_minima_igss ?? 0.0);

        $empleados = NomEmpleado::with('frecuenciaPago')->where('activo', true)->orderBy('apellidos')->get();

        // Anticipo ya calculado/pagado en el mismo mes para descontarlo al cierre mensual
        $anticiposMes = [];
        if ($tipo === 'MENSUAL') {
            $periodoAnt = NomPeriodo::where('anio', $anio)->where('mes', $mes)->where('tipo', 'ANTICIPO')->first();
            if ($periodoAnt) {
                $anticiposMes = NomPlanillaDetalle::where('periodo_id', $periodoAnt->id)
                    ->pluck('salario_neto', 'empleado_id')
                    ->all();
            }
        }

        DB::transaction(function () use ($periodo, $empleados, $anio, $mes, $tipo, $baseMinimaIgss, $anticiposMes) {
            NomPlanillaDetalle::where('periodo_id', $periodo->id)->delete();

            foreach ($empleados as $emp) {
                if ($tipo === 'ANTICIPO') {
                    $pctDefault = (float) ($emp->frecuenciaPago?->porcentaje_anticipo_default ?? 40.0);
                    $anticipo = $this->nominaService->calcularAnticipoQuincenal(
                        (float) $emp->salario_base,
                        (string) $emp->anticipo_modo,
                        (float) $emp->anticipo_valor,
                        $pctDefault
                    );
                    NomPlanillaDetalle::create([
                        'periodo_id' => $periodo->id,
                        'empleado_id' => $emp->id,
                        'dias_laborados' => 15,
                        'salario_ordinario' => $anticipo,
                        'total_devengado' => $anticipo,
                        'salario_neto' => $anticipo,
                        'es_anticipo' => true,
                    ]);
                    continue;
                }

                // Incidencias del mes
                $incidencias = NomIncidencia::where('empleado_id', $emp->id)
                    ->where('anio', $anio)
                    ->where('mes', $mes)
                    ->where('estado', '!=', 'ANULADA')
                    ->get();

                $diasSuspension = (int) $incidencias->whereIn('tipo', ['SUSPENSION_IGSS', 'MATERNIDAD'])->sum('cantidad');
                $diasFalta = (int) $incidencias->where('tipo', 'FALTA')->sum('cantidad');
                $horasExtra = (float) $incidencias->where('tipo', 'HORAS_EXTRA')->sum('cantidad');
                $bonosVar = round((float) $incidencias->where('tipo', 'BONO_VARIABLE')->sum('monto'), 2);

                $ajuste = $this->nominaService->calcularAjusteDiasSuspension(
                    (float) $emp->salario_base,
                    (float) $emp->bonificacion_incentivo,
                    $diasSuspension,
                    $diasFalta
                );

                // Descuentos recurrentes activos
                $descRec = round((float) NomDescuentoRecurrente::where('empleado_id', $emp->id)
                    ->where('activo', true)
                    ->whereDate('fecha_inicio', '<=', $periodo->fecha_fin)
                    ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $periodo->fecha_inicio))
                    ->sum('monto_mensual'), 2);

                // Cuotas préstamos internos activos
                $cuotaPrestamo = 0.0;
                $prestamos = NomPrestamoInterno::where('empleado_id', $emp->id)->where('estado', 'ACTIVO')->get();
                foreach ($prestamos as $pr) {
                    $cuotaPrestamo = round($cuotaPrestamo + min((float) $pr->saldo_pendiente, (float) $pr->cuota_mensual), 2);
                }

                $creditoIva = (float) (NomPlanillaIva::where('empleado_id', $emp->id)->where('anio', $anio)->value('credito_iva_anual') ?? 0.0);
                $anticipoDesc = round((float) ($anticiposMes[$emp->id] ?? 0.0), 2);

                // Calcular planilla consolidada (muestra Sueldo Ordinario completo y descuenta Anticipo en deducciones)
                $calc = $this->nominaService->calcularNominaMensual([
                    'salario_ordinario' => $ajuste['salario_ordinario'],
                    'horas_extra' => $horasExtra,
                    'bonificacion_incentivo' => $ajuste['bonificacion_incentivo'],
                    'otros_ingresos' => $bonosVar,
                    'jornada' => $emp->jornada,
                    'regimen_igss' => $emp->regimen_igss,
                    'base_minima_igss' => $baseMinimaIgss,
                    'credito_iva_anual' => $creditoIva,
                    'anticipo_quincenal' => $anticipoDesc,
                    'otros_descuentos' => round($descRec + $cuotaPrestamo, 2),
                ]);

                // Recalcular ISR marginal incluyendo ingresos variables (horas extra + bonos variables)
                $isrAjustado = $this->nominaService->calcularIsrConVariables(
                    $ajuste['salario_ordinario'],
                    round($calc['horas_extra_monto'] + $bonosVar, 2),
                    $ajuste['bonificacion_incentivo'],
                    $calc['igss_laboral'],
                    $creditoIva,
                    $mes === 12,
                    0.0
                );
                if ($isrAjustado > $calc['isr_mensual']) {
                    $difIsr = round($isrAjustado - $calc['isr_mensual'], 2);
                    $aplicable = round(min($calc['salario_neto'], $difIsr), 2);
                    $calc['isr_mensual'] = round($calc['isr_mensual'] + $aplicable, 2);
                    $calc['total_deducciones'] = round($calc['total_deducciones'] + $aplicable, 2);
                    $calc['salario_neto'] = round(max(0.0, $calc['total_devengado'] - $calc['total_deducciones']), 2);
                }

                $prestamoAplicado = round(min($cuotaPrestamo, $calc['otros_descuentos']), 2);

                NomPlanillaDetalle::create([
                    'periodo_id' => $periodo->id,
                    'empleado_id' => $emp->id,
                    'dias_laborados' => $ajuste['dias_laborados'],
                    'dias_suspension' => $ajuste['dias_suspension'],
                    'salario_ordinario' => $calc['salario_ordinario'],
                    'horas_extra_monto' => $calc['horas_extra_monto'],
                    'bonificacion_incentivo' => $calc['bonificacion_incentivo'],
                    'otros_ingresos' => $calc['otros_ingresos'],
                    'total_devengado' => $calc['total_devengado'],
                    'igss_laboral' => $calc['igss_laboral'],
                    'isr_mensual' => $calc['isr_mensual'],
                    'base_isr_variable' => round($calc['horas_extra_monto'] + $bonosVar, 2),
                    'credito_iva' => $creditoIva,
                    'anticipo_descontado' => $calc['anticipo_descontado'],
                    'prestamo_descontado' => $prestamoAplicado,
                    'otros_descuentos' => round(max(0.0, $calc['otros_descuentos'] - $prestamoAplicado), 2),
                    'total_deducciones' => $calc['total_deducciones'],
                    'salario_neto' => $calc['salario_neto'],
                    'igss_patronal' => $calc['igss_patronal'],
                    'irtra' => $calc['irtra'],
                    'intecap' => $calc['intecap'],
                    'complemento_igss' => $calc['complemento_igss'],
                    'es_anticipo' => false,
                ]);
            }
        });

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'procesar_periodo',
            tabla: 'nom_periodos',
            registroId: (string) $periodo->id,
            datosNuevos: ['anio' => $anio, 'mes' => $mes, 'tipo' => $tipo],
            descripcion: "Planilla {$tipo} {$mes}/{$anio} procesada"
        );

        return $periodo->fresh(['detalles.empleado.departamento', 'diario', 'diarioProvision']);
    }

    public function cerrarPeriodo(int $periodoId, ?int $userId = null): NomPeriodo
    {
        $userId = $userId ?? Auth::id();
        $periodo = NomPeriodo::with('detalles')->findOrFail($periodoId);

        if ($periodo->estado === 'CERRADO') {
            throw new InvalidArgumentException('El período de nómina ya se encuentra cerrado.');
        }

        $this->periodoService->asegurarPeriodoAbierto($periodo->fecha_fin);

        return DB::transaction(function () use ($periodo, $userId) {
            if ($periodo->tipo === 'ANTICIPO') {
                $diarioId = $this->contabService->contabilizarAnticipo($periodo, $userId);
                $periodo->diario_id = $diarioId;
            } else {
                // Aplicar abonos de préstamos internos al cerrar planilla mensual
                foreach ($periodo->detalles as $det) {
                    if ((float) $det->prestamo_descontado <= 0) {
                        continue;
                    }
                    $restante = (float) $det->prestamo_descontado;
                    $prestamos = NomPrestamoInterno::where('empleado_id', $det->empleado_id)->where('estado', 'ACTIVO')->get();
                    foreach ($prestamos as $pr) {
                        if ($restante <= 0) {
                            break;
                        }
                        $abono = round(min($restante, (float) $pr->saldo_pendiente, (float) $pr->cuota_mensual), 2);
                        if ($abono <= 0) {
                            continue;
                        }
                        $nuevoSaldo = round(max(0.0, (float) $pr->saldo_pendiente - $abono), 2);
                        $pr->saldo_pendiente = $nuevoSaldo;
                        $pr->estado = $nuevoSaldo <= 0.01 ? 'LIQUIDADO' : 'ACTIVO';
                        $pr->save();

                        NomPrestamoAbono::create([
                            'prestamo_id' => $pr->id,
                            'periodo_id' => $periodo->id,
                            'fecha' => $periodo->fecha_fin->toDateString(),
                            'monto' => $abono,
                            'saldo_posterior' => $nuevoSaldo,
                        ]);
                        $restante = round($restante - $abono, 2);
                    }
                }

                $polizas = $this->contabService->contabilizarMensualYProvisiones($periodo, $userId);
                $periodo->diario_id = $polizas['diario_id'];
                $periodo->diario_provision_id = $polizas['diario_provision_id'];
            }

            $periodo->estado = 'CERRADO';
            $periodo->cerrado_por = $userId;
            $periodo->cerrado_en = now();
            $periodo->save();

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'cerrar_periodo',
                tabla: 'nom_periodos',
                registroId: (string) $periodo->id,
                datosNuevos: $periodo->toArray(),
                descripcion: "Período nómina {$periodo->tipo} {$periodo->mes}/{$periodo->anio} cerrado y contabilizado"
            );

            return $periodo->fresh(['detalles.empleado', 'diario', 'diarioProvision']);
        });
    }

    public function reabrirPeriodo(int $periodoId, string $motivo, ?int $userId = null): NomPeriodo
    {
        $userId = $userId ?? Auth::id();
        $periodo = NomPeriodo::findOrFail($periodoId);

        if ($periodo->estado !== 'CERRADO') {
            throw new InvalidArgumentException('Solo se puede reabrir un período que esté CERRADO.');
        }

        $this->periodoService->asegurarPeriodoAbierto($periodo->fecha_fin);

        $periodo->update([
            'estado' => 'ABIERTO',
            'reabierto_por' => $userId,
            'reabierto_en' => now(),
            'motivo_reapertura' => trim($motivo),
        ]);

        AuditoriaService::log(
            modulo: 'nominas',
            accion: 'reabrir_periodo',
            tabla: 'nom_periodos',
            registroId: (string) $periodo->id,
            datosNuevos: ['motivo_reapertura' => $motivo],
            descripcion: "Período nómina {$periodo->tipo} {$periodo->mes}/{$periodo->anio} reabierto: {$motivo}"
        );

        return $periodo;
    }

    public function registrarPrestacion(array $data, ?int $userId = null): NomPrestacionPago
    {
        $userId = $userId ?? Auth::id();
        $emp = NomEmpleado::findOrFail((int) $data['empleado_id']);
        $fechaPago = $data['fecha_pago'] ?? now()->toDateString();
        $this->periodoService->asegurarPeriodoAbierto($fechaPago, $emp->sucursal_id);

        $tipo = strtoupper($data['tipo']); // AGUINALDO | BONO14 | VACACIONES | FINIQUITO
        $salario = round((float) ($data['salario_promedio'] ?? $emp->salario_base), 2);
        $dias = (int) ($data['dias_calculados'] ?? 365);

        $indemnizacion = 0.0;
        $aguinaldo = 0.0;
        $bono14 = 0.0;
        $vacaciones = 0.0;
        $preaviso = 0.0;
        $modalidad = $data['modalidad'] ?? '100';
        $despidoInjust = (bool) ($data['despido_injustificado'] ?? false);

        switch ($tipo) {
            case 'AGUINALDO':
                $res = $this->nominaService->calcularAguinaldoProyectado(
                    $salario,
                    $dias,
                    $modalidad,
                    (bool) ($data['proyectar_al_30_nov'] ?? false),
                    (int) ($data['dias_proyectados'] ?? 0)
                );
                $aguinaldo = $res['monto_pago'];
                break;
            case 'BONO14':
                $bono14 = $this->nominaService->calcularBono14($salario, $dias);
                break;
            case 'VACACIONES':
                $vacaciones = round(($salario / 30) * max(0, $dias), 2);
                break;
            case 'FINIQUITO':
                $fin = $this->nominaService->calcularFiniquito(
                    $salario,
                    $dias,
                    (int) ($data['dias_aguinaldo'] ?? 0),
                    (int) ($data['dias_bono14'] ?? 0),
                    (int) ($data['dias_vacaciones'] ?? 0),
                    $despidoInjust
                );
                $indemnizacion = $fin['indemnizacion'];
                $aguinaldo = $fin['aguinaldo_proporcional'];
                $bono14 = $fin['bono14_proporcional'];
                $vacaciones = $fin['vacaciones_proporcionales'];
                if (!empty($data['incluir_preaviso']) && $despidoInjust) {
                    $preaviso = $this->nominaService->calcularPreaviso($salario, $dias);
                }
                break;
        }

        $total = round($indemnizacion + $aguinaldo + $bono14 + $vacaciones + $preaviso, 2);

        return DB::transaction(function () use ($emp, $data, $tipo, $fechaPago, $modalidad, $dias, $salario, $indemnizacion, $aguinaldo, $bono14, $vacaciones, $preaviso, $total, $despidoInjust, $userId) {
            $pago = NomPrestacionPago::create([
                'empleado_id' => $emp->id,
                'periodo_id' => $data['periodo_id'] ?? null,
                'tipo' => $tipo,
                'anio' => (int) Carbon::parse($fechaPago)->year,
                'fecha_pago' => $fechaPago,
                'modalidad' => $modalidad,
                'dias_calculados' => $dias,
                'salario_promedio' => $salario,
                'indemnizacion' => $indemnizacion,
                'aguinaldo' => $aguinaldo,
                'bono14' => $bono14,
                'vacaciones' => $vacaciones,
                'preaviso' => $preaviso,
                'monto_total' => $total,
                'despido_injustificado' => $despidoInjust,
                'observaciones' => $data['observaciones'] ?? null,
                'usuario_id' => $userId,
            ]);

            $diarioId = $this->contabService->contabilizarPrestacion($pago, $userId);
            $pago->diario_id = $diarioId;
            $pago->save();

            AuditoriaService::log(
                modulo: 'nominas',
                accion: 'pagar_prestacion',
                tabla: 'nom_prestaciones_pagos',
                registroId: (string) $pago->id,
                datosNuevos: $pago->toArray(),
                descripcion: "Prestación {$tipo} pagada a {$emp->nombre_completo} por Q" . number_format($total, 2)
            );

            return $pago->fresh(['empleado', 'diario']);
        });
    }
}
