<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\FakeProviderCharge;
use App\Models\User;
use App\Services\Demo\DemoToolkit;
use App\Support\WebhookSignature;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

it('serves the demo console when enabled', function (): void {
    get('/demo')->assertOk()->assertSee('Event Ticketing')->assertSee('every action calls the real API');
});

it('hides the console and its helpers when disabled', function (): void {
    config()->set('demo.enabled', false);

    get('/demo')->assertNotFound();
    postJson('/api/v1/demo/stampede/prepare')->assertNotFound();
});

it('never exposes the console in production, even if enabled', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    get('/demo')->assertNotFound();
    postJson('/api/v1/demo/stampede/prepare')->assertNotFound();
});

it('prepares a fresh event and attendee tokens for a browser stampede', function (): void {
    organiser();

    $response = postJson('/api/v1/demo/stampede/prepare', ['seats' => 3, 'requests' => 4])
        ->assertOk()
        ->assertJsonPath('event.total_seats', 3)
        ->assertJsonCount(4, 'tokens');

    // The tokens are real attendee tokens: they book through the real API.
    $eventId = $response->json('event.id');
    foreach ($response->json('tokens') as $i => $token) {
        postJson('/api/v1/bookings', ['event_id' => $eventId, 'quantity' => 1], [
            'Authorization' => "Bearer {$token}", 'Idempotency-Key' => "s-{$i}",
        ])->assertStatus($i < 3 ? 201 : 409);
        app('auth')->forgetGuards();
    }

    getJson("/api/v1/demo/events/{$eventId}/inventory")
        ->assertOk()
        ->assertJsonPath('available', 0)
        ->assertJsonPath('occupied', 3)
        ->assertJsonPath('consistent', true);
});

it('expires a hold on demand', function (): void {
    $booking = hold(attendee(), Event::factory()->create()->id)->assertCreated()->json('data.id');

    postJson("/api/v1/demo/bookings/{$booking}/expire-hold")->assertOk()->assertJsonPath('expired', true);

    expect(Booking::query()->findOrFail($booking)->isHoldExpired())->toBeTrue();
});

it('redelivers signed webhooks through the provider, or reports a missing charge', function (): void {
    Http::fake(['*' => Http::response(['received' => true, 'outcome' => 'duplicate'])]);
    $payment = pendingPayment();

    postJson("/api/v1/demo/payments/{$payment->id}/webhook", ['mode' => 'replay'])
        ->assertConflict()->assertJsonPath('error.code', 'NOT_CHARGED_YET');

    (new FakeProviderCharge)->forceFill([
        'idempotency_key' => $payment->idempotency_key, 'transaction_id' => $payment->provider_transaction_id,
        'amount_paise' => $payment->amount_paise, 'currency' => 'INR', 'outcome' => 'succeeded',
    ])->save();

    postJson("/api/v1/demo/payments/{$payment->id}/webhook", ['mode' => 'replay'])
        ->assertOk()->assertJsonCount(2, 'deliveries');

    Http::assertSent(fn (HttpRequest $request): bool => WebhookSignature::fromConfig()->verify(
        $request->header(WebhookSignature::HEADER)[0], $request->body(), now()->getTimestamp(),
    ));
});

it('keeps demo stampede attendees from logging in', function (): void {
    app(DemoToolkit::class)->stampedeAttendees(1);

    postJson('/api/v1/login', ['email' => 'stampede1@event-ticketing.test', 'password' => 'password'])->assertUnauthorized();
    expect(User::query()->where('email', 'stampede1@event-ticketing.test')->sole()->role->value)->toBe('attendee');
});

it('leaves expired holds to the real booking rules', function (): void {
    $event = Event::factory()->seats(1)->create();
    $first = hold(attendee(), $event->id, 1, 'a')->assertCreated()->json('data.id');
    postJson("/api/v1/demo/bookings/{$first}/expire-hold")->assertOk();

    hold(attendee(), $event->id, 1, 'b')->assertCreated(); // lazy expiry freed the seat

    expect(Booking::query()->findOrFail($first)->status)->toBe(BookingStatus::Expired);
});

it('shows a freshly prepared stampede event in the cached public listing', function (): void {
    organiser();
    getJson('/api/v1/events')->assertOk(); // warm the listing cache

    $eventId = postJson('/api/v1/demo/stampede/prepare', ['seats' => 5, 'requests' => 2])->assertOk()->json('event.id');

    getJson('/api/v1/events?per_page=50')->assertJsonFragment(['id' => $eventId, 'title' => Event::query()->findOrFail($eventId)->title]);
});
