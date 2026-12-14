<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Event;
use App\Models\User;
use App\Notifications\SeatsAvailableNotification;
use App\Services\WaitlistService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One job per seat release (unique per event and released booking), so the
 * same release cannot notify twice even if its listener runs twice.
 */
final class NotifyWaitlistEntries implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    public function __construct(
        public readonly int $eventId,
        public readonly int $releasedSeats,
        public readonly int $sourceBookingId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function uniqueId(): string
    {
        return "{$this->eventId}:{$this->sourceBookingId}";
    }

    public function handle(WaitlistService $waitlist): void
    {
        $event = Event::query()->find($this->eventId);

        if ($event === null || ! $event->isBookable()) {
            return;
        }

        // Entries are marked as notified before anything is sent.
        $entries = $waitlist->claimNextToNotify($event->id, $this->releasedSeats);
        $users = User::query()->whereKey($entries->pluck('user_id'))->get();

        foreach ($users as $user) {
            $user->notify(new SeatsAvailableNotification($event));
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Waitlist notification failed.', [
            'event_id' => $this->eventId,
            'booking_id' => $this->sourceBookingId,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }
}
