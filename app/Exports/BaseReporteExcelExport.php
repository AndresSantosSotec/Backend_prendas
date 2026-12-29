<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BaseReporteExcelExport implements FromArray, WithHeadings, ShouldAutoSize, WithStyles, WithTitle, WithCustomStartCell, WithEvents
{
    /**
     * @param string $sheetTitle Nombre de la pestaña (máx 31 chars)
     * @param string $titulo Título principal del reporte
     * @param string $subtitulo Período / filtros aplicados
     * @param array<string, string|int|float> $kpis Resumen superior
     * @param string[] $headers Encabezados de tabla
     * @param array<int, array<int, mixed>> $rows Filas de datos
     * @param array<int, array<int, mixed>> $summaryRows Filas de totales
     * @param int[] $moneyCols Índices 0-based de columnas monetarias (#,##0.00)
     * @param int[] $percentCols Índices 0-based de columnas de porcentaje (0.00%) — valores decimales o %
     * @param int[] $textCols Índices 0-based forzados a texto puro (DPI, NIT, códigos, series, teléfonos, precintos)
     * @param string $empresaNombre Razón social institucional
     * @param string $empresaNit NIT institucional
     * @param string $generadoPor Usuario que genera el reporte
     */
    public function __construct(
        protected string $sheetTitle,
        protected string $titulo,
        protected string $subtitulo,
        protected array $kpis,
        protected array $headers,
        protected array $rows,
        protected array $summaryRows = [],
        protected array $moneyCols = [],
        protected array $percentCols = [],
        protected array $textCols = [],
        protected string $empresaNombre = 'DIGIPRENDA',
        protected string $empresaNit = '',
        protected string $generadoPor = 'Sistema'
    ) {
    }

    public function title(): string
    {
        $clean = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', '', $this->sheetTitle) ?: 'Reporte';
        return mb_substr($clean, 0, 31);
    }

    public function startCell(): string
    {
        return 'A6';
    }

    public function headings(): array
    {
        return $this->headers;
    }

    public function array(): array
    {
        $output = [];
        foreach ($this->rows as $row) {
            $output[] = $this->normalizarFila($row);
        }
        foreach ($this->summaryRows as $sRow) {
            $output[] = $this->normalizarFila($sRow);
        }
        return $output;
    }

    private function normalizarFila(array $row): array
    {
        $normalizada = [];
        foreach (array_values($row) as $idx => $val) {
            if (in_array($idx, $this->percentCols, true) && is_numeric($val)) {
                // Si viene como 45.50 (porcentaje humano), convertir a 0.4550 para formato 0.00% nativo de Excel
                $num = (float) $val;
                $normalizada[] = abs($num) > 1 ? round($num / 100, 6) : $num;
            } elseif (in_array($idx, $this->moneyCols, true) && is_numeric($val)) {
                $normalizada[] = round((float) $val, 2);
            } else {
                $normalizada[] = $val;
            }
        }
        return $normalizada;
    }

    public function styles(Worksheet $sheet)
    {
        $colCount = max(1, count($this->headers));
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        $nitLabel = $this->empresaNit !== '' ? " (NIT: {$this->empresaNit})" : '';

        // Fila 1: Título corporativo
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', mb_strtoupper($this->empresaNombre) . $nitLabel . ' — ' . mb_strtoupper($this->titulo));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new Color('FF1E3A8A'));
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(24);

        // Fila 2: Subtítulo y metadata
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->setCellValue('A2', $this->subtitulo . ' | Generado: ' . now()->format('d/m/Y H:i') . ' | Usuario: ' . $this->generadoPor);
        $sheet->getStyle('A2')->getFont()->setSize(9.5)->setItalic(true)->setColor(new Color('FF4B5563'));
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Fila 4: KPIs horizontales
        $colIdx = 1;
        foreach ($this->kpis as $label => $val) {
            if ($colIdx + 1 > $colCount && $colIdx > 1) {
                break;
            }
            $cLabel = Coordinate::stringFromColumnIndex($colIdx);
            $cVal = Coordinate::stringFromColumnIndex(min($colIdx + 1, $colCount));
            if ($cLabel === $cVal) {
                $sheet->setCellValue("{$cLabel}4", "{$label}: {$val}");
            } else {
                $sheet->setCellValue("{$cLabel}4", $label . ':');
                $sheet->setCellValue("{$cVal}4", $val);
                if (is_float($val)) {
                    $sheet->getStyle("{$cVal}4")->getNumberFormat()->setFormatCode('#,##0.00');
                }
            }
            $sheet->getStyle("{$cLabel}4:{$cVal}4")->getFont()->setBold(true)->setSize(9.5);
            $colIdx += 2;
        }

        // Fila 6: Encabezados de tabla
        $headerRange = "A6:{$lastCol}6";
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new Color('FFFFFFFF'))->setSize(10);
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E40AF');
        $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(6)->setRowHeight(24);

        $dataCount = count($this->rows);
        $summaryCount = count($this->summaryRows);
        $totalDataAndSummary = $dataCount + $summaryCount;

        if ($totalDataAndSummary > 0) {
            $dataStart = 7;
            $lastRow = 6 + $totalDataAndSummary;

            $sheet->getStyle("A6:{$lastCol}{$lastRow}")
                ->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setARGB('FFE5E7EB');

            foreach ($this->moneyCols as $zeroIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            foreach ($this->percentCols as $zeroIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getNumberFormat()->setFormatCode('0.00%');
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            if ($summaryCount > 0) {
                $summaryStart = 7 + $dataCount;
                $summaryRange = "A{$summaryStart}:{$lastCol}{$lastRow}";
                $sheet->getStyle($summaryRange)->getFont()->setBold(true)->setSize(10);
                $sheet->getStyle($summaryRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF3F4F6');
                $sheet->getStyle("A{$summaryStart}:{$lastCol}{$summaryStart}")
                    ->getBorders()->getTop()
                    ->setBorderStyle(Border::BORDER_DOUBLE)
                    ->getColor()->setARGB('FF1E40AF');
            }
        }

        return [];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $colCount = max(1, count($this->headers));
                $lastCol = Coordinate::stringFromColumnIndex($colCount);
                $dataCount = count($this->rows);

                // Congelar encabezados + autofiltro
                $sheet->freezePane('A7');
                if ($dataCount > 0) {
                    $sheet->setAutoFilter("A6:{$lastCol}" . (6 + $dataCount));
                }

                // Forzar columnas sensibles (DPI, NIT, códigos, teléfonos, series, precintos) a TEXTO PURO
                if (!empty($this->textCols) && $dataCount > 0) {
                    for ($r = 0; $r < $dataCount; $r++) {
                        $excelRow = 7 + $r;
                        foreach ($this->textCols as $zeroIdx) {
                            $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                            $val = $this->rows[$r][$zeroIdx] ?? '';
                            $sheet->setCellValueExplicit(
                                "{$colLetter}{$excelRow}",
                                (string) $val,
                                DataType::TYPE_STRING
                            );
                        }
                    }
                }

                // Emitir fórmulas dinámicas =SUM(...) en la fila de totales cuando hay una única fila de resumen
                if ($dataCount > 0 && count($this->summaryRows) === 1 && !empty($this->moneyCols)) {
                    $summaryRowNum = 7 + $dataCount;
                    $lastDataRow = 6 + $dataCount;
                    $summaryRow = array_values($this->summaryRows[0]);
                    foreach ($this->moneyCols as $zeroIdx) {
                        if (array_key_exists($zeroIdx, $summaryRow) && is_numeric($summaryRow[$zeroIdx])) {
                            $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                            $sheet->setCellValue("{$colLetter}{$summaryRowNum}", "=SUM({$colLetter}7:{$colLetter}{$lastDataRow})");
                        }
                    }
                }
            },
        ];
    }
}
