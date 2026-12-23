<?php

declare(strict_types=1);

namespace App\Exports;

use App\Services\DecimalCalculator;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * El inventario valorizado de MP en Excel (`RawMaterialValuationService::complete()`): una fila por MP y el total.
 */
class RawMaterialValuationExport extends ReportSheetExport
{
    private const HEADING_ROW = 10;

    /**
     * @param  array{date: string, total: string, count: int, rows: list<array<string, mixed>>}  $valuation
     * @param  array{date: string, scope: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $valuation,
        private readonly array $header,
    ) {}

    public function title(): string
    {
        return 'Inventario valorizado';
    }

    protected function columns(): array
    {
        return [
            ['Código', 19, self::TEXT],
            ['Familia', 26, self::TEXT],
            ['Categoría', 30, self::TEXT],
            ['Unidad', 9, self::TEXT],
            ['Existencia', 14, self::QUANTITY],
            ['Costo unit.', 15, self::UNIT_COST],
            ['Valor', 17, self::VALUE],
            ['% del total', 12, self::PERCENT],
        ];
    }

    protected function writeSheet(Worksheet $sheet): void
    {
        $this->writeTitle($sheet, 'INVENTARIO VALORIZADO DE MATERIA PRIMA');
        $this->writeHeader($sheet);
        $lastRow = $this->writeTable($sheet);
        $this->preparePage($sheet, self::HEADING_ROW, self::HEADING_ROW, $lastRow, "Inventario valorizado de MP a {$this->header['date']}");
    }

    private function writeHeader(Worksheet $sheet): void
    {
        foreach ([
            4 => ['A la fecha', $this->header['date']],
            5 => ['Incluye', $this->header['scope']],
            6 => ['Costo', 'El real de cada lote. Contabilidad usa costo promedio: su total puede ser distinto.'],
            7 => ['Generado', $this->header['generated']],
        ] as $row => [$label, $value]) {
            $sheet->mergeCells("B{$row}:H{$row}");
            $this->writeText($sheet, "A{$row}", $label);
            $this->writeText($sheet, "B{$row}", $value);
        }

        $this->highlight($sheet, 'A4:A7');
    }

    /** El encabezado, una MP por fila y el total. Devuelve la última fila. */
    private function writeTable(Worksheet $sheet): int
    {
        $calculator = new DecimalCalculator;
        $firstRow = self::HEADING_ROW + 1;
        $totalRow = $firstRow + count($this->valuation['rows']);
        // Excel guarda un porcentaje como fracción: 12,5 % es 0,125.
        $fraction = fn (?string $share): ?string => $share === null ? null : $calculator->div($share, 100, 6);

        foreach ($this->columns() as $index => [$heading]) {
            $this->writeText($sheet, $this->letter($index).self::HEADING_ROW, $heading);
        }

        foreach ($this->valuation['rows'] as $index => $row) {
            $this->writeRow($sheet, $firstRow + $index, [
                $row['code'], $row['family'], $row['category'], $row['unit_symbol'],
                $row['quantity'], $row['unit_cost'], $row['value'], $fraction($row['share']),
            ]);
        }

        // Sin total de existencias: sumaría kilos con unidades.
        $this->writeRow($sheet, $totalRow, [
            "Total: {$this->valuation['count']} materias primas", null, null, null, null, null, $this->valuation['total'],
            $calculator->isZero($this->valuation['total']) ? null : '1',
        ]);
        $this->styleTable($sheet, $firstRow, $totalRow);

        return $totalRow;
    }

    private function styleTable(Worksheet $sheet, int $firstRow, int $totalRow): void
    {
        $lastColumn = $this->lastColumn();

        foreach ($this->columns() as $index => [, , $format]) {
            $column = $this->letter($index);
            $sheet->getStyle("{$column}{$firstRow}:{$column}{$totalRow}")->getNumberFormat()->setFormatCode($format);
        }

        $sheet->getStyle('A'.self::HEADING_ROW.":{$lastColumn}{$totalRow}")->applyFromArray([
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::LINE]]],
        ]);
        $this->darkHeading($sheet, 'A'.self::HEADING_ROW.":{$lastColumn}".self::HEADING_ROW);
        $sheet->getRowDimension(self::HEADING_ROW)->setRowHeight(20);
        $sheet->getStyle("G{$firstRow}:G{$totalRow}")->getFont()->setBold(true);

        $sheet->mergeCells("A{$totalRow}:F{$totalRow}");
        $this->highlight($sheet, "A{$totalRow}:{$lastColumn}{$totalRow}");

        if ($totalRow > $firstRow) {
            // Sin la fila del total: al ordenar o filtrar por familia, se queda en su sitio.
            $sheet->setAutoFilter('A'.self::HEADING_ROW.":{$lastColumn}".($totalRow - 1));
        }
    }
}
