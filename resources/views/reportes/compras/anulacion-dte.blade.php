<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Constancia de Anulación DTE</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #b91c1c; margin-bottom: 12px; }
        .title { font-size: 13px; font-weight: bold; color: #991b1b; }
        .box { border: 1.5px solid #fca5a5; background: #fef2f2; padding: 12px; margin-top: 12px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        td, th { border: 1px solid #cbd5e1; padding: 6px 8px; font-size: 8.5px; text-align: left; }
        th { background: #0f172a; color: #ffffff; width: 32%; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div class="title">CONSTANCIA DE ANULACIÓN FORMAL DTE — FEL SAT</div>
    <div style="font-size: 8.5px; color: #475569; margin-top: 4px;">
        Emisor: <strong>{{ $empresa }}</strong> &nbsp;|&nbsp; NIT: <strong>{{ $nitEmisor }}</strong>
    </div>

    <div class="box">
        <strong>Motivo de Anulación:</strong> {{ $motivo }}
    </div>

    <table>
        <tr><th>Venta / Código</th><td>{{ $venta->codigo_venta ?? ('#' . $venta->id) }}</td></tr>
        <tr><th>UUID Anulado</th><td style="font-family: monospace;">{{ $venta->uuid_fel ?? 'N/A' }}</td></tr>
        <tr><th>Serie / Número Factura</th><td>{{ $venta->serie_factura ?? $venta->serie_documento ?? '' }} - {{ $venta->numero_factura ?? $venta->numero_documento ?? '' }}</td></tr>
        <tr><th>Receptor</th><td>{{ $venta->cliente_nombre ?? 'CONSUMIDOR FINAL' }} (NIT: {{ $venta->cliente_nit ?? 'CF' }})</td></tr>
        <tr><th>Monto Original</th><td>Q {{ number_format((float) ($venta->total_final ?? $venta->precio_final ?? 0), 2) }}</td></tr>
        <tr><th>Fecha y Hora de Anulación</th><td>{{ $fechaAnulacion }}</td></tr>
    </table>
</body>
</html>
