<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class PaqueteGerencialExport implements WithMultipleSheets
{
    /**
     * @param ReporteTablaExport[] $hojas
     */
    public function __construct(protected array $hojas)
    {
    }

    public function sheets(): array
    {
        return $this->hojas;
    }
}
