<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * El navegador que guarda la auditoría. La cabecera la escribe quien llama: con un byte que no es UTF-8, los datos del
 * registro no se pueden pasar a JSON, y la petición fallaría sin dejar rastro.
 */
final class AuditUserAgent
{
    public static function from(Request $request): ?string
    {
        $userAgent = $request->userAgent();

        return $userAgent === null ? null : mb_scrub($userAgent, 'UTF-8');
    }
}
