<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\BookingCancelled;
use App\Events\BookingConfirmed;
use App\Events\PaymentRefundRequested;
use App\Services\StatsService;

/**
 * Runs after commit (the events are ShouldDispatchAfterCommit), so the next
 * read recomputes from committed data.
 */
final class InvalidateStatsCache
{
    public function __construct(private readonly StatsService $stats) {}

    public function handle(BookingConfirmed|BookingCancelled|PaymentRefundRequested $event): void
    {
        $this->stats->forget($event->eventId);
    }
}
