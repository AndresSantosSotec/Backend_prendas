@php
    use App\Support\NumeroALetrasHelper;
    use Carbon\Carbon;
    use Illuminate\Support\Facades\Schema;
    use Illuminate\Support\Str;

    // Lugar y emisión
    $sucursal = $cliente->sucursalRelacion ?? null;
    $paisSucursal = $sucursal?->pais ?? 'Guatemala';
    $departamentoSucursal = $sucursal?->departamento ?? '—';
    $municipioSucursal = $sucursal?->municipio ?? ($sucursal?->ciudad ?? '—');
    $sucursalNombre = $sucursal?->nombre ?? ($cliente->sucursal ?: '—');
    $fechaEmision = $cliente->created_at
        ? Carbon::parse($cliente->created_at)->format('d/m/Y')
        : now()->format('d/m/Y');

    // Actuación titular
    $actuaNombrePropio = empty($cliente->actua_en_nombre_propio) ? 'SÍ' : 'NO';
    $actuaCalidad = $cliente->actua_en_calidad_de ?? 'Titular / Propietario';

    // Desglose de nombres y apellidos
    $dividir = static function ($cadena): array {
        $limpia = Str::squish((string) ($cadena ?? ''));
        return array_pad($limpia !== '' ? explode(' ', $limpia, 3) : [], 3, '—');
    };
    [$primerNombre, $segundoNombre, $otrosNombres] = $dividir($cliente->nombres ?? '');
    [$primerApellido, $segundoApellido, $apellidoCasada] = $dividir($cliente->apellidos ?? '');

    $docId = $cliente->tipo_documento ?? 'DPI';
    $numDoc = $cliente->dpi ?: '—';
    $paisPasaporte = $cliente->pais_pasaporte ?? '—';
    $nit = $cliente->nit ?: 'CF';
    $generoRaw = strtolower((string) ($cliente->genero ?? ''));
    $generoLabel = match ($generoRaw) {
        'masculino', 'm' => 'Masculino',
        'femenino', 'f' => 'Femenino',
        'otro' => 'Otro',
        default => '—',
    };
    $fechaNac = $cliente->fecha_nacimiento
        ? Carbon::parse($cliente->fecha_nacimiento)->format('d/m/Y')
        : '—';
    $nacionalidad = in_array($generoRaw, ['femenino', 'f'], true) ? 'Guatemalteca' : 'Guatemalteco';
    $estadoCivil = $cliente->estado_civil ? ucfirst((string) $cliente->estado_civil) : '—';
    $profesion = $cliente->profesion ?: '—';
    $correo = $cliente->email ?: '—';
    $direccion = $cliente->direccion ?: '—';
    $municipioRes = $cliente->municipio ?: '—';
    $telefonos = trim(implode(' / ', array_filter([$cliente->telefono ?? '', $cliente->telefono_secundario ?? '']))) ?: '—';

    // Clasificación IVE / PLA
    $tieneTablaPep = Schema::hasTable('cli_pep');
    $tieneTablaComp = Schema::hasTable('cli_complementos_pep');

    $pepRegistro = $tieneTablaPep
        ? ($cliente->relationLoaded('pep') ? $cliente->pep : $cliente->pep()->first())
        : null;

    $complementos = $tieneTablaComp
        ? ($cliente->relationLoaded('complementosPep') ? $cliente->complementosPep : $cliente->complementosPep()->get())
        : collect();

    $parentescosPep = $complementos->filter(fn ($c) => strtolower((string) $c->tipo) === 'parentesco')->values();
    $asociadosPep = $complementos->filter(fn ($c) => strtolower((string) $c->tipo) === 'asociado')->values();

    $esPepBool = (bool) ($cliente->es_pep ?? false) || $pepRegistro !== null;
    $esCpeBool = (bool) ($cliente->es_cpe ?? false);
    $tieneParentescoBool = $parentescosPep->isNotEmpty();
    $tieneAsociadoBool = $asociadosPep->isNotEmpty();

    $entidadPep = $pepRegistro?->entidad ?: '—';
    $puestoPep = $pepRegistro?->puesto ?: ($cliente->cargo_pep_cpe ?: '—');
    $paisPep = $pepRegistro?->paisEntidad ?: 'Guatemala';
    $origenPep = $pepRegistro?->origen ?: '—';

    // Referencias
    $referencias = $cliente->relationLoaded('referencias')
        ? $cliente->referencias
        : $cliente->referencias()->get();

    // Productos / Créditos prendarios
    $totalCreditos = $cliente->creditosPrendarios()
        ->with('prendas')
        ->orderByDesc('fecha_solicitud')
        ->get();

    // Nombre empresa (dinámico desde BD)
    $empresaNombre = (string) (
        \App\Models\ConfiguracionSistema::obtener('empresa_nombre', null)
        ?? \App\Models\ConfiguracionSistema::obtener('nombre_empresa', null)
        ?? env('EMPRESA_NOMBRE', 'DigiPrenda')
    );

    $formatearNombreComp = static function ($comp): string {
        return trim(implode(' ', array_filter([
            $comp->primerNombre ?? '',
            $comp->segundoNombre ?? '',
            $comp->otrosNombres ?? '',
            $comp->primerApellido ?? '',
            $comp->segundoApellido ?? '',
            !empty($comp->apellidoCasada) ? 'de ' . $comp->apellidoCasada : '',
        ]))) ?: '—';
    };
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>FEIC - {{ $cliente->nombre_completo }}</title>
    <style>
        @page {
            size: letter;
            margin: 21mm 12mm 16mm 12mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'DejaVu Sans', Helvetica, Arial, sans-serif;
            font-size: 7.5pt;
            line-height: 1.3;
            color: #0f172a;
            margin: 0;
            padding: 0;
        }
        .header-fixed {
            position: fixed;
            top: -17mm;
            left: 0;
            right: 0;
            height: 14.5mm;
            border-bottom: 2px solid #1e3a8a;
            padding-bottom: 2mm;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-title {
            font-size: 10pt;
            font-weight: bold;
            color: #0f172a;
            letter-spacing: 0.2px;
        }
        .header-sub {
            font-size: 6.7pt;
            color: #475569;
            margin-top: 1px;
        }
        .header-meta {
            text-align: right;
            font-size: 6.6pt;
            color: #334155;
            line-height: 1.35;
        }
        .header-meta strong {
            color: #0f172a;
        }
        .footer-fixed {
            position: fixed;
            bottom: -11mm;
            left: 0;
            right: 0;
            height: 8mm;
            border-top: 1px solid #cbd5e1;
            padding-top: 1.5mm;
            font-size: 6.5pt;
            color: #64748b;
        }
        .footer-table {
            width: 100%;
            border-collapse: collapse;
        }
        .pagenum:before {
            content: "Página " counter(page);
        }
        .section {
            margin-bottom: 8px;
            page-break-inside: avoid;
        }
        .section-allow-break {
            margin-bottom: 8px;
        }
        .sec-bar {
            background: #0f172a;
            color: #ffffff;
            padding: 4px 8px;
            font-size: 7.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-left: 3.5px solid #2563eb;
            margin-bottom: 0;
        }
        .sub-bar {
            background: #eff6ff;
            color: #1e3a8a;
            padding: 3px 8px;
            font-size: 6.9pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.25px;
            border: 0.6px solid #bfdbfe;
            border-top: none;
        }
        table.grid {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        table.grid td, table.grid th {
            border: 0.6px solid #cbd5e1;
            padding: 3.5px 6px;
            vertical-align: top;
            word-wrap: break-word;
        }
        .lbl {
            display: block;
            font-size: 5.9pt;
            font-weight: bold;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.2px;
            margin-bottom: 1.5px;
        }
        .val {
            font-size: 7.6pt;
            color: #0f172a;
            font-weight: normal;
        }
        .val-strong {
            font-size: 7.8pt;
            color: #0f172a;
            font-weight: bold;
        }
        .mono {
            font-family: 'DejaVu Sans Mono', monospace;
        }
        .badge {
            display: inline-block;
            padding: 1.5px 6px;
            border-radius: 3px;
            font-size: 6.4pt;
            font-weight: bold;
            letter-spacing: 0.2px;
        }
        .badge-si {
            background: #fee2e2;
            color: #991b1b;
            border: 0.6px solid #fca5a5;
        }
        .badge-no {
            background: #f1f5f9;
            color: #475569;
            border: 0.6px solid #cbd5e1;
        }
        .badge-ok {
            background: #dcfce7;
            color: #166534;
            border: 0.6px solid #86efac;
        }
        .badge-estado {
            background: #e0f2fe;
            color: #075985;
            border: 0.6px solid #7dd3fc;
        }
        table.mini {
            width: 100%;
            border-collapse: collapse;
        }
        table.mini th {
            background: #f8fafc;
            color: #334155;
            font-size: 6.3pt;
            font-weight: bold;
            text-transform: uppercase;
            border: 0.6px solid #cbd5e1;
            padding: 3.5px 5px;
            text-align: left;
        }
        table.mini td {
            border: 0.6px solid #cbd5e1;
            padding: 3.5px 5px;
            font-size: 7pt;
            color: #0f172a;
            vertical-align: top;
        }
        table.mini tbody tr:nth-child(even) {
            background: #f8fafc;
        }
        .flags-table {
            width: 100%;
            border-collapse: collapse;
        }
        .flags-table td {
            width: 25%;
            border: 0.6px solid #cbd5e1;
            padding: 4px 6px;
            background: #f8fafc;
            text-align: center;
        }
        .flag-title {
            display: block;
            font-size: 6pt;
            font-weight: bold;
            color: #475569;
            text-transform: uppercase;
            margin-bottom: 2.5px;
        }
        .decl-box {
            border: 0.8px solid #94a3b8;
            background: #f8fafc;
            padding: 7px 10px;
            font-size: 6.8pt;
            color: #334155;
            line-height: 1.4;
            text-align: justify;
        }
        .firmas-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 26px;
        }
        .firmas-table td {
            width: 48%;
            text-align: center;
            vertical-align: bottom;
            padding: 0 12px;
        }
        .firma-linea {
            border-top: 0.9px solid #0f172a;
            padding-top: 4px;
            font-size: 7pt;
            color: #0f172a;
            font-weight: bold;
        }
        .firma-sub {
            font-size: 6.2pt;
            color: #64748b;
            margin-top: 1px;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .muted { color: #64748b; }
    </style>
</head>
<body>

    <div class="header-fixed">
        <table class="header-table">
            <tr>
                <td style="width: 110px; vertical-align: middle;">
                    @include('pdf.partials.logo', ['height' => '34px'])
                </td>
                <td style="vertical-align: middle; padding-left: 6px;">
                    <div class="header-title">FORMULARIO ELECTRÓNICO DE INFORMACIÓN DEL CLIENTE (FEIC)</div>
                    <div class="header-sub">{{ $empresaNombre }} &nbsp;·&nbsp; Cumplimiento IVE / SIB &nbsp;·&nbsp; Decreto 67-2001 (Guatemala)</div>
                </td>
                <td class="header-meta" style="width: 155px; vertical-align: middle;">
                    <strong>Código:</strong> <span class="mono">{{ $cliente->codigo_cliente ?? ('CLI-' . $cliente->id) }}</span><br>
                    <strong>Sucursal:</strong> {{ $sucursalNombre }}<br>
                    <strong>Emisión:</strong> {{ $fechaGeneracion ?? now()->format('d/m/Y H:i') }}
                </td>
            </tr>
        </table>
    </div>

    <div class="footer-fixed">
        <table class="footer-table">
            <tr>
                <td style="text-align: left;">Documento confidencial de Debida Diligencia (KYC / IVE-PLA) &nbsp;·&nbsp; {{ $empresaNombre }}</td>
                <td style="text-align: right;"><span class="pagenum"></span></td>
            </tr>
        </table>
    </div>

    {{-- 1. ACTUACIÓN Y LUGAR/FECHA --}}
    <div class="section">
        <div class="sec-bar">1. Actuación del Titular, Lugar y Fecha</div>
        <table class="grid">
            <tr>
                <td style="width: 24%;">
                    <span class="lbl">¿Actúa en nombre propio?</span>
                    <span class="val-strong">{{ $actuaNombrePropio }}</span>
                </td>
                <td style="width: 26%;">
                    <span class="lbl">Calidad con que actúa</span>
                    <span class="val">{{ $actuaCalidad }}</span>
                </td>
                <td style="width: 16%;">
                    <span class="lbl">País</span>
                    <span class="val">{{ $paisSucursal }}</span>
                </td>
                <td style="width: 18%;">
                    <span class="lbl">Departamento / Municipio</span>
                    <span class="val">{{ $departamentoSucursal !== '—' ? $departamentoSucursal . ' / ' . $municipioSucursal : $municipioSucursal }}</span>
                </td>
                <td style="width: 16%;">
                    <span class="lbl">Fecha registro</span>
                    <span class="val mono">{{ $fechaEmision }}</span>
                </td>
            </tr>
        </table>
    </div>

    {{-- 2. DATOS PERSONALES DEL TITULAR --}}
    <div class="section">
        <div class="sec-bar">2. Datos Personales del Titular</div>
        <table class="grid">
            <tr>
                <td style="width: 16.66%;"><span class="lbl">Primer Nombre</span><span class="val-strong">{{ $primerNombre }}</span></td>
                <td style="width: 16.66%;"><span class="lbl">Segundo Nombre</span><span class="val">{{ $segundoNombre }}</span></td>
                <td style="width: 16.66%;"><span class="lbl">Otros Nombres</span><span class="val">{{ $otrosNombres }}</span></td>
                <td style="width: 16.66%;"><span class="lbl">Primer Apellido</span><span class="val-strong">{{ $primerApellido }}</span></td>
                <td style="width: 16.66%;"><span class="lbl">Segundo Apellido</span><span class="val">{{ $segundoApellido }}</span></td>
                <td style="width: 16.7%;"><span class="lbl">Apellido Casada</span><span class="val">{{ $apellidoCasada }}</span></td>
            </tr>
            <tr>
                <td><span class="lbl">Tipo Doc.</span><span class="val">{{ $docId }}</span></td>
                <td colspan="2"><span class="lbl">Número de Identificación</span><span class="val-strong mono">{{ $numDoc }}</span></td>
                <td><span class="lbl">País (Pasaporte)</span><span class="val">{{ $paisPasaporte }}</span></td>
                <td><span class="lbl">NIT</span><span class="val mono">{{ $nit }}</span></td>
                <td><span class="lbl">Sexo / Género</span><span class="val">{{ $generoLabel }}</span></td>
            </tr>
            <tr>
                <td><span class="lbl">Fecha Nacimiento</span><span class="val mono">{{ $fechaNac }}</span></td>
                <td><span class="lbl">Nacionalidad</span><span class="val">{{ $nacionalidad }}</span></td>
                <td><span class="lbl">Estado Civil</span><span class="val">{{ $estadoCivil }}</span></td>
                <td colspan="2"><span class="lbl">Profesión u Oficio</span><span class="val">{{ $profesion }}</span></td>
                <td><span class="lbl">Tipo Cliente</span><span class="val-strong">{{ strtoupper($cliente->tipo_cliente ?? 'regular') }}</span></td>
            </tr>
            <tr>
                <td colspan="3"><span class="lbl">Correo Electrónico</span><span class="val">{{ $correo }}</span></td>
                <td colspan="3"><span class="lbl">Teléfonos de Contacto</span><span class="val-strong mono">{{ $telefonos }}</span></td>
            </tr>
        </table>
    </div>

    {{-- 3. RESIDENCIA --}}
    <div class="section">
        <div class="sec-bar">3. Dirección de Residencia</div>
        <table class="grid">
            <tr>
                <td colspan="4">
                    <span class="lbl">Dirección completa (calle/avenida, número, colonia, sector, lote, manzana)</span>
                    <span class="val">{{ $direccion }}</span>
                </td>
            </tr>
            <tr>
                <td style="width: 25%;"><span class="lbl">País</span><span class="val">{{ $cliente->pais_residencia ?? 'Guatemala' }}</span></td>
                <td style="width: 25%;"><span class="lbl">Departamento</span><span class="val">{{ $cliente->departamento ?? '—' }}</span></td>
                <td style="width: 30%;"><span class="lbl">Municipio</span><span class="val">{{ $municipioRes }}</span></td>
                <td style="width: 20%;"><span class="lbl">Zona</span><span class="val">{{ $cliente->zona_residencia ?? '—' }}</span></td>
            </tr>
        </table>
    </div>

    {{-- 4. CLASIFICACIÓN IVE / PEP / CPE --}}
    <div class="section">
        <div class="sec-bar">4. Clasificación IVE / PLA — PEP, CPE y Vínculos Políticos</div>
        <table class="flags-table">
            <tr>
                <td>
                    <span class="flag-title">¿Es PEP?</span>
                    <span class="badge {{ $esPepBool ? 'badge-si' : 'badge-no' }}">{{ $esPepBool ? 'SÍ' : 'NO' }}</span>
                </td>
                <td>
                    <span class="flag-title">¿Es CPE? (Contratista Estado)</span>
                    <span class="badge {{ $esCpeBool ? 'badge-si' : 'badge-no' }}">{{ $esCpeBool ? 'SÍ' : 'NO' }}</span>
                </td>
                <td>
                    <span class="flag-title">¿Parentesco con PEP?</span>
                    <span class="badge {{ $tieneParentescoBool ? 'badge-si' : 'badge-no' }}">{{ $tieneParentescoBool ? 'SÍ' : 'NO' }}</span>
                </td>
                <td>
                    <span class="flag-title">¿Asociado Cercano a PEP?</span>
                    <span class="badge {{ $tieneAsociadoBool ? 'badge-si' : 'badge-no' }}">{{ $tieneAsociadoBool ? 'SÍ' : 'NO' }}</span>
                </td>
            </tr>
        </table>

        @if($esPepBool || $esCpeBool)
            <div class="sub-bar">4.1 Detalle PEP / CPE del Titular</div>
            <table class="grid">
                <tr>
                    <td style="width: 28%;"><span class="lbl">Entidad / Institución</span><span class="val-strong">{{ $entidadPep }}</span></td>
                    <td style="width: 28%;"><span class="lbl">Puesto / Cargo / Función</span><span class="val">{{ $puestoPep }}</span></td>
                    <td style="width: 16%;"><span class="lbl">País Entidad</span><span class="val">{{ $paisPep }}</span></td>
                    <td style="width: 28%;"><span class="lbl">Origen de Riqueza / Fondos</span><span class="val">{{ $origenPep }}</span></td>
                </tr>
            </table>
        @endif

        @if($tieneParentescoBool)
            <div class="sub-bar">4.2 Personas con Parentesco PEP Declaradas</div>
            <table class="mini">
                <thead>
                    <tr>
                        <th style="width: 16%;">Parentesco</th>
                        <th style="width: 28%;">Nombre Completo</th>
                        <th style="width: 12%;">Condición</th>
                        <th style="width: 20%;">Entidad</th>
                        <th style="width: 16%;">Puesto</th>
                        <th style="width: 8%;">Estado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($parentescosPep as $par)
                        <tr>
                            <td>{{ ucfirst((string) ($par->parentesco ?: '—')) }}</td>
                            <td><strong>{{ $formatearNombreComp($par) }}</strong><br><span class="muted">{{ ucfirst((string) ($par->genero ?? '—')) }}</span></td>
                            <td>{{ ucfirst((string) ($par->condicion ?? 'nacional')) }}<br><span class="muted">{{ $par->pais ?: 'Guatemala' }}</span></td>
                            <td>{{ $par->entidad ?: '—' }}</td>
                            <td>{{ $par->puesto ?: '—' }}</td>
                            <td>{{ ucfirst((string) ($par->estado ?? 'activo')) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if($tieneAsociadoBool)
            <div class="sub-bar">4.3 Asociados Cercanos a PEP Declarados</div>
            <table class="mini">
                <thead>
                    <tr>
                        <th style="width: 18%;">Motivo Asociación</th>
                        <th style="width: 28%;">Nombre Completo</th>
                        <th style="width: 12%;">Condición</th>
                        <th style="width: 18%;">Entidad</th>
                        <th style="width: 16%;">Puesto</th>
                        <th style="width: 8%;">Estado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($asociadosPep as $aso)
                        @php
                            $motivoTexto = strtolower((string) ($aso->motivoAsociacion ?? '')) === 'otros'
                                ? ('Otros: ' . ($aso->detalleOtro ?: 'No especificado'))
                                : ucfirst((string) ($aso->motivoAsociacion ?: '—'));
                        @endphp
                        <tr>
                            <td>{{ $motivoTexto }}</td>
                            <td><strong>{{ $formatearNombreComp($aso) }}</strong><br><span class="muted">{{ ucfirst((string) ($aso->genero ?? '—')) }}</span></td>
                            <td>{{ ucfirst((string) ($aso->condicion ?? 'nacional')) }}<br><span class="muted">{{ $aso->pais ?: 'Guatemala' }}</span></td>
                            <td>{{ $aso->entidad ?: '—' }}</td>
                            <td>{{ $aso->puesto ?: '—' }}</td>
                            <td>{{ ucfirst((string) ($aso->estado ?? 'activo')) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- 5. REFERENCIAS PERSONALES --}}
    <div class="section">
        <div class="sec-bar">5. Referencias Personales y Familiares</div>
        @if($referencias->isNotEmpty())
            <table class="mini">
                <thead>
                    <tr>
                        <th style="width: 45%;">Nombre Completo</th>
                        <th style="width: 25%;">Parentesco / Relación</th>
                        <th style="width: 30%;">Teléfono</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($referencias as $ref)
                        <tr>
                            <td>{{ $ref->nombre ?: '—' }}</td>
                            <td>{{ $ref->relacion ?: '—' }}</td>
                            <td class="mono">{{ $ref->telefono ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <table class="grid">
                <tr>
                    <td class="muted text-center" style="padding: 6px;">Sin referencias personales registradas en el expediente.</td>
                </tr>
            </table>
        @endif
    </div>

    {{-- 6. PRODUCTOS Y/O SERVICIOS --}}
    <div class="section-allow-break">
        <div class="sec-bar">6. Productos y/o Servicios Contratados ({{ $totalCreditos->count() }})</div>
        @if($totalCreditos->isNotEmpty())
            <table class="mini">
                <thead>
                    <tr>
                        <th style="width: 14%;">No. Crédito</th>
                        <th style="width: 11%;">Fecha</th>
                        <th style="width: 12%;">Tipo / Estado</th>
                        <th style="width: 27%;">Garantía / Descripción</th>
                        <th style="width: 12%;" class="text-right">Monto (Q)</th>
                        <th style="width: 12%;" class="text-right">Saldo Cap. (Q)</th>
                        <th style="width: 12%;">Origen Fondos</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($totalCreditos as $cred)
                        @php
                            $prendasDesc = $cred->prendas
                                ? $cred->prendas->pluck('descripcion')->filter()->take(2)->implode(', ')
                                : '';
                            if ($prendasDesc === '') {
                                $prendasDesc = 'Crédito Prendario';
                            }
                            $fechaCred = $cred->fecha_solicitud
                                ? Carbon::parse($cred->fecha_solicitud)->format('d/m/Y')
                                : '—';
                            $montoCred = (float) ($cred->monto_aprobado ?? 0);
                            $saldoCred = (float) ($cred->capital_pendiente ?? 0);
                        @endphp
                        <tr>
                            <td class="mono">{{ $cred->numero_credito ?? ('#' . $cred->id) }}</td>
                            <td class="mono">{{ $fechaCred }}</td>
                            <td>
                                Crédito Prendario<br>
                                <span class="badge badge-estado">{{ strtoupper(str_replace('_', ' ', (string) $cred->estado)) }}</span>
                            </td>
                            <td>{{ Str::limit($prendasDesc, 90) }}</td>
                            <td class="text-right mono">Q {{ number_format($montoCred, 2) }}</td>
                            <td class="text-right mono">Q {{ number_format($saldoCred, 2) }}</td>
                            <td>{{ $cred->tercero_fondo ?: 'Fondos propios' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <table class="grid">
                <tr>
                    <td class="muted text-center" style="padding: 6px;">El cliente aún no registra créditos prendarios activos o históricos.</td>
                </tr>
            </table>
        @endif
    </div>

    {{-- 7. DECLARACIÓN JURADA Y FIRMAS --}}
    <div class="section" style="margin-top: 12px;">
        <div class="sec-bar">7. Declaración de Veracidad y Firmas</div>
        <div class="decl-box">
            Declaro bajo juramento que toda la información proporcionada en el presente Formulario Electrónico de Información del Cliente (FEIC) es verdadera, exacta y actualizada, y que los fondos utilizados en las operaciones con <strong>{{ $empresaNombre }}</strong> provienen de actividades lícitas, en cumplimiento con la Ley Contra el Lavado de Dinero u Otros Activos (Decreto 67-2001) y normativa de la Intendencia de Verificación Especial (IVE). Me comprometo a notificar oportunamente cualquier cambio en los datos declarados.
        </div>

        <table class="firmas-table">
            <tr>
                <td>
                    <div class="firma-linea">{{ $cliente->nombre_completo }}</div>
                    <div class="firma-sub">Firma del Titular / Cliente &nbsp;·&nbsp; {{ $docId }}: {{ $numDoc }}</div>
                </td>
                <td style="width: 4%;"></td>
                <td>
                    <div class="firma-linea">Oficial de Cumplimiento / Ejecutivo</div>
                    <div class="firma-sub">{{ $empresaNombre }} &nbsp;·&nbsp; {{ $sucursalNombre }} &nbsp;·&nbsp; Fecha: {{ now()->format('d/m/Y') }}</div>
                </td>
            </tr>
        </table>
    </div>

</body>
</html>
