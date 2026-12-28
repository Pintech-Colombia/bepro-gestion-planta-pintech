<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\RawMaterialFamily;
use App\Models\Supplier;
use App\Services\Inventory\RawMaterialStockService;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * La plantilla canónica que lee `BaseDataImporter`, con lo que hay hoy en esta base: sirve para arrancar otra vacía con
 * las existencias al día. Cada lote va con su saldo actual, su precio y su fecha; el historial de movimientos no va.
 *
 * Solo lo activo, más lo inactivo que use una MP o un lote que sí va (sin eso no cargaría). El importador lo crea todo
 * activo.
 */
final class BaseDataExporter
{
    public function __construct(
        private readonly RawMaterialStockService $stock,
    ) {}

    /**
     * @return array<string, int> Las filas de cada hoja.
     */
    public function write(string $path): array
    {
        $sheets = $this->rows();
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);

        foreach (BaseDataImporter::SHEETS as $title => $columns) {
            $columns = [...$columns, ...(BaseDataImporter::OPTIONAL_COLUMNS[$title] ?? [])];
            $sheet = $book->createSheet()->setTitle($title);
            $sheet->fromArray($columns);

            foreach ($sheets[$title] as $index => $data) {
                foreach ($columns as $position => $column) {
                    // Todo como texto: el importador lo lee tal cual, sin pasar por un número de Excel.
                    $sheet->setCellValueExplicit([$position + 1, $index + 2], (string) $data[$column], DataType::TYPE_STRING);
                }
            }
        }

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return array_map(count(...), $sheets);
    }

    /**
     * @return array<string, list<array<string, string|int|null>>>
     */
    private function rows(): array
    {
        $materials = $this->stock->materialsWithLots(RawMaterial::query());
        $lots = $materials->flatMap(fn (RawMaterial $material): Collection => $material->inventoryBatches
            ->map(fn (InventoryBatch $lot): array => [$material, $lot]));

        $categories = RawMaterialCategory::query()
            ->with('family')
            ->where('is_active', true)
            ->orWhereIn('id', $materials->pluck('category_id')->filter()->unique())
            ->orderBy('id')
            ->get();

        return [
            'Familias' => $this->list(RawMaterialFamily::query()
                ->where('is_active', true)
                ->orWhereIn('id', $categories->pluck('family_id')->filter()->unique())
                ->orderBy('id')
                ->get()
                ->map(fn (RawMaterialFamily $family): array => [
                    'nombre' => $family->name,
                    'descripcion' => $family->description,
                    'tolerancia_consumo' => $this->number($family->consumption_tolerance_percentage),
                ])),
            'Categorias' => $this->list($categories->map(fn (RawMaterialCategory $category): array => [
                'nombre' => $category->name,
                'familia' => $category->family?->name,
                'tipo' => $category->type->value,
            ])),
            'Proveedores' => $this->list(Supplier::query()
                ->where('is_active', true)
                ->orWhereIn('id', $lots->map(fn (array $pair): ?int => $pair[1]->supplier_id)->filter()->unique())
                ->orderBy('id')
                ->get()
                ->map(fn (Supplier $supplier): array => [
                    'nombre' => $supplier->name,
                    'notas' => $supplier->notes,
                ])),
            'Materias primas' => $this->list($materials->map(fn (RawMaterial $material): array => [
                'codigo' => $material->code,
                'familia' => $material->category?->family?->name,
                'categoria' => $material->category?->name,
                'unidad' => $material->unitOfMeasure->code,
                'stock_minimo' => $this->number($material->minimum_stock),
                'dias_alerta' => $material->alert_days_before_expiry,
                'controla_inventario' => $material->tracks_inventory ? 'SI' : 'NO',
                // Con control de inventario, el precio lo ponen los lotes.
                'precio_manual' => $material->tracks_inventory ? null : $this->number($material->current_price),
                // Agotada: ningún lote lleva su último precio, que el sistema conserva para los costos.
                'precio_referencia' => $material->tracks_inventory && $material->inventoryBatches->isEmpty()
                    ? $this->number($material->current_price)
                    : null,
                'sustancia_controlada' => $material->is_controlled_substance ? 'SI' : 'NO',
            ])),
            // En orden FIFO: al cargarlos en este orden, los de un mismo día conservan su turno.
            'Lotes iniciales' => $this->list($lots->map(fn (array $pair): array => [
                'codigo_mp' => $pair[0]->code,
                'cantidad' => $this->number($pair[1]->remaining_quantity),
                'precio' => $this->number($pair[1]->unit_price),
                'fecha_entrada' => $pair[1]->entry_date->toDateString(),
                'vencimiento' => $pair[1]->expiry_date?->toDateString(),
                'proveedor' => $pair[1]->supplier?->name,
            ])),
        ];
    }

    /**
     * @param  Collection<int, array<string, string|int|null>>  $rows
     * @return list<array<string, string|int|null>>
     */
    private function list(Collection $rows): array
    {
        return array_values($rows->all());
    }

    /** Sin los ceros que agrega la columna: guarda «11900.0000» y el importador acepta hasta 2 decimales en un precio. */
    private function number(?string $value): ?string
    {
        return $value !== null && str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
