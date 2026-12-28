<?php

namespace App\Http\Controllers;

use App\Exports\BaseReporteExcelExport;
use App\Models\ConfiguracionSistema;
use App\Models\Sucursal;
use App\Models\TbDoc;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;

abstract class BaseReporteController extends Controller
{
    protected const MAX_PDF_ROWS = 1000;

    /**
     * Resuelve el filtro de sucursal respetando el rol del usuario.
     * Usuarios sin rol global (superadmin/administrador/gerente/auditor) quedan
     * restringidos a su propia sucursal aunque manipulen `sucursal_id` en el request.
     */
    protected function resolverSucursalPermitida(Request $request): ?int
    {
        $user = Auth::user();
        $rolesGlobales = ['superadmin', 'administrador', 'admin', 'gerente', 'auditor', 'contador'];
        $rol = strtolower((string) ($user?->rol ?? ''));

        $solicitada = $request->input('sucursal_id');
        if ($user && !in_array($rol, $rolesGlobales, true) && !empty($user->sucursal_id)) {
            return (int) $user->sucursal_id;
        }

        if ($solicitada && $solicitada !== 'todas') {
            return (int) $solicitada;
        }

        return null;
    }

    /**
     * Obtiene razón social, NIT, dirección y logo institucional desde BD sin hardcodear.
     */
    protected function obtenerContextoInstitucional(?int $sucursalId = null): array
    {
        $empresa = (string) (ConfiguracionSistema::obtener('empresa_nombre', null)
            ?? ConfiguracionSistema::obtener('nombre_empresa', null)
            ?? env('EMPRESA_NOMBRE', 'DigiPrenda'));

        $nit = (string) (ConfiguracionSistema::obtener('empresa_nit', null)
            ?? ConfiguracionSistema::obtener('nit_empresa', null)
            ?? env('EMPRESA_NIT', ''));

        $direccion = (string) (ConfiguracionSistema::obtener('empresa_direccion', null) ?? '');
        $sucursalNombre = 'Todas las sucursales';

        if ($sucursalId) {
            $suc = Sucursal::find($sucursalId);
            if ($suc) {
                $sucursalNombre = $suc->nombre;
                if ($direccion === '' && !empty($suc->direccion)) {
                    $direccion = (string) $suc->direccion;
                }
            }
        }

        $logoDataUri = null;
        try {
            $doc = TbDoc::where('activo', true)
                ->when($sucursalId, fn ($q) => $q->where(fn ($sub) => $sub->where('sucursal_id', $sucursalId)->orWhereNull('sucursal_id')))
                ->orderByRaw('sucursal_id IS NULL ASC')
                ->first();
            $logoPath = $doc?->logo_url ?: ConfiguracionSistema::obtener('empresa_logo', null);
            if ($logoPath && is_string($logoPath)) {
                $candidates = [
                    public_path(ltrim($logoPath, '/')),
                    storage_path('app/public/' . ltrim($logoPath, '/')),
                ];
                foreach ($candidates as $file) {
                    if (is_file($file) && is_readable($file)) {
                        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                        $mime = match ($ext) {
                            'png' => 'image/png',
                            'jpg', 'jpeg' => 'image/jpeg',
                            'webp' => 'image/webp',
                            default => 'image/png',
                        };
                        $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file));
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Silencioso: nunca corromper un PDF/Excel si falla el logo
        }

        return [
            'empresa' => $empresa,
            'nit' => $nit,
            'direccion' => $direccion,
            'sucursal' => $sucursalNombre,
            'logo' => $logoDataUri,
            'usuario' => Auth::user()?->name ?? 'Sistema',
            'generado_en' => now()->format('d/m/Y H:i'),
        ];
    }

    /**
     * Genera descarga Excel (.xlsx) nativa con tipado estricto (números, %, texto puro).
     */
    protected function descargarExcelInstitucional(
        Request $request,
        string $sheetTitle,
        string $titulo,
        string $subtitulo,
        array $kpis,
        array $headers,
        array $rows,
        array $summaryRows,
        string $fileName,
        array $moneyCols = [],
        array $percentCols = [],
        array $textCols = []
    ) {
        $sucursalId = $this->resolverSucursalPermitida($request);
        $ctx = $this->obtenerContextoInstitucional($sucursalId);

        return Excel::download(
            new BaseReporteExcelExport(
                $sheetTitle,
                $titulo,
                $subtitulo . ' | Sucursal: ' . $ctx['sucursal'],
                $kpis,
                $headers,
                $rows,
                $summaryRows,
                $moneyCols,
                $percentCols,
                $textCols,
                $ctx['empresa'],
                $ctx['nit'],
                $ctx['usuario']
            ),
            $fileName,
            \Maatwebsite\Excel\Excel::XLSX
        );
    }

    /**
     * Genera PDF institucional con DomPDF, paginación, firmas anti-huérfanas y límite seguro de filas.
     */
    protected function renderPdfInstitucional(
        Request $request,
        string $titulo,
        string $subtitulo,
        array $kpis,
        array $headers,
        array $rows,
        string $fileName,
        array $rightAlignCols = [],
        array $totalesRow = [],
        string $orientacion = 'landscape',
        array $firmas = []
    ) {
        if (count($rows) > self::MAX_PDF_ROWS && !$request->boolean('forzar_pdf')) {
            return response()->json([
                'success' => false,
                'code' => 'PDF_ROW_LIMIT_EXCEEDED',
                'message' => 'El reporte supera las ' . self::MAX_PDF_ROWS . ' filas (' . count($rows) . ' registros). Para mejor rendimiento y evitar truncamiento, descárgalo en formato Excel (.xlsx).',
                'total_rows' => count($rows),
                'max_pdf_rows' => self::MAX_PDF_ROWS,
            ], 422);
        }

        $sucursalId = $this->resolverSucursalPermitida($request);
        $ctx = $this->obtenerContextoInstitucional($sucursalId);

        $logoHtml = $ctx['logo']
            ? '<td style="width:68px;vertical-align:middle;"><img src="' . $ctx['logo'] . '" style="max-height:42px;max-width:64px;" /></td>'
            : '';

        $nitLine = $ctx['nit'] !== '' ? ' &nbsp;|&nbsp; NIT: ' . e($ctx['nit']) : '';

        $kpisHtml = '';
        foreach ($kpis as $label => $val) {
            $kpisHtml .= '<td><strong>' . e($label) . ':</strong> ' . e((string) $val) . '</td>';
        }

        $ths = '';
        foreach ($headers as $i => $h) {
            $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
            $ths .= '<th style="' . $align . '">' . e($h) . '</th>';
        }

        $tbody = '';
        foreach ($rows as $row) {
            $tbody .= '<tr>';
            foreach ($row as $i => $cell) {
                $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
                $tbody .= '<td style="' . $align . '">' . e((string) $cell) . '</td>';
            }
            $tbody .= '</tr>';
        }
        if ($tbody === '') {
            $tbody = '<tr><td colspan="' . max(1, count($headers)) . '" style="text-align:center;padding:18px;color:#64748b;">Sin registros para los filtros seleccionados.</td></tr>';
        }

        $tfoot = '';
        if (!empty($totalesRow)) {
            $tfoot .= '<tfoot><tr>';
            foreach ($totalesRow as $i => $cell) {
                $align = in_array($i, $rightAlignCols, true) ? 'text-align:right;' : 'text-align:left;';
                $tfoot .= '<td style="' . $align . '">' . e((string) $cell) . '</td>';
            }
            $tfoot .= '</tr></tfoot>';
        }

        $firmasHtml = '';
        if (!empty($firmas)) {
            $cols = '';
            $width = round(100 / count($firmas), 2);
            foreach ($firmas as $firmaLabel) {
                $cols .= '<td style="width:' . $width . '%;text-align:center;padding:28px 14px 4px 14px;">'
                    . '<div style="border-top:1px solid #334155;padding-top:4px;font-size:8px;color:#334155;">' . e($firmaLabel) . '</div>'
                    . '</td>';
            }
            $firmasHtml = '<div class="firmas-wrap"><table style="width:100%;border-collapse:collapse;"><tr>' . $cols . '</tr></table></div>';
        }

        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            . '@page{margin:15mm 11mm 17mm 11mm;}'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:8px;color:#0f172a;margin:0;}'
            . '.top-bar{height:4px;background:#1e3a8a;margin-bottom:8px;}'
            . '.header{width:100%;border-collapse:collapse;margin-bottom:10px;border-bottom:1.5px solid #cbd5e1;padding-bottom:8px;}'
            . '.company{font-size:13px;font-weight:bold;color:#0f172a;letter-spacing:0.3px;}'
            . '.report-title{font-size:10.5px;font-weight:bold;color:#1d4ed8;margin-top:2px;}'
            . '.sub{font-size:7.5px;color:#475569;margin-top:2px;}'
            . '.meta-box{background:#f8fafc;border:1px solid #e2e8f0;padding:5px 8px;font-size:7.5px;color:#334155;text-align:right;line-height:1.45;}'
            . '.kpis{width:100%;border-collapse:separate;border-spacing:4px 0;margin:0 -4px 10px -4px;}'
            . '.kpis td{border:1px solid #cbd5e1;border-top:2.5px solid #1d4ed8;padding:5px 8px;background:#f8fafc;font-size:8px;}'
            . '.kpi-lbl{display:block;font-size:7px;color:#64748b;text-transform:uppercase;margin-bottom:2px;}'
            . '.kpi-val{font-size:9.5px;font-weight:bold;color:#0f172a;}'
            . 'table.data{width:100%;border-collapse:collapse;}'
            . 'table.data thead{display:table-header-group;}'
            . 'table.data tr{page-break-inside:avoid;}'
            . 'table.data th{background:#0f172a;color:#ffffff;padding:5.5px 4px;font-size:7.3px;text-transform:uppercase;letter-spacing:0.2px;border-bottom:2px solid #1d4ed8;}'
            . 'table.data td{border-bottom:1px solid #e2e8f0;padding:4px;font-size:7.5px;}'
            . 'table.data tbody tr:nth-child(even){background:#f8fafc;}'
            . 'table.data tfoot td{background:#e2e8f0;font-weight:bold;border-top:2px solid #0f172a;padding:5.5px 4px;font-size:8px;}'
            . '.firmas-wrap{page-break-inside:avoid;margin-top:22px;}'
            . '.footer{position:fixed;bottom:-11mm;left:0;right:0;font-size:7px;color:#64748b;border-top:1px solid #cbd5e1;padding-top:4px;}'
            . '.pagenum:before{content:counter(page);}'
            . '</style></head><body>'
            . '<div class="footer">Documento oficial generado desde servidor Laravel &nbsp;|&nbsp; ' . e($ctx['empresa']) . ' &nbsp;|&nbsp; Usuario: ' . e($ctx['usuario']) . ' &nbsp;|&nbsp; ' . e($ctx['generado_en']) . ' &nbsp;|&nbsp; Página <span class="pagenum"></span></div>'
            . '<div class="top-bar"></div>'
            . '<table class="header"><tr>' . $logoHtml
            . '<td style="vertical-align:middle;padding-right:10px;">'
            . '<div class="company">' . e(mb_strtoupper($ctx['empresa'])) . '</div>'
            . '<div class="report-title">' . e($titulo) . '</div>'
            . '<div class="sub">' . e($subtitulo) . ($ctx['direccion'] !== '' ? ' &nbsp;|&nbsp; ' . e($ctx['direccion']) : '') . '</div>'
            . '</td>'
            . '<td style="width:190px;vertical-align:middle;"><div class="meta-box">'
            . '<strong>Sucursal:</strong> ' . e($ctx['sucursal']) . '<br>'
            . ($ctx['nit'] !== '' ? '<strong>NIT:</strong> ' . e($ctx['nit']) . '<br>' : '')
            . '<strong>Emisión:</strong> ' . e($ctx['generado_en']) . '<br>'
            . '<strong>Usuario:</strong> ' . e($ctx['usuario'])
            . '</div></td></tr></table>'
            . ($kpisHtml !== '' ? '<table class="kpis"><tr>' . $kpisHtml . '</tr></table>' : '')
            . '<table class="data"><thead><tr>' . $ths . '</tr></thead><tbody>' . $tbody . '</tbody>' . $tfoot . '</table>'
            . $firmasHtml
            . '</body></html>';

        $pdf = Pdf::loadHTML($html)->setPaper('A4', $orientacion);
        if ($request->boolean('inline')) {
            return $pdf->stream($fileName);
        }

        return $pdf->download($fileName);
    }
}
