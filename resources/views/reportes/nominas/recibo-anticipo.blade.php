<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Recibo de Anticipo {{ $pago->correlativo }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #0f766e; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th { background: #0f172a; color: #fff; padding: 5px 7px; font-size: 8px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 6px 8px; font-size: 8.5px; }
        .right { text-align: right; }
        .total-box { background: #f0fdfa; font-weight: bold; font-size: 11px; }
        .firma { margin-top: 34px; page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }} — RECIBO DE ANTICIPO QUINCENAL</div>
    <div style="font-size:8px;color:#475569;">Correlativo: <strong>{{ $pago->correlativo }}</strong> · Período: {{ str_pad((string)$pago->mes, 2, '0', STR_PAD_LEFT) }}/{{ $pago->anio }} · Emitido: {{ $ctx['generado_en'] }}</div>

    <table>
        <tr><th colspan="2">Datos del Colaborador</th></tr>
        <tr><td><strong>Código:</strong> {{ $pago->empleado?->codigo_empleado }}</td><td><strong>Nombre:</strong> {{ $pago->empleado?->nombre_completo }}</td></tr>
        <tr><td><strong>DPI:</strong> {{ $pago->empleado?->dpi ?? '—' }}</td><td><strong>Departamento:</strong> {{ $pago->empleado?->departamento?->nombre ?? 'General' }}</td></tr>
        <tr><td><strong>Fecha de Pago:</strong> {{ $pago->fecha_pago?->format('d/m/Y') }}</td><td><strong>Banco / Cuenta:</strong> {{ $pago->empleado?->banco_nombre ?? '—' }} {{ $pago->empleado?->cuenta_bancaria ?? '' }}</td></tr>
    </table>

    <table>
        <tr><th>Concepto</th><th class="right">Monto (Q)</th></tr>
        <tr><td>Anticipo de salario (1ra quincena {{ str_pad((string)$pago->mes, 2, '0', STR_PAD_LEFT) }}/{{ $pago->anio }})</td><td class="right">Q {{ number_format((float)$pago->salario_neto, 2) }}</td></tr>
        <tr class="total-box"><td>TOTAL LÍQUIDO RECIBIDO</td><td class="right">Q {{ number_format((float)$pago->salario_neto, 2) }}</td></tr>
    </table>

    <p style="font-size:8px;color:#475569;margin-top:10px;">Nota: Este anticipo será descontado en la liquidación de la planilla mensual correspondiente. No aplica IGSS ni ISR en esta entrega.</p>

    <table class="firma" style="border:none;">
        <tr>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Recibí Conforme</strong><br>{{ $pago->empleado?->nombre_completo }}</td>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Autorizó</strong><br>Administración / RRHH</td>
        </tr>
    </table>
</body>
</html>
