<?php

declare(strict_types=1);

namespace App\Actions\Products;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Models\Product;

/**
 * Elimina un producto que nunca se usó. Sus variantes y documentos se van con él si tampoco tienen historial; si algo lo
 * referencia, la clave foránea rechaza el borrado y todo se revierte (docs/POLITICA_ELIMINACION.md §3.1).
 *
 * Los hijos se borran uno por uno para que cada borrado quede en la auditoría y se lleve su archivo.
 */
class DeleteProductAction
{
    public function __construct(
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    /**
     * @return bool `false` si tiene historial (se ofrece desactivarlo).
     */
    public function execute(Product $product): bool
    {
        return $this->deleteUnused->execute($product, function (Product $locked): void {
            $locked->variants()->get()->each->delete();
            $locked->productDocuments()->get()->each->delete();
        });
    }
}
