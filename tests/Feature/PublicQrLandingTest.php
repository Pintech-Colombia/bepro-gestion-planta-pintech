<?php

declare(strict_types=1);

use App\Enums\QrDocumentType;
use App\Enums\SystemRole;
use App\Models\Formula;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductDocument;
use App\Models\ProductionOrder;
use App\Models\QrCode;
use App\Models\QrDocument;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::create(['name' => 'admin']);
    Role::create(['name' => SystemRole::Production->value]);
    Role::create(['name' => SystemRole::Commercial->value]);
});

function createPublicQrFixture(): array
{
    $unit = UnitOfMeasure::create([
        'code' => 'gal-public',
        'name' => 'Galón',
        'symbol' => 'gal',
    ]);
    $category = ProductCategory::create(['name' => 'Pinturas Públicas']);
    $user = User::create([
        'name' => 'Public QR User',
        'email' => 'public-qr@example.com',
        'password' => Hash::make('password'),
    ]);
    $user->assignRole(SystemRole::Production->value);
    $product = Product::create([
        'name' => 'Pintura Pública',
        'description' => 'Producto visible en QR.',
        'category_id' => $category->id,
        'unit_of_measure_id' => $unit->id,
        'cif_percentage' => 20,
        'price_threshold' => 5,
    ]);
    $formula = Formula::create([
        'product_id' => $product->id,
        'version' => 1,
        'is_active' => true,
        'created_by' => $user->id,
    ]);
    $warehouse = Warehouse::create([
        'name' => 'Planta QR',
        'city' => 'Cali',
        'type' => 'factory',
    ]);
    $order = ProductionOrder::create([
        'order_number' => 'OP-PUBLIC-0001',
        'lot_number' => 4321,
        'product_id' => $product->id,
        'formula_id' => $formula->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => 10,
        'status' => 'completed',
        'planned_date' => now(),
        'completion_date' => now(),
        'created_by' => $user->id,
        'spillage_quantity' => 0,
    ]);
    $qrCode = QrCode::create([
        'product_id' => $product->id,
        'production_order_id' => $order->id,
        'token' => 'publictoken1',
        'url' => QrCode::landingUrlFor('publictoken1'),
        'is_active' => true,
        'created_by' => $user->id,
    ]);

    Storage::disk('local')->put('product-documents/safety.pdf', '%PDF-1.4 safety');
    Storage::disk('local')->put('quality-certificates/cert.pdf', '%PDF-1.4 cert');

    $productDocument = ProductDocument::create([
        'product_id' => $product->id,
        'document_type' => QrDocumentType::SafetyDataSheet,
        'file_name' => 'Hoja de Seguridad.pdf',
        'file_path' => 'product-documents/safety.pdf',
        'file_size' => 512000,
        'mime_type' => 'application/pdf',
        'version' => 1,
        'is_current' => true,
        'uploaded_by' => $user->id,
    ]);
    $certificate = QrDocument::create([
        'qr_code_id' => $qrCode->id,
        'document_type' => QrDocumentType::QualityCertificate,
        'file_name' => 'Certificado de Calidad.pdf',
        'file_path' => 'quality-certificates/cert.pdf',
        'file_size' => 90000,
        'mime_type' => 'application/pdf',
        'version' => 1,
        'is_current' => true,
        'uploaded_by' => $user->id,
    ]);

    return [$qrCode, $productDocument, $certificate];
}

test('public QR landing does not require authentication and shows available documents', function () {
    [$qrCode] = createPublicQrFixture();

    $this->get(route('qr.public.show', $qrCode->token))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Public/QrLanding/Show')
            ->where('product.name', 'PINTURA PÚBLICA')
            // El cliente ve el número de lote (el del certificado y la estampita), no el de la OP (B55).
            ->where('lot.number', 4321)
            ->has('documents', 2)
            // Por tipo, no por id: la URL no expone el consecutivo y sigue abriendo la versión vigente.
            ->where('documents.0.name', 'Hoja de seguridad PINTURA PÚBLICA.pdf')
            ->where('documents.0.download_url', route('qr.public.documents.download', [$qrCode->token, QrDocumentType::SafetyDataSheet]))
            ->where('documents.1.download_url', route('qr.public.documents.download', [$qrCode->token, QrDocumentType::QualityCertificate]))
            ->where('lot.verified', true)
            ->where('certificate_pending', false)
            // Marca y datos de la empresa: de config/company.php, no escritos en la página.
            ->where('company.legal_name', config('company.legal_name'))
            ->where('company.brand_name', config('company.brand.name'))
            ->where('company.whatsapp', config('company.whatsapp')));
});

// Las estampitas se imprimen antes de completar la orden: el QR ya abre, pero sin certificado todavía.
test('public QR landing shows an open lot as not verified yet, with its certificate pending', function () {
    [$qrCode, , $certificate] = createPublicQrFixture();
    $certificate->delete();
    $qrCode->productionOrder->update(['status' => 'in_progress', 'completion_date' => null]);

    $this->get(route('qr.public.show', $qrCode->token))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lot.verified', false)
            ->where('certificate_pending', true)
            // La hoja de seguridad del producto sigue disponible.
            ->has('documents', 1));
});

