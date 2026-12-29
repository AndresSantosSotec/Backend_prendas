<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Resumen de Saldos Bancarios al {{ $data['fecha_corte'] }}</title>
    <style>
        @page { size: letter landscape; margin: 10mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 7.8px; color: #0f172a; margin: 0; }
        .top-bar { height: 3.5px; background: #1e3a8a; margin-bottom: 6px; width: 259mm; }
        .header-tbl { width: 259mm; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; margin-bottom: 10px; }
        .header-tbl td { border: none; padding: 2px 0 6px 0; vertical-align: middle; }
        .empresa { font-size: 12px; font-weight: bold; color: #0f172a; }
        .titulo { font-size: 10px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .sub { font-size: 7.6px; color: #475569; margin-top: 2px; }
        .meta { text-align: right; font-size: 7.5px; color: #334155; }
        table.saldos { width: 259mm; table-layout: fixed; border-collapse: collapse; }
        table.saldos thead { display: table-header-group; }
        table.saldos tr { page-break-inside: avoid; }
        table.saldos th {
            background: #0f172a;
            color: #ffffff;
            padding: 5px 4px;
            font-size: 7.3px;
            text-transform: uppercase;
            border-bottom: 2px solid #1d4ed8;
        }
        table.saldos td {
            border: 0.5px solid #cbd5e1;
            padding: 4.5px 4px;
            font-size: 7.4px;
            word-wrap: break-word;
        }
        table.saldos tbody tr:nth-child(even) { background: #f8fafc; }
        table.saldos tfoot td {
            background: #e2e8f0;
            font-weight: bold;
            border-top: 2px solid #0f172a;
            padding: 5px 4px;
            font-size: 7.8px;
        }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .firmas { width: 259mm; border-collapse: collapse; margin-top: 28px; page-break-inside: avoid; }
        .firmas td { width: 33.33%; border: none; text-align: center; padding: 20px 14px 0; }
        .firma-linea { border-top: 1px solid #334155; padding-top: 3px; font-size: 7.5px; color: #334155; }
        .footer { margin-top: 12px; border-top: 1px solid #cbd5e1; padding-top: 4px; font-size: 7px; color: #64748b; text-align: center; width: 259mm; }
    </style>
</head>
<body>
    <div class="top-bar"></div>

    <table class="header-tbl">
        <tr>
            @if(!empty($ctx['logo']) && ($doc->mostrar_logo ?? true))
                <td style="width: 60px;">
                    <img src="{{ $ctx['logo'] }}" style="max-height: 38px; max-width: 54px;" alt="Logo">
                </td>
            @endif
            <td>
                <div class="empresa">{{ mb_strtoupper($ctx['empresa']) }}</div>
                <div class="titulo">{{ $doc->titulo_personalizado ?? 'RESUMEN DE SALDOS BANCARIOS A FECHA DE CORTE' }}</div>
                <div class="sub">
                    <strong>Período:</strong> {{ \Carbon\Carbon::parse($data['fecha_inicio'])->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($data['fecha_corte'])->format('d/m/Y') }}
                    &nbsp;|&nbsp; <strong>Sucursal:</strong> {{ $ctx['sucursal'] }}
                </div>
            </td>
            <td class="meta" style="width: 180px;">
                <div><strong>Cuentas activas:</strong> {{ $data['totales']['cantidad_cuentas'] }}</div>
                <div><strong>Emitido:</strong> {{ $ctx['generado_en'] }}</div>
            </td>
        </tr>
    </table>

    <table class="saldos">
        <thead>
            <tr>
                <th class="text-left" style="width: 44mm;">Banco</th>
                <th class="text-center" style="width: 32mm;">No. Cuenta</th>
                <th class="text-left" style="width: 63mm;">Cuenta Contable</th>
                <th class="text-center" style="width: 16mm;">Moneda</th>
                <th class="text-right" style="width: 26mm;">Saldo Inicial</th>
                <th class="text-right" style="width: 26mm;">Débitos</th>
                <th class="text-right" style="width: 26mm;">Créditos</th>
                <th class="text-right" style="width: 26mm;">Saldo Final</th>
            </tr>
        </thead>
        <tbody>
            @forelse($data['cuentas'] as $c)
                <tr>
                    <td class="text-left">{{ $c['banco'] }}</td>
                    <td class="text-center">{{ $c['numero_cuenta'] }}</td>
                    <td class="text-left">{{ $c['cuenta_contable'] }}</td>
                    <td class="text-center">{{ $c['moneda'] }}</td>
                    <td class="text-right">{{ number_format((float) $c['saldo_inicial'], 2) }}</td>
                    <td class="text-right">{{ number_format((float) $c['debitos'], 2) }}</td>
                    <td class="text-right">{{ number_format((float) $c['creditos'], 2) }}</td>
                    <td class="text-right"><strong>{{ number_format((float) $c['saldo_final'], 2) }}</strong></td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="text-center" style="padding: 12px; color: #64748b;">No existen cuentas bancarias activas para los filtros seleccionados.</td>
                </tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right">TOTALES GENERALES ({{ $data['totales']['cantidad_cuentas'] }} cuentas)</td>
                <td class="text-right">{{ number_format((float) $data['totales']['saldo_inicial'], 2) }}</td>
                <td class="text-right">{{ number_format((float) $data['totales']['debitos'], 2) }}</td>
                <td class="text-right">{{ number_format((float) $data['totales']['creditos'], 2) }}</td>
                <td class="text-right">{{ number_format((float) $data['totales']['saldo_final'], 2) }}</td>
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
        {{ $doc->pie_pagina_texto ?? 'Resumen oficial de Saldos Bancarios generado por DigiPrenda.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }}
    </div>
</body>
</html>
