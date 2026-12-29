<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Ficha Laboral {{ $emp->codigo_empleado }}</title>
    <style>
        @page { margin: 15mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #0f172a; margin: 0; }
        .top-bar { height: 4px; background: #1e3a8a; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; margin-bottom: 10px; }
        th { background: #0f172a; color: #fff; padding: 4px 6px; font-size: 8px; text-align: left; }
        td { border: 1px solid #cbd5e1; padding: 4px 6px; font-size: 8px; }
        .right { text-align: right; }
        .pill { display: inline-block; padding: 1px 5px; border-radius: 3px; font-size: 7.5px; background: #e2e8f0; margin-right: 4px; }
        .firma { margin-top: 28px; page-break-inside: avoid; width: 100%; }
    </style>
</head>
<body>
    <div class="top-bar"></div>
    <div style="font-size:13px;font-weight:bold;">{{ $ctx['empresa'] }} — {{ $doc->titulo_personalizado ?? 'FICHA LABORAL DEL COLABORADOR' }}</div>
    <div style="font-size:7.5px;color:#475569;">Emitida el {{ $ctx['generado_en'] }}</div>

    <table>
        <tr><th colspan="2">Datos Personales, Laborales y Bancarios</th></tr>
        <tr><td><strong>Código:</strong> {{ $emp->codigo_empleado }}</td><td><strong>Nombre:</strong> {{ $emp->nombre_completo }}</td></tr>
        <tr><td><strong>DPI:</strong> {{ $emp->dpi ?? '—' }}</td><td><strong>NIT:</strong> {{ $emp->nit ?? '—' }}</td></tr>
        <tr><td><strong>No. IGSS:</strong> {{ $emp->numero_igss ?? '—' }}</td><td><strong>Género:</strong> {{ $emp->genero ?? '—' }}</td></tr>
        <tr><td><strong>Puesto:</strong> {{ $emp->puesto }}</td><td><strong>Departamento:</strong> {{ $emp->departamento?->nombre ?? '—' }}</td></tr>
        <tr><td><strong>Frecuencia:</strong> {{ $emp->frecuenciaPago?->nombre ?? '—' }}</td><td><strong>Jornada / Régimen:</strong> {{ $emp->jornada }} / {{ $emp->regimen_igss }}</td></tr>
        <tr><td><strong>Fecha Ingreso:</strong> {{ $emp->fecha_ingreso?->format('d/m/Y') }}</td><td><strong>Estado:</strong> {{ $emp->estado ?? ($emp->activo ? 'ACTIVO' : 'INACTIVO') }}</td></tr>
        <tr><td><strong>Salario Base:</strong> Q {{ number_format((float)$emp->salario_base, 2) }}</td><td><strong>Bonif. Incentivo:</strong> Q {{ number_format((float)$emp->bonificacion_incentivo, 2) }}</td></tr>
        <tr><td><strong>Vacaciones Contrato:</strong> {{ $emp->dias_vacaciones_contrato ?? 15 }} días/año</td><td><strong>Teléfono / Correo:</strong> {{ $emp->telefono ?? '—' }} / {{ $emp->email ?? '—' }}</td></tr>
        <tr><td><strong>Banco / Cta. Pago:</strong> {{ $emp->banco_nombre ?? '—' }} / {{ $emp->cuenta_bancaria ?? '—' }}</td><td><strong>Cuenta Ahorro:</strong> {{ $emp->cuenta_ahorro ?? '—' }}</td></tr>
        <tr>
            <td colspan="2">
                <strong>Prestaciones y Aportes:</strong>
                <span class="pill">IGSS: {{ ($emp->tiene_igss ?? true) ? 'SÍ' : 'NO' }}</span>
                <span class="pill">IRTRA: {{ ($emp->tiene_irtra ?? true) ? 'SÍ' : 'NO' }}</span>
                <span class="pill">INTECAP: {{ ($emp->tiene_intecap ?? true) ? 'SÍ' : 'NO' }}</span>
                <span class="pill">Aguinaldo: {{ ($emp->tiene_aguinaldo ?? true) ? 'SÍ' : 'NO' }}</span>
                <span class="pill">Bono 14: {{ ($emp->tiene_bono14 ?? true) ? 'SÍ' : 'NO' }}</span>
                <span class="pill">Vacaciones: {{ ($emp->tiene_vacaciones ?? true) ? 'SÍ' : 'NO' }}</span>
            </td>
        </tr>
        <tr><td><strong>PEP:</strong> {{ $emp->es_pep ? 'SÍ' : 'NO' }}</td><td><strong>Directivo:</strong> {{ $emp->es_directivo ? 'SÍ' : 'NO' }}</td></tr>
    </table>

    <table>
        <thead><tr><th colspan="6">Ciclos de Contratación y Reingresos</th></tr><tr><th>Ciclo</th><th>Ingreso</th><th>Baja</th><th>Puesto</th><th class="right">Salario Inicial</th><th>Estado</th></tr></thead>
        <tbody>
            @forelse($emp->contratos as $c)
                <tr>
                    <td>#{{ $c->numero_ciclo }}</td>
                    <td>{{ $c->fecha_ingreso?->format('d/m/Y') }}</td>
                    <td>{{ $c->fecha_baja?->format('d/m/Y') ?? '—' }}</td>
                    <td>{{ $c->puesto ?? '—' }}</td>
                    <td class="right">Q {{ number_format((float)$c->salario_inicial, 2) }}</td>
                    <td>{{ $c->estado }}</td>
                </tr>
            @empty
                <tr><td colspan="6" style="text-align:center;">Sin ciclos adicionales registrados.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table>
        <thead><tr><th colspan="5">Historial Salarial</th></tr><tr><th>Vigencia</th><th class="right">Anterior</th><th class="right">Nuevo</th><th class="right">Bonif. Nueva</th><th>Motivo</th></tr></thead>
        <tbody>
            @forelse($emp->historialSalarios as $h)
                <tr>
                    <td>{{ $h->fecha_vigencia?->format('d/m/Y') }}</td>
                    <td class="right">Q {{ number_format((float)$h->salario_anterior, 2) }}</td>
                    <td class="right">Q {{ number_format((float)$h->salario_nuevo, 2) }}</td>
                    <td class="right">Q {{ number_format((float)$h->bonificacion_nueva, 2) }}</td>
                    <td>{{ $h->motivo ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" style="text-align:center;">Sin cambios salariales registrados.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="firma" style="border:none;">
        <tr>
            <td style="border:none;width:50%;text-align:center;padding-top:24px;">_____________________________<br><strong>Firma del Colaborador</strong></td>
            <td style="border:none;width:50%;text-align:center;padding-top:24px;">_____________________________<br><strong>Recursos Humanos</strong></td>
        </tr>
    </table>
</body>
</html>
