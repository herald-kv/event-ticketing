<?php

declare(strict_types=1);

use App\DTOs\HoldTicketsData;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\SimulatedOutcome;
use App\Events\BookingConfirmed;
use App\Jobs\FakePaymentProviderJob;
use App\Mail\BookingConfirmedMail;
use App\Models\Booking;
use App\Models\Event;
use App\Models\FakeProviderCharge;
use App\Models\Payment;
use App\Models\ProcessedWebhook;
use App\Services\BookingService;
use App\Services\FakePaymentProvider;
use App\Services\PaymentService;
use App\Support\WebhookSignature;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\call;
use function Pest\Laravel\postJson;
use function Pest\Laravel\travel;

function heldBooking(int $quantity = 2, int $seats = 5): Booking
{
    $event = Event::factory()->seats($seats)->create(['price_paise' => 50_000]);

    return app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, $quantity, (string) Str::uuid()));
}

/**
 * A pending attempt, as if the provider job had recorded its transaction id.
 */
function pendingPayment(?Booking $booking = null): Payment
{
    Queue::fake([FakePaymentProviderJob::class]);
    $payment = app(PaymentService::class)->initiate($booking ?? heldBooking());
    $payment->forceFill(['provider_transaction_id' => 'txn_'.Str::lower(Str::random(20))])->save();

    return $payment;
}

/**
 * @return array<string, mixed>
 */
function webhookPayload(Payment $payment, string $status = 'succeeded', ?int $amount = null, ?string $eventId = null): array
{
    return [
        'id' => $eventId ?? "evt_{$payment->provider_transaction_id}_{$status}",
        'transaction_id' => $payment->provider_transaction_id,
        'reference' => $payment->idempotency_key,
        'amount_paise' => $amount ?? $payment->amount_paise,
        'currency' => $payment->currency,
        'status' => $status,
    ];
}

/**
 * @param  array<string, mixed>  $payload
 * @return TestResponse<Response>
 */
function sendWebhook(array $payload, ?string $signature = null, ?int $timestamp = null, ?string $rawBody = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature ??= WebhookSignature::fromConfig()->sign($body, $timestamp ?? now()->getTimestamp());

    return call('POST', '/api/v1/webhooks/payments', [], [], [], [
        'HTTP_X_SIGNATURE' => $signature,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $rawBody ?? $body);
}

// --- /pay ---------------------------------------------------------------------

it('starts a payment attempt and hands it to the provider asynchronously', function (): void {
    Queue::fake([FakePaymentProviderJob::class]);
    $booking = heldBooking();
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/pay")
        ->assertAccepted()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.attempt', 1)
        ->assertJsonPath('data.amount.paise', 100_000);

    Queue::assertPushed(FakePaymentProviderJob::class, 1);
});

it('reuses the pending attempt for duplicate pay requests', function (): void {
    Queue::fake([FakePaymentProviderJob::class]);
    $booking = heldBooking();
    Sanctum::actingAs($booking->user);

    $first = postJson("/api/v1/bookings/{$booking->id}/pay")->assertAccepted();
    $second = postJson("/api/v1/bookings/{$booking->id}/pay")->assertAccepted();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and(Payment::query()->count())->toBe(1);
});

it('does not let anyone else pay for a booking', function (): void {
    $booking = heldBooking();
    Sanctum::actingAs(attendee());

    postJson("/api/v1/bookings/{$booking->id}/pay")->assertNotFound();
});

it('refuses to pay for a lapsed hold and releases its seats', function (): void {
    $booking = heldBooking();
    Sanctum::actingAs($booking->user);
    travel(BookingService::HOLD_MINUTES)->minutes();

    postJson("/api/v1/bookings/{$booking->id}/pay")->assertUnprocessable()->assertJsonPath('error.code', 'HOLD_EXPIRED');

    expect($booking->fresh()?->status)->toBe(BookingStatus::Expired);
    assertInventoryConsistent($booking->event);
});

it('refuses to pay for a booking that is not held', function (): void {
    $payment = pendingPayment();
    sendWebhook(webhookPayload($payment))->assertOk();
    Sanctum::actingAs($payment->booking->user);

    postJson("/api/v1/bookings/{$payment->booking_id}/pay")->assertConflict()->assertJsonPath('error.code', 'BOOKING_NOT_PAYABLE');
});

// --- Provider simulation --------------------------------------------------------

it('never charges twice when the provider job is retried', function (): void {
    Http::fake(['*' => Http::response(['received' => true])]);
    $payment = pendingPayment();
    $payment->forceFill(['provider_transaction_id' => null])->save();

    (new FakePaymentProviderJob($payment->id))->handle(app(FakePaymentProvider::class));
    (new FakePaymentProviderJob($payment->id))->handle(app(FakePaymentProvider::class));

    $charge = FakeProviderCharge::query()->sole();
    expect($payment->fresh()?->provider_transaction_id)->toBe($charge->transaction_id);
    Http::assertSentCount(2);
});

it('confirms a booking end to end: provider job, signed webhook, queued email', function (): void {
    Mail::fake();
    Http::fake(['*' => Http::response(['received' => true])]);
    $payment = pendingPayment();
    $payment->forceFill(['provider_transaction_id' => null])->save();

    (new FakePaymentProviderJob($payment->id))->handle(app(FakePaymentProvider::class));

    /** @var HttpRequest $sent */
    $sent = Http::recorded()->first()[0];
    expect(WebhookSignature::fromConfig()->verify($sent->header(WebhookSignature::HEADER)[0], $sent->body(), now()->getTimestamp()))->toBeTrue();

    // Deliver exactly what the provider sent.
    sendWebhook([], $sent->header(WebhookSignature::HEADER)[0], null, $sent->body())
        ->assertOk()->assertJsonPath('outcome', 'confirmed');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->booking->fresh()?->status)->toBe(BookingStatus::Confirmed);
    Mail::assertQueued(BookingConfirmedMail::class, fn (BookingConfirmedMail $mail): bool => $mail->hasTo($payment->booking->user->email));
});

