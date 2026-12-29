<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }}</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; margin-bottom: 8px; }
        th { background: #0f172a; color: #fff; padding: 4px 5px; font-size: 7.5px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 4px 5px; font-size: 7.5px; }
        .right { text-align: right; }
        .grp-hdr { background: #e2e8f0; font-weight: bold; }
        .tot { background: #eff6ff; font-weight: bold; }
        .firmas { margin-top: 28px; page-break-inside: avoid; width: 100%; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:12px;font-weight:bold;">{{ $ctx['empresa'] }} — {{ $titulo }}</div>
    <div style="font-size:7.5px;color:#475569;">Emitida el {{ $ctx['generado_en'] }}</div>

    <table>
        <thead>
            <tr>
                <th>Código</th><th>Colaborador</th><th>DPI</th><th>Referencia</th><th>No. Cuenta</th><th class="right">Días</th><th class="right">Monto a Pagar</th>
            </tr>
        </thead>
        <tbody>
            @foreach($grupos as $depto => $items)
                <tr class="grp-hdr"><td colspan="7">{{ $depto }}</td></tr>
                @foreach($items as $f)
                    <tr>
                        <td>{{ $f['codigo'] }}</td>
                        <td>{{ $f['nombre'] }}</td>
                        <td>{{ $f['dpi'] ?: '—' }}</td>
                        <td>{{ $f['correlativo'] }}</td>
                        <td>{{ $f['cuenta'] ?: '—' }}</td>
                        <td class="right">{{ number_format((float)$f['dias'], 0) }}</td>
                        <td class="right">Q {{ number_format((float)$f['monto'], 2) }}</td>
                    </tr>
                @endforeach
            @endforeach
            <tr class="tot">
                <td colspan="6" class="right">TOTAL GENERAL {{ $tipo }} {{ $anio }}</td>
                <td class="right">Q {{ number_format((float)$totalMonto, 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="firmas" style="border:none;">
        <tr>
            @foreach($firmantes as $fm)
                <td style="border:none;text-align:center;padding-top:26px;width:{{ 100 / max(1, count($firmantes)) }}%;">
                    _____________________________<br>
                    <strong>{{ $fm['nombre'] }}</strong><br>
                    <span style="color:#475569;">{{ $fm['titulo'] }}</span>
                </td>
            @endforeach
        </tr>
    </table>
</body>
</html>
