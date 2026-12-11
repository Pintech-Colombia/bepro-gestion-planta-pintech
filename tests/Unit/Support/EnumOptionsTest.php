<?php

declare(strict_types=1);

use App\Enums\Contracts\HasLabel;
use App\Enums\SalesOrderStatus;
use App\Support\EnumOptions;
use Tests\TestCase;

// `label()` traduce con `__()`: hace falta la aplicación.
uses(TestCase::class);

enum TestEnumStatus: string implements HasLabel
{
    case Draft = 'draft';
    case Sent = 'sent';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Borrador',
            self::Sent => 'Enviado',
        };
    }
}

it('maps enum cases to value label arrays', function () {
    $result = EnumOptions::for(TestEnumStatus::cases());

    expect($result)->toBe([
        ['value' => 'draft', 'label' => 'Borrador'],
        ['value' => 'sent', 'label' => 'Enviado'],
    ]);
});

it('returns empty array for empty input', function () {
    $result = EnumOptions::for([]);

    expect($result)->toBe([]);
});

it('adds the tone of enums that implement HasTone', function () {
    $result = EnumOptions::for(SalesOrderStatus::cases());

    expect($result[0])->toBe(['value' => 'pending_approval', 'label' => 'Por aprobar', 'tone' => 'warning'])
        ->and(array_column($result, 'tone'))->toHaveCount(count(SalesOrderStatus::cases()));
});

it('leaves out the tone of enums without HasTone', function () {
    expect(EnumOptions::for(TestEnumStatus::cases())[0])->not->toHaveKey('tone');
});
