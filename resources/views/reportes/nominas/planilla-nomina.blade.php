<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Planilla {{ $periodo->tipo }} {{ $periodo->mes }}/{{ $periodo->anio }}</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 7.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 3px; background: #1e3a8a; margin-bottom: 6px; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.data th { background: #0f172a; color: #fff; padding: 4px; font-size: 7px; text-align: left; }
        table.data td { border: 1px solid #cbd5e1; padding: 3px 4px; font-size: 7px; }
        .right { text-align: right; }
        .grp td { background: #e2e8f0; font-weight: bold; }
        table.firmas { width: 100%; border-collapse: collapse; margin-top: 30px; page-break-inside: avoid; }
        table.firmas td { border: none; text-align: center; padding: 20px 10px 0; }
        .linea { border-top: 1px solid #334155; padding-top: 3px; font-size: 7.5px; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:12px;font-weight:bold;">{{ $ctx['empresa'] }} — {{ $doc->titulo_personalizado ?? 'PLANILLA DE SUELDOS Y SALARIOS' }}</div>
    <div style="font-size:8px;color:#475569;">Período: {{ $periodo->tipo }} {{ str_pad((string)$periodo->mes,2,'0',STR_PAD_LEFT) }}/{{ $periodo->anio }} | Estado: {{ $periodo->estado }}</div>

    <table class="data">
        <thead>
            <tr>
                <th>Código</th><th>Colaborador</th><th>DPI</th><th>Días</th>
                <th class="right">Ord.</th><th class="right">H. Extra</th><th class="right">Bonif.</th>
                <th class="right">Devengado</th><th class="right">IGSS Lab.</th><th class="right">ISR</th>
                <th class="right">Anticipo</th><th class="right">Otros</th><th class="right">Neto</th>
            </tr>
        </thead>
        <tbody>
            @foreach($grupos as $depto => $rows)
                <tr class="grp"><td colspan="13">Departamento: {{ $depto }}</td></tr>
                @foreach($rows as $d)
                    <tr>
                        <td>{{ $d->empleado?->codigo_empleado }}</td>
                        <td>{{ $d->empleado?->nombre_completo }}</td>
                        <td>{{ $d->empleado?->dpi ?? '' }}</td>
                        <td>{{ $d->dias_laborados }}</td>
                        <td class="right">{{ number_format((float)$d->salario_ordinario, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->horas_extra_monto, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->bonificacion_incentivo, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->total_devengado, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->igss_laboral, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->isr_mensual, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->anticipo_descontado, 2) }}</td>
                        <td class="right">{{ number_format((float)$d->prestamo_descontado + (float)$d->otros_descuentos, 2) }}</td>
                        <td class="right"><strong>{{ number_format((float)$d->salario_neto, 2) }}</strong></td>
                    </tr>
                @endforeach
            @endforeach
            <tr class="grp">
                <td colspan="7" class="right">TOTALES PLANILLA</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('total_devengado'), 2) }}</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('igss_laboral'), 2) }}</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('isr_mensual'), 2) }}</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('anticipo_descontado'), 2) }}</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('prestamo_descontado') + (float)$detalles->sum('otros_descuentos'), 2) }}</td>
                <td class="right">Q {{ number_format((float)$detalles->sum('salario_neto'), 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="firmas">
        <tr>
            @foreach($firmantes as $f)
                <td><div class="linea"><strong>{{ $f['nombre'] ?? '' }}</strong><br>{{ $f['titulo'] ?? '' }}</div></td>
            @endforeach
        </tr>
    </table>
</body>
</html>
