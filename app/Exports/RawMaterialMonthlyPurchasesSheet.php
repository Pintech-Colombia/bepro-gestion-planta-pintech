<?php

declare(strict_types=1);

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Hoja «Compras» del mes: una fila por lote que entró, porque una MP puede tener dos compras a precios distintos. Sin
 * `costs.view` no tiene las columnas de precio y valor.
 */
class RawMaterialMonthlyPurchasesSheet extends ReportSheetExport
{
    private const HEADING_ROW = 8;

    /**
     * @param  list<array<string, string|null>>  $purchases
     * @param  array{month: string, period: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $purchases,
        private readonly array $header,
        private readonly bool $withCosts,
    ) {}

    public function title(): string
    {
        return 'Compras';
    }

    protected function columns(): array
    {
        return [
            ['Fecha', 12, self::DATE],
            ['Código', 19, self::TEXT],
            ['Proveedor', 34, self::TEXT],
            ['Lote', 16, self::TEXT],
            ['Unidad', 9, self::TEXT],
            ['Cantidad', 14, self::QUANTITY],
            ...($this->withCosts ? [
                ['Precio unit.', 15, self::UNIT_COST],
                ['Valor', 17, self::VALUE],
            ] : []),
        ];
    }

    protected function writeSheet(Worksheet $sheet): void
    {
        $this->writeTitle($sheet, 'COMPRAS DE MATERIA PRIMA DEL MES');
        $this->writeHeaderLines($sheet, [
            4 => ['Periodo', $this->header['period']],
            5 => ['Generado', $this->header['generated']],
        ]);

        $lastRow = $this->writePlainTable($sheet, self::HEADING_ROW, array_map(fn (array $row): array => [
            $row['date'], $row['code'], $row['supplier'], $row['lot_number'], $row['unit_symbol'], $row['quantity'],
            ...($this->withCosts ? [$row['unit_cost'], $row['value']] : []),
        ], $this->purchases));

        $this->preparePage($sheet, self::HEADING_ROW, self::HEADING_ROW, $lastRow, "Compras de MP · {$this->header['month']}");
    }
}
