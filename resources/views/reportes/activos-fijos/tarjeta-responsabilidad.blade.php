<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Tarjeta de Responsabilidad {{ $activo->codigo_inventario }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        .hdr { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; padding-bottom: 8px; margin-bottom: 14px; }
        .hdr td { border: none; padding: 2px 0; vertical-align: middle; }
        .empresa { font-size: 13px; font-weight: bold; }
        .titulo { font-size: 11px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .sub { font-size: 8.5px; color: #475569; margin-top: 2px; }
        table.info { width: 100%; border-collapse: collapse; margin: 10px 0 14px; }
        table.info td { border: 1px solid #cbd5e1; padding: 6px 8px; font-size: 9px; vertical-align: top; }
        .lbl { font-weight: bold; color: #334155; }
        .nota { font-size: 8.5px; line-height: 1.5; color: #334155; background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px 10px; margin-bottom: 24px; }
        table.firmas { width: 100%; border-collapse: collapse; margin-top: 40px; page-break-inside: avoid; }
        table.firmas td { width: 50%; border: none; text-align: center; padding: 28px 18px 0; }
        .linea { border-top: 1px solid #334155; padding-top: 4px; font-size: 8.5px; color: #334155; }
        .footer { margin-top: 18px; border-top: 1px solid #e2e8f0; padding-top: 5px; font-size: 7.5px; color: #64748b; text-align: center; }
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
                <div class="titulo">{{ $doc->titulo_personalizado ?? 'TARJETA DE RESPONSABILIDAD DE ACTIVO FIJO' }}</div>
                <div class="sub">Sucursal: {{ $ctx['sucursal'] }} @if(!empty($ctx['nit'])) &nbsp;|&nbsp; NIT: {{ $ctx['nit'] }} @endif</div>
            </td>
            <td style="text-align: right; font-size: 8.5px; color: #334155;">
                <div><strong>Código:</strong> {{ $activo->codigo_inventario }}</div>
                <div><strong>Estado:</strong> {{ $activo->estado }}</div>
                <div><strong>Emitido:</strong> {{ $ctx['generado_en'] }}</div>
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td style="width: 50%;"><span class="lbl">Categoría Fiscal:</span> {{ $activo->categoria?->nombre ?? '—' }} ({{ number_format((float) ($activo->categoria?->porcentaje_depreciacion_anual ?? 0), 2) }}%)</td>
            <td style="width: 50%;"><span class="lbl">Fecha Adquisición:</span> {{ \Carbon\Carbon::parse($activo->fecha_adquisicion)->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="lbl">Nombre / Bien Institucional:</span> {{ $activo->nombre }}</td>
        </tr>
        @if(!empty($activo->descripcion))
            <tr>
                <td colspan="2"><span class="lbl">Descripción:</span> {{ $activo->descripcion }}</td>
            </tr>
        @endif
        <tr>
            <td><span class="lbl">Marca / Modelo:</span> {{ trim(($activo->marca ?? '') . ' ' . ($activo->modelo ?? '')) ?: '—' }}</td>
            <td><span class="lbl">Número de Serie:</span> {{ $activo->serie ?: '—' }}</td>
        </tr>
        <tr>
            <td><span class="lbl">Ubicación Física:</span> {{ $activo->ubicacion ?: '—' }}</td>
            <td><span class="lbl">Proveedor:</span> {{ $activo->proveedor?->razon_social ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="lbl">Costo de Adquisición:</span> Q {{ number_format((float) $activo->costo_adquisicion, 2) }}</td>
            <td><span class="lbl">Valor en Libros Actual:</span> Q {{ number_format((float) $activo->valor_en_libros, 2) }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="lbl">Responsable Asignado:</span> <strong>{{ $activo->responsable_nombre ?: 'Sin asignar' }}</strong></td>
        </tr>
    </table>

    @if(!empty($fotoDataUri))
        <div style="text-align: center; margin-bottom: 14px;">
            <img src="{{ $fotoDataUri }}" style="max-height: 150px; max-width: 240px; border: 1px solid #cbd5e1; padding: 3px;" alt="Foto Activo">
        </div>
    @endif

    <div class="nota">
        {{ $doc->encabezado_texto ?? 'El colaborador abajo firmante recibe bajo su guarda, custodia y responsabilidad el bien institucional descrito en esta tarjeta, comprometiéndose a darle el uso debido y devolverlo en las condiciones recibidas cuando le sea requerido.' }}
    </div>

    @if($doc->mostrar_firmas ?? true)
        <table class="firmas">
            <tr>
                <td>
                    <div class="linea">
                        <strong>{{ $activo->responsable_nombre ?: ($doc->firmante_1_nombre ?? 'RESPONSABLE ASIGNADO') }}</strong><br>
                        <span>{{ $doc->firmante_1_titulo ?? 'Firma de Recibido Conforme / DPI' }}</span>
                    </div>
                </td>
                <td>
                    <div class="linea">
                        <strong>{{ $doc->firmante_2_nombre ?? 'ADMINISTRACIÓN / INVENTARIOS' }}</strong><br>
                        <span>{{ $doc->firmante_2_titulo ?? 'Autorizó y Entregó' }}</span>
                    </div>
                </td>
            </tr>
        </table>
    @endif

    <div class="footer">
        {{ $doc->pie_pagina_texto ?? 'Control Patrimonial de Activos Fijos Propios — DigiPrenda.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }}
    </div>
</body>
</html>
