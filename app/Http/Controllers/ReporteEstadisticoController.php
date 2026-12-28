<?php

namespace App\Http\Controllers;

use App\Models\CreditoMovimiento;
use App\Models\CreditoPrendario;
use App\Services\PagoService;
use App\Services\Reportes\CalculoPrendarioReporteService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReporteEstadisticoController extends BaseReporteController
{
    public function __construct(
        private readonly PagoService $pagoService,
        private readonly CalculoPrendarioReporteService $calculoService
    ) {
    }

    private function baseCarteraActiva(Request $request)
    {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $q = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])
            ->whereIn('estado', ['vigente', 'vencido', 'en_mora'])
            ->where('capital_pendiente', '>', 0);

        if ($sucursalId) {
            $q->where('sucursal_id', $sucursalId);
        }
        return $q->get();
    }

    private function compilarEstadistico(array $grupos): array
    {
        $totalCapital = array_sum(array_column($grupos, 'capital_pendiente'));
        $totalContratos = array_sum(array_column($grupos, 'contratos'));
        $items = [];
        foreach ($grupos as $label => $g) {
            $items[] = [
                'clasificacion' => $label,
                'contratos' => $g['contratos'],
                'porcentaje_contratos' => $totalContratos > 0 ? round(($g['contratos'] / $totalContratos) * 100, 2) : 0.0,
                'valor_tasacion' => round($g['avaluo'], 2),
                'capital_pendiente' => round($g['capital_pendiente'], 2),
                'porcentaje_cartera' => $totalCapital > 0 ? round(($g['capital_pendiente'] / $totalCapital) * 100, 2) : 0.0,
                'ltv_pct' => $this->calculoService->calcularLTV($g['capital_pendiente'], $g['avaluo']),
            ];
        }
        $estadisticas = [
            'total_grupos' => count($items),
            'total_contratos' => $totalContratos,
            'total_avaluo' => round(array_sum(array_column($items, 'valor_tasacion')), 2),
            'capital_total' => round($totalCapital, 2),
        ];
        return compact('items', 'estadisticas');
    }

    private function responderEstadistico(Request $request, string $formato, string $titulo, string $slug, array $data)
    {
        if ($formato === 'json') {
            return response()->json(['success' => true, 'data' => $data['items'], 'estadisticas' => $data['estadisticas']]);
        }

        if ($formato === 'pdf') {
            $headers = ['Clasificación', 'Contratos', '% Contratos', 'Avalúo Total', 'Saldo Capital', '% Cartera', 'LTV %'];
            $rows = array_map(fn ($i) => [
                $i['clasificacion'], $i['contratos'], number_format($i['porcentaje_contratos'], 2) . '%',
                'Q ' . number_format($i['valor_tasacion'], 2), 'Q ' . number_format($i['capital_pendiente'], 2),
                number_format($i['porcentaje_cartera'], 2) . '%', number_format($i['ltv_pct'], 2) . '%',
            ], $data['items']);
            $totales = [
                'TOTAL', $data['estadisticas']['total_contratos'], '100.00%',
                'Q ' . number_format($data['estadisticas']['total_avaluo'], 2),
                'Q ' . number_format($data['estadisticas']['capital_total'], 2), '100.00%',
                number_format($this->calculoService->calcularLTV($data['estadisticas']['capital_total'], $data['estadisticas']['total_avaluo']), 2) . '%',
            ];
            return $this->renderPdfInstitucional(
                $request,
                $titulo,
                'Corte al ' . now()->format('d/m/Y'),
                ['Contratos' => $data['estadisticas']['total_contratos'], 'Avalúo' => 'Q ' . number_format($data['estadisticas']['total_avaluo'], 2), 'Saldo Capital' => 'Q ' . number_format($data['estadisticas']['capital_total'], 2)],
                $headers,
                $rows,
                "{$slug}-" . now()->format('Y-m-d') . '.pdf',
                [1, 2, 3, 4, 5, 6],
                $totales
            );
        }

        $headers = ['Clasificación', 'Contratos', '% Contratos', 'Avalúo Total', 'Saldo Capital', '% Cartera', 'LTV %'];
        $rows = array_map(fn ($i) => [
            $i['clasificacion'], (int) $i['contratos'], (float) $i['porcentaje_contratos'],
            (float) $i['valor_tasacion'], (float) $i['capital_pendiente'], (float) $i['porcentaje_cartera'], (float) $i['ltv_pct'],
        ], $data['items']);
        $summary = [[
            'TOTAL', (int) $data['estadisticas']['total_contratos'], 100.0,
            (float) $data['estadisticas']['total_avaluo'], (float) $data['estadisticas']['capital_total'], 100.0,
            $this->calculoService->calcularLTV($data['estadisticas']['capital_total'], $data['estadisticas']['total_avaluo']),
        ]];

        return $this->descargarExcelInstitucional(
            $request,
            mb_substr($titulo, 0, 31),
            $titulo,
            'Corte al ' . now()->format('d/m/Y'),
            ['Contratos' => $data['estadisticas']['total_contratos'], 'Saldo Capital' => (float) $data['estadisticas']['capital_total']],
            $headers,
            $rows,
            $summary,
            "{$slug}_" . now()->format('Y-m-d') . '.xlsx',
            [3, 4],
            [2, 5, 6]
        );
    }

    // 4.2 Rango de Montos
    private function buildRangoMontos(Request $request): array
    {
        $rangos = [
            'Q 0.01 - Q 500.00' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
            'Q 500.01 - Q 1,500.00' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
            'Q 1,500.01 - Q 5,000.00' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
            'Q 5,000.01 - Q 15,000.00' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
            'Mayor a Q 15,000.00' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
        ];
        foreach ($this->baseCarteraActiva($request) as $c) {
            $cap = (float) $c->capital_pendiente;
            $key = match (true) {
                $cap <= 500 => 'Q 0.01 - Q 500.00',
                $cap <= 1500 => 'Q 500.01 - Q 1,500.00',
                $cap <= 5000 => 'Q 1,500.01 - Q 5,000.00',
                $cap <= 15000 => 'Q 5,000.01 - Q 15,000.00',
                default => 'Mayor a Q 15,000.00',
            };
            $rangos[$key]['contratos']++;
            $rangos[$key]['avaluo'] += (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $rangos[$key]['capital_pendiente'] += $cap;
        }
        return $this->compilarEstadistico($rangos);
    }

    public function rangoMontos(Request $request, string $formato = 'json')
    {
        return $this->responderEstadistico($request, $formato, 'Clasificación de Cartera por Rango de Montos', 'estadistico-rango-montos', $this->buildRangoMontos($request));
    }

    // 4.3 Plazo / Frecuencia de Pago
    private function buildPlazoFrecuencia(Request $request): array
    {
        $grupos = [];
        foreach ($this->baseCarteraActiva($request) as $c) {
            $label = ucfirst((string) ($c->tipo_interes ?: 'mensual')) . ' (' . ((int) ($c->plazo_dias ?: 30)) . ' días)';
            if (!isset($grupos[$label])) {
                $grupos[$label] = ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0];
            }
            $grupos[$label]['contratos']++;
            $grupos[$label]['avaluo'] += (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $grupos[$label]['capital_pendiente'] += (float) $c->capital_pendiente;
        }
        return $this->compilarEstadistico($grupos);
    }

    public function plazoFrecuencia(Request $request, string $formato = 'json')
    {
        return $this->responderEstadistico($request, $formato, 'Clasificación por Plazo y Frecuencia de Pago', 'estadistico-plazo-frecuencia', $this->buildPlazoFrecuencia($request));
    }

    // 4.4 Empeño Nuevo vs Refrendo
    private function buildTipoOperacion(Request $request): array
    {
        $grupos = [
            'Empeño Nuevo (Sin Refrendos)' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
            'Contrato Refrendado (1+ Refrendos)' => ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0],
        ];
        foreach ($this->baseCarteraActiva($request) as $c) {
            $key = ((int) ($c->refrendos_realizados ?? 0)) > 0
                ? 'Contrato Refrendado (1+ Refrendos)'
                : 'Empeño Nuevo (Sin Refrendos)';
            $grupos[$key]['contratos']++;
            $grupos[$key]['avaluo'] += (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $grupos[$key]['capital_pendiente'] += (float) $c->capital_pendiente;
        }
        return $this->compilarEstadistico($grupos);
    }

    public function tipoOperacion(Request $request, string $formato = 'json')
    {
        return $this->responderEstadistico($request, $formato, 'Clasificación por Tipo de Operación (Nuevo vs. Refrendo)', 'estadistico-tipo-operacion', $this->buildTipoOperacion($request));
    }

    // 4.5 Ubicación Geográfica
    private function buildUbicacionGeografica(Request $request): array
    {
        $grupos = [];
        foreach ($this->baseCarteraActiva($request) as $c) {
            $muni = trim((string) ($c->cliente?->municipio ?? ''));
            $suc = trim((string) ($c->sucursal?->nombre ?? ''));
            $label = $muni !== '' ? "{$muni} ({$suc})" : ($suc !== '' ? $suc : 'Sin Ubicación');
            if (!isset($grupos[$label])) {
                $grupos[$label] = ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0];
            }
            $grupos[$label]['contratos']++;
            $grupos[$label]['avaluo'] += (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $grupos[$label]['capital_pendiente'] += (float) $c->capital_pendiente;
        }
        return $this->compilarEstadistico($grupos);
    }

    public function ubicacionGeografica(Request $request, string $formato = 'json')
    {
        return $this->responderEstadistico($request, $formato, 'Clasificación por Sucursal y Ubicación Geográfica', 'estadistico-ubicacion', $this->buildUbicacionGeografica($request));
    }

    // 4.6 Edad y Sexo del Cliente
    private function buildEdadSexo(Request $request): array
    {
        $grupos = [];
        foreach ($this->baseCarteraActiva($request) as $c) {
            $cli = $c->cliente;
            $gen = strtoupper(trim((string) ($cli?->genero ?? '')));
            $sexo = match (true) {
                str_starts_with($gen, 'M') || str_starts_with($gen, 'H') => 'Masculino',
                str_starts_with($gen, 'F') => 'Femenino',
                default => 'No especificado',
            };
            $edadLabel = 'Sin fecha nac.';
            if ($cli?->fecha_nacimiento) {
                $edad = Carbon::parse($cli->fecha_nacimiento)->age;
                $edadLabel = match (true) {
                    $edad < 25 => '18-24 años',
                    $edad < 35 => '25-34 años',
                    $edad < 45 => '35-44 años',
                    $edad < 60 => '45-59 años',
                    default => '60+ años',
                };
            }
            $label = "{$sexo} — {$edadLabel}";
            if (!isset($grupos[$label])) {
                $grupos[$label] = ['contratos' => 0, 'avaluo' => 0.0, 'capital_pendiente' => 0.0];
            }
            $grupos[$label]['contratos']++;
            $grupos[$label]['avaluo'] += (float) ($c->valor_tasacion ?: $c->prendas->sum('valor_tasacion'));
            $grupos[$label]['capital_pendiente'] += (float) $c->capital_pendiente;
        }
        ksort($grupos);
        return $this->compilarEstadistico($grupos);
    }

    public function edadSexo(Request $request, string $formato = 'json')
    {
        return $this->responderEstadistico($request, $formato, 'Clasificación Demográfica por Edad y Sexo', 'estadistico-edad-sexo', $this->buildEdadSexo($request));
    }

    // =========================================================================
    // 5. DOCUMENTOS OPERATIVOS POR CRÉDITO (ESTADO CUENTA, KARDEX, ACTAS)
    // =========================================================================

    private function buildEstadoCuentaData(int $creditoId): array
    {
        $credito = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto', 'planInteres'])->findOrFail($creditoId);
        $deuda = $this->pagoService->calcularDeudaAlDia($credito);
        $movimientos = CreditoMovimiento::where('credito_prendario_id', $credito->id)
            ->where('estado', 'activo')
            ->orderBy('fecha_movimiento', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $montoInicial = (float) ($credito->monto_desembolsado ?: $credito->monto_aprobado ?: 0);
        $rawKardex = [];
        $tieneDesembolso = $movimientos->contains(fn ($m) => $m->tipo_movimiento === 'desembolso');
        if (!$tieneDesembolso && $montoInicial > 0) {
            $rawKardex[] = [
                'fecha' => $credito->fecha_desembolso ? Carbon::parse($credito->fecha_desembolso)->format('d/m/Y') : '—',
                'documento' => $credito->numero_credito,
                'concepto' => 'Desembolso Inicial',
                'desembolso' => $montoInicial,
                'abono_capital' => 0.0,
                'interes' => 0.0,
                'mora' => 0.0,
                'otros' => 0.0,
                'total' => $montoInicial,
            ];
        }

        foreach ($movimientos as $m) {
            $esDesem = $m->tipo_movimiento === 'desembolso';
            $rawKardex[] = [
                'fecha' => $m->fecha_movimiento ? Carbon::parse($m->fecha_movimiento)->format('d/m/Y') : '—',
                'documento' => (string) ($m->numero_recibo ?: $m->numero_movimiento),
                'concepto' => ucfirst(str_replace('_', ' ', (string) $m->tipo_movimiento)),
                'desembolso' => $esDesem ? (float) $m->monto_total : 0.0,
                'abono_capital' => $esDesem ? 0.0 : (float) $m->capital,
                'interes' => (float) $m->interes,
                'mora' => (float) $m->mora,
                'otros' => (float) $m->otros_cargos,
                'total' => (float) $m->monto_total,
            ];
        }

        $kardex = $this->calculoService->calcularSaldoCorridoKardex(0.0, $rawKardex);
        $venc = $credito->fecha_vencimiento ? Carbon::parse($credito->fecha_vencimiento) : now();
        $limiteRescate = $this->calculoService->calcularFechaLimiteRescate($venc, (int) ($credito->dias_gracia ?? 0));

        return compact('credito', 'deuda', 'kardex', 'limiteRescate');
    }

    public function estadoCuentaPdf(Request $request, int $creditoId)
    {
        $d = $this->buildEstadoCuentaData($creditoId);
        $c = $d['credito'];
        $cli = $c->cliente;
        $prendas = $c->prendas->map(fn ($p) => $p->descripcion)->implode(' | ') ?: '—';

        $headers = ['Fecha', 'Documento', 'Concepto', 'Desembolso', 'Capital', 'Interés', 'Mora', 'Otros', 'Total', 'Saldo Cap.'];
        $rows = array_map(fn ($k) => [
            $k['fecha'], $k['documento'], $k['concepto'],
            'Q ' . number_format($k['desembolso'], 2), 'Q ' . number_format($k['abono_capital'], 2),
            'Q ' . number_format($k['interes'], 2), 'Q ' . number_format($k['mora'], 2),
            'Q ' . number_format($k['otros'], 2), 'Q ' . number_format($k['total'], 2),
            'Q ' . number_format($k['saldo_capital'], 2),
        ], $d['kardex']);

        return $this->renderPdfInstitucional(
            $request,
            "Estado de Cuenta Individual — Crédito {$c->numero_credito}",
            'Cliente: ' . trim(($cli?->nombres ?? '') . ' ' . ($cli?->apellidos ?? '')) . ' | DPI: ' . ($cli?->dpi ?? '—') . ' | Prenda: ' . mb_strimwidth($prendas, 0, 50, '...'),
            [
                'Avalúo' => 'Q ' . number_format((float) $c->valor_tasacion, 2),
                'Saldo Capital' => 'Q ' . number_format((float) ($d['deuda']['capital_pendiente'] ?? $c->capital_pendiente), 2),
                'Interés al Día' => 'Q ' . number_format((float) ($d['deuda']['interes_acumulado'] ?? 0), 2),
                'Total Liquidar' => 'Q ' . number_format((float) ($d['deuda']['total_para_liquidar'] ?? 0), 2),
                'Límite Rescate' => $d['limiteRescate']->format('d/m/Y'),
            ],
            $headers,
            $rows,
            "estado-cuenta-{$c->numero_credito}.pdf",
            [3, 4, 5, 6, 7, 8, 9],
            [],
            'portrait',
            ['Firma del Cliente', 'Cajero / Atención al Cliente']
        );
    }

    public function estadoCuentaExcel(Request $request, int $creditoId)
    {
        $d = $this->buildEstadoCuentaData($creditoId);
        $c = $d['credito'];
        $cli = $c->cliente;

        $headers = ['Fecha', 'Documento', 'Concepto', 'Desembolso', 'Abono Capital', 'Interés', 'Mora', 'Otros Cargos', 'Total Movimiento', 'Saldo Capital'];
        $rows = array_map(fn ($k) => [
            $k['fecha'], $k['documento'], $k['concepto'],
            (float) $k['desembolso'], (float) $k['abono_capital'], (float) $k['interes'],
            (float) $k['mora'], (float) $k['otros'], (float) $k['total'], (float) $k['saldo_capital'],
        ], $d['kardex']);

        return $this->descargarExcelInstitucional(
            $request,
            'Estado Cuenta Kardex',
            "Estado de Cuenta y Kardex — Crédito {$c->numero_credito}",
            'Cliente: ' . trim(($cli?->nombres ?? '') . ' ' . ($cli?->apellidos ?? '')) . ' | DPI: ' . ($cli?->dpi ?? '—'),
            ['Saldo Capital' => (float) ($d['deuda']['capital_pendiente'] ?? $c->capital_pendiente), 'Total Liquidar' => (float) ($d['deuda']['total_para_liquidar'] ?? 0)],
            $headers,
            $rows,
            [],
            "Estado_Cuenta_Kardex_{$c->numero_credito}.xlsx",
            [3, 4, 5, 6, 7, 8, 9],
            [],
            [1]
        );
    }

    public function actaLiberacionPdf(Request $request, int $creditoId)
    {
        $c = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])->findOrFail($creditoId);
        $cli = $c->cliente;
        $ctx = $this->obtenerContextoInstitucional($c->sucursal_id);

        $prendasRows = '';
        foreach ($c->prendas as $idx => $p) {
            $prendasRows .= '<tr><td>' . ($idx + 1) . '</td><td>' . e($p->codigo_prenda) . '</td><td>' . e($p->categoriaProducto?->nombre ?? '—') . '</td><td>' . e($p->descripcion) . '</td><td>' . e($p->serie ?: '—') . '</td><td style="text-align:right;">Q ' . number_format((float) $p->valor_tasacion, 2) . '</td></tr>';
        }

        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            . '@page{margin:18mm 16mm;}body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#0f172a;line-height:1.45;}'
            . 'h1{font-size:15px;text-align:center;color:#1e3a8a;margin:0 0 4px;} .sub{text-align:center;font-size:9px;color:#475569;margin-bottom:16px;}'
            . 'table{width:100%;border-collapse:collapse;margin:12px 0;} th{background:#1e40af;color:#fff;padding:6px;text-align:left;font-size:9px;} td{border:1px solid #cbd5e1;padding:6px;font-size:9px;}'
            . '.firmas{margin-top:46px;page-break-inside:avoid;} .firmas td{border:none;text-align:center;padding:28px 18px 0;} .linea{border-top:1px solid #1e293b;padding-top:4px;font-size:9px;}'
            . '</style></head><body>'
            . '<h1>' . e($ctx['empresa']) . '</h1>'
            . '<div class="sub">ACTA DE LIBERACIÓN Y ENTREGA DE GARANTÍA PRENDARIA | Sucursal: ' . e($ctx['sucursal']) . '</div>'
            . '<p>En fecha <strong>' . now()->format('d/m/Y H:i') . '</strong>, se hace constar que el crédito prendario número <strong>' . e($c->numero_credito) . '</strong>, a nombre de <strong>' . e(trim(($cli?->nombres ?? '') . ' ' . ($cli?->apellidos ?? ''))) . '</strong> (DPI: <strong>' . e($cli?->dpi ?? '—') . '</strong>), ha sido cancelado/liquidado y se procede a la liberación física de la(s) siguiente(s) prenda(s) en las mismas condiciones en que fue(ron) recibida(s) en custodia:</p>'
            . '<table><thead><tr><th>#</th><th>Código</th><th>Categoría</th><th>Descripción</th><th>Serie</th><th style="text-align:right;">Avalúo</th></tr></thead><tbody>' . $prendasRows . '</tbody></table>'
            . '<p><strong>Declaración de Conformidad:</strong> El cliente manifiesta haber recibido a su entera satisfacción la(s) prenda(s) descrita(s), otorgando el más amplio finiquito a ' . e($ctx['empresa']) . ' respecto a la guarda y custodia de la garantía.</p>'
            . '<table class="firmas"><tr><td><div class="linea">Recibí Conforme (Cliente)<br>DPI: ' . e($cli?->dpi ?? '—') . '</div></td><td><div class="linea">Entregó (Custodio / Cajero)<br>' . e($ctx['usuario']) . '</div></td></tr></table>'
            . '</body></html>';

        return Pdf::loadHTML($html)->setPaper('A4', 'portrait')->download("acta-liberacion-{$c->numero_credito}.pdf");
    }

    public function actaAdjudicacionPdf(Request $request, int $creditoId)
    {
        $c = CreditoPrendario::with(['cliente', 'sucursal', 'prendas.categoriaProducto'])->findOrFail($creditoId);
        $cli = $c->cliente;
        $ctx = $this->obtenerContextoInstitucional($c->sucursal_id);
        $deuda = $this->pagoService->calcularDeudaAlDia($c);

        $precioVenta = (float) ($c->prendas->sum('precio_venta') ?: $c->prendas->sum('valor_venta') ?: 0);
        $liq = $this->calculoService->calcularLiquidacionRemate(
            precioVenta: $precioVenta,
            saldoCapital: (float) ($deuda['capital_pendiente'] ?? $c->capital_pendiente),
            interesDevengado: (float) ($deuda['interes_acumulado'] ?? 0),
            mora: (float) ($deuda['mora_acumulada'] ?? 0),
            almacenaje: (float) ($deuda['otros_cargos'] ?? 0),
            seguro: 0.0,
            gastosRemate: 0.0,
            demasiaParaCliente: $request->boolean('demasia_cliente', false)
        );

        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            . '@page{margin:18mm 16mm;}body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#0f172a;line-height:1.45;}'
            . 'h1{font-size:15px;text-align:center;color:#991b1b;margin:0 0 4px;} .sub{text-align:center;font-size:9px;color:#475569;margin-bottom:16px;}'
            . 'table{width:100%;border-collapse:collapse;margin:12px 0;} th{background:#1e293b;color:#fff;padding:6px;text-align:left;font-size:9px;} td{border:1px solid #cbd5e1;padding:6px;font-size:9px;}'
            . '.firmas{margin-top:44px;page-break-inside:avoid;} .firmas td{border:none;text-align:center;padding:28px 18px 0;} .linea{border-top:1px solid #1e293b;padding-top:4px;font-size:9px;}'
            . '</style></head><body>'
            . '<h1>' . e($ctx['empresa']) . '</h1>'
            . '<div class="sub">ACTA DE ADJUDICACIÓN Y LIQUIDACIÓN DE REMATE | Sucursal: ' . e($ctx['sucursal']) . '</div>'
            . '<p>Crédito No. <strong>' . e($c->numero_credito) . '</strong> | Cliente: <strong>' . e(trim(($cli?->nombres ?? '') . ' ' . ($cli?->apellidos ?? ''))) . '</strong> (DPI: ' . e($cli?->dpi ?? '—') . ') | Fecha: ' . now()->format('d/m/Y H:i') . '</p>'
            . '<table><thead><tr><th>Concepto de Liquidación</th><th style="text-align:right;">Monto (GTQ)</th></tr></thead><tbody>'
            . '<tr><td>Saldo Capital Pendiente</td><td style="text-align:right;">Q ' . number_format((float) ($deuda['capital_pendiente'] ?? $c->capital_pendiente), 2) . '</td></tr>'
            . '<tr><td>Interés Devengado</td><td style="text-align:right;">Q ' . number_format((float) ($deuda['interes_acumulado'] ?? 0), 2) . '</td></tr>'
            . '<tr><td>Mora Acumulada</td><td style="text-align:right;">Q ' . number_format((float) ($deuda['mora_acumulada'] ?? 0), 2) . '</td></tr>'
            . '<tr><td><strong>Total Adeudado</strong></td><td style="text-align:right;"><strong>Q ' . number_format($liq['saldo_total_adeudado'], 2) . '</strong></td></tr>'
            . '<tr><td>Precio de Venta / Realización</td><td style="text-align:right;">Q ' . number_format($liq['precio_venta'], 2) . '</td></tr>'
            . '<tr><td><strong>Resultado (' . e($liq['clasificacion']) . ')</strong></td><td style="text-align:right;"><strong>Q ' . number_format($liq['resultado_remate'], 2) . '</strong></td></tr>'
            . '<tr><td>Demasía a Favor del Cliente</td><td style="text-align:right;">Q ' . number_format($liq['demasia_cliente'], 2) . '</td></tr>'
            . '</tbody></table>'
            . '<table class="firmas"><tr><td><div class="linea">Elaboró<br>' . e($ctx['usuario']) . '</div></td><td><div class="linea">Auditoría / Gerencia</div></td></tr></table>'
            . '</body></html>';

        return Pdf::loadHTML($html)->setPaper('A4', 'portrait')->download("acta-adjudicacion-{$c->numero_credito}.pdf");
    }
}

