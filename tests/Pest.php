<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

use function Pest\Laravel\postJson;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

// Real multi-process tests: data must be COMMITTED so other processes (with their
// own connections) can see it, so these truncate instead of wrapping in a transaction.
pest()->extend(TestCase::class)->use(DatabaseTruncation::class)->group('concurrency')->in('Concurrency');

function admin(): User
{
    return User::factory()->admin()->create();
}

function organiser(): User
{
    return User::factory()->organiser()->create();
}

function attendee(): User
{
    return User::factory()->attendee()->create();
}

/**
 * The core inventory invariant: available + seats held or sold = total, never negative.
 */
function assertInventoryConsistent(Event $event): void
{
    $event->refresh();
    $occupied = (int) $event->bookings()
        ->whereIn('status', BookingStatus::occupying())
        ->sum('quantity');

    expect($event->available_seats)->toBeGreaterThanOrEqual(0)
        ->and($event->available_seats + $occupied)->toBe($event->total_seats);
}

/**
 * POST /api/v1/bookings as the given user.
 *
 * @return TestResponse<Response>
 */
function hold(User $user, int $eventId, int $quantity = 1, ?string $key = 'key-1'): TestResponse
{
    Sanctum::actingAs($user);

    return postJson(
        '/api/v1/bookings',
        ['event_id' => $eventId, 'quantity' => $quantity],
        $key === null ? [] : ['Idempotency-Key' => $key],
    );
}
