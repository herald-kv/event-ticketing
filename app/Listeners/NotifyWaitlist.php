<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\BookingCancelled;
use App\Events\BookingExpired;
use App\Jobs\NotifyWaitlistEntries;

/**
 * Seats were released: tell the next people in line.
 */
final class NotifyWaitlist
{
    public function handle(BookingCancelled|BookingExpired $event): void
    {
        NotifyWaitlistEntries::dispatch($event->eventId, $event->quantity, $event->bookingId);
    }
}
