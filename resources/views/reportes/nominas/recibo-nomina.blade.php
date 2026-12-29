<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Recibo de Nómina {{ $detalle->empleado?->codigo_empleado }}</title>
    <style>
        @page { margin: 14mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        .hdr { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; margin-bottom: 12px; }
        .hdr td { border: none; padding: 3px 0; vertical-align: middle; }
        table.box { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.box th { background: #0f172a; color: #fff; padding: 5px; font-size: 8px; text-align: left; }
        table.box td { border: 1px solid #cbd5e1; padding: 4px 6px; font-size: 8.5px; }
        .right { text-align: right; }
        .neto { background: #dcfce7; font-size: 11px; font-weight: bold; }
        table.firmas { width: 100%; border-collapse: collapse; margin-top: 34px; }
        table.firmas td { width: 50%; border: none; text-align: center; padding: 24px 18px 0; }
        .linea { border-top: 1px solid #334155; padding-top: 4px; font-size: 8px; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <table class="hdr">
        <tr>
            <td>
                <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }}</div>
                <div style="font-size:10px;font-weight:bold;color:#1d4ed8;">{{ $doc->titulo_personalizado ?? 'RECIBO DE PAGO DE NÓMINA' }}</div>
                <div style="font-size:8px;color:#475569;">Período: {{ $periodo->tipo }} {{ str_pad((string)$periodo->mes,2,'0',STR_PAD_LEFT) }}/{{ $periodo->anio }} ({{ $periodo->fecha_inicio->format('d/m/Y') }} - {{ $periodo->fecha_fin->format('d/m/Y') }})</div>
            </td>
            <td style="text-align:right;font-size:8px;">
                <div><strong>Código:</strong> {{ $detalle->empleado?->codigo_empleado }}</div>
                <div><strong>DPI:</strong> {{ $detalle->empleado?->dpi ?? '—' }}</div>
                <div><strong>IGSS:</strong> {{ $detalle->empleado?->numero_igss ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <table class="box">
        <tr>
            <td><strong>Colaborador:</strong> {{ $detalle->empleado?->nombre_completo }}</td>
            <td><strong>Puesto:</strong> {{ $detalle->empleado?->puesto }}</td>
            <td><strong>Días Lab.:</strong> {{ $detalle->dias_laborados }}</td>
        </tr>
    </table>

    <table class="box">
        <thead>
            <tr><th style="width:35%;">Ingresos / Devengado</th><th class="right" style="width:15%;">Monto</th><th style="width:35%;">Deducciones</th><th class="right" style="width:15%;">Monto</th></tr>
        </thead>
        <tbody>
            <tr>
                <td>Sueldo Ordinario</td><td class="right">Q {{ number_format((float)$detalle->salario_ordinario, 2) }}</td>
                <td>IGSS Laboral</td><td class="right">Q {{ number_format((float)$detalle->igss_laboral, 2) }}</td>
            </tr>
            <tr>
                <td>Horas Extra</td><td class="right">Q {{ number_format((float)$detalle->horas_extra_monto, 2) }}</td>
                <td>ISR Retenido</td><td class="right">Q {{ number_format((float)$detalle->isr_mensual, 2) }}</td>
            </tr>
            <tr>
                <td>Bonificación Incentivo (Dto. 37-2001)</td><td class="right">Q {{ number_format((float)$detalle->bonificacion_incentivo, 2) }}</td>
                <td>Anticipo 1ra Quincena</td><td class="right">Q {{ number_format((float)$detalle->anticipo_descontado, 2) }}</td>
            </tr>
            <tr>
                <td>Otros Ingresos / Variables</td><td class="right">Q {{ number_format((float)$detalle->otros_ingresos, 2) }}</td>
                <td>Préstamos / Otros Descuentos</td><td class="right">Q {{ number_format((float)$detalle->prestamo_descontado + (float)$detalle->otros_descuentos, 2) }}</td>
            </tr>
            <tr>
                <td><strong>TOTAL DEVENGADO</strong></td><td class="right"><strong>Q {{ number_format((float)$detalle->total_devengado, 2) }}</strong></td>
                <td><strong>TOTAL DEDUCCIONES</strong></td><td class="right"><strong>Q {{ number_format((float)$detalle->total_deducciones, 2) }}</strong></td>
            </tr>
            <tr class="neto">
                <td colspan="3" class="right">LÍQUIDO A RECIBIR</td>
                <td class="right">Q {{ number_format((float)$detalle->salario_neto, 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="firmas">
        <tr>
            <td><div class="linea"><strong>{{ $detalle->empleado?->nombre_completo }}</strong><br>Recibí Conforme / Firma</div></td>
            <td><div class="linea"><strong>{{ $doc->firmante_2_nombre ?? 'ADMINISTRACIÓN / RRHH' }}</strong><br>Autorizó</div></td>
        </tr>
    </table>
</body>
</html>
