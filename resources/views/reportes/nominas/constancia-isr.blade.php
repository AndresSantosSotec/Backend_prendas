<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Constancia de Retención ISR {{ $anio }} - {{ $emp->codigo_empleado }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th { background: #0f172a; color: #fff; padding: 5px 6px; font-size: 8px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 5px 7px; font-size: 8px; }
        .right { text-align: right; }
        .tot { background: #eff6ff; font-weight: bold; }
        .firma { margin-top: 32px; page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }} — CONSTANCIA ANUAL DE RETENCIONES ISR ({{ $anio }})</div>
    <div style="font-size:7.5px;color:#475569;">Rentas del Trabajo en Relación de Dependencia — Guatemala · Emitida: {{ $ctx['generado_en'] }}</div>

    <table>
        <tr><td><strong>Colaborador:</strong> {{ $emp->nombre_completo }}</td><td><strong>Código:</strong> {{ $emp->codigo_empleado }}</td></tr>
        <tr><td><strong>NIT:</strong> {{ $emp->nit ?? '—' }}</td><td><strong>DPI:</strong> {{ $emp->dpi ?? '—' }}</td></tr>
        <tr><td><strong>Departamento:</strong> {{ $emp->departamento?->nombre ?? 'General' }}</td><td><strong>Período Fiscal:</strong> 01/01/{{ $anio }} al 31/12/{{ $anio }}</td></tr>
    </table>

    <table>
        <tr><th>Concepto</th><th class="right">Monto (Q)</th></tr>
        <tr><td>Total Rentas Brutas Percibidas</td><td class="right">Q {{ number_format((float)$rentaBruta, 2) }}</td></tr>
        <tr><td>(-) Deducción Personal Fija</td><td class="right">Q {{ number_format((float)($paramIsr['deduccion_personal'] ?? 48000), 2) }}</td></tr>
        <tr><td>(-) Cuotas Laborales IGSS Pagadas</td><td class="right">Q {{ number_format((float)$igssAnual, 2) }}</td></tr>
        <tr><td>ISR Anual Determinado</td><td class="right">Q {{ number_format((float)$ajuste['isr_determinado'], 2) }}</td></tr>
        <tr><td>(-) Crédito Planilla IVA Aplicado (Tope Q {{ number_format((float)($paramIsr['tope_planilla_iva'] ?? 12000), 2) }})</td><td class="right">Q {{ number_format((float)$ajuste['credito_iva_aplicado'], 2) }}</td></tr>
        <tr><td>ISR Neto Anual</td><td class="right">Q {{ number_format((float)$ajuste['isr_neto_anual'], 2) }}</td></tr>
        <tr><td>ISR Retenido Acumulado en el Año</td><td class="right">Q {{ number_format((float)$isrRetenido, 2) }}</td></tr>
        <tr class="tot">
            <td>{{ $ajuste['diferencia'] >= 0 ? 'SALDO POR RETENER' : 'SALDO A DEVOLVER AL COLABORADOR' }}</td>
            <td class="right">Q {{ number_format((float)abs($ajuste['diferencia']), 2) }}</td>
        </tr>
    </table>

    <table class="firma" style="border:none;">
        <tr>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Firma del Agente de Retención</strong><br>Contabilidad</td>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Recibí Constancia</strong><br>{{ $emp->nombre_completo }}</td>
        </tr>
    </table>
</body>
</html>
