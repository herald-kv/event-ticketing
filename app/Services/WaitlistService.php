<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class WaitlistService
{
    public function join(User $user, Event $event): WaitlistEntry
    {
        if (! $event->isBookable() || $event->available_seats > 0) {
            throw ApiException::eventNotSoldOut();
        }

        try {
            $entry = new WaitlistEntry;
            // Savepoint: a duplicate must not abort an outer transaction (PostgreSQL).
            DB::transaction(fn () => $entry->forceFill(['event_id' => $event->id, 'user_id' => $user->id])->save());

            return $entry;
        } catch (UniqueConstraintViolationException) {
            throw ApiException::alreadyWaitlisted();
        }
    }

    public function leave(User $user, Event $event): void
    {
        $user->waitlistEntries()->where('event_id', $event->id)->firstOrFail()->delete();
    }

    /**
     * 1-based place in the queue among people not yet notified.
     */
    public function position(WaitlistEntry $entry): ?int
    {
        if ($entry->notified_at !== null) {
            return null;
        }

        return WaitlistEntry::query()
            ->where('event_id', $entry->event_id)
            ->whereNull('notified_at')
            ->where('id', '<=', $entry->id)
            ->count();
    }

    /**
     * Claim the next $count un-notified entries in FIFO order and mark them as
     * notified, atomically: the rows are locked and marked inside one transaction,
     * so concurrent jobs can never pick the same person twice.
     *
     * Notifications do not reserve seats: notified users compete through the
     * normal booking flow.
     *
     * @return Collection<int, WaitlistEntry>
     */
    public function claimNextToNotify(int $eventId, int $count): Collection
    {
        return DB::transaction(function () use ($eventId, $count): Collection {
            $entries = WaitlistEntry::query()
                ->where('event_id', $eventId)
                ->whereNull('notified_at')
                ->orderBy('id')
                ->limit($count)
                ->lockForUpdate()
                ->get();

            if ($entries->isNotEmpty()) {
                WaitlistEntry::query()->whereKey($entries->modelKeys())->update(['notified_at' => now()]);
            }

            return $entries->toBase();
        });
    }
}
