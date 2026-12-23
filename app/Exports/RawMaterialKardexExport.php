<?php

declare(strict_types=1);

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * El Kardex de una MP en Excel (`RawMaterialKardexService::complete()`). Los saldos llegan calculados, sin fórmulas.
 *
 * Sin costos, la hoja pierde esas columnas: no quedan vacías ni ocultas.
 */
class RawMaterialKardexExport extends ReportSheetExport
{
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
    ) {}

    public function title(): string
    {
        return 'Kardex';
    }

    protected function writeSheet(Worksheet $sheet): void
    {
        $this->writeTitle($sheet, 'KARDEX DE MATERIA PRIMA');
        $this->writeHeader($sheet);
        $this->writeSummary($sheet);
        $lastRow = $this->writeTable($sheet);
        $this->preparePage($sheet, self::HEADING_ROW, $this->headingRow(), $lastRow, "Kardex {$this->header['code']}");
    }

    protected function columns(): array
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

    private function headingRow(): int
    {
        return $this->withCosts ? self::HEADING_ROW + 1 : self::HEADING_ROW;
    }
}
