<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\DTOs\WebhookPayload;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PaymentService;
use App\Support\StampedeWorker;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Genuine concurrency: every task runs in its own PHP process with its own
 * PostgreSQL connection, and all of them wait for a shared start time. A sequential
 * loop could never expose a race; these can.
 */

function startAt(int $processes): float
{
    return microtime(true) + 2 + $processes / 25;
}

it('never oversells: 50 processes race for 5 seats', function (): void {
    $event = Event::factory()->seats(5)->create();
    $users = User::factory()->count(50)->attendee()->create();
    $start = startAt(50);

    $tasks = $users
        ->map(fn (User $user): Closure => StampedeWorker::holdTask($user->id, $event->id, 1, (string) Str::uuid(), $start))
        ->all();

    $results = collect(array_values(Concurrency::driver('process')->run($tasks)));

    expect($results->where('ok', true))->toHaveCount(5)
        ->and($results->where('ok', false)->pluck('code')->unique()->values()->all())->toBe(['SOLD_OUT'])
        ->and($event->fresh()?->available_seats)->toBe(0)
        ->and(Booking::query()->count())->toBe(5);
    assertInventoryConsistent($event);
});

it('creates exactly one booking when the same key is sent concurrently', function (): void {
    $event = Event::factory()->seats(10)->create();
    $user = attendee();
    $start = startAt(10);
    $tasks = array_fill(0, 10, StampedeWorker::holdTask($user->id, $event->id, 2, 'one-and-only', $start));

    $results = collect(array_values(Concurrency::driver('process')->run($tasks)));

    expect($results->every(fn (array $r): bool => $r['ok']))->toBeTrue()
        ->and($results->pluck('booking_id')->unique())->toHaveCount(1)
        ->and(Booking::query()->count())->toBe(1)
        ->and($event->fresh()?->available_seats)->toBe(8);
    assertInventoryConsistent($event);
});

it('grants idempotency key ownership to exactly one concurrent request', function (): void {
    $userId = attendee()->id;
    $start = startAt(10);

    $tasks = array_fill(0, 10, StampedeWorker::claimTask($userId, 'bookings.store', 'contended', 'same-hash', $start));

    $decisions = collect(array_values(Concurrency::driver('process')->run($tasks)))->countBy();

    expect($decisions->get('Proceed'))->toBe(1)
        ->and($decisions->get('InProgress'))->toBe(9);
});

it('resolves a payment racing the expiry sweep to one consistent outcome', function (int $round): void {
    Queue::fake();
    $event = Event::factory()->seats(3)->create();
    $booking = app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, 2, "race-{$round}"));
    $payment = app(PaymentService::class)->initiate($booking);
    $payment->forceFill(['provider_transaction_id' => "txn_race_{$round}"])->save();

    $start = startAt(2);
    // The hold lapses exactly when both processes start.
    $booking->forceFill(['hold_expires_at' => now()->setTimestamp((int) ceil($start))])->save();
    $payload = new WebhookPayload("evt_race_{$round}", "txn_race_{$round}", $payment->idempotency_key, $payment->amount_paise, 'INR', true);

    Concurrency::driver('process')->run([
        StampedeWorker::webhookTask($payload, $start),
        StampedeWorker::expireTask($booking->id, $start),
    ]);

    $booking->refresh();
    $payment->refresh();

    $confirmed = $booking->status === BookingStatus::Confirmed && $payment->status === PaymentStatus::Succeeded;
    $refunded = $booking->status === BookingStatus::Expired
        && in_array($payment->status, [PaymentStatus::RefundPending, PaymentStatus::Refunded], true);

    expect($confirmed || $refunded)->toBeTrue()
        ->and(Payment::query()->where('status', PaymentStatus::Succeeded)->count())->toBeLessThanOrEqual(1);
    assertInventoryConsistent($event);
})->with([1, 2, 3]);

it('runs the server-side stampede from the demo console', function (): void {
    organiser();

    Pest\Laravel\postJson('/api/v1/demo/stampede/processes', ['seats' => 2, 'requests' => 6])
        ->assertOk()
        ->assertJsonPath('booked', 2)
        ->assertJsonPath('rejected.SOLD_OUT', 4)
        ->assertJsonPath('inventory.consistent', true);
});
