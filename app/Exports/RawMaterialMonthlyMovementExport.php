<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * El movimiento de MP de un mes en Excel (`RawMaterialMonthlyMovementService::forMonth()`): el resumen por MP y las compras.
 */
class RawMaterialMonthlyMovementExport implements Export, WithMultipleSheets
{
    /**
     * @param  list<array<string, string|null>>  $rows
     * @param  list<array<string, string|null>>  $purchases
     * @param  array{month: string, period: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $purchases,
        private readonly array $header,
        private readonly bool $withCosts,
    ) {}

    /**
     * @return list<ReportSheetExport>
     */
    public function sheets(): array
    {
        return [
            new RawMaterialMonthlySummarySheet($this->rows, $this->header),
            new RawMaterialMonthlyPurchasesSheet($this->purchases, $this->header, $this->withCosts),
        ];
    }
}
