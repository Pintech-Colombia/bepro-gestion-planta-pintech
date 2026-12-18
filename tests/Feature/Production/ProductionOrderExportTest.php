<?php

declare(strict_types=1);

use App\Actions\Production\BuildProductionOrderExportDataAction;
use App\Actions\Production\BuildProductionOrderPdfMaterialsAction;
use App\Actions\Production\BuildProductionOrderShowDataAction;
use App\Enums\ProductionOrderStatus;
use App\Enums\SystemRole;
use App\Exports\ProductionOrderExport;
use App\Models\Formula;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderDetail;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    test()->seed(RolePermissionSeeder::class);
});

function createExportTestDependencies(): array
{
    $category = ProductCategory::create(['name' => 'Pinturas Export']);
    $rmCategory = RawMaterialCategory::create([
        'name' => 'MP Export Test',
        'is_active' => true,
    ]);
    $uom = UnitOfMeasure::create([
        'code' => 'gal-exp',
        'name' => 'Galón',
        'symbol' => 'gal',
    ]);
    // La materia prima en kilos: el PDF reparte lo planeado en columnas de kilos y gramos.
    $kilogram = UnitOfMeasure::create([
        'code' => 'kg-exp',
        'name' => 'Kilogramo',
        'symbol' => 'kg',
        'to_kg_conversion' => 1,
    ]);

    $user = User::create([
        'name' => 'Export Test User',
        'email' => 'export-test@example.com',
        'password' => Hash::make('password'),
    ]);
    $user->assignRole(SystemRole::Production->value);

    $product = Product::create([
        'name' => 'Pintura Export Test',
        'category_id' => $category->id,
        'unit_of_measure_id' => $uom->id,
        'current_cost' => 35,
        'cif_percentage' => 25,
        'current_price' => 43.75,
        'price_threshold' => 5,
    ]);

    $formula = Formula::create([
        'product_id' => $product->id,
        'version' => 1,
        'is_active' => true,
        'created_by' => $user->id,
    ]);

    $warehouse = Warehouse::create([
        'name' => 'Planta Export',
        'city' => 'Cali',
        'type' => 'factory',
    ]);

    $rawMaterial = RawMaterial::create([
        'code' => 'RM-EXP-01',
        'category_id' => $rmCategory->id,
        'unit_of_measure_id' => $kilogram->id,
        'current_price' => 10,
        'previous_price' => null,
        'minimum_stock' => 0,
        'is_active' => true,
    ]);

    $order = ProductionOrder::create([
        'order_number' => 'OP-EXP-0001',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => 50,
        'status' => 'pending',
        'planned_date' => now(),
        'created_by' => $user->id,
        'responsible_name' => 'Operario Test',
        'spillage_quantity' => 0,
    ]);

    ProductionOrderDetail::create([
        'production_order_id' => $order->id,
        'raw_material_id' => $rawMaterial->id,
        'planned_quantity' => 100,
        'unit_cost' => 10,
        'total_cost' => 1000,
    ]);

    return [$order, $user];
}

test('exportPdf returns an inline PDF response for an authenticated user', function () {
    [$order, $user] = createExportTestDependencies();

    $response = $this->actingAs($user)
        ->get(route('production-orders.export-pdf', $order));

    $response->assertSuccessful();
    $response->assertHeader('content-type', 'application/pdf');
    expect($response->headers->get('content-disposition'))
        ->toStartWith('inline;')
        ->toContain('orden-produccion-OP-EXP-0001.pdf');
    expect(strlen($response->content()))->toBeGreaterThan(0);
});

test('exportExcel returns an Excel download for an authenticated user', function () {
    [$order, $user] = createExportTestDependencies();

    $response = $this->actingAs($user)
        ->get(route('production-orders.export-excel', $order));

    $response->assertSuccessful();

    $contentType = $response->headers->get('content-type');
    expect($contentType)->toContain('spreadsheet');

    if ($response->baseResponse instanceof BinaryFileResponse) {
        expect($response->baseResponse->getFile()->getSize())->toBeGreaterThan(0);
    } else {
        expect(strlen($response->getContent()))->toBeGreaterThan(0);
    }
});

