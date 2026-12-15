<?php

declare(strict_types=1);

use App\DTOs\UpdateEventData;
use App\Models\Event;
use App\Services\EventService;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\getJson;

it('lists only published, upcoming events in date order', function (): void {
    $later = Event::factory()->create(['starts_at' => now()->addDays(20)]);
    $sooner = Event::factory()->create(['starts_at' => now()->addDays(2)]);
    Event::factory()->draft()->create();
    Event::factory()->past()->create();

    getJson('/api/v1/events')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $sooner->id)
        ->assertJsonPath('data.1.id', $later->id)
        ->assertJsonPath('data.0.organiser.name', $sooner->organiser->name)
        ->assertJsonStructure(['meta' => ['current_page', 'last_page', 'total'], 'links']);
});

it('filters by date range, venue, maximum price and text', function (): void {
    $match = Event::factory()->create([
        'title' => 'Jazz by the Bay', 'venue' => 'NCPA Mumbai',
        'starts_at' => now()->addDays(5), 'price_paise' => 50_000,
    ]);
    Event::factory()->create(['title' => 'Jazz Late', 'venue' => 'NCPA Mumbai', 'starts_at' => now()->addDays(40), 'price_paise' => 50_000]);
    Event::factory()->create(['title' => 'Jazz Pricey', 'venue' => 'NCPA Mumbai', 'starts_at' => now()->addDays(5), 'price_paise' => 900_000]);
    Event::factory()->create(['title' => 'Rock Night', 'venue' => 'NCPA Mumbai', 'starts_at' => now()->addDays(5), 'price_paise' => 50_000]);

    $query = http_build_query([
        'from' => now()->toDateString(),
        'to' => now()->addDays(10)->toDateString(),
        'venue' => 'ncpa',
        'max_price_paise' => 100_000,
        'q' => 'jazz',
    ]);

    getJson("/api/v1/events?{$query}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $match->id);
});

it('treats LIKE wildcards in search literally', function (): void {
    Event::factory()->create(['title' => '100% Comedy']);
    Event::factory()->create(['title' => 'Plain Show']);

    getJson('/api/v1/events?q='.urlencode('100%'))->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/v1/events?q='.urlencode('%'))->assertOk()->assertJsonCount(1, 'data');
});

it('validates filters', function (): void {
    getJson('/api/v1/events?per_page=500&to=2020-01-01&from=2030-01-01')
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['fields' => ['per_page', 'to']]]);
});

it('paginates', function (): void {
    Event::factory()->count(7)->create();

    getJson('/api/v1/events?per_page=5&page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 7)
        ->assertJsonPath('meta.current_page', 2);
});

it('serves fresh availability even when the page is cached', function (): void {
    $event = Event::factory()->seats(10)->create();
    getJson('/api/v1/events')->assertJsonPath('data.0.available_seats', 10); // page now cached

    hold(attendee(), $event->id, 3)->assertCreated();

    getJson('/api/v1/events')->assertJsonPath('data.0.available_seats', 7)->assertJsonPath('data.0.sold_out', false);
});

it('invalidates cached pages when an event is published or updated', function (): void {
    $organiser = organiser();
    $draft = Event::factory()->draft()->for($organiser, 'organiser')->create();
    Event::factory()->create();
    getJson('/api/v1/events')->assertJsonCount(1, 'data');

    app(EventService::class)->publish($draft);
    getJson('/api/v1/events')->assertJsonCount(2, 'data');

    app(EventService::class)->update($draft, new UpdateEventData(title: 'Renamed'));
    getJson('/api/v1/events')->assertJsonFragment(['title' => 'Renamed']);
});

it('uses a constant number of queries regardless of page size (no N+1)', function (int $events): void {
    Event::factory()->count($events)->create();

    DB::enableQueryLog();
    getJson('/api/v1/events?per_page=50')->assertOk()->assertJsonCount($events, 'data');
    $cold = count(DB::getQueryLog());

    DB::flushQueryLog();
    getJson('/api/v1/events?per_page=50')->assertOk();
    $warm = count(DB::getQueryLog());

    // Cold: count + page + organisers + availability. Warm (cached): availability only.
    expect($cold)->toBe(4)->and($warm)->toBe(1);
})->with([3, 25]);

it('rate limits the public listing', function (): void {
    foreach (range(1, 60) as $_) {
        getJson('/api/v1/events')->assertOk();
    }

    getJson('/api/v1/events')->assertTooManyRequests()->assertJsonPath('error.code', 'TOO_MANY_REQUESTS');
});
