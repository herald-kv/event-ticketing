<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Enums\Role;
use App\Events\EventPublished;
use App\Models\Booking;
use App\Models\Event;
use App\Models\FakeProviderCharge;
use App\Models\Payment;
use App\Models\User;
use App\Services\FakePaymentProvider;
use App\Support\StampedeWorker;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo-only helpers shared by the demo console and the demo:* artisan commands.
 * Nothing here is reachable in production (see EnsureDemoConsoleEnabled and the
 * production checks in the commands).
 *
 * These helpers only do what a real client cannot: sign webhooks (the secret stays
 * on the server), fast-forward a hold's clock, and prepare many attendees. Every
 * booking still goes through the real BookingService or HTTP API.
 */
final class DemoToolkit
{
    public const string STAMPEDE_TOKEN = 'stampede-demo';

    public function __construct(private readonly FakePaymentProvider $provider) {}

    public function expireHold(int $bookingId): bool
    {
        return Booking::query()
            ->whereKey($bookingId)
            ->where('status', BookingStatus::Held)
            ->update(['hold_expires_at' => now()->subSecond()]) === 1;
    }

    /**
     * Re-deliver (or forge) the provider webhook for a payment attempt, over real HTTP.
     *
     * @param  'deliver'|'replay'|'tamper'|'wrong_amount'  $mode
     * @return list<array{delivery: int, status: int, body: mixed}>
     */
    public function redeliverWebhook(Payment $payment, string $mode = 'deliver', string $status = 'succeeded'): array
    {
        $charge = FakeProviderCharge::query()->where('idempotency_key', $payment->idempotency_key)->first()
            ?? throw new RuntimeException('The provider has not charged this attempt yet. Is the queue worker running?');

        $payload = $this->provider->webhookPayload($charge, $status);

        if ($mode === 'wrong_amount') {
            $payload['amount_paise'] += 100;
            $payload['id'] .= '_wrong_amount';
        }

        $tampered = $mode === 'tamper'
            ? json_encode([...$payload, 'amount_paise' => 1], JSON_THROW_ON_ERROR)
            : null;

        $deliveries = [];
        foreach (range(1, $mode === 'replay' ? 2 : 1) as $n) {
            $response = $this->provider->deliver($payload, $tampered);
            $deliveries[] = ['delivery' => $n, 'status' => $response->status(), 'body' => $response->json()];
        }

        return $deliveries;
    }

    public function freshStampedeEvent(int $seats): Event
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

        EventPublished::dispatch($event->id); // refreshes the cached public listing

        return $event;
    }

    /**
     * Attendee accounts for the stampede. They cannot log in (random password).
     *
     * @return Collection<int, User>
     */
    public function stampedeAttendees(int $count): Collection
    {
        $password = Hash::make(Str::random(32)); // hashed once

        return collect(range(1, $count))->map(function (int $i) use ($password): User {
            $user = User::query()->firstOrNew(['email' => "stampede{$i}@event-ticketing.test"]);

            if (! $user->exists) {
                $user->forceFill(['name' => "Stampede {$i}", 'password' => $password, 'role' => Role::Attendee])->save();
            }

            return $user;
        });
    }

    /**
     * Fresh API tokens for the stampede attendees (old demo tokens are revoked).
     *
     * @param  Collection<int, User>  $users
     * @return list<string>
     */
    public function issueTokens(Collection $users): array
    {
        return $users->map(function (User $user): string {
            $user->tokens()->where('name', self::STAMPEDE_TOKEN)->delete();

            return $user->createToken(self::STAMPEDE_TOKEN)->plainTextToken;
        })->values()->all();
    }

    /**
     * N separate PHP processes, each with its own DB connection, released together.
     *
     * @return Collection<int, mixed> one StampedeWorker result per process
     */
    public function runProcessStampede(Event $event, int $count, int $quantity = 1): Collection
    {
        $startAt = microtime(true) + 3 + $count / 25; // time for every process to boot
        $tasks = $this->stampedeAttendees($count)
            ->map(fn (User $user): \Closure => StampedeWorker::holdTask($user->id, $event->id, $quantity, 'stampede-'.Str::uuid(), $startAt))
            ->all();

        return collect(array_values(Concurrency::driver('process')->run($tasks)));
    }

    /**
     * The inventory invariant: available + held/sold = total, and available >= 0.
     *
     * @return array{event_id: int, total_seats: int, occupied: int, available: int, consistent: bool}
     */
    public function inventory(Event $event): array
    {
        $event->refresh();
        $occupied = (int) $event->bookings()->whereIn('status', BookingStatus::occupying())->sum('quantity');

        return [
            'event_id' => $event->id,
            'total_seats' => $event->total_seats,
            'occupied' => $occupied,
            'available' => $event->available_seats,
            'consistent' => $event->available_seats >= 0 && $event->available_seats + $occupied === $event->total_seats,
        ];
    }
}
