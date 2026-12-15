<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Services\BookingService;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\travel;

it('holds seats for ten minutes at the current price', function (): void {
    $event = Event::factory()->seats(10)->create(['price_paise' => 99_900]);

    $response = hold(attendee(), $event->id, 3)
        ->assertCreated()
        ->assertJsonPath('data.status', 'held')
        ->assertJsonPath('data.quantity', 3)
        ->assertJsonPath('data.amount.paise', 299_700)
        ->assertJsonPath('data.amount.formatted', '₹2,997.00');

    $booking = Booking::query()->sole();
    expect($booking->hold_expires_at?->diffInSeconds(now()->addMinutes(10), true))->toBeLessThan(5)
        ->and($response->json('data.hold_expires_at'))->toBe($booking->hold_expires_at?->toIso8601String())
        ->and($event->fresh()?->available_seats)->toBe(7);
    assertInventoryConsistent($event);
});

it('refuses to oversell', function (): void {
    $event = Event::factory()->seats(2)->create();

    hold(attendee(), $event->id, 3)->assertConflict()->assertJsonPath('error.code', 'SOLD_OUT');

    expect(Booking::query()->count())->toBe(0)
        ->and($event->fresh()?->available_seats)->toBe(2);
});

it('validates the quantity', function (int $quantity): void {
    $event = Event::factory()->create();

    hold(attendee(), $event->id, $quantity)->assertUnprocessable()->assertJsonStructure(['error' => ['fields' => ['quantity']]]);
})->with([0, -1, BookingService::MAX_QUANTITY + 1]);

it('refuses unpublished and past events', function (string $state): void {
    $event = $state === 'draft' ? Event::factory()->draft()->create() : Event::factory()->past()->create();

    hold(attendee(), $event->id)->assertUnprocessable()->assertJsonPath('error.code', 'EVENT_NOT_BOOKABLE');
})->with(['draft', 'past']);

it('returns 404 for an unknown event', function (): void {
    hold(attendee(), 999_999)->assertNotFound();
});

it('lets only attendees book', function (): void {
    $event = Event::factory()->create();

    hold(organiser(), $event->id)->assertForbidden();
    hold(admin(), $event->id)->assertForbidden();
});

it('requires a well-formed idempotency key', function (?string $key): void {
    hold(attendee(), Event::factory()->create()->id, 1, $key)
        ->assertBadRequest()
        ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_MISSING');
})->with([null, '', 'has spaces', str_repeat('a', 101)]);

it('releases lapsed holds lazily, without waiting for the scheduler', function (): void {
    $event = Event::factory()->seats(2)->create();
    $first = attendee();
    hold($first, $event->id, 2, 'first')->assertCreated();
    hold(attendee(), $event->id, 1, 'second')->assertConflict();

    travel(BookingService::HOLD_MINUTES)->minutes();

    hold(attendee(), $event->id, 2, 'third')->assertCreated();

    expect($first->bookings()->sole()->status)->toBe(BookingStatus::Expired);
    assertInventoryConsistent($event);
});

it('creates one booking when the service is called twice with the same key', function (): void {
    $event = Event::factory()->seats(5)->create();
    $user = attendee();
    $service = app(BookingService::class);

    $a = $service->hold($user, new HoldTicketsData($event->id, 2, 'same'));
    $b = $service->hold($user, new HoldTicketsData($event->id, 2, 'same'));

    expect($a->id)->toBe($b->id)
        ->and(Booking::query()->count())->toBe(1)
        ->and($event->fresh()?->available_seats)->toBe(3);
});

it('shows a booking only to its owner', function (): void {
    $event = Event::factory()->create();
    $owner = attendee();
    hold($owner, $event->id)->assertCreated();
    $booking = Booking::query()->sole();

    Sanctum::actingAs($owner);
    getJson("/api/v1/bookings/{$booking->id}")->assertOk()->assertJsonPath('data.event.id', $event->id);

    Sanctum::actingAs(attendee());
    getJson("/api/v1/bookings/{$booking->id}")->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
});

it('lists only the callers own bookings', function (): void {
    $event = Event::factory()->create();
    $me = attendee();
    hold($me, $event->id, 1, 'a')->assertCreated();
    hold($me, $event->id, 1, 'b')->assertCreated();
    hold(attendee(), $event->id, 1, 'c')->assertCreated();

    Sanctum::actingAs($me);
    getJson('/api/v1/bookings')->assertOk()->assertJsonCount(2, 'data');
});

it('reports a lapsed hold as expired before the sweeper runs', function (): void {
    $user = attendee();
    hold($user, Event::factory()->create()->id)->assertCreated();
    $booking = Booking::query()->sole();

    travel(11)->minutes();

    Sanctum::actingAs($user);
    getJson("/api/v1/bookings/{$booking->id}")->assertOk()->assertJsonPath('data.status', 'expired');
});
