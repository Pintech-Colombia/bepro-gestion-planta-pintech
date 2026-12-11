<?php

declare(strict_types=1);

use App\Enums\Concerns\HasTransitions;
use App\Enums\Contracts\HasLabel;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Enum;
use Tests\Support\ModelEnumCasts;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Enums de `app/Enums`, leídos del disco para no depender de una lista que se quiere vigilar.
 *
 * @return list<class-string<UnitEnum>>
 */
function enumContractClasses(): array
{
    $enums = [];

    foreach (glob(app_path('Enums/*.php')) ?: [] as $file) {
        $class = 'App\\Enums\\'.basename($file, '.php');

        if (enum_exists($class)) {
            $enums[] = $class;
        }
    }

    return $enums;
}

test('todo enum que castea un modelo tiene etiqueta (HasLabel): la pantalla nunca muestra el valor de la base', function (): void {
    $withoutLabel = collect(ModelEnumCasts::all())
        ->reject(fn (string $enum): bool => is_subclass_of($enum, HasLabel::class))
        ->all();

    expect($withoutLabel)->toBe([]);
});

test('todo enum con label() implementa HasLabel y da una etiqueta a cada caso', function (): void {
    foreach (enumContractClasses() as $enum) {
        if (! method_exists($enum, 'label')) {
            continue;
        }

        expect(is_subclass_of($enum, HasLabel::class))->toBeTrue("{$enum} tiene label() pero no implementa HasLabel");

        foreach ($enum::cases() as $case) {
            expect($case->label())->toBeString()->not->toBe('');
        }
    }
});

test('la regla de transición acepta solo los estados siguientes, y desde un estado final ninguno', function (): void {
    $enums = array_filter(enumContractClasses(), fn (string $enum): bool => in_array(HasTransitions::class, class_uses($enum), true));
    $passes = fn (UnitEnum $to, Enum $rule): bool => Validator::make(['status' => $to->value], ['status' => [$rule]])->passes();

    expect($enums)->not->toBeEmpty();

    foreach ($enums as $enum) {
        foreach ($enum::cases() as $from) {
            foreach ($enum::cases() as $to) {
                $allowed = in_array($to, $from->nextTransitions(), true);
                $case = "{$enum}: {$from->value} → {$to->value}";

                expect($passes($to, $from->transitionRule()))->toBe($allowed, $case)
                    ->and($passes($to, $from->transitionRule(allowCurrent: true)))->toBe($allowed || $to === $from, $case);
            }
        }
    }
});
