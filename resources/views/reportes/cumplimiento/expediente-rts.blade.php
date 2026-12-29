<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $plantilla?->titulo_personalizado ?? 'Expediente RTS' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 16px; }
        .top-bar { height: 4px; background: #991b1b; margin-bottom: 10px; }
        .header { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 12px; }
        .company { font-size: 13px; font-weight: bold; }
        .title { font-size: 11px; font-weight: bold; color: #991b1b; margin-top: 2px; }
        .sub { font-size: 8px; color: #475569; margin-top: 2px; }
        .badge { display: inline-block; padding: 2px 6px; font-size: 8px; font-weight: bold; background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        table.info { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.info td { border: 1px solid #cbd5e1; padding: 5px 7px; font-size: 8.5px; }
        table.info td.lbl { background: #f8fafc; font-weight: bold; width: 20%; }
        .box { border: 1px solid #cbd5e1; padding: 7px; margin-bottom: 10px; background: #ffffff; }
        .box-title { font-size: 8.5px; font-weight: bold; color: #0f172a; text-transform: uppercase; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; margin-bottom: 5px; }
        table.evid { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.evid th { background: #0f172a; color: #fff; padding: 4px; font-size: 8px; text-align: left; }
        table.evid td { border: 1px solid #cbd5e1; padding: 4px; font-size: 8px; }
        .firmas { width: 100%; border-collapse: collapse; margin-top: 32px; page-break-inside: avoid; }
        .firmas td { width: 50%; text-align: center; padding: 0 24px; }
        .linea { border-top: 1px solid #334155; margin-top: 24px; padding-top: 4px; font-size: 8px; font-weight: bold; }
        .cargo { font-size: 7.5px; color: #475569; }
        .footer { margin-top: 16px; border-top: 1px solid #cbd5e1; padding-top: 5px; font-size: 7.5px; color: #64748b; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <table class="header">
        <tr>
            <td>
                <div class="company">{{ $ctx['empresa'] }}</div>
                <div class="title">{{ $plantilla?->titulo_personalizado ?? 'EXPEDIENTE RTS — TRANSACCIÓN SOSPECHOSA' }}</div>
                <div class="sub">{{ $plantilla?->subtitulo_personalizado ?? 'Intendencia de Verificación Especial (IVE)' }}</div>
            </td>
            <td style="text-align:right;vertical-align:top;">
                <div style="font-size:10px;font-weight:bold;">{{ $rts->numero_expediente }}</div>
                <div class="badge">{{ $rts->estado }}</div>
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td class="lbl">Fecha Detección</td>
            <td>{{ $rts->fecha_deteccion ? $rts->fecha_deteccion->format('d/m/Y') : '—' }}</td>
            <td class="lbl">Monto Sospechoso</td>
            <td><strong>Q {{ number_format((float) $rts->monto_sospechoso, 2) }}</strong></td>
        </tr>
        <tr>
            <td class="lbl">Cliente</td>
            <td>{{ $rts->cliente ? trim(($rts->cliente->nombres ?? '') . ' ' . ($rts->cliente->apellidos ?? '')) : 'No especificado' }}</td>
            <td class="lbl">DPI / NIT</td>
            <td>{{ $rts->cliente?->dpi ?? '—' }} / {{ $rts->cliente?->nit ?? 'CF' }}</td>
        </tr>
        <tr>
            <td class="lbl">Modalidad</td>
            <td>{{ $rts->modalidad ?? '—' }}</td>
            <td class="lbl">Forma de Pago</td>
            <td>{{ $rts->forma_pago ?? '—' }}</td>
        </tr>
        <tr>
            <td class="lbl">Oficial Asignado</td>
            <td>{{ $rts->oficial?->name ?? '—' }}</td>
            <td class="lbl">No. Reporte IVE</td>
            <td>{{ $rts->numero_reporte_ive ?? 'Pendiente' }}</td>
        </tr>
    </table>

    <div class="box">
        <div class="box-title">1. Descripción de los Hechos</div>
        <div>{{ $rts->descripcion_hechos }}</div>
    </div>

    <div class="box">
        <div class="box-title">2. Análisis del Oficial de Cumplimiento</div>
        <div>{{ $rts->analisis_oficial ?: 'Sin análisis registrado aún.' }}</div>
    </div>

    @if(!empty($rts->observacion_cierre) || !empty($rts->resuelto_en))
        <div class="box">
            <div class="box-title">3. Resolución / Cierre del Expediente</div>
            <div><strong>Resuelto por:</strong> {{ $rts->resueltoPor?->name ?? '—' }} | <strong>Fecha:</strong> {{ $rts->resuelto_en ? $rts->resuelto_en->format('d/m/Y H:i') : '—' }}</div>
            <div style="margin-top:4px;">{{ $rts->observacion_cierre ?: 'Sin observaciones adicionales.' }}</div>
        </div>
    @endif

    <div class="box">
        <div class="box-title">4. Evidencias Adjuntas ({{ $rts->evidencias->count() }})</div>
        <table class="evid">
            <thead>
                <tr>
                    <th>Archivo</th>
                    <th>Descripción</th>
                    <th>Tipo</th>
                    <th>Subido por</th>
                    <th>Fecha</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rts->evidencias as $ev)
                    <tr>
                        <td>{{ $ev->nombre_archivo }}</td>
                        <td>{{ $ev->descripcion ?? '—' }}</td>
                        <td>{{ $ev->mime ?? '—' }}</td>
                        <td>{{ $ev->subidoPor?->name ?? '—' }}</td>
                        <td>{{ $ev->created_at ? $ev->created_at->format('d/m/Y H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" style="text-align:center;color:#64748b;">No hay evidencias adjuntas en este expediente.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <table class="firmas">
        <tr>
            <td>
                <div class="linea">{{ $plantilla?->firmante_1_nombre ?? 'OFICIAL DE CUMPLIMIENTO' }}</div>
                <div class="cargo">{{ $plantilla?->firmante_1_titulo ?? 'Elaboró y Analizó' }}</div>
            </td>
            <td>
                <div class="linea">{{ $plantilla?->firmante_2_nombre ?? 'REPRESENTANTE LEGAL' }}</div>
                <div class="cargo">{{ $plantilla?->firmante_2_titulo ?? 'Visto Bueno Gerencia' }}</div>
            </td>
        </tr>
    </table>

    <div class="footer">{{ $plantilla?->pie_pagina_texto ?? 'Confidencial — Decreto 67-2001.' }} — Generado por {{ $ctx['usuario'] }} ({{ $ctx['generado_en'] }}).</div>
</body>
</html>
