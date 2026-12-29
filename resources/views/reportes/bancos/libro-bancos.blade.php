<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Libro Bancos {{ $data['fecha_inicio'] }} al {{ $data['fecha_fin'] }}</title>
    <style>
        @page { size: letter landscape; margin: 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 7.6px; color: #0f172a; margin: 0; }
        .top-bar { height: 3.5px; background: #1e3a8a; margin-bottom: 6px; }
        .header-tbl { width: 259mm; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; margin-bottom: 8px; }
        .header-tbl td { border: none; padding: 2px 0 6px 0; vertical-align: middle; }
        .empresa { font-size: 12px; font-weight: bold; color: #0f172a; }
        .titulo { font-size: 10px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .sub { font-size: 7.6px; color: #475569; margin-top: 2px; }
        .meta { text-align: right; font-size: 7.5px; color: #334155; }
        table.libro { width: 259mm; table-layout: fixed; border-collapse: collapse; }
        table.libro thead { display: table-header-group; }
        table.libro tr { page-break-inside: avoid; }
        table.libro th {
            background: #0f172a;
            color: #ffffff;
            padding: 4.5px 3px;
            font-size: 7.2px;
            font-weight: bold;
            text-transform: uppercase;
            border-bottom: 2px solid #1d4ed8;
            word-wrap: break-word;
        }
        table.libro td {
            border: 0.5px solid #cbd5e1;
            padding: 3.5px 3px;
            font-size: 7.2px;
            word-wrap: break-word;
            overflow: hidden;
            vertical-align: top;
        }
        table.libro tbody tr:nth-child(even) { background: #f8fafc; }
        table.libro tr.saldo-ant td { background: #eff6ff; font-weight: bold; color: #1e3a8a; }
        table.libro tfoot td {
            background: #e2e8f0;
            font-weight: bold;
            border-top: 2px solid #0f172a;
            padding: 4.5px 3px;
            font-size: 7.6px;
        }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .firmas { width: 259mm; border-collapse: collapse; margin-top: 26px; page-break-inside: avoid; }
        .firmas td { width: 33.33%; border: none; text-align: center; padding: 20px 14px 0; }
        .firma-linea { border-top: 1px solid #334155; padding-top: 3px; font-size: 7.5px; color: #334155; }
        .footer { margin-top: 10px; border-top: 1px solid #cbd5e1; padding-top: 4px; font-size: 7px; color: #64748b; text-align: center; width: 259mm; }
    </style>
</head>
<body>
    @php
        $cuenta = $data['cuenta'];
        $nombreBanco = $cuenta->nombre_banco ?: ($cuenta->banco?->nombre ?? 'Banco');
        $simbolo = $cuenta->moneda?->simbolo ?? 'Q';
    @endphp

    <div class="top-bar" style="width: 259mm;"></div>

    <table class="header-tbl">
        <tr>
            @if(!empty($ctx['logo']) && ($doc->mostrar_logo ?? true))
                <td style="width: 60px;">
                    <img src="{{ $ctx['logo'] }}" style="max-height: 38px; max-width: 54px;" alt="Logo">
                </td>
            @endif
            <td>
                <div class="empresa">{{ mb_strtoupper($ctx['empresa']) }}</div>
                <div class="titulo">{{ $doc->titulo_personalizado ?? 'LIBRO AUXILIAR DE BANCOS' }}</div>
                <div class="sub">
                    <strong>Banco:</strong> {{ $nombreBanco }}
                    &nbsp;|&nbsp; <strong>Cuenta:</strong> {{ $cuenta->numero_cuenta }}
                    @if($cuenta->cuentaContable)
                        &nbsp;|&nbsp; <strong>Cuenta Contable:</strong> {{ $cuenta->cuentaContable->codigo_cuenta }} — {{ $cuenta->cuentaContable->nombre_cuenta }}
                    @endif
                </div>
            </td>
            <td class="meta" style="width: 190px;">
                <div><strong>Período:</strong> {{ \Carbon\Carbon::parse($data['fecha_inicio'])->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($data['fecha_fin'])->format('d/m/Y') }}</div>
                <div><strong>Saldo Inicial (Nivel {{ $data['saldo_inicial_info']['nivel_usado'] }}):</strong> {{ $simbolo }} {{ number_format((float) $data['saldo_inicial'], 2) }}</div>
                <div><strong>Emitido:</strong> {{ $ctx['generado_en'] }}</div>
            </td>
        </tr>
    </table>

    <table class="libro">
        <colgroup>
            <col style="width: 21mm;">
            <col style="width: 19mm;">
            <col style="width: 105mm;">
            <col style="width: 30mm;">
            <col style="width: 28mm;">
            <col style="width: 28mm;">
            <col style="width: 28mm;">
        </colgroup>
        <thead>
            <tr>
                <th class="text-center" style="width: 21mm;">FECHA</th>
                <th class="text-center" style="width: 19mm;">PARTIDA</th>
                <th class="text-left" style="width: 105mm;">DESTINO / BENEFICIARIO</th>
                <th class="text-center" style="width: 30mm;">NO. DOC</th>
                <th class="text-right" style="width: 28mm;">DEBE</th>
                <th class="text-right" style="width: 28mm;">HABER</th>
                <th class="text-right" style="width: 28mm;">SALDO</th>
            </tr>
        </thead>
        <tbody>
            <tr class="saldo-ant">
                <td class="text-center">{{ \Carbon\Carbon::parse($data['fecha_inicio'])->format('d/m/Y') }}</td>
                <td class="text-center">—</td>
                <td class="text-left">Saldo Anterior ({{ $data['saldo_inicial_info']['detalle'] }})</td>
                <td class="text-center">—</td>
                <td class="text-right">0.00</td>
                <td class="text-right">0.00</td>
                <td class="text-right">{{ number_format((float) $data['saldo_inicial'], 2) }}</td>
            </tr>
            @forelse($data['movimientos'] as $m)
                <tr>
                    <td class="text-center">{{ $m['fecha_fmt'] }}</td>
                    <td class="text-center">{{ $m['partida'] }}</td>
                    <td class="text-left">{{ $m['destino_beneficiario'] }}</td>
                    <td class="text-center">{{ $m['numero_documento'] }}</td>
                    <td class="text-right">{{ $m['debe'] > 0 ? number_format((float) $m['debe'], 2) : '0.00' }}</td>
                    <td class="text-right">{{ $m['haber'] > 0 ? number_format((float) $m['haber'], 2) : '0.00' }}</td>
                    <td class="text-right">{{ number_format((float) $m['saldo'], 2) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="text-center" style="padding: 10px; color: #64748b;">
                        Sin movimientos bancarios contabilizados en el rango seleccionado.
                    </td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right">TOTALES ({{ count($data['movimientos']) }} movimientos)</td>
                <td class="text-right">{{ number_format((float) $data['total_debe'], 2) }}</td>
                <td class="text-right">{{ number_format((float) $data['total_haber'], 2) }}</td>
                <td class="text-right">{{ number_format((float) $data['saldo_final'], 2) }}</td>
            </tr>
        </tfoot>
    </table>

    @if($doc->mostrar_firmas ?? true)
        <table class="firmas">
            <tr>
                <td>
                    <div class="firma-linea">
                        <strong>{{ $doc->firmante_1_nombre ?? 'ELABORÓ' }}</strong><br>
                        <span>{{ $doc->firmante_1_titulo ?? 'Contabilidad / Tesorería' }}</span>
                    </div>
                </td>
                <td>
                    <div class="firma-linea">
                        <strong>{{ $doc->firmante_2_nombre ?? 'REVISÓ' }}</strong><br>
                        <span>{{ $doc->firmante_2_titulo ?? 'Auditoría / Supervisión' }}</span>
                    </div>
                </td>
                <td>
                    <div class="firma-linea">
                        <strong>{{ $doc->firmante_3_nombre ?? 'AUTORIZÓ' }}</strong><br>
                        <span>{{ $doc->firmante_3_titulo ?? 'Gerencia / Representante Legal' }}</span>
                    </div>
                </td>
            </tr>
        </table>
    @endif

    <div class="footer">
        {{ $doc->pie_pagina_texto ?? 'Libro Auxiliar de Bancos generado por DigiPrenda.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }}
        &nbsp;|&nbsp; Moneda: {{ $simbolo }} ({{ $cuenta->moneda?->codigo ?? 'GTQ' }})
    </div>
</body>
</html>
