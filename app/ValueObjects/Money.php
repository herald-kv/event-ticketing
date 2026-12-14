<?php

declare(strict_types=1);

namespace App\ValueObjects;

use InvalidArgumentException;

/**
 * An amount in the currency's minor unit (paise for INR). Never a float.
 *
 * Not a `readonly class`: PHP does not allow hooked properties to be readonly,
 * so the data properties are readonly individually and `$formatted` is a
 * virtual, get-only property hook.
 */
final class Money
{
    public string $formatted {
        get => sprintf(
            '%s%s.%02d',
            $this->symbol(),
            number_format(intdiv($this->paise, 100)),
            $this->paise % 100,
        );
    }

    public function __construct(
        public readonly int $paise,
        public readonly string $currency = 'INR',
    ) {
        if ($paise < 0) {
            throw new InvalidArgumentException('Money cannot be negative.');
        }
    }

    public static function inr(int $paise): self
    {
        return new self($paise, 'INR');
    }

    public function times(int $quantity): self
    {
        return new self($this->paise * $quantity, $this->currency);
    }

    public function equals(self $other): bool
    {
        return $this->paise === $other->paise && $this->currency === $other->currency;
    }

    /**
     * @return array{paise: int, currency: string, formatted: string}
     */
    public function toArray(): array
    {
        return ['paise' => $this->paise, 'currency' => $this->currency, 'formatted' => $this->formatted];
    }

    private function symbol(): string
    {
        return match ($this->currency) {
            'INR' => '₹',
            default => $this->currency.' ',
        };
    }
}
