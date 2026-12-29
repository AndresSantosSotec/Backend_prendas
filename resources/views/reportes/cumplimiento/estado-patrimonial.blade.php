<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $plantilla?->titulo_personalizado ?? 'Declaración de Estado Patrimonial' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #0f172a; margin: 18px; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        .header { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 12px; }
        .company { font-size: 13px; font-weight: bold; }
        .title { font-size: 11px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .sub { font-size: 8.5px; color: #475569; margin-top: 2px; }
        .intro { background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px; margin-bottom: 12px; font-size: 8.5px; color: #334155; }
        table.info { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.info td { border: 1px solid #cbd5e1; padding: 5px 7px; font-size: 9px; }
        table.info td.lbl { background: #f1f5f9; font-weight: bold; width: 22%; }
        table.resumen { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        table.resumen th { background: #0f172a; color: #fff; padding: 6px; text-align: left; font-size: 8.5px; border: 1px solid #0f172a; }
        table.resumen td { padding: 6px; border: 1px solid #cbd5e1; font-size: 9.5px; }
        .right { text-align: right; }
        .neto { background: #eff6ff; font-weight: bold; }
        .firmas { width: 100%; border-collapse: collapse; margin-top: 38px; page-break-inside: avoid; }
        .firmas td { width: 50%; text-align: center; padding: 0 24px; vertical-align: top; }
        .linea { border-top: 1px solid #334155; margin-top: 26px; padding-top: 4px; font-size: 8.5px; font-weight: bold; }
        .cargo { font-size: 7.5px; color: #475569; }
        .footer { margin-top: 18px; border-top: 1px solid #cbd5e1; padding-top: 6px; font-size: 7.5px; color: #64748b; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <table class="header">
        <tr>
            <td>
                <div class="company">{{ $ctx['empresa'] }}</div>
                <div class="title">{{ $plantilla?->titulo_personalizado ?? 'DECLARACIÓN DE ESTADO PATRIMONIAL' }}</div>
                <div class="sub">{{ $plantilla?->subtitulo_personalizado ?? 'Cumplimiento IVE / PLA — Guatemala' }} | Ejercicio Fiscal: {{ $registro->anio }}</div>
            </td>
            <td style="text-align:right;font-size:8px;color:#475569;">
                Fecha declaración: {{ $registro->fecha_declaracion ? $registro->fecha_declaracion->format('d/m/Y') : $ctx['generado_en'] }}<br>
                Sucursal: {{ $registro->sucursal?->nombre ?? $ctx['sucursal'] }}
            </td>
        </tr>
    </table>

    @if(!empty($plantilla?->encabezado_texto))
        <div class="intro">{{ $plantilla->encabezado_texto }}</div>
    @endif

    <table class="info">
        <tr>
            <td class="lbl">Nombre Completo</td>
            <td>{{ $registro->nombre_completo }}</td>
            <td class="lbl">DPI</td>
            <td>{{ $registro->dpi ?? '—' }}</td>
        </tr>
        <tr>
            <td class="lbl">Puesto / Cargo</td>
            <td>{{ $registro->puesto ?? '—' }}</td>
            <td class="lbl">Clasificación IVE</td>
            <td>
                @if($registro->es_directivo) Directivo @endif
                @if($registro->es_directivo && $registro->es_pep) / @endif
                @if($registro->es_pep) PEP @endif
                @if(!$registro->es_directivo && !$registro->es_pep) Colaborador @endif
            </td>
        </tr>
    </table>

    <table class="resumen">
        <thead>
            <tr>
                <th>Rubro Patrimonial</th>
                <th class="right">Monto (Quetzales)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Total Activos</td>
                <td class="right">Q {{ number_format((float) $registro->activos_totales, 2) }}</td>
            </tr>
            <tr>
                <td>Total Pasivos</td>
                <td class="right">Q {{ number_format((float) $registro->pasivos_totales, 2) }}</td>
            </tr>
            <tr class="neto">
                <td>PATRIMONIO NETO (Activos - Pasivos)</td>
                <td class="right">Q {{ number_format((float) $registro->patrimonio_neto, 2) }}</td>
            </tr>
            <tr>
                <td>Ingresos Anuales Declarados</td>
                <td class="right">Q {{ number_format((float) $registro->ingresos_anuales, 2) }}</td>
            </tr>
        </tbody>
    </table>

    @if(!empty($registro->observaciones))
        <div class="intro"><strong>Observaciones:</strong> {{ $registro->observaciones }}</div>
    @endif

    <table class="firmas">
        <tr>
            <td>
                <div class="linea">{{ $plantilla?->firmante_1_nombre ?? $registro->nombre_completo }}</div>
                <div class="cargo">{{ $plantilla?->firmante_1_titulo ?? 'Firma del Declarante / DPI' }}</div>
            </td>
            <td>
                <div class="linea">{{ $plantilla?->firmante_2_nombre ?? 'OFICIAL DE CUMPLIMIENTO' }}</div>
                <div class="cargo">{{ $plantilla?->firmante_2_titulo ?? 'Revisión y Resguardo IVE' }}</div>
            </td>
        </tr>
    </table>

    <div class="footer">{{ $plantilla?->pie_pagina_texto ?? 'Documento confidencial bajo resguardo del Oficial de Cumplimiento.' }} — Generado por {{ $ctx['usuario'] }} ({{ $ctx['generado_en'] }}).</div>
</body>
</html>
