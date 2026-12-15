<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Jobs\NotifyWaitlistEntries;
use App\Models\Event;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\SeatsAvailableNotification;
use App\Services\BookingService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;

/**
 * @return TestResponse<Response>
 */
function joinWaitlist(User $user, Event $event): TestResponse
{
    Sanctum::actingAs($user);

    return postJson("/api/v1/events/{$event->id}/waitlist");
}

it('lets attendees join the waitlist of a sold-out event in order', function (): void {
    $event = Event::factory()->seats(2, 0)->create();

    joinWaitlist(attendee(), $event)->assertCreated()->assertJsonPath('data.position', 1);
    joinWaitlist(attendee(), $event)->assertCreated()->assertJsonPath('data.position', 2);
});

it('only opens the waitlist when the event is sold out', function (): void {
    joinWaitlist(attendee(), Event::factory()->seats(5)->create())
        ->assertConflict()->assertJsonPath('error.code', 'EVENT_NOT_SOLD_OUT');
});

it('prevents joining twice', function (): void {
    $event = Event::factory()->seats(1, 0)->create();
    $user = attendee();

    joinWaitlist($user, $event)->assertCreated();
    joinWaitlist($user, $event)->assertConflict()->assertJsonPath('error.code', 'ALREADY_WAITLISTED');

    expect(WaitlistEntry::query()->count())->toBe(1);
});

it('lets a user leave the waitlist', function (): void {
    $event = Event::factory()->seats(1, 0)->create();
    $user = attendee();
    joinWaitlist($user, $event)->assertCreated();

    deleteJson("/api/v1/events/{$event->id}/waitlist")->assertNoContent();
    deleteJson("/api/v1/events/{$event->id}/waitlist")->assertNotFound();
});

it('notifies waitlisted users in FIFO order, one per released seat', function (): void {
    Notification::fake();
    $event = Event::factory()->seats(3)->create();
    $holder = attendee();
    $booking = app(BookingService::class)->hold($holder, new HoldTicketsData($event->id, 3, 'all-seats'));
    [$first, $second, $third] = [attendee(), attendee(), attendee()];
    foreach ([$first, $second, $third] as $user) {
        joinWaitlist($user, $event)->assertCreated();
    }

    // Cancelling releases 3 seats: all three people waiting are told.
    Sanctum::actingAs($holder);
    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

    Notification::assertSentTo([$first, $second, $third], SeatsAvailableNotification::class);
    expect(WaitlistEntry::query()->whereNull('notified_at')->count())->toBe(0);
});

it('notifies only as many people as seats were released, oldest first', function (): void {
    Notification::fake();
    $event = Event::factory()->seats(1, 0)->create();
    $users = [attendee(), attendee(), attendee()];
    foreach ($users as $user) {
        joinWaitlist($user, $event)->assertCreated();
    }

    dispatch_sync(new NotifyWaitlistEntries($event->id, 1, 999));

    Notification::assertSentTo($users[0], SeatsAvailableNotification::class);
    Notification::assertNotSentTo([$users[1], $users[2]], SeatsAvailableNotification::class);
});

it('never notifies the same entry twice', function (): void {
    Notification::fake();
    $event = Event::factory()->seats(1, 0)->create();
    $users = [attendee(), attendee()];
    foreach ($users as $user) {
        joinWaitlist($user, $event)->assertCreated();
    }

    dispatch_sync(new NotifyWaitlistEntries($event->id, 1, 1));
    dispatch_sync(new NotifyWaitlistEntries($event->id, 1, 2));
    dispatch_sync(new NotifyWaitlistEntries($event->id, 1, 3)); // nobody left

    Notification::assertSentToTimes($users[0], SeatsAvailableNotification::class, 1);
    Notification::assertSentToTimes($users[1], SeatsAvailableNotification::class, 1);
});

it('does not reserve seats for notified users', function (): void {
    Notification::fake();
    $event = Event::factory()->seats(1)->create();
    $holder = attendee();
    $booking = app(BookingService::class)->hold($holder, new HoldTicketsData($event->id, 1, 'only-seat'));
    $waiting = attendee();
    joinWaitlist($waiting, $event)->assertCreated();

    Sanctum::actingAs($holder);
    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

    // Someone who was never on the waitlist can still take the seat first.
    hold(attendee(), $event->id, 1, 'faster')->assertCreated();
    hold($waiting, $event->id, 1, 'too-late')->assertConflict()->assertJsonPath('error.code', 'SOLD_OUT');
});

it('queues the notification job when seats are released', function (): void {
    Queue::fake([NotifyWaitlistEntries::class]);
    $event = Event::factory()->seats(2)->create();
    $holder = attendee();
    $booking = app(BookingService::class)->hold($holder, new HoldTicketsData($event->id, 2, 'k'));

    Sanctum::actingAs($holder);
    postJson("/api/v1/bookings/{$booking->id}/cancel")->assertOk();

    Queue::assertPushed(NotifyWaitlistEntries::class, fn (NotifyWaitlistEntries $job): bool => $job->eventId === $event->id
        && $job->releasedSeats === 2
        && $job->uniqueId() === "{$event->id}:{$booking->id}");
});
