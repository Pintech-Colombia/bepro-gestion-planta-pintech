<?php

declare(strict_types=1);

use App\Models\Formula;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\QrCodes\QualityInspectionCertificateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();

    $unitOfMeasure = UnitOfMeasure::create([
        'code' => 'L-CERT',
        'name' => 'Litro Cert',
        'symbol' => 'L',
    ]);

    $category = ProductCategory::create(['name' => 'Pinturas Cert']);

    $this->product = Product::create([
        'name' => 'Producto Cert Unit',
        'category_id' => $category->id,
        'unit_of_measure_id' => $unitOfMeasure->id,
        'current_cost' => 10,
        'cif_percentage' => 20,
        'current_price' => 12,
        'price_threshold' => 5,
    ]);

    $this->formula = Formula::create([
        'product_id' => $this->product->id,
        'version' => 1,
        'is_active' => true,
        'created_by' => $this->user->id,
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Planta Cert Unit',
        'city' => 'Cali',
        'type' => 'factory',
        'is_active' => true,
    ]);
});

test('it uses lot_number for quality certificate lot when present', function () {
    $order = ProductionOrder::create([
        'order_number' => 'OP-2026-0001',
        'lot_number' => 1620,
        'product_id' => $this->product->id,
        'formula_id' => $this->formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 10,
        'status' => 'pending',
        'planned_date' => now(),
        'created_by' => $this->user->id,
    ]);

    $payload = app(QualityInspectionCertificateService::class)->buildPayload($order);

    expect($payload['lot'])->toBe(1620)
        ->and($payload['certificate_number'])->toBe('CC-1620');
});

test('a numeric test appears on the certificate only if it has a limit or a measurement', function (array $limits, array $results, array $expectedTests) {
    $this->product->update($limits);
    $order = ProductionOrder::create([
        'order_number' => 'OP-2026-0002',
        'lot_number' => 1621,
        'product_id' => $this->product->id,
        'formula_id' => $this->formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 10,
        'status' => 'completed',
        'planned_date' => now(),
        'created_by' => $this->user->id,
        ...$results,
    ]);

    $tests = app(QualityInspectionCertificateService::class)->buildPayload($order)['tests'];

    expect(array_column($tests, 'name'))->toBe($expectedTests)
        ->and(array_keys($tests))->toBe(array_keys($expectedTests));
})->with([
    'sin límites ni medición: solo la apariencia' => [[], [], ['APARIENCIA']],
    'sin límites pero medida: no se calla el resultado' => [[], ['viscosity_ku' => 100], ['VISCOSIDAD', 'APARIENCIA']],
    'con mínimo y máximo, sin medición' => [
        ['quality_viscosity_lower' => 90, 'quality_viscosity_upper' => 110],
        [],
        ['VISCOSIDAD', 'APARIENCIA'],
    ],
    'con un solo límite se conserva' => [
        ['quality_fineness_lower' => 5, 'quality_solids_upper' => 60],
        [],
        ['FINURA HEGMAN', 'SÓLIDOS', 'APARIENCIA'],
    ],
]);

test('the certificate prints each result, limit and date in its place', function () {
    $this->product->update([
        'quality_viscosity_lower' => '90',
        'quality_viscosity_upper' => '110',
        'quality_fineness_lower' => '5',
        'quality_fineness_upper' => '7.5',
        'quality_solids_lower' => '55',
        'quality_solids_upper' => '65',
    ]);
    $order = ProductionOrder::create([
        'order_number' => 'OP-2026-0003',
        'lot_number' => 1622,
        'product_id' => $this->product->id,
        'formula_id' => $this->formula->id,
        'warehouse_id' => $this->warehouse->id,
        'quantity' => 10,
        'status' => 'completed',
        'planned_date' => now(),
        'created_by' => $this->user->id,
        'viscosity_ku' => '101.5',
        'grinding_hg' => '6',
        'quality_solids' => '60.2',
    ]);
    // 01:30 UTC del 5 de octubre = 20:30 del 4 de octubre en Bogotá.
    $order->forceFill(['created_at' => CarbonImmutable::parse('2026-10-05 01:30:00', 'UTC')])->save();

    $payload = app(QualityInspectionCertificateService::class)->buildPayload($order->fresh());

    expect($payload['tests'])->toBe([
        ['name' => 'VISCOSIDAD', 'unit' => 'KU', 'result' => '101,5', 'lower_limit' => '90,0', 'upper_limit' => '110,0'],
        ['name' => 'FINURA HEGMAN', 'unit' => 'HEGMAN', 'result' => '6,0', 'lower_limit' => '5,0', 'upper_limit' => '7,5'],
        ['name' => 'SÓLIDOS', 'unit' => '%', 'result' => '60,2', 'lower_limit' => '55,0', 'upper_limit' => '65,0'],
        ['name' => 'APARIENCIA', 'unit' => 'CUALITATIVA', 'result' => 'OK', 'lower_limit' => 'NO SEPARACIÓN', 'upper_limit' => 'AP. COLOR ESTABLE'],
    ])
        ->and($payload['manufacturing_date'])->toBe('04/10/2026')
        // Un año después, menos un día.
        ->and($payload['verification_date'])->toBe('03/10/2027');

    $this->view('pdf.quality-inspection-certificate', ['certificate' => $payload, 'logoBase64' => null, 'signatureBase64' => null])
        ->assertSeeTextInOrder([
            'LOTE:', '1622 del 04/10/2026',
            'RESULTADO', 'LÍMITE INFERIOR', 'LÍMITE SUPERIOR',
            'VISCOSIDAD', 'KU', '101,5', '90,0', '110,0',
            'FINURA HEGMAN', 'HEGMAN', '6,0', '5,0', '7,5',
            'SÓLIDOS', '%', '60,2', '55,0', '65,0',
            'APARIENCIA', 'CUALITATIVA', 'OK', 'NO SEPARACIÓN', 'AP. COLOR ESTABLE',
            'FECHA DE FABRICACIÓN:', '04/10/2026',
            'FECHA DE VERIFICACIÓN:', '03/10/2027',
        ]);
});
