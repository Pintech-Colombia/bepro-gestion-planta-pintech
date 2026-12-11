<?php

declare(strict_types=1);

namespace App\Enums\Contracts;

/**
 * Enum que se muestra en pantalla: `label()` da el texto en español de cada caso, con un `match` sin `default` para que
 * un caso nuevo sin etiqueta falle. Todo enum que castea un modelo lo implementa (`EnumContractsTest`): las opciones de
 * un select (`EnumOptions`) y la auditoría muestran esta etiqueta, nunca el valor que guarda la base.
 */
interface HasLabel
{
    public function label(): string;
}