// El certificado llega en cola después de completar: mientras tanto el lote ya está verificado.
test('public QR landing keeps a completed lot verified while its certificate is still pending', function () {
    [$qrCode, , $certificate] = createPublicQrFixture();
    $certificate->update(['is_current' => false]);

    $this->get(route('qr.public.show', $qrCode->token))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lot.verified', true)
            ->where('certificate_pending', true));
});

test('public downloads only allow documents associated with the scanned token', function () {
    [$qrCode] = createPublicQrFixture();

    $certResponse = $this->get(route('qr.public.documents.download', [$qrCode->token, QrDocumentType::QualityCertificate]))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($certResponse->headers->get('Content-Disposition'))->toBe('inline; filename="Certificado de Calidad.pdf"')
        // La URL no cambia al subir otra versión: nadie puede quedarse con la anterior guardada en caché.
        ->and($certResponse->headers->get('Cache-Control'))->toContain('no-store');

    $docResponse = $this->get(route('qr.public.documents.download', [$qrCode->token, QrDocumentType::SafetyDataSheet]))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // El documento del producto se descarga con un nombre estándar, no con el del archivo que se subió.
    expect($docResponse->headers->get('Content-Disposition'))->toStartWith('inline; filename=')
        ->toContain('Hoja de seguridad PINTURA')
        ->not->toContain('Hoja de Seguridad.pdf');

    // Un tipo sin documento vigente, o que no existe, no abre nada.
    $this->get(route('qr.public.documents.download', [$qrCode->token, QrDocumentType::TechnicalDataSheet]))
        ->assertNotFound();
    $this->get('http://'.config('qr.host').'/'.$qrCode->token.'/certificado')->assertNotFound();

    $order = $qrCode->productionOrder;
    $otherOrder = ProductionOrder::create([
        'order_number' => 'OP-PUBLIC-0002',
        'lot_number' => fake()->unique()->numberBetween(100000, 999999),
        'product_id' => $order->product_id,
        'formula_id' => $order->formula_id,
        'warehouse_id' => $order->warehouse_id,
        'quantity' => 10,
        'status' => 'completed',
        'planned_date' => now(),
        'completion_date' => now(),
        'created_by' => $order->created_by,
        'spillage_quantity' => 0,
    ]);
    $otherQrCode = QrCode::create([
        'product_id' => $order->product_id,
        'production_order_id' => $otherOrder->id,
        'token' => 'otherpublic1',
        'url' => QrCode::landingUrlFor('otherpublic1'),
        'is_active' => true,
        'created_by' => $order->created_by,
    ]);

    // El certificado es de un lote: otro QR del mismo producto no lo sirve. La hoja de seguridad, del producto, sí.
    $this->get(route('qr.public.documents.download', [$otherQrCode->token, QrDocumentType::QualityCertificate]))
        ->assertNotFound();
    $this->get(route('qr.public.documents.download', [$otherQrCode->token, QrDocumentType::SafetyDataSheet]))
        ->assertSuccessful();
});

test('inactive or unknown QR token returns not found', function () {
    [$qrCode] = createPublicQrFixture();
    $qrCode->update(['is_active' => false]);

    $this->get(route('qr.public.show', $qrCode->token))->assertNotFound();
    $this->get(route('qr.public.show', 'missingtoken'))->assertNotFound();
});

// El QR impreso puede pasar a mayúsculas sin romper lo ya pegado: la búsqueda no distingue.
test('public QR landing and downloads open with the token in uppercase', function () {
    [$qrCode] = createPublicQrFixture();
    $upper = strtoupper($qrCode->token);

    $this->get(route('qr.public.show', $upper))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Public/QrLanding/Show'));
    $this->get(route('qr.public.documents.download', [$upper, QrDocumentType::QualityCertificate]))->assertSuccessful();
    $this->get(route('qr.public.documents.download', [$upper, QrDocumentType::SafetyDataSheet]))->assertSuccessful();
});

test('the qr image is no longer public', function () {
    [$qrCode] = createPublicQrFixture();

    $this->get('http://'.config('qr.host').'/'.$qrCode->token.'/qr.png')->assertNotFound();
    $this->get('/c/'.$qrCode->token.'/qr.png')->assertNotFound();
});

// 3.4: el cliente ve el nombre con el color que pidió.
test('public QR landing shows the product name with the order color', function () {
    [$qrCode] = createPublicQrFixture();
    $qrCode->productionOrder->update(['color' => 'RAL 3020']);

    $this->get(route('qr.public.show', $qrCode->token))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('product.name', 'PINTURA PÚBLICA RAL 3020'));
});

// Un documento subido de noche en Bogotá ya es del día siguiente en UTC: la página muestra el día de planta.
test('public QR landing dates documents by plant day', function () {
    [$qrCode, $productDocument, $certificate] = createPublicQrFixture();
    // El 14 a las 9 p. m. en Bogotá.
    $productDocument->forceFill(['created_at' => '2026-11-15 02:00:00'])->saveQuietly();
    $certificate->forceFill(['created_at' => '2026-11-15 02:00:00'])->saveQuietly();

    $this->get(route('qr.public.show', $qrCode->token))
        ->assertSuccessful()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('documents', 2)
            ->where('documents.0.name', 'Hoja de seguridad PINTURA PÚBLICA.pdf')
            ->where('documents.0.date', '2026-11-14')
            ->where('documents.1.name', 'Certificado de Calidad.pdf')
            ->where('documents.1.date', '2026-11-14'));
});
