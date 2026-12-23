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
 * El Kardex de una MP en Excel (`RawMaterialKardexService::complete()`), para imprimir en carta horizontal. Al contrario
 * de la hoja de la OP, las cantidades, los costos y las fechas van como número, para poder sumarlos y filtrarlos; los
 * textos van siempre como texto: un motivo «=1+1» no es una fórmula. Los saldos llegan calculados, sin fórmulas.
 *
 * Sin costos, la hoja pierde esas columnas: no quedan vacías ni ocultas.
 */
class RawMaterialKardexExport implements Export, WithColumnWidths, WithDrawings, WithEvents, WithTitle
{
    /** «General» y no «@»: con formato Texto, Excel muestra «####» en un motivo de más de 255 letras. */
    private const TEXT = 'General';

    private const DATE = 'dd/mm/yyyy';

    private const QUANTITY = '#,##0.00##';

    private const UNIT_COST = '"$"#,##0.00##';

    private const VALUE = '"$"#,##0';

    private const DARK = '202532';

    private const GREY = 'E7E9EE';

    private const LIGHT = 'F5F6F8';

    private const LINE = 'C9CED8';

    /** Fila del encabezado de la tabla; con costos, encima va el grupo (Entradas, Salidas, Saldo). */
    private const HEADING_ROW = 10;

    /**
     * @param  array{from: string, to: string, summary: array<string, array<string, string>>, movements: list<array<string, mixed>>}  $kardex
     * @param  array{code: string, category: string|null, unit_name: string|null, unit_symbol: string|null, period: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $kardex,
        private readonly array $header,
        private readonly bool $withCosts,
        private readonly ?string $logoPath = null,
    ) {}

    public function title(): string
    {
        return 'Kardex';
    }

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
        $logoPath = $this->logoPath ?? public_path('images/logo-pintech.png');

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
                $sheet = $event->sheet->getDelegate();

                $this->writeHeader($sheet);
                $this->writeSummary($sheet);
                $lastRow = $this->writeTable($sheet);
                $this->preparePage($sheet, $lastRow);
            },
        ];
    }

    /**
     * Encabezado, ancho y formato de cada columna, en orden.
     *
     * @return list<array{0: string, 1: float, 2: string}>
     */
    private function columns(): array
    {
        return [
            ['Fecha', 11.5, self::DATE],
            ['Tipo', 15.5, self::TEXT],
            ['Documento', 17, self::TEXT],
            ['Bodega', 13, self::TEXT],
            ['Lote', 14.5, self::TEXT],
            ['Proveedor o motivo', 31, self::TEXT],
            ...($this->withCosts ? [
                ['Cantidad', 11, self::QUANTITY], ['Costo unit.', 13, self::UNIT_COST], ['Valor', 14, self::VALUE],
                ['Cantidad', 11, self::QUANTITY], ['Costo unit.', 13, self::UNIT_COST], ['Valor', 14, self::VALUE],
                ['Cantidad', 11, self::QUANTITY], ['Valor', 14, self::VALUE],
            ] : [
                ['Entrada', 12, self::QUANTITY],
                ['Salida', 12, self::QUANTITY],
                ['Saldo', 12, self::QUANTITY],
            ]),
        ];
    }

