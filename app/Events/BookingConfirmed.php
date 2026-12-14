<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched only after the surrounding transaction commits: listeners never
 * react to a change that was rolled back.
 */
final class BookingConfirmed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $bookingId,
        public readonly int $eventId,
        public readonly int $userId,
        public readonly int $quantity,
    ) {}
}
