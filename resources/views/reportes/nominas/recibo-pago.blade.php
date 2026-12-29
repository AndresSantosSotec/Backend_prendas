<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Recibo de Pago {{ $pago->correlativo }}</title>
    <style>
        @page { margin: 15mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th { background: #0f172a; color: #fff; padding: 5px 6px; font-size: 8px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 5px 6px; font-size: 8px; }
        .right { text-align: right; }
        .neto { background: #eff6ff; font-weight: bold; font-size: 10.5px; }
        .firma { margin-top: 30px; page-break-inside: avoid; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }} — RECIBO DE PAGO ({{ $pago->tipo_pago }})</div>
    <div style="font-size:7.5px;color:#475569;">Correlativo: <strong>{{ $pago->correlativo }}</strong> · Período: {{ str_pad((string)$pago->mes, 2, '0', STR_PAD_LEFT) }}/{{ $pago->anio }} · Fecha Pago: {{ $pago->fecha_pago?->format('d/m/Y') }}</div>

    <table>
        <tr><td><strong>Código:</strong> {{ $pago->empleado?->codigo_empleado }}</td><td><strong>Nombre:</strong> {{ $pago->empleado?->nombre_completo }}</td></tr>
        <tr><td><strong>DPI:</strong> {{ $pago->empleado?->dpi ?? '—' }}</td><td><strong>No. IGSS:</strong> {{ $pago->empleado?->numero_igss ?? '—' }}</td></tr>
        <tr><td><strong>Departamento:</strong> {{ $pago->empleado?->departamento?->nombre ?? 'General' }}</td><td><strong>Días Laborados:</strong> {{ number_format((float)$pago->dias_laborados, 2) }}</td></tr>
    </table>

    <table>
        <tr>
            <th style="width:50%;">INGRESOS</th><th class="right" style="width:15%;">MONTO</th>
            <th style="width:20%;">DEDUCCIONES</th><th class="right" style="width:15%;">MONTO</th>
        </tr>
        <tr>
            <td>Salario Ordinario</td><td class="right">Q {{ number_format((float)$pago->salario_ordinario, 2) }}</td>
            <td>IGSS Laboral</td><td class="right">Q {{ number_format((float)$pago->igss_laboral, 2) }}</td>
        </tr>
        <tr>
            <td>Horas Extra</td><td class="right">Q {{ number_format((float)$pago->horas_extra_monto, 2) }}</td>
            <td>ISR Retenido</td><td class="right">Q {{ number_format((float)$pago->isr_retenido, 2) }}</td>
        </tr>
        <tr>
            <td>Bonificación Incentivo (Dto. 37-2001)</td><td class="right">Q {{ number_format((float)$pago->bonificacion_incentivo, 2) }}</td>
            <td>Embargos Judiciales</td><td class="right">Q {{ number_format((float)$pago->embargos_judiciales, 2) }}</td>
        </tr>
        <tr>
            <td>Comisiones</td><td class="right">Q {{ number_format((float)$pago->comisiones, 2) }}</td>
            <td>Anticipo Quincenal</td><td class="right">Q {{ number_format((float)$pago->anticipo_descontado, 2) }}</td>
        </tr>
        <tr>
            <td>Otros Ingresos</td><td class="right">Q {{ number_format((float)$pago->otros_ingresos, 2) }}</td>
            <td>Préstamos y Otros</td><td class="right">Q {{ number_format((float)$pago->prestamos_descontados + (float)$pago->otros_descuentos, 2) }}</td>
        </tr>
        <tr>
            <td><strong>TOTAL DEVENGADO</strong></td><td class="right"><strong>Q {{ number_format((float)$pago->total_devengado, 2) }}</strong></td>
            <td><strong>TOTAL DEDUCCIONES</strong></td><td class="right"><strong>Q {{ number_format((float)$pago->total_deducciones, 2) }}</strong></td>
        </tr>
        <tr class="neto">
            <td colspan="3">LÍQUIDO A RECIBIR</td>
            <td class="right">Q {{ number_format((float)$pago->salario_neto, 2) }}</td>
        </tr>
    </table>

    <div style="font-size:7.5px;color:#475569;margin-top:8px;">
        Aportes patronales informativos — IGSS Patronal: Q {{ number_format((float)$pago->igss_patronal, 2) }} · IRTRA: Q {{ number_format((float)$pago->irtra, 2) }} · INTECAP: Q {{ number_format((float)$pago->intecap, 2) }} · Complemento IGSS: Q {{ number_format((float)$pago->complemento_igss, 2) }}
    </div>

    <table class="firma" style="border:none;">
        <tr>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Firma del Colaborador</strong><br>{{ $pago->empleado?->nombre_completo }}</td>
            <td style="border:none;width:50%;text-align:center;padding-top:26px;">_____________________________<br><strong>Autorizó / Recursos Humanos</strong></td>
        </tr>
    </table>
</body>
</html>
