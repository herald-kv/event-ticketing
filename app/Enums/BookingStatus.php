<?php

declare(strict_types=1);

namespace App\Enums;

use App\Exceptions\InvalidStateTransition;

enum BookingStatus: string
{
    case Held = 'held';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function canTransitionTo(self $to): bool
    {
        return match ($this) {
            self::Held => in_array($to, [self::Confirmed, self::Cancelled, self::Expired], true),
            self::Confirmed => $to === self::Cancelled,
            self::Cancelled, self::Expired => false,
        };
    }

    /**
     * @throws InvalidStateTransition
     */
    public function assertCanTransitionTo(self $to): void
    {
        if (! $this->canTransitionTo($to)) {
            throw InvalidStateTransition::between('booking', $this->value, $to->value);
        }
    }

    /**
     * Whether a booking in this state counts against the event's inventory.
     */
    public function occupiesSeats(): bool
    {
        return match ($this) {
            self::Held, self::Confirmed => true,
            self::Cancelled, self::Expired => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function occupying(): array
    {
        return array_values(array_filter(self::cases(), fn (self $s): bool => $s->occupiesSeats()));
    }
}
