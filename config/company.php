<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Datos de la empresa y de su marca
|--------------------------------------------------------------------------
|
| La única fuente de los datos que salen en documentos y páginas públicas: certificado de calidad, cotización, página
| del QR, pie del correo y del login. Fijos en el código, iguales en todos los entornos: se cambian con un PR.
|
| El nombre del sistema no va aquí: es `config('app.name')` («Pintech»), el que ve el usuario en pestañas, login,
| remitente del correo y «Generado por» de los PDF. La razón social solo va donde tiene peso legal.
|
*/

return [

    // Razón social. La sigla legal lleva sus puntos: quien la escriba no le agrega otro al final.
    'legal_name' => 'Pintech Colombia S.A.S.',

    'nit' => '901123507-9',

    // La fábrica. Las direcciones cambian con la mudanza de 2027 (cierra el punto de venta de Cali).
    'city' => 'Palmira, Valle del Cauca',

    'email' => 'info@pintech.com.co',

    // Contacto comercial de la página del QR: código del país y número, sin «+» ni espacios (formato de wa.me).
    'whatsapp' => '573188757659',

    'website_url' => 'https://pintech.com.co',

    // Sedes del pie de la cotización.
    'offices' => [
        [
            'label' => 'SEDE CALI',
            'address' => 'Calle 23 No. 17-100',
            'city' => 'Valle del Cauca',
            'phones' => ['(602) 308 7767', '317 404 19 93'],
        ],
        [
            'label' => 'SEDE NEIVA',
            'address' => 'Calle 4 No. 2-06',
            'city' => 'Huila',
            'phones' => ['(608) 872 0711', '318 875 7659'],
        ],
    ],

    // Marca de producto: la que ve el cliente en la cotización, el certificado y el QR.
    'brand' => [
        'name' => 'BePro Coatings',
        'website' => 'www.beprocoatings.com',
        // También la raíz del dominio del QR y la salida de «Este lote no está disponible». QrHost::portfolioUrl() la
        // valida al arrancar.
        'website_url' => 'https://beprocoatings.com',
    ],

];
