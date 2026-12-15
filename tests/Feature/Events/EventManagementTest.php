<?php

declare(strict_types=1);

use App\Enums\EventStatus;
use App\Events\EventPublished;
use App\Events\EventUpdated;
use App\Models\Booking;
use App\Models\Event;
use Illuminate\Support\Facades\Event as EventBus;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function eventPayload(array $overrides = []): array
{
    return [
        'title' => 'Jazz by the Bay',
        'venue' => 'NCPA Mumbai',
        'starts_at' => now()->addDays(10)->toIso8601String(),
        'total_seats' => 100,
        'price_paise' => 149_900,
        ...$overrides,
    ];
}

it('lets an organiser create a draft event', function (): void {
    $organiser = organiser();
    Sanctum::actingAs($organiser);

    postJson('/api/v1/events', eventPayload())
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.available_seats', 100)
        ->assertJsonPath('data.price.paise', 149_900)
        ->assertJsonPath('data.price.formatted', '₹1,499.00');

    $event = Event::query()->sole();
    expect($event->organiser_id)->toBe($organiser->id)
        ->and($event->status)->toBe(EventStatus::Draft);
});

it('ignores system-managed fields in the payload', function (): void {
    $organiser = organiser();
    $other = organiser();
    Sanctum::actingAs($organiser);

    postJson('/api/v1/events', eventPayload([
        'available_seats' => 999, 'status' => 'published', 'organiser_id' => $other->id,
    ]))->assertCreated();

    $event = Event::query()->sole();
    expect($event->available_seats)->toBe(100)
        ->and($event->status)->toBe(EventStatus::Draft)
        ->and($event->organiser_id)->toBe($organiser->id);
});

it('validates event input', function (): void {
    Sanctum::actingAs(organiser());

    postJson('/api/v1/events', eventPayload(['starts_at' => now()->subDay()->toIso8601String(), 'total_seats' => 0, 'price_paise' => -1]))
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['starts_at', 'total_seats', 'price_paise']]]);
});

it('does not let attendees or admins create events', function (string $role): void {
    Sanctum::actingAs($role === 'admin' ? admin() : attendee());

    postJson('/api/v1/events', eventPayload())->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
})->with(['attendee', 'admin']);

it('lets an organiser update their own event', function (): void {
    $organiser = organiser();
    $event = Event::factory()->for($organiser, 'organiser')->create();
    Sanctum::actingAs($organiser);

    patchJson("/api/v1/events/{$event->id}", ['title' => 'Renamed', 'price_paise' => 50_000])
        ->assertOk()
        ->assertJsonPath('data.title', 'Renamed')
        ->assertJsonPath('data.price.paise', 50_000);
});

it('does not let an organiser update another organisers event', function (): void {
    $event = Event::factory()->create(['title' => 'Original']);
    Sanctum::actingAs(organiser());

    patchJson("/api/v1/events/{$event->id}", ['title' => 'Hijacked'])->assertForbidden();
    postJson("/api/v1/events/{$event->id}/publish")->assertForbidden();

    expect($event->fresh()?->title)->toBe('Original');
});

it('recalculates availability when capacity changes', function (): void {
    $organiser = organiser();
    $event = Event::factory()->for($organiser, 'organiser')->seats(10, 6)->create();
    Booking::factory()->count(4)->confirmed()->for($event)->create();
    Sanctum::actingAs($organiser);

    patchJson("/api/v1/events/{$event->id}", ['total_seats' => 20])
        ->assertOk()->assertJsonPath('data.available_seats', 16);
    patchJson("/api/v1/events/{$event->id}", ['total_seats' => 4])
        ->assertOk()->assertJsonPath('data.available_seats', 0);

    assertInventoryConsistent($event);
});

it('cannot reduce capacity below occupied seats', function (): void {
    $organiser = organiser();
    $event = Event::factory()->for($organiser, 'organiser')->seats(10, 6)->create();
    Booking::factory()->count(3)->confirmed()->for($event)->create();
    Booking::factory()->for($event)->create(); // an active hold also occupies a seat
    Sanctum::actingAs($organiser);

    patchJson("/api/v1/events/{$event->id}", ['total_seats' => 3])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'CAPACITY_BELOW_OCCUPIED');

    expect($event->fresh()?->total_seats)->toBe(10);
    assertInventoryConsistent($event);
});

it('keeps the original amount on existing bookings when the price changes', function (): void {
    $organiser = organiser();
    $event = Event::factory()->for($organiser, 'organiser')->create(['price_paise' => 100_000]);
    $booking = Booking::factory()->for($event)->create(['amount_paise' => 200_000, 'quantity' => 2]);
    Sanctum::actingAs($organiser);

    patchJson("/api/v1/events/{$event->id}", ['price_paise' => 500_000])->assertOk();

    expect($booking->fresh()?->amount_paise)->toBe(200_000);
});

it('publishes a draft event', function (): void {
    EventBus::fake([EventPublished::class]);
    $organiser = organiser();
    $event = Event::factory()->draft()->for($organiser, 'organiser')->create();
    Sanctum::actingAs($organiser);

    postJson("/api/v1/events/{$event->id}/publish")
        ->assertOk()
        ->assertJsonPath('data.status', 'published');

    expect($event->fresh()?->published_at)->not->toBeNull();
    EventBus::assertDispatched(EventPublished::class, fn (EventPublished $e): bool => $e->eventId === $event->id);
});

it('cannot publish an invalid event', function (string $state, int $status, string $code): void {
    $organiser = organiser();
    $factory = Event::factory()->for($organiser, 'organiser');
    $event = match ($state) {
        'already published' => $factory->create(),
        default => $factory->draft()->past()->create(),
    };
    Sanctum::actingAs($organiser);

    postJson("/api/v1/events/{$event->id}/publish")->assertStatus($status)->assertJsonPath('error.code', $code);
})->with([
    ['already published', 409, 'INVALID_STATE'],
    ['already started', 422, 'EVENT_NOT_PUBLISHABLE'],
]);

it('signals listing caches when a published event changes', function (): void {
    EventBus::fake([EventUpdated::class]);
    $organiser = organiser();
    $event = Event::factory()->for($organiser, 'organiser')->create();
    Sanctum::actingAs($organiser);

    patchJson("/api/v1/events/{$event->id}", ['venue' => 'New venue'])->assertOk();

    EventBus::assertDispatched(EventUpdated::class);
});

it('shows published events publicly but hides drafts from everyone except the owner', function (): void {
    $organiser = organiser();
    $published = Event::factory()->for($organiser, 'organiser')->create();
    $draft = Event::factory()->draft()->for($organiser, 'organiser')->create();

    getJson("/api/v1/events/{$published->id}")->assertOk()->assertJsonPath('data.organiser.id', $organiser->id);
    getJson("/api/v1/events/{$draft->id}")->assertNotFound();

    $token = $organiser->createToken('t')->plainTextToken;
    getJson("/api/v1/events/{$draft->id}", ['Authorization' => "Bearer {$token}"])->assertOk();
});

it('lists only the organisers own events', function (): void {
    $organiser = organiser();
    Event::factory()->count(2)->for($organiser, 'organiser')->create();
    Event::factory()->create();
    Sanctum::actingAs($organiser);

    getJson('/api/v1/organiser/events')->assertOk()->assertJsonCount(2, 'data');
});