// La hoja de planta en Excel se imprime como el PDF: carta vertical, una sola hoja, y las celdas como texto («2.0», «1.250»).
test('the production order excel prints on one letter portrait page', function () {
    [$order, $user] = createExportTestDependencies();

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order);
    $payload['pdf_materials']['rows'][0]['display_kg'] = '1250.0000';
    $payload['pdf_materials']['rows'][0]['observations'] = ['=1+1'];
    $path = tempnam(sys_get_temp_dir(), 'op-excel');
    file_put_contents($path, Excel::raw(new ProductionOrderExport($payload), ExcelFormat::XLSX));

    $sheet = IOFactory::load($path)->getActiveSheet();
    unlink($path);
    $pageSetup = $sheet->getPageSetup();

    expect($sheet->getTitle())->toBe($order->order_number)
        ->and($pageSetup->getPaperSize())->toBe(PageSetup::PAPERSIZE_LETTER)
        ->and($pageSetup->getOrientation())->toBe(PageSetup::ORIENTATION_PORTRAIT)
        ->and($pageSetup->getFitToWidth())->toBe(1)
        ->and($pageSetup->getFitToHeight())->toBe(1)
        ->and($pageSetup->getPrintArea())->toStartWith('A1:L')
        ->and($sheet->getHighestColumn())->toBe('L')
        ->and($sheet->getCell('K2')->getValue())->toBe('2.0')
        ->and($sheet->getCell('K3')->getValue())->toBe('02/12/2020')
        // Texto, no el número 1,25 ni una fórmula.
        ->and(collect($sheet->toArray(formatData: false))->flatten())->toContain('1.250')->toContain('=1+1');
});

test('production order excel export skips missing logo drawing', function () {
    $export = new ProductionOrderExport(
        orderData: ['order_number' => 'OP-NO-LOGO'],
        logoPath: base_path('missing-logo-pintech.png')
    );

    expect($export->drawings())->toBe([]);
});

test('export routes require authentication', function () {
    [$order] = createExportTestDependencies();

    $this->get(route('production-orders.export-pdf', $order))
        ->assertRedirect('/login');

    $this->get(route('production-orders.export-excel', $order))
        ->assertRedirect('/login');
});

test('pdf payload uses raw material code when name is unavailable', function () {
    [$order, $user] = createExportTestDependencies();

    $this->actingAs($user);
    $materialsPayload = app(BuildProductionOrderPdfMaterialsAction::class)->execute($order);

    expect($materialsPayload)->toBeArray();
    expect($materialsPayload['rows'][0]['raw_material_code'])->toBe('RM-EXP-01');
    expect($materialsPayload['rows'][0]['raw_material_name'])->toBe('RM-EXP-01');
});

test('pdf materials payload provides decimal totals for export views', function () {
    [$order, $user] = createExportTestDependencies();
    $rawMaterial = RawMaterial::query()->where('code', 'RM-EXP-01')->firstOrFail();

    ProductionOrderDetail::create([
        'production_order_id' => $order->id,
        'raw_material_id' => $rawMaterial->id,
        'step_order' => 2,
        'planned_quantity' => '0.0375',
        'unit_cost' => '10',
        'total_cost' => '0.3750',
    ]);

    $this->actingAs($user);
    $materialsPayload = app(BuildProductionOrderPdfMaterialsAction::class)->execute($order->refresh());

    expect($materialsPayload['totals']['planned_quantity'])->toBe('100.0375');
    expect($materialsPayload['totals']['kg'])->toBe('100.0000');
    expect($materialsPayload['totals']['grams'])->toBe('37.5000');
    expect($materialsPayload['rows'][1]['display_grams'])->toBe('37.5000');
});

