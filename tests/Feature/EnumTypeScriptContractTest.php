<?php

declare(strict_types=1);

use App\Support\ToneEnums;
use Tests\Support\ModelEnumCasts;

/*
 * Los tipos de `resources/js/types/enums.ts` se escriben a mano: este contrato evita que se desalineen de `app/Enums`.
 * Un caso nuevo, renombrado o quitado en PHP sin tocar el tipo hace fallar la prueba, y `tsc` marca luego cada
 * comparación del front con un valor que ya no existe. También falla un tipo cuyo enum PHP se renombró o se borró.
 */

/**
 * Tipos de `enums.ts` que no son espejo de un enum PHP.
 *
 * @return list<string>
 */
function tsEnumContractHelperTypes(): array
{
    return ['ProductDocumentType', 'ToneEnumName', 'EnumCase', 'SharedEnums'];
}

/**
 * Cada `export type Nombre = ...;` de `enums.ts` con sus literales tal como están escritos (`'draft'` con comillas, `30`
 * sin ellas), para distinguir un enum de texto de uno de enteros. Un tipo que no es una unión de literales (por ejemplo
 * `Exclude<...>` o un objeto) queda con `null`.
 *
 * @return array<string, list<string>|null>
 */
function tsEnumContractTypes(): array
{
    $source = file_get_contents(resource_path('js/types/enums.ts'));
    preg_match_all('/export type (\w+) =\s*([^;]+);/', $source, $matches, PREG_SET_ORDER);

    $types = [];

    foreach ($matches as [, $name, $body]) {
        $isLiteralUnion = trim((string) preg_replace("/'[^']*'|\d+|\|/", '', $body)) === '';
        preg_match_all("/'[^']*'|\d+/", $body, $literals);

        $types[$name] = $isLiteralUnion ? $literals[0] : null;
    }

    return $types;
}

/**
 * Los casos de un enum PHP escritos como literales de TypeScript: `'draft'` para uno de texto, `30` para uno de enteros.
 *
 * @param  class-string<BackedEnum>  $enum
 * @return list<string>
 */
function tsEnumContractLiterals(string $enum): array
{
    return array_map(
        fn (BackedEnum $case): string => is_int($case->value) ? (string) $case->value : "'{$case->value}'",
        $enum::cases(),
    );
}

test('cada tipo de enums.ts es espejo exacto de su enum PHP', function (): void {
    $types = array_diff_key(tsEnumContractTypes(), array_flip(tsEnumContractHelperTypes()));

    expect($types)->not->toBeEmpty();

    foreach ($types as $name => $literals) {
        $enum = "App\\Enums\\{$name}";

        expect(enum_exists($enum) && is_subclass_of($enum, BackedEnum::class))
            ->toBeTrue("{$name} no tiene un enum respaldado {$enum}: si es un tipo auxiliar, agregarlo a tsEnumContractHelperTypes()");
        expect($literals)->not->toBeNull("{$name} debe ser una unión de literales, como el enum PHP");
        expect($literals)->toEqualCanonicalizing(tsEnumContractLiterals($enum), "{$name} no coincide con {$enum}");
    }
});

test('cada enum que castea un modelo tiene su tipo en enums.ts', function (): void {
    $types = tsEnumContractTypes();

    foreach (array_unique(ModelEnumCasts::all()) as $qualified => $enum) {
        expect($types)->toHaveKey(class_basename($enum), message: "Falta el tipo {$enum} en enums.ts (lo usa {$qualified})");
    }
});

test('ToneEnumName lista los mismos enums que ToneEnums::ALL', function (): void {
    expect(tsEnumContractTypes()['ToneEnumName'])->toEqualCanonicalizing(
        array_map(fn (string $enum): string => "'".class_basename($enum)."'", ToneEnums::ALL),
    );
});
