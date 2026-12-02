<?php

declare(strict_types=1);

use App\Models\Alert;
use App\Models\FinishedInventoryMovement;
use App\Models\FormulaDetail;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\PaintDevelopmentRequest;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\ProductionOrderLineAdjustment;
use App\Models\ProductionOrderPackagingPlan;
use App\Models\ProductionRemnant;
use App\Models\ProductionRemnantMovement;
use App\Models\QrCode;
use App\Models\QrDocument;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RawMaterial;
use App\Models\RemnantConsumption;
use App\Models\ShrinkWrap;
use App\Models\ShrinkWrapItem;
use App\Models\User;
use Spatie\Activitylog\Traits\LogsActivity;

/** Modelos que no registran auditoría, con la razón. Agregar uno exige justificarlo aquí. */
const AUDIT_EXEMPT_MODELS = [
    Alert::class => 'La crea el sistema; la fila misma guarda quién la resolvió y cuándo',
    ProductionCost::class => 'Lo calcula el sistema (recálculo o al completar la OP); ninguna persona lo escribe',
    ShrinkWrapItem::class => 'Sale de la receta del tipo al registrar el termoencogido, que ya se audita; no se edita',
];

const AUDIT_WHO = 'Quién y cuándo: lo guarda el propio registro de auditoría';
const AUDIT_CALCULATED = 'Lo calcula o lo toma el sistema; nadie lo escribe';
const AUDIT_FIXED = 'Se fija al crear y ninguna pantalla lo cambia';
const AUDIT_LEDGER = 'Movimiento que nunca se edita ni se borra: la fila es el registro';
const AUDIT_REMNANT_MOVEMENT = 'Cada cambio queda como movimiento del saldo';
const AUDIT_FILE = 'Dato interno del archivo; nombre y versión sí se registran';
const AUDIT_IN_DESCRIPTION = 'Va en la descripción del registro';

/** Columnas que no se auditan en ningún modelo. */
const AUDIT_EXCLUDED_EVERYWHERE = ['created_by' => AUDIT_WHO];

/** Columnas asignables que su modelo no audita, con la razón. Una columna nueva se audita o se justifica aquí. */
const AUDIT_EXCLUDED_ATTRIBUTES = [
    FinishedInventoryMovement::class => [
        'finished_product_batch_id' => AUDIT_LEDGER,
        'cost_price' => AUDIT_LEDGER,
        'movement_date' => AUDIT_LEDGER,
        'notes' => AUDIT_LEDGER,
    ],
    FormulaDetail::class => [
        'step_order' => AUDIT_IN_DESCRIPTION,
    ],
    InventoryBatch::class => [
        'raw_material_id' => AUDIT_FIXED,
        'warehouse_id' => AUDIT_FIXED,
        'entry_date' => AUDIT_FIXED,
    ],
    InventoryMovement::class => [
        'warehouse_id' => AUDIT_LEDGER,
        'batch_id' => AUDIT_LEDGER,
        'movement_date' => AUDIT_LEDGER,
        'notes' => AUDIT_LEDGER,
    ],
    PaintDevelopmentRequest::class => [
        'schema_version' => AUDIT_FIXED,
        'reviewed_by' => AUDIT_WHO,
        'reviewed_at' => AUDIT_WHO,
    ],
    Product::class => [
        'current_cost' => AUDIT_CALCULATED,
        'current_price' => AUDIT_CALCULATED,
    ],
    ProductDocument::class => [
        'file_path' => AUDIT_FILE,
        'file_size' => AUDIT_FILE,
        'mime_type' => AUDIT_FILE,
        'uploaded_by' => AUDIT_WHO,
    ],
    ProductionOrder::class => [
        'product_id' => AUDIT_FIXED,
        'formula_id' => AUDIT_FIXED,
        'warehouse_id' => AUDIT_FIXED,
        'yield_real_quantity' => AUDIT_CALCULATED,
        'yield_theoretical_quantity' => AUDIT_CALCULATED,
        'yield_variance_quantity' => AUDIT_CALCULATED,
        'remnant_quantity_gallons' => AUDIT_CALCULATED,
        'cif_percentage' => AUDIT_CALCULATED,
        'cif_percentage_estimated' => AUDIT_CALCULATED,
        'consumption_tolerance_percentage' => AUDIT_CALCULATED,
        'submitted_by' => AUDIT_WHO,
        'submitted_at' => AUDIT_WHO,
        'reviewed_by' => AUDIT_WHO,
        'reviewed_at' => AUDIT_WHO,
    ],
    ProductionOrderDetail::class => [
        'production_order_id' => AUDIT_IN_DESCRIPTION,
        'raw_material_id' => AUDIT_IN_DESCRIPTION,
        'batch_id' => AUDIT_FIXED,
        'step_order' => AUDIT_FIXED,
        'planned_quantity' => AUDIT_FIXED,
        'conversion_factor' => AUDIT_FIXED,
        'unit_cost' => AUDIT_CALCULATED,
        'total_cost' => AUDIT_CALCULATED,
        'consumption_tolerance_percentage' => AUDIT_CALCULATED,
    ],
    ProductionOrderLineAdjustment::class => [
        'production_order_id' => AUDIT_IN_DESCRIPTION,
    ],
    ProductionOrderPackagingPlan::class => [
        'production_order_id' => AUDIT_IN_DESCRIPTION,
        'package_raw_material_id' => AUDIT_CALCULATED,
    ],
    ProductionRemnant::class => [
        'warehouse_id' => AUDIT_FIXED,
        'original_quantity_gallons' => AUDIT_FIXED,
        'original_quantity_kg' => AUDIT_FIXED,
        'density_kg_per_gallon' => AUDIT_CALCULATED,
        'cost_per_gallon' => AUDIT_CALCULATED,
        'available_quantity_gallons' => AUDIT_REMNANT_MOVEMENT,
        'available_quantity_kg' => AUDIT_REMNANT_MOVEMENT,
        'status' => AUDIT_REMNANT_MOVEMENT,
        'notes' => AUDIT_REMNANT_MOVEMENT,
    ],
    ProductionRemnantMovement::class => [
        'remnant_consumption_id' => AUDIT_LEDGER,
        'production_order_batch_consumption_id' => AUDIT_LEDGER,
        'user_id' => AUDIT_WHO,
    ],
    QrCode::class => [
        'production_order_id' => AUDIT_IN_DESCRIPTION,
        'product_id' => AUDIT_FIXED,
        'token' => AUDIT_FIXED,
        'url' => AUDIT_FIXED,
    ],
    QrDocument::class => [
        'file_path' => AUDIT_FILE,
        'file_size' => AUDIT_FILE,
        'mime_type' => AUDIT_FILE,
    ],
    Quotation::class => [
        'iva_amount' => AUDIT_CALCULATED,
        'convert_to_order_id' => 'El pedido que se crea registra de qué cotización salió',
    ],
    QuotationItem::class => [
        'quotation_id' => AUDIT_IN_DESCRIPTION,
        'product_id' => AUDIT_IN_DESCRIPTION,
        'list_unit_price' => AUDIT_CALCULATED,
        'subtotal' => AUDIT_CALCULATED,
        'sort_order' => 'Solo la posición de la línea',
    ],
    RawMaterial::class => [
        'previous_price' => AUDIT_CALCULATED,
    ],
    RemnantConsumption::class => [
        'target_order_id' => AUDIT_IN_DESCRIPTION,
        'production_order_product_line_id' => AUDIT_FIXED,
        'consumed_cost' => AUDIT_CALCULATED,
        'quantity_gallons' => AUDIT_CALCULATED,
        'applied_at' => AUDIT_CALCULATED,
        'consumed_by' => AUDIT_WHO,
        'consumed_at' => AUDIT_WHO,
    ],
    ShrinkWrap::class => [
        'total_cost' => AUDIT_CALCULATED,
    ],
    User::class => [
        'password' => 'Nunca se guarda; el restablecimiento se registra aparte (LogPasswordReset)',
    ],
];

