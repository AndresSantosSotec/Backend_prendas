<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Libro Interno de Recibos {{ $mes }}/{{ $anio }}</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th { background: #0f172a; color: #fff; padding: 4px 5px; font-size: 7.5px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 4px 5px; font-size: 7.5px; }
        .right { text-align: right; }
        .tot { background: #eff6ff; font-weight: bold; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:12px;font-weight:bold;">{{ $ctx['empresa'] }} — LIBRO INTERNO DE RECIBOS ({{ str_pad((string)$mes, 2, '0', STR_PAD_LEFT) }}/{{ $anio }})</div>
    <div style="font-size:7.5px;color:#475569;">Emitido el {{ $ctx['generado_en'] }}</div>

    <table>
        <thead>
            <tr>
                <th>Correlativo</th><th>Fecha</th><th>Tipo</th><th>Código</th><th>Colaborador</th><th class="right">Devengado</th><th class="right">Deducciones</th><th class="right">Neto</th><th>Firmado</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $r)
                <tr>
                    <td>{{ $r['correlativo'] }}</td>
                    <td>{{ $r['fecha'] }}</td>
                    <td>{{ $r['tipo'] }}</td>
                    <td>{{ $r['codigo'] }}</td>
                    <td>{{ $r['colaborador'] }}</td>
                    <td class="right">Q {{ number_format((float)$r['devengado'], 2) }}</td>
                    <td class="right">Q {{ number_format((float)$r['deducciones'], 2) }}</td>
                    <td class="right">Q {{ number_format((float)$r['neto'], 2) }}</td>
                    <td>{{ $r['firmado'] }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align:center;">Sin recibos aplicados en el período.</td></tr>
            @endforelse
            <tr class="tot">
                <td colspan="5" class="right">TOTALES</td>
                <td class="right">Q {{ number_format((float)$totalDevengado, 2) }}</td>
                <td class="right">Q {{ number_format((float)$totalDeducciones, 2) }}</td>
                <td class="right">Q {{ number_format((float)$totalNeto, 2) }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>
</body>
</html>
