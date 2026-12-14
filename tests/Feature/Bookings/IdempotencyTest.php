<?php

declare(strict_types=1);

use App\Models\Booking;
use App\Models\Event;
use App\Models\IdempotencyRecord;
use App\Services\IdempotencyService;
use App\Support\Idempotency\IdempotencyDecision;

use function Pest\Laravel\travel;

it('replays the original response for a retry with the same key and payload', function (): void {
    $event = Event::factory()->seats(10)->create();
    $user = attendee();

    $first = hold($user, $event->id, 2, 'retry-me')->assertCreated();
    $second = hold($user, $event->id, 2, 'retry-me')
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(Booking::query()->count())->toBe(1)
        ->and($event->fresh()?->available_seats)->toBe(8);
});

it('rejects a reused key with a different payload', function (): void {
    $event = Event::factory()->seats(10)->create();
    $user = attendee();
    hold($user, $event->id, 2, 'k')->assertCreated();

    hold($user, $event->id, 3, 'k')->assertConflict()->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

    expect(Booking::query()->count())->toBe(1);
});

it('scopes keys per user', function (): void {
    $event = Event::factory()->seats(10)->create();

    hold(attendee(), $event->id, 1, 'shared-key')->assertCreated();
    hold(attendee(), $event->id, 1, 'shared-key')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect(Booking::query()->count())->toBe(2);
});

it('replays deterministic business errors such as sold out', function (): void {
    $event = Event::factory()->seats(1)->create();
    $user = attendee();

    hold($user, $event->id, 2, 'too-many')->assertConflict()->assertJsonPath('error.code', 'SOLD_OUT');
    hold($user, $event->id, 2, 'too-many')
        ->assertConflict()
        ->assertJsonPath('error.code', 'SOLD_OUT')
        ->assertHeader('Idempotent-Replayed', 'true');
});

it('rejects a request while another with the same key is in flight', function (): void {
    $event = Event::factory()->create();
    $user = attendee();
    $hash = app(IdempotencyService::class)->hashPayload(['event_id' => $event->id, 'quantity' => 1]);
    app(IdempotencyService::class)->claim($user->id, 'bookings.store', 'busy', $hash);

    hold($user, $event->id, 1, 'busy')
        ->assertConflict()
        ->assertJsonPath('error.code', 'REQUEST_IN_PROGRESS')
        ->assertHeader('Retry-After', '1');
});

it('takes over a key whose owner crashed and let its lease lapse', function (): void {
    $event = Event::factory()->create();
    $user = attendee();
    $hash = app(IdempotencyService::class)->hashPayload(['event_id' => $event->id, 'quantity' => 1]);
    app(IdempotencyService::class)->claim($user->id, 'bookings.store', 'crashed', $hash);

    travel(IdempotencyService::LEASE_SECONDS + 1)->seconds();

    hold($user, $event->id, 1, 'crashed')->assertCreated();
    expect(IdempotencyRecord::query()->sole()->status)->toBe(IdempotencyRecord::COMPLETED);
});

it('returns the existing booking when a crashed request committed it before completing', function (): void {
    $event = Event::factory()->seats(5)->create();
    $user = attendee();
    $first = hold($user, $event->id, 1, 'half-done')->assertCreated();

    // Simulate a crash after the booking committed but before the record completed.
    IdempotencyRecord::query()->update([
        'status' => IdempotencyRecord::PROCESSING,
        'response_status' => null,
        'response_body' => null,
        'locked_until' => now()->subSecond(),
    ]);

    $retry = hold($user, $event->id, 1, 'half-done')->assertCreated();

    expect($retry->json('data.id'))->toBe($first->json('data.id'))
        ->and(Booking::query()->count())->toBe(1)
        ->and($event->fresh()?->available_seats)->toBe(4);
});

it('lets exactly one contender take over a stale record', function (): void {
    $service = app(IdempotencyService::class);
    $user = attendee();
    $service->claim($user->id, 'scope', 'k', 'hash');
    travel(IdempotencyService::LEASE_SECONDS + 1)->seconds();

    $first = $service->claim($user->id, 'scope', 'k', 'hash');
    $second = $service->claim($user->id, 'scope', 'k', 'hash');

    expect($first->decision)->toBe(IdempotencyDecision::Proceed)
        ->and($second->decision)->toBe(IdempotencyDecision::InProgress);
});

it('does not let a request that lost ownership overwrite the record', function (): void {
    $service = app(IdempotencyService::class);
    $user = attendee();
    $original = $service->claim($user->id, 'scope', 'k', 'hash');
    travel(IdempotencyService::LEASE_SECONDS + 1)->seconds();
    $usurper = $service->claim($user->id, 'scope', 'k', 'hash');

    $lateWrite = $service->complete($original->record, (string) $original->ownerToken, 201, '{"stale":true}');

    expect($lateWrite)->toBeFalse()
        ->and($service->complete($usurper->record, (string) $usurper->ownerToken, 201, '{"fresh":true}'))->toBeTrue()
        ->and(IdempotencyRecord::query()->sole()->response_body)->toBe('{"fresh":true}');
});

it('hashes payloads independently of key order', function (): void {
    $service = app(IdempotencyService::class);

    expect($service->hashPayload(['a' => 1, 'b' => ['y' => 2, 'x' => 1]]))
        ->toBe($service->hashPayload(['b' => ['x' => 1, 'y' => 2], 'a' => 1]))
        ->and($service->hashPayload(['a' => 1]))->not->toBe($service->hashPayload(['a' => 2]));
});
