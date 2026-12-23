<?php

namespace App\Services;

use App\Models\CreditoPrendario;
use App\Models\CreditoPlanPago;
use App\Models\Cliente;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Prenda;
use App\Models\CreditoMovimiento;
use App\Models\Recibo;
use App\Models\Compra;
use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\Apartado;
use App\Models\CtbNomenclatura;
use App\Models\CtbDiario;
use App\Models\CtbMovimiento;
use App\Models\CategoriaProducto;
use App\Models\MigracionDatosLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class MigracionService
{
    /**
     * Mapa en memoria documento_excel => cliente_id (para enlazar créditos/compras aunque el cliente ya existiera con otro DPI)
     */
    protected array $clientesDocumentoMap = [];

    /**
     * Nombres legibles de las pestañas/modelos
     */
    protected $modelNames = [
        'clientes' => 'Clientes',
        'creditos' => 'Créditos Prendarios',
        'prendas' => 'Prendas de Garantía',
        'pagos' => 'Historial de Pagos',
        'compras' => 'Compras e Inventario',
        'apartados' => 'Apartados',
        'ventas' => 'Ventas Históricas',
        'ctb_nomenclatura' => 'Nomenclatura Contable',
        'ctb_diario' => 'Partidas Contables',
    ];

    /**
     * Definición de columnas esperadas por modelo
     */
    protected $templates = [
        'clientes' => [
            'dpi', 'nit', 'nombres', 'apellidos', 'telefono', 'email',
            'direccion', 'municipio', 'departamento', 'estado_civil', 'profesion'
        ],
        'creditos' => [
            'numero_credito', 'cliente_documento', 'sucursal_codigo', 'analista_username',
            'fecha_solicitud', 'fecha_aprobacion', 'fecha_desembolso', 'fecha_vencimiento',
            'monto_solicitado', 'monto_aprobado', 'tasa_interes', 'plazo_dias', 'estado', 'observaciones'
        ],
        'prendas' => [
            'numero_credito', 'descripcion', 'categoria', 'marca', 'modelo', 'serie',
            'estado_conservacion', 'valor_tasacion', 'observaciones'
        ],
        'pagos' => [
            'numero_credito', 'numero_recibo', 'fecha_pago', 'monto_total',
            'capital', 'interes', 'mora', 'forma_pago', 'observaciones'
        ],
        'compras' => [
            'codigo_compra', 'cliente_documento', 'cliente_nombre', 'sucursal_codigo', 'fecha_compra',
            'descripcion', 'categoria_nombre', 'marca', 'modelo', 'serie',
            'valor_tasacion', 'monto_pagado', 'precio_venta_sugerido', 'observaciones'
        ],
        'apartados' => [
            'folio', 'cliente_nombre', 'telefono', 'fecha_apartado', 'fecha_vencimiento',
            'sku', 'descripcion', 'costo', 'precio_venta', 'abonos', 'saldo', 'sucursal_codigo', 'observaciones'
        ],
        'ventas' => [
            'numero_factura', 'cliente_documento', 'sucursal_codigo', 'fecha_venta',
            'total_final', 'forma_pago', 'observaciones'
        ],
        'ctb_nomenclatura' => [
            'codigo_cuenta', 'nombre_cuenta', 'tipo', 'naturaleza', 'nivel',
            'cuenta_padre_codigo', 'acepta_movimientos'
        ],
        'ctb_diario' => [
            'numero_comprobante', 'fecha_contabilizacion', 'glosa', 'codigo_cuenta',
            'monto_debe', 'monto_haber', 'sucursal_codigo', 'concepto'
        ],
    ];

    /**
     * Descripciones de columnas por modelo (para la fila de ayuda)
     */
    protected $columnDescriptions = [
        'clientes' => [
            'dpi' => 'DPI o CUI del cliente (13 dígitos)',
            'nit' => 'NIT sin guiones (Opcional)',
            'nombres' => 'Nombres del cliente',
            'apellidos' => 'Apellidos del cliente',
            'telefono' => 'Teléfono principal',
            'email' => 'Correo electrónico (Opcional)',
            'direccion' => 'Dirección de residencia (Opcional)',
            'municipio' => 'Municipio de residencia',
            'departamento' => 'Departamento de residencia',
            'estado_civil' => 'soltero|casado|divorciado|viudo',
            'profesion' => 'Profesión u oficio (Opcional)',
        ],
        'creditos' => [
            'numero_credito' => 'Ej: CP-001 (Único)',
            'cliente_documento' => 'DPI o NIT del cliente',
            'sucursal_codigo' => 'Código de sucursal (Ej: SUC01)',
            'analista_username' => 'Usuario del analista (Opcional)',
            'fecha_solicitud' => 'Formato: YYYY-MM-DD',
            'fecha_aprobacion' => 'Formato: YYYY-MM-DD (Opcional)',
            'fecha_desembolso' => 'Formato: YYYY-MM-DD (Opcional)',
            'fecha_vencimiento' => 'Formato: YYYY-MM-DD',
            'monto_solicitado' => 'Monto numérico (Ej: 5000.00)',
            'monto_aprobado' => 'Monto numérico',
            'tasa_interes' => 'Porcentaje mensual (Ej: 3.5)',
            'plazo_dias' => 'Número de días (Ej: 30)',
            'estado' => 'vigente|cancelado|pagado|en_mora',
            'observaciones' => 'Texto libre (Opcional)',
        ],
        'prendas' => [
            'numero_credito' => 'Crédito al que pertenece (Ej: CP-001)',
            'descripcion' => 'Descripción de la prenda',
            'categoria' => 'Ej: Joyería, Electrónica, Vehículos',
            'marca' => 'Marca (Opcional)',
            'modelo' => 'Modelo (Opcional)',
            'serie' => 'Número de serie (Opcional)',
            'estado_conservacion' => 'Excelente|Bueno|Regular|Malo',
            'valor_tasacion' => 'Valor numérico (Ej: 2500.00)',
            'observaciones' => 'Texto libre (Opcional)',
        ],
        'pagos' => [
            'numero_credito' => 'Número de crédito (Ej: CP-001)',
            'numero_recibo' => 'Correlativo de recibo (Ej: REC-001)',
            'fecha_pago' => 'Formato: YYYY-MM-DD',
            'monto_total' => 'Total pagado (Ej: 500.00)',
            'capital' => 'Monto abonado a capital',
            'interes' => 'Monto de interés pagado',
            'mora' => 'Monto de mora pagada (Ej: 0.00)',
            'forma_pago' => 'efectivo|transferencia|deposito|cheque',
            'observaciones' => 'Texto libre (Opcional)',
        ],
        'compras' => [
            'codigo_compra' => 'Código único de compra (Ej: COM-001)',
            'cliente_documento' => 'DPI o NIT del vendedor',
            'cliente_nombre' => 'Nombre completo del vendedor',
            'sucursal_codigo' => 'Código de sucursal (Ej: SUC01)',
            'fecha_compra' => 'Formato: YYYY-MM-DD',
            'descripcion' => 'Descripción del artículo/prenda',
            'categoria_nombre' => 'Ej: Electrónica, Herramientas',
            'marca' => 'Marca (Opcional)',
            'modelo' => 'Modelo (Opcional)',
            'serie' => 'Serie (Opcional)',
            'valor_tasacion' => 'Valor evaluado',
            'monto_pagado' => 'Monto pagado al cliente',
            'precio_venta_sugerido' => 'Precio de venta al público',
            'observaciones' => 'Texto libre (Opcional)',
        ],
        'ventas' => [
            'numero_factura' => 'Número de factura o venta',
            'cliente_documento' => 'DPI o NIT del cliente comprador',
            'sucursal_codigo' => 'Código de sucursal (Ej: SUC01)',
            'fecha_venta' => 'Formato: YYYY-MM-DD',
            'total_final' => 'Total de la venta',
            'forma_pago' => 'efectivo|tarjeta|transferencia',
            'observaciones' => 'Texto libre (Opcional)',
        ],
        'ctb_nomenclatura' => [
            'codigo_cuenta' => 'Código contable (Ej: 110101)',
            'nombre_cuenta' => 'Nombre de la cuenta',
            'tipo' => 'activo|pasivo|capital|ingreso|gasto',
            'naturaleza' => 'deudora|acreedora',
            'nivel' => 'Número de nivel (1 a 5)',
            'cuenta_padre_codigo' => 'Código de cuenta padre (Opcional)',
            'acepta_movimientos' => '1 (Sí) o 0 (No)',
        ],
        'ctb_diario' => [
            'numero_comprobante' => 'Número de póliza (Ej: POL-2026-001)',
            'fecha_contabilizacion' => 'Formato: YYYY-MM-DD',
            'glosa' => 'Glosa/Descripción del comprobante',
            'codigo_cuenta' => 'Código de cuenta contable',
            'monto_debe' => 'Monto al Debe (0 si es al Haber)',
            'monto_haber' => 'Monto al Haber (0 si es al Debe)',
            'sucursal_codigo' => 'Código de sucursal (Ej: SUC01)',
            'concepto' => 'Concepto específico del renglón',
        ],
    ];

    /**
     * Generar plantilla Excel (.xlsx) para un modelo o para el Libro Maestro
     */
    public function generateTemplate(string $modelo): string
    {
        if ($modelo !== 'maestro' && !isset($this->templates[$modelo])) {
            throw new \Exception("Modelo no soportado para migración: {$modelo}");
        }

        $spreadsheet = new Spreadsheet();

        if ($modelo === 'maestro') {
            // Eliminar la hoja por defecto creada al instanciar
            $spreadsheet->removeSheetByIndex(0);

            // Generar una pestaña para cada modelo en orden relacional
            $orderedKeys = ['clientes', 'creditos', 'prendas', 'pagos', 'compras', 'ventas', 'ctb_nomenclatura', 'ctb_diario'];

            foreach ($orderedKeys as $key) {
                $sheet = $spreadsheet->createSheet();
                $sheet->setTitle($this->modelNames[$key] ?? $key);
                $this->buildSheetContent($sheet, $key);
            }

            // Hoja de instrucciones generales
            $instrSheet = $spreadsheet->createSheet();
            $instrSheet->setTitle('Instrucciones Generales');
            $this->buildMasterInstructionsContent($instrSheet);
            $spreadsheet->setActiveSheetIndex(0);

        } else {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Datos');
            $this->buildSheetContent($sheet, $modelo);

            // Hoja de instrucciones específicas
            $instrSheet = $spreadsheet->createSheet();
            $instrSheet->setTitle('Instrucciones');
            $this->buildSingleInstructionsContent($instrSheet, $modelo);
            $spreadsheet->setActiveSheetIndex(0);
        }

        // Guardar archivo en carpeta temporal
        $tempPath = storage_path('app/temp/plantilla_' . $modelo . '_' . time() . '.xlsx');
        if (!is_dir(dirname($tempPath))) {
            mkdir(dirname($tempPath), 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $tempPath;
    }

    /**
     * Construir encabezados y fila de ayuda en una pestaña de Excel
     */
    protected function buildSheetContent($sheet, string $modelo): void
    {
        $headers = $this->templates[$modelo];
        $descriptions = $this->columnDescriptions[$modelo] ?? [];

        // Fila 1: Cabeceras con estilo azul
        foreach ($headers as $colIndex => $header) {
            $col = Coordinate::stringFromColumnIndex($colIndex + 1);
            $cell = $col . '1';
            $sheet->setCellValue($cell, $header);

            $sheet->getStyle($cell)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E40AF']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '1E3A8A']]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);

            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Fila 2: Descripciones/ayuda (gris claro)
        foreach ($headers as $colIndex => $header) {
            $col = Coordinate::stringFromColumnIndex($colIndex + 1);
            $cell = $col . '2';
            $desc = $descriptions[$header] ?? '';
            $sheet->setCellValue($cell, $desc);

            $sheet->getStyle($cell)->applyFromArray([
                'font' => ['italic' => true, 'size' => 9, 'color' => ['rgb' => '4B5563']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F3F4F6']],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E5E7EB']]],
            ]);
        }

        // Ajustar altura de filas iniciales
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(20);
    }

    /**
     * Construir hoja de instrucciones para un modelo individual
     */
    protected function buildSingleInstructionsContent($sheet, string $modelo): void
    {
        $sheet->setCellValue('A1', 'INSTRUCCIONES DE MIGRACIÓN - ' . strtoupper($this->modelNames[$modelo] ?? $modelo));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1E40AF'));

        $sheet->setCellValue('A3', '1. Complete los datos a partir de la FILA 3 de la pestaña "Datos".');
        $sheet->setCellValue('A4', '2. NO modifique los nombres de las cabeceras (Fila 1) ni elimine la fila de ayuda (Fila 2).');
        $sheet->setCellValue('A5', '3. Las fechas deben ingresarse estrictamente en formato YYYY-MM-DD (Ejemplo: 2026-01-15).');
        $sheet->setCellValue('A6', '4. Los valores monetarios deben ser numéricos simples, sin símbolos de moneda (Ej: 1500.00).');
        $sheet->setCellValue('A7', '5. Los campos marcados como (Opcional) en la fila de ayuda pueden dejarse en blanco.');
        $sheet->setCellValue('A8', '6. Guarde el archivo en formato de libro de Excel (.xlsx) antes de cargarlo al sistema.');

        $sheet->getColumnDimension('A')->setWidth(90);
    }

    /**
     * Construir hoja de instrucciones para el Libro Maestro
     */
    protected function buildMasterInstructionsContent($sheet): void
    {
        $sheet->setCellValue('A1', 'INSTRUCCIONES DEL LIBRO MAESTRO DE MIGRACIÓN HISTÓRICA');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1E40AF'));

        $sheet->setCellValue('A3', 'Este Libro Maestro contiene pestañas para cada módulo de la base de datos.');
        $sheet->setCellValue('A4', 'El sistema procesará automáticamente las pestañas respetando el orden de dependencias relacionales:');
        $sheet->setCellValue('A5', '   a. Clientes -> Registra los titulares de créditos y transacciones.');
        $sheet->setCellValue('A6', '   b. Créditos Prendarios -> Registra los préstamos asociándolos al cliente por DPI/NIT.');
        $sheet->setCellValue('A7', '   c. Prendas de Garantía -> Asocia los artículos empeñados a su número de crédito.');
        $sheet->setCellValue('A8', '   d. Historial de Pagos -> Registra abonos y cancelaciones históricas.');
        $sheet->setCellValue('A9', '   e. Compras e Inventario -> Registra compras directas de mercadería.');
        $sheet->setCellValue('A10', '   f. Ventas Históricas -> Registra salidas/ventas de inventario.');
        $sheet->setCellValue('A11', '   g. Nomenclatura Contable -> Plan maestro de cuentas.');
        $sheet->setCellValue('A12', '   h. Partidas Contables -> Asientos contables históricos.');
        $sheet->setCellValue('A14', 'REGLAS CLAVE:');
        $sheet->setCellValue('A15', '1. Llene los datos desde la FILA 3 en cada pestaña que desee migrar.');
        $sheet->setCellValue('A16', '2. Si no desea migrar una entidad, puede dejar esa pestaña vacía desde la fila 3.');
        $sheet->setCellValue('A17', '3. No cambie el nombre de las pestañas.');

        $sheet->getColumnDimension('A')->setWidth(95);
    }

    /**
     * Leer filas de una pestaña de un archivo Excel (.xlsx)
     */
    protected function readExcelSheet($sheet, array $expectedHeaders): array
    {
        $highestRow = $sheet->getHighestDataRow();
        $highestCol = $sheet->getHighestDataColumn();
        $highestColIndex = Coordinate::columnIndexFromString($highestCol);

        // Leer cabeceras (fila 1)
        $headers = [];
        for ($col = 1; $col <= $highestColIndex; $col++) {
            $val = $sheet->getCellByColumnAndRow($col, 1)->getValue();
            if ($val !== null && $val !== '') {
                $headers[] = trim((string)$val);
            }
        }

        // Fila de inicio de datos (normalmente fila 3)
        $dataStartRow = 3;
        $firstCellRow2 = $sheet->getCellByColumnAndRow(1, 2)->getValue();
        if ($firstCellRow2 !== null && !str_starts_with((string)$firstCellRow2, 'Ej:') && !str_starts_with((string)$firstCellRow2, 'Formato:') && !str_starts_with((string)$firstCellRow2, 'DPI')) {
            // Si la fila 2 contiene datos y no texto de ayuda, empezar desde fila 2
            $dataStartRow = 2;
        }

        $rows = [];
        for ($row = $dataStartRow; $row <= $highestRow; $row++) {
            $rowData = [];
            $isEmpty = true;
            for ($col = 1; $col <= count($headers); $col++) {
                $cellValue = $sheet->getCellByColumnAndRow($col, $row)->getValue();
                $strVal = $cellValue !== null ? trim((string)$cellValue) : '';
                $rowData[] = $strVal;
                if ($strVal !== '') {
                    $isEmpty = false;
                }
            }
            if (!$isEmpty) {
                $rows[] = array_combine($headers, $rowData);
            }
        }

        return [$headers, $rows];
    }

    /**
     * Procesar validación preliminar de un archivo Excel
     */
    public function validateImport(string $modelo, string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        if ($modelo === 'maestro') {
            return $this->validateMasterImport($spreadsheet);
        }

        if (!isset($this->templates[$modelo])) {
            throw new \Exception("Modelo no soportado: {$modelo}");
        }

        $sheet = $spreadsheet->getActiveSheet();
        [$headers, $rows] = $this->readExcelSheet($sheet, $this->templates[$modelo]);

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        // Validar cabeceras
        $expectedHeaders = $this->templates[$modelo];
        $diff = array_diff($expectedHeaders, $headers);
        if (!empty($diff)) {
            throw new \Exception("Cabeceras faltantes en el archivo Excel: " . implode(', ', $diff));
        }

        $errors = [];
        $preview = [];
        $maxPreview = 5;

        foreach ($rows as $index => $data) {
            $rowNum = $index + 3; // Considerando ayuda en fila 2
            $rowErrors = $this->validateRow($modelo, $data, $rowNum);

            if (!empty($rowErrors)) {
                $errors[] = [
                    'fila' => $rowNum,
                    'errores' => $rowErrors,
                    'data' => $data
                ];
            }

            if (count($preview) < $maxPreview) {
                $preview[] = $data;
            }
        }

        return [
            'total_filas' => count($rows),
            'errores_count' => count($errors),
            'errores_muestra' => array_slice($errors, 0, 50),
            'preview' => $preview,
            'valido' => empty($errors)
        ];
    }

    /**
     * Validar importación completa de Libro Maestro Multi-Hoja
     */
    protected function validateMasterImport($spreadsheet): array
    {
        $totalFilas = 0;
        $allErrors = [];
        $preview = [];
        $creditosRows = [];
        $prendasRows = [];
        $clientesRows = [];

        $sheetMapping = [
            'Clientes' => 'clientes',
            'Créditos Prendarios' => 'creditos',
            'Prendas de Garantía' => 'prendas',
            'Historial de Pagos' => 'pagos',
            'Compras e Inventario' => 'compras',
            'Apartados' => 'apartados',
            'Ventas Históricas' => 'ventas',
            'Nomenclatura Contable' => 'ctb_nomenclatura',
            'Partidas Contables' => 'ctb_diario',
        ];

        foreach ($sheetMapping as $sheetTitle => $modKey) {
            $sheet = $spreadsheet->getSheetByName($sheetTitle);
            if (!$sheet) continue;

            [$headers, $rows] = $this->readExcelSheet($sheet, $this->templates[$modKey]);
            $totalFilas += count($rows);

            if ($modKey === 'clientes') {
                $clientesRows = $rows;
            } elseif ($modKey === 'creditos') {
                $creditosRows = $rows;
            } elseif ($modKey === 'prendas') {
                $prendasRows = $rows;
            }

            foreach ($rows as $index => $data) {
                $rowNum = $index + 3;
                $rowErrors = $this->validateRow($modKey, $data, $rowNum);

                if (!empty($rowErrors)) {
                    $allErrors[] = [
                        'fila' => "[{$sheetTitle}] Fila {$rowNum}",
                        'errores' => $rowErrors,
                        'data' => $data
                    ];
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $cuadrePrevio = $this->cuadreDesdeFilasExcel($clientesRows, $creditosRows, $prendasRows);

        return [
            'total_filas' => $totalFilas,
            'errores_count' => count($allErrors),
            'errores_muestra' => array_slice($allErrors, 0, 50),
            'preview' => $preview,
            'valido' => empty($allErrors),
            'cuadre_previo' => $cuadrePrevio,
        ];
    }

    /**
     * Cuadre previo (antes de importar) desde filas del Libro Maestro.
     */
    protected function cuadreDesdeFilasExcel(array $clientes, array $creditos, array $prendas): array
    {
        $sumCredito = 0.0;
        foreach ($creditos as $c) {
            $sumCredito += (float) ($c['monto_aprobado'] ?? $c['monto_solicitado'] ?? 0);
        }

        $sumPrestamoPrendas = 0.0;
        $sumAvaluo = 0.0;
        foreach ($prendas as $p) {
            $sumAvaluo += (float) ($p['valor_tasacion'] ?? 0);
            if (!empty($p['valor_prestamo'])) {
                $sumPrestamoPrendas += (float) $p['valor_prestamo'];
            } elseif (!empty($p['observaciones']) && preg_match('/prestamo=([0-9.]+)/i', (string) $p['observaciones'], $m)) {
                $sumPrestamoPrendas += (float) $m[1];
            }
        }

        $sumCredito = round($sumCredito, 2);
        $sumPrestamoPrendas = round($sumPrestamoPrendas, 2);
        $delta = round($sumCredito - $sumPrestamoPrendas, 2);

        return [
            'n_clientes' => count($clientes),
            'n_creditos' => count($creditos),
            'n_prendas' => count($prendas),
            'sum_desembolsado' => $sumCredito,
            'sum_valor_prestamo_prendas' => $sumPrestamoPrendas,
            'sum_avaluo' => round($sumAvaluo, 2),
            'delta' => $delta,
            'cuadra' => abs($delta) < 0.05 || count($prendas) === 0,
            'control_esperado' => [
                'clientes' => 89,
                'creditos' => 181,
                'prendas' => 250,
                'prestamo' => 238881.52,
            ],
        ];
    }

    /**
     * Genera CSV de cuadre de un lote (para descarga).
     */
    public function generarCsvCuadre(MigracionDatosLog $log): string
    {
        $cuadre = $log->resumen['cuadre'] ?? [];
        $lines = [];
        $lines[] = 'campo,valor';
        $lines[] = 'lote_id,' . $log->id;
        $lines[] = 'codigo_lote,' . ($log->codigo_lote ?? '');
        $lines[] = 'estado,' . $log->estado;
        $lines[] = 'fecha,' . ($log->fecha_fin ?? $log->created_at);
        foreach ([
            'n_clientes', 'n_creditos', 'n_prendas',
            'sum_desembolsado', 'sum_valor_prestamo_prendas', 'delta', 'cuadra',
        ] as $k) {
            if (array_key_exists($k, $cuadre)) {
                $v = $cuadre[$k];
                if (is_bool($v)) {
                    $v = $v ? 'true' : 'false';
                }
                $lines[] = $k . ',' . $v;
            }
        }
        $lines[] = 'todo_ok,' . ((!empty($cuadre['cuadra'])) ? 'true' : 'false');

        return implode("\n", $lines) . "\n";
    }

    /**
     * IDs creados/actualizados del lote actual (para rollback).
     * @var array{clientes_created:int[],clientes_updated:int[],creditos_created:int[],creditos_updated:int[],prendas_created:int[],compras_created:int[],ventas_created:int[],pagos_created:int[]}
     */
    protected array $loteIds = [];

    protected function resetLoteIds(): void
    {
        $this->loteIds = [
            'clientes_created' => [],
            'clientes_updated' => [],
            'creditos_created' => [],
            'creditos_updated' => [],
            'prendas_created' => [],
            'compras_created' => [],
            'ventas_created' => [],
            'pagos_created' => [],
        ];
    }

    /**
     * Ejecutar la importación final dentro de una transacción.
     * Si hay 1 error → rollback total de la transacción.
     * Si cuadra y luego quieres deshacer → revertirLote().
     */
    public function executeImport(string $modelo, string $filePath, int $userId): MigracionDatosLog
    {
        $this->resetLoteIds();

        $log = MigracionDatosLog::create([
            'codigo_lote' => uniqid('MIG_'),
            'usuario_id' => $userId,
            'tabla_destino' => $modelo,
            'archivo_original' => basename($filePath),
            'estado' => 'importando',
            'fecha_inicio' => now(),
            'archivo_ruta' => $filePath,
        ]);

        // Evitar inundar auditoría en carga masiva.
        // Los pagos, compras y ventas históricos no deben fabricar pólizas nuevas.
        Cliente::$auditarDeshabilitado = true;
        Prenda::$auditarDeshabilitado = true;
        ContabilidadAutomaticaService::$registrarOperaciones = false;

        // Asegurar sucursal/categorías mínimas antes de importar (CrediPrendas limpia)
        $this->asegurarCatalogosMigracion($userId);

        DB::beginTransaction();

        try {
            $spreadsheet = IOFactory::load($filePath);
            $inserted = 0;
            $errors = [];
            $totalRows = 0;

            if ($modelo === 'maestro') {
                $orderedSheets = [
                    'Clientes' => 'clientes',
                    'Créditos Prendarios' => 'creditos',
                    'Prendas de Garantía' => 'prendas',
                    'Historial de Pagos' => 'pagos',
                    'Compras e Inventario' => 'compras',
                    'Apartados' => 'apartados',
                    'Ventas Históricas' => 'ventas',
                    'Nomenclatura Contable' => 'ctb_nomenclatura',
                    'Partidas Contables' => 'ctb_diario',
                ];

                foreach ($orderedSheets as $sheetTitle => $modKey) {
                    $sheet = $spreadsheet->getSheetByName($sheetTitle);
                    if (!$sheet) {
                        continue;
                    }

                    [$headers, $rows] = $this->readExcelSheet($sheet, $this->templates[$modKey]);
                    $rowNum = 0;

                    foreach ($rows as $data) {
                        $rowNum++;
                        $totalRows++;
                        try {
                            $this->importRow($modKey, $data, $userId);
                            $inserted++;
                        } catch (\Exception $e) {
                            $errors[] = "[{$sheetTitle}] Fila " . ($rowNum + 2) . ': ' . $e->getMessage();
                        }
                    }
                }
            } else {
                $sheet = $spreadsheet->getActiveSheet();
                [$headers, $rows] = $this->readExcelSheet($sheet, $this->templates[$modelo]);

                $rowNum = 0;
                foreach ($rows as $data) {
                    $rowNum++;
                    $totalRows++;
                    try {
                        $this->importRow($modelo, $data, $userId);
                        $inserted++;
                    } catch (\Exception $e) {
                        $errors[] = 'Fila ' . ($rowNum + 2) . ': ' . $e->getMessage();
                    }
                }
            }

            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);

            if (!empty($errors)) {
                DB::rollBack();
                $muestra = array_slice($errors, 0, 8);
                $unicos = array_values(array_unique(array_map(function ($e) {
                    // Quitar prefijo de fila para agrupar causa raíz
                    return preg_replace('/^\[.*?\]\s*Fila\s*\d+:\s*/u', '', $e) ?? $e;
                }, $errors)));
                $log->update([
                    'estado' => 'error',
                    'fecha_fin' => now(),
                    'errores' => array_slice($errors, 0, 100),
                    'total_filas' => $totalRows,
                    'filas_con_error' => count($errors),
                    'observaciones' => 'Rollback automático: la importación no se aplicó. Causas: '
                        . implode(' | ', array_slice($unicos, 0, 5)),
                ]);
                throw new \Exception(
                    'La importación falló con ' . count($errors) . ' errores. Se revirtieron todos los cambios. '
                    . 'Causas frecuentes: ' . implode(' · ', array_slice($unicos, 0, 3))
                    . ' | Ejemplos: ' . implode(' || ', $muestra)
                );
            }

            $cuadre = $this->cuadreLote();

            DB::commit();

            $log->update([
                'estado' => 'completado',
                'fecha_fin' => now(),
                'filas_insertadas' => $inserted,
                'total_filas' => $totalRows,
                'resumen' => [
                    'mensaje' => "Se importaron exitosamente {$inserted} registros.",
                    'ids' => $this->loteIds,
                    'cuadre' => $cuadre,
                    'puede_revertirse' => true,
                ],
            ]);

            return $log->fresh();
        } catch (\Exception $e) {
            DB::rollBack();

            $log->update([
                'estado' => 'error',
                'fecha_fin' => now(),
                'observaciones' => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            Cliente::$auditarDeshabilitado = false;
            Prenda::$auditarDeshabilitado = false;
            ContabilidadAutomaticaService::$registrarOperaciones = true;
        }
    }

    /**
     * Cuadre rápido del lote recién importado (créditos MIG vs prendas).
     */
    protected function cuadreLote(): array
    {
        $creditoIds = array_values(array_unique(array_merge(
            $this->loteIds['creditos_created'],
            $this->loteIds['creditos_updated']
        )));
        $prendaIds = $this->loteIds['prendas_created'];

        $sumCredito = $creditoIds
            ? (float) CreditoPrendario::whereIn('id', $creditoIds)->sum('monto_desembolsado')
            : 0.0;
        $sumPrendas = $prendaIds
            ? (float) Prenda::whereIn('id', $prendaIds)->sum('valor_prestamo')
            : 0.0;

        return [
            'n_clientes' => count($this->loteIds['clientes_created']) + count($this->loteIds['clientes_updated']),
            'n_creditos' => count($creditoIds),
            'n_prendas' => count($prendaIds),
            'sum_desembolsado' => round($sumCredito, 2),
            'sum_valor_prestamo_prendas' => round($sumPrendas, 2),
            'delta' => round($sumCredito - $sumPrendas, 2),
            'cuadra' => abs($sumCredito - $sumPrendas) < 0.05 || count($prendaIds) === 0,
        ];
    }

    /**
     * Revertir un lote completado (borra prendas/créditos/clientes creados por esa migración).
     */
    public function revertirLote(MigracionDatosLog $log): MigracionDatosLog
    {
        if (!$log->puedeRevertirse()) {
            throw new \Exception('Este lote no se puede revertir (estado: ' . $log->estado . ').');
        }

        $ids = $log->resumen['ids'] ?? null;
        if (!$ids || !is_array($ids)) {
            throw new \Exception('El lote no tiene IDs rastreados para revertir. Solo lotes nuevos soportan rollback.');
        }

        Cliente::$auditarDeshabilitado = true;
        Prenda::$auditarDeshabilitado = true;

        DB::beginTransaction();
        try {
            $borrados = [
                'prendas' => 0,
                'creditos' => 0,
                'clientes' => 0,
                'compras' => 0,
                'ventas' => 0,
                'pagos' => 0,
            ];

            // Orden inverso a la carga
            if (!empty($ids['prendas_created'])) {
                $borrados['prendas'] = Prenda::withTrashed()
                    ->whereIn('id', $ids['prendas_created'])
                    ->forceDelete();
            }

            if (!empty($ids['pagos_created']) && class_exists(CreditoMovimiento::class)) {
                $borrados['pagos'] = CreditoMovimiento::withTrashed()
                    ->whereIn('id', $ids['pagos_created'])
                    ->forceDelete();
            }

            if (!empty($ids['creditos_created'])) {
                // Solo créditos creados por el lote (no los que solo se actualizaron)
                $borrados['creditos'] = CreditoPrendario::withTrashed()
                    ->whereIn('id', $ids['creditos_created'])
                    ->forceDelete();
            }

            if (!empty($ids['compras_created'])) {
                $borrados['compras'] = Compra::query()->whereIn('id', $ids['compras_created'])->delete();
            }

            if (!empty($ids['ventas_created'])) {
                $borrados['ventas'] = Venta::query()->whereIn('id', $ids['ventas_created'])->delete();
            }

            if (!empty($ids['clientes_created'])) {
                // Borrar cliente solo si ya no tiene créditos
                foreach ($ids['clientes_created'] as $clienteId) {
                    $tieneCreditos = CreditoPrendario::withTrashed()
                        ->where('cliente_id', $clienteId)
                        ->exists();
                    if (!$tieneCreditos) {
                        Cliente::withTrashed()->where('id', $clienteId)->forceDelete();
                        $borrados['clientes']++;
                    }
                }
            }

            DB::commit();

            $resumen = $log->resumen ?? [];
            $resumen['revertido'] = [
                'en' => now()->toIso8601String(),
                'borrados' => $borrados,
            ];
            $resumen['puede_revertirse'] = false;

            $log->update([
                'estado' => 'revertido',
                'fecha_fin' => now(),
                'resumen' => $resumen,
                'observaciones' => 'Lote revertido manualmente. Borrados: ' . json_encode($borrados),
            ]);

            return $log->fresh();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            Cliente::$auditarDeshabilitado = false;
            Prenda::$auditarDeshabilitado = false;
        }
    }

    /**
     * Garantiza que exista al menos una sucursal y categorías básicas para la migración.
     */
    protected function asegurarCatalogosMigracion(int $userId): void
    {
        // Crear DEMO-001 (o primera del usuario) si no hay sucursales
        if (Sucursal::count() === 0) {
            $this->resolverSucursal('DEMO-001', $userId);
        }

        $basicas = [
            ['codigo' => 'CAT-001', 'nombre' => 'Joyería'],
            ['codigo' => 'CAT-002', 'nombre' => 'Electrónica'],
            ['codigo' => 'CAT-003', 'nombre' => 'Herramientas'],
            ['codigo' => 'CAT-004', 'nombre' => 'Electrodomésticos'],
            ['codigo' => 'CAT-005', 'nombre' => 'Vehículos'],
            ['codigo' => 'CAT-012', 'nombre' => 'Otros'],
        ];

        if (CategoriaProducto::count() === 0) {
            foreach ($basicas as $c) {
                CategoriaProducto::firstOrCreate(
                    ['codigo' => $c['codigo']],
                    [
                        'nombre' => $c['nombre'],
                        'descripcion' => 'Creada automáticamente por Migración',
                        'activa' => true,
                    ]
                );
            }
            Log::warning('Migración: se crearon categorías de producto básicas (catálogo vacío).');
        }
    }

    /**
     * Resuelve sucursal por código.
     * Orden: exacta → case-insensitive → restaurar soft-deleted → sucursal del usuario
     * → primera activa → CREAR automáticamente el código de la plantilla.
     */
    protected function resolverSucursal(string $codigo, int $userId): Sucursal
    {
        $codigo = trim($codigo);
        if ($codigo === '') {
            $codigo = 'MIG-001';
        }
        // Limitar a 20 chars (columna codigo)
        $codigo = mb_substr($codigo, 0, 20);

        $sucursal = Sucursal::where('codigo', $codigo)->first();
        if ($sucursal) {
            return $sucursal;
        }

        $sucursal = Sucursal::whereRaw('LOWER(codigo) = ?', [mb_strtolower($codigo)])->first();
        if ($sucursal) {
            return $sucursal;
        }

        // Soft-deleted con el mismo código → restaurar
        $trashed = Sucursal::withTrashed()->where('codigo', $codigo)->first();
        if ($trashed) {
            $trashed->restore();
            if (Schema::hasColumn('sucursales', 'activa')) {
                $trashed->activa = true;
                $trashed->save();
            }
            Log::warning("Migración: sucursal '{$codigo}' estaba eliminada; restaurada.");
            return $trashed->fresh();
        }

        $user = User::find($userId);
        if ($user && $user->sucursal_id) {
            $sucursal = Sucursal::find($user->sucursal_id);
            if ($sucursal) {
                Log::warning("Migración: sucursal '{$codigo}' no existe; usando sucursal del usuario {$sucursal->codigo}");
                return $sucursal;
            }
        }

        $sucursal = Sucursal::query()
            ->when(Schema::hasColumn('sucursales', 'activa'), fn ($q) => $q->where('activa', true))
            ->orderBy('id')
            ->first()
            ?? Sucursal::orderBy('id')->first();

        if ($sucursal) {
            Log::warning("Migración: sucursal '{$codigo}' no existe; usando fallback {$sucursal->codigo} (id {$sucursal->id})");
            return $sucursal;
        }

        // No hay ninguna sucursal en la BD → crear la del Excel (ej. DEMO-001)
        Sucursal::$auditarDeshabilitado = true;
        try {
            $sucursal = Sucursal::create([
                'codigo' => $codigo,
                'nombre' => 'Sucursal Migración ' . $codigo,
                'direccion' => 'Creada automáticamente por Migración de Datos',
                'ciudad' => 'Guatemala',
                'departamento' => 'Guatemala',
                'pais' => 'Guatemala',
                'activa' => true,
                'descripcion' => 'Alta automática durante importación histórica',
            ]);
        } finally {
            Sucursal::$auditarDeshabilitado = false;
        }

        Log::warning("Migración: se creó sucursal automática '{$codigo}' (id {$sucursal->id}) porque no había sucursales.");
        return $sucursal;
    }

    protected function resolverCategoriaProducto(?string $nombreOCodigo): int
    {
        $raw = trim((string) $nombreOCodigo);
        if ($raw === '') {
            $id = CategoriaProducto::where('codigo', 'CAT-012')->value('id')
                ?? CategoriaProducto::orderBy('id')->value('id');
            if (!$id) {
                throw new \Exception('No hay categorías de producto en el sistema.');
            }
            return (int) $id;
        }

        $cat = CategoriaProducto::where(function ($q) use ($raw) {
            $q->where('codigo', $raw)
                ->orWhere('nombre', $raw)
                ->orWhere('nombre', 'like', '%' . $raw . '%');
        })->first();

        if (!$cat) {
            // Normalizar acentos / mojibake
            $key = mb_strtolower($raw);
            $keyAscii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key) ?: $key;
            $keyAscii = preg_replace('/[^a-z]/', '', mb_strtolower($keyAscii)) ?? $keyAscii;
            $map = [
                'joyeria' => 'CAT-001', 'alhajas' => 'CAT-001',
                'electronica' => 'CAT-002', 'varios' => 'CAT-002',
                'vehiculos' => 'CAT-005', 'auto' => 'CAT-005', 'moto' => 'CAT-005',
                'herramientas' => 'CAT-003',
                'electrodomesticos' => 'CAT-004',
            ];
            // También claves con tilde por si el runtime las conserva
            $mapUtf = [
                'joyería' => 'CAT-001', 'electrónica' => 'CAT-002', 'vehículos' => 'CAT-005',
            ];
            $codigo = $map[$keyAscii] ?? $mapUtf[$key] ?? null;
            if ($codigo) {
                $cat = CategoriaProducto::where('codigo', $codigo)->first();
            }
        }

        if (!$cat) {
            $cat = CategoriaProducto::where('codigo', 'CAT-012')->first()
                ?? CategoriaProducto::orderBy('id')->first();
        }

        if (!$cat) {
            throw new \Exception("Categoría no encontrada: {$raw}");
        }

        return (int) $cat->id;
    }

    protected function mapCondicion(?string $raw): string
    {
        $k = mb_strtolower(trim((string) $raw));
        return match (true) {
            str_contains($k, 'excelente') => 'excelente',
            str_contains($k, 'muy') => 'muy_buena',
            str_contains($k, 'regular') => 'regular',
            str_contains($k, 'mala') || str_contains($k, 'malo') => 'mala',
            default => 'buena',
        };
    }

    protected function mapEstadoCredito(?string $raw): string
    {
        $k = mb_strtolower(trim((string) $raw));
        return match ($k) {
            'vencido' => 'vencido',
            'en_mora' => 'en_mora',
            'pagado' => 'pagado',
            'cancelado' => 'cancelado',
            default => 'vigente',
        };
    }

    protected function generarCodigoPrenda(string $numeroCredito): string
    {
        $base = 'MIG-' . preg_replace('/[^A-Za-z0-9\-]/', '', $numeroCredito) . '-' . substr(uniqid(), -6);
        $codigo = $base;
        $i = 0;
        while (Prenda::withTrashed()->where('codigo_prenda', $codigo)->exists()) {
            $i++;
            $codigo = $base . '-' . $i;
        }
        return $codigo;
    }

    /**
     * Validar una fila según el modelo
     */
    protected function validateRow(string $modelo, array $data, int $rowNum): array
    {
        // Normalizar celdas vacías de Excel a null para compatibilidad con reglas nullable
        $data = array_map(function ($val) {
            return is_string($val) && trim($val) === '' ? null : $val;
        }, $data);

        $rules = [];

        switch ($modelo) {
            case 'clientes':
                $rules = [
                    'dpi' => 'required|string|max:20',
                    'nombres' => 'required|string|max:100',
                    'apellidos' => 'required|string|max:100',
                    'telefono' => 'required|string|max:20',
                    'estado_civil' => 'nullable|in:soltero,casado,divorciado,viudo',
                ];
                break;

            case 'creditos':
                $rules = [
                    'numero_credito' => 'required|string|max:50',
                    'cliente_documento' => 'required|string',
                    'sucursal_codigo' => 'required|string',
                    'monto_solicitado' => 'required|numeric|min:0',
                    'fecha_solicitud' => 'required|date_format:Y-m-d',
                    'estado' => 'required|in:vigente,cancelado,pagado,en_mora,vencido',
                ];
                break;

            case 'prendas':
                $rules = [
                    'numero_credito' => 'required|string',
                    'descripcion' => 'required|string|max:255',
                    'valor_tasacion' => 'required|numeric|min:0',
                ];
                break;

            case 'pagos':
                $rules = [
                    'numero_credito' => 'required|string',
                    'numero_recibo' => 'required|string',
                    'fecha_pago' => 'required|date_format:Y-m-d',
                    'monto_total' => 'required|numeric|min:0',
                    'forma_pago' => 'required|in:efectivo,transferencia,deposito,cheque',
                ];
                break;

            case 'compras':
                $rules = [
                    'codigo_compra' => 'required|string',
                    'cliente_nombre' => 'required|string',
                    'sucursal_codigo' => 'required|string',
                    'fecha_compra' => 'required|date_format:Y-m-d',
                    'descripcion' => 'required|string',
                    'monto_pagado' => 'required|numeric|min:0',
                ];
                break;

            case 'apartados':
                $rules = [
                    'folio' => 'required|string',
                    'cliente_nombre' => 'required|string',
                    'fecha_apartado' => 'required|date_format:Y-m-d',
                    'precio_venta' => 'required|numeric|min:0',
                ];
                break;

            case 'ventas':
                $rules = [
                    'numero_factura' => 'required|string',
                    'sucursal_codigo' => 'required|string',
                    'fecha_venta' => 'required|date_format:Y-m-d',
                    'total_final' => 'required|numeric|min:0',
                    'forma_pago' => 'required|string',
                ];
                break;

            case 'ctb_nomenclatura':
                $rules = [
                    'codigo_cuenta' => 'required|string',
                    'nombre_cuenta' => 'required|string',
                    'tipo' => 'required|in:activo,pasivo,capital,ingreso,gasto',
                    'naturaleza' => 'required|in:deudora,acreedora',
                    'nivel' => 'required|integer|min:1|max:5',
                    'acepta_movimientos' => 'required|in:0,1',
                ];
                break;

            case 'ctb_diario':
                $rules = [
                    'numero_comprobante' => 'required|string',
                    'fecha_contabilizacion' => 'required|date_format:Y-m-d',
                    'codigo_cuenta' => 'required|string',
                    'monto_debe' => 'required|numeric|min:0',
                    'monto_haber' => 'required|numeric|min:0',
                    'sucursal_codigo' => 'required|string',
                ];
                break;
        }

        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            return $validator->errors()->all();
        }

        return [];
    }

    /**
     * Importar una fila para un modelo específico (esquema DigiPrenda actual).
     */
    protected function importRow(string $modelo, array $data, int $userId): void
    {
        switch ($modelo) {
            case 'clientes':
                $dpi = trim((string) $data['dpi']);
                $nombres = trim((string) $data['nombres']);
                $apellidos = trim((string) $data['apellidos']);
                $tel1 = !empty($data['telefono']) ? trim((string) $data['telefono']) : '00000000';
                $tel2 = !empty($data['telefono_secundario']) ? trim((string) $data['telefono_secundario']) : null;

                $clienteExistente = $this->buscarClienteExistente($dpi, $nombres . ' ' . $apellidos, $tel1);
                $existia = (bool) $clienteExistente;

                $payloadCliente = [
                    'dpi' => $clienteExistente?->dpi ?: $dpi,
                    'nit' => !empty($data['nit']) ? trim((string) $data['nit']) : ($clienteExistente?->nit ?? null),
                    'nombres' => $nombres,
                    'apellidos' => $apellidos,
                    'telefono' => $tel1 !== '00000000' ? $tel1 : ($clienteExistente?->telefono ?? '00000000'),
                    'telefono_secundario' => $tel2 ?: ($clienteExistente?->telefono_secundario ?? null),
                    'email' => !empty($data['email']) ? trim((string) $data['email']) : ($clienteExistente?->email ?? null),
                    'direccion' => !empty($data['direccion']) ? trim((string) $data['direccion']) : ($clienteExistente?->direccion ?? 'Ciudad'),
                    'municipio' => !empty($data['municipio']) ? trim((string) $data['municipio']) : ($clienteExistente?->municipio ?? null),
                    'estado_civil' => !empty($data['estado_civil']) ? strtolower(trim((string) $data['estado_civil'])) : ($clienteExistente?->estado_civil ?? 'soltero'),
                    'profesion' => !empty($data['profesion']) ? trim((string) $data['profesion']) : ($clienteExistente?->profesion ?? null),
                    'fecha_nacimiento' => !empty($data['fecha_nacimiento']) ? trim((string) $data['fecha_nacimiento']) : ($clienteExistente?->fecha_nacimiento ?? '1990-01-01'),
                    'genero' => !empty($data['genero']) ? trim((string) $data['genero']) : ($clienteExistente?->genero ?? 'otro'),
                    'estado' => 'activo',
                    'tipo_cliente' => 'regular',
                    'eliminado' => false,
                    'notas' => 'Importado por Migración de Datos Históricos',
                ];

                if ($clienteExistente) {
                    $clienteExistente->update($payloadCliente);
                    $cliente = $clienteExistente;
                } else {
                    $cliente = Cliente::create($payloadCliente);
                }
                if ($dpi !== '') {
                    $this->clientesDocumentoMap[$dpi] = (int) $cliente->id;
                }
                if (!empty($cliente->dpi)) {
                    $this->clientesDocumentoMap[trim((string) $cliente->dpi)] = (int) $cliente->id;
                }
                $this->loteIds[$existia ? 'clientes_updated' : 'clientes_created'][] = (int) $cliente->id;
                break;

            case 'creditos':
                $doc = trim((string) $data['cliente_documento']);
                $cliente = $this->buscarClienteExistente(
                    $doc,
                    !empty($data['cliente_nombre']) ? (string) $data['cliente_nombre'] : null,
                    !empty($data['telefono']) ? (string) $data['telefono'] : null
                );
                if (!$cliente) {
                    throw new \Exception("Cliente no encontrado con documento: {$doc}");
                }

                $sucursal = $this->resolverSucursal((string) ($data['sucursal_codigo'] ?? ''), $userId);

                $analista = !empty($data['analista_username'])
                    ? User::where('username', trim($data['analista_username']))->first()
                    : null;

                $numero = trim((string) $data['numero_credito']);
                $existia = CreditoPrendario::where('numero_credito', $numero)->exists();
                $monto = (float) ($data['monto_aprobado'] ?? $data['monto_solicitado'] ?? 0);
                $estado = $this->mapEstadoCredito($data['estado'] ?? 'vigente');

                $credito = CreditoPrendario::updateOrCreate(
                    ['numero_credito' => $numero],
                    [
                        'cliente_id' => $cliente->id,
                        'sucursal_id' => $sucursal->id,
                        'analista_id' => $analista ? $analista->id : $userId,
                        'cajero_id' => $userId,
                        'fecha_solicitud' => $data['fecha_solicitud'],
                        'fecha_aprobacion' => $data['fecha_aprobacion'] ?? $data['fecha_solicitud'],
                        'fecha_desembolso' => $data['fecha_desembolso'] ?? $data['fecha_solicitud'],
                        'fecha_vencimiento' => $data['fecha_vencimiento'] ?? null,
                        'monto_solicitado' => (float) ($data['monto_solicitado'] ?? 0),
                        'monto_aprobado' => $monto,
                        'monto_desembolsado' => $monto,
                        'capital_pendiente' => $monto,
                        'capital_pagado' => 0,
                        'valor_tasacion' => (float) ($data['valor_tasacion'] ?? 0),
                        'tasa_interes' => (float) ($data['tasa_interes'] ?? 0),
                        'tasa_mora' => (float) ($data['tasa_mora'] ?? 0),
                        'tipo_mora' => !empty($data['tipo_mora']) ? trim((string) $data['tipo_mora']) : 'porcentaje',
                        'plazo_dias' => (int) ($data['plazo_dias'] ?? 30),
                        'numero_cuotas' => max(1, (int) ($data['numero_cuotas'] ?? 1)),
                        'tipo_interes' => !empty($data['tipo_interes']) ? strtolower(trim((string) $data['tipo_interes'])) : 'mensual',
                        'metodo_calculo' => 'flat',
                        'estado' => $estado,
                        'numero_contrato' => $numero,
                        'observaciones' => $data['observaciones'] ?? null,
                        'calificacion' => 'A',
                        'forma_desembolso' => 'efectivo',
                        'permite_refrendo' => true,
                        'afecta_interes_mensual' => true,
                        'permite_pago_capital_diferente' => true,
                        'requiere_renovacion' => false,
                    ]
                );
                $this->loteIds[$existia ? 'creditos_updated' : 'creditos_created'][] = (int) $credito->id;

                // Generar plan de pagos por cuotas (ej. 4 cuotas semanales) si aún no tiene cuotas
                if ($credito->planPagos()->count() === 0 && $credito->numero_cuotas >= 1) {
                    $numCuotas = (int) $credito->numero_cuotas;
                    $diasPaso = match ($credito->tipo_interes) {
                        'diario' => 1,
                        'semanal' => 7,
                        'catorcenal' => 14,
                        'quincenal' => 15,
                        'cada_28_dias' => 28,
                        default => 30,
                    };
                    $fechaBase = Carbon::parse($credito->fecha_desembolso ?? $credito->fecha_solicitud);
                    $capitalCuota = round($monto / $numCuotas, 2);
                    $interesCuota = round($monto * ((float) $credito->tasa_interes / 100), 2);
                    $saldoRestante = $monto;

                    for ($q = 1; $q <= $numCuotas; $q++) {
                        $cap = ($q === $numCuotas) ? round($saldoRestante, 2) : $capitalCuota;
                        $saldoRestante = max(0, round($saldoRestante - $cap, 2));
                        $vencCuota = ($q === $numCuotas && $credito->fecha_vencimiento)
                            ? Carbon::parse($credito->fecha_vencimiento)
                            : $fechaBase->copy()->addDays($diasPaso * $q);
                        $montoCuota = round($cap + $interesCuota, 2);

                        CreditoPlanPago::create([
                            'credito_prendario_id' => $credito->id,
                            'numero_cuota' => $q,
                            'fecha_vencimiento' => $vencCuota->toDateString(),
                            'estado' => $vencCuota->isPast() ? 'vencida' : 'pendiente',
                            'capital_proyectado' => $cap,
                            'interes_proyectado' => $interesCuota,
                            'mora_proyectada' => 0,
                            'otros_cargos_proyectados' => 0,
                            'monto_cuota_proyectado' => $montoCuota,
                            'capital_pagado' => 0,
                            'interes_pagado' => 0,
                            'mora_pagada' => 0,
                            'otros_cargos_pagados' => 0,
                            'monto_total_pagado' => 0,
                            'capital_pendiente' => $cap,
                            'interes_pendiente' => $interesCuota,
                            'mora_pendiente' => 0,
                            'otros_cargos_pendientes' => 0,
                            'monto_pendiente' => $montoCuota,
                            'saldo_capital_credito' => $saldoRestante,
                            'tasa_mora_aplicada' => (float) $credito->tasa_mora,
                        ]);
                    }
                }
                break;

            case 'prendas':
                $numCredito = trim((string) $data['numero_credito']);
                $credito = CreditoPrendario::where('numero_credito', $numCredito)->first();
                if (!$credito) {
                    throw new \Exception("Crédito no encontrado con número: {$numCredito}");
                }

                $valorTasacion = (float) ($data['valor_tasacion'] ?? 0);
                $valorPrestamo = 0.0;
                if (!empty($data['valor_prestamo'])) {
                    $valorPrestamo = (float) $data['valor_prestamo'];
                } elseif (!empty($data['observaciones']) && preg_match('/prestamo=([0-9.]+)/i', (string) $data['observaciones'], $m)) {
                    $valorPrestamo = (float) $m[1];
                }

                $prenda = Prenda::create([
                    'credito_prendario_id' => $credito->id,
                    'categoria_producto_id' => $this->resolverCategoriaProducto($data['categoria'] ?? null),
                    'sucursal_id' => $credito->sucursal_id,
                    'tipo_ingreso' => 'empeño',
                    'codigo_prenda' => $this->generarCodigoPrenda($numCredito),
                    'descripcion' => mb_substr(trim((string) ($data['descripcion'] ?? 'PRENDA MIG')), 0, 500),
                    'marca' => !empty($data['marca']) ? trim($data['marca']) : null,
                    'modelo' => !empty($data['modelo']) ? trim($data['modelo']) : null,
                    'serie' => !empty($data['serie']) ? trim($data['serie']) : null,
                    'condicion' => $this->mapCondicion($data['estado_conservacion'] ?? null),
                    'valor_estimado_cliente' => $valorTasacion,
                    'valor_tasacion' => $valorTasacion,
                    'valor_prestamo' => $valorPrestamo,
                    'estado' => 'en_custodia',
                    'fecha_ingreso' => now()->toDateString(),
                    'observaciones' => $data['observaciones'] ?? 'Migración histórica',
                ]);
                $this->loteIds['prendas_created'][] = (int) $prenda->id;
                break;

            case 'pagos':
                $numCredito = trim((string) $data['numero_credito']);
                $credito = CreditoPrendario::where('numero_credito', $numCredito)->first();
                if (!$credito) {
                    throw new \Exception("Crédito no encontrado para el pago: {$numCredito}");
                }

                $mov = CreditoMovimiento::create([
                    'credito_prendario_id' => $credito->id,
                    'usuario_id' => $userId,
                    'sucursal_id' => $credito->sucursal_id,
                    'numero_movimiento' => uniqid('MOV_'),
                    'numero_recibo' => trim((string) $data['numero_recibo']),
                    'tipo_movimiento' => 'pago',
                    'fecha_movimiento' => $data['fecha_pago'],
                    'fecha_registro' => now(),
                    'monto_total' => $data['monto_total'],
                    'capital' => $data['capital'] ?? 0,
                    'interes' => $data['interes'] ?? 0,
                    'mora' => $data['mora'] ?? 0,
                    'forma_pago' => $data['forma_pago'] ?? 'efectivo',
                    'estado' => 'activo',
                    'observaciones' => $data['observaciones'] ?? 'Migración histórica de pago',
                ]);
                $this->loteIds['pagos_created'][] = (int) $mov->id;

                $capitalAbonado = (float) ($data['capital'] ?? 0);
                if ($capitalAbonado > 0) {
                    $credito->capital_pendiente = max(0, (float) $credito->capital_pendiente - $capitalAbonado);
                    $credito->capital_pagado = ((float) ($credito->capital_pagado ?? 0)) + $capitalAbonado;
                    if ((float) $credito->capital_pendiente == 0.0) {
                        $credito->estado = 'pagado';
                    }
                    $credito->save();
                }
                break;

            case 'compras':
                $sucursal = $this->resolverSucursal((string) ($data['sucursal_codigo'] ?? ''), $userId);

                $doc = trim((string) ($data['cliente_documento'] ?? ''));
                $cliente = $this->buscarClienteExistente(
                    $doc,
                    !empty($data['cliente_nombre']) ? (string) $data['cliente_nombre'] : null,
                    !empty($data['telefono']) ? (string) $data['telefono'] : null
                );

                $categoriaId = $this->resolverCategoriaProducto($data['categoria_nombre'] ?? null);
                $codigoCompra = trim((string) $data['codigo_compra']);

                $compra = Compra::updateOrCreate(
                    ['codigo_compra' => $codigoCompra],
                    [
                        'cliente_id' => $cliente?->id,
                        'categoria_producto_id' => $categoriaId,
                        'sucursal_id' => $sucursal->id,
                        'usuario_id' => $userId,
                        'cliente_nombre' => $data['cliente_nombre'],
                        'cliente_documento' => $doc,
                        'categoria_nombre' => $data['categoria_nombre'] ?? 'General',
                        'descripcion' => $data['descripcion'],
                        'marca' => $data['marca'] ?? null,
                        'modelo' => $data['modelo'] ?? null,
                        'serie' => $data['serie'] ?? null,
                        'valor_tasacion' => $data['valor_tasacion'] ?? 0,
                        'monto_pagado' => $data['monto_pagado'] ?? 0,
                        'precio_venta_sugerido' => $data['precio_venta_sugerido'] ?? 0,
                        'fecha_compra' => $data['fecha_compra'],
                        'estado' => 'activa',
                        'observaciones' => $data['observaciones'] ?? null,
                    ]
                );
                $this->loteIds['compras_created'][] = (int) $compra->id;

                // Registrar también la prenda en inventario disponible para la venta (en_venta) sin duplicar
                $valorTas = (float) ($data['valor_tasacion'] ?? 0);
                $montoCosto = (float) ($data['monto_pagado'] ?? 0);
                $precioVenta = (float) ($data['precio_venta_sugerido'] ?? 0);
                $codigoPrendaCompra = 'MIG-' . $codigoCompra;
                $prendaVenta = Prenda::updateOrCreate(
                    ['codigo_prenda' => $codigoPrendaCompra],
                    [
                        'credito_prendario_id' => null,
                        'categoria_producto_id' => $categoriaId,
                        'sucursal_id' => $sucursal->id,
                        'tipo_ingreso' => 'compra_directa',
                        'descripcion' => mb_substr(trim((string) ($data['descripcion'] ?? 'INVENTARIO MIG')), 0, 500),
                        'marca' => !empty($data['marca']) ? trim((string) $data['marca']) : null,
                        'modelo' => !empty($data['modelo']) ? trim((string) $data['modelo']) : null,
                        'serie' => !empty($data['serie']) ? trim((string) $data['serie']) : null,
                        'condicion' => 'buena',
                        'valor_estimado_cliente' => $valorTas,
                        'valor_tasacion' => $valorTas,
                        'valor_prestamo' => $montoCosto,
                        'valor_venta' => $precioVenta > 0 ? $precioVenta : ($valorTas > 0 ? $valorTas : null),
                        'precio_venta' => $precioVenta > 0 ? $precioVenta : ($valorTas > 0 ? $valorTas : null),
                        'estado' => 'en_venta',
                        'fecha_ingreso' => !empty($data['fecha_compra']) ? trim((string) $data['fecha_compra']) : now()->toDateString(),
                        'observaciones' => trim('Migración #1 compra=' . $compra->codigo_compra . (!empty($data['cliente_nombre']) ? ' | cliente=' . $data['cliente_nombre'] : '')),
                    ]
                );
                $this->loteIds['prendas_created'][] = (int) $prendaVenta->id;
                break;

            case 'apartados':
                $sucursal = $this->resolverSucursal((string) ($data['sucursal_codigo'] ?? ''), $userId);
                $folio = trim((string) $data['folio']);
                $clienteNombre = trim((string) $data['cliente_nombre']);
                $tel = !empty($data['telefono']) ? trim((string) $data['telefono']) : '00000000';

                // Buscar cliente existente por teléfono o nombre; si no está en el pool inicial, crearlo
                $cliente = $this->buscarClienteExistente(null, $clienteNombre, $tel);
                if (!$cliente) {
                    $partesNombre = preg_split('/\s+/', $clienteNombre) ?: ['PENDIENTE'];
                    $mitad = max(1, intdiv(count($partesNombre), 2));
                    $nombres = implode(' ', array_slice($partesNombre, 0, $mitad));
                    $apellidos = implode(' ', array_slice($partesNombre, $mitad)) ?: 'PENDIENTE';
                    $dpiAuto = substr(preg_replace('/\D/', '', md5('APT-' . mb_strtoupper($clienteNombre, 'UTF-8'))) . '0000000000000', 0, 13);

                    $cliente = Cliente::create([
                        'codigo_cliente' => 'MIG-APT-' . $folio,
                        'dpi' => $dpiAuto,
                        'nombres' => $nombres,
                        'apellidos' => $apellidos,
                        'telefono' => $tel !== '' ? $tel : '00000000',
                        'fecha_nacimiento' => '1990-01-01',
                        'genero' => 'otro',
                        'direccion' => 'PENDIENTE MIGRACIÓN',
                        'estado' => 'activo',
                        'tipo_cliente' => 'regular',
                        'eliminado' => false,
                        'notas' => 'Auto-creado desde hoja Apartados',
                    ]);
                    $this->loteIds['clientes_created'][] = (int) $cliente->id;
                }

                $sku = !empty($data['sku']) ? trim((string) $data['sku']) : ('APT' . $folio);
                $codPrenda = 'MIG-APT-' . $folio;
                $costo = (float) ($data['costo'] ?? 0);
                $precioVenta = (float) ($data['precio_venta'] ?? 0);
                $abonos = (float) ($data['abonos'] ?? 0);
                $saldo = isset($data['saldo']) && $data['saldo'] !== '' && $data['saldo'] !== null
                    ? (float) $data['saldo']
                    : max(0, round($precioVenta - $abonos, 2));
                $fechaApt = trim((string) $data['fecha_apartado']);
                $fechaVenc = !empty($data['fecha_vencimiento']) ? trim((string) $data['fecha_vencimiento']) : $fechaApt;
                $desc = mb_substr(trim((string) ($data['descripcion'] ?? ('ARTÍCULO APARTADO ' . $folio))), 0, 500);

                $prendaApt = Prenda::where('codigo_prenda', $codPrenda)->first();
                if ($prendaApt) {
                    $prendaApt->update([
                        'estado' => 'en_venta',
                        'valor_prestamo' => $costo > 0 ? $costo : $prendaApt->valor_prestamo,
                        'valor_venta' => $precioVenta > 0 ? $precioVenta : $prendaApt->valor_venta,
                        'precio_venta' => $precioVenta > 0 ? $precioVenta : ($prendaApt->precio_venta ?: $prendaApt->valor_venta),
                        'valor_tasacion' => $precioVenta > 0 ? $precioVenta : $prendaApt->valor_tasacion,
                    ]);
                } else {
                    $prendaApt = Prenda::create([
                        'credito_prendario_id' => null,
                        'categoria_producto_id' => $this->resolverCategoriaProducto(null),
                        'sucursal_id' => $sucursal->id,
                        'tipo_ingreso' => 'compra_directa',
                        'codigo_prenda' => $this->generarCodigoPrenda($codPrenda),
                        'descripcion' => $desc,
                        'condicion' => 'buena',
                        'valor_estimado_cliente' => $precioVenta,
                        'valor_tasacion' => $precioVenta,
                        'valor_prestamo' => $costo,
                        'valor_venta' => $precioVenta,
                        'estado' => 'en_venta',
                        'fecha_ingreso' => $fechaApt,
                        'observaciones' => $data['observaciones'] ?? ('Migración Apartado folio=' . $folio . ' sku=' . $sku),
                    ]);
                    $this->loteIds['prendas_created'][] = (int) $prendaApt->id;
                }

                $codVenta = 'APT-MIG-' . $folio;
                $ventaApt = Venta::updateOrCreate(
                    ['codigo_venta' => $codVenta],
                    [
                        'prenda_id' => $prendaApt->id,
                        'credito_prendario_id' => null,
                        'cliente_id' => $cliente->id,
                        'cliente_nombre' => $clienteNombre,
                        'cliente_nit' => $cliente->nit ?: 'C/F',
                        'cliente_telefono' => $tel,
                        'precio_publicado' => $precioVenta,
                        'precio_final' => $precioVenta,
                        'descuento' => 0,
                        'subtotal' => $precioVenta,
                        'total_final' => $precioVenta,
                        'total_pagado' => $abonos,
                        'saldo_pendiente' => $saldo,
                        'enganche' => $abonos,
                        'anticipo_apartado' => $abonos,
                        'tipo_venta' => 'apartado',
                        'metodo_pago' => 'efectivo',
                        'vendedor_id' => $userId,
                        'sucursal_id' => $sucursal->id,
                        'fecha_venta' => $fechaApt . ' 00:00:00',
                        'fecha_vencimiento' => $fechaVenc . ' 23:59:59',
                        'estado' => 'apartado',
                        'observaciones' => $data['observaciones'] ?? ('Migración Apartado folio=' . $folio),
                    ]
                );
                $this->loteIds['ventas_created'][] = (int) $ventaApt->id;

                if (!VentaDetalle::where('venta_id', $ventaApt->id)->exists()) {
                    VentaDetalle::create([
                        'venta_id' => $ventaApt->id,
                        'prenda_id' => $prendaApt->id,
                        'codigo' => $prendaApt->codigo_prenda,
                        'descripcion' => $desc,
                        'cantidad' => 1,
                        'precio_unitario' => $precioVenta,
                        'descuento' => 0,
                        'descuento_porcentaje' => 0,
                        'subtotal' => $precioVenta,
                        'total' => $precioVenta,
                        'tipo_precio' => 'normal',
                        'observaciones' => $data['observaciones'] ?? null,
                    ]);
                }

                $colsApartados = array_flip(Schema::getColumnListing('apartados'));
                $payloadApartado = [];
                $candidatosApartado = [
                    'codigo_apartado' => $codVenta,
                    'prenda_id' => $prendaApt->id,
                    'cliente_id' => $cliente->id,
                    'cliente_nombre' => $clienteNombre,
                    'cliente_nit' => $cliente->nit ?: 'C/F',
                    'cliente_telefono' => $tel,
                    'precio_total' => $precioVenta,
                    'total_apartado' => $precioVenta,
                    'enganche' => $abonos,
                    'anticipo' => $abonos,
                    'total_abonado' => $abonos,
                    'saldo_pendiente' => $saldo,
                    'numero_cuotas' => 1,
                    'monto_cuota' => $saldo,
                    'fecha_limite' => $fechaVenc,
                    'vendedor_id' => $userId,
                    'sucursal_id' => $sucursal->id,
                    'estado' => 'activo',
                    'fecha_apartado' => $fechaApt,
                    'venta_id' => $ventaApt->id,
                    'observaciones' => $data['observaciones'] ?? ('Migración Apartado folio=' . $folio),
                    'updated_at' => now(),
                ];
                foreach ($candidatosApartado as $col => $val) {
                    if (isset($colsApartados[$col])) {
                        $payloadApartado[$col] = $val;
                    }
                }

                $whereApartado = isset($colsApartados['codigo_apartado'])
                    ? ['codigo_apartado' => $codVenta]
                    : ['venta_id' => $ventaApt->id];

                $existeApartado = DB::table('apartados')->where($whereApartado)->exists();
                if ($existeApartado) {
                    DB::table('apartados')->where($whereApartado)->update($payloadApartado);
                } else {
                    if (isset($colsApartados['created_at'])) {
                        $payloadApartado['created_at'] = now();
                    }
                    DB::table('apartados')->insert($payloadApartado);
                }
                break;

            case 'ventas':
                $sucursal = $this->resolverSucursal((string) ($data['sucursal_codigo'] ?? ''), $userId);

                $doc = trim((string) ($data['cliente_documento'] ?? ''));
                $cliente = $doc !== ''
                    ? Cliente::where(function ($q) use ($doc) {
                        $q->where('dpi', $doc)->orWhere('nit', $doc);
                    })->first()
                    : null;

                $venta = Venta::create([
                    'numero_factura' => trim((string) $data['numero_factura']),
                    'cliente_id' => $cliente?->id,
                    'sucursal_id' => $sucursal->id,
                    'usuario_id' => $userId,
                    'fecha_venta' => $data['fecha_venta'],
                    'subtotal' => $data['total_final'],
                    'total_final' => $data['total_final'],
                    'total_pagado' => $data['total_final'],
                    'tipo_venta' => 'contado',
                    'estado' => 'completada',
                    'observaciones' => $data['observaciones'] ?? 'Migración histórica de venta',
                ]);
                $this->loteIds['ventas_created'][] = (int) $venta->id;
                break;

            case 'ctb_nomenclatura':
                $padreCodigo = !empty($data['cuenta_padre_codigo']) ? trim($data['cuenta_padre_codigo']) : null;
                $padreId = null;
                if ($padreCodigo) {
                    $padre = CtbNomenclatura::where('codigo_cuenta', $padreCodigo)->first();
                    $padreId = $padre ? $padre->id : null;
                }

                CtbNomenclatura::updateOrCreate(
                    ['codigo_cuenta' => trim($data['codigo_cuenta'])],
                    [
                        'nombre_cuenta' => $data['nombre_cuenta'],
                        'tipo' => strtolower($data['tipo']),
                        'naturaleza' => strtolower($data['naturaleza']),
                        'nivel' => intval($data['nivel']),
                        'cuenta_padre_id' => $padreId,
                        'acepta_movimientos' => boolval($data['acepta_movimientos']),
                        'estado' => true,
                    ]
                );
                break;

            case 'ctb_diario':
                $numComprobante = trim((string) $data['numero_comprobante']);
                $diario = CtbDiario::firstOrCreate(
                    ['numero_comprobante' => $numComprobante],
                    [
                        'glosa' => $data['glosa'] ?? 'Migración de Partida Contable',
                        'fecha_documento' => $data['fecha_contabilizacion'],
                        'fecha_contabilizacion' => $data['fecha_contabilizacion'],
                        'usuario_id' => $userId,
                        'estado' => 'aprobado',
                    ]
                );

                $cuentaCode = trim((string) $data['codigo_cuenta']);
                $cuenta = CtbNomenclatura::where('codigo_cuenta', $cuentaCode)->first();
                if (!$cuenta) {
                    throw new \Exception("Cuenta contable no encontrada con código: {$cuentaCode}");
                }

                CtbMovimiento::create([
                    'diario_id' => $diario->id,
                    'cuenta_contable_id' => $cuenta->id,
                    'monto_debe' => floatval($data['monto_debe'] ?? 0),
                    'monto_haber' => floatval($data['monto_haber'] ?? 0),
                    'concepto' => $data['concepto'] ?? $data['glosa'] ?? 'Movimiento histórico',
                ]);
                break;
        }
    }

    /**
     * Busca cliente existente por documento (DPI/NIT/código), teléfono válido o nombre completo normalizado.
     */
    protected function buscarClienteExistente(?string $documento, ?string $nombreCompleto = null, ?string $telefono = null): ?Cliente
    {
        $doc = trim((string) ($documento ?? ''));
        if ($doc !== '' && isset($this->clientesDocumentoMap[$doc])) {
            $porMapa = Cliente::find($this->clientesDocumentoMap[$doc]);
            if ($porMapa) {
                return $porMapa;
            }
        }
        if ($doc !== '') {
            $porDoc = Cliente::where(function ($q) use ($doc) {
                $q->where('dpi', $doc)->orWhere('nit', $doc)->orWhere('codigo_cliente', $doc);
            })->first();
            if ($porDoc) {
                return $porDoc;
            }
        }

        $tel = preg_replace('/[^\d+]/', '', trim((string) ($telefono ?? '')));
        if ($tel !== '' && $tel !== '00000000' && strlen($tel) >= 7) {
            $porTel = Cliente::where(function ($q) use ($tel) {
                $q->where('telefono', $tel)->orWhere('telefono_secundario', $tel);
            })->first();
            if ($porTel) {
                return $porTel;
            }
        }

        $nombreNorm = preg_replace('/\s+/', ' ', mb_strtoupper(trim((string) ($nombreCompleto ?? '')), 'UTF-8'));
        if ($nombreNorm !== '' && $nombreNorm !== 'PENDIENTE PENDIENTE' && $nombreNorm !== 'INVENTARIO MIGRADO') {
            $porNombre = Cliente::whereRaw(
                "UPPER(TRIM(CONCAT(COALESCE(nombres, ''), ' ', COALESCE(apellidos, '')))) = ?",
                [$nombreNorm]
            )->first();
            if ($porNombre) {
                return $porNombre;
            }
        }

        return null;
    }
}