// B52: lo guardado va en la unidad de la MP. En gramos se pasa a kilos; en litros va con su unidad y no suma al total.
test('pdf materials convert each raw material to kilograms or print it with its own unit', function () {
    [$order, $user] = createExportTestDependencies();
    $rmCategory = RawMaterialCategory::query()->where('name', 'MP Export Test')->firstOrFail();
    $gram = UnitOfMeasure::create(['code' => 'gr-exp', 'name' => 'Gramo', 'symbol' => 'g', 'to_kg_conversion' => '0.001']);
    $liter = UnitOfMeasure::create(['code' => 'l-exp', 'name' => 'Litro', 'symbol' => 'L', 'to_liter_conversion' => 1]);
    $material = fn (string $code, UnitOfMeasure $unit): RawMaterial => RawMaterial::create([
        'code' => $code,
        'category_id' => $rmCategory->id,
        'unit_of_measure_id' => $unit->id,
        'current_price' => 10,
        'minimum_stock' => 0,
        'is_active' => true,
    ]);
    $line = fn (RawMaterial $rawMaterial, int $step, string $planned, ?string $actual) => ProductionOrderDetail::create([
        'production_order_id' => $order->id,
        'raw_material_id' => $rawMaterial->id,
        'step_order' => $step,
        'planned_quantity' => $planned,
        'actual_quantity' => $actual,
        'unit_cost' => 0,
        'total_cost' => 0,
    ]);
    $line($material('RM-EXP-GR', $gram), 2, '500', '480');
    $line($material('RM-EXP-GR2', $gram), 3, '2500', null);
    $line($material('RM-EXP-L', $liter), 4, '2', '2.5');
    $line($material('RM-EXP-GR3', $gram), 5, '0.04', null);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderPdfMaterialsAction::class)->execute($order->refresh());
    $rows = collect($payload['rows'])->keyBy('raw_material_code');

    expect($rows['RM-EXP-GR'])->toMatchArray(['display_kg' => '0', 'display_grams' => '500.0000', 'actual_display' => '480 g'])
        ->and($rows['RM-EXP-GR2'])->toMatchArray(['display_kg' => '2.5000', 'display_grams' => '0'])
        // Redondear a kilos primero la borraba (0,00004 kg → 0,0000).
        ->and($rows['RM-EXP-GR3']['display_grams'])->toBe('0.0400')
        ->and($rows['RM-EXP-L'])->toMatchArray(['display_kg' => '0', 'display_grams' => '0', 'in_kg' => false, 'actual_display' => '2,5 L'])
        ->and($rows['RM-EXP-L']['observations'])->toBe(['Cantidad: 2 L'])
        ->and($payload['totals'])->toMatchArray([
            'kg' => '102.5000',
            'grams' => '500.0400',
            'actual_quantity' => '0.4800',
            'outside_kg' => '+ 2 L fuera del total en kg',
        ]);

    $exportPayload = app(BuildProductionOrderExportDataAction::class)->execute($order);
    $pdfHtml = view('pdf.production-order', ['order' => $exportPayload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $excelHtml = view('excel.production-order', ['order' => $exportPayload])->render();
    expect($pdfHtml)->toContain('Cantidad: 2 L')->toContain('2,5 L')->toContain('fuera del total en kg')
        ->and($excelHtml)->toContain('Cantidad: 2 L')->toContain('2,5 L')->toContain('fuera del total en kg')
        // Los gramos no se redondean: ni la línea ni el total.
        ->and($pdfHtml)->toContain('>0,04<')->toContain('>500,04<')
        ->and($excelHtml)->toContain('>0,04<')->toContain('>500,04<');
});

// El PDF y el Excel son la hoja de planta: sin costos para ningún rol, ni siquiera para quien puede verlos (2026-11-23).
test('the export payload never carries costs, even for a user who can see them', function () {
    [$order] = createExportTestDependencies();
    $admin = userWithRole(SystemRole::Admin, ['email_verified_at' => now()]);

    $this->actingAs($admin);
    expect($admin->can('previewCosts', $order))->toBeTrue();

    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order);

    expect($payload)->not->toHaveKey('cost_summary')
        ->and($payload['details'][0])->not->toHaveKey('unit_cost')
        ->and($payload['details'][0])->not->toHaveKey('total_cost')
        ->and($payload)->toHaveKey('pdf_materials');
});

