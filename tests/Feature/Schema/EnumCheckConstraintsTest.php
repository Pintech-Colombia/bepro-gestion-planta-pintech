<?php

declare(strict_types=1);

use App\Enums\AlertSeverity;
use App\Enums\FinishedInventoryMovementReason;
use App\Enums\FormulaLineCostingBasis;
use App\Enums\InventoryMovementType;
use App\Enums\PaintDevelopmentRequestStatus;
use App\Enums\PaymentMethod;
use App\Enums\ProductionOrderProductLineOrigin;
use App\Enums\ProductionOrderStatus;
use App\Enums\QrDocumentType;
use App\Enums\QuotationItemType;
use App\Enums\QuotationStatus;
use App\Enums\QuotationValidity;
use App\Enums\RawMaterialType;
use App\Enums\RemnantMovementType;
use App\Enums\RemnantStatus;
use App\Enums\SalesOrderPriority;
use App\Enums\SalesOrderStatus;
use App\Enums\WarehouseType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Cada columna de enum con los casos que admite su CHECK `{tabla}_{columna}_check`. Una columna con cast a un enum que no
 * esté aquí (ni en `enumColumnsWithoutCheck`) hace fallar la prueba: hay que crearle su CHECK en una migración. Las
 * columnas se descubren por el cast del modelo: una columna de enum sin cast no la ve (hoy no hay ninguna).
 *
 * @return array<string, list<BackedEnum>>
 */
function enumCheckColumns(): array
{
    return [
        'alerts.severity' => AlertSeverity::cases(),
        'finished_inventory_movements.reason' => FinishedInventoryMovementReason::cases(),
        'finished_inventory_movements.type' => InventoryMovementType::cases(),
        'formula_details.costing_basis' => FormulaLineCostingBasis::cases(),
        'inventory_movements.type' => InventoryMovementType::cases(),
        'paint_development_requests.status' => PaintDevelopmentRequestStatus::cases(),
        // Los productos no llevan certificado de calidad: ese documento sale de la OP (`qr_documents`).
        'product_documents.document_type' => [QrDocumentType::TechnicalDataSheet, QrDocumentType::SafetyDataSheet],
        'production_order_product_lines.origin' => ProductionOrderProductLineOrigin::cases(),
        'production_orders.status' => ProductionOrderStatus::cases(),
        'production_remnant_movements.type' => RemnantMovementType::cases(),
        'production_remnants.status' => RemnantStatus::cases(),
        'qr_documents.document_type' => QrDocumentType::cases(),
        'quotation_items.type' => QuotationItemType::cases(),
        'quotations.payment_method' => PaymentMethod::cases(),
        'quotations.status' => QuotationStatus::cases(),
        'quotations.validity_days' => QuotationValidity::cases(),
        'raw_material_categories.type' => RawMaterialType::cases(),
        'sales_orders.priority' => SalesOrderPriority::cases(),
        'sales_orders.status' => SalesOrderStatus::cases(),
        'warehouses.type' => WarehouseType::cases(),
    ];
}

/**
 * Columnas de enum que todavía no tienen CHECK, con el porqué.
 *
 * @return array<string, string>
 */
function enumColumnsWithoutCheck(): array
{
    return [
        'alerts.type' => 'El CHECK llega con el paso de los valores al inglés (auditoría de enums, PR 4)',
    ];
}

/**
 * Los valores que admite un CHECK `columna IN (...)`, tal como lo devuelve `pg_get_constraintdef`:
 * `CHECK (((status)::text = ANY (ARRAY[('draft'::character varying)::text, ...])))` o `... ANY (ARRAY[30, 45, 60])`.
 *
 * @return list<string>
 */
function checkConstraintValues(string $definition): array
{
    expect(preg_match('/ARRAY\[(.*)\]/s', $definition, $array))->toBe(1, "CHECK sin lista de valores: {$definition}");
    preg_match_all("/'([^']*)'|\b(\d+)\b/", $array[1], $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

    return array_map(fn (array $match): string => $match[1] ?? $match[2], $matches);
}

test('el CHECK de cada columna de enum admite exactamente los casos del enum', function (): void {
    foreach (enumCheckColumns() as $qualified => $cases) {
        [$table, $column] = explode('.', $qualified, 2);

        $definition = DB::scalar(
            'SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE contype = ? AND conrelid = ?::regclass AND conname = ?',
            ['c', $table, "{$table}_{$column}_check"],
        );

        expect($definition)->not->toBeNull("Falta el CHECK {$table}_{$column}_check");
        expect(checkConstraintValues($definition))->toEqualCanonicalizing(
            array_map(fn (BackedEnum $case): string => (string) $case->value, $cases),
            "El CHECK de {$qualified} no coincide con el enum",
        );
    }
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'Los CHECK de enum solo existen en PostgreSQL (job del CI)');

test('toda columna con cast a un enum tiene su CHECK', function (): void {
    $checked = enumCheckColumns();
    $exempt = enumColumnsWithoutCheck();
    $found = [];

    foreach (File::files(app_path('Models')) as $file) {
        $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

        if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $model = new $class;

        foreach ($model->getCasts() as $column => $cast) {
            if (! is_string($cast) || ! enum_exists($cast) || ! is_subclass_of($cast, BackedEnum::class)) {
                continue;
            }

            $qualified = $model->getTable().'.'.$column;
            $found[] = $qualified;

            if (array_key_exists($qualified, $exempt)) {
                continue;
            }

            expect($checked)->toHaveKey($qualified, message: "{$qualified} tiene cast a {$cast} pero no está en enumCheckColumns()");
            expect($checked[$qualified][0])->toBeInstanceOf($cast, "{$qualified} declara otro enum que su cast");
        }
    }

    // Ninguna entrada sobra: cada una corresponde a un cast real.
    expect(array_diff([...array_keys($checked), ...array_keys($exempt)], $found))->toBe([]);
});
