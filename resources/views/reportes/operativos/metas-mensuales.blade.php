<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>KPIs y Metas Mensuales</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1e293b; margin: 16px; }
        .header { width: 100%; border-bottom: 2px solid #0f172a; padding-bottom: 8px; margin-bottom: 12px; }
        .header td { vertical-align: middle; }
        .title { font-size: 14px; font-weight: bold; color: #0f172a; }
        .subtitle { font-size: 9px; color: #475569; margin-top: 2px; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .kpi-table td { border: 1px solid #cbd5e1; padding: 6px; width: 25%; background: #f8fafc; }
        .kpi-label { font-size: 8px; color: #64748b; text-transform: uppercase; }
        .kpi-val { font-size: 12px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-sub { font-size: 8px; color: #0f766e; margin-top: 1px; }
        table.data { width: 100%; border-collapse: collapse; }
        table.data th { background: #0f172a; color: #ffffff; padding: 5px 4px; font-size: 8px; text-align: left; border: 1px solid #0f172a; }
        table.data td { padding: 4px; border: 1px solid #cbd5e1; font-size: 8px; }
        table.data tr:nth-child(even) td { background: #f8fafc; }
        .right { text-align: right; }
        .center { text-align: center; }
        .verde { color: #15803d; font-weight: bold; }
        .amarillo { color: #b45309; font-weight: bold; }
        .rojo { color: #b91c1c; font-weight: bold; }
        .footer { margin-top: 14px; font-size: 8px; color: #64748b; border-top: 1px solid #cbd5e1; padding-top: 6px; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                <div class="title">{{ $ctx['empresa'] }} — KPIs y Metas Mensuales</div>
                <div class="subtitle">Período: {{ str_pad($mes, 2, '0', STR_PAD_LEFT) }}/{{ $anio }} | Sucursal: {{ $ctx['sucursal'] }} | Generado por: {{ $ctx['usuario'] }} ({{ $ctx['generado_en'] }})</div>
            </td>
        </tr>
    </table>

    <table class="kpi-table">
        <tr>
            <td>
                <div class="kpi-label">Colocación</div>
                <div class="kpi-val">Q {{ number_format($resultado['totales']['real_colocacion'], 2) }}</div>
                <div class="kpi-sub">Meta: Q {{ number_format($resultado['totales']['meta_colocacion'], 2) }} ({{ number_format($resultado['totales']['pct_colocacion'], 1) }}%)</div>
            </td>
            <td>
                <div class="kpi-label">Refrendos</div>
                <div class="kpi-val">Q {{ number_format($resultado['totales']['real_refrendos'], 2) }}</div>
                <div class="kpi-sub">Meta: Q {{ number_format($resultado['totales']['meta_refrendos'], 2) }} ({{ number_format($resultado['totales']['pct_refrendos'], 1) }}%)</div>
            </td>
            <td>
                <div class="kpi-label">Recuperación</div>
                <div class="kpi-val">Q {{ number_format($resultado['totales']['real_recuperacion'], 2) }}</div>
                <div class="kpi-sub">Meta: Q {{ number_format($resultado['totales']['meta_recuperacion'], 2) }} ({{ number_format($resultado['totales']['pct_recuperacion'], 1) }}%)</div>
            </td>
            <td>
                <div class="kpi-label">Ventas Vitrina</div>
                <div class="kpi-val">Q {{ number_format($resultado['totales']['real_ventas'], 2) }}</div>
                <div class="kpi-sub">Meta: Q {{ number_format($resultado['totales']['meta_ventas'], 2) }} ({{ number_format($resultado['totales']['pct_ventas'], 1) }}%)</div>
            </td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th>Sucursal</th>
                <th>Ejecutivo / Valuador</th>
                <th class="right">Meta Coloc.</th>
                <th class="right">Real Coloc.</th>
                <th class="right">Meta Refr.</th>
                <th class="right">Real Refr.</th>
                <th class="right">Meta Recup.</th>
                <th class="right">Real Recup.</th>
                <th class="right">Meta Ventas</th>
                <th class="right">Real Ventas</th>
                <th class="center">% Global</th>
                <th class="center">Semáforo</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($resultado['data'] as $f)
                @php
                    $cls = $f['semaforo'] === 'VERDE' ? 'verde' : ($f['semaforo'] === 'AMARILLO' ? 'amarillo' : 'rojo');
                @endphp
                <tr>
                    <td>{{ $f['sucursal_nombre'] }}</td>
                    <td>{{ $f['usuario_nombre'] }}</td>
                    <td class="right">Q {{ number_format($f['meta_colocacion'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['real_colocacion'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['meta_refrendos'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['real_refrendos'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['meta_recuperacion'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['real_recuperacion'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['meta_ventas'], 2) }}</td>
                    <td class="right">Q {{ number_format($f['real_ventas'], 2) }}</td>
                    <td class="center {{ $cls }}">{{ number_format($f['pct_global'], 1) }}%</td>
                    <td class="center {{ $cls }}">{{ $f['semaforo'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="12" class="center">No hay metas registradas para este período.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        DigiPrenda — Reporte de Cumplimiento de Metas y KPIs Operativos. Avance global del período: {{ number_format($resultado['totales']['pct_global'], 1) }}% ({{ $resultado['totales']['semaforo'] }}).
    </div>
</body>
</html>
