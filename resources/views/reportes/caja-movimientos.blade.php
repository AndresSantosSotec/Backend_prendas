<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Reporte de Movimientos de Caja</title>
    <style>
        body {
            font-family: 'Courier New', monospace;
            font-size: 11px;
            margin: 15px;
            color: #000;
            line-height: 1.3;
        }
        .header {
            text-align: center;
            margin-bottom: 15px;
            border: 2px solid #000;
            padding: 10px;
        }
        .header h1 {
            margin: 0;
            color: #000;
            font-size: 18px;
            font-weight: bold;
            letter-spacing: 1px;
        }
        .header p {
            margin-top: 5px;
            font-size: 10px;
        }
        .info-caja {
            background: #f5f5f5;
            padding: 12px;
            border: 2px solid #000;
            margin-bottom: 15px;
        }
        .info-row {
            overflow: hidden;
            margin-bottom: 8px;
        }
        .info-row span {
            display: inline-block;
            margin-right: 20px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        th {
            background: #000;
            color: white;
            padding: 8px;
            text-align: left;
            border: 1px solid #000;
            font-size: 10px;
        }
        td {
            border: 1px solid #000;
            padding: 8px;
            font-size: 10px;
        }
        tr:nth-child(even) {
            background: #f5f5f5;
        }
        .resumen {
            margin-top: 20px;
            background: #f5f5f5;
            padding: 10px 12px;
            border: 2px solid #000;
        }
        .resumen-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 0;
        }
        .resumen-table td {
            border: none;
            background: transparent;
            padding: 4px 0;
            font-size: 10px;
            font-weight: bold;
        }
        .resumen-table tr.total td {
            border-top: 2px solid #000;
            padding-top: 8px;
            font-size: 11px;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 0;
        }
        .header-table td {
            border: none;
            background: transparent;
            padding: 4px;
        }
        .footer {
            margin-top: 20px;
            text-align: center;
            font-size: 9px;
            color: #000;
            border-top: 1px solid #000;
            padding-top: 8px;
        }
        .ingreso {
            color: #000;
            font-weight: bold;
        }
        .egreso {
            color: #000;
            font-weight: bold;
        }
    </style>
</head>
<body>
        <div class="header" style="border:none; padding-bottom: 10px; border-bottom: 1px solid #ccc; margin-bottom: 15px;">
        <table class="header-table" width="100%">
            <tr>
                <td width="25%" style="text-align: left; vertical-align: middle;">
                    @include('pdf.partials.logo', ['height' => '60px'])
                </td>
                <td width="50%" style="text-align: center; vertical-align: middle;">
                    <h1>Reporte de Movimientos de Caja</h1>
        <p>@if($caja) Caja #{{ $caja->id }} - {{ \Carbon\Carbon::parse($caja->fecha_apertura)->format('d/m/Y') }} @else Reporte General @endif</p>
                </td>
                <td width="25%"></td>
            </tr>
        </table>
    </div>

    @if($caja)
    <div class="info-caja">
        <div class="info-row">
            <span><strong>Usuario:</strong> {{ $caja->user->name ?? 'N/A' }}</span>
            <span><strong>Estado:</strong> {{ ucfirst($caja->estado) }}</span>
        </div>
        <div class="info-row">
            <span><strong>Fecha Apertura:</strong> {{ \Carbon\Carbon::parse($caja->fecha_apertura)->format('d/m/Y H:i') }}</span>
            @if($caja->fecha_cierre)
            <span><strong>Fecha Cierre:</strong> {{ \Carbon\Carbon::parse($caja->fecha_cierre)->format('d/m/Y H:i') }}</span>
            @endif
        </div>
        <div class="info-row">
            <span><strong>Saldo Inicial:</strong> Q {{ number_format($caja->saldo_inicial, 2) }}</span>
            @if($caja->saldo_final)
            <span><strong>Saldo Final:</strong> Q {{ number_format($caja->saldo_final, 2) }}</span>
            @endif
        </div>
    </div>
    @endif

    <table>
        <thead>
            <tr>
                <th style="width: 80px;">Hora</th>
                <th>Concepto</th>
                <th style="width: 120px;">Tipo</th>
                <th style="width: 100px; text-align: right;">Ingresos</th>
                <th style="width: 100px; text-align: right;">Egresos</th>
            </tr>
        </thead>
        <tbody>
            @foreach($movimientos as $mov)
            <tr>
                <td>{{ \Carbon\Carbon::parse($mov->created_at)->format('H:i:s') }}</td>
                <td>{{ $mov->concepto }}</td>
                <td>
                    @if(in_array($mov->tipo, ['incremento', 'ingreso_pago']))
                        Ingreso
                    @else
                        Egreso
                    @endif
                </td>
                <td style="text-align: right;">
                    @if(in_array($mov->tipo, ['incremento', 'ingreso_pago']))
                        <span class="ingreso">Q {{ number_format($mov->monto, 2) }}</span>
                    @endif
                </td>
                <td style="text-align: right;">
                    @if(in_array($mov->tipo, ['decremento', 'egreso_desembolso']))
                        <span class="egreso">Q {{ number_format($mov->monto, 2) }}</span>
                    @endif
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <div class="resumen">
        <table class="resumen-table">
            <tr>
                <td>Total Ingresos:</td>
                <td style="text-align: right;" class="ingreso">Q {{ number_format($totalIngresos, 2) }}</td>
            </tr>
            <tr>
                <td>Total Egresos:</td>
                <td style="text-align: right;" class="egreso">Q {{ number_format($totalEgresos, 2) }}</td>
            </tr>
            <tr class="total">
                <td>Saldo Neto:</td>
                <td style="text-align: right;">Q {{ number_format($saldoNeto, 2) }}</td>
            </tr>
        </table>
    </div>

    <div class="footer">
        <p>Generado el {{ $fecha_generacion }}</p>
    </div>
</body>
</html>
