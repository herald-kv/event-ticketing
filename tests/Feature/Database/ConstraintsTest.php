<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

use function Pest\Laravel\seed;

it('rejects available seats above capacity at the database level', function (): void {
    $event = Event::factory()->seats(5)->create();

    $event->forceFill(['available_seats' => 6])->save();
})->throws(QueryException::class);

it('rejects negative available seats at the database level', function (): void {
    $event = Event::factory()->seats(1)->create();

    Event::query()->whereKey($event->id)->decrement('available_seats', 2);
})->throws(QueryException::class);

it('allows only one successful payment per booking', function (): void {
    $booking = Booking::factory()->create();
    Payment::factory()->succeeded()->for($booking)->create(['attempt_no' => 1]);

    Payment::factory()->succeeded()->for($booking)->create(['attempt_no' => 2]);
})->throws(UniqueConstraintViolationException::class);

it('allows only one pending attempt per booking', function (): void {
    $booking = Booking::factory()->create();
    Payment::factory()->for($booking)->create(['attempt_no' => 1]);

    Payment::factory()->for($booking)->create(['attempt_no' => 2]);
})->throws(UniqueConstraintViolationException::class);

it('allows a new attempt after a failed one', function (): void {
    $booking = Booking::factory()->create();
    Payment::factory()->failed()->for($booking)->create(['attempt_no' => 1]);
    Payment::factory()->failed()->for($booking)->create(['attempt_no' => 2]);
    Payment::factory()->for($booking)->create(['attempt_no' => 3]);

    expect($booking->payments()->count())->toBe(3)
        ->and($booking->latestPayment()->first()?->status)->toBe(PaymentStatus::Pending);
});

it('allows only one booking per user and idempotency key', function (): void {
    $first = Booking::factory()->create(['idempotency_key' => 'same-key']);

    Booking::factory()->for($first->user)->create(['idempotency_key' => 'same-key']);
})->throws(UniqueConstraintViolationException::class);

it('seeds demo data idempotently with a consistent inventory', function (): void {
    seed();
    seed();

    expect(User::query()->count())->toBe(23);
    Event::query()->each(fn (Event $event) => assertInventoryConsistent($event));
});