test('show payload does not include export materials', function () {
    [$order, $user] = createExportTestDependencies();

    $this->actingAs($user);
    $payload = app(BuildProductionOrderShowDataAction::class)->execute($order);

    expect($payload)->not->toHaveKey('pdf_materials');
});

// B55: el lote se fecha con la fabricación (creación de la OP, en fecha de planta), la misma del certificado, la página
// del QR y la estampita, y con el mismo texto en el PDF y el Excel. La planeada es referencia interna de planta.
test('the order pdf and excel date the lot with its manufacturing date, not the planned one', function () {
    [$order, $user] = createExportTestDependencies();
    // 01:30 UTC del 5 de octubre = 20:30 del 4 de octubre en Bogotá.
    $order->forceFill(['created_at' => '2026-10-05 01:30:00', 'planned_date' => '2026-10-20'])->save();

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $caption = "{$order->lot_number} del 04 de octubre 2026";
    expect($payload['lot_caption'])->toBe($caption)
        ->and($payload['planned_date'])->toBe('2026-10-20');

    $pdfHtml = view('pdf.production-order', [
        'order' => $payload,
        'logoBase64' => null,
        'generatedAt' => '04/10/2026 20:30',
    ])->render();
    $excelHtml = view('excel.production-order', ['order' => $payload])->render();

    // La FECHA de la hoja es la de fabricación; la de la cabecera, la de emisión del formato FPR-02.
    expect($pdfHtml)->toContain($caption)
        ->and($excelHtml)->toContain($caption)
        ->and($payload['manufactured_on'])->toBe('2026-10-04')
        ->and($pdfHtml)->toMatch('/>\s*04\s*<\/td>\s*<td[^>]*>\s*10\s*<\/td>\s*<td[^>]*>\s*2026\s*</')
        ->and($pdfHtml)->not->toMatch('/>\s*20\s*<\/td>\s*<td[^>]*>\s*10\s*<\/td>/')
        ->and($excelHtml)->toMatch('/>\s*04\s*<\/td>\s*<td[^>]*>\s*10\s*<\/td>\s*<td[^>]*>\s*2026\s*</')
        ->and($excelHtml)->not->toMatch('/>\s*20\s*<\/td>\s*<td[^>]*>\s*10\s*<\/td>/')
        ->and($pdfHtml)->toContain('02/12/2020')
        ->and($excelHtml)->toContain('02/12/2020');
});

// 3.4: el PDF y el Excel de la OP muestran el nombre con el color.
test('the order pdf and excel show the product name with the color', function () {
    [$order, $user] = createExportTestDependencies();
    $order->update(['color' => 'RAL 3020']);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $excelHtml = view('excel.production-order', ['order' => $payload])->render();

    expect($payload['product_display_name'])->toBe('PINTURA EXPORT TEST RAL 3020')
        ->and($pdfHtml)->toContain('PINTURA EXPORT TEST RAL 3020')
        ->and($excelHtml)->toContain('PINTURA EXPORT TEST RAL 3020');
});

