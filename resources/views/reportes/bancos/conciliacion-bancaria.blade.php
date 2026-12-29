<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Conciliación Bancaria {{ \Carbon\Carbon::parse($fechaInicio)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($fechaFin)->format('d/m/Y') }}</title>
    <style>
        @page { margin: 12mm 12mm 14mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.2px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 8px; }
        .header-tbl { width: 100%; border-collapse: collapse; border-bottom: 1.5px solid #cbd5e1; margin-bottom: 10px; }
        .header-tbl td { border: none; padding: 2px 0 6px 0; vertical-align: middle; }
        .empresa { font-size: 12.5px; font-weight: bold; color: #0f172a; }
        .titulo { font-size: 10.2px; font-weight: bold; color: #1d4ed8; margin-top: 2px; }
        .sub { font-size: 7.8px; color: #475569; margin-top: 2px; }
        .meta { text-align: right; font-size: 7.8px; color: #334155; }
        .badge-ok { background: #dcfce7; color: #166534; padding: 2px 7px; font-weight: bold; font-size: 7.8px; }
        .badge-warn { background: #fef3c7; color: #92400e; padding: 2px 7px; font-weight: bold; font-size: 7.8px; }
        table.cuadre { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        table.cuadre th { background: #0f172a; color: #ffffff; padding: 4.5px 7px; text-align: left; font-size: 7.8px; }
        table.cuadre td { border: 1px solid #cbd5e1; padding: 4px 7px; font-size: 8px; }
        table.cuadre .section-sep td { background: #eff6ff; font-weight: bold; color: #1e3a8a; }
        table.cuadre .total-row td { background: #e2e8f0; font-weight: bold; border-top: 2px solid #0f172a; }
        .section-title { font-size: 8.6px; font-weight: bold; color: #0f172a; margin: 10px 0 3px; border-bottom: 1.5px solid #1d4ed8; padding-bottom: 2px; }
        table.movs { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        table.movs thead { display: table-header-group; }
        table.movs tr { page-break-inside: avoid; }
        table.movs th { background: #1e293b; color: #ffffff; padding: 3.5px 4px; font-size: 7.2px; text-align: left; }
        table.movs td { border: 0.5px solid #cbd5e1; padding: 3.5px 4px; font-size: 7.3px; }
        table.movs tbody tr:nth-child(even) { background: #f8fafc; }
        table.movs tfoot td { background: #e2e8f0; font-weight: bold; border-top: 1.5px solid #0f172a; padding: 3.5px 4px; font-size: 7.5px; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .firmas { width: 100%; border-collapse: collapse; margin-top: 30px; page-break-inside: avoid; }
        .firmas td { width: 33.33%; border: none; text-align: center; padding: 22px 14px 0; vertical-align: bottom; }
        .firma-linea { border-top: 1px solid #334155; padding-top: 4px; font-size: 7.8px; color: #334155; }
        .footer { margin-top: 12px; border-top: 1px solid #e2e8f0; padding-top: 4px; font-size: 7.2px; color: #64748b; text-align: center; }
    </style>
</head>
<body>
    @php
        $simbolo = $cuenta->moneda?->simbolo ?? 'Q';
        $cuadra = abs((float) ($resumen['diferencia'] ?? $conciliacion->diferencia)) < 0.009;
    @endphp

    <div class="top-bar"></div>

    <table class="header-tbl">
        <tr>
            @if(!empty($ctx['logo']) && ($doc->mostrar_logo ?? true))
                <td style="width: 64px;">
                    <img src="{{ $ctx['logo'] }}" style="max-height: 40px; max-width: 58px;" alt="Logo">
                </td>
            @endif
            <td>
                <div class="empresa">{{ mb_strtoupper($ctx['empresa']) }}</div>
                <div class="titulo">{{ $doc->titulo_personalizado ?? 'CONCILIACIÓN BANCARIA' }}</div>
                <div class="sub">
                    <strong>Banco:</strong> {{ $cuenta->nombre_banco ?: ($cuenta->banco->nombre ?? 'N/A') }}
                    &nbsp;|&nbsp; <strong>Cuenta:</strong> {{ $cuenta->numero_cuenta }}
                    @if($cuenta->cuentaContable)
                        &nbsp;|&nbsp; <strong>Contable:</strong> {{ $cuenta->cuentaContable->codigo_cuenta }}
                    @endif
                </div>
            </td>
            <td class="meta" style="width: 190px;">
                <div><strong>Período:</strong> {{ \Carbon\Carbon::parse($fechaInicio)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($fechaFin)->format('d/m/Y') }}</div>
                <div style="margin-top: 3px;">
                    @if(in_array($conciliacion->estado, ['CONCILIADA', 'CERRADA'], true))
                        <span class="badge-ok">{{ $conciliacion->estado }}</span>
                    @else
                        <span class="badge-warn">{{ $conciliacion->estado }}</span>
                    @endif
                </div>
                <div style="margin-top: 3px;">Emitido: {{ $ctx['generado_en'] }}</div>
            </td>
        </tr>
    </table>

    <table class="cuadre">
        <thead>
            <tr>
                <th>Resumen de Conciliación (Libros vs Estado de Cuenta Bancario)</th>
                <th style="width: 24%; text-align: right;">Monto ({{ $simbolo }})</th>
            </tr>
        </thead>
        <tbody>
            <tr class="section-sep">
                <td colspan="2">SECCIÓN LIBROS CONTABLES</td>
            </tr>
            <tr>
                <td>Saldo Inicial según Libros al {{ \Carbon\Carbon::parse($fechaInicio)->format('d/m/Y') }}</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['saldo_libros_inicial'], 2) }}</td>
            </tr>
            <tr>
                <td>(+) Total Ingresos del Período (Depósitos, Notas de Crédito y Transferencias)</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['total_ingresos'], 2) }}</td>
            </tr>
            <tr>
                <td>(−) Total Egresos del Período (Cheques, Notas de Débito y Transferencias)</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['total_egresos'], 2) }}</td>
            </tr>
            <tr class="total-row">
                <td>Saldo Final según Libros al {{ \Carbon\Carbon::parse($fechaFin)->format('d/m/Y') }}</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['saldo_libros_final'], 2) }}</td>
            </tr>
            <tr class="section-sep">
                <td colspan="2">SECCIÓN ESTADO DE CUENTA BANCARIO</td>
            </tr>
            <tr>
                <td>Saldo según Estado de Cuenta Bancario</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['saldo_banco'], 2) }}</td>
            </tr>
            <tr>
                <td>(+) Depósitos / Créditos en Tránsito</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['total_depositos_transito'], 2) }}</td>
            </tr>
            <tr>
                <td>(−) Cheques / Débitos en Tránsito (incluye Períodos Anteriores)</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['total_cheques_transito'], 2) }}</td>
            </tr>
            <tr>
                <td>(+/−) Ajustes Bancarios</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['ajustes'], 2) }}</td>
            </tr>
            <tr class="total-row">
                <td>Saldo Bancario Conciliado</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $resumen['saldo_conciliado'], 2) }}</td>
            </tr>
            <tr class="total-row">
                <td>DIFERENCIA (Banco Conciliado − Saldo Final Libros)</td>
                <td class="text-right" style="color: {{ $cuadra ? '#166534' : '#b91c1c' }};">
                    {{ $simbolo }} {{ number_format((float) $resumen['diferencia'], 2) }}
                </td>
            </tr>
        </tbody>
    </table>

    @if(!empty($conciliacion->observaciones))
        <div style="margin-bottom: 8px; font-size: 7.8px;">
            <strong>Observaciones:</strong> {{ $conciliacion->observaciones }}
        </div>
    @endif

    <div class="section-title">1. Cheques / Débitos en Tránsito del Período</div>
    <table class="movs">
        <thead>
            <tr>
                <th style="width: 11%;">Fecha</th>
                <th style="width: 15%;">Tipo</th>
                <th style="width: 14%;">No. Doc</th>
                <th style="width: 44%;">Beneficiario / Concepto</th>
                <th style="width: 16%; text-align: right;">Monto</th>
            </tr>
        </thead>
        <tbody>
            @forelse($chequesTransito as $m)
                <tr>
                    <td>{{ $m['fecha'] }}</td>
                    <td>{{ $m['tipo'] }}</td>
                    <td>{{ $m['numero_documento'] }}</td>
                    <td>{{ $m['beneficiario'] ? $m['beneficiario'] . ' — ' : '' }}{{ $m['concepto'] }}</td>
                    <td class="text-right">{{ $simbolo }} {{ number_format((float) $m['monto'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center" style="color: #64748b; padding: 6px;">Sin cheques ni débitos en tránsito del período.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right">SUBTOTAL CHEQUES / DÉBITOS EN TRÁNSITO ({{ count($chequesTransito) }})</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $subtotales['cheques_transito'], 2) }}</td>
            </tr>
        </tfoot>
    </table>

    <div class="section-title">2. Depósitos / Créditos en Tránsito</div>
    <table class="movs">
        <thead>
            <tr>
                <th style="width: 11%;">Fecha</th>
                <th style="width: 15%;">Tipo</th>
                <th style="width: 14%;">No. Doc</th>
                <th style="width: 44%;">Origen / Concepto</th>
                <th style="width: 16%; text-align: right;">Monto</th>
            </tr>
        </thead>
        <tbody>
            @forelse($depositosTransito as $m)
                <tr>
                    <td>{{ $m['fecha'] }}</td>
                    <td>{{ $m['tipo'] }}</td>
                    <td>{{ $m['numero_documento'] }}</td>
                    <td>{{ $m['beneficiario'] ? $m['beneficiario'] . ' — ' : '' }}{{ $m['concepto'] }}</td>
                    <td class="text-right">{{ $simbolo }} {{ number_format((float) $m['monto'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center" style="color: #64748b; padding: 6px;">Sin depósitos ni créditos en tránsito.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right">SUBTOTAL DEPÓSITOS EN TRÁNSITO ({{ count($depositosTransito) }})</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $subtotales['depositos_transito'], 2) }}</td>
            </tr>
        </tfoot>
    </table>

    <div class="section-title">3. Cheques de Períodos Anteriores en Tránsito</div>
    <table class="movs">
        <thead>
            <tr>
                <th style="width: 11%;">Fecha</th>
                <th style="width: 15%;">Partida</th>
                <th style="width: 14%;">No. Cheque</th>
                <th style="width: 44%;">Beneficiario / Concepto</th>
                <th style="width: 16%; text-align: right;">Monto</th>
            </tr>
        </thead>
        <tbody>
            @forelse($chequesAnterioresTransito as $m)
                <tr>
                    <td>{{ $m['fecha'] }}</td>
                    <td>{{ $m['numero_comprobante'] ?: $m['tipo'] }}</td>
                    <td>{{ $m['numero_documento'] }}</td>
                    <td>{{ $m['beneficiario'] ? $m['beneficiario'] . ' — ' : '' }}{{ $m['concepto'] }}</td>
                    <td class="text-right">{{ $simbolo }} {{ number_format((float) $m['monto'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center" style="color: #64748b; padding: 6px;">Sin cheques de períodos anteriores en tránsito.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <td colspan="4" class="text-right">SUBTOTAL CHEQUES ANTERIORES EN TRÁNSITO ({{ count($chequesAnterioresTransito) }})</td>
                <td class="text-right">{{ $simbolo }} {{ number_format((float) $subtotales['cheques_anteriores_transito'], 2) }}</td>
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
        {{ $doc->pie_pagina_texto ?? 'Reporte oficial de Conciliación Bancaria generado por DigiPrenda.' }}
        &nbsp;|&nbsp; Generado por: {{ $ctx['usuario'] }}
    </div>
</body>
</html>
