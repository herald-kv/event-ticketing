<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Enums\Role;
use App\Models\Event;
use App\Models\User;
use App\Support\StampedeWorker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('demo:stampede
    {event? : Existing event id (omit to create a fresh event)}
    {--seats=5 : Seats for a fresh event}
    {--concurrency=50 : Number of simultaneous booking attempts (separate processes)}
    {--quantity=1 : Tickets per attempt}')]
#[Description('Demo: fire genuinely concurrent booking attempts at one event and prove nothing is oversold')]
final class DemoStampede extends Command
{
    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->components->error('Demo commands are disabled in production.');

            return self::FAILURE;
        }

        $concurrency = max(1, (int) $this->option('concurrency'));
        $quantity = max(1, (int) $this->option('quantity'));
        $event = $this->argument('event') !== null
            ? Event::query()->findOrFail((int) $this->argument('event'))
            : $this->freshEvent(max(1, (int) $this->option('seats')));

        $this->components->info(sprintf(
            'Event #%d "%s": %d of %d seats available. Launching %d processes, %d ticket(s) each...',
            $event->id, $event->title, $event->available_seats, $event->total_seats, $concurrency, $quantity,
        ));

        $users = $this->attendees($concurrency);
        $startAt = microtime(true) + 3 + $concurrency / 25; // time for every process to boot
        $eventId = $event->id;

        $tasks = $users->map(fn (User $user): \Closure => StampedeWorker::holdTask($user->id, $eventId, $quantity, 'stampede-'.Str::uuid(), $startAt))->all();

        $results = collect(array_values(Concurrency::driver('process')->run($tasks)));

        $this->report($event->fresh() ?? $event, $results);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, mixed>  $results  one StampedeWorker result array per process
     */
    private function report(Event $event, Collection $results): void
    {
        $succeeded = $results->where('ok', true);
        $failures = $results->where('ok', false)->countBy('code');
        $occupied = (int) $event->bookings()->whereIn('status', BookingStatus::occupying())->sum('quantity');
        $consistent = $event->available_seats >= 0 && $event->available_seats + $occupied === $event->total_seats;

        $this->table(['Outcome', 'Requests'], [
            ['Booked', $succeeded->count()],
            ...$failures->map(fn (int $count, string $code): array => ["Rejected: {$code}", $count])->values()->all(),
        ]);

        $this->table(['Inventory', 'Value'], [
            ['Total seats', $event->total_seats],
            ['Held or sold', $occupied],
            ['Available now', $event->available_seats],
            ['Slowest request (incl. lock wait)', $results->max('waited_ms').' ms'],
        ]);

        $consistent
            ? $this->components->info('No overselling: available + held/sold = total, and available >= 0.')
            : $this->components->error('INVENTORY INCONSISTENT.');
    }

    private function freshEvent(int $seats): Event
    {
        $organiser = User::query()->where('role', Role::Organiser)->orderBy('id')->firstOrFail();

        $event = new Event([
            'title' => 'Stampede Demo '.now()->format('H:i:s'),
            'venue' => 'Demo Arena',
            'starts_at' => now()->addDays(7),
            'price_paise' => 99_900,
        ]);
        $event->organiser()->associate($organiser);
        $event->total_seats = $seats;
        $event->available_seats = $seats;
        $event->status = EventStatus::Published;
        $event->published_at = now()->toImmutable();
        $event->save();

        return $event;
    }

    /**
     * @return Collection<int, User>
     */
    private function attendees(int $count): Collection
    {
        $password = Hash::make(Str::random(32)); // hashed once; these accounts cannot log in

        return collect(range(1, $count))->map(function (int $i) use ($password): User {
            $user = User::query()->firstOrNew(['email' => "stampede{$i}@event-ticketing.test"]);

            if (! $user->exists) {
                $user->forceFill(['name' => "Stampede {$i}", 'password' => $password, 'role' => Role::Attendee])->save();
            }

            return $user;
        });
    }
}