test('a completed order pdf prints formatted quantities and no financial summary', function () {
    [$order, $user] = createExportTestDependencies();
    $order->update([
        'status' => ProductionOrderStatus::Completed,
        'quantity' => '1250.5000',
        'actual_quantity' => '1248.0000',
        'yield_real_quantity' => '1248.0000',
        'yield_theoretical_quantity' => '1250.5000',
        'yield_variance_quantity' => '-2.5000',
        'yield_percentage' => '99.80',
    ]);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', [
        'order' => $payload,
        'logoBase64' => null,
        'generatedAt' => '2026-10-30 16:00',
    ])->render();

    expect($pdfHtml)
        ->toContain('1.250,5 gal')
        ->toContain('1.248 gal')
        ->not->toContain('RESUMEN FINANCIERO')
        ->not->toContain('99,8%');
});

test('a cancelled order pdf says so above everything else', function () {
    [$order, $user] = createExportTestDependencies();
    $order->update(['status' => ProductionOrderStatus::Cancelled]);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $cancelledPdf = view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $openPdf = view('pdf.production-order', ['order' => [...$payload, 'status' => 'pending'], 'logoBase64' => null, 'generatedAt' => '-'])->render();

    expect(Str::of($cancelledPdf)->before('DATOS GENERALES')->toString())->toContain('ORDEN CANCELADA')
        ->and($openPdf)->not->toContain('ORDEN CANCELADA');
});

test('el pdf y el excel imprimen el rendimiento y la cantidad proyectada en galones', function () {
    [$order, $user] = createExportTestDependencies();
    $order->update([
        'quantity' => '333.0000',
        'status' => ProductionOrderStatus::Completed,
        'yield_real_quantity' => '1248.0000',
        'yield_theoretical_quantity' => '1250.5000',
        'yield_variance_quantity' => '-2.5000',
        'yield_percentage' => '99.80',
    ]);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $excelHtml = view('excel.production-order', ['order' => $payload])->render();

    expect($pdfHtml)
        ->toContain('333 gal')
        ->not->toContain('RENDIMIENTO REAL')
        ->and($excelHtml)->toContain('333 gal')
        ->and($excelHtml)->not->toContain('333 kg')
        ->and($excelHtml)->not->toContain('RENDIMIENTO REAL');
});

test('the order pdf shows formula instructions, density per gallon, solids and expected quality ranges', function () {
    [$order, $user] = createExportTestDependencies();

    $order->formula->update([
        'notes' => 'Dispersar a 1200 rpm durante 25 minutos.',
    ]);
    $order->product->update([
        'quality_fineness_lower' => '6.0',
        'quality_fineness_upper' => '7.5',
        'quality_viscosity_lower' => '95.0',
        'quality_viscosity_upper' => '105.0',
        'quality_solids_lower' => '62.0',
        'quality_solids_upper' => '66.0',
    ]);
    $order->update([
        'notes' => 'Revisar filtro antes de envasar.',
        'kg_per_product_unit' => '6.25',
        'quality_solids' => '64.2',
    ]);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', [
        'order' => $payload,
        'logoBase64' => null,
        'generatedAt' => '11/11/2026 15:50',
    ])->render();

    expect($pdfHtml)
        ->toContain('Dispersar a 1200 rpm durante 25 minutos.')
        ->toContain('Revisar filtro antes de envasar.')
        ->toContain('PESO POR GALÓN (kg/gal)')
        ->toContain('6,25 kg/gal')
        ->toContain('64,2')
        ->toContain('Esperado: 6,0 – 7,5 HG')
        ->toContain('Esperado: 95,0 – 105,0 KU')
        ->toContain('Esperado: 62,0 – 66,0 %')
        ->toContain('ENVASES A USAR')
        ->toContain('ENVASES USADOS');
});

test('the order pdf and excel print each quality result in its own box', function () {
    [$order, $user] = createExportTestDependencies();
    $order->update(['grinding_hg' => '7.1', 'quality_solids' => '64.2', 'viscosity_ku' => '101.5']);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());
    $boxes = ['MOLIENDA (HG)', '7,1', 'TIEMPO TOTAL MOLIENDA', 'SÓLIDOS (%)', '64,2', 'VISCOSIDAD A 25 °C (KU)', '101,5', 'AJUSTES PARA LA VISCOSIDAD'];

    $this->view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->assertSeeTextInOrder($boxes);
    $this->view('excel.production-order', ['order' => $payload])->assertSeeTextInOrder($boxes);
});

