<?php

namespace App\Http\Controllers;

use App\Models\Nominas\NomEmpleado;
use App\Models\Nominas\NomPago;
use App\Models\Nominas\NomPatronoIgss;
use App\Models\Nominas\NomPeriodo;
use App\Models\Nominas\NomPlanillaDetalle;
use App\Models\Nominas\NomPlanillaGrupo;
use App\Models\Nominas\NomPlanillaIva;
use App\Models\Nominas\NomPoliza;
use App\Models\Nominas\NomPrestacionPago;
use App\Models\Nominas\NomProvisionMensual;
use App\Models\Nominas\NomReciboFirmado;
use App\Models\Nominas\NomVacacion;
use App\Models\TbDoc;
use App\Services\Nominas\NominaMotorLegalService;
use App\Services\Nominas\NominaParametrizacionService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NominaReporteController extends BaseReporteController
{
    public function dashboard(Request $request): JsonResponse
    {
        $anio = (int) ($request->input('anio') ?: now()->year);
        $mes = (int) ($request->input('mes') ?: now()->month);
        $sucursalId = $request->filled('sucursal_id') ? (int) $request->input('sucursal_id') : null;

        $empQuery = NomEmpleado::when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId));
        $empleadosActivos = (clone $empQuery)->where('activo', true)->count();
        $empleadosInactivos = (clone $empQuery)->where('activo', false)->count();
        $masaSalarialBase = round((float) (clone $empQuery)->where('activo', true)->sum('salario_base'), 2);

        $pagosMes = NomPago::where('anio', $anio)
            ->where('mes', $mes)
            ->where('estado', 'APLICADO')
            ->when($sucursalId, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->get();

        $pagosMensualIds = $pagosMes->where('tipo_pago', 'MENSUAL')->pluck('empleado_id')->unique();
        $pendientesMes = max(0, $empleadosActivos - $pagosMensualIds->count());

        $provsAnio = NomProvisionMensual::where('anio', $anio)->get();
        $totalProvAnio = round(
            (float) $provsAnio->sum('prov_aguinaldo')
            + (float) $provsAnio->sum('prov_bono14')
            + (float) $provsAnio->sum('prov_vacaciones')
            + (float) $provsAnio->sum('prov_indemnizacion'),
            2
        );

        return response()->json([
            'success' => true,
            'data' => [
                'anio' => $anio,
                'mes' => $mes,
                'empleados_activos' => $empleadosActivos,
                'empleados_inactivos' => $empleadosInactivos,
                'masa_salarial_base' => $masaSalarialBase,
                'pagos_aplicados_mes' => $pagosMes->count(),
                'total_devengado_mes' => round((float) $pagosMes->sum('total_devengado'), 2),
                'total_neto_mes' => round((float) $pagosMes->sum('salario_neto'), 2),
                'total_igss_laboral_mes' => round((float) $pagosMes->sum('igss_laboral'), 2),
                'total_igss_patronal_mes' => round((float) $pagosMes->sum('igss_patronal') + (float) $pagosMes->sum('irtra') + (float) $pagosMes->sum('intecap') + (float) $pagosMes->sum('complemento_igss'), 2),
                'total_isr_mes' => round((float) $pagosMes->sum('isr_retenido'), 2),
                'total_provisiones_anio' => $totalProvAnio,
                'polizas_borrador' => NomPoliza::where('anio', $anio)->where('mes', $mes)->where('estado', 'BORRADOR')->count(),
                'polizas_contabilizadas' => NomPoliza::where('anio', $anio)->where('mes', $mes)->where('estado', 'CONTABILIZADA')->count(),
                'vacaciones_programadas' => NomVacacion::where('estado', 'PROGRAMADA')->count(),
                'pendientes_mes' => $pendientesMes,
            ],
        ]);
    }

    public function reciboPagoPdf(Request $request, int $pagoId)
    {
        $pago = NomPago::with(['empleado.departamento', 'descuentos'])->findOrFail($pagoId);
        $ctx = $this->obtenerContextoInstitucional($pago->sucursal_id ?? $pago->empleado?->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('recibo_nomina', $pago->sucursal_id);

        $view = $pago->tipo_pago === 'ANTICIPO'
            ? 'reportes.nominas.recibo-anticipo'
            : 'reportes.nominas.recibo-pago';

        $pdf = Pdf::loadView($view, [
            'pago' => $pago,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $name = "recibo-{$pago->correlativo}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function planillaPrestacion(Request $request, string $tipo, int $anio, string $formato = 'pdf')
    {
        $tipoNorm = strtoupper(trim($tipo));
        if (!in_array($tipoNorm, ['AGUINALDO', 'BONO14'], true)) {
            abort(422, 'Tipo de prestación inválido.');
        }

        $ctx = $this->obtenerContextoInstitucional();
        $doc = TbDoc::obtenerPlantilla('planilla_nomina');
        $gruposCfg = NomPlanillaGrupo::where('tipo_planilla', $tipoNorm)->where('activo', true)->orderBy('orden')->get();

        $pagos = NomPago::with(['empleado.departamento'])
            ->where('tipo_pago', $tipoNorm)
            ->where('anio', $anio)
            ->where('estado', 'APLICADO')
            ->orderBy('departamento_id')
            ->orderBy('id')
            ->get();

        $filas = $pagos->map(fn ($p) => [
            'codigo' => (string) ($p->empleado?->codigo_empleado ?? ''),
            'nombre' => (string) ($p->empleado?->nombre_completo ?? ''),
            'dpi' => (string) ($p->empleado?->dpi ?? ''),
            'departamento' => (string) ($p->empleado?->departamento?->nombre ?? 'General'),
            'cuenta' => (string) ($p->empleado?->cuenta_bancaria ?? ''),
            'dias' => (float) $p->dias_laborados,
            'monto' => round((float) $p->salario_neto, 2),
            'correlativo' => (string) $p->correlativo,
        ]);

        if ($filas->isEmpty()) {
            $prests = NomPrestacionPago::with(['empleado.departamento'])
                ->where('tipo', $tipoNorm)
                ->where('anio', $anio)
                ->orderBy('id')
                ->get();
            $filas = $prests->map(fn ($p) => [
                'codigo' => (string) ($p->empleado?->codigo_empleado ?? ''),
                'nombre' => (string) ($p->empleado?->nombre_completo ?? ''),
                'dpi' => (string) ($p->empleado?->dpi ?? ''),
                'departamento' => (string) ($p->empleado?->departamento?->nombre ?? 'General'),
                'cuenta' => (string) ($p->empleado?->cuenta_bancaria ?? ''),
                'dias' => (float) $p->dias_calculados,
                'monto' => round((float) $p->monto_total, 2),
                'correlativo' => "PREST-{$p->id}",
            ]);
        }

        $totalMonto = round((float) $filas->sum('monto'), 2);
        $titulo = $tipoNorm === 'AGUINALDO' ? "PLANILLA DE AGUINALDO {$anio} (Dto. 76-78)" : "PLANILLA DE BONO 14 {$anio} (Dto. 42-92)";

        if ($formato === 'excel') {
            $headers = ['Código', 'Colaborador', 'DPI', 'Departamento', 'No. Cuenta', 'Referencia', 'Días', 'Monto a Pagar'];
            $rows = $filas->map(fn ($f) => [
                $f['codigo'], $f['nombre'], $f['dpi'], $f['departamento'],
                $f['cuenta'], $f['correlativo'], $f['dias'], $f['monto'],
            ])->all();

            return $this->descargarExcelInstitucional(
                $request,
                $tipoNorm,
                $titulo,
                "Período fiscal {$anio}",
                ['Total a Pagar' => $totalMonto, 'Colaboradores' => count($rows)],
                $headers,
                $rows,
                [['TOTALES', '', '', '', '', '', '', $totalMonto]],
                "planilla-{$tipoNorm}-{$anio}.xlsx",
                moneyCols: [7],
                percentCols: [],
                textCols: [0, 2, 4, 5]
            );
        }

        $firmantes = [];
        if ($gruposCfg->isNotEmpty()) {
            $g = $gruposCfg->first();
            if ($g->elaboro_nombre) $firmantes[] = ['nombre' => $g->elaboro_nombre, 'titulo' => $g->elaboro_cargo ?: 'Elaboró'];
            if ($g->reviso_nombre) $firmantes[] = ['nombre' => $g->reviso_nombre, 'titulo' => $g->reviso_cargo ?: 'Revisó'];
            if ($g->vobo_nombre) $firmantes[] = ['nombre' => $g->vobo_nombre, 'titulo' => $g->vobo_cargo ?: 'Vo. Bo.'];
        }
        if (empty($firmantes)) {
            $firmantes = [
                ['nombre' => $doc->firmante_1_nombre ?? 'ELABORÓ', 'titulo' => $doc->firmante_1_titulo ?? 'Contabilidad / RRHH'],
                ['nombre' => $doc->firmante_2_nombre ?? 'AUTORIZÓ', 'titulo' => $doc->firmante_2_titulo ?? 'Gerencia General'],
            ];
        }

        $pdf = Pdf::loadView('reportes.nominas.planilla-prestacion', [
            'titulo' => $titulo,
            'tipo' => $tipoNorm,
            'anio' => $anio,
            'filas' => $filas,
            'grupos' => $filas->groupBy('departamento'),
            'totalMonto' => $totalMonto,
            'firmantes' => $firmantes,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'landscape');

        $name = "planilla-{$tipoNorm}-{$anio}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function libroInternoRecibos(Request $request, int $anio, int $mes, string $formato = 'pdf')
    {
        $pagos = NomPago::with(['empleado.departamento'])
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->where('estado', 'APLICADO')
            ->orderBy('correlativo')
            ->get();

        $firmadosIds = NomReciboFirmado::where('anio', $anio)
            ->where('mes', $mes)
            ->pluck('empleado_id')
            ->flip();

        $rows = $pagos->map(fn ($p) => [
            'correlativo' => (string) $p->correlativo,
            'fecha' => $p->fecha_pago?->format('d/m/Y') ?? '',
            'tipo' => (string) $p->tipo_pago,
            'codigo' => (string) ($p->empleado?->codigo_empleado ?? ''),
            'colaborador' => (string) ($p->empleado?->nombre_completo ?? ''),
            'devengado' => round((float) $p->total_devengado, 2),
            'deducciones' => round((float) $p->total_deducciones, 2),
            'neto' => round((float) $p->salario_neto, 2),
            'firmado' => $firmadosIds->has($p->empleado_id) ? 'SÍ' : 'PENDIENTE',
        ])->all();

        $totalNeto = round((float) $pagos->sum('salario_neto'), 2);
        $ctx = $this->obtenerContextoInstitucional();

        if ($formato === 'excel') {
            $headers = ['Correlativo', 'Fecha', 'Tipo', 'Código', 'Colaborador', 'Devengado', 'Deducciones', 'Neto', 'Recibo Firmado'];
            $excelRows = array_map(fn ($r) => array_values($r), $rows);
            return $this->descargarExcelInstitucional(
                $request,
                'Libro Recibos',
                "LIBRO INTERNO DE RECIBOS {$mes}/{$anio}",
                'Control de emisión y resguardo de recibos firmados',
                ['Total Neto' => $totalNeto, 'Recibos' => count($rows)],
                $headers,
                $excelRows,
                [['TOTALES', '', '', '', '', round((float) $pagos->sum('total_devengado'), 2), round((float) $pagos->sum('total_deducciones'), 2), $totalNeto, '']],
                "libro-recibos-{$anio}-{$mes}.xlsx",
                moneyCols: [5, 6, 7],
                percentCols: [],
                textCols: [0, 3]
            );
        }

        $pdf = Pdf::loadView('reportes.nominas.libro-interno-recibos', [
            'anio' => $anio,
            'mes' => $mes,
            'rows' => $rows,
            'totalNeto' => $totalNeto,
            'totalDevengado' => round((float) $pagos->sum('total_devengado'), 2),
            'totalDeducciones' => round((float) $pagos->sum('total_deducciones'), 2),
            'ctx' => $ctx,
        ])->setPaper('A4', 'landscape');

        $name = "libro-recibos-{$anio}-{$mes}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function finiquitoPdf(Request $request, int $prestacionId)
    {
        $prestacion = NomPrestacionPago::with(['empleado.departamento'])->findOrFail($prestacionId);
        $ctx = $this->obtenerContextoInstitucional($prestacion->empleado?->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('ficha_laboral', $prestacion->empleado?->sucursal_id);

        $pdf = Pdf::loadView('reportes.nominas.finiquito', [
            'prestacion' => $prestacion,
            'emp' => $prestacion->empleado,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $name = "finiquito-{$prestacion->empleado?->codigo_empleado}-{$prestacion->id}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function constanciaIsrPdf(Request $request, int $empleadoId, int $anio)
    {
        $emp = NomEmpleado::with('departamento')->findOrFail($empleadoId);
        $pagos = NomPago::where('empleado_id', $emp->id)
            ->where('anio', $anio)
            ->where('estado', 'APLICADO')
            ->orderBy('mes')
            ->orderBy('id')
            ->get();

        $ivaRow = NomPlanillaIva::where('empleado_id', $emp->id)->where('anio', $anio)->first();
        $paramService = app(NominaParametrizacionService::class);
        $motor = app(NominaMotorLegalService::class);
        $paramIsr = $paramService->resolverParametrosIsr($emp->departamento_id, "{$anio}-12-31");

        $rentaBruta = round((float) $pagos->sum('total_devengado'), 2);
        $igssAnual = round((float) $pagos->sum('igss_laboral'), 2);
        $isrRetenido = round((float) $pagos->sum('isr_retenido'), 2);
        $planillaIva = $ivaRow ? (float) $ivaRow->credito_iva_anual : 0.0;

        $ajuste = $motor->ajusteAnualIsr($rentaBruta, $igssAnual, $isrRetenido, $planillaIva, $paramIsr);
        $ctx = $this->obtenerContextoInstitucional($emp->sucursal_id);

        $pdf = Pdf::loadView('reportes.nominas.constancia-isr', [
            'emp' => $emp,
            'anio' => $anio,
            'pagos' => $pagos,
            'rentaBruta' => $rentaBruta,
            'igssAnual' => $igssAnual,
            'isrRetenido' => $isrRetenido,
            'planillaIva' => $planillaIva,
            'paramIsr' => $paramIsr,
            'ajuste' => $ajuste,
            'ctx' => $ctx,
        ])->setPaper('A4', 'portrait');

        $name = "constancia-isr-{$emp->codigo_empleado}-{$anio}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }
    public function reciboPdf(Request $request, int $detalleId)
    {
        $detalle = NomPlanillaDetalle::with(['empleado.departamento', 'periodo'])->findOrFail($detalleId);
        $ctx = $this->obtenerContextoInstitucional($detalle->empleado?->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('recibo_nomina', $detalle->empleado?->sucursal_id);

        $pdf = Pdf::loadView('reportes.nominas.recibo-nomina', [
            'detalle' => $detalle,
            'periodo' => $detalle->periodo,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $name = "recibo-nomina-{$detalle->empleado?->codigo_empleado}-{$detalle->periodo?->mes}-{$detalle->periodo?->anio}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function fichaLaboralPdf(Request $request, int $empleadoId)
    {
        $emp = NomEmpleado::with(['departamento', 'frecuenciaPago', 'historialSalarios', 'contratos'])->findOrFail($empleadoId);
        $ctx = $this->obtenerContextoInstitucional($emp->sucursal_id);
        $doc = TbDoc::obtenerPlantilla('ficha_laboral', $emp->sucursal_id);

        $pdf = Pdf::loadView('reportes.nominas.ficha-laboral', [
            'emp' => $emp,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'portrait');

        $name = "ficha-laboral-{$emp->codigo_empleado}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function planilla(Request $request, int $periodoId, string $formato = 'pdf')
    {
        $periodo = NomPeriodo::with('detalles.empleado.departamento')->findOrFail($periodoId);
        $detalles = $periodo->detalles;
        $ctx = $this->obtenerContextoInstitucional();
        $doc = TbDoc::obtenerPlantilla('planilla_nomina');

        if ($formato === 'excel') {
            $headers = ['Código', 'Colaborador', 'DPI', 'IGSS', 'Departamento', 'Días', 'Ordinario', 'H. Extra', 'Bonif.', 'Devengado', 'IGSS Lab.', 'ISR', 'Anticipo', 'Otros Desc.', 'Neto'];
            $rows = $detalles->map(fn ($d) => [
                (string) ($d->empleado?->codigo_empleado ?? ''),
                (string) ($d->empleado?->nombre_completo ?? ''),
                (string) ($d->empleado?->dpi ?? ''),
                (string) ($d->empleado?->numero_igss ?? ''),
                (string) ($d->empleado?->departamento?->nombre ?? 'General'),
                (int) $d->dias_laborados,
                round((float) $d->salario_ordinario, 2),
                round((float) $d->horas_extra_monto, 2),
                round((float) $d->bonificacion_incentivo, 2),
                round((float) $d->total_devengado, 2),
                round((float) $d->igss_laboral, 2),
                round((float) $d->isr_mensual, 2),
                round((float) $d->anticipo_descontado, 2),
                round((float) $d->prestamo_descontado + (float) $d->otros_descuentos, 2),
                round((float) $d->salario_neto, 2),
            ])->all();

            return $this->descargarExcelInstitucional(
                $request,
                'Planilla',
                "PLANILLA {$periodo->tipo} {$periodo->mes}/{$periodo->anio}",
                "Período {$periodo->fecha_inicio->format('d/m/Y')} al {$periodo->fecha_fin->format('d/m/Y')}",
                ['Total Neto' => round((float) $detalles->sum('salario_neto'), 2)],
                $headers,
                $rows,
                [['TOTALES', '', '', '', '', '', '', '', '', round((float) $detalles->sum('total_devengado'), 2), round((float) $detalles->sum('igss_laboral'), 2), round((float) $detalles->sum('isr_mensual'), 2), round((float) $detalles->sum('anticipo_descontado'), 2), '', round((float) $detalles->sum('salario_neto'), 2)]],
                "planilla-{$periodo->anio}-{$periodo->mes}.xlsx",
                moneyCols: [6, 7, 8, 9, 10, 11, 12, 13, 14],
                percentCols: [],
                textCols: [0, 2, 3]
            );
        }

        $grupos = $detalles->groupBy(fn ($d) => $d->empleado?->departamento?->nombre ?? 'General');
        $firmantes = $periodo->firmantes_json ? (json_decode($periodo->firmantes_json, true) ?: []) : [];
        if (empty($firmantes)) {
            $firmantes = [
                ['nombre' => $doc->firmante_1_nombre ?? 'ELABORÓ', 'titulo' => $doc->firmante_1_titulo ?? 'Contabilidad'],
                ['nombre' => $doc->firmante_2_nombre ?? 'AUTORIZÓ', 'titulo' => $doc->firmante_2_titulo ?? 'Gerencia'],
            ];
        }

        $pdf = Pdf::loadView('reportes.nominas.planilla-nomina', [
            'periodo' => $periodo,
            'detalles' => $detalles,
            'grupos' => $grupos,
            'firmantes' => $firmantes,
            'ctx' => $ctx,
            'doc' => $doc,
        ])->setPaper('A4', 'landscape');

        $name = "planilla-{$periodo->anio}-{$periodo->mes}.pdf";
        return $request->boolean('inline') ? $pdf->stream($name) : $pdf->download($name);
    }

    public function libroIgss(Request $request, int $periodoId, string $formato = 'txt')
    {
        $periodo = NomPeriodo::with('detalles.empleado')->findOrFail($periodoId);
        $detalles = $periodo->detalles;

        if ($formato === 'txt') {
            $lines = [];
            $patrono = NomPatronoIgss::where('activo', true)->orderBy('id')->first();
            if ($patrono) {
                $lines[] = implode('|', [
                    'PATRONO',
                    $patrono->numero_patronal,
                    $patrono->razon_social,
                    $patrono->nit_patrono ?? '',
                    $patrono->codigo_centro_trabajo ?? '',
                ]);
            }
            foreach ($detalles as $d) {
                $e = $d->empleado;
                if (!$e || $e->regimen_igss === 'EXENTO') {
                    continue;
                }
                $lines[] = implode('|', [
                    $periodo->anio,
                    str_pad((string) $periodo->mes, 2, '0', STR_PAD_LEFT),
                    $e->numero_igss ?: '',
                    $e->dpi ?: '',
                    $e->nombre_completo,
                    number_format((float) $d->salario_ordinario + (float) $d->horas_extra_monto, 2, '.', ''),
                    number_format((float) $d->igss_laboral, 2, '.', ''),
                    number_format((float) $d->igss_patronal, 2, '.', ''),
                    number_format((float) $d->irtra, 2, '.', ''),
                    number_format((float) $d->intecap, 2, '.', ''),
                    number_format((float) $d->complemento_igss, 2, '.', ''),
                ]);
            }
            $content = implode("\r\n", $lines) . "\r\n";
            return response($content, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"igss-{$periodo->anio}-{$periodo->mes}.txt\"",
            ]);
        }

        $headers = ['No. IGSS', 'DPI', 'Colaborador', 'Régimen', 'Salario Afecto', 'IGSS Laboral', 'IGSS Patronal', 'IRTRA', 'INTECAP', 'Complemento'];
        $rows = $detalles->map(fn ($d) => [
            (string) ($d->empleado?->numero_igss ?? ''),
            (string) ($d->empleado?->dpi ?? ''),
            (string) ($d->empleado?->nombre_completo ?? ''),
            (string) ($d->empleado?->regimen_igss ?? ''),
            round((float) $d->salario_ordinario + (float) $d->horas_extra_monto, 2),
            round((float) $d->igss_laboral, 2),
            round((float) $d->igss_patronal, 2),
            round((float) $d->irtra, 2),
            round((float) $d->intecap, 2),
            round((float) $d->complemento_igss, 2),
        ])->all();

        return $this->descargarExcelInstitucional(
            $request,
            'Libro IGSS',
            "LIBRO IGSS {$periodo->mes}/{$periodo->anio}",
            'Aportes laborales, patronales, IRTRA, INTECAP y complemento',
            ['Total IGSS Lab.' => round((float) $detalles->sum('igss_laboral'), 2)],
            $headers,
            $rows,
            [],
            "libro-igss-{$periodo->anio}-{$periodo->mes}.xlsx",
            moneyCols: [4, 5, 6, 7, 8, 9],
            percentCols: [],
            textCols: [0, 1]
        );
    }

    public function libroMintrab(Request $request, int $anio, string $formato = 'excel')
    {
        $detalles = NomPlanillaDetalle::with(['empleado', 'periodo'])
            ->whereHas('periodo', fn ($q) => $q->where('anio', $anio)->where('tipo', 'MENSUAL'))
            ->get();

        $headers = ['Período', 'DPI', 'NIT', 'Colaborador', 'Puesto', 'Días', 'Ordinario', 'H. Extra', 'Bonif.', 'IGSS', 'ISR', 'Neto'];
        $rows = $detalles->map(fn ($d) => [
            str_pad((string) ($d->periodo?->mes ?? 0), 2, '0', STR_PAD_LEFT) . "/{$anio}",
            (string) ($d->empleado?->dpi ?? ''),
            (string) ($d->empleado?->nit ?? ''),
            (string) ($d->empleado?->nombre_completo ?? ''),
            (string) ($d->empleado?->puesto ?? ''),
            (int) $d->dias_laborados,
            round((float) $d->salario_ordinario, 2),
            round((float) $d->horas_extra_monto, 2),
            round((float) $d->bonificacion_incentivo, 2),
            round((float) $d->igss_laboral, 2),
            round((float) $d->isr_mensual, 2),
            round((float) $d->salario_neto, 2),
        ])->all();

        if ($formato === 'pdf') {
            $pdfRows = array_map(fn ($r) => array_map(fn ($v, $i) => in_array($i, [6, 7, 8, 9, 10, 11], true) ? 'Q ' . number_format((float) $v, 2) : (string) $v, $r, array_keys($r)), $rows);
            return $this->renderPdfInstitucional($request, "Libro de Salarios Mintrab {$anio}", 'Ministerio de Trabajo y Previsión Social — Guatemala', ['Registros' => count($rows)], $headers, $pdfRows, "libro-mintrab-{$anio}.pdf", [6, 7, 8, 9, 10, 11]);
        }

        return $this->descargarExcelInstitucional($request, 'Mintrab', "Libro de Salarios Mintrab {$anio}", 'Guatemala', ['Registros' => count($rows)], $headers, $rows, [], "libro-mintrab-{$anio}.xlsx", [6, 7, 8, 9, 10, 11], [], [1, 2]);
    }

    public function provisiones(Request $request, int $anio, string $formato = 'excel')
    {
        $items = NomProvisionMensual::with('empleado')->where('anio', $anio)->orderBy('mes')->get();

        $pagadasPorEmp = [];
        foreach (NomPago::where('anio', $anio)->whereIn('tipo_pago', ['AGUINALDO', 'BONO14', 'VACACIONES', 'FINIQUITO'])->where('estado', 'APLICADO')->get() as $pg) {
            $pagadasPorEmp[$pg->empleado_id] = round(($pagadasPorEmp[$pg->empleado_id] ?? 0.0) + (float) $pg->salario_neto, 2);
        }
        foreach (NomPrestacionPago::where('anio', $anio)->get() as $pp) {
            $pagadasPorEmp[$pp->empleado_id] = round(($pagadasPorEmp[$pp->empleado_id] ?? 0.0) + (float) $pp->monto_total, 2);
        }

        $headers = ['Mes', 'Código', 'Colaborador', 'Devengado Real', 'Aguinaldo', 'Bono 14', 'Vacaciones', 'Indemnización', 'Total Prov.', 'Pagado Año', 'Provisión Neta'];
        $vistos = [];
        $rows = $items->map(function ($p) use ($anio, $pagadasPorEmp, &$vistos) {
            $totProv = round((float) $p->prov_aguinaldo + (float) $p->prov_bono14 + (float) $p->prov_vacaciones + (float) $p->prov_indemnizacion, 2);
            $pagado = !isset($vistos[$p->empleado_id]) ? ($pagadasPorEmp[$p->empleado_id] ?? 0.0) : 0.0;
            $vistos[$p->empleado_id] = true;
            $neta = round(max(0.0, $totProv - $pagado), 2);
            return [
                str_pad((string) $p->mes, 2, '0', STR_PAD_LEFT) . "/{$anio}",
                (string) ($p->empleado?->codigo_empleado ?? ''),
                (string) ($p->empleado?->nombre_completo ?? ''),
                round((float) $p->sueldo_devengado_real, 2),
                round((float) $p->prov_aguinaldo, 2),
                round((float) $p->prov_bono14, 2),
                round((float) $p->prov_vacaciones, 2),
                round((float) $p->prov_indemnizacion, 2),
                $totProv,
                $pagado,
                $neta,
            ];
        })->all();

        if ($formato === 'pdf') {
            $pdfRows = array_map(fn ($r) => array_map(fn ($v, $i) => $i >= 3 ? 'Q ' . number_format((float) $v, 2) : (string) $v, $r, array_keys($r)), $rows);
            return $this->renderPdfInstitucional($request, "Provisiones Laborales Acumuladas {$anio}", 'Netas de prestaciones pagadas en el año', ['Registros' => count($rows)], $headers, $pdfRows, "provisiones-{$anio}.pdf", [3, 4, 5, 6, 7, 8, 9, 10]);
        }

        return $this->descargarExcelInstitucional($request, 'Provisiones', "Provisiones Laborales {$anio}", 'Netas de prestaciones pagadas en el año', ['Registros' => count($rows)], $headers, $rows, [], "provisiones-{$anio}.xlsx", [3, 4, 5, 6, 7, 8, 9, 10], [], [1]);
    }

    public function archivoBancario(Request $request, int $periodoId, string $formato = 'excel')
    {
        $periodo = NomPeriodo::with('detalles.empleado')->findOrFail($periodoId);
        $detalles = $periodo->detalles->where('salario_neto', '>', 0)->values();

        if ($formato === 'txt') {
            $lines = $detalles->map(fn ($d) => implode(',', [
                $d->empleado?->codigo_empleado ?? '',
                $d->empleado?->banco_nombre ?? '',
                $d->empleado?->cuenta_bancaria ?? '',
                $d->empleado?->nombre_completo ?? '',
                number_format((float) $d->salario_neto, 2, '.', ''),
            ]))->all();
            return response(implode("\r\n", $lines) . "\r\n", 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"pago-banco-{$periodo->anio}-{$periodo->mes}.txt\"",
            ]);
        }

        $headers = ['Código', 'Banco', 'No. Cuenta', 'Beneficiario', 'Monto a Pagar'];
        $rows = $detalles->map(fn ($d) => [
            (string) ($d->empleado?->codigo_empleado ?? ''),
            (string) ($d->empleado?->banco_nombre ?? ''),
            (string) ($d->empleado?->cuenta_bancaria ?? ''),
            (string) ($d->empleado?->nombre_completo ?? ''),
            round((float) $d->salario_neto, 2),
        ])->all();

        return $this->descargarExcelInstitucional(
            $request,
            'Archivo Bancario',
            "ARCHIVO BANCARIO PLANILLA {$periodo->mes}/{$periodo->anio}",
            'Pago electrónico de salarios líquidos',
            ['Total a Pagar' => round((float) $detalles->sum('salario_neto'), 2)],
            $headers,
            $rows,
            [],
            "archivo-bancario-{$periodo->anio}-{$periodo->mes}.xlsx",
            moneyCols: [4],
            percentCols: [],
            textCols: [0, 2]
        );
    }
}
