<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $esHojaPrueba ? 'Hoja de Prueba - ' : 'Cheque - ' }}{{ $plantilla->nombre ?? 'Calibrado' }}</title>
    <style>
        @page {
            size: {{ $config['ancho_mm'] ?? 215.9 }}mm {{ $config['alto_mm'] ?? 279.4 }}mm;
            margin: 0;
        }
        html, body {
            margin: 0;
            padding: 0;
            font-family: "{{ $config['fuente'] ?? 'DejaVu Sans' }}", DejaVu Sans, sans-serif;
            font-size: {{ $config['tamano_fuente'] ?? 10 }}pt;
            color: #000000;
        }
        .canvas {
            position: relative;
            width: {{ $config['ancho_mm'] ?? 215.9 }}mm;
            height: {{ $config['alto_mm'] ?? 279.4 }}mm;
        }
        .campo {
            position: absolute;
            line-height: 1.2;
            word-wrap: break-word;
            @if(!empty($esHojaPrueba))
                border: 0.35mm dashed #2563eb;
                background: rgba(37, 99, 235, 0.05);
                padding: 0.5mm;
            @endif
        }
        .guia-label {
            font-size: 6pt;
            color: #1d4ed8;
            display: block;
            margin-bottom: 0.4mm;
        }
        .prueba-header {
            position: absolute;
            top: 4mm;
            left: 8mm;
            right: 8mm;
            font-size: 7.5pt;
            color: #475569;
            border-bottom: 0.3mm solid #94a3b8;
            padding-bottom: 1.5mm;
        }
        .marca-cero {
            position: absolute;
            left: 0;
            top: 0;
            width: 8mm;
            height: 8mm;
            border-right: 0.4mm solid #dc2626;
            border-bottom: 0.4mm solid #dc2626;
            font-size: 5.5pt;
            color: #dc2626;
            padding: 0.6mm;
        }
    </style>
</head>
<body>
    <div class="canvas">
        @if(!empty($esHojaPrueba))
            <div class="marca-cero">0,0</div>
            <div class="prueba-header">
                <strong>HOJA DE PRUEBA / CALIBRACIÓN EN MM</strong> —
                Plantilla: {{ $plantilla->nombre ?? 'Default' }} |
                Tamaño: {{ $config['ancho_mm'] ?? 215.9 }} × {{ $config['alto_mm'] ?? 279.4 }} mm
            </div>
        @endif

        @foreach(($config['campos'] ?? []) as $clave => $meta)
            @php
                $val = $valores[$clave] ?? '';
                $x = (float) ($meta['x_mm'] ?? 0);
                $y = (float) ($meta['y_mm'] ?? 0);
                $w = (float) ($meta['width_mm'] ?? 60);
                $align = $meta['align'] ?? 'left';
                $size = (float) ($meta['font_size'] ?? ($config['tamano_fuente'] ?? 9));
                $bold = !empty($meta['bold']) ? 'bold' : 'normal';
            @endphp
            @if($val !== '' || !empty($esHojaPrueba))
                <div class="campo" style="left: {{ $x }}mm; top: {{ $y }}mm; width: {{ $w }}mm; text-align: {{ $align }}; font-size: {{ $size }}pt; font-weight: {{ $bold }};">
                    @if(!empty($esHojaPrueba))
                        <span class="guia-label">{{ $clave }} [{{ $x }}, {{ $y }} mm]</span>
                    @endif
                    {{ $val !== '' ? $val : '[' . $clave . ']' }}
                </div>
            @endif
        @endforeach
    </div>
</body>
</html>