test('the order pdf in review answers spillage, totals the added quantity and lists used packaging without a trailing comma', function () {
    [$order, $user] = createExportTestDependencies();

    $order->update(['status' => ProductionOrderStatus::PendingReview->value, 'spillage_quantity' => '0']);
    $order->details()->update(['actual_quantity' => '98.5']);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());
    $payload['packaging_plans'] = [
        ['planned_units' => 10, 'actual_units' => 9, 'product_variant' => ['presentation_label' => 'Galón'], 'packaging_materials' => null],
        ['planned_units' => 2, 'actual_units' => null, 'product_variant' => ['presentation_label' => 'Cuñete'], 'packaging_materials' => null],
    ];

    $pdfHtml = view('pdf.production-order', [
        'order' => $payload,
        'logoBase64' => null,
        'generatedAt' => '12/11/2026 10:00',
    ])->render();

    $usedPackaging = Str::of($pdfHtml)->after('ENVASES USADOS</td>')->after('>')->before('</td>')->squish()->toString();
    $spillage = Str::of($pdfHtml)->after('DERRAMES EN ENVASADO')->before('</tr>')->toString();
    $totalRow = Str::of($pdfHtml)->after('>TOTAL</td>')->before('</tr>')->toString();

    expect($payload['pdf_materials']['mode'])->toBe('steps')
        ->and($spillage)->toContain('NO')
        ->and($spillage)->not->toContain('check-box')
        ->and($totalRow)->toContain('98,5')
        ->and($usedPackaging)->toEndWith('9 Galón')
        ->and($usedPackaging)->not->toContain('Cuñete');
});

test('el pdf y el excel de un producto en kilos hablan en kilos, con su peso por unidad fijo', function () {
    [$order, $user] = createExportTestDependencies();
    $kilogram = UnitOfMeasure::where('code', 'kg-exp')->firstOrFail();
    $order->product->update(['unit_of_measure_id' => $kilogram->id]);
    $order->update(['quantity' => '80.0000', 'actual_quantity' => '78.5000', 'kg_per_product_unit' => null]);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $excelHtml = view('excel.production-order', ['order' => $payload])->render();

    foreach ([$pdfHtml, $excelHtml] as $html) {
        expect($html)
            ->toContain('80 kg')
            ->toContain('78,5 kg')
            ->toContain('PESO POR UNIDAD')
            ->toContain('1 kg por kilogramo')
            ->not->toContain('GALÓN')
            ->not->toContain('kg/kg')
            ->not->toMatch('/\d gal\b/');
    }
});

test('la hoja de una orden en kilos imprime el peso por unidad que guardó, no el de la unidad', function () {
    [$order, $user] = createExportTestDependencies();
    $kilogram = UnitOfMeasure::where('code', 'kg-exp')->firstOrFail();
    $order->product->update(['unit_of_measure_id' => $kilogram->id]);
    // Una orden cerrada es historia: su peso guardado manda aunque la unidad diga otro.
    $order->update(['status' => ProductionOrderStatus::Completed, 'kg_per_product_unit' => '1.3500']);

    $this->actingAs($user);
    $payload = app(BuildProductionOrderExportDataAction::class)->execute($order->fresh());

    $pdfHtml = view('pdf.production-order', ['order' => $payload, 'logoBase64' => null, 'generatedAt' => '-'])->render();
    $excelHtml = view('excel.production-order', ['order' => $payload])->render();

    expect($pdfHtml)->toContain('1,35 kg por kilogramo')->not->toContain('1 kg por kilogramo')
        ->and($excelHtml)->toContain('1,35 kg por kilogramo')->not->toContain('1 kg por kilogramo');
});
