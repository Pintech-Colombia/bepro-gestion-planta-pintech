<?php

declare(strict_types=1);

namespace App\Http\Requests\Products;

use App\Actions\Products\UpdateProductVariantAction;
use Illuminate\Validation\Validator;

/**
 * Editar valida igual que crear: la variante actual sale de la ruta (`currentVariant`). Lo único propio es el contenido, que
 * no cambia con historial.
 */
class UpdateProductVariantRequest extends StoreProductVariantRequest
{
    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            // Aviso temprano: UpdateProductVariantAction lo vuelve a revisar con la fila bloqueada.
            function (Validator $validator): void {
                $variant = $this->currentVariant();

                if ($variant !== null
                    && $this->has('presentation_value')
                    && ! $validator->errors()->has('presentation_value')
                    && $variant->contentChangeBlocked($this->input('presentation_value'))) {
                    $validator->errors()->add('presentation_value', __(UpdateProductVariantAction::HISTORY_LOCKS_CONTENT_MESSAGE));
                }
            },
        ];
    }
}
