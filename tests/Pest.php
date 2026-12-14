<?php

declare(strict_types=1);

use App\Enums\BookingStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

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
