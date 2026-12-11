<?php

declare(strict_types=1);

namespace Tests\Support;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use LogicException;
use ReflectionClass;

/**
 * Las columnas que `app/Models` castea a un enum respaldado. Lo leen `EnumCheckConstraintsTest` (cada una tiene su
 * CHECK) y `EnumTypeScriptContractTest` (cada enum tiene su tipo en `resources/js/types/enums.ts`). Una columna de enum
 * sin cast no aparece (hoy no hay ninguna).
 */
final class ModelEnumCasts
{
    /**
     * @return array<string, class-string<BackedEnum>> `tabla.columna` => enum
     */
    public static function all(): array
    {
        $columns = [];

        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $model = new $class;

            foreach ($model->getCasts() as $column => $cast) {
                if (! is_string($cast) || ! enum_exists($cast) || ! is_subclass_of($cast, BackedEnum::class)) {
                    continue;
                }

                $qualified = $model->getTable().'.'.$column;

                // Dos modelos sobre la misma tabla con enums distintos: el CHECK no puede servir a los dos.
                if (isset($columns[$qualified]) && $columns[$qualified] !== $cast) {
                    throw new LogicException("{$qualified} tiene cast a {$columns[$qualified]} y a {$cast}");
                }

                $columns[$qualified] = $cast;
            }
        }

        ksort($columns);

        return $columns;
    }
}
