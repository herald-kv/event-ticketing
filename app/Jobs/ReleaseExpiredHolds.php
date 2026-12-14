<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Services\BookingService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recovery sweep, scheduled every minute. Lapsed holds are also released lazily
 * by the booking flow, so availability does not depend on this job running.
 *
 * Each booking is expired in its own short transaction, which locks the event
 * and then the booking and re-checks the state, so this job can never race a
 * payment confirmation into a double release.
 */
final class ReleaseExpiredHolds implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public int $timeout = 110;

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(BookingService $bookings): void
    {
        $released = 0;

        Booking::query()
            ->select('id')
            ->where('status', BookingStatus::Held)
            ->where('hold_expires_at', '<=', now())
            ->chunkById(100, function (Collection $chunk) use ($bookings, &$released): void {
                foreach ($chunk as $booking) {
                    $released += (int) $bookings->expire($booking->id);
                }
            });

        if ($released > 0) {
            Log::info('Released expired holds.', ['count' => $released]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Releasing expired holds failed.', ['exception' => $exception !== null ? $exception::class : null]);
    }
}
