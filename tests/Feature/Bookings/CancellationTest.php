<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Events\BookingCancelled;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Services\BookingService;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\freezeTime;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

function bookingFor(Event $event, int $quantity = 2): Booking
{
    return app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, $quantity, (string) Str::uuid()));
}

it('cancels a held booking and returns its seats', function (): void {
    EventBus::fake([BookingCancelled::class]);
    $event = Event::factory()->seats(5)->create();
    $booking = bookingFor($event);
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($event->fresh()?->available_seats)->toBe(5);
    EventBus::assertDispatched(BookingCancelled::class, fn (BookingCancelled $e): bool => $e->quantity === 2);
    assertInventoryConsistent($event);
});

it('cancels a confirmed booking and refunds the payment', function (): void {
    $event = Event::factory()->seats(5)->create();
    $booking = bookingFor($event);
    $booking->forceFill(['status' => BookingStatus::Confirmed, 'confirmed_at' => now()])->save();
    $payment = Payment::factory()->succeeded()->for($booking)->create(['amount_paise' => $booking->amount_paise]);
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Refunded)
        ->and($event->fresh()?->available_seats)->toBe(5);
    assertInventoryConsistent($event);
});

it('restores seats only once when cancelled twice', function (): void {
    $event = Event::factory()->seats(5)->create();
    $booking = bookingFor($event);
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();
    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertConflict()->assertJsonPath('error.code', 'BOOKING_NOT_CANCELLABLE');

    expect($event->fresh()?->available_seats)->toBe(5);
    assertInventoryConsistent($event);
});

function confirmedBookingFor(Event $event): Booking
{
    $booking = bookingFor($event);
    $booking->forceFill(['status' => BookingStatus::Confirmed, 'confirmed_at' => now()])->save();
    Payment::factory()->succeeded()->for($booking)->create(['amount_paise' => $booking->amount_paise]);

    return $booking;
}

it('allows cancelling a paid booking exactly 24 hours before the event but not one second later', function (): void {
    freezeTime();
    $event = Event::factory()->seats(5)->create(['starts_at' => now()->addHours(24)]);
    $allowed = confirmedBookingFor($event);
    $rejected = confirmedBookingFor($event);

    Sanctum::actingAs($allowed->user);
    postJson("/api/v1/bookings/{$allowed->id}/cancel")->assertOk();

    travel(1)->second();
    Sanctum::actingAs($rejected->user);
    postJson("/api/v1/bookings/{$rejected->id}/cancel")
        ->assertUnprocessable()->assertJsonPath('error.code', 'CANCELLATION_WINDOW_CLOSED');

    expect($rejected->fresh()?->status)->toBe(BookingStatus::Confirmed)
        ->and($rejected->payments()->sole()->status)->toBe(PaymentStatus::Succeeded); // no refund
    assertInventoryConsistent($event);
});

it('lets an unpaid hold be released inside the 24-hour window and returns its seats', function (): void {
    $event = Event::factory()->seats(5)->create(['starts_at' => now()->addHours(3)]);
    $booking = bookingFor($event, 2);
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($event->fresh()?->available_seats)->toBe(5);
    assertInventoryConsistent($event);
});

it('does not let anyone else cancel a booking', function (): void {
    $booking = bookingFor(Event::factory()->create());
    Sanctum::actingAs(attendee());

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertNotFound();
    expect($booking->fresh()?->status)->toBe(BookingStatus::Held);
});

it('reports a lapsed hold as expired instead of cancelling it', function (): void {
    $event = Event::factory()->seats(5)->create();
    $booking = bookingFor($event);
    Sanctum::actingAs($booking->user);
    travel(BookingService::HOLD_MINUTES)->minutes();

    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertUnprocessable()->assertJsonPath('error.code', 'HOLD_EXPIRED');

    expect($booking->fresh()?->status)->toBe(BookingStatus::Expired);
    assertInventoryConsistent($event);
});