// --- Webhook verification -------------------------------------------------------

it('confirms the booking on a valid webhook', function (): void {
    EventBus::fake([BookingConfirmed::class]);
    $payment = pendingPayment();

    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'confirmed');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()?->paid_at)->not->toBeNull()
        ->and($payment->booking->fresh()?->status)->toBe(BookingStatus::Confirmed);
    EventBus::assertDispatchedTimes(BookingConfirmed::class, 1);
    assertInventoryConsistent($payment->booking->event);
});

it('rejects webhooks with a missing, wrong or expired signature, or a tampered body', function (string $case): void {
    $payment = pendingPayment();
    $payload = webhookPayload($payment);
    $body = json_encode($payload, JSON_THROW_ON_ERROR);

    $response = match ($case) {
        'missing' => call('POST', '/api/v1/webhooks/payments', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body),
        'wrong secret' => sendWebhook($payload, (new WebhookSignature('not-the-secret', 300))->sign($body, now()->getTimestamp())),
        'too old' => sendWebhook($payload, null, now()->subMinutes(6)->getTimestamp()),
        default => sendWebhook($payload, WebhookSignature::fromConfig()->sign($body, now()->getTimestamp()), null, str_replace('"succeeded"', '"failed"', $body)),
    };

    $response->assertUnauthorized()->assertJsonPath('error.code', 'INVALID_SIGNATURE');
    expect($payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and(ProcessedWebhook::query()->count())->toBe(0);
})->with(['missing', 'wrong secret', 'too old', 'tampered body']);

it('rejects webhooks for unknown transactions or mismatched references', function (): void {
    $payment = pendingPayment();

    sendWebhook([...webhookPayload($payment), 'transaction_id' => 'txn_unknown'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'UNKNOWN_TRANSACTION');
    sendWebhook([...webhookPayload($payment), 'reference' => 'someone-elses-key'])
        ->assertUnprocessable()->assertJsonPath('error.code', 'UNKNOWN_TRANSACTION');
});

// --- Exactly-once processing ----------------------------------------------------

it('processes a duplicate webhook delivery only once', function (): void {
    EventBus::fake([BookingConfirmed::class]);
    $payment = pendingPayment();

    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'confirmed');
    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'duplicate');

    EventBus::assertDispatchedTimes(BookingConfirmed::class, 1);
    expect(ProcessedWebhook::query()->count())->toBe(1);
});

it('never confirms a booking twice, even with a different event id', function (): void {
    EventBus::fake([BookingConfirmed::class]);
    $payment = pendingPayment();

    sendWebhook(webhookPayload($payment))->assertOk();
    sendWebhook(webhookPayload($payment, eventId: 'evt_resent_by_provider'))->assertOk()->assertJsonPath('outcome', 'ignored');

    EventBus::assertDispatchedTimes(BookingConfirmed::class, 1);
});

