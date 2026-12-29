<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Nota de Crédito FEL {{ $ncre->serie_ncre }}-{{ $ncre->numero_ncre }}</title>
    <style>
        @page { margin: 14mm 14mm 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        .hdr { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 14px; }
        .hdr td { border: none; padding: 2px 0; vertical-align: middle; }
        .empresa { font-size: 13px; font-weight: bold; }
        .titulo { font-size: 11px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .meta { text-align: right; font-size: 8.5px; color: #334155; }
        .box { border: 1px solid #cbd5e1; background: #f8fafc; padding: 10px; margin-bottom: 12px; }
        table.det { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.det th { background: #0f172a; color: #fff; padding: 5px 6px; font-size: 8px; text-align: left; }
        table.det td { border: 1px solid #cbd5e1; padding: 6px; font-size: 8.5px; }
        .text-right { text-align: right; }
        .footer { margin-top: 24px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 7.5px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <table class="hdr">
        <tr>
            @if(!empty($ctx['logo']) && ($doc->mostrar_logo ?? true))
                <td style="width: 66px;">
                    <img src="{{ $ctx['logo'] }}" style="max-height: 44px; max-width: 60px;" alt="Logo">
                </td>
            @endif
            <td>
                <div class="empresa">{{ $ctx['empresa'] }}</div>
                <div class="titulo">{{ $doc->titulo_personalizado ?? 'NOTA DE CRÉDITO ELECTRÓNICA (NCRE)' }}</div>
                <div style="font-size: 8px; color: #475569;">
                    @if(!empty($ctx['nit'])) NIT: {{ $ctx['nit'] }} &nbsp;|&nbsp; @endif Sucursal: {{ $ctx['sucursal'] }}
                </div>
            </td>
            <td class="meta">
                <div><strong>Serie / No.:</strong> {{ $ncre->serie_ncre ?? 'NCRE' }} - {{ $ncre->numero_ncre ?? $ncre->id }}</div>
                <div><strong>Fecha Emisión:</strong> {{ \Carbon\Carbon::parse($ncre->fecha_emision)->format('d/m/Y') }}</div>
                <div><strong>Estado:</strong> {{ $ncre->estado }}</div>
            </td>
        </tr>
    </table>

    <div class="box">
        <div style="margin-bottom: 4px;"><strong>UUID NCRE:</strong> <span style="font-family: monospace;">{{ $ncre->uuid_ncre ?? 'Pendiente de certificación' }}</span></div>
        <div style="margin-bottom: 4px;"><strong>Documento Origen (UUID):</strong> <span style="font-family: monospace;">{{ $ncre->uuid_original ?? 'N/A' }}</span></div>
        <div style="margin-bottom: 4px;"><strong>Cliente / Receptor:</strong> {{ $venta->cliente_nombre ?? 'CONSUMIDOR FINAL' }} &nbsp;|&nbsp; <strong>NIT:</strong> {{ $venta->cliente_nit ?? 'CF' }}</div>
        <div><strong>Motivo del Ajuste:</strong> {{ $ncre->motivo }}</div>
    </div>

    <table class="det">
        <thead>
            <tr>
                <th>Descripción</th>
                <th style="width: 18%; text-align: right;">Base Gravable</th>
                <th style="width: 16%; text-align: right;">IVA (12%)</th>
                <th style="width: 18%; text-align: right;">Total NCRE</th>
            </tr>
        </thead>
        <tbody>
            @php
                $total = (float) $ncre->monto;
                $base = round($total / 1.12, 2);
                $iva = round($total - $base, 2);
            @endphp
            <tr>
                <td>Nota de Crédito sobre Venta {{ $venta->codigo_venta ?? ('#' . $venta->id) }} — {{ $ncre->motivo }}</td>
                <td class="text-right">Q {{ number_format($base, 2) }}</td>
                <td class="text-right">Q {{ number_format($iva, 2) }}</td>
                <td class="text-right"><strong>Q {{ number_format($total, 2) }}</strong></td>
            </tr>
        </tbody>
    </table>

    <div class="footer">
        {{ $doc->pie_pagina_texto ?? 'Representación gráfica de Nota de Crédito Electrónica (DTE NCRE) — SAT Guatemala.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }} el {{ $ctx['generado_en'] }}
    </div>
</body>
</html>
