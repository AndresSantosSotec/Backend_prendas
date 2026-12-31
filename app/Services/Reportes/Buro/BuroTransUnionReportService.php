<?php

namespace App\Services\Reportes\Buro;

use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class BuroTransUnionReportService
{
    public const ENCABEZADOS = [
        'Tipo de Registro',
        'Consecutivo',
        'Tipo de Sujeto',
        'Nacionalidad',
        'Nombre completo',
        'Primer apellido',
        'Segundo apellido',
        'Apellido de casada',
        'Primer nombre',
        'Segundo nombre',
        'Identificación 1',
        'Identificación 2',
        'Identificación 3',
        'Identificación 4',
        'Identificación 5',
        'Fecha de Nacimiento',
        'Sexo',
        'Estado civil',
        'Dirección residencial',
        'DirResDivGeo1',
        'DirResDivGeo2',
        'Dirección laboral',
        'DirLabDivGeo1',
        'DirLabDivGeo2',
        'Dirección E- mail',
        'Teléfono residencial',
        'Teléfono laboral',
        'Teléfono celular',
        'Tipo de obligación',
        'Moneda',
        'Identificador tipo de cuenta',
        'Número de obligación.',
        'Fecha de otorgamiento',
        'Fecha de vencimiento',
        'Periodo de pago',
        'Estado',
        'Sub-estado',
        'Calificación',
        'Número días Mora',
        'Valor Límite',
        'Valor Saldo Total',
        'Valor Mora Total',
        'Valor Cuota',
        'Tipo de deudor',
        'Tipo de garantía',
        'Número garantía',
        'Valor garantía',
        'Descripción',
        'Tipo Cambio',
    ];

    public function __construct(private readonly BuroDatosService $datos)
    {
    }

    /**
     * @return array{contenido:string, namefile:string, tipo:string, mime:string, registros:int, filas:array<int, array<int, string|int|float>>}
     */
    public function generar(array $filtros): array
    {
        $fechaFin = Carbon::parse($filtros['fecha_fin'])->toDateString();
        $fechaInicio = Carbon::parse($fechaFin)->startOfMonth()->toDateString();
        $tipo = strtolower((string) ($filtros['tipo'] ?? 'txt')) === 'xlsx' ? 'xlsx' : 'txt';

        $creditos = $this->datos->obtenerCreditos([
            'fecha_inicio' => $filtros['fecha_inicio'] ?? $fechaInicio,
            'fecha_fin' => $fechaFin,
            'sucursal_id' => $filtros['sucursal_id'] ?? null,
            'region' => $filtros['region'] ?? null,
            'asesor_id' => $filtros['asesor_id'] ?? null,
            'fuente_fondos' => $filtros['fuente_fondos'] ?? null,
            'estado' => $filtros['estado'] ?? 'todos',
            'historico' => (bool) ($filtros['historico'] ?? false),
        ]);

        $filas = [];
        $consecutivo = 1;
        foreach ($creditos as $credito) {
            $filas[] = $this->fila($credito, $consecutivo++);
        }

        $namefile = 'BURO_TRANSUNION_' . Carbon::parse($fechaFin)->format('Ym');

        if ($tipo === 'xlsx') {
            return [
                'contenido' => $this->excel($filas),
                'namefile' => $namefile,
                'tipo' => 'xlsx',
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'registros' => count($filas),
                'filas' => $filas,
            ];
        }

        return [
            'contenido' => $this->txt($filas),
            'namefile' => $namefile,
            'tipo' => 'txt',
            'mime' => 'text/plain',
            'registros' => count($filas),
            'filas' => $filas,
        ];
    }

    public function fila(array $credito, int $consecutivo): array
    {
        $cli = $credito['cliente'];
        $partes = BuroFormato::partirNombre($cli->nombres ?? '', $cli->apellidos ?? '');
        $dpi = BuroFormato::soloDigitos($cli->dpi ?? '');
        $nit = BuroFormato::alfanumerico($cli->nit ?? '');
        if ($nit !== '' && $nit === $dpi) {
            $nit = '';
        }

        $nacionalidad = strtoupper((string) ($cli->nacionalidad ?? 'GT'));
        if (!in_array($nacionalidad, ['GT', 'SV', 'HN', 'MX'], true)) {
            $nacionalidad = 'GT';
        }

        $sexo = match (strtolower((string) ($cli->genero ?? ''))) {
            'femenino', 'f' => 'F',
            default => 'M',
        };

        $estadoCivil = match (strtolower(BuroFormato::sinTildes((string) ($cli->estado_civil ?? '')))) {
            'casado', 'casada', 'cas' => 'CAS',
            'viudo', 'viuda', 'viu' => 'VIU',
            default => 'SOL',
        };

        $cancelado = (bool) $credito['cancelado'];
        $atraso = $cancelado ? 0 : max(0, (int) $credito['atraso']);
        $estado = $cancelado ? 'CAN' : 'VIG';
        $subestado = $cancelado ? 'VOL' : ($atraso > 0 ? 'MOR' : 'DIA');
        $moraTotal = $cancelado ? 0 : (float) $credito['saldovencido'];
        $celular = BuroFormato::soloDigitos($cli->telefono ?: ($cli->telefono_secundario ?? ''));
        $garantia = $credito['garantia'];
        $tipoGarantia = strtoupper((string) ($garantia['cod_transunion'] ?? 'AVAL'));
        if (!in_array($tipoGarantia, ['AVAL', 'HIP', 'PRN'], true)) {
            $tipoGarantia = 'AVAL';
        }

        $nombreCompleto = trim(($cli->nombres ?? '') . ' ' . ($cli->apellidos ?? ''));

        return [
            'CRD',
            $consecutivo,
            'F',
            $nacionalidad,
            BuroFormato::limpiarCeldaTransUnion($nombreCompleto),
            BuroFormato::limpiarCeldaTransUnion($partes['primer_last']),
            BuroFormato::limpiarCeldaTransUnion($partes['segundo_last']),
            BuroFormato::limpiarCeldaTransUnion((string) ($cli->apellido_casada ?? '')),
            BuroFormato::limpiarCeldaTransUnion($partes['primer_name']),
            BuroFormato::limpiarCeldaTransUnion(trim($partes['segundo_name'] . ' ' . $partes['tercer_name'])),
            '',
            $nit,
            $dpi,
            '',
            '',
            !empty($cli->fecha_nacimiento) ? Carbon::parse($cli->fecha_nacimiento)->format('d/m/Y') : '',
            $sexo,
            $estadoCivil,
            BuroFormato::limpiarCeldaTransUnion((string) ($cli->direccion ?? '')),
            BuroFormato::limpiarCeldaTransUnion((string) ($credito['municipio']['nombre'] ?? '')),
            BuroFormato::limpiarCeldaTransUnion((string) ($credito['municipio']['departamento'] ?? '')),
            '',
            '',
            '',
            '',
            '',
            '',
            $celular,
            'CON',
            'GTQ',
            '',
            BuroFormato::limpiarCeldaTransUnion((string) $credito['ccodcta']),
            $credito['fecha_desembolso'] ? Carbon::parse($credito['fecha_desembolso'])->format('d/m/Y') : '',
            $credito['fecha_vencimiento'] ? Carbon::parse($credito['fecha_vencimiento'])->format('d/m/Y') : '',
            (string) $credito['periodo_transunion'],
            $estado,
            $subestado,
            '',
            $atraso,
            number_format((float) $credito['desembolsado'], 2, '.', ''),
            number_format((float) $credito['saldo'], 2, '.', ''),
            number_format($moraTotal, 2, '.', ''),
            number_format((float) $credito['cuota_mes'], 2, '.', ''),
            'DIR',
            $tipoGarantia,
            (string) ($garantia['id'] ?: ''),
            '',
            BuroFormato::limpiarCeldaTransUnion((string) ($garantia['descripcion'] ?? '')),
            '',
        ];
    }

    private function txt(array $filas): string
    {
        $lineas = [implode('|', array_map([BuroFormato::class, 'limpiarCeldaTransUnion'], self::ENCABEZADOS))];
        foreach ($filas as $fila) {
            $lineas[] = implode('|', array_map(fn ($v) => BuroFormato::limpiarCeldaTransUnion((string) $v), $fila));
        }

        return implode("\r\n", $lineas) . "\r\n";
    }

    private function excel(array $filas): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Buro TransUnion');

        foreach (self::ENCABEZADOS as $i => $header) {
            $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . '1', $header);
        }

        $rowNum = 2;
        $totalSaldo = 0.0;
        $totalMora = 0.0;
        foreach ($filas as $fila) {
            foreach ($fila as $i => $valor) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($i + 1) . $rowNum, $valor);
            }
            $totalSaldo += (float) $fila[40];
            $totalMora += (float) $fila[41];
            $rowNum++;
        }

        $sheet->setCellValue('A' . $rowNum, 'TOTALES');
        $sheet->setCellValue('AO' . $rowNum, number_format($totalSaldo, 2, '.', ''));
        $sheet->setCellValue('AP' . $rowNum, number_format($totalMora, 2, '.', ''));

        ob_start();
        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        $binario = (string) ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return $binario;
    }
}
