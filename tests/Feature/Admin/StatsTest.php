<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Services\BookingService;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/**
 * A confirmed, paid booking.
 */
function paidBooking(Event $event, int $quantity, int $amount): Booking
{
    $booking = Booking::factory()->confirmed()->for($event)->create(['quantity' => $quantity, 'amount_paise' => $amount]);
    Payment::factory()->succeeded()->for($booking)->create(['amount_paise' => $amount]);

    return $booking;
}

it('counts confirmed tickets and successful, unrefunded revenue', function (): void {
    $event = Event::factory()->create();
    paidBooking($event, 2, 200_000);
    paidBooking($event, 1, 100_000);
    Booking::factory()->for($event)->create(['quantity' => 5]); // held: not sold
    Booking::factory()->for($event)->create(['quantity' => 4, 'status' => BookingStatus::Expired]);
    $refunded = paidBooking($event, 3, 300_000);
    $refunded->forceFill(['status' => BookingStatus::Cancelled])->save();
    $refunded->payments()->update(['status' => 'refunded']);
    Payment::factory()->failed()->for(Booking::factory()->for($event)->create())->create(['amount_paise' => 999_900]);

    Sanctum::actingAs(admin());

    getJson('/api/v1/admin/stats')
        ->assertOk()
        ->assertJsonPath('data.tickets_sold', 3)
        ->assertJsonPath('data.revenue.paise', 300_000)
        ->assertJsonPath('data.revenue.formatted', '₹3,000.00')
        ->assertJsonPath('data.refunded.paise', 300_000);
});

it('reports stats per event', function (): void {
    $mine = Event::factory()->create();
    paidBooking($mine, 2, 200_000);
    paidBooking(Event::factory()->create(), 7, 700_000);
    Sanctum::actingAs(admin());

    getJson("/api/v1/admin/stats?event_id={$mine->id}")
        ->assertOk()
        ->assertJsonPath('data.event_id', $mine->id)
        ->assertJsonPath('data.tickets_sold', 2)
        ->assertJsonPath('data.revenue.paise', 200_000);
});

it('serves stats from the cache until a booking changes', function (): void {
    $event = Event::factory()->seats(5)->create(['price_paise' => 50_000]);
    Sanctum::actingAs(admin());
    getJson('/api/v1/admin/stats')->assertJsonPath('data.tickets_sold', 0);
    expect(Cache::has('stats:global'))->toBeTrue();

    // Confirm a booking through the real flow: the listener clears the cache.
    $payment = pendingPayment(app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, 2, 'k')));
    sendWebhook(webhookPayload($payment))->assertOk();
    expect(Cache::has('stats:global'))->toBeFalse();

    Sanctum::actingAs(admin());
    getJson('/api/v1/admin/stats')->assertJsonPath('data.tickets_sold', 2)->assertJsonPath('data.revenue.paise', 100_000);

    // Cancel it: tickets and revenue both drop out.
    Sanctum::actingAs($payment->booking->user);
    postJson("/api/v1/bookings/{$payment->booking_id}/cancel")->assertOk();

    Sanctum::actingAs(admin());
    getJson('/api/v1/admin/stats')
        ->assertJsonPath('data.tickets_sold', 0)
        ->assertJsonPath('data.revenue.paise', 0)
        ->assertJsonPath('data.refunded.paise', 100_000);
});

it('is admin only', function (string $role): void {
    Sanctum::actingAs($role === 'organiser' ? organiser() : attendee());

    getJson('/api/v1/admin/stats')->assertForbidden();
})->with(['organiser', 'attendee']);
