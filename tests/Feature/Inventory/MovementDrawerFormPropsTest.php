<?php

declare(strict_types=1);

use App\Enums\SystemRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\InventoryBatch;
use App\Models\RawMaterial;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;

use function Pest\Laravel\actingAs;

/*
 * Auditoría 3.6, INV-14 y PT-01. Los formularios de movimientos viven en un cajón y sus opciones (materias primas,
 * lotes, bodegas) son props opcionales: solo llegan en la recarga parcial que hace el cajón al abrirse. El 422 de un
 * envío inválido es una redirección a la página completa, que llega sin ellas, y el cajón desmontaba el formulario con
 * lo digitado y sin mostrar los errores. Estos tests simulan el protocolo del cliente: las opciones deben ser «once
 * props», para que el cliente conserve su copia en la respuesta del error.
 */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

/**
 * Cabeceras de una visita de Inertia hecha por el cliente.
 *
 * @param  array<string, string>  $extra
 * @return array<string, string>
 */
function drawerInertiaHeaders(array $extra = []): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ...$extra,
    ];
}

dataset('drawer movement forms', [
    'movimientos de MP' => [
        'inventory-movements',
        'Inventory/Movements/Index',
        [
            'rawMaterials' => 'inventory-movements:raw-materials',
            'batches' => 'inventory-movements:batches',
            'warehouses' => 'inventory-movements:warehouses',
            'suppliers' => 'inventory-movements:suppliers',
            'priceWarningFactor' => 'inventory-movements:price-warning-factor',
        ],
    ],
    'movimientos de PT' => [
        'finished-inventory-movements',
        'Inventory/FinishedMovements/Index',
        [
            'batches' => 'finished-inventory-movements:batches',
            'entryVariants' => 'finished-inventory-movements:entry-variants',
            'warehouses' => 'finished-inventory-movements:warehouses',
        ],
    ],
]);

it('keeps the drawer form options on the client when the submission fails validation', function (
    string $routePrefix,
    string $component,
    array $onceKeys,
) {
    $admin = User::factory()->create()->assignRole('admin');
    $props = array_keys($onceKeys);

    // 1. El cajón se abre: recarga parcial que trae las opciones y las declara como «once props».
    $reload = actingAs($admin)
        ->withHeaders(drawerInertiaHeaders([
            'X-Inertia-Partial-Component' => $component,
            'X-Inertia-Partial-Data' => implode(',', $props),
        ]))
        ->get(route("{$routePrefix}.index"));

    $reload->assertOk();
    foreach ($onceKeys as $prop => $key) {
        expect($reload->json('props'))->toHaveKey($prop)
            ->and($reload->json("onceProps.{$key}.prop"))->toBe($prop);
    }

    // 2. Envío vacío: el cliente declara que ya tiene las opciones y sigue la redirección del 422.
    $failed = actingAs($admin)
        ->flushHeaders()
        ->withHeaders(drawerInertiaHeaders([
            'X-Inertia-Except-Once-Props' => implode(',', array_values($onceKeys)),
        ]))
        ->from(route("{$routePrefix}.index"))
        ->followingRedirects()
        ->post(route("{$routePrefix}.store"), []);

    $failed->assertOk();
    expect($failed->json('component'))->toBe($component)
        ->and($failed->json('props.errors'))->toHaveKey('quantity');

    // El servidor no las reenvía, pero las sigue anunciando: así el cliente pone su copia y el formulario no se desmonta.
    foreach ($onceKeys as $prop => $key) {
        expect($failed->json('props'))->not->toHaveKey($prop)
            ->and($failed->json("onceProps.{$key}.prop"))->toBe($prop);
    }
})->with('drawer movement forms');

it('sends the price of the last lot of each raw material, even an exhausted one, only to whoever can register a purchase', function (): void {
    $warehouse = Warehouse::factory()->factory()->create();
    $bought = RawMaterial::factory()->create(['code' => 'A-1']);
    RawMaterial::factory()->create(['code' => 'B-2']);
    $lot = fn (string $date, string $price, string $remaining) => InventoryBatch::factory()->create([
        'raw_material_id' => $bought->id, 'warehouse_id' => $warehouse->id, 'entry_date' => $date,
        'unit_price' => $price, 'initial_quantity' => '10', 'remaining_quantity' => $remaining,
    ]);
    $lot('2026-11-20', '12000', '0');
    $lot('2026-10-01', '9000', '10');

    $props = fn (User $user): array => actingAs($user)
        ->withHeaders(drawerInertiaHeaders([
            'X-Inertia-Partial-Component' => 'Inventory/Movements/Index',
            'X-Inertia-Partial-Data' => 'rawMaterials,priceWarningFactor',
        ]))
        ->get(route('inventory-movements.index'))->assertOk()->json('props');

    $sent = $props(User::factory()->create()->assignRole('admin'));

    expect(array_column($sent['rawMaterials'], 'last_lot_price', 'code'))->toBe(['A-1' => '12000.0000', 'B-2' => null])
        ->and($sent['priceWarningFactor'])->toBe(config('production.purchase_price_warning_factor'))
        ->and($props(userWithRole(SystemRole::Production))['rawMaterials'][0])->not->toHaveKey('last_lot_price');
});

// Los lotes llevan su precio de compra: sin este control, Producción vería costos.
it('sends the lots of the current warehouse only, and only to whoever can register movements', function (): void {
    $current = Warehouse::factory()->factory()->create();
    $other = Warehouse::factory()->factory()->create();
    $rawMaterial = RawMaterial::factory()->create();
    foreach ([[$current, 'LOTE-PROPIO'], [$other, 'LOTE-AJENO']] as [$warehouse, $lotNumber]) {
        InventoryBatch::factory()->create([
            'raw_material_id' => $rawMaterial->id, 'warehouse_id' => $warehouse->id, 'lot_number' => $lotNumber, 'unit_price' => '9000',
        ]);
    }

    $response = function (SystemRole $role) use ($current) {
        $user = userWithRole($role);
        $user->warehouses()->attach($current->id, ['is_default' => true]);

        return actingAs($user)
            ->withHeaders(drawerInertiaHeaders([
                'X-Inertia-Partial-Component' => 'Inventory/Movements/Index',
                'X-Inertia-Partial-Data' => 'batches,currentWarehouseId',
            ]))
            ->get(route('inventory-movements.index'))->assertOk();
    };

    $admin = $response(SystemRole::Admin)->json('props');
    expect(array_column($admin['batches'], 'unit_price', 'lot_number'))->toBe(['LOTE-PROPIO' => '9000.0000']);

    // Con la misma bodega activa: si no recibe lotes es por el permiso, no por falta de bodega.
    $production = $response(SystemRole::Production)->json('props');
    expect($production['currentWarehouseId'])->toBe($current->id)
        ->and($production['batches'])->toBe([]);
});
