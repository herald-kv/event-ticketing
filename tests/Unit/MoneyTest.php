<?php

declare(strict_types=1);

use App\ValueObjects\Money;

it('formats paise through the property hook without floats', function (int $paise, string $expected): void {
    expect(Money::inr($paise)->formatted)->toBe($expected);
})->with([
    [0, '₹0.00'],
    [5, '₹0.05'],
    [149_900, '₹1,499.00'],
    [123_456_789, '₹1,234,567.89'],
]);

it('multiplies by quantity and compares by value', function (): void {
    expect(Money::inr(99_900)->times(3)->equals(Money::inr(299_700)))->toBeTrue()
        ->and(Money::inr(100)->equals(new Money(100, 'USD')))->toBeFalse();
});

it('rejects negative amounts', function (): void {
    Money::inr(-1);
})->throws(InvalidArgumentException::class);
