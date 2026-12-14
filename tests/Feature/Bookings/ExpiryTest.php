<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Events\BookingExpired;
use App\Jobs\ReleaseExpiredHolds;
use App\Models\Event;
use App\Models\IdempotencyRecord;
use App\Services\BookingService;
use App\Services\IdempotencyService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travel;

it('releases every lapsed hold exactly once', function (): void {
    EventBus::fake([BookingExpired::class]);
    $event = Event::factory()->seats(10)->create();
    $service = app(BookingService::class);
    foreach ([2, 3, 1] as $quantity) {
        $service->hold(attendee(), new HoldTicketsData($event->id, $quantity, (string) Str::uuid()));
    }
    expect($event->fresh()?->available_seats)->toBe(4);

    travel(BookingService::HOLD_MINUTES)->minutes();
    dispatch_sync(new ReleaseExpiredHolds);
    dispatch_sync(new ReleaseExpiredHolds); // running again changes nothing

    expect($event->fresh()?->available_seats)->toBe(10)
        ->and($event->bookings()->where('status', BookingStatus::Expired)->count())->toBe(3);
    EventBus::assertDispatchedTimes(BookingExpired::class, 3);
    assertInventoryConsistent($event);
});

it('leaves holds that have not lapsed', function (): void {
    $event = Event::factory()->seats(10)->create();
    app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, 2, 'k'));

    travel(BookingService::HOLD_MINUTES - 1)->minutes();
    dispatch_sync(new ReleaseExpiredHolds);

    expect($event->fresh()?->available_seats)->toBe(8);
});

it('does not expire a booking that was paid just before the sweep (payment wins the lock)', function (): void {
    $payment = pendingPayment();
    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'confirmed');

    travel(BookingService::HOLD_MINUTES + 1)->minutes();
    dispatch_sync(new ReleaseExpiredHolds);

    expect($payment->booking->fresh()?->status)->toBe(BookingStatus::Confirmed)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded);
    assertInventoryConsistent($payment->booking->event);
});

it('refunds a payment that arrives after the sweep released the seats (expiry wins the lock)', function (): void {
    $payment = pendingPayment();

    travel(BookingService::HOLD_MINUTES + 1)->minutes();
    dispatch_sync(new ReleaseExpiredHolds);
    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'late_payment_refunded');

    expect($payment->booking->fresh()?->status)->toBe(BookingStatus::Expired)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Refunded);
    assertInventoryConsistent($payment->booking->event);
});

it('schedules the sweep every minute without overlapping', function (): void {
    $task = collect(app(Schedule::class)->events())
        ->first(fn ($e): bool => $e->description === 'release-expired-holds');

    expect($task)->not->toBeNull()
        ->and($task->expression)->toBe('* * * * *')
        ->and($task->withoutOverlapping)->toBeTrue();
});

it('prunes idempotency records past retention', function (): void {
    $service = app(IdempotencyService::class);
    $user = attendee();
    $service->claim($user->id, 'scope', 'old', 'h');
    travel(IdempotencyService::RETENTION_HOURS + 1)->hours();
    $service->claim($user->id, 'scope', 'new', 'h');

    artisan('idempotency:prune')->assertSuccessful();

    expect(IdempotencyRecord::query()->pluck('key')->all())->toBe(['new']);
});
