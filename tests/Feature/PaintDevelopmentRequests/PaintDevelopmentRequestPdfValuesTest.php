<?php

declare(strict_types=1);

use App\Http\Requests\PaintDevelopmentRequests\StorePaintDevelopmentRequest;
use App\Models\PaintDevelopmentRequest;
use App\Support\PaintDevelopmentOptions;

it('shows a zero as a value and formats the technical numbers', function () {
    expect(PaintDevelopmentRequest::displayPayloadValue('application_payload', 'voc', 0))->toBe('0')
        ->and(PaintDevelopmentRequest::displayPayloadValue('application_payload', 'voc', '0'))->toBe('0')
        ->and(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'temp_min', '-5.5'))->toBe('-5,5')
        ->and(PaintDevelopmentRequest::displayPayloadValue('performance_payload', 'camara_obj', 1000))->toBe('1.000');
});

it('shows the empty mark only for what has no value', function (mixed $value) {
    expect(PaintDevelopmentRequest::displayPayloadValue('application_payload', 'voc', $value))->toBe('—');
})->with([[null], [''], [[]]]);

it('leaves free text and text inside a numeric field as written', function () {
    expect(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'sustrato', '1000'))->toBe('1000')
        ->and(PaintDevelopmentRequest::displayPayloadValue('application_payload', 'manos', '3,5,1'))->toBe('3,5,1')
        ->and(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'preparacion', ['SA 2.5', 'St 3']))->toBe('SA 2.5, St 3');
});

it('shows the label of each option code, and an unknown value as written', function () {
    expect(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'sustrato', 'carbon_steel'))->toBe('Acero al carbono')
        ->and(PaintDevelopmentRequest::displayPayloadValue('specifications_payload', 'presentacion', ['gallon', 'five_gallons']))
        ->toBe('Galón, 5 galones')
        ->and(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'pintura_existente', 'yes'))->toBe('Sí')
        ->and(PaintDevelopmentRequest::displayPayloadValue('context_payload', 'otro_sustrato', 'other'))->toBe('other');
});

it('validates every option list against its codes, and the conditions use those codes', function () {
    $rules = (new StorePaintDevelopmentRequest)->rules();

    foreach (PaintDevelopmentOptions::LISTS as $payload => $fields) {
        foreach ($fields as $field => $options) {
            $key = array_key_exists("{$payload}.{$field}.*", $rules) ? "{$payload}.{$field}.*" : "{$payload}.{$field}";

            expect($rules)->toHaveKey($key)
                ->and(collect($rules[$key])->map(fn (mixed $rule) => (string) $rule)->all())
                ->toContain((string) PaintDevelopmentOptions::rule($payload, $field));
        }
    }

    foreach (PaintDevelopmentRequest::CONDITIONAL_PAYLOAD_FIELDS as $field => $condition) {
        $payload = collect(PaintDevelopmentRequest::PAYLOAD_FIELD_LABELS)->search(fn (array $labels) => array_key_exists($field, $labels));

        expect(PaintDevelopmentOptions::LISTS[$payload][$condition['source']])->toHaveKey($condition['value'])
            ->and($rules["{$payload}.{$field}"])->toContain("required_if:{$payload}.{$condition['source']},{$condition['value']}");
    }
});

it('keeps the numeric fields the same as the validation rules and the form', function () {
    $listed = collect(PaintDevelopmentRequest::NUMERIC_PAYLOAD_FIELDS)
        ->flatMap(fn (array $fields, string $payload) => array_map(fn (string $field) => "{$payload}.{$field}", $fields))
        ->sort()
        ->values()
        ->all();

    $validated = collect((new StorePaintDevelopmentRequest)->rules())
        ->filter(fn (mixed $rules) => is_array($rules) && array_intersect(['numeric', 'integer'], array_filter($rules, 'is_string')) !== [])
        ->keys()
        ->filter(fn (string $key) => str_contains($key, '_payload.'))
        ->sort()
        ->values()
        ->all();

    preg_match('/NUMERIC_FIELDS_BY_PAYLOAD = \{(.*?)\} as const/s', file_get_contents(resource_path('js/components/paint-development-requests/numeric-payload.ts')), $block);
    preg_match_all('/(\w+_payload): \[(.*?)\]/s', $block[1], $groups, PREG_SET_ORDER);

    $inForm = collect($groups)
        ->flatMap(function (array $group) {
            preg_match_all("/'(\w+)'/", $group[2], $fields);

            return array_map(fn (string $field) => "{$group[1]}.{$field}", $fields[1]);
        })
        ->sort()
        ->values()
        ->all();

    expect($listed)->toBe($validated)->toBe($inForm);
});

