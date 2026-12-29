<?php

declare(strict_types=1);

namespace App\Actions\ShrinkWraps;

use App\Actions\Shared\DeleteUnusedRecordAction;
use App\Models\ShrinkWrapType;
use App\Models\ShrinkWrapTypeItem;

/**
 * Elimina un tipo de termoencogido con su receta, solo si nunca se usó (docs/POLITICA_ELIMINACION.md): la clave foránea
 * RESTRICT de los registros decide.
 *
 * La receta se borra antes por Eloquent, en la misma transacción, para que la auditoría registre cada línea; la cascada de
 * la base lo haría sin avisar. Si el tipo resulta usado, la transacción revierte también esas líneas.
 */
class DeleteShrinkWrapTypeAction
{
    public function __construct(
        private readonly DeleteUnusedRecordAction $deleteUnused,
    ) {}

    /**
     * @return bool `false` si ya se usó (se ofrece desactivarlo).
     */
    public function execute(ShrinkWrapType $type): bool
    {
        return $this->deleteUnused->execute(
            $type,
            fn (ShrinkWrapType $locked) => $locked->items()->get()->each(fn (ShrinkWrapTypeItem $item) => $item->delete()),
        );
    }
}
