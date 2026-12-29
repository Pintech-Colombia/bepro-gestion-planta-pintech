<?php

declare(strict_types=1);

use App\Enums\FinishedInventoryMovementReason;
use App\Enums\InventoryMovementType;
use App\Enums\SystemRole;
use App\Services\Inventory\ManualInventoryMovementService;
use App\Support\EnumOptions;
use Illuminate\Support\Arr;

/*
 * Auditoría 3.6, PR 10 (PT-02): el servidor aceptaba una entrada manual con razón «Producción» (+50 unidades sin OP ni
 * costo). Solo la crea completar una orden. Las razones manuales de cada tipo son las que el controlador manda al
 * cajón.
 */

it('does not accept a manual entry with the production reason', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->postJson(route('finished-inventory-movements.store'), [
        'type' => 'entry',
        'reason' => 'production',
    ])->assertJsonValidationErrors(['reason']);
});

it('keeps accepting the reasons the form offers', function (string $type, string $reason): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->postJson(route('finished-inventory-movements.store'), ['type' => $type, 'reason' => $reason])
        ->assertJsonMissingValidationErrors(['reason']);
})->with([
    ['entry', 'return'],
    ['entry', 'adjustment'],
    ['exit', 'sale'],
    ['exit', 'sample'],
    ['exit', 'deterioration'],
    ['exit', 'adjustment'],
]);

it('does not accept the reasons of the other direction', function (string $type, string $reason): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->postJson(route('finished-inventory-movements.store'), ['type' => $type, 'reason' => $reason])
        ->assertJsonValidationErrors(['reason']);
})->with([
    ['entry', 'sale'],
    ['entry', 'deterioration'],
    ['exit', 'return'],
    ['exit', 'production'],
    // Es la salida automática del lote que una OP usa como ingrediente, al completarla.
    ['exit', 'transformation'],
]);

it('accepts a transfer sent as an exit, which is how the form sends it', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->postJson(route('finished-inventory-movements.store'), ['type' => 'exit', 'reason' => 'transfer'])
        ->assertJsonMissingValidationErrors(['reason']);
});

it('does not ask for a type when the reason is a transfer', function (): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->postJson(route('finished-inventory-movements.store'), ['reason' => 'transfer'])
        ->assertJsonMissingValidationErrors(['type', 'reason']);
});

it('offers in the drawer exactly the reasons the form request accepts', function (string $type, string $prop): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $offered = $this->get(route('finished-inventory-movements.index'))->assertOk()->inertiaProps($prop);

    expect(array_map(fn (array $option): array => Arr::except($option, 'requires_note'), $offered))->toBe(EnumOptions::for(
        FinishedInventoryMovementReason::manualReasonsFor(InventoryMovementType::from($type)),
    ));

    $offeredValues = array_column($offered, 'value');

    // El traslado tiene su propio cajón (se envía como salida con destino): no es una razón que se elija.
    foreach (FinishedInventoryMovementReason::cases() as $reason) {
        if ($reason === FinishedInventoryMovementReason::Transfer) {
            continue;
        }

        $response = $this->postJson(route('finished-inventory-movements.store'), [
            'type' => $type,
            'reason' => $reason->value,
        ]);

        in_array($reason->value, $offeredValues, true)
            ? $response->assertJsonMissingValidationErrors(['reason'])
            : $response->assertJsonValidationErrors(['reason']);
    }
})->with([
    'entrada' => ['entry', 'entryReasonOptions'],
    'salida' => ['exit', 'exitReasonOptions'],
]);

it('asks for a note exactly with the reasons the drawer marks, and only an adjustment needs it', function (string $type, string $prop): void {
    actingAsRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $offered = $this->get(route('finished-inventory-movements.index'))->assertOk()->inertiaProps($prop);

    foreach ($offered as $option) {
        $post = fn (?string $notes) => $this->postJson(route('finished-inventory-movements.store'), [
            'type' => $type,
            'reason' => $option['value'],
            'notes' => $notes,
        ]);

        expect($option['requires_note'])->toBe($option['value'] === 'adjustment');

        $option['requires_note']
            ? $post('   ')->assertJsonValidationErrors(['notes' => __(ManualInventoryMovementService::REASON_REQUIRED_MESSAGE)])
            : $post(null)->assertJsonMissingValidationErrors(['notes']);

        $post('Conteo')->assertJsonMissingValidationErrors(['notes']);
    }
})->with([
    'entrada' => ['entry', 'entryReasonOptions'],
    'salida' => ['exit', 'exitReasonOptions'],
]);
