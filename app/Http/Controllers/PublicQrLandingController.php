<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ProductionOrderStatus;
use App\Enums\QrDocumentType;
use App\Models\ProductDocument;
use App\Models\ProductionOrder;
use App\Models\QrCode;
use App\Models\QrDocument;
use App\Services\TimezoneService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * La página pública del lote, en el dominio del QR (routes/public.php). El token se busca en minúsculas: la ruta
 * acepta mayúsculas para que un QR impreso en mayúsculas siga abriendo.
 */
class PublicQrLandingController extends Controller
{
    public function __construct(
        private readonly TimezoneService $timezoneService,
    ) {}

    public function show(string $token): InertiaResponse
    {
        $qrCode = $this->activeQrCode($token)->load([
            'product.productDocuments' => fn ($query) => $query->current()->latest('id'),
            'productionOrder',
            'documents' => fn ($query) => $query->current()->latest('id'),
        ]);

        return Inertia::render('Public/QrLanding/Show', [
            'product' => [
                // Con el color que pidió el cliente (3.4); el producto ya viene cargado aparte.
                'name' => ProductionOrder::nameWithColor($qrCode->product->name, $qrCode->productionOrder->color),
                'description' => $qrCode->product->description,
            ],
            'lot' => [
                // El número de lote, el mismo del certificado y la estampita; no el número de la OP (B55).
                'number' => $qrCode->productionOrder->lot_number,
                'manufacturing_date' => $this->timezoneService->formatPlantDate($qrCode->productionOrder->getManufacturingDate()),
                'verification_date' => $this->timezoneService->formatPlantDate($qrCode->productionOrder->getVerificationDate()),
                // Verificado = la orden se completó (pasó el control de calidad), no «ya hay certificado»: el certificado
                // se genera en cola después y puede tardar o fallar.
                'verified' => $qrCode->productionOrder->status === ProductionOrderStatus::Completed,
            ],
            // Marca y datos de la empresa para el encabezado, el contacto y el pie (config/company.php).
            'company' => [
                'legal_name' => config('company.legal_name'),
                'nit' => config('company.nit'),
                'city' => config('company.city'),
                'email' => config('company.email'),
                'whatsapp' => config('company.whatsapp'),
                'website_url' => config('company.website_url'),
                'brand_name' => config('company.brand.name'),
                'brand_website' => config('company.brand.website'),
                'brand_website_url' => config('company.brand.website_url'),
            ],
            // Las estampitas se imprimen antes de completar la orden, y el certificado llega en cola al completarla:
            // mientras no exista, la página lo dice en vez de mostrar solo la ficha técnica.
            'certificate_pending' => $qrCode->documents->doesntContain(
                fn (QrDocument $document): bool => $document->document_type === QrDocumentType::QualityCertificate,
            ),
            'documents' => [
                ...$qrCode->product->productDocuments->map(fn (ProductDocument $document) => [
                    'id' => $document->id,
                    'name' => $document->file_name,
                    'type' => $document->document_type->label(),
                    'size' => $this->formatFileSize($document->file_size),
                    'date' => $this->timezoneService->plantDateOf($document->created_at),
                    'download_url' => route('qr.public.product-documents.download', [
                        'token' => $qrCode->token,
                        'document' => $document,
                    ]),
                ])->all(),
                ...$qrCode->documents->map(fn (QrDocument $document) => [
                    'id' => $document->id,
                    'name' => $document->file_name,
                    'type' => $document->document_type->label(),
                    'size' => $this->formatFileSize($document->file_size),
                    'date' => $this->timezoneService->plantDateOf($document->created_at),
                    'download_url' => route('qr.public.documents.download', [
                        'token' => $qrCode->token,
                        'document' => $document,
                    ]),
                ])->all(),
            ],
        ]);
    }

    public function downloadDocument(string $token, QrDocument $document): StreamedResponse
    {
        $qrCode = $this->activeQrCode($token);

        abort_unless($document->qr_code_id === $qrCode->id && $document->is_current, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->response(
            $document->file_path,
            $document->file_name,
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    public function downloadProductDocument(string $token, ProductDocument $document): StreamedResponse
    {
        $qrCode = $this->activeQrCode($token);

        abort_unless($document->product_id === $qrCode->product_id && $document->is_current, 404);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->response(
            $document->file_path,
            $document->file_name,
            [
                'Content-Type' => 'application/pdf',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    private function activeQrCode(string $token): QrCode
    {
        return QrCode::query()->active()->where('token', Str::lower($token))->firstOrFail();
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        if ($bytes < 1048576) {
            return round($bytes / 1024).' KB';
        }

        return round($bytes / 1048576, 1).' MB';
    }
}
