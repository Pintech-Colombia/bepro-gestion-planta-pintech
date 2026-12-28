<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Events\BeforeSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lo común de los informes de inventario en Excel (Kardex, inventario valorizado, existencias, movimiento del mes): logo, título, colores, formatos e
 * impresión en carta horizontal. Al contrario de la hoja de la OP, las cantidades, los costos y las fechas van como
 * número, para poder sumarlos y filtrarlos; los textos van siempre como texto: un motivo «=1+1» no es una fórmula.
 */
abstract class ReportSheetExport implements Export, WithColumnWidths, WithDrawings, WithEvents, WithTitle
{
    /** «General» y no «@»: con formato Texto, Excel muestra «####» en un motivo de más de 255 letras. */
    protected const TEXT = 'General';

    protected const DATE = 'dd/mm/yyyy';

    protected const QUANTITY = '#,##0.00##';

    protected const UNIT_COST = '"$"#,##0.00##';

    protected const VALUE = '"$"#,##0';

    protected const PERCENT = '0.00%';

    protected const DARK = '202532';

    protected const GREY = 'E7E9EE';

    protected const LIGHT = 'F5F6F8';

    protected const LINE = 'C9CED8';

    /**
     * Encabezado, ancho y formato de cada columna, en orden.
     *
     * @return list<array{0: string, 1: float, 2: string}>
     */
    abstract protected function columns(): array;

    abstract protected function writeSheet(Worksheet $sheet): void;

    /**
     * @return array<string, float>
     */
    public function columnWidths(): array
    {
        $widths = [];

        foreach ($this->columns() as $index => [, $width]) {
            $widths[$this->letter($index)] = $width;
        }

        return $widths;
    }

    /**
     * @return Drawing|list<Drawing>
     */
    public function drawings(): Drawing|array
    {
        $logoPath = public_path('images/logo-pintech.png');

        if (! file_exists($logoPath)) {
            return [];
        }

        $drawing = new Drawing;
        $drawing->setName('Pintech');
        $drawing->setDescription('Logo corporativo');
        $drawing->setPath($logoPath);
        $drawing->setHeight(44);
        $drawing->setCoordinates('A1');
        $drawing->setOffsetX(6);
        $drawing->setOffsetY(5);

        return $drawing;
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            BeforeSheet::class => function (BeforeSheet $event): void {
                $event->sheet->getDelegate()->getParent()?->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
            },
            AfterSheet::class => function (AfterSheet $event): void {
                $this->writeSheet($event->sheet->getDelegate());
            },
        ];
    }

    /** El título va desde la columna C: las dos primeras son del logo. */
    protected function writeTitle(Worksheet $sheet, string $title): void
    {
        $sheet->getRowDimension(1)->setRowHeight(42);
        $sheet->mergeCells("C1:{$this->lastColumn()}1");
        $this->writeText($sheet, 'C1', $title);
        $sheet->getStyle('C1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => self::DARK]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    /**
     * Los datos de encima de la tabla: el rótulo en A y su valor desde B hasta la última columna.
     *
     * @param  array<int, array{0: string, 1: string}>  $lines  Por número de fila, seguidas.
     */
    protected function writeHeaderLines(Worksheet $sheet, array $lines): void
    {
        foreach ($lines as $row => [$label, $value]) {
            $sheet->mergeCells("B{$row}:{$this->lastColumn()}{$row}");
            $this->writeText($sheet, "A{$row}", $label);
            $this->writeText($sheet, "B{$row}", $value);
        }

        $this->highlight($sheet, 'A'.min(array_keys($lines)).':A'.max(array_keys($lines)));
    }

    /**
     * Una tabla sin fila de total: el encabezado en `$headingRow` y una fila por dato, con filtro. Devuelve la última fila.
     *
     * @param  list<list<string|null>>  $rows
     */
    protected function writePlainTable(Worksheet $sheet, int $headingRow, array $rows): int
    {
        $firstRow = $headingRow + 1;
        $lastRow = $headingRow + count($rows);
        $lastColumn = $this->lastColumn();

        foreach ($this->columns() as $index => [$heading]) {
            $this->writeText($sheet, $this->letter($index).$headingRow, $heading);
        }

        $this->darkHeading($sheet, "A{$headingRow}:{$lastColumn}{$headingRow}");
        $sheet->getRowDimension($headingRow)->setRowHeight(20);

        if ($rows === []) {
            return $lastRow;
        }

        foreach ($rows as $index => $values) {
            $this->writeRow($sheet, $firstRow + $index, $values);
        }

        foreach ($this->columns() as $index => [, , $format]) {
            $column = $this->letter($index);
            $sheet->getStyle("{$column}{$firstRow}:{$column}{$lastRow}")->getNumberFormat()->setFormatCode($format);
        }

        $sheet->getStyle("A{$headingRow}:{$lastColumn}{$lastRow}")->applyFromArray([
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::LINE]]],
        ]);
        $sheet->setAutoFilter("A{$headingRow}:{$lastColumn}{$lastRow}");

        return $lastRow;
    }

    /**
     * Una fila de la tabla, con cada valor en el formato de su columna. Los nulos quedan en blanco.
     *
     * @param  list<string|null>  $values
     */
    protected function writeRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($this->columns() as $index => [, , $format]) {
            $value = $values[$index];
            $coordinate = $this->letter($index).$row;

            if ($value === null) {
                continue;
            }

            match ($format) {
                self::TEXT => $this->writeText($sheet, $coordinate, $value),
                self::DATE => $this->writeNumber($sheet, $coordinate, (string) ExcelDate::stringToExcel($value)),
                default => $this->writeNumber($sheet, $coordinate, $value),
            };
        }
    }

    protected function writeText(Worksheet $sheet, string $coordinate, ?string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
    }

    protected function writeNumber(Worksheet $sheet, string $coordinate, string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
    }

    /**
     * Carta horizontal a lo ancho de una hoja, con el encabezado de la tabla (`$repeatFrom` a `$headingRow`) repetido en
     * cada una.
     */
    protected function preparePage(Worksheet $sheet, int $repeatFrom, int $headingRow, int $lastRow, string $footer): void
    {
        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setHorizontalCentered(true)
            ->setRowsToRepeatAtTopByStartAndEnd($repeatFrom, $headingRow)
            ->setPrintArea("A1:{$this->lastColumn()}{$lastRow}");
        $sheet->getPageMargins()->setTop(0.4)->setBottom(0.6)->setLeft(0.3)->setRight(0.3)->setHeader(0.3)->setFooter(0.3);
        // En el pie, «&» abre un código de Excel (&P, &N): uno del texto (el código de la MP) se escribe doble.
        $footer = str_replace('&', '&&', $footer);
        $sheet->getHeaderFooter()->setOddFooter("&L{$footer}&RPágina &P de &N");
        $sheet->setShowGridlines(false);
        $sheet->freezePane('A'.($headingRow + 1));
        $sheet->setSelectedCell('A1');
    }

    protected function highlight(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => self::DARK]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::GREY]],
        ]);
    }

    protected function darkHeading(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    protected function letter(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index + 1);
    }

    protected function lastColumn(): string
    {
        return $this->letter(count($this->columns()) - 1);
    }
}
