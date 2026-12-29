<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Enums\QrDocumentType;
use App\Models\Product;
use App\Models\ProductDocument;
use App\Services\VersionedDocumentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductDocumentService
{
    /** Largo del nombre del producto en el archivo guardado: deja margen bajo los 255 bytes de la ruta. */
    private const STORED_SLUG_LENGTH = 80;

    public function __construct(
        private readonly VersionedDocumentStore $documentStore,
    ) {}

    public function storeDocument(
        Product $product,
        QrDocumentType $documentType,
        UploadedFile $file,
        int $userId
    ): ProductDocument {
        $fileName = $file->getClientOriginalName();
        // El slug se recorta: con el nombre completo, el archivo pasaba de los 255 bytes que admite el sistema de
        // archivos y fallaba al guardar (PRD-04). El nombre original queda en `file_name`.
        $slug = Str::limit(Str::slug(pathinfo($fileName, PATHINFO_FILENAME)), self::STORED_SLUG_LENGTH, '');
        $extension = $file->getClientOriginalExtension();

        /** @var ProductDocument */
        return $this->documentStore->store(
            owner: $product,
            relation: 'productDocuments',
            type: $documentType,
            content: $file->getContent(),
            fileName: $fileName,
            pathFor: fn (int $version): string => "product-documents/{$product->id}/{$slug}-v{$version}-".Str::ulid().".{$extension}",
            userId: $userId,
        );
    }

    /**
     * Elimina el documento con su archivo. Si era el vigente, vuelve a serlo la versión anterior de su tipo: la página del
     * QR de todos los lotes del producto no se queda sin ficha porque se subió un PDF equivocado. El certificado de un lote
     * no hace esto (`QrCodeController::destroyDocument`): su versión anterior es la que se corrigió.
     *
     * @return ProductDocument|null la versión que vuelve a quedar vigente.
     */
    public function deleteDocument(ProductDocument $document): ?ProductDocument
    {
        return DB::transaction(function () use ($document): ?ProductDocument {
            // El mismo bloqueo con que se sube una versión (`VersionedDocumentStore`): nunca quedan dos vigentes.
            Product::query()->whereKey($document->product_id)->lockForUpdate()->firstOrFail();
            $locked = ProductDocument::query()->findOrFail($document->id);
            $locked->delete();

            if (! $locked->is_current) {
                return null;
            }

            $previous = ProductDocument::query()
                ->where('product_id', $locked->product_id)
                ->where('document_type', $locked->document_type)
                ->latest('version')
                ->first();
            $previous?->update(['is_current' => true]);

            return $previous;
        });
    }
}
