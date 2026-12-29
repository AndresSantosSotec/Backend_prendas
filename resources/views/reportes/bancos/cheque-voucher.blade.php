<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Cheque Voucher {{ $mov->numero_documento }}</title>
    <style>
        @page { margin: 14mm 14mm 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        .cheque-box { border: 1.5px solid #1e3a8a; padding: 14px; margin-bottom: 16px; background: #ffffff; }
        .header-tbl { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .header-tbl td { border: none; padding: 0; vertical-align: middle; }
        .empresa { font-size: 13px; font-weight: bold; color: #0f172a; }
        .titulo { font-size: 10.5px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .meta { text-align: right; font-size: 8.5px; color: #334155; }
        .monto-box { border: 1.5px solid #0f172a; background: #f8fafc; padding: 5px 10px; font-size: 12px; font-weight: bold; display: inline-block; }
        .linea-campo { border-bottom: 1px solid #cbd5e1; padding: 5px 0; font-size: 9px; }
        .no-neg { border: 1.5px solid #b91c1c; color: #b91c1c; font-weight: bold; font-size: 10px; padding: 3px 10px; display: inline-block; margin-top: 8px; letter-spacing: 1px; }
        .anulado-band { background: #fee2e2; border: 1.5px solid #b91c1c; color: #991b1b; padding: 6px 10px; font-weight: bold; text-align: center; margin-bottom: 10px; font-size: 10px; }
        .section-title { font-size: 9.5px; font-weight: bold; color: #0f172a; margin: 12px 0 5px; border-bottom: 1.5px solid #1d4ed8; padding-bottom: 3px; }
        table.det { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.det th { background: #0f172a; color: #ffffff; padding: 5px 6px; text-align: left; font-size: 8px; text-transform: uppercase; }
        table.det td { border: 1px solid #cbd5e1; padding: 5px 6px; font-size: 8.5px; }
        table.det tbody tr:nth-child(even) { background: #f8fafc; }
        table.det tfoot td { background: #e2e8f0; font-weight: bold; border-top: 2px solid #0f172a; }
        .text-right { text-align: right; }
        .firmas { width: 100%; border-collapse: collapse; margin-top: 38px; page-break-inside: avoid; }
        .firmas td { width: 33.33%; border: none; text-align: center; padding: 24px 12px 0; vertical-align: bottom; }
        .firma-linea { border-top: 1px solid #334155; padding-top: 4px; font-size: 8px; color: #334155; }
        .footer { margin-top: 16px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 7.5px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    <div class="top-bar"></div>

    @if($mov->estado === 'ANULADO')
        <div class="anulado-band">
            DOCUMENTO ANULADO @if($mov->motivo_anulacion) — MOTIVO: {{ $mov->motivo_anulacion }} @endif
        </div>
    @endif

    <div class="cheque-box">
        <table class="header-tbl">
            <tr>
                @if(!empty($ctx['logo']) && ($doc->mostrar_logo ?? true))
                    <td style="width: 68px;">
                        <img src="{{ $ctx['logo'] }}" style="max-height: 44px; max-width: 62px;" alt="Logo">
                    </td>
                @endif
                <td>
                    <div class="empresa">{{ $ctx['empresa'] }}</div>
                    <div class="titulo">{{ $doc->titulo_personalizado ?? 'CHEQUE VOUCHER' }}</div>
                    <div style="font-size: 8px; color: #475569;">
                        {{ $mov->nombre_banco }} &nbsp;|&nbsp; Cuenta: <strong>{{ $mov->numero_cuenta }}</strong>
                        @if(!empty($ctx['nit'])) &nbsp;|&nbsp; NIT: {{ $ctx['nit'] }} @endif
                    </div>
                </td>
                <td class="meta">
                    <div><strong>Cheque No.:</strong> {{ $mov->numero_documento }}</div>
                    <div><strong>Fecha:</strong> {{ \Carbon\Carbon::parse($mov->fecha)->format('d/m/Y') }}</div>
                    <div><strong>Estado:</strong> {{ $mov->estado }}</div>
                    @if(!empty($mov->diario_comprobante))
                        <div><strong>Póliza:</strong> {{ $mov->diario_comprobante }}</div>
                    @endif
                </td>
            </tr>
        </table>

        <table style="width: 100%; border-collapse: collapse; margin-top: 8px;">
            <tr>
                <td style="border: none; padding: 0; vertical-align: middle;">
                    <div class="linea-campo">
                        <strong>Páguese a la orden de:</strong> {{ $mov->beneficiario ?: 'Portador' }}
                    </div>
                </td>
                <td style="width: 150px; border: none; padding-left: 12px; text-align: right; vertical-align: middle;">
                    <div class="monto-box">
                        {{ $mov->moneda_simbolo ?? 'Q' }} {{ number_format((float) $mov->monto, 2) }}
                    </div>
                </td>
            </tr>
        </table>

        <div class="linea-campo" style="margin-top: 6px;">
            <strong>La suma de:</strong> {{ $cantidadLetras ?? ($mov->cantidad_letras ?? '') }}
        </div>

        <div class="linea-campo" style="margin-top: 6px;">
            <strong>Concepto:</strong> {{ $mov->concepto }}
        </div>

        @if(!empty($adicionales) && count($adicionales) > 0)
            <table style="width: 100%; border-collapse: collapse; margin-top: 8px; border: 1px solid #cbd5e1; background: #f8fafc;">
                <tr>
                    @foreach(array_chunk($adicionales, 2) as $filaIdx => $par)
                        @if($filaIdx > 0)</tr><tr>@endif
                        @foreach($par as $ad)
                            <td style="border: 1px solid #e2e8f0; padding: 3px 6px; font-size: 7.8px; width: 50%;">
                                <strong>{{ $ad['nombre'] }}:</strong> {{ $ad['valor'] }}
                            </td>
                        @endforeach
                        @if(count($par) === 1)
                            <td style="border: 1px solid #e2e8f0; padding: 3px 6px; width: 50%;"></td>
                        @endif
                    @endforeach
                </tr>
            </table>
        @endif

        @if(!empty($doc->encabezado_texto))
            <div style="margin-top: 6px; font-size: 7.5px; color: #475569;">{{ $doc->encabezado_texto }}</div>
        @endif

        <table style="width: 100%; border-collapse: collapse; margin-top: 6px;">
            <tr>
                <td style="border: none; padding: 0; font-size: 8px; color: #475569;">
                    <strong>Sucursal:</strong> {{ $ctx['sucursal'] }}
                </td>
                <td style="border: none; padding: 0; text-align: right;">
                    @if(!$mov->negociable)
                        <span class="no-neg">NO NEGOCIABLE</span>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="section-title">Detalle Contable del Voucher (Partida Doble)</div>
    <table class="det">
        <thead>
            <tr>
                <th style="width: 16%;">Código</th>
                <th style="width: 28%;">Cuenta Contable</th>
                <th style="width: 30%;">Descripción</th>
                <th style="width: 13%; text-align: right;">Debe</th>
                <th style="width: 13%; text-align: right;">Haber</th>
            </tr>
        </thead>
        <tbody>
            @forelse($lineas as $linea)
                <tr>
                    <td>{{ $linea['codigo_cuenta'] }}</td>
                    <td>{{ $linea['nombre_cuenta'] }}</td>
                    <td>{{ $linea['descripcion'] }}</td>
                    <td class="text-right">{{ $mov->moneda_simbolo ?? 'Q' }} {{ number_format((float) $linea['debe'], 2) }}</td>
                    <td class="text-right">{{ $mov->moneda_simbolo ?? 'Q' }} {{ number_format((float) $linea['haber'], 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" style="text-align: center; color: #64748b; padding: 12px;">
                        Sin detalle contable registrado.
                    </td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3" class="text-right">TOTALES</td>
                <td class="text-right">{{ $mov->moneda_simbolo ?? 'Q' }} {{ number_format((float) $totalDebe, 2) }}</td>
                <td class="text-right">{{ $mov->moneda_simbolo ?? 'Q' }} {{ number_format((float) $totalHaber, 2) }}</td>
            </tr>
        </tfoot>
    </table>

    @if($doc->mostrar_firmas ?? true)
        <table class="firmas">
            <tr>
                <td>
                    <div class="firma-linea">
                        <strong>{{ $doc->firmante_1_nombre ?? 'ELABORÓ' }}</strong><br>
                        <span>{{ $doc->firmante_1_titulo ?? 'Tesorería / Contabilidad' }}</span>
                    </div>
                </td>
                <td>
                    <div class="firma-linea">
                        <strong>{{ $doc->firmante_2_nombre ?? 'AUTORIZÓ' }}</strong><br>
                        <span>{{ $doc->firmante_2_titulo ?? 'Gerencia / Administración' }}</span>
                    </div>
                </td>
                <td>
                    <div class="firma-linea">
                        <strong>RECIBÍ CONFORME</strong><br>
                        <span>Firma / DPI / Fecha</span>
                    </div>
                </td>
            </tr>
        </table>
    @endif

    <div class="footer">
        {{ $doc->pie_pagina_texto ?? 'Comprobante bancario oficial generado por DigiPrenda.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }} el {{ $ctx['generado_en'] }}
    </div>
</body>
</html>
