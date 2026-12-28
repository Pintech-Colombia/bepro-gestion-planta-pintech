<?php

declare(strict_types=1);

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Hoja «Movimiento» del mes: una fila por MP que se movió. Sin costos y sin total, que sumaría kilos con unidades.
 */
class RawMaterialMonthlySummarySheet extends ReportSheetExport
{
    private const HEADING_ROW = 11;

    /** El 0 se ve como un guion: la mayoría no tiene compras ni ajustes, y así resalta lo que sí se movió. */
    private const MOVED = self::QUANTITY.';-'.self::QUANTITY.';"–"';

    /**
     * @param  list<array<string, string|null>>  $rows
     * @param  array{month: string, period: string, generated: string}  $header
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $header,
    ) {}

    public function title(): string
    {
        return 'Movimiento';
    }

    protected function columns(): array
    {
        return [
            ['Código', 19, self::TEXT],
            ['Familia', 26, self::TEXT],
            ['Unidad', 9, self::TEXT],
            ['Saldo inicial', 16, self::QUANTITY],
            ['Compras', 16, self::MOVED],
            ['Ajustes (+)', 16, self::MOVED],
            ['Salidas', 16, self::MOVED],
            ['Saldo final', 16, self::QUANTITY],
        ];
    }

    protected function writeSheet(Worksheet $sheet): void
    {
        $this->writeTitle($sheet, 'MOVIMIENTO DE MATERIA PRIMA DEL MES');
        $this->writeHeaderLines($sheet, [
            4 => ['Periodo', $this->header['period']],
            5 => ['Incluye', 'Solo las materias primas que se movieron: '.count($this->rows).'. No van las que no controlan inventario.'],
            6 => ['Ajustes (+)', 'Lo que se devolvió a un lote que ya existía, casi siempre para corregir una salida.'],
            7 => ['Salidas', 'Todas: consumos y salidas manuales, también las que corrigen una compra mal digitada.'],
            8 => ['Generado', $this->header['generated']],
        ]);

        $lastRow = $this->writePlainTable($sheet, self::HEADING_ROW, array_map(fn (array $row): array => [
            $row['code'], $row['family'], $row['unit_symbol'], $row['opening'],
            $row['purchases'], $row['adjustments'], $row['exits'], $row['closing'],
        ], $this->rows));

        // Lo que registra contabilidad.
        $sheet->getStyle('G'.self::HEADING_ROW.":G{$lastRow}")->getFont()->setBold(true);
        $this->preparePage($sheet, self::HEADING_ROW, self::HEADING_ROW, $lastRow, "Movimiento de MP · {$this->header['month']}");
    }
}