it('rejects an incorrect amount and records it', function (): void {
    $payment = pendingPayment();

    sendWebhook(webhookPayload($payment, amount: $payment->amount_paise - 1))
        ->assertUnprocessable()->assertJsonPath('error.code', 'AMOUNT_MISMATCH');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and($payment->booking->fresh()?->status)->toBe(BookingStatus::Held)
        ->and(ProcessedWebhook::query()->sole()->outcome)->toBe('amount_mismatch');
});

it('keeps the booking held after a failed payment so the user can retry', function (): void {
    $payment = pendingPayment();

    sendWebhook(webhookPayload($payment, 'failed'))->assertOk()->assertJsonPath('outcome', 'payment_failed');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and($payment->booking->fresh()?->status)->toBe(BookingStatus::Held);

    $retry = pendingPayment($payment->booking);
    expect($retry->attempt_no)->toBe(2)->and($retry->id)->not->toBe($payment->id);
});

it('refunds a successful payment that arrives after the hold lapsed', function (): void {
    $payment = pendingPayment();
    travel(BookingService::HOLD_MINUTES + 1)->minutes();

    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'late_payment_refunded');

    $booking = $payment->booking->fresh();
    expect($booking?->status)->toBe(BookingStatus::Expired)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Refunded); // refund job ran (sync queue)
    assertInventoryConsistent($payment->booking->event);
});

it('refunds a payment that succeeds after its hold was cancelled inside the 24-hour window', function (): void {
    $event = Event::factory()->seats(5)->create(['price_paise' => 50_000, 'starts_at' => now()->addHours(3)]);
    $booking = app(BookingService::class)->hold(attendee(), new HoldTicketsData($event->id, 2, (string) Str::uuid()));
    $payment = pendingPayment($booking);

    app(BookingService::class)->cancel($booking); // unpaid hold: allowed inside 24h

    sendWebhook(webhookPayload($payment))->assertOk()->assertJsonPath('outcome', 'late_payment_refunded');

    expect($booking->fresh()?->status)->toBe(BookingStatus::Cancelled)
        ->and($payment->fresh()?->status)->toBe(PaymentStatus::Refunded)
        ->and($event->fresh()?->available_seats)->toBe(5);
    assertInventoryConsistent($event);
});

it('does not let a delayed webhook from a failed attempt touch the newer attempt', function (): void {
    $first = pendingPayment();
    sendWebhook(webhookPayload($first, 'failed'))->assertOk();
    $second = pendingPayment($first->booking);

    // The provider later reports the FIRST attempt as succeeded after all.
    sendWebhook(webhookPayload($first, 'succeeded'))->assertOk()->assertJsonPath('outcome', 'stale_attempt_refunded');

    expect($first->fresh()?->status)->toBe(PaymentStatus::Refunded)
        ->and($second->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and($first->booking->fresh()?->status)->toBe(BookingStatus::Held);

    // The newer attempt still completes normally.
    sendWebhook(webhookPayload($second))->assertOk()->assertJsonPath('outcome', 'confirmed');
    expect($first->booking->fresh()?->status)->toBe(BookingStatus::Confirmed);
});

it('ignores a late failure report for an attempt that already succeeded', function (): void {
    $payment = pendingPayment();
    sendWebhook(webhookPayload($payment))->assertOk();

    sendWebhook(webhookPayload($payment, 'failed'))->assertOk()->assertJsonPath('outcome', 'ignored');

    expect($payment->fresh()?->status)->toBe(PaymentStatus::Succeeded);
});

it('lets the simulated provider be steered only outside production', function (): void {
    Queue::fake([FakePaymentProviderJob::class]);
    $booking = heldBooking();
    Sanctum::actingAs($booking->user);

    postJson("/api/v1/bookings/{$booking->id}/pay", ['outcome' => 'fail'])->assertAccepted();
    Queue::assertPushed(FakePaymentProviderJob::class, fn (FakePaymentProviderJob $job): bool => $job->outcome === SimulatedOutcome::Fail);

    postJson("/api/v1/bookings/{$booking->id}/pay", ['outcome' => 'bogus'])->assertUnprocessable();
});
