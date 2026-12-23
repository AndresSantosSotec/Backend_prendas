<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ReporteTablaExport implements FromArray, WithHeadings, ShouldAutoSize, WithStyles, WithTitle, WithCustomStartCell
{
    /**
     * @param string $sheetTitle Nombre de la pestaña (máx 31 caracteres)
     * @param string $titulo Título principal del reporte
     * @param string $subtitulo Período / corte
     * @param array<string, string|int|float> $kpis Resumen superior (etiqueta => valor)
     * @param string[] $headers Encabezados de columna
     * @param array<int, array<int, mixed>> $rows Filas de datos (valores numéricos sin formato)
     * @param array<int, array<int, mixed>> $summaryRows Filas de totales al final
     * @param int[] $moneyCols Índices 0-based de columnas monetarias (Q #,##0.00)
     * @param int[] $percentCols Índices 0-based de columnas de porcentaje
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
        $output = $this->rows;
        foreach ($this->summaryRows as $sRow) {
            $output[] = $sRow;
        }
        return $output;
    }

    public function styles(Worksheet $sheet)
    {
        $colCount = max(1, count($this->headers));
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $empresa = env('EMPRESA_NOMBRE', 'DIGIPRENDA');

        // Fila 1: Título corporativo
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', mb_strtoupper($empresa) . ' — ' . mb_strtoupper($this->titulo));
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
                if (is_float($val) || (is_numeric($val) && str_contains(mb_strtolower($label), 'q') || str_contains(mb_strtolower($label), 'total') || str_contains(mb_strtolower($label), 'capital') || str_contains(mb_strtolower($label), 'inter') || str_contains(mb_strtolower($label), 'mora') || str_contains(mb_strtolower($label), 'aval') || str_contains(mb_strtolower($label), 'desembols') || str_contains(mb_strtolower($label), 'costo') || str_contains(mb_strtolower($label), 'entrada') || str_contains(mb_strtolower($label), 'salida') || str_contains(mb_strtolower($label), 'flujo') || str_contains(mb_strtolower($label), 'adeudado') || str_contains(mb_strtolower($label), 'recaudado') || str_contains(mb_strtolower($label), 'promedio'))) {
                    if (!str_contains(mb_strtolower($label), 'contratos') && !str_contains(mb_strtolower($label), 'pagos') && !str_contains(mb_strtolower($label), 'vencidos') && !str_contains(mb_strtolower($label), 'prendas') && !str_contains(mb_strtolower($label), 'remate')) {
                        $sheet->getStyle("{$cVal}4")->getNumberFormat()->setFormatCode('"Q "#,##0.00');
                    }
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

            // Bordes generales
            $sheet->getStyle("A6:{$lastCol}{$lastRow}")
                ->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setARGB('FFE5E7EB');

            // Formato de columnas monetarias
            foreach ($this->moneyCols as $zeroIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getNumberFormat()->setFormatCode('"Q "#,##0.00');
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            // Formato de columnas de porcentaje
            foreach ($this->percentCols as $zeroIdx) {
                $colLetter = Coordinate::stringFromColumnIndex($zeroIdx + 1);
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getNumberFormat()->setFormatCode('0.00"%"');
                $sheet->getStyle("{$colLetter}{$dataStart}:{$colLetter}{$lastRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            // Filas de totales resaltadas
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
}
