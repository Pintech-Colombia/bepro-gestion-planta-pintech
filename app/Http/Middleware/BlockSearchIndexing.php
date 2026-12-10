<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pide a los buscadores no indexar ninguna respuesta (`X-Robots-Tag: noindex, nofollow`): el ERP es interno, ni el login
 * debe aparecer en Google, y en el dominio del QR los tokens son la llave del lote. Es global, así que cubre también
 * los errores y el 404 que arma `IsolateQrHost`.
 *
 * Va en la cabecera y no en `robots.txt`: un `Disallow` impide que el buscador lea la página, pero no que liste la URL
 * si la encuentra enlazada en otro sitio; con `noindex` la lee y la descarta.
 */
class BlockSearchIndexing
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
