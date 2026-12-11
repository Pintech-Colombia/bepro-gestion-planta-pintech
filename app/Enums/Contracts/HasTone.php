<?php

declare(strict_types=1);

namespace App\Enums\Contracts;

use App\Enums\Tone;

/**
 * Enum que se muestra como pastilla de color, con su etiqueta (`HasLabel`). Quien la implementa declara `tone()` con
 * un `match` sin `default`, para que un caso nuevo sin tono falle en `ToneEnumsTest`, y se registra en
 * `App\Support\ToneEnums::ALL` para llegar al front en la prop compartida `enums`. La prop también lleva la
 * etiqueta: un enum de tipos todo neutro (`AlertType`) está ahí para que el front lea sus etiquetas.
 */
interface HasTone extends HasLabel
{
    public function tone(): Tone;
}