test('todo modelo que no esté exento usa LogsActivity', function () {
    $models = appModelClasses();
    $errors = [];

    foreach ($models as $class) {
        if (! array_key_exists($class, AUDIT_EXEMPT_MODELS) && ! in_array(LogsActivity::class, class_uses_recursive($class), true)) {
            $errors[] = "{$class} no registra auditoría: agrégale LogsActivity o justifícalo en AUDIT_EXEMPT_MODELS.";
        }
    }

    expect($models)->not->toBeEmpty()
        ->and($errors)->toBe([], implode(PHP_EOL, $errors));
});

test('ningún modelo exento usa LogsActivity y todos existen', function () {
    $models = appModelClasses();
    $errors = [];

    foreach (array_keys(AUDIT_EXEMPT_MODELS) as $class) {
        if (! in_array($class, $models, true)) {
            $errors[] = "{$class} ya no existe en app/Models: quítalo de AUDIT_EXEMPT_MODELS.";
        } elseif (in_array(LogsActivity::class, class_uses_recursive($class), true)) {
            $errors[] = "{$class} ya registra auditoría: quítalo de AUDIT_EXEMPT_MODELS.";
        }
    }

    expect($errors)->toBe([], implode(PHP_EOL, $errors));
});

/** @return list<string> Las columnas asignables que el modelo no audita. */
function unauditedAttributes(string $class): array
{
    $model = new $class;

    return array_values(array_diff($model->getFillable(), $model->attributesToBeLogged()));
}

test('toda columna asignable de un modelo auditado se registra o está excluida con su razón', function () {
    $errors = [];

    foreach (array_diff(appModelClasses(), array_keys(AUDIT_EXEMPT_MODELS)) as $class) {
        $excluded = [...AUDIT_EXCLUDED_EVERYWHERE, ...(AUDIT_EXCLUDED_ATTRIBUTES[$class] ?? [])];

        foreach (array_diff(unauditedAttributes($class), array_keys($excluded)) as $attribute) {
            $errors[] = "{$class}::{$attribute} no se audita: agrégala a getActivitylogOptions o justifícala en AUDIT_EXCLUDED_ATTRIBUTES.";
        }
    }

    expect($errors)->toBe([], implode(PHP_EOL, $errors));
});

test('ninguna columna excluida de la auditoría sobra', function () {
    $errors = [];

    foreach (AUDIT_EXCLUDED_ATTRIBUTES as $class => $attributes) {
        foreach (array_diff(array_keys($attributes), unauditedAttributes($class)) as $attribute) {
            $errors[] = "{$class}::{$attribute} ya se audita o ya no es asignable: quítala de AUDIT_EXCLUDED_ATTRIBUTES.";
        }
    }

    expect($errors)->toBe([], implode(PHP_EOL, $errors));
});
