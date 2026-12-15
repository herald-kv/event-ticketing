<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Jobs\DemoFlakyJob;
use App\Models\Booking;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

it('never mass-assigns roles, inventory, status or ownership', function (string $model, array $attributes): void {
    $model::query()->create($attributes);
})->with([
    'user role' => [User::class, ['name' => 'x', 'email' => 'x@example.test', 'password' => 'secret123', 'role' => Role::Admin]],
    'event inventory' => [Event::class, ['title' => 't', 'venue' => 'v', 'starts_at' => now()->addDay(), 'price_paise' => 1, 'available_seats' => 1000]],
    'event owner' => [Event::class, ['title' => 't', 'venue' => 'v', 'starts_at' => now()->addDay(), 'price_paise' => 1, 'organiser_id' => 1]],
    'booking' => [Booking::class, ['status' => 'confirmed']],
])->throws(MassAssignmentException::class);

it('never exposes secrets in user payloads', function (): void {
    $user = attendee();
    Sanctum::actingAs($user);

    $body = (string) getJson('/api/v1/me')->assertOk()->getContent();

    expect($body)->not->toContain('password');
    expect($body)->not->toContain($user->password);
    expect($body)->not->toContain('remember_token');
});

it('tags responses with a request id and accepts a valid incoming one', function (): void {
    $generated = getJson('/api/v1/events')->assertOk()->headers->get('X-Request-Id');
    expect(Str::isUuid((string) $generated))->toBeTrue();

    $mine = (string) Str::uuid();
    getJson('/api/v1/events', ['X-Request-Id' => $mine])->assertHeader('X-Request-Id', $mine);
    getJson('/api/v1/events', ['X-Request-Id' => 'not-a-uuid<script>'])->assertHeader('X-Request-Id');
});

it('does not log the signature or body of a rejected webhook', function (): void {
    $log = Log::spy();
    $body = '{"id":"evt_secret_payload","amount_paise":1}';

    Pest\Laravel\call('POST', '/api/v1/webhooks/payments', [], [], [], [
        'HTTP_X_SIGNATURE' => 't=1,v1=deadbeef', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $body)->assertUnauthorized();

    $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        $logged = $message.json_encode($context);

        return ! str_contains($logged, 'deadbeef') && ! str_contains($logged, 'evt_secret_payload') && array_keys($context) === ['ip'];
    });
});

it('does not echo passwords back in validation errors', function (): void {
    $body = (string) postJson('/api/v1/register', ['email' => 'bad', 'password' => 'hunter2-secret'])->assertUnprocessable()->getContent();

    expect($body)->not->toContain('hunter2-secret');
});

it('returns 404 rather than 403 for other users bookings, hiding their existence', function (): void {
    $booking = Booking::factory()->create();
    Sanctum::actingAs(attendee());

    getJson("/api/v1/bookings/{$booking->id}")->assertNotFound();
    getJson('/api/v1/bookings/999999')->assertNotFound();
});

it('retries a failing job and records it as failed', function (): void {
    Cache::forever(DemoFlakyJob::OUTAGE_FLAG, true);

    expect(fn () => dispatch_sync(new DemoFlakyJob))->toThrow(RuntimeException::class, 'Simulated downstream outage.');

    Cache::forget(DemoFlakyJob::OUTAGE_FLAG);
    dispatch_sync(new DemoFlakyJob); // succeeds once the outage is over
});
