<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Nombre con que se descarga un archivo. `/` y `\` rompen la descarga: Symfony los rechaza en `Content-Disposition`, y
 * llegan desde texto libre (el nombre del producto, el código de la presentación).
 */
final class DownloadFileName
{
    public static function safe(string $name): string
    {
        return str_replace(['/', '\\'], '-', $name);
    }
}
