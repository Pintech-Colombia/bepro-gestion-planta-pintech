<?php

declare(strict_types=1);

namespace App\Enums\Concerns;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Estado de un documento que cambia con un selector genérico (cotización, pedido, solicitud de desarrollo). El enum
 * declara a dónde puede pasar cada estado; el Form Request lo valida con `transitionRule()` y el servicio lo vuelve a
 * comprobar con `canTransitionTo()` sobre la fila bloqueada, por si otra persona lo cambió entre tanto. La OP no lo
 * usa: cada paso suyo es una Action con efectos propios.
 */
trait HasTransitions
{
    /** @return array<int, self> */
    abstract public function nextTransitions(): array;

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->nextTransitions(), true);
    }

    /**
     * La regla del Form Request: solo los estados a los que se puede pasar desde este. Un estado final no acepta
     * ninguno: `Rule::enum()->only([])` aceptaría cualquier caso, así que ahí se excluyen todos.
     *
     * @param  bool  $allowCurrent  El estado actual también vale (guardar sin cambiarlo no es un error).
     */
    public function transitionRule(bool $allowCurrent = false): Enum
    {
        $allowed = $allowCurrent ? [$this, ...$this->nextTransitions()] : $this->nextTransitions();

        return $allowed === []
            ? Rule::enum(self::class)->except(self::cases())
            : Rule::enum(self::class)->only($allowed);
    }
}