    private function writeHeader(Worksheet $sheet): void
    {
        $sheet->getRowDimension(1)->setRowHeight(42);
        $sheet->mergeCells("C1:{$this->lastColumn()}1");
        $this->writeText($sheet, 'C1', 'KARDEX DE MATERIA PRIMA');
        $sheet->getStyle('C1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 18, 'color' => ['rgb' => self::DARK]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $unit = $this->header['unit_name'] === null
            ? null
            : "{$this->header['unit_name']} ({$this->header['unit_symbol']})";

        foreach ([
            4 => ['Código', $this->header['code']],
            5 => ['Categoría', $this->header['category']],
            6 => ['Unidad', $unit],
            7 => ['Período', $this->header['period']],
            8 => ['Generado', $this->header['generated']],
        ] as $row => [$label, $value]) {
            $sheet->mergeCells("B{$row}:D{$row}");
            $this->writeText($sheet, "A{$row}", $label);
            $this->writeText($sheet, "B{$row}", $value);
        }

        $this->highlight($sheet, 'A4:A8');
    }

    /** Los totales del rango, también arriba: en un Kardex largo los del final quedan en otra hoja. */
    private function writeSummary(Worksheet $sheet): void
    {
        $this->writeText($sheet, 'F4', 'Resumen del período');
        $this->writeText($sheet, 'G4', $this->header['unit_symbol']);

        if ($this->withCosts) {
            $this->writeText($sheet, 'H4', 'Valor');
        }

        $lastColumn = $this->withCosts ? 'H' : 'G';
        $this->highlight($sheet, "F4:{$lastColumn}4");
        $sheet->getStyle("G4:{$lastColumn}4")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach ([
            5 => ['Saldo inicial', 'opening'],
            6 => ['Entradas', 'entries'],
            7 => ['Salidas', 'exits'],
            8 => ['Saldo final', 'closing'],
        ] as $row => [$label, $key]) {
            $this->writeText($sheet, "F{$row}", $label);
            $this->writeNumber($sheet, "G{$row}", $this->kardex['summary'][$key]['quantity']);
            $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode(self::QUANTITY);

            if ($this->withCosts) {
                $this->writeNumber($sheet, "H{$row}", $this->kardex['summary'][$key]['value']);
                $sheet->getStyle("H{$row}")->getNumberFormat()->setFormatCode(self::VALUE);
            }
        }

        $sheet->getStyle("F8:{$lastColumn}8")->getFont()->setBold(true);
    }

    /**
     * El encabezado, el saldo inicial, un movimiento por fila y los totales. Devuelve la última fila.
     */
    private function writeTable(Worksheet $sheet): int
    {
        ['opening' => $opening, 'entries' => $entries, 'exits' => $exits, 'closing' => $closing] = $this->kardex['summary'];
        $headingRow = $this->headingRow();
        $openingRow = $headingRow + 1;
        $totalsRow = $openingRow + count($this->kardex['movements']) + 1;

        foreach ($this->columns() as $index => [$heading]) {
            $this->writeText($sheet, $this->letter($index).$headingRow, $heading);
        }

        $this->writeRow($sheet, $openingRow, [
            $this->kardex['from'], 'Saldo inicial', null, null, null, null, ...$this->amounts(null, null, $opening),
        ]);

        foreach ($this->kardex['movements'] as $index => $movement) {
            $isEntry = $movement['type'] === 'entry';

            $this->writeRow($sheet, $openingRow + 1 + $index, [
                $movement['date'],
                $movement['kind_label'],
                $movement['document'],
                $movement['warehouse'],
                $movement['lot_number'],
                $movement['detail'],
                ...$this->amounts(
                    $isEntry ? $movement : null,
                    $isEntry ? null : $movement,
                    ['quantity' => $movement['balance'], 'value' => $movement['balance_value'] ?? null],
                ),
            ]);
        }

        $this->writeRow($sheet, $totalsRow, [
            null, null, null, null, null, null, ...$this->amounts($entries, $exits, $closing),
        ]);
        $sheet->mergeCells("A{$totalsRow}:F{$totalsRow}");
        $this->writeText($sheet, "A{$totalsRow}", 'Totales y saldo final');

        $this->styleTable($sheet, $headingRow, $openingRow, $totalsRow);

        return $totalsRow;
    }

    /**
     * Las cantidades de una fila en el orden de `columns()`. Los totales no llevan costo unitario.
     *
     * @param  array<string, mixed>|null  $entry
     * @param  array<string, mixed>|null  $exit
     * @param  array<string, mixed>  $balance
     * @return list<string|null>
     */
    private function amounts(?array $entry, ?array $exit, array $balance): array
    {
        return $this->withCosts
            ? [
                $entry['quantity'] ?? null, $entry['unit_cost'] ?? null, $entry['value'] ?? null,
                $exit['quantity'] ?? null, $exit['unit_cost'] ?? null, $exit['value'] ?? null,
                $balance['quantity'], $balance['value'],
            ]
            : [$entry['quantity'] ?? null, $exit['quantity'] ?? null, $balance['quantity']];
    }

    /**
     * @param  list<string|null>  $values
     */
    private function writeRow(Worksheet $sheet, int $row, array $values): void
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

    private function writeText(Worksheet $sheet, string $coordinate, ?string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
    }

    private function writeNumber(Worksheet $sheet, string $coordinate, string $value): void
    {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
    }

    /** Por rangos y no por celda: con miles de movimientos, celda por celda tarda mucho más. */
    private function styleTable(Worksheet $sheet, int $headingRow, int $openingRow, int $totalsRow): void
    {
        $lastColumn = $this->lastColumn();

        foreach ($this->columns() as $index => [, , $format]) {
            $column = $this->letter($index);
            $sheet->getStyle("{$column}{$openingRow}:{$column}{$totalsRow}")->getNumberFormat()->setFormatCode($format);
        }

        $sheet->getStyle("A{$headingRow}:{$lastColumn}{$totalsRow}")->applyFromArray([
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::LINE]]],
        ]);
        $sheet->getStyle("A{$openingRow}:A{$totalsRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $sheet->getStyle("F{$openingRow}:F{$totalsRow}")->getAlignment()->setWrapText(true);

        // El saldo en cantidad es la columna que se busca.
        $balanceColumn = $this->withCosts ? 'M' : 'I';
        $sheet->getStyle("{$balanceColumn}{$openingRow}:{$balanceColumn}{$totalsRow}")->getFont()->setBold(true);

        $this->darkHeading($sheet, "A{$headingRow}:{$lastColumn}{$headingRow}");
        $sheet->getRowDimension($headingRow)->setRowHeight(20);

        if ($this->withCosts) {
            foreach (['G' => ['I', 'ENTRADAS'], 'J' => ['L', 'SALIDAS'], 'M' => ['N', 'SALDO']] as $first => [$last, $group]) {
                $groupRow = $headingRow - 1;
                $sheet->mergeCells("{$first}{$groupRow}:{$last}{$groupRow}");
                $this->writeText($sheet, "{$first}{$groupRow}", $group);
                $this->darkHeading($sheet, "{$first}{$groupRow}:{$last}{$groupRow}");
                $sheet->getStyle("{$first}{$openingRow}:{$first}{$totalsRow}")->getBorders()->getLeft()
                    ->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::DARK);
            }
        }

        $sheet->getStyle("A{$openingRow}:{$lastColumn}{$openingRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::LIGHT]],
        ]);
        $this->highlight($sheet, "A{$totalsRow}:{$lastColumn}{$totalsRow}");
    }

    /** Carta horizontal a lo ancho de una hoja, con el encabezado de la tabla repetido en cada una. */
    private function preparePage(Worksheet $sheet, int $lastRow): void
    {
        $headingRow = $this->headingRow();

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setHorizontalCentered(true)
            ->setRowsToRepeatAtTopByStartAndEnd(self::HEADING_ROW, $headingRow)
            ->setPrintArea("A1:{$this->lastColumn()}{$lastRow}");
        $sheet->getPageMargins()->setTop(0.4)->setBottom(0.6)->setLeft(0.3)->setRight(0.3)->setHeader(0.3)->setFooter(0.3);
        // En el pie, «&» abre un código de Excel (&P, &N): uno del código de la MP se escribe doble.
        $code = str_replace('&', '&&', $this->header['code']);
        $sheet->getHeaderFooter()->setOddFooter("&LKardex {$code}&RPágina &P de &N");
        $sheet->setShowGridlines(false);
        $sheet->freezePane('A'.($headingRow + 1));
        $sheet->setSelectedCell('A1');
    }

    private function highlight(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => self::DARK]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::GREY]],
        ]);
    }

    private function darkHeading(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::DARK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    private function headingRow(): int
    {
        return $this->withCosts ? self::HEADING_ROW + 1 : self::HEADING_ROW;
    }

    private function letter(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index + 1);
    }

    private function lastColumn(): string
    {
        return $this->letter(count($this->columns()) - 1);
    }
}
