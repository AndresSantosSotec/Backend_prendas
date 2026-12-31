<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\CreditoPrendario;
use App\Models\Sucursal;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReporteClientesController extends BaseReporteController
{
    /**
     * Despacha los 6 reportes extensos del módulo de Clientes en JSON, PDF o Excel (.xlsx).
     * GET /api/v1/clientes/reportes/{tipo}/{formato?}
     */
    public function generar(Request $request, string $tipo, string $formato = 'pdf')
    {
        $formato = strtolower($formato);
        if (!in_array($formato, ['json', 'pdf', 'excel'], true)) {
            $formato = 'pdf';
        }

        $clientes = $this->obtenerClientesFiltrados($request);
        $resumenCreditos = $this->obtenerResumenCreditos($clientes->pluck('id')->all());

        return match ($tipo) {
            'directorio' => $this->reporteDirectorio($request, $clientes, $resumenCreditos, $formato),
            'cartera' => $this->reporteCartera($request, $clientes, $resumenCreditos, $formato),
            'mora' => $this->reporteMora($request, $clientes, $resumenCreditos, $formato),
            'vip_ranking' => $this->reporteVipRanking($request, $clientes, $resumenCreditos, $formato),
            'kyc_ive' => $this->reporteKycIve($request, $clientes, $resumenCreditos, $formato),
            'altas_inactivos' => $this->reporteAltasInactivos($request, $clientes, $resumenCreditos, $formato),
            default => response()->json(['success' => false, 'message' => 'Tipo de reporte no válido.'], 404),
        };
    }

    /**
     * Obtiene clientes aplicando los filtros comunes y el aislamiento de sucursal según rol.
     */
    private function obtenerClientesFiltrados(Request $request)
    {
        $tieneTablaPep = Schema::hasTable('cli_pep');
        $tieneTablaComp = Schema::hasTable('cli_complementos_pep');

        $relaciones = [];
        if ($tieneTablaPep) {
            $relaciones[] = 'pep';
        }
        if ($tieneTablaComp) {
            $relaciones[] = 'complementosPep';
        }

        $q = Cliente::query()->with($relaciones);
        if (Schema::hasColumn('clientes', 'eliminado')) {
            $q->where('eliminado', false);
        }

        // Filtro por sucursal respetando rol global vs local
        $sucursalPermitidaId = $this->resolverSucursalPermitida($request);
        $sucursalParam = trim((string) $request->input('sucursal', ''));
        if ($sucursalPermitidaId !== null) {
            $sucModel = Sucursal::find($sucursalPermitidaId);
            if ($sucModel) {
                $q->where(function ($sub) use ($sucModel) {
                    $sub->where('sucursal', $sucModel->codigo)
                        ->orWhere('sucursal', $sucModel->nombre);
                });
            }
        } elseif ($sucursalParam !== '' && strtolower($sucursalParam) !== 'todas' && strtolower($sucursalParam) !== 'todos') {
            $q->where('sucursal', $sucursalParam);
        }

        $estado = strtolower(trim((string) $request->input('estado', 'todos')));
        if (in_array($estado, ['activo', 'inactivo'], true)) {
            $q->where('estado', $estado);
        }

        $tipoCliente = strtolower(trim((string) $request->input('tipo_cliente', 'todos')));
        if (in_array($tipoCliente, ['regular', 'vip'], true)) {
            $q->where('tipo_cliente', $tipoCliente);
        }

        $clasifIve = strtolower(trim((string) $request->input('clasificacion_ive', 'todos')));
        if ($clasifIve === 'pep') {
            $q->where(function ($sub) use ($tieneTablaPep) {
                $sub->where('es_pep', true);
                if ($tieneTablaPep) {
                    $sub->orWhereHas('pep');
                }
            });
        } elseif ($clasifIve === 'cpe') {
            $q->where('es_cpe', true);
        } elseif ($clasifIve === 'vinculado_pep') {
            if ($tieneTablaComp) {
                $q->whereHas('complementosPep');
            } else {
                $q->whereRaw('1 = 0');
            }
        }

        if ($request->filled('fecha_inicio')) {
            try {
                $q->where('created_at', '>=', Carbon::parse($request->input('fecha_inicio'))->startOfDay());
            } catch (\Throwable) {
            }
        }
        if ($request->filled('fecha_fin')) {
            try {
                $q->where('created_at', '<=', Carbon::parse($request->input('fecha_fin'))->endOfDay());
            } catch (\Throwable) {
            }
        }

        $busqueda = trim((string) $request->input('busqueda', ''));
        if ($busqueda !== '') {
            $q->where(function ($sub) use ($busqueda) {
                $sub->where('nombres', 'like', "%{$busqueda}%")
                    ->orWhere('apellidos', 'like', "%{$busqueda}%")
                    ->orWhere('dpi', 'like', "%{$busqueda}%")
                    ->orWhere('nit', 'like', "%{$busqueda}%")
                    ->orWhere('telefono', 'like', "%{$busqueda}%")
                    ->orWhere('codigo_cliente', 'like', "%{$busqueda}%");
            });
        }

        return $q->orderBy('apellidos')->orderBy('nombres')->get();
    }

    /**
     * Agrega métricas de créditos prendarios por cliente en una sola consulta.
     */
    private function obtenerResumenCreditos(array $clienteIds): array
    {
        if (empty($clienteIds) || !Schema::hasTable('creditos_prendarios')) {
            return [];
        }

        $rows = DB::table('creditos_prendarios')
            ->whereIn('cliente_id', $clienteIds)
            ->whereNotIn('estado', ['anulado', 'rechazado'])
            ->when(Schema::hasColumn('creditos_prendarios', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->selectRaw("
                cliente_id,
                COUNT(*) as total_creditos,
                SUM(CASE WHEN estado IN ('vigente', 'aprobado', 'en_mora', 'vencido') THEN 1 ELSE 0 END) as activos,
                SUM(CASE WHEN estado IN ('liquidado', 'pagado') THEN 1 ELSE 0 END) as liquidados,
                SUM(CASE WHEN estado IN ('en_mora', 'vencido') THEN 1 ELSE 0 END) as en_riesgo,
                COALESCE(MAX(dias_mora), 0) as max_dias_mora,
                COALESCE(SUM(monto_aprobado), 0) as monto_prestado,
                COALESCE(SUM(capital_pendiente), 0) as capital_pendiente,
                COALESCE(SUM(CASE WHEN (interes_generado - interes_pagado) > 0 THEN (interes_generado - interes_pagado) ELSE 0 END), 0) as interes_pendiente,
                COALESCE(SUM(CASE WHEN (mora_generada - mora_pagada) > 0 THEN (mora_generada - mora_pagada) ELSE 0 END), 0) as mora_pendiente,
                MAX(fecha_solicitud) as ultima_operacion
            ")
            ->groupBy('cliente_id')
            ->get();

        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r->cliente_id] = [
                'total_creditos' => (int) $r->total_creditos,
                'activos' => (int) $r->activos,
                'liquidados' => (int) $r->liquidados,
                'en_riesgo' => (int) $r->en_riesgo,
                'max_dias_mora' => (int) $r->max_dias_mora,
                'monto_prestado' => round((float) $r->monto_prestado, 2),
                'capital_pendiente' => round((float) $r->capital_pendiente, 2),
                'interes_pendiente' => round((float) $r->interes_pendiente, 2),
                'mora_pendiente' => round((float) $r->mora_pendiente, 2),
                'ultima_operacion' => $r->ultima_operacion ? Carbon::parse($r->ultima_operacion)->format('Y-m-d') : null,
            ];
        }

        return $map;
    }

    private function emptyCred(): array
    {
        return [
            'total_creditos' => 0,
            'activos' => 0,
            'liquidados' => 0,
            'en_riesgo' => 0,
            'max_dias_mora' => 0,
            'monto_prestado' => 0.0,
            'capital_pendiente' => 0.0,
            'interes_pendiente' => 0.0,
            'mora_pendiente' => 0.0,
            'ultima_operacion' => null,
        ];
    }

    private function clasificarIveCliente(Cliente $c): array
    {
        $pepReg = $c->relationLoaded('pep') ? $c->pep : null;
        $complementos = $c->relationLoaded('complementosPep') ? $c->complementosPep : collect();

        $esPep = (bool) ($c->es_pep ?? false) || $pepReg !== null;
        $esCpe = (bool) ($c->es_cpe ?? false);
        $tienePar = $complementos->contains(fn ($x) => strtolower((string) $x->tipo) === 'parentesco');
        $tieneAso = $complementos->contains(fn ($x) => strtolower((string) $x->tipo) === 'asociado');

        $etiquetas = [];
        if ($esPep) $etiquetas[] = 'PEP';
        if ($esCpe) $etiquetas[] = 'CPE';
        if ($tienePar) $etiquetas[] = 'Parentesco PEP';
        if ($tieneAso) $etiquetas[] = 'Asociado PEP';

        return [
            'es_pep' => $esPep,
            'es_cpe' => $esCpe,
            'tiene_par' => $tienePar,
            'tiene_aso' => $tieneAso,
            'etiqueta' => !empty($etiquetas) ? implode(' / ', $etiquetas) : 'Estándar',
            'cargo_entidad' => trim((string) ($c->cargo_pep_cpe ?: trim(implode(' - ', array_filter([$pepReg?->puesto ?? '', $pepReg?->entidad ?? '']))))),
            'origen' => (string) ($pepReg?->origen ?? ''),
        ];
    }

    private function describirFiltros(Request $request): string
    {
        $partes = [];
        if ($request->filled('estado') && $request->input('estado') !== 'todos') {
            $partes[] = 'Estado: ' . ucfirst((string) $request->input('estado'));
        }
        if ($request->filled('tipo_cliente') && $request->input('tipo_cliente') !== 'todos') {
            $partes[] = 'Tipo: ' . strtoupper((string) $request->input('tipo_cliente'));
        }
        if ($request->filled('clasificacion_ive') && $request->input('clasificacion_ive') !== 'todos') {
            $partes[] = 'IVE: ' . strtoupper((string) $request->input('clasificacion_ive'));
        }
        if ($request->filled('fecha_inicio') || $request->filled('fecha_fin')) {
            $partes[] = 'Período: ' . ($request->input('fecha_inicio') ?: 'Inicio') . ' al ' . ($request->input('fecha_fin') ?: 'Hoy');
        }
        return !empty($partes) ? implode(' | ', $partes) : 'Todos los registros según filtros aplicados';
    }

    private function respuestaJson(string $titulo, array $headers, array $data, array $kpis): JsonResponse
    {
        return response()->json([
            'success' => true,
            'titulo' => $titulo,
            'kpis' => $kpis,
            'headers' => $headers,
            'total' => count($data),
            'data' => $data,
        ]);
    }

    // ==================== 1. DIRECTORIO GENERAL ====================
    private function reporteDirectorio(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Directorio General de Clientes';
        $headers = ['Código', 'Cliente', 'DPI', 'NIT', 'Teléfono', 'Correo', 'Municipio', 'Sucursal', 'Tipo', 'Clasif. IVE', 'Estado', 'Créd. Tot.', 'Créd. Act.', 'Registro'];
        $rows = [];
        $activos = 0;
        $vip = 0;

        foreach ($clientes as $c) {
            $cred = $credMap[$c->id] ?? $this->emptyCred();
            $ive = $this->clasificarIveCliente($c);
            if ($c->estado === 'activo') $activos++;
            if ($c->tipo_cliente === 'vip') $vip++;

            $rows[] = [
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                (string) ($c->dpi ?? ''),
                (string) ($c->nit ?? ''),
                (string) ($c->telefono ?? ''),
                (string) ($c->email ?? ''),
                (string) ($c->municipio ?? ''),
                (string) ($c->sucursal ?? '—'),
                strtoupper((string) ($c->tipo_cliente ?? 'regular')),
                $ive['etiqueta'],
                ucfirst((string) $c->estado),
                $cred['total_creditos'],
                $cred['activos'],
                $c->created_at?->format('Y-m-d') ?? '',
            ];
        }

        $kpis = ['Total Clientes' => count($rows), 'Activos' => $activos, 'VIP' => $vip];
        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'Directorio Clientes', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_Directorio_' . now()->format('Y-m-d') . '.xlsx', [], [], [0, 2, 3, 4]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-directorio-' . now()->format('Y-m-d') . '.pdf', [11, 12], [], 'landscape', ['Elaborado por', 'Revisado por']);
    }

    // ==================== 2. CARTERA Y EXPOSICIÓN ====================
    private function reporteCartera(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Cartera y Exposición Financiera por Cliente';
        $headers = ['Código', 'Cliente', 'DPI', 'Sucursal', 'Total Créd.', 'Activos', 'Liq.', 'Venc./Mora', 'Prestado (Q)', 'Capital Pend. (Q)', 'Int. + Mora Pend. (Q)', 'Última Op.'];
        $rows = [];
        $totPrestado = 0.0;
        $totCapPend = 0.0;
        $totIntMora = 0.0;

        foreach ($clientes as $c) {
            $cred = $credMap[$c->id] ?? $this->emptyCred();
            $intMora = round($cred['interes_pendiente'] + $cred['mora_pendiente'], 2);
            $totPrestado += $cred['monto_prestado'];
            $totCapPend += $cred['capital_pendiente'];
            $totIntMora += $intMora;

            $rows[] = [
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                (string) ($c->dpi ?? ''),
                (string) ($c->sucursal ?? '—'),
                $cred['total_creditos'],
                $cred['activos'],
                $cred['liquidados'],
                $cred['en_riesgo'],
                $formato === 'pdf' ? 'Q ' . number_format($cred['monto_prestado'], 2) : $cred['monto_prestado'],
                $formato === 'pdf' ? 'Q ' . number_format($cred['capital_pendiente'], 2) : $cred['capital_pendiente'],
                $formato === 'pdf' ? 'Q ' . number_format($intMora, 2) : $intMora,
                $cred['ultima_operacion'] ?? '—',
            ];
        }

        $kpis = [
            'Clientes' => count($rows),
            'Total Prestado' => 'Q ' . number_format($totPrestado, 2),
            'Capital Pend.' => 'Q ' . number_format($totCapPend, 2),
            'Int. + Mora Pend.' => 'Q ' . number_format($totIntMora, 2),
        ];
        $totalesRow = ['TOTAL', '', '', '', '', '', '', '', 'Q ' . number_format($totPrestado, 2), 'Q ' . number_format($totCapPend, 2), 'Q ' . number_format($totIntMora, 2), ''];

        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'Cartera Clientes', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_Cartera_' . now()->format('Y-m-d') . '.xlsx', [8, 9, 10], [], [0, 2]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-cartera-' . now()->format('Y-m-d') . '.pdf', [4, 5, 6, 7, 8, 9, 10], $totalesRow, 'landscape', ['Jefe de Créditos', 'Gerencia']);
    }

    // ==================== 3. ACTIVOS Y EN MORA ====================
    private function reporteMora(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Clientes con Créditos Activos y en Mora / Vencidos';
        $headers = ['Código', 'Cliente', 'DPI', 'Teléfono', 'Sucursal', 'Activos', 'En Mora/Venc.', 'Días Mora Máx.', 'Capital Pend. (Q)', 'Int.+Mora Pend. (Q)', 'Saldo Total (Q)'];
        $rows = [];
        $totCap = 0.0;
        $totIntMora = 0.0;
        $totSaldo = 0.0;
        $clientesMora = 0;

        $ordenados = $clientes
            ->filter(function ($c) use ($credMap) {
                $cred = $credMap[$c->id] ?? $this->emptyCred();
                return $cred['activos'] > 0 || $cred['en_riesgo'] > 0 || $cred['capital_pendiente'] > 0;
            })
            ->sortByDesc(function ($c) use ($credMap) {
                $cred = $credMap[$c->id] ?? $this->emptyCred();
                return ($cred['en_riesgo'] > 0 ? 1000000 : 0) + $cred['max_dias_mora'] * 1000 + $cred['capital_pendiente'];
            });

        foreach ($ordenados as $c) {
            $cred = $credMap[$c->id] ?? $this->emptyCred();
            $intMora = round($cred['interes_pendiente'] + $cred['mora_pendiente'], 2);
            $saldo = round($cred['capital_pendiente'] + $intMora, 2);
            if ($cred['en_riesgo'] > 0) $clientesMora++;
            $totCap += $cred['capital_pendiente'];
            $totIntMora += $intMora;
            $totSaldo += $saldo;

            $rows[] = [
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                (string) ($c->dpi ?? ''),
                (string) ($c->telefono ?? ''),
                (string) ($c->sucursal ?? '—'),
                $cred['activos'],
                $cred['en_riesgo'],
                $cred['max_dias_mora'],
                $formato === 'pdf' ? 'Q ' . number_format($cred['capital_pendiente'], 2) : $cred['capital_pendiente'],
                $formato === 'pdf' ? 'Q ' . number_format($intMora, 2) : $intMora,
                $formato === 'pdf' ? 'Q ' . number_format($saldo, 2) : $saldo,
            ];
        }

        $kpis = [
            'Con Saldo Activo' => count($rows),
            'Con Mora/Vencidos' => $clientesMora,
            'Saldo Total' => 'Q ' . number_format($totSaldo, 2),
        ];
        $totalesRow = ['TOTAL', '', '', '', '', '', '', '', 'Q ' . number_format($totCap, 2), 'Q ' . number_format($totIntMora, 2), 'Q ' . number_format($totSaldo, 2)];

        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'Clientes Mora', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_Mora_' . now()->format('Y-m-d') . '.xlsx', [8, 9, 10], [], [0, 2, 3]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-mora-' . now()->format('Y-m-d') . '.pdf', [5, 6, 7, 8, 9, 10], $totalesRow, 'landscape', ['Cobros / Recuperación', 'Gerencia']);
    }

    // ==================== 4. VIP Y RANKING FRECUENTES ====================
    private function reporteVipRanking(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Ranking de Clientes VIP y Frecuentes por Volumen';
        $headers = ['#', 'Código', 'Cliente', 'Tipo', 'Sucursal', 'Total Créd.', 'Liquidados', 'Activos', 'Volumen Prestado (Q)', 'Saldo Actual (Q)', 'Última Op.'];
        $rows = [];
        $totVol = 0.0;

        $ordenados = $clientes
            ->filter(function ($c) use ($credMap) {
                $cred = $credMap[$c->id] ?? $this->emptyCred();
                return $c->tipo_cliente === 'vip' || $cred['total_creditos'] > 0;
            })
            ->sortByDesc(function ($c) use ($credMap) {
                $cred = $credMap[$c->id] ?? $this->emptyCred();
                return $cred['monto_prestado'];
            })
            ->values();

        foreach ($ordenados as $idx => $c) {
            $cred = $credMap[$c->id] ?? $this->emptyCred();
            $saldo = round($cred['capital_pendiente'] + $cred['interes_pendiente'] + $cred['mora_pendiente'], 2);
            $totVol += $cred['monto_prestado'];

            $rows[] = [
                $idx + 1,
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                strtoupper((string) ($c->tipo_cliente ?? 'regular')),
                (string) ($c->sucursal ?? '—'),
                $cred['total_creditos'],
                $cred['liquidados'],
                $cred['activos'],
                $formato === 'pdf' ? 'Q ' . number_format($cred['monto_prestado'], 2) : $cred['monto_prestado'],
                $formato === 'pdf' ? 'Q ' . number_format($saldo, 2) : $saldo,
                $cred['ultima_operacion'] ?? '—',
            ];
        }

        $kpis = ['Clientes Rankeados' => count($rows), 'Volumen Total' => 'Q ' . number_format($totVol, 2)];
        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'Ranking VIP', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_VIP_Ranking_' . now()->format('Y-m-d') . '.xlsx', [8, 9], [], [1]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-vip-ranking-' . now()->format('Y-m-d') . '.pdf', [0, 5, 6, 7, 8, 9], [], 'landscape', ['Dirección Comercial']);
    }

    // ==================== 5. PERFIL KYC / IVE ====================
    private function reporteKycIve(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Perfil KYC / IVE de Clientes (PEP, CPE y Expedientes)';
        $headers = ['Código', 'Cliente', 'DPI', 'NIT', 'Estado KYC', '%', 'Campos Faltantes', 'Clasif. IVE', 'Cargo / Entidad PEP', 'Origen Riqueza'];
        $rows = [];
        $completos = 0;
        $pepCount = 0;
        $cpeCount = 0;

        foreach ($clientes as $c) {
            $dpiValido = !empty($c->dpi) && strlen(preg_replace('/\D/', '', (string) $c->dpi)) >= 13;
            $faltantes = [];
            if (!$dpiValido) $faltantes[] = 'DPI';
            if (empty($c->nit)) $faltantes[] = 'NIT';
            if (empty($c->telefono)) $faltantes[] = 'Teléfono';
            if (empty($c->direccion)) $faltantes[] = 'Dirección';
            if (empty($c->profesion)) $faltantes[] = 'Profesión';
            if (empty($c->fecha_nacimiento)) $faltantes[] = 'Fecha Nac.';

            $pts = 6 - count($faltantes);
            $estadoKyc = $pts === 6 ? 'COMPLETO' : ($pts >= 4 ? 'PARCIAL' : 'INCOMPLETO');
            $pct = round(($pts / 6) * 100);
            if ($estadoKyc === 'COMPLETO') $completos++;

            $ive = $this->clasificarIveCliente($c);
            if ($ive['es_pep']) $pepCount++;
            if ($ive['es_cpe']) $cpeCount++;

            $rows[] = [
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                (string) ($c->dpi ?? ''),
                (string) ($c->nit ?? ''),
                $estadoKyc,
                $formato === 'pdf' ? ($pct . '%') : ($pct / 100),
                !empty($faltantes) ? implode(', ', $faltantes) : 'Ninguno',
                $ive['etiqueta'],
                $ive['cargo_entidad'] ?: '—',
                $ive['origen'] ?: '—',
            ];
        }

        $kpis = ['Total' => count($rows), 'KYC Completos' => $completos, 'PEP' => $pepCount, 'CPE' => $cpeCount];
        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'KYC IVE Clientes', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_KYC_IVE_' . now()->format('Y-m-d') . '.xlsx', [], [5], [0, 2, 3]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-kyc-ive-' . now()->format('Y-m-d') . '.pdf', [5], [], 'landscape', ['Oficial de Cumplimiento']);
    }

    // ==================== 6. ALTAS E INACTIVOS ====================
    private function reporteAltasInactivos(Request $request, $clientes, array $credMap, string $formato)
    {
        $titulo = 'Captación (Altas por Período) y Clientes Inactivos';
        $headers = ['Código', 'Cliente', 'DPI', 'Teléfono', 'Sucursal', 'Tipo', 'Estado', 'Fecha Alta', 'Último Crédito', 'Total Créd.'];
        $rows = [];
        $inactivos = 0;

        foreach ($clientes->sortByDesc('created_at') as $c) {
            $cred = $credMap[$c->id] ?? $this->emptyCred();
            if ($c->estado === 'inactivo') $inactivos++;

            $rows[] = [
                (string) ($c->codigo_cliente ?? $c->id),
                $c->nombre_completo,
                (string) ($c->dpi ?? ''),
                (string) ($c->telefono ?? ''),
                (string) ($c->sucursal ?? '—'),
                strtoupper((string) ($c->tipo_cliente ?? 'regular')),
                ucfirst((string) $c->estado),
                $c->created_at?->format('Y-m-d') ?? '',
                $cred['ultima_operacion'] ?? 'Sin créditos',
                $cred['total_creditos'],
            ];
        }

        $kpis = ['Total en Período' => count($rows), 'Activos' => count($rows) - $inactivos, 'Inactivos' => $inactivos];
        if ($formato === 'json') return $this->respuestaJson($titulo, $headers, $rows, $kpis);
        if ($formato === 'excel') {
            return $this->descargarExcelInstitucional($request, 'Altas e Inactivos', $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, [], 'Clientes_Altas_Inactivos_' . now()->format('Y-m-d') . '.xlsx', [], [], [0, 2, 3]);
        }
        return $this->renderPdfInstitucional($request, $titulo, $this->describirFiltros($request), $kpis, $headers, $rows, 'clientes-altas-inactivos-' . now()->format('Y-m-d') . '.pdf', [9], [], 'landscape', ['Atención al Cliente', 'Gerencia']);
    }
}