it('defines a readable Spanish label for every validated payload field', function () {
    $labeled = collect(PaintDevelopmentRequest::PAYLOAD_FIELD_LABELS)
        ->flatMap(fn (array $fields, string $payload) => array_map(fn (string $field) => "{$payload}.{$field}", array_keys($fields)))
        ->sort()
        ->values()
        ->all();

    $validated = collect((new StorePaintDevelopmentRequest)->rules())
        ->keys()
        ->filter(fn (string $key) => preg_match('/^\w+_payload\.\w+$/', $key) === 1)
        ->sort()
        ->values()
        ->all();

    expect($labeled)->toBe($validated);
});

it('filters conditional payload fields and groups short fields before full-width fields', function () {
    $rowsWhenHidden = PaintDevelopmentRequest::pdfPayloadRows('context_payload', [
        'sustrato' => 'carbon_steel',
        'otro_sustrato' => '',
        'estado_superficie' => 'new_unpainted',
        'pintura_existente' => 'no',
        'sistema_existente' => '',
        'preparacion' => ['abrasive_blasting', 'cleaning_degreasing'],
        'temp_min' => '-5',
        'temp_max' => '80',
        'quimicos' => 'Salpicaduras de aceite',
    ]);

    $keysWhenHidden = collect($rowsWhenHidden)->flatten(1)->pluck('key')->all();

    expect($keysWhenHidden)
        ->toBe(['sustrato', 'estado_superficie', 'pintura_existente', 'preparacion', 'temp_min', 'temp_max', 'quimicos'])
        ->and($rowsWhenHidden[0])->toHaveCount(2)
        ->and($rowsWhenHidden[1])->toHaveCount(2)
        ->and($rowsWhenHidden[2])->toHaveCount(2)
        ->and($rowsWhenHidden[2][0]['label'])->toBe('Temp. mín. de servicio (°C)')
        ->and($rowsWhenHidden[2][1]['label'])->toBe('Temp. máx. de servicio (°C)')
        ->and($rowsWhenHidden[3])->toHaveCount(1)
        ->and($rowsWhenHidden[3][0]['full_width'])->toBeTrue();

    $rowsWhenShown = PaintDevelopmentRequest::pdfPayloadRows('context_payload', [
        'sustrato' => 'other',
        'otro_sustrato' => 'Fibra de vidrio',
        'pintura_existente' => 'yes',
        'sistema_existente' => 'Epóxico antiguo en dos capas',
    ]);

    $keysWhenShown = collect($rowsWhenShown)->flatten(1)->pluck('key')->all();

    expect($keysWhenShown)->toBe(['sustrato', 'otro_sustrato', 'pintura_existente', 'sistema_existente']);
});

it('keeps conditional and full-width payload fields aligned with the frontend form and validation rules', function () {
    preg_match_all(
        "/(\w+): \{\s*source: '(\w+)',\s*value: '([^']+)'\s*\}/u",
        file_get_contents(resource_path('js/components/paint-development-requests/conditional-fields.ts')),
        $matches,
        PREG_SET_ORDER
    );

    $inFrontend = collect($matches)
        ->mapWithKeys(fn (array $match) => [$match[1] => ['source' => $match[2], 'value' => $match[3]]])
        ->all();

    expect(PaintDevelopmentRequest::CONDITIONAL_PAYLOAD_FIELDS)->toBe($inFrontend);

    $textAreaFieldsInRules = collect((new StorePaintDevelopmentRequest)->rules())
        ->filter(fn (mixed $rules) => is_array($rules) && in_array('max:5000', $rules, true))
        ->keys()
        ->sort()
        ->values()
        ->all();

    $fullWidthFields = collect(PaintDevelopmentRequest::FULL_WIDTH_PAYLOAD_FIELDS)
        ->flatMap(fn (array $fields, string $payload) => array_map(fn (string $field) => "{$payload}.{$field}", $fields))
        ->all();

    foreach ($textAreaFieldsInRules as $textAreaField) {
        expect($fullWidthFields)->toContain($textAreaField);
    }
});

it('handles numeric payload keys without throwing a TypeError', function () {
    $rows = PaintDevelopmentRequest::pdfPayloadRows('context_payload', [
        0 => 'Valor con clave entera',
        'sustrato' => 'carbon_steel',
    ]);

    $keys = collect($rows)->flatten(1)->pluck('key')->all();

    expect($keys)->toBe(['sustrato', '0']);
});
