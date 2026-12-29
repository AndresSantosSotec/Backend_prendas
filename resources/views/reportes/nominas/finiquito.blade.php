<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Finiquito Laboral {{ $emp?->codigo_empleado }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th { background: #0f172a; color: #fff; padding: 5px 6px; font-size: 8px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 5px 7px; font-size: 8.5px; }
        .right { text-align: right; }
        .neto { background: #eff6ff; font-weight: bold; font-size: 10.5px; }
        .firma { margin-top: 32px; page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }} — FINIQUITO Y LIQUIDACIÓN LABORAL</div>
    <div style="font-size:7.5px;color:#475569;">Ref.: FIN-{{ $prestacion->id }} · Fecha de pago: {{ $prestacion->fecha_pago?->format('d/m/Y') }}</div>

    <table>
        <tr><td><strong>Colaborador:</strong> {{ $emp?->nombre_completo }}</td><td><strong>Código:</strong> {{ $emp?->codigo_empleado }}</td></tr>
        <tr><td><strong>DPI:</strong> {{ $emp?->dpi ?? '—' }}</td><td><strong>NIT:</strong> {{ $emp?->nit ?? '—' }}</td></tr>
        <tr><td><strong>Puesto:</strong> {{ $emp?->puesto }}</td><td><strong>Departamento:</strong> {{ $emp?->departamento?->nombre ?? 'General' }}</td></tr>
        <tr><td><strong>Días Antigüedad:</strong> {{ $prestacion->dias_calculados }}</td><td><strong>Salario Promedio:</strong> Q {{ number_format((float)$prestacion->salario_promedio, 2) }}</td></tr>
    </table>

    <table>
        <tr><th>Concepto</th><th class="right">Ingresos (Q)</th><th class="right">Deducciones (Q)</th></tr>
        <tr><td>Indemnización (Art. 82)</td><td class="right">Q {{ number_format((float)$prestacion->indemnizacion, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Salario Pendiente</td><td class="right">Q {{ number_format((float)$prestacion->salario_pendiente, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Bonificación Incentivo Proporcional</td><td class="right">Q {{ number_format((float)$prestacion->incentivo_proporcional, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Aguinaldo Proporcional (Dto. 76-78)</td><td class="right">Q {{ number_format((float)$prestacion->aguinaldo, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Bono 14 Proporcional (Dto. 42-92)</td><td class="right">Q {{ number_format((float)$prestacion->bono14, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Vacaciones Pendientes / Proporcionales</td><td class="right">Q {{ number_format((float)$prestacion->vacaciones, 2) }}</td><td class="right">—</td></tr>
        <tr><td>Preaviso (Art. 83)</td><td class="right">Q {{ number_format((float)$prestacion->preaviso, 2) }}</td><td class="right">—</td></tr>
        <tr><td>IGSS Laboral (Selectivo)</td><td class="right">—</td><td class="right">Q {{ number_format((float)$prestacion->igss_finiquito, 2) }}</td></tr>
        <tr><td>Liquidación de Préstamos Internos</td><td class="right">—</td><td class="right">Q {{ number_format((float)$prestacion->descuento_prestamos, 2) }}</td></tr>
        <tr class="neto"><td colspan="2">NETO A PAGAR</td><td class="right">Q {{ number_format((float)$prestacion->monto_total, 2) }}</td></tr>
    </table>

    <p style="font-size:8px;color:#334155;margin-top:10px;line-height:1.4;">
        Por medio del presente documento declaro haber recibido a mi entera satisfacción la suma arriba indicada en concepto de liquidación total de prestaciones laborales, otorgando amplio y eficaz finiquito conforme al Código de Trabajo de la República de Guatemala.
    </p>

    <table class="firma" style="border:none;">
        <tr>
            <td style="border:none;width:50%;text-align:center;padding-top:28px;">_____________________________<br><strong>Firma del Excolaborador</strong><br>{{ $emp?->nombre_completo }}</td>
            <td style="border:none;width:50%;text-align:center;padding-top:28px;">_____________________________<br><strong>Por la Empresa</strong><br>Representante Legal / RRHH</td>
        </tr>
    </table>
</body>
</html>
