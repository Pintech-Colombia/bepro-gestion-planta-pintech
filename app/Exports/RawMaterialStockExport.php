<?php

declare(strict_types=1);

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Las existencias de MP por lote (`RawMaterialStockService::countRows()`), para contar la bodega: «Contado» va vacía y
 * «Diferencia» es la única fórmula de los informes, porque depende de lo que se anote. Sin costos.
 */
class RawMaterialStockExport extends ReportSheetExport
{
    private const HEADING_ROW = 9;

    /**
     * @param  list<array<string, string|null>>  $rows
     * @param  array{scope: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $header,
    ) {}

    public function title(): string
    {
        return 'Existencias por lote';
    }

    protected function columns(): array
    {
        return [
            ['Código', 19, self::TEXT],
            ['Familia', 22, self::TEXT],
            ['Lote', 16, self::TEXT],
            ['Entrada', 12, self::DATE],
            ['Vencimiento', 13, self::DATE],
            ['Proveedor', 28, self::TEXT],
            ['Unidad', 9, self::TEXT],
            ['Sistema', 14, self::QUANTITY],
            ['Contado', 14, self::QUANTITY],
            ['Diferencia', 14, self::QUANTITY],
        ];
    }

    protected function writeSheet(Worksheet $sheet): void
    {
        $this->writeTitle($sheet, 'EXISTENCIAS DE MATERIA PRIMA POR LOTE');
        $this->writeHeader($sheet);
        $lastRow = $this->writeTable($sheet);
        $this->preparePage($sheet, self::HEADING_ROW, self::HEADING_ROW, $lastRow, 'Existencias de MP por lote');
    }

    private function writeHeader(Worksheet $sheet): void
    {
        $this->writeHeaderLines($sheet, [
            4 => ['Generado', $this->header['generated']],
            5 => ['Incluye', $this->header['scope']],
            6 => ['Cómo usarla', 'Anota en «Contado» lo que hay en la bodega. «Diferencia» es lo contado menos lo del sistema.'],
        ]);
    }

    /** El encabezado y un lote por fila. Devuelve la última fila. */
    private function writeTable(Worksheet $sheet): int
    {
        $firstRow = self::HEADING_ROW + 1;
        $lastRow = $this->writePlainTable($sheet, self::HEADING_ROW, array_map(fn (array $data): array => [
            $data['code'], $data['family'], $data['lot'], $data['entry_date'], $data['expiry_date'],
            $data['supplier'], $data['unit_symbol'], $data['quantity'], null, null,
        ], $this->rows));

        for ($row = $firstRow; $row <= $lastRow; $row++) {
            $sheet->setCellValueExplicit("J{$row}", "=IF(I{$row}=\"\",\"\",ROUND(I{$row}-H{$row},4))", DataType::TYPE_FORMULA);
        }

        if ($this->rows !== []) {
            $sheet->getStyle("I{$firstRow}:I{$lastRow}")->getFill()
                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::LIGHT);
        }

        return $lastRow;
    }
}
